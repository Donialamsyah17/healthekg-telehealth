@php
    $user = auth()->user();
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') — HealthEKG Telehealth</title>
    {{-- Cache-busting otomatis: ?v= diambil dari waktu modifikasi file, jadi setiap deploy baru
         browser dan CDN (Cloudflare) otomatis mengambil versi terbaru tanpa perlu purge manual. --}}
    <link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ filemtime(public_path('assets/css/app.css')) }}">
</head>
<body>
<div class="app-shell">
    @include('partials.sidebar')

    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

    <div class="app-main">
        <header class="topbar">
            <button class="topbar-menu" id="sidebarToggle" type="button" aria-label="Buka menu">
                <x-icon name="menu"/>
            </button>

            <div class="topbar-crumb">
                <span class="crumb-role">{{ $user?->roleLabel() ?? 'Sistem' }}</span>
                <span class="crumb-sep">/</span>
                <span class="crumb-page">@yield('title', 'Dashboard')</span>
            </div>

            @if($user)
                <div class="topbar-right">
                    <details class="dropdown">
                        <summary class="user-btn">
                            <span class="avatar">{{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($user->name, 0, 1)) }}</span>
                            <span class="user-name">{{ $user->name }}</span>
                        </summary>
                        <div class="dropdown-panel dropdown-user">
                            <div class="dropdown-head">
                                <strong>{{ $user->name }}</strong>
                                <span class="muted">{{ $user->email }}</span>
                            </div>
                            <a href="{{ route('profile.show') }}"><x-icon name="user"/> Profil Saya</a>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="link-logout"><x-icon name="logout"/> Keluar</button>
                            </form>
                        </div>
                    </details>
                </div>
            @endif
        </header>

        <main class="page">
            @if(session('success'))
                <div class="alert alert-success"><x-icon name="check-circle"/> {{ session('success') }}</div>
            @endif
            @if(session('warning'))
                <div class="alert alert-warning"><x-icon name="alert-triangle"/> {{ session('warning') }}</div>
            @endif
            @if(session('reset_password'))
                <div class="alert alert-warning">
                    <x-icon name="key"/>
                    Password sementara untuk <strong>{{ session('reset_email') }}</strong>:
                    <code class="temp-pass">{{ session('reset_password') }}</code>
                    — tampilkan sekali ini saja, bagikan melalui saluran aman, dan wajib diganti saat login pertama.
                </div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger">
                    <x-icon name="x-circle"/>
                    <div>
                        @foreach($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</div>

<script src="{{ asset('assets/vendor/chart.umd.min.js') }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ filemtime(public_path('assets/js/app.js')) }}"></script>
@stack('scripts')
</body>
</html>
