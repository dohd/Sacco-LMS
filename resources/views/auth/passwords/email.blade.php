@extends('auth.passwords.layout')

@section('title', 'Forgot Password')
@section('subtitle', 'Enter your email address to request a password reset link.')

@section('form-content')
<form method="POST" action="{{ route('password.email') }}" class="row g-3 js-disable-on-submit">
    @csrf
    <div class="col-12">
        <label for="email" class="form-label">Email</label>
        <div class="input-group has-validation">
            <span class="input-group-text">@</span>
            <input id="email" type="email" name="email" value="{{ old('email') }}"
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
        <button class="btn btn-primary w-100" type="submit">Send reset link</button>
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
            $(this).find('button[type="submit"]').prop('disabled', true).text('Sending...');
        });
    });
</script>
@endsection
