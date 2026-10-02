<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Login - Sekretariat Rapat</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,400;8..60,600;8..60,700&family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/mom.css') }}">
    <style>
        .login-wrap {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .login-card {
            position: static;
            width: 100%;
            max-width: 400px;
            padding: 28px 26px;
        }
        .login-card .mark {
            display: block;
            text-align: center;
            font-size: 1.4rem;
            margin-bottom: 20px;
        }
        .login-card h2 { text-align: center; }
        .login-card .sub { text-align: center; margin-bottom: 22px; }
        .login-card .notice { margin-top: 6px; }
        input[type=email], input[type=password] {
            width: 100%;
            font-family: var(--font-body);
            font-size: 0.88rem;
            color: var(--ink);
            background: var(--paper);
            border: 1px solid var(--line-strong);
            border-radius: var(--radius);
            padding: 8px 10px;
        }
        input[type=email]:focus, input[type=password]:focus {
            outline: 2px solid var(--green);
            outline-offset: 0;
            border-color: var(--green);
        }
    </style>
</head>
<body>
    <div class="login-wrap">
        <div class="panel form-panel login-card">
            <div class="mark">Sekretariat<span>·</span>Rapat</div>
            <h2>Masuk</h2>
            <p class="sub">Gunakan akun yang diberikan oleh administrator untuk mengakses aplikasi.</p>

            @if (session('status'))
                <div class="notice notice-ok" style="margin-bottom: 12px;">{{ session('status') }}</div>
            @endif

            <form method="POST" action="{{ route('login') }}">
                @csrf

                <div class="field">
                    <label for="email">Email</label>
                    <input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus>
                    @error('email')
                        <div class="notice notice-error">{{ $message }}</div>
                    @enderror
                </div>

                <div class="field">
                    <label for="password">Kata Sandi</label>
                    <input id="password" type="password" name="password" autocomplete="current-password" required>
                    @error('password')
                        <div class="notice notice-error">{{ $message }}</div>
                    @enderror
                </div>

                <button type="submit" class="btn btn-primary">Masuk</button>
            </form>
        </div>
    </div>
</body>
</html>
