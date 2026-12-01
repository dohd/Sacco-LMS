@extends('auth.passwords.layout')

@section('title', 'Confirm Password')
@section('subtitle', 'Please confirm your password before continuing.')

@section('form-content')
<form method="POST" action="{{ route('password.confirm') }}" class="row g-3 js-disable-on-submit">
    @csrf
    <div class="col-12">
        <label for="password" class="form-label">Password</label>
        <input id="password" type="password" name="password"
            class="form-control @error('password') is-invalid @enderror"
            autocomplete="current-password" required autofocus>
        @error('password')
            <div class="invalid-feedback">{{ $message }}</div>
        @enderror
    </div>
    <div class="col-12">
        <button class="btn btn-primary w-100" type="submit">Confirm password</button>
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
            $(this).find('button[type="submit"]').prop('disabled', true).text('Confirming...');
        });
    });
</script>
@endsection
