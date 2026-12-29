<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\StoreCustomerRequest;
use App\Http\Requests\Customers\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\CylinderReturn;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Carbon;
use App\Services\CustomerLedgerService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Throwable;

class CustomerController extends Controller
{
    public function __construct(private CustomerLedgerService $ledger)
    {
    }

    /**
     * Optional filters: /api/customers?type=commercial&month=2026-12&branch_id=2
     * month = which month to count cylinders for (default: current month).
     * branch_id = one branch's customers (a branch user always gets only their own branch).
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(Customer::TYPES)],
            'month' => 'nullable|date_format:Y-m',
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        try {
            $month = Carbon::createFromFormat('Y-m', $filters['month'] ?? now()->format('Y-m'))->startOfMonth();
            $monthRange = [$month->toDateString(), $month->copy()->endOfMonth()->toDateString()];

            // Cylinders the customer took in that month (from cylinder sales), for home or for shop
            $cylindersIn = fn (string $saleFor) => SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereColumn('sales.customer_id', 'customers.id')
                ->where('sale_items.sale_for', $saleFor)
                ->whereBetween('sales.sale_date', $monthRange)
                ->selectRaw('COALESCE(SUM(sale_items.quantity), 0)');

            // Pending empties = our filled cylinders taken but not returned empty yet
            // (not returned at the sale, minus the ones brought back later)
            $notReturnedAtSale = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->whereColumn('sales.customer_id', 'customers.id')
                ->selectRaw('COALESCE(SUM(sale_items.quantity - sale_items.empty_returned), 0)');
            $returnedLater = CylinderReturn::withoutGlobalScope('user_branch') // every branch
                ->whereColumn('cylinder_returns.customer_id', 'customers.id')
                ->selectRaw('COALESCE(SUM(cylinder_returns.quantity), 0)');

            // balance = what each customer owes us (sale bills - payments), calculated in the same query
            $customers = Customer::query()
                ->select('customers.*')
                ->addSelect([
                    'cylinders_home' => $cylindersIn('home'),
                    'cylinders_shop' => $cylindersIn('shop'),
                    'not_returned_at_sale' => $notReturnedAtSale,
                    'returned_later' => $returnedLater,
                ])
                ->with('branch:id,name')
                ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
                ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('customers.branch_id', $id))
                ->withSum(['transactions as total_debit' => fn ($q) => $q->where('type', 'debit')], 'amount')
                ->withSum(['transactions as total_credit' => fn ($q) => $q->where('type', 'credit')], 'amount')
                ->withSum(['transactions as opening_balance' => fn ($q) => $q->where('is_opening', true)], 'amount')
                ->latest()
                ->get()
                ->each(function ($customer) {
                    $customer->setAttribute(
                        'balance',
                        round((float) $customer->total_debit - (float) $customer->total_credit, 2)
                    );
                    unset($customer->total_debit, $customer->total_credit);
                    $customer->opening_balance = round((float) $customer->opening_balance, 2);
                    $customer->cylinders_home = (int) $customer->cylinders_home;
                    $customer->cylinders_shop = (int) $customer->cylinders_shop;

                    // Our cylinders with the customer = issued to keep + pending empties
                    $pending = max(0, (int) $customer->not_returned_at_sale - (int) $customer->returned_later);
                    $customer->setAttribute('pending_empties', $pending);
                    $customer->setAttribute('our_cylinders', (int) $customer->issued_cylinders + $pending);
                    unset($customer->not_returned_at_sale, $customer->returned_later);
                });

            // Record from each customer's latest cylinder sale (2 queries for all customers):
            //   uses_ours = our cylinders they took, gave_us = their cylinders they gave as empties
            $latestSaleIds = Sale::withoutGlobalScope('user_branch')->selectRaw('MAX(id) AS id')->groupBy('customer_id')->pluck('id');
            $latestItems = SaleItem::with([
                    'cylinderSize:id,name,weight',
                    'emptyCylinderSize:id,name,weight',
                    'sale' => fn ($q) => $q->withoutGlobalScope('user_branch')->select('id', 'customer_id', 'sale_date'),
                ])
                ->whereIn('sale_id', $latestSaleIds)
                ->get()
                ->groupBy(fn ($item) => $item->sale->customer_id);

            $customers->each(function ($customer) use ($latestItems) {
                $items = $latestItems->get($customer->id, collect());
                $cylinder = fn ($size, $reg, $qty) => [
                    'cylinder_size' => $size?->name,
                    'weight' => (float) $size?->weight,
                    'regulator_number' => (int) $reg,
                    'quantity' => (int) $qty,
                ];

                $customer->setAttribute('last_sale_date', $items->first()?->sale?->sale_date?->toDateString());
                $customer->setAttribute('uses_ours', $items->map(fn ($i) => $cylinder($i->cylinderSize, $i->regulator_number, $i->quantity))->values());
                $customer->setAttribute('gave_us', $items->where('empty_returned', '>', 0)->map(fn ($i) => $cylinder(
                    $i->emptyCylinderSize ?? $i->cylinderSize,                  // not recorded = same size as sold
                    $i->empty_regulator_number ?? $i->regulator_number,
                    $i->empty_returned
                ))->values());
            });

            return response()->json([
                'status' => true,
                'message' => 'Customers retrieved successfully.',
                'data' => $customers,
                'month' => $month->format('Y-m'), // the month the cylinder counts are for
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch customers.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        try {
            $data = $request->validated();

            // A customer with own cylinders has no issued cylinders and no deposit
            if (($data['cylinder_ownership'] ?? 'own') === 'own') {
                $data['issued_cylinders'] = 0;
                $data['security_deposit'] = 0;
            } else {
                $data['own_regulator'] = null; // the regulator is noted for own cylinders only
            }

            // Old dues are a ledger entry, not a customer column
            $openingBalance = round((float) ($data['opening_balance'] ?? 0), 2);
            unset($data['opening_balance']);

            $customer = DB::transaction(function () use ($data, $openingBalance) {
                $customer = Customer::create($data);
                $this->setOpeningBalance($customer, $openingBalance);

                return $customer;
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer created successfully.',
                'data' => $customer->refresh(),
            ], 201);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to create customer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Customer details with current outstanding balance (amount the customer owes us).
     */
    public function show($id): JsonResponse
    {
        try {
            $customer = Customer::findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Customer retrieved successfully.',
                'data' => [
                    'customer' => $customer,
                    'balance' => $this->ledger->balance($customer->id),
                ],
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch customer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateCustomerRequest $request, $id): JsonResponse
    {
        try {
            $customer = Customer::findOrFail($id);
            $data = $request->validated();

            // Switching to own cylinders clears the issued count and deposit
            if (($data['cylinder_ownership'] ?? null) === 'own') {
                $data['issued_cylinders'] = 0;
                $data['security_deposit'] = 0;
            } elseif (($data['cylinder_ownership'] ?? null) === 'ours') {
                $data['own_regulator'] = null;
            }

            $hasOpening = array_key_exists('opening_balance', $data);
            $openingBalance = round((float) ($data['opening_balance'] ?? 0), 2);
            unset($data['opening_balance']);

            DB::transaction(function () use ($customer, $data, $hasOpening, $openingBalance) {
                $customer->update($data);

                if ($hasOpening) {
                    $this->ledger->lockCustomer($customer->id);
                    $this->setOpeningBalance($customer, $openingBalance);
                    // Payments already taken against the old dues: lowering them must not create an advance
                    $this->ledger->ensureNotNegative($customer->id, 'opening_balance');
                }
            });

            return response()->json([
                'status' => true,
                'message' => 'Customer updated successfully.',
                'data' => $customer,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer not found.',
            ], 404);

        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to update customer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            $customer = Customer::findOrFail($id);

            // A customer with ledger entries cannot be deleted (their account history would be lost)
            if (CustomerTransaction::where('customer_id', $customer->id)->exists()) {
                return response()->json([
                    'status' => false,
                    'message' => 'This customer has account entries and cannot be deleted. Deactivate it instead.',
                ], 422);
            }

            $customer->delete();

            return response()->json([
                'status' => true,
                'message' => 'Customer deleted successfully.',
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Customer not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to delete customer.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Old dues from before the software: one debit row (is_opening) in the customer ledger.
     * 0 removes it. Call inside a DB transaction.
     */
    private function setOpeningBalance(Customer $customer, float $amount): void
    {
        if ($amount <= 0) {
            CustomerTransaction::where('customer_id', $customer->id)->where('is_opening', true)->delete();

            return;
        }

        CustomerTransaction::updateOrCreate(
            ['customer_id' => $customer->id, 'is_opening' => true],
            [
                'type' => 'debit',
                'amount' => $amount,
                'transaction_date' => $customer->created_at?->toDateString() ?? now()->toDateString(),
                'description' => 'Opening balance (old dues)',
            ]
        );
    }
}
