@extends('layouts.core')
@section('title', 'Member Exit Settlement')

@section('content')
<div class="pagetitle d-flex justify-content-between align-items-center">
    <div><h1>Member Exit Settlement</h1><div class="text-muted">{{ $memberExit->request_number }}</div></div>
    <a class="btn btn-light" href="{{ route('member_exits.index') }}">Back to Exit Cases</a>
</div>
<section class="section">
    <div class="card"><div class="card-body pt-3">
        <div class="row g-3 mb-3">
            <div class="col-md-4"><strong>Member</strong><div>{{ $memberExit->member->full_name }} ({{ $memberExit->member->membership_number }})</div></div>
            <div class="col-md-4"><strong>Notice received</strong><div>{{ optional($memberExit->notice_received_on)->format('d M Y') }}</div></div>
            <div class="col-md-4"><strong>Status</strong><div>{{ ucwords(str_replace('_', ' ', $memberExit->status)) }}</div></div>
            <div class="col-md-4"><strong>Eligible date</strong><div>{{ optional($memberExit->eligible_on)->format('d M Y') ?: 'Not cleared' }}</div></div>
            <div class="col-md-4"><strong>Refund estimate</strong><div>KES {{ number_format($memberExit->settlement_amount, 2) }}</div></div>
            <div class="col-md-4"><strong>Reason</strong><div>{{ $memberExit->reason ?: '—' }}</div></div>
        </div>
        <h5>Savings accounts and clearance</h5>
        @php
            $eligibleAccounts = $accounts->filter(fn ($account) => optional($account->savingsProduct)->refundable_on_member_exit);
            $eligibleTotal = round((float) $eligibleAccounts->sum(fn ($account) => max(0, (float) $account->ledger_balance)), 2);
            $heldTotal = round((float) $eligibleAccounts->sum('held_balance'), 2);
            $excludedTotal = round((float) $accounts->reject(fn ($account) => optional($account->savingsProduct)->refundable_on_member_exit)->sum(fn ($account) => max(0, (float) $account->ledger_balance)), 2);
        @endphp
        <div class="row g-3 mb-3">
            <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Eligible refundable balances</div><strong>KES {{ number_format($eligibleTotal, 2) }}</strong></div></div>
            <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Held on eligible accounts</div><strong>KES {{ number_format($heldTotal, 2) }}</strong></div></div>
            <div class="col-md-4"><div class="border rounded p-3"><div class="text-muted small">Balances outside exit refund</div><strong>KES {{ number_format($excludedTotal, 2) }}</strong></div></div>
        </div>
        <p class="small text-muted">Refund estimate is the sum of eligible account ledger balances. Clearance requires holds and other outstanding items to be resolved before approval.</p>
        <div class="table-responsive"><table class="table"><thead><tr><th>Account</th><th>Product</th><th>Status</th><th>Ledger balance</th><th>Held</th><th>Eligible refund</th></tr></thead><tbody>
        @foreach($accounts as $account)
            @php($eligible = optional($account->savingsProduct)->refundable_on_member_exit)
            <tr><td>{{ $account->account_number }}</td><td>{{ optional($account->savingsProduct)->name ?: '—' }}</td><td>{{ ucfirst($account->status) }}</td><td>KES {{ number_format($account->ledger_balance, 2) }}</td><td>KES {{ number_format($account->held_balance, 2) }}</td><td>{{ $eligible ? 'KES ' . number_format(max(0, (float) $account->ledger_balance), 2) : 'Excluded' }}</td></tr>
        @endforeach
        </tbody></table></div>

        @if($memberExit->clearance_notes)<div class="alert alert-info"><strong>Clearance notes:</strong> {{ $memberExit->clearance_notes }}</div>@endif
        @if($memberExit->decision_reason)<div class="alert alert-warning"><strong>Decision:</strong> {{ $memberExit->decision_reason }}</div>@endif

        @if(in_array($memberExit->status, ['pending_clearance', 'pending_approval'], true))
            <form method="POST" action="{{ route('member_exits.clear', $memberExit) }}" class="border rounded p-3 mb-3">
                @csrf
                <label class="form-label" for="clearance_notes">Clearance review notes</label>
                <textarea class="form-control mb-3" id="clearance_notes" name="clearance_notes" rows="3" required>{{ old('clearance_notes') }}</textarea>
                <p class="small text-muted">Saving this review checks account holds, pending withdrawals, outstanding loans, guarantees, eligible products, balances, and product notice periods.</p>
                <button class="btn btn-outline-primary" type="submit">{{ $memberExit->status === 'pending_clearance' ? 'Complete Clearance Review' : 'Re-run Clearance Review' }}</button>
            </form>
        @endif

        @if($memberExit->status === 'pending_approval')
            <form method="POST" action="{{ route('member_exits.approve', $memberExit) }}" class="border rounded p-3 mb-3">
                @csrf
                <h5>Approve full-balance deposit refund</h5>
                <div class="row g-3">
                    <div class="col-md-4"><label class="form-label">Payment method</label><select class="form-select" name="payment_method" id="exit_payment_method" required><option value="cash">Cash</option><option value="mobile_money">Mobile money</option><option value="bank_transfer">Bank transfer</option><option value="cheque">Cheque</option></select></div>
                    <div class="col-md-4"><label class="form-label">Mobile money number</label><input class="form-control" name="mobile_money_number"></div>
                    <div class="col-md-4"><label class="form-label">Bank name</label><input class="form-control" name="bank_name"></div>
                    <div class="col-md-4"><label class="form-label">Bank account number</label><input class="form-control" name="bank_account_number"></div>
                    <div class="col-md-4"><label class="form-label">Cheque number</label><input class="form-control" name="cheque_number"></div>
                </div>
                <div class="alert alert-warning mt-3 mb-3">This will generate {{ $eligibleAccounts->filter(fn ($account) => (float) $account->ledger_balance > 0)->count() }} withdrawal request(s): KES {{ number_format($eligibleTotal, 2) }} total, with no exit deduction. Each request must still be approved and paid through the savings withdrawal workflow.</div>
                <button class="btn btn-primary" type="submit">Approve Settlement</button>
            </form>
        @endif

        @if($memberExit->withdrawals->isNotEmpty())
            <h5>Generated withdrawal requests</h5>
            <ul>@foreach($memberExit->withdrawals as $withdrawal)<li><a href="{{ route('savings_withdrawals.show', $withdrawal->id) }}">{{ $withdrawal->request_number }}</a> — KES {{ number_format($withdrawal->amount, 2) }} — {{ ucfirst($withdrawal->status) }}</li>@endforeach</ul>
        @endif

        <h5 class="mt-4">Case history</h5>
        <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Event</th><th>Amount</th><th>Details</th></tr></thead><tbody>
            @foreach($memberExit->events as $event)
                @php($eventDetails = json_decode($event->details, true) ?: [])
                <tr><td>{{ $event->created_at->format('d M Y H:i') }}</td><td>{{ ucwords(str_replace('_', ' ', $event->event_type)) }}</td><td>{{ is_null($event->settlement_amount) ? '—' : 'KES ' . number_format($event->settlement_amount, 2) }}</td><td>{{ collect($eventDetails)->except('accounts')->map(fn($value, $key) => $key . ': ' . (is_array($value) ? json_encode($value) : $value))->implode(' · ') ?: '—' }}</td></tr>
            @endforeach
        </tbody></table></div>

        @if(in_array($memberExit->status, ['pending_clearance', 'pending_approval'], true))
            <form method="POST" action="{{ route('member_exits.reject', $memberExit) }}" class="border-top pt-3" onsubmit="return confirm('Reject this member exit case?')">
                @csrf
                <label class="form-label" for="decision_reason">Rejection reason</label>
                <textarea class="form-control mb-2" id="decision_reason" name="decision_reason" rows="2" required></textarea>
                <button class="btn btn-outline-danger" type="submit">Reject Exit Case</button>
            </form>
        @endif
    </div></div>
</section>
@endsection
