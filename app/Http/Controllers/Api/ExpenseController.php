<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Expenses\StoreExpenseRequest;
use App\Http\Requests\Expenses\UpdateExpenseRequest;
use App\Models\Expense;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Shop expenses (fuel, salary, rent, ...), per branch or general.
 */
class ExpenseController extends Controller
{
    /**
     * Optional filters: branch_id (a branch id, or "general" for expenses not tied to a branch),
     * category, from, to.  Example: /api/expenses?branch_id=4&from=2026-11-01
     */
    public function index(Request $request): JsonResponse
    {
        // Outside try: invalid filters return Laravel's normal 422 response
        $filters = $request->validate([
            'branch_id' => 'nullable|string',
            'category' => 'nullable|string|max:100',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
        ]);

        try {
            $branchFilter = $filters['branch_id'] ?? null;

            $expenses = Expense::with('branch:id,name,code')
                ->when($branchFilter === 'general', fn ($q) => $q->whereNull('branch_id'))
                ->when($branchFilter && $branchFilter !== 'general', fn ($q) => $q->where('branch_id', (int) $branchFilter))
                ->when($filters['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
                ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('expense_date', '>=', $date))
                ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('expense_date', '<=', $date))
                ->orderByDesc('expense_date')
                ->orderByDesc('id')
                ->get();

            return response()->json([
                'status' => true,
                'message' => 'Expenses retrieved successfully.',
                'data' => [
                    'expenses' => $expenses,
                    'summary' => [
                        'total_expenses' => $expenses->count(),
                        'total_amount' => round($expenses->sum('amount'), 2),
                        // Total per category, biggest first
                        'by_category' => $expenses->groupBy('category')
                            ->map(fn ($rows, $category) => [
                                'category' => $category,
                                'count' => $rows->count(),
                                'amount' => round($rows->sum('amount'), 2),
                            ])
                            ->sortByDesc('amount')
                            ->values(),
                    ],
                    // Every category used so far (the frontend adds its default list to this)
                    'categories' => Expense::query()->distinct()->orderBy('category')->pluck('category'),
                ],
            ], 200);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch expenses.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function store(StoreExpenseRequest $request): JsonResponse
    {
        try {
            $expense = Expense::create($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Expense created successfully.',
                'data' => $expense->load('branch:id,name,code'),
            ], 201);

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
                'message' => 'Unable to create expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $expense = Expense::with('branch:id,name,code')->findOrFail($id);

            return response()->json([
                'status' => true,
                'message' => 'Expense retrieved successfully.',
                'data' => $expense,
            ], 200);

        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Expense not found.',
            ], 404);

        } catch (Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Unable to fetch expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function update(UpdateExpenseRequest $request, $id): JsonResponse
    {
        try {
            $expense = Expense::findOrFail($id);
            $expense->update($request->validated());

            return response()->json([
                'status' => true,
                'message' => 'Expense updated successfully.',
                'data' => $expense->load('branch:id,name,code'),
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
                'message' => 'Unable to update expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        try {
            Expense::findOrFail($id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'Expense deleted successfully.',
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
                'message' => 'Unable to delete expense.',
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
