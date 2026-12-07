<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Rilis OCS') · OCS Central</title>
    <link rel="stylesheet" href="{{ asset('release-admin.css') }}">
    <script src="{{ asset('release-admin.js').'?v=3' }}" defer></script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="{{ route('releases.index') }}"><span class="brand-mark">OCS</span><span>Central <small>Pengelola rilis</small></span></a>
    @auth
        @if(! \App\Http\Middleware\AuthenticateReleaseManager::allowsGuest(request()))
        <div class="account"><span>{{ auth()->user()->name }}</span><form method="post" action="{{ route('logout') }}">@csrf<button class="button secondary compact" type="submit">Keluar</button></form></div>
        @endif
    @endauth
</header>
<main class="container">
    @if(session('status'))<div class="notice success" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())
        <div class="notice error" role="alert"><strong>Periksa kembali</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @yield('content')
</main>
<footer>One Click School · Windows x64 · Pembaruan melalui Tauri</footer>
</body>
</html>
