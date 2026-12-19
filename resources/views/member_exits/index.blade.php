@extends('layouts.core')
@section('title', 'Member Exit Settlements')

@section('content')
<div class="pagetitle d-flex justify-content-between align-items-center">
    <div><h1>Member Exit Settlements</h1><nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="{{ route('home') }}">Home</a></li><li class="breadcrumb-item active">Member Exits</li></ol></nav></div>
    <a class="btn btn-primary" href="{{ route('member_exits.create') }}"><i class="bi bi-plus-circle me-1"></i>Record Exit Notice</a>
</div>
<section class="section">
    <div class="card"><div class="card-body pt-3">
        <div class="table-responsive"><table class="table datatable align-middle">
            <thead><tr><th>Case</th><th>Member</th><th>Notice Received</th><th>Eligible Date</th><th>Settlement</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach($exitRequests as $exit)
                <tr>
                    <td>{{ $exit->request_number }}</td>
                    <td>{{ $exit->member->full_name }}<div class="small text-muted">{{ $exit->member->membership_number }}</div></td>
                    <td>{{ optional($exit->notice_received_on)->format('d M Y') }}</td>
                    <td>{{ optional($exit->eligible_on)->format('d M Y') ?: '—' }}</td>
                    <td>KES {{ number_format($exit->settlement_amount, 2) }}</td>
                    <td><span class="badge bg-secondary">{{ ucwords(str_replace('_', ' ', $exit->status)) }}</span></td>
                    <td><a class="btn btn-sm btn-outline-primary" href="{{ route('member_exits.show', $exit) }}">Open</a></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        {{ $exitRequests->links() }}
    </div></div>
</section>
@endsection
