@extends('layouts.core')
@section('title', 'View | Loan Repayments')

@section('content')
    @include('loan_repayments.partial.header')
    @php
        $scheduledPrincipal = (float) $loanRepayment->allocations->sum('principal_allocated');
        $principalPrepayment = max(0, round((float) $loanRepayment->principal_amount - $scheduledPrincipal, 2));
        $activePaymentAmount = $loanRepayment->status === 'confirmed'
            ? max(0, (float) $loanRepayment->amount_paid - (float) $loanRepayment->unallocated_amount)
            : 0;
        $balanceAfterPaymentAmountOnly = $loanBalanceBefore !== null
            ? max(0, (float) $loanBalanceBefore - $activePaymentAmount)
            : null;
        $scheduleBalanceAdjustment = $balanceAfterPaymentAmountOnly !== null && $loanBalanceAfter !== null
            ? round((float) $loanBalanceAfter - $balanceAfterPaymentAmountOnly, 2)
            : null;
        $oldScheduleRows = collect(data_get($loanRepayment->schedule_recalculation_snapshot, 'old_schedules', []));
        $oldFutureInterestTotal = $oldScheduleRows->sum(function ($schedule) {
            return data_get($schedule, 'future_interest_due') !== null
                ? (float) data_get($schedule, 'future_interest_due')
                : (float) data_get($schedule, 'interest_due', 0);
        });
        $newFutureInterestTotal = $recalculatedSchedules->sum(function ($schedule) {
            return $schedule->future_interest_due !== null
                ? (float) $schedule->future_interest_due
                : (float) $schedule->interest_due;
        });
    @endphp
    <div class="container-fluid">
        {{-- Header --}}
        <div class="d-flex justify-content-between align-items-center mb-4">
            <div class="d-flex gap-2">

                @if($loanRepayment->status === 'pending' && userCan('confirm-repayment'))
                    <a href="{{ route('loan_repayments.edit', $loanRepayment->id) }}"
                       class="btn btn-primary">
                        <i class="fa fa-edit"></i> Edit
                    </a>
                    <form method="POST"
                          action="{{ route('loan_repayments.confirm', $loanRepayment->id) }}"
                          class="d-inline">
                        @csrf
                        <button type="submit"
                                class="btn btn-success"
                                onclick="return confirm('Confirm and allocate this repayment?')">
                            <i class="fa fa-check"></i> Confirm
                        </button>
                    </form>
                @endif
                @if($loanRepayment->status === 'confirmed' && userCan('reverse-repayment'))
                    <button type="button"
                            class="btn btn-danger"
                            data-bs-toggle="modal"
                            data-bs-target="#reverseModal">
                        <i class="fa fa-undo"></i> Reverse
                    </button>
                @endif
            </div>
        </div>
        {{-- Status --}}
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <h5 class="mb-1">
                            {{ $loanRepayment->repayment_number }}
                        </h5>
                        <div class="text-muted">
                            Payment received on
                            {{ dateFormat($loanRepayment->payment_date, 'd M Y') }}
                        </div>
                    </div>
                    <div class="col-md-4 text-md-end">
                        @php
                            $statusClass = [
                                'pending' => 'warning',
                                'confirmed' => 'success',
                                'failed' => 'danger',
                                'reversed' => 'dark',
                            ][$loanRepayment->status] ?? 'secondary';
                        @endphp
                        <span class="badge bg-{{ $statusClass }} fs-6 px-3 py-2">
                            {{ ucfirst($loanRepayment->status) }}
                        </span>
                    </div>
                </div>
            </div>
        </div>
        @if($loanRepayment->is_early_settlement)
            <div class="alert alert-info mb-4">
                <strong>Early loan settlement.</strong>
                Future interest waived: KES {{ number_format($loanRepayment->interest_waived, 2) }}.
            </div>
        @endif
        {{-- Payment Summary --}}
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">
                            Amount Paid
                        </div>
                        <h4 class="mb-0">
                            KES {{ number_format($loanRepayment->amount_paid, 2) }}
                        </h4>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">
                            Principal
                        </div>
                        <h4 class="mb-0 text-primary">
                            KES {{ number_format($loanRepayment->principal_amount, 2) }}
                        </h4>
                    </div>
                </div>
            </div>
            <div class="col-md-2">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">
                            Interest
                        </div>
                        <h5 class="mb-0">
                            KES {{ number_format($loanRepayment->interest_amount, 2) }}
                        </h5>
                    </div>
                </div>
            </div>
            <div class="col-md-2">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">
                            Fees
                        </div>
                        <h5 class="mb-0">
                            KES {{ number_format($loanRepayment->fees_amount, 2) }}
                        </h5>
                    </div>
                </div>
            </div>
            <div class="col-md-2">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">
                            Penalty
                        </div>
                        <h5 class="mb-0">
                            KES {{ number_format($loanRepayment->penalty_amount, 2) }}
                        </h5>
                    </div>
                </div>
            </div>
        </div>
        {{-- Member / Loan Information --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white">
                <h6 class="mb-0">
                    Member & Loan Information
                </h6>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Member
                        </label>
                        <div class="fw-semibold">
                            {{ optional($loanRepayment->member)->full_name ?? '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Loan Number
                        </label>
                        <div class="fw-semibold">
                            {{ optional($loanRepayment->loan)->loan_number ?? '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Payment Method
                        </label>
                        <div>
                            {{ ucwords(str_replace('_', ' ', $loanRepayment->payment_method)) }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Ledger Account
                        </label>
                        <div>
                            @if($loanRepayment->depositAccount)
                                {{ $loanRepayment->depositAccount->code }} - {{ $loanRepayment->depositAccount->name }}
                            @elseif($loanRepayment->payment_method === 'account_credit')
                                Member savings control
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Payment Date
                        </label>
                        <div>
                            {{ dateFormat($loanRepayment->payment_date, 'd M Y') }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Value Date
                        </label>
                        <div>
                            {{ $loanRepayment->value_date
                                ? dateFormat($loanRepayment->value_date, 'd M Y')
                                : '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Transaction Reference
                        </label>
                        <div>
                            {{ $loanRepayment->transaction_reference ?: '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Receipt Number
                        </label>
                        <div>
                            {{ $loanRepayment->receipt_number ?: '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Payer
                        </label>
                        <div>
                            {{ $loanRepayment->payer_name ?: '—' }}
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="text-muted small">
                            Payer Phone
                        </label>
                        <div>
                            {{ $loanRepayment->payer_phone ?: '—' }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
        {{-- Allocation Summary --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white d-flex justify-content-between">
                <h6 class="mb-0">
                    Repayment Allocation
                </h6>
                <span class="text-muted">
                    @if(optional($loanRepayment->loan)->is_opening_balance && $loanRepayment->allocations->isEmpty())
                        Opening balance allocation
                    @else
                        {{ $loanRepayment->allocations->count() }} schedule(s)
                    @endif
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Installment</th>
                            <th>Due Date</th>
                            <th class="text-end">Principal</th>
                            <th class="text-end">Interest</th>
                            <th class="text-end">Fees</th>
                            <th class="text-end">Penalty</th>
                            <th class="text-end">Total</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($loanRepayment->allocations as $allocation)
                            <tr>
                                <td>
                                    #{{ optional($allocation->schedule)->installment_number ?? '—' }}
                                </td>
                                <td>
                                    {{ optional($allocation->schedule)->due_date
                                        ? dateFormat($allocation->schedule->due_date, 'd M Y')
                                        : '—' }}
                                </td>
                                <td class="text-end">
                                    {{ number_format($allocation->principal_allocated, 2) }}
                                </td>
                                <td class="text-end">
                                    {{ number_format($allocation->interest_allocated, 2) }}
                                </td>
                                <td class="text-end">
                                    {{ number_format($allocation->fees_allocated, 2) }}
                                </td>
                                <td class="text-end">
                                    {{ number_format($allocation->penalty_allocated, 2) }}
                                </td>
                                <td class="text-end fw-semibold">
                                    {{ number_format($allocation->total_allocated, 2) }}
                                </td>
                                <td>
                                    @if($allocation->status === 'active')
                                        <span class="badge bg-success">
                                            Active
                                        </span>
                                    @else
                                        <span class="badge bg-danger">
                                            Reversed
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8"
                                    class="text-center text-muted py-4">
                                    @if(optional($loanRepayment->loan)->is_opening_balance && $loanRepayment->allocations->isEmpty())
                                        @if($loanRepayment->status === 'confirmed')
                                            This opening balance repayment was allocated directly to the loan balances; no historical schedule was fabricated.
                                        @else
                                            When confirmed, this opening balance repayment will apply directly to the loan balances without a historical schedule.
                                        @endif
                                    @else
                                        No repayment allocations yet.
                                    @endif
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if($loanRepayment->allocations->isNotEmpty())
                        <tfoot class="table-light">
                            <tr>
                                <th colspan="2">
                                    Total
                                </th>
                                <th class="text-end">
                                    {{ number_format($loanRepayment->allocations->sum('principal_allocated'), 2) }}
                                </th>
                                <th class="text-end">
                                    {{ number_format($loanRepayment->allocations->sum('interest_allocated'), 2) }}
                                </th>
                                <th class="text-end">
                                    {{ number_format($loanRepayment->allocations->sum('fees_allocated'), 2) }}
                                </th>
                                <th class="text-end">
                                    {{ number_format($loanRepayment->allocations->sum('penalty_allocated'), 2) }}
                                </th>
                                <th class="text-end">
                                    {{ number_format($loanRepayment->allocations->sum('total_allocated'), 2) }}
                                </th>
                                <th></th>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
        @if(in_array($loanRepayment->status, ['confirmed', 'reversed'], true))
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <div class="row g-3 align-items-center">
                        <div class="col-md-6">
                            <div class="text-muted small">
                                {{ $loanRepayment->status === 'reversed' ? 'Reversed extra principal' : 'Extra principal applied' }}
                            </div>
                            <h5 class="mb-1 text-primary">KES {{ number_format($principalPrepayment, 2) }}</h5>
                            <div class="small text-muted">
                                @if($loanRepayment->status === 'reversed')
                                    This amount was applied directly to the loan balance before the repayment was reversed.
                                @else
                                    Applied directly to the loan balance; it does not appear as an installment allocation above.
                                @endif
                            </div>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <div class="text-muted small">Balance movement</div>
                            @if($loanRepayment->status === 'confirmed' && $loanBalanceBefore !== null && $balanceAfterPaymentAmountOnly !== null && $loanBalanceAfter !== null)
                                <div class="small text-muted">Starting balance</div>
                                <div class="fw-semibold">KES {{ number_format((float) $loanBalanceBefore, 2) }}</div>
                                <div class="small text-muted mt-1">Less payment applied</div>
                                <div class="fw-semibold">− KES {{ number_format($activePaymentAmount, 2) }}</div>
                                <div class="small text-muted mt-1">After payment, before schedule update</div>
                                <div class="fw-semibold">KES {{ number_format($balanceAfterPaymentAmountOnly, 2) }}</div>
                                <div class="small text-muted mt-1">Schedule / interest adjustment</div>
                                <div class="fw-semibold {{ $scheduleBalanceAdjustment < 0 ? 'text-success' : ($scheduleBalanceAdjustment > 0 ? 'text-warning' : '') }}">
                                    {{ $scheduleBalanceAdjustment < 0 ? '−' : ($scheduleBalanceAdjustment > 0 ? '+' : '') }} KES {{ number_format(abs($scheduleBalanceAdjustment), 2) }}
                                </div>
                                <div class="small text-muted mt-1">Balance after repayment and schedule update</div>
                                <h5 class="mb-0">KES {{ number_format((float) $loanBalanceAfter, 2) }}</h5>
                            @elseif($loanRepayment->status === 'reversed' && $loanBalanceBefore !== null)
                                <h5 class="mb-1">KES {{ number_format((float) $loanBalanceBefore, 2) }}</h5>
                                <div class="small text-muted">The repayment is reversed; its amount is no longer subtracted.</div>
                            @else
                                <div class="text-muted">Balance movement details are unavailable for this repayment.</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endif
        @if($oldScheduleRows->isNotEmpty() && $recalculatedSchedules->isNotEmpty())
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h6 class="mb-1 fw-bold">Schedule before and after principal prepayment</h6>
                    <div class="small text-muted">The future installments on the left were replaced by the recalculated installments on the right.</div>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-xl-6">
                            <h6 class="mb-2">Previous future schedule</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Installment</th>
                                            <th>Due date</th>
                                            <th class="text-end">Principal</th>
                                            <th class="text-end">Interest</th>
                                            <th class="text-end">Total due</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($oldScheduleRows as $schedule)
                                            <tr>
                                                <td>#{{ data_get($schedule, 'installment_number', '—') }}</td>
                                                <td>{{ data_get($schedule, 'due_date') ? dateFormat(data_get($schedule, 'due_date'), 'd M Y') : '—' }}</td>
                                                <td class="text-end">{{ number_format((float) data_get($schedule, 'principal_due', 0), 2) }}</td>
                                                <td class="text-end">{{ number_format((float) data_get($schedule, 'interest_due', 0), 2) }}</td>
                                                <td class="text-end">{{ number_format((float) data_get($schedule, 'total_due', 0), 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot class="table-light fw-semibold">
                                        <tr>
                                            <td colspan="3">Future interest forecast</td>
                                            <td colspan="2" class="text-end">KES {{ number_format($oldFutureInterestTotal, 2) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                        <div class="col-xl-6">
                            <h6 class="mb-2">Recalculated future schedule</h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Installment</th>
                                            <th>Due date</th>
                                            <th class="text-end">Principal</th>
                                            <th class="text-end">Interest</th>
                                            <th class="text-end">Total due</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($recalculatedSchedules as $schedule)
                                            <tr>
                                                <td>#{{ $schedule->installment_number }} <span class="badge bg-secondary">{{ ucfirst($schedule->status) }}</span></td>
                                                <td>{{ dateFormat($schedule->due_date, 'd M Y') }}</td>
                                                <td class="text-end">{{ number_format((float) $schedule->principal_due, 2) }}</td>
                                                <td class="text-end">{{ number_format((float) $schedule->interest_due, 2) }}</td>
                                                <td class="text-end">{{ number_format((float) $schedule->total_due, 2) }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot class="table-light fw-semibold">
                                        <tr>
                                            <td colspan="3">Future interest forecast</td>
                                            <td colspan="2" class="text-end">KES {{ number_format($newFutureInterestTotal, 2) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div class="alert alert-info mt-3 mb-0 py-2">
                        Future interest forecast changed by
                        <strong>{{ $newFutureInterestTotal - $oldFutureInterestTotal < 0 ? '−' : '+' }}KES {{ number_format(abs($newFutureInterestTotal - $oldFutureInterestTotal), 2) }}</strong>
                        when the remaining schedule was rebuilt.
                    </div>
                </div>
            </div>
        @endif
        {{-- Unallocated Amount --}}
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <h6 class="mb-1">
                            Unallocated Amount
                        </h6>
                        <div class="text-muted small">
                            Amount received but not allocated to the
                            loan repayment schedules.
                        </div>
                    </div>
                    <div class="col-md-4 text-md-end">
                        <h5 class="mb-0
                            {{ $loanRepayment->unallocated_amount > 0
                                ? 'text-warning'
                                : 'text-success' }}">
                            KES
                            {{ number_format($loanRepayment->unallocated_amount, 2) }}
                        </h5>
                    </div>
                </div>
            </div>
        </div>
        {{-- Audit Information --}}
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white">
                <h6 class="mb-0">
                    Audit Information
                </h6>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-4">
                        <div class="text-muted small">
                            Recorded By
                        </div>
                        <div>
                            {{ optional($loanRepayment->recordedBy)->name ?? '—' }}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">
                            Created
                        </div>
                        <div>
                            {{ dateFormat($loanRepayment->created_at, 'd M Y H:i') }}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">
                            Last Updated
                        </div>
                        <div>
                            {{ dateFormat($loanRepayment->updated_at, 'd M Y H:i') }}
                        </div>
                    </div>
                </div>
            </div>
        </div>
        {{-- Reversal Information --}}
        @if($loanRepayment->status === 'reversed')
            <div class="card border-danger shadow-sm mb-4">
                <div class="card-header text-danger bg-white">
                    <h6 class="mb-0">
                        Reversal Information
                    </h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="text-muted small">
                                Reversed By
                            </div>
                            <div>
                                {{ optional($loanRepayment->reversedBy)->name ?? '—' }}
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted small">
                                Reversed At
                            </div>
                            <div>
                                {{ $loanRepayment->reversed_at
                                    ? dateFormat($loanRepayment->reversed_at, 'd M Y H:i')
                                    : '—' }}
                            </div>
                        </div>
                        <div class="col-md-12 mt-3">
                            <div class="text-muted small">
                                Reversal Reason
                            </div>
                            <div>
                                {{ $loanRepayment->reversal_reason ?: '—' }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif
        {{-- Remarks --}}
        @if($loanRepayment->remarks)
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white">
                    <h6 class="mb-0">Remarks</h6>
                </div>
                <div class="card-body">
                    {{ $loanRepayment->remarks }}
                </div>
            </div>
        @endif
    </div>

    {{-- Reverse Modal --}}
    @if($loanRepayment->status === 'confirmed' && userCan('reverse-repayment'))
        <div class="modal fade"
             id="reverseModal"
             tabindex="-1"
             aria-hidden="true">
            <div class="modal-dialog">
                <form method="POST"
                      action="{{ route('loan_repayments.reverse', $loanRepayment->id) }}">
                    @csrf
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">
                                Reverse Loan Repayment
                            </h5>
                            <button type="button"
                                    class="btn-close"
                                    data-bs-dismiss="modal">
                            </button>
                        </div>
                        <div class="modal-body">
                            <div class="alert alert-warning">
                                Reversing this repayment will restore the
                                affected loan balances and repayment schedules.
                                The transaction will not be deleted.
                            </div>
                            <div class="mb-3">
                                <label class="form-label">
                                    Reversal Reason
                                    <span class="text-danger">*</span>
                                </label>
                                <textarea name="reversal_reason"
                                          class="form-control"
                                          rows="4"
                                          required></textarea>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button"
                                    class="btn btn-light"
                                    data-bs-dismiss="modal">
                                Cancel
                            </button>
                            <button type="submit"
                                    class="btn btn-danger">
                                Confirm Reversal
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

@endsection
