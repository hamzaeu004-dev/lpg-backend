<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicle\SaveVehicleExpenseRequest;
use App\Http\Requests\Vehicle\SaveVehicleIncomeRequest;
use App\Http\Requests\Vehicle\SaveVehicleRequest;
use App\Http\Requests\Vehicle\VehicleReceiptRequest;
use App\Models\Vehicle;
use App\Models\VehicleExpense;
use App\Models\VehicleIncome;
use App\Models\VehicleReceipt;
use App\Services\VehicleService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Vehicles of the business and their expenses (fuel, repair, documents, driver salary).
 * Separate from the shop: nothing here goes into the Day Book, cash or the Expense page.
 */
class VehicleController extends Controller
{
    public function __construct(private VehicleService $vehicles)
    {
    }

    public function index(): JsonResponse
    {
        try {
            $vehicles = Vehicle::with('expenses', 'incomes.receipts')
                ->orderByDesc('status')
                ->orderBy('name')
                ->get()
                ->map(fn ($v) => $this->vehicles->details($v));

            return response()->json([
                'status' => true,
                'message' => 'Vehicles retrieved successfully.',
                'data' => $vehicles,
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch vehicles.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** One vehicle with all its jobs, receipts and expenses, newest first */
    public function show($id): JsonResponse
    {
        try {
            $vehicle = Vehicle::with('expenses.creator:id,name', 'expenses.branch:id,name', 'incomes.receipts.branch:id,name')->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Vehicle retrieved successfully.',
                'data' => $this->vehicles->details($vehicle) + [
                    'expenses' => $vehicle->expenses->values(),
                    'incomes' => $vehicle->incomes->values(),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Vehicle not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch the vehicle.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(SaveVehicleRequest $request): JsonResponse
    {
        try {
            $vehicle = Vehicle::create($request->vehicleData() + ['created_by' => $request->user()->id]);

            return response()->json([
                'status' => true,
                'message' => 'Vehicle saved.',
                'data' => ['id' => $vehicle->id],
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the vehicle.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(SaveVehicleRequest $request, $id): JsonResponse
    {
        try {
            Vehicle::findOrFail($id)->update($request->vehicleData());

            return response()->json([
                'status' => true,
                'message' => 'Vehicle updated.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Vehicle not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update the vehicle.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Only a vehicle without expenses and earnings can be deleted. Others are marked "not in use". */
    public function destroy($id): JsonResponse
    {
        try {
            $vehicle = Vehicle::findOrFail($id);

            if ($vehicle->expenses()->exists() || $vehicle->incomes()->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This vehicle has expenses or earnings, so it cannot be deleted. Mark it as not in use instead.',
                ], 422);
            }

            $vehicle->delete();

            return response()->json([
                'status' => true,
                'message' => 'Vehicle deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Vehicle not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the vehicle.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function storeExpense(SaveVehicleExpenseRequest $request, $vehicleId): JsonResponse
    {
        try {
            $vehicle = Vehicle::findOrFail($vehicleId);
            $expense = $vehicle->expenses()->create($request->expenseData() + ['created_by' => $request->user()->id]);

            return response()->json([
                'status' => true,
                'message' => 'Expense saved.',
                'data' => ['id' => $expense->id],
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Vehicle not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function updateExpense(SaveVehicleExpenseRequest $request, $id): JsonResponse
    {
        try {
            VehicleExpense::findOrFail($id)->update($request->expenseData());

            return response()->json([
                'status' => true,
                'message' => 'Expense updated.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Expense not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update the expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroyExpense($id): JsonResponse
    {
        try {
            VehicleExpense::findOrFail($id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Expense deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Expense not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function storeIncome(SaveVehicleIncomeRequest $request, $vehicleId): JsonResponse
    {
        try {
            $vehicle = Vehicle::findOrFail($vehicleId);

            $income = DB::transaction(function () use ($request, $vehicle) {
                $income = $vehicle->incomes()->create($request->incomeData() + ['created_by' => $request->user()->id]);

                if ((float) $request->validated('received') > 0) {
                    $income->receipts()->create([
                        'branch_id' => $request->validated('branch_id'),
                        'amount' => $request->validated('received'),
                        'payment_date' => $request->validated('income_date'),
                        'payment_method' => $request->validated('payment_method'),
                        'created_by' => $request->user()->id,
                    ]);
                }

                $this->saveTripExpenses($income, $request);

                return $income;
            });

            return response()->json([
                'status' => true,
                'message' => 'Earning saved.',
                'data' => ['id' => $income->id],
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Vehicle not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the earning.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function updateIncome(SaveVehicleIncomeRequest $request, $id): JsonResponse
    {
        try {
            $income = VehicleIncome::with('receipts')->findOrFail($id);
            $received = (float) $income->receipts->sum('amount');

            if ((float) $request->validated('total_amount') < $received) {
                throw ValidationException::withMessages(['total_amount' => 'Rs '.number_format($received).' is already received, so the total cannot be less.']);
            }

            DB::transaction(function () use ($income, $request) {
                $oldDate = $income->income_date->toDateString();
                $income->update($request->incomeData());
                $this->saveTripExpenses($income, $request, $oldDate);
            });

            return response()->json([
                'status' => true,
                'message' => 'Earning updated.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Earning not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update the earning.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroyIncome($id): JsonResponse
    {
        try {
            // The receipts and trip expenses are deleted one by one so a closed Day Book stops it
            DB::transaction(function () use ($id) {
                $income = VehicleIncome::with('receipts')->findOrFail($id);
                $income->receipts->each->delete();
                $income->expenses->each->delete();
                $income->delete();
            });

            return response()->json([
                'status' => true,
                'message' => 'Earning deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Earning not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the earning.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /** Makes the saved expenses of a trip the same as the rows sent from the trip form */
    private function saveTripExpenses(VehicleIncome $income, SaveVehicleIncomeRequest $request, ?string $oldDate = null): void
    {
        $data = $request->validated();
        $saved = $income->expenses()->get()->keyBy('id');

        // No list sent: only a new trip date moves the saved expenses
        $rows = $data['expenses'] ?? $saved->map->only(['id', 'kind', 'amount', 'title', 'litres'])->values()->all();
        $kept = [];

        foreach ($rows as $row) {
            $fields = [
                'kind' => $row['kind'],
                'amount' => $row['amount'],
                'title' => $row['title'] ?? null,
                'litres' => $row['kind'] === 'fuel' ? ($row['litres'] ?? null) : null,
            ];
            // Not sent (an older screen) = the saved meter stays
            if (array_key_exists('meter_reading', $row) || $row['kind'] !== 'fuel') {
                $fields['meter_reading'] = $row['kind'] === 'fuel' ? $row['meter_reading'] : null;
            }

            if (! empty($row['id'])) {
                $expense = $saved->get($row['id']);
                if (! $expense) {
                    throw ValidationException::withMessages(['expenses' => 'This expense was already removed. Please open the trip again.']);
                }
                $kept[] = $expense->id;
                // It moves with the trip date; one that was added on another day keeps its day
                if ($expense->expense_date->toDateString() === $oldDate) {
                    $fields['expense_date'] = $data['income_date'];
                }
                // Only a changed row is saved, so an untouched one of a closed day does not stop the edit
                $expense->fill($fields);
                if ($expense->isDirty()) {
                    $expense->save();
                }

                continue;
            }

            $income->expenses()->create($fields + [
                'vehicle_id' => $income->vehicle_id,
                'expense_date' => $data['income_date'],
                'branch_id' => $data['branch_id'],
                'payment_method' => $data['payment_method'],
                'created_by' => $request->user()->id,
            ]);
        }

        $saved->except($kept)->each->delete();
    }

    public function receive(VehicleReceiptRequest $request, $incomeId): JsonResponse
    {
        try {
            DB::transaction(function () use ($request, $incomeId) {
                $income = VehicleIncome::lockForUpdate()->findOrFail($incomeId);
                $due = round((float) $income->total_amount - (float) $income->receipts()->sum('amount'), 2);

                if ((float) $request->validated('amount') > $due) {
                    throw ValidationException::withMessages(['amount' => 'Only Rs '.number_format($due).' is left to receive.']);
                }

                $income->receipts()->create($request->validated() + ['created_by' => $request->user()->id]);
            });

            return response()->json([
                'status' => true,
                'message' => 'Money received.',
            ], 201);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Earning not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to save the money.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroyReceipt($id): JsonResponse
    {
        try {
            VehicleReceipt::findOrFail($id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Receipt deleted.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Receipt not found.',
            ], 404);

        } catch (ValidationException $e) {
            // e.g. the Day Book of that day is closed
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete the receipt.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
