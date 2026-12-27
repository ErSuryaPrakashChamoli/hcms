{{-- HumIQ error state: a title and one line on what to do. Self-contained (no build assets needed). --}}
@php($theme = rescue(fn () => \App\Filament\Support\TenantBranding::theme(), \App\Support\Branding\Themes::DEFAULT, false))
<!doctype html>
<html lang="en" data-theme="{{ $theme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · HumIQ</title>
    <link rel="icon" href="{{ \App\Filament\Support\TenantBranding::favicon() }}">
    <style>
        :root { --bg: #f6f6fa; --card: #fff; --text: #15172e; --muted: #5d617e; --primary: #574bc4; --on-primary: #fff; --soft: #f0eefc; --border: #e7e7f0; }
        @media (prefers-color-scheme: dark) { :root { --bg: #0c0e1d; --card: #13152b; --text: #eceaf8; --muted: #9093b4; --primary: #a49cf2; --on-primary: #0c0e1d; --soft: rgb(164 156 242 / .16); --border: #262a4d; } }
        /* Navy & Teal (App\Support\Branding\Themes) */
        [data-theme='navy_teal'] { --bg: #f4f7f9; --text: #0b1d2e; --muted: #53687b; --primary: #05716e; --soft: #e5f6f5; --border: #e1e8ee; }
        @media (prefers-color-scheme: dark) { [data-theme='navy_teal'] { --bg: #0a1016; --card: #111920; --text: #e8eef3; --muted: #93a4b3; --primary: #5bd5c8; --on-primary: #0a1016; --soft: rgb(91 213 200 / .16); --border: #24303c; } }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: var(--bg); color: var(--text); font: 15px/1.6 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { width: min(560px, 100%); padding: 32px; border-radius: 20px; background: var(--card); box-shadow: 0 0 0 1px var(--border), 0 24px 48px -24px rgb(20 20 60 / .25); }
        .code { display: inline-block; padding: 2px 10px; border-radius: 999px; background: var(--soft); color: var(--primary); font-weight: 600; font-size: 13px; }
        h1 { margin: 14px 0 6px; font: 400 32px/1.15 Georgia, "Times New Roman", serif; letter-spacing: -.01em; }
        p { margin: 8px 0 0; color: var(--muted); }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 24px; }
        a { display: inline-flex; align-items: center; height: 38px; padding: 0 16px; border-radius: 10px; font-weight: 600; text-decoration: none; }
        /* UX.18 (1.4.3): the dark primary is a light violet, so its label is dark (white on it was 2.4:1) */
        .primary { background: var(--primary); color: var(--on-primary); }
        .ghost { color: var(--text); box-shadow: inset 0 0 0 1px var(--border); }
        a:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
    </style>
</head>
<body>
    <main role="main" aria-labelledby="t">
        <span class="code">{{ $code }}</span>
        <h1 id="t">{{ $title }}</h1>
        <p>{{ $message }}</p>
        <div class="actions">
            <a class="primary" href="{{ url('/admin') }}">Go to Home</a>
            <a class="ghost" href="javascript:history.back()">Go back</a>
        </div>
    </main>
</body>
</html>
