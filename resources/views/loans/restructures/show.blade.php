@extends('layouts.core')

@section('title', 'Loan Restructuring Summary')

@section('content')
@php
    $money = fn ($value) => number_format((float) $value, 2);
    $recordedTotal = (float) $restructure->principal_balance
        + (float) $restructure->interest_balance
        + (float) $restructure->fees_balance
        + (float) $restructure->penalty_balance;
    $forecastInterest = (float) $schedules->sum(fn ($schedule) => $schedule->future_interest_due !== null
        ? $schedule->future_interest_due
        : $schedule->interest_due);
    $forecastInstallments = (float) $schedules->sum('installment_amount');
@endphp

<div class="pagetitle d-flex justify-content-between align-items-center">
    <div>
        <h1>Loan Restructuring Summary</h1>
        <div class="text-muted">{{ $restructure->loan->loan_number }} · {{ $restructure->loan->member->full_name }}</div>
    </div>
    <a class="btn btn-light" href="{{ route('loans.show', $restructure->loan) }}">Back to Loan</a>
</div>

<section class="section">
    <div class="card"><div class="card-body pt-3">
        <div class="alert alert-info">
            This summary shows the balances recorded when the schedule was restructured. The loan balance components were carried into a new repayment plan; the restructuring itself did not record a payment or reduce principal.
        </div>

        <h5>Balance carried into the restructuring</h5>
        <div class="row g-3 mb-4">
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Principal</div><strong>KES {{ $money($restructure->principal_balance) }}</strong></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Interest balance after restructure</div><strong>KES {{ $money($restructure->interest_balance) }}</strong><div class="small text-muted">Carried interest plus interest in the new schedule</div></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Fees</div><strong>KES {{ $money($restructure->fees_balance) }}</strong></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Penalties</div><strong>KES {{ $money($restructure->penalty_balance) }}</strong></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Recorded component total</div><strong>KES {{ $money($recordedTotal) }}</strong><div class="small text-muted">Sum of the four recorded components above</div></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Monthly installment</div><strong>KES {{ $money($restructure->installment_amount) }}</strong></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Remaining installments</div><strong>{{ $restructure->remaining_months }}</strong></div></div>
            <div class="col-md-3"><div class="border rounded p-3 h-100"><div class="text-muted small">Effective date / first due date</div><strong>{{ dateFormat($restructure->effective_date, 'd M Y') }} / {{ dateFormat($restructure->first_repayment_date, 'd M Y') }}</strong></div></div>
        </div>

        <div class="row g-3 mb-4">
            <div class="col-md-4"><strong>Previous loan status</strong><div>{{ ucfirst(str_replace('_', ' ', $restructure->previous_status)) }}</div></div>
            <div class="col-md-4"><strong>Initiated by</strong><div>{{ optional($restructure->performedBy)->name ?: 'User #' . $restructure->performed_by }}</div></div>
            <div class="col-md-4"><strong>Reason</strong><div>{{ $restructure->reason }}</div></div>
        </div>

        @if($isLatest)
            <h5>Current active schedule</h5>
            <p class="small text-muted">These are the active schedule rows currently attached to the loan. Payments or later adjustments may have changed their outstanding amounts since this restructuring.</p>
            <div class="row g-3 mb-3">
                <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Scheduled interest total</div><strong>KES {{ $money($forecastInterest) }}</strong></div></div>
                <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Scheduled installment total</div><strong>KES {{ $money($forecastInstallments) }}</strong></div></div>
                <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Schedule rows shown</div><strong>{{ $schedules->count() }}</strong></div></div>
            </div>
            <div class="table-responsive"><table class="table table-sm">
                <thead><tr><th>Installment</th><th>Due date</th><th>Principal</th><th>Interest</th><th>Fees</th><th>Penalty</th><th>Installment due</th><th>Outstanding</th><th>Status</th></tr></thead>
                <tbody>
                @forelse($schedules as $schedule)
                    <tr>
                        <td>{{ $schedule->installment_number }}</td><td>{{ dateFormat($schedule->due_date, 'd M Y') }}</td>
                        <td>KES {{ $money($schedule->principal_due) }}</td><td>KES {{ $money($schedule->interest_due) }}</td>
                        <td>KES {{ $money($schedule->fees_due) }}</td><td>KES {{ $money($schedule->penalty_due) }}</td>
                        <td>KES {{ $money($schedule->installment_amount) }}</td><td>KES {{ $money($schedule->outstanding_amount) }}</td>
                        <td>{{ ucfirst(str_replace('_', ' ', $schedule->status)) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-muted">No active schedule rows remain.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        @else
            <div class="alert alert-secondary mb-0">A later restructuring exists, so this page shows the historical recorded summary only. View the loan for its current active schedule.</div>
        @endif
    </div></div>
</section>
@endsection
