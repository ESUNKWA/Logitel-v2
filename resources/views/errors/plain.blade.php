{{-- Bare page for the errors shown when the installation has no website (offer « Gestion »,
     config/modules.php): neither the site's layout nor its links exist then. --}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') - {{ $hotelInfo->name() }}</title>
    <style>
        :root { color-scheme: light dark; --bg: #f5f6f8; --card: #fff; --text: #1f2933; --muted: #616e7c; --accent: #1d4ed8; }
        @media (prefers-color-scheme: dark) { :root { --bg: #111418; --card: #1b2027; --text: #e4e7eb; --muted: #9aa5b1; --accent: #60a5fa; } }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; box-sizing: border-box; background: var(--bg); color: var(--text); font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .plain-error { max-width: 420px; width: 100%; background: var(--card); border-radius: 12px; padding: 32px 24px; text-align: center; box-shadow: 0 1px 3px rgba(0, 0, 0, .08); }
        .plain-error__code { font-size: 3rem; font-weight: 700; color: var(--accent); margin: 0; }
        .plain-error h1 { font-size: 1.15rem; margin: .5rem 0; }
        .plain-error p { color: var(--muted); margin: 0 0 1.5rem; }
        .plain-error a { display: inline-block; background: var(--accent); color: #fff; text-decoration: none; padding: .6rem 1.2rem; border-radius: 8px; font-weight: 600; }
    </style>
</head>
<body>
    @yield('content')
</body>
</html>
