@php
    $v = fn ($f) => route('gv.asset', $f).'?v='.substr(md5_file(resource_path('govision/'.$f)), 0, 10);
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title>Entrar · DentalGO</title>
    <link rel="stylesheet" href="{{ $v('app.css') }}">
</head>
<body class="login-page">
<main class="login-card card">
    <div class="brand brand-lg">Dental<strong>GO</strong><span class="brand-dot"></span></div>
    <p class="muted">Acesse com sua conta DentalGO.</p>
    <form method="post" action="{{ route('gv.login.store') }}" class="form">
        @csrf
        @if ($devLogin)
            <p class="hint">Ambiente local: entrar como demonstrador de desenvolvimento.</p>
        @else
            <label class="field"><span>E-mail</span>
                <input class="input" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required></label>
            <label class="field"><span>Senha</span>
                <input class="input" type="password" name="password" autocomplete="current-password" required></label>
        @endif
        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
        <button class="btn btn-primary btn-block" type="submit">Entrar</button>
    </form>
</main>
</body>
</html>
