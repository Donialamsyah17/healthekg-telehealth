@extends('layouts.auth')
@section('content')
<div class="auth-bg">
    <div class="auth-card">
        <div class="auth-brand">
            <span class="brand-icon" style="background:transparent;box-shadow:none;">
                <img src="{{ asset('images/logo-heartbeat-wifi.png') }}" alt="Logo HealthEKG"
                     style="width:100%;height:100%;object-fit:contain;display:block;">
            </span>
            <div>
                <strong>HealthEKG</strong>
                <small>TELEHEALTH</small>
            </div>
        </div>

        <h1>Masuk ke akun Anda</h1>

        @if(session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif

        @if($errors->any())
            <div class="alert alert-danger">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('login.attempt') }}">
            @csrf
            <div class="field auth-field">
                <label for="email">Email</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
            </div>
            <div class="field auth-field">
                <label for="password">Password</label>
                <input id="password" type="password" name="password" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary">Masuk</button>
        </form>

        <div class="auth-foot">
            Sistem pemantauan EKG jarak jauh berbasis IoT.<br>
            Akun dibuat oleh Admin Puskesmas — tidak ada pendaftaran mandiri.
        </div>
    </div>
</div>
@endsection
