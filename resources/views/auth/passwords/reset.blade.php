@extends('auth.passwords.layout')

@section('title', 'Reset Password')
@section('subtitle', 'Choose a new password for your account.')

@section('form-content')
<form method="POST" action="{{ route('password.update') }}" class="row g-3 js-disable-on-submit">
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">

    <div class="col-12">
        <label for="email" class="form-label">Email</label>
        <div class="input-group has-validation">
            <span class="input-group-text">@</span>
            <input id="email" type="email" name="email" value="{{ old('email', $email) }}"
                class="form-control @error('email') is-invalid @enderror"
                autocomplete="email" required autofocus>
            @error('email')
                <div class="invalid-feedback">{{ $message }}</div>
            @else
                <div class="invalid-feedback">Please enter a valid email address.</div>
            @enderror
        </div>
    </div>

    <div class="col-12">
        <label for="password" class="form-label">New password</label>
        <input id="password" type="password" name="password"
            class="form-control @error('password') is-invalid @enderror"
            autocomplete="new-password" required>
        @error('password')
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
    </div>

    <div class="col-12">
        <label for="password_confirmation" class="form-label">Confirm new password</label>
        <input id="password_confirmation" type="password" name="password_confirmation"
            class="form-control" autocomplete="new-password" required>
    </div>

    <div class="col-12">
        <button class="btn btn-primary w-100" type="submit">Reset password</button>
    </div>
    <div class="col-12 text-center">
        <a href="{{ route('login') }}">Back to login</a>
    </div>
</form>
@endsection

@section('scripts')
<script>
    $(function () {
        $('.js-disable-on-submit').on('submit', function () {
            $(this).find('button[type="submit"]').prop('disabled', true).text('Resetting...');
        });
    });
</script>
@endsection
