<?php

namespace App\Services;

use App\Models\CylinderSize;
use App\Models\GasSale;
use App\Models\GasSaleAllocation;
use App\Models\OpenCylinder;
use Illuminate\Validation\ValidationException;

/**
 * Loose gas comes out of "open" shop cylinders.
 * - open():      1 filled (commercial) cylinder leaves stock and becomes an open cylinder.
 *                Its parchun loss (e.g. 3 kg) is kept aside: total_kg = weight - loss.
 * - allocate():  a gas sale takes its kg from the oldest open cylinders of that branch.
 *                The loss kg is never sold: the cylinder closes when its sellable gas is used.
 * - release():   editing / deleting a gas sale puts the kg back
 * - markEmpty(): a cylinder that is (nearly) finished goes back to stock as 1 empty cylinder
 * Always call these inside DB::transaction.
 */
class OpenCylinderService
{
    // Below this, a cylinder counts as finished (avoids 0.0001 kg left over from rounding)
    private const EMPTY_BELOW_KG = 0.001;

    public function __construct(private StockService $stock)
    {
    }

    public function open(int $branchId, int $cylinderSizeId, int $regulatorNumber, string $openedOn, ?string $description = null): OpenCylinder
    {
        $size = CylinderSize::findOrFail($cylinderSizeId);

        if (! $size->for_parchun) {
            throw ValidationException::withMessages([
                'cylinder_size_id' => 'Only commercial cylinders can be opened for parchun.',
            ]);
        }

        $sellableKg = round(max((float) $size->weight - (float) $size->parchun_loss_kg, 0), 3);

        // 1 filled cylinder leaves the stock (422 if there is none)
        $this->stock->adjust($branchId, $cylinderSizeId, $regulatorNumber, filledChange: -1, emptyChange: 0);

        return OpenCylinder::create([
            'branch_id' => $branchId,
            'cylinder_size_id' => $cylinderSizeId,
            'regulator_number' => $regulatorNumber,
            'total_kg' => $sellableKg,
            'remaining_kg' => $sellableKg,
            'loss_kg' => $size->parchun_loss_kg,
            'status' => OpenCylinder::STATUS_OPEN,
            'opened_on' => $openedOn,
            'description' => $description,
        ]);
    }

    /**
     * Take the sale's kg from the branch's open cylinders, oldest first.
     * A cylinder that reaches 0 kg is closed and goes to stock as empty.
     */
    public function allocate(GasSale $gasSale): void
    {
        $needed = round((float) $gasSale->quantity_kg, 3);

        $cylinders = OpenCylinder::where('branch_id', $gasSale->branch_id)
            ->where('status', OpenCylinder::STATUS_OPEN)
            ->orderBy('opened_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $available = round($cylinders->sum(fn ($c) => max((float) $c->remaining_kg, 0)), 3);

        if ($available < $needed) {
            throw ValidationException::withMessages([
                'quantity_kg' => $cylinders->isEmpty()
                    ? 'No open cylinder in this branch. Open a cylinder for loose gas first.'
                    : 'Not enough gas in open cylinders: '.rtrim(rtrim(number_format($available, 3), '0'), '.')
                        .' kg left, '.rtrim(rtrim(number_format($needed, 3), '0'), '.').' kg needed. Open a new cylinder first.',
            ]);
        }

        foreach ($cylinders as $cylinder) {
            if ($needed <= 0) {
                break;
            }

            $take = min($needed, round((float) $cylinder->remaining_kg, 3));
            if ($take <= 0) {
                continue;
            }

            GasSaleAllocation::create([
                'gas_sale_id' => $gasSale->id,
                'open_cylinder_id' => $cylinder->id,
                'quantity_kg' => $take,
            ]);

            $cylinder->remaining_kg = round((float) $cylinder->remaining_kg - $take, 3);
            $needed = round($needed - $take, 3);

            if ((float) $cylinder->remaining_kg < self::EMPTY_BELOW_KG) {
                $this->close($cylinder, $gasSale->sale_date->toDateString());
            } else {
                $cylinder->save();
            }
        }
    }

    /**
     * Put a gas sale's kg back into its cylinders (before editing or deleting the sale).
     * A cylinder that had closed is opened again (1 empty leaves stock again).
     */
    public function release(GasSale $gasSale): void
    {
        $allocations = GasSaleAllocation::where('gas_sale_id', $gasSale->id)->get();

        foreach ($allocations as $allocation) {
            $cylinder = OpenCylinder::lockForUpdate()->find($allocation->open_cylinder_id);

            if ($cylinder->status === OpenCylinder::STATUS_EMPTY) {
                // Take the empty back out of stock (422 if it was already sent to the plant)
                try {
                    $this->stock->adjust($cylinder->branch_id, $cylinder->cylinder_size_id, $cylinder->regulator_number, filledChange: 0, emptyChange: -1);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages([
                        'quantity_kg' => 'Cannot change this sale: its cylinder is already empty and back in stock, and that empty is no longer there. '.$e->getMessage(),
                    ]);
                }
                $cylinder->status = OpenCylinder::STATUS_OPEN;
                $cylinder->closed_on = null;
            }

            $cylinder->remaining_kg = round((float) $cylinder->remaining_kg + (float) $allocation->quantity_kg, 3);
            $cylinder->save();
            $allocation->delete();
        }
    }

    /** Close a cylinder by hand (e.g. 0.3 kg left that cannot be sold) */
    public function markEmpty(OpenCylinder $cylinder, string $closedOn): void
    {
        if ($cylinder->status !== OpenCylinder::STATUS_OPEN) {
            throw ValidationException::withMessages(['status' => 'This cylinder is already empty.']);
        }

        $this->close($cylinder, $closedOn);
    }

    /** Status empty, and 1 empty cylinder goes back to the branch stock */
    private function close(OpenCylinder $cylinder, string $closedOn): void
    {
        $cylinder->status = OpenCylinder::STATUS_EMPTY;
        $cylinder->closed_on = $closedOn;
        $cylinder->save();

        $this->stock->adjust($cylinder->branch_id, $cylinder->cylinder_size_id, $cylinder->regulator_number, filledChange: 0, emptyChange: +1);
    }
}
