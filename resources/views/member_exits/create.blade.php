@extends('layouts.core')
@section('title', 'Record Member Exit Notice')

@section('content')
<div class="pagetitle"><h1>Record Member Exit Notice</h1></div>
<section class="section"><div class="card"><div class="card-body pt-3">
    <form method="POST" action="{{ route('member_exits.store') }}">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="member_id">Member</label>
            <select class="form-select @error('member_id') is-invalid @enderror" id="member_id" name="member_id" required>
                <option value="">Select active member</option>
                @foreach($members as $member)
                    <option value="{{ $member->id }}" {{ old('member_id') == $member->id ? 'selected' : '' }}>{{ $member->membership_number }} — {{ $member->full_name }}</option>
                @endforeach
            </select>
            @error('member_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-3">
            <label class="form-label" for="notice_received_on">Written notice received on</label>
            <input class="form-control @error('notice_received_on') is-invalid @enderror" type="date" id="notice_received_on" name="notice_received_on" value="{{ old('notice_received_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required>
            @error('notice_received_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="mb-3"><label class="form-label" for="reason">Reason / reference</label><textarea class="form-control" id="reason" name="reason" rows="3">{{ old('reason') }}</textarea></div>
        <a class="btn btn-light" href="{{ route('member_exits.index') }}">Cancel</a>
        <button class="btn btn-primary" type="submit">Record Notice</button>
    </form>
</div></div></section>
@endsection
