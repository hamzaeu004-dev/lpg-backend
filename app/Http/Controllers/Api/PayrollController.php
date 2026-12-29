<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\SaveStaffPaymentRequest;
use App\Http\Requests\Payroll\SaveStaffRequest;
use App\Models\Staff;
use App\Models\StaffPayment;
use App\Services\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Staff, their monthly salary and the advances given to them. */
class PayrollController extends Controller
{
    public function __construct(private PayrollService $payroll) {}

    /** /api/payroll?month=2026-12 (default: this month) */
    public function index(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');

        $staff = Staff::with(['branch:id,name', 'payments'])->orderByDesc('status')->orderBy('name')->get()
            ->map(function (Staff $s) use ($month) {
                $payments = $s->payments;
                $ofMonth = $payments->where('type', StaffPayment::SALARY)->where('salary_month', $month);
                $numbers = $this->payroll->month($s, $ofMonth);

                // Someone who left, or had not joined yet, owes no salary for this month unless some was paid
                $notWorking = ! $s->status || ($s->joined_on && $s->joined_on->format('Y-m') > $month);
                if ($notWorking && $ofMonth->isEmpty()) {
                    $numbers = array_merge($numbers, ['payable' => 0, 'remaining' => 0]);
                }

                return $s->makeHidden('payments')->toArray() + [
                    'month' => $numbers,
                    'advance_balance' => round((float) $payments->where('type', StaffPayment::ADVANCE)->sum('amount')
                        - (float) $payments->sum('advance_deducted'), 2),
                ];
            });

        $sum = fn (string $key) => round($staff->sum(fn ($s) => $s['month'][$key]), 2);

        return response()->json([
            'status' => true,
            'message' => 'Payroll retrieved successfully.',
            'data' => [
                'month' => $month,
                'summary' => [
                    'staff' => $staff->where('status', true)->count(),
                    'payable' => $sum('payable'),
                    'paid' => $sum('paid'),
                    'advance_deducted' => $sum('advance_deducted'),
                    'remaining' => $sum('remaining'),
                    'advance_balance' => round($staff->sum('advance_balance'), 2),
                ],
                'staff' => $staff->values(),
            ],
        ]);
    }

    /** One staff member with every payment, newest first */
    public function show($id): JsonResponse
    {
        $staff = Staff::with('branch:id,name')->findOrFail($id);

        return response()->json([
            'status' => true,
            'message' => 'Staff retrieved successfully.',
            'data' => [
                'staff' => $staff,
                'advance_balance' => $staff->advanceBalance(),
                'payments' => $staff->payments()->with('branch:id,name')
                    ->orderByDesc('payment_date')->orderByDesc('id')->get(),
            ],
        ]);
    }

    public function store(SaveStaffRequest $request): JsonResponse
    {
        $staff = Staff::create($request->validated() + ['created_by' => $request->user()->id]);

        return response()->json(['status' => true, 'message' => 'Staff added successfully.', 'data' => $staff], 201);
    }

    public function update(SaveStaffRequest $request, $id): JsonResponse
    {
        $staff = Staff::findOrFail($id);
        $staff->update($request->validated());

        return response()->json(['status' => true, 'message' => 'Staff updated successfully.', 'data' => $staff]);
    }

    public function destroy($id): JsonResponse
    {
        $staff = Staff::findOrFail($id);

        if ($staff->payments()->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'This staff member has payments, so cannot be deleted. Mark as left instead.',
            ], 422);
        }
        $staff->delete();

        return response()->json(['status' => true, 'message' => 'Staff deleted successfully.']);
    }

    /** Give an advance or pay salary */
    public function pay(SaveStaffPaymentRequest $request, $staffId): JsonResponse
    {
        $data = $request->validated();

        $payment = DB::transaction(function () use ($data, $staffId, $request) {
            // Locked so two payments at the same time cannot pay the same salary twice
            $staff = Staff::whereKey($staffId)->lockForUpdate()->firstOrFail();

            if ($data['type'] === StaffPayment::ADVANCE) {
                $data = array_merge($data, ['salary_month' => null, 'advance_deducted' => 0, 'bonus' => 0, 'deduction' => 0]);
            } else {
                $data = $this->checkSalary($staff, $data);
            }

            return $staff->payments()->create($data + ['created_by' => $request->user()->id]);
        });

        return response()->json([
            'status' => true,
            'message' => $payment->type === StaffPayment::ADVANCE ? 'Advance saved.' : 'Salary saved.',
            'data' => $payment,
        ], 201);
    }

    public function destroyPayment($id): JsonResponse
    {
        DB::transaction(function () use ($id) {
            $payment = StaffPayment::findOrFail($id);
            $staff = Staff::whereKey($payment->staff_id)->lockForUpdate()->firstOrFail();

            // An advance already cut from a salary cannot be removed before that salary
            if ($payment->type === StaffPayment::ADVANCE && round($staff->advanceBalance() - (float) $payment->amount, 2) < 0) {
                throw ValidationException::withMessages([
                    'amount' => 'This advance is already cut from a salary. Delete that salary payment first.',
                ]);
            }
            $payment->delete();
        });

        return response()->json(['status' => true, 'message' => 'Payment deleted successfully.']);
    }

    /** The advance cut cannot be more than the staff owes, and a month cannot be paid more than its salary */
    private function checkSalary(Staff $staff, array $data): array
    {
        $data['advance_deducted'] = round((float) ($data['advance_deducted'] ?? 0), 2);
        $data['bonus'] = round((float) ($data['bonus'] ?? 0), 2);
        $data['deduction'] = round((float) ($data['deduction'] ?? 0), 2);

        if ($data['advance_deducted'] > $staff->advanceBalance()) {
            throw ValidationException::withMessages([
                'advance_deducted' => 'The advance left is only Rs '.number_format($staff->advanceBalance()).'.',
            ]);
        }

        $before = $this->payroll->month($staff, $this->payroll->monthPayments($staff, $data['salary_month']));
        // The first payment of a month takes today's rate, later ones keep it
        $data['monthly_salary'] = $before['salary'];

        $left = round($before['payable'] - $before['paid'] - $before['advance_deducted'] + $data['bonus'] - $data['deduction'], 2);
        $now = round((float) $data['amount'] + $data['advance_deducted'], 2);

        if ($now <= 0 && $data['deduction'] <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount paid or the advance to cut.']);
        }
        if ($now > $left) {
            throw ValidationException::withMessages([
                'amount' => 'Only Rs '.number_format(max(0, $left)).' is left for this month.',
            ]);
        }

        return $data;
    }
}
