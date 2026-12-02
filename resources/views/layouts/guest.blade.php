<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · E-IPCR</title>
    @include('layouts.partials.head')
</head>
<body>
<main class="login-page">
    <div class="login-card" style="max-width: {{ $__env->hasSection('wide') ? '920px' : '480px' }}">
        <div class="d-flex align-items-center gap-3 text-white mb-4">
            @include('partials.seal')
            <div>
                <div class="brand-name" style="font-size:1.4rem">Mariano Marcos State University</div>
                <div class="brand-app">E-IPCR · INDIVIDUAL PERFORMANCE COMMITMENT AND REVIEW FOR TEACHING PERSONNEL</div>
            </div>
        </div>
        @yield('content')
        <p class="text-center small text-secondary mt-3">Mariano Marcos State University · Brgy. 16-S Quiling Sur, City of Batac, Ilocos Norte 2906</p>
    </div>
</main>
@stack('scripts')
</body>
</html>
