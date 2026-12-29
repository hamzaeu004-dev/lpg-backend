<?php

namespace App\Services;

use App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Keeps a copy of deleted rows and puts them back.
 * Only rows whose totals are worked out from the rows themselves can be restored here. A delete that also
 * moved stock or a customer / supplier balance (bills, purchases, milk) keeps its copy but has no button.
 */
class RecycleBinService
{
    /** Model => name shown to the owner */
    public const RESTORABLE = [
        Models\Expense::class => 'Expense',
        Models\CashEntry::class => 'Cash In / Out',
        Models\Committee::class => 'Committee',
        Models\CommitteeMember::class => 'Committee member',
        Models\CommitteePayment::class => 'Committee qist',
        Models\CommitteePayout::class => 'Committee given',
        Models\Vehicle::class => 'Vehicle',
        Models\VehicleIncome::class => 'Vehicle trip',
        Models\VehicleExpense::class => 'Vehicle expense',
        Models\VehicleReceipt::class => 'Vehicle money received',
        Models\Asset::class => 'Asset',
        Models\Staff::class => 'Staff',
        Models\StaffPayment::class => 'Staff payment',
        Models\OwnerLedgerParty::class => 'Owner Ledger record',
    ];

    /** Never copied: they hold passwords, or are the bin itself */
    private const SKIP = [Models\User::class, Models\DeletedRecord::class];

    /** Also copied when an edit removes them, not only on a delete */
    private const KEEP_ON_EDIT = [Models\CommitteeMember::class, Models\VehicleExpense::class];

    /** Called for every model that is deleted */
    public function keep(Model $model): void
    {
        $user = auth()->user();
        if (! $user || ! str_starts_with($model::class, 'App\\Models\\') || in_array($model::class, self::SKIP, true) || ! $model->getKey()) {
            return;
        }
        // Editing a bill rewrites its ledger rows: that is not a delete by the user
        if (! request()->isMethod('delete') && ! in_array($model::class, self::KEEP_ON_EDIT, true)) {
            return;
        }

        // The lines of a bill are removed by the database itself, so they are copied with the bill
        if ($model->relationLoaded('items')) {
            foreach ($model->items as $item) {
                $this->copy($item, $user->id);
            }
        }
        $this->copy($model, $user->id);
    }

    private function copy(Model $model, int $userId): void
    {
        $batch = request()->attributes->get('recycle_batch') ?? (string) Str::uuid();
        request()->attributes->set('recycle_batch', $batch);

        Models\DeletedRecord::create([
            'batch' => $batch,
            'model' => $model::class,
            'row_id' => $model->getKey(),
            'data' => $model->getAttributes(),
            'deleted_by' => $userId,
        ]);
    }

    public function restore(string $batch): void
    {
        try {
            DB::transaction(function () use ($batch) {
                // Newest first: a parent is deleted after its children, so it comes back before them
                $records = Models\DeletedRecord::where('batch', $batch)->whereNull('restored_at')->orderByDesc('id')->lockForUpdate()->get();
                if ($records->isEmpty()) {
                    throw ValidationException::withMessages(['batch' => 'This record is already restored.']);
                }
                if ($records->contains(fn ($r) => ! isset(self::RESTORABLE[$r->model]))) {
                    throw ValidationException::withMessages(['batch' => 'This delete also changed stock or a balance, so it cannot be restored this way.']);
                }

                foreach ($records as $record) {
                    if ($record->model === Models\OwnerLedgerParty::class) {
                        Models\OwnerLedgerParty::withTrashed()->findOrFail($record->row_id)->restore();
                    } else {
                        $row = new $record->model;
                        $row->setRawAttributes($record->data);
                        $row->incrementing = false; // keeps the old id
                        $row->timestamps = false;
                        $row->save();               // a closed Day Book stops it here
                    }
                    $record->update(['restored_at' => now()]);
                }
            });
        } catch (QueryException) {
            throw ValidationException::withMessages(['batch' => 'It cannot be restored: what it belongs to is deleted too (restore that first), or it was entered again.']);
        }
    }
}
