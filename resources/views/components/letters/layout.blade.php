<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <style>
        :root { color-scheme: light; --ink: #14213d; --muted: #5a6478; --line: #d9dee8; --brand: #0b6b74; --bad: #b42318; }
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { margin: 0; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; background: #f3f5f8; color: var(--ink); }
        header.top { background: #14213d; color: #fff; padding: 18px 16px; }
        header.top div, main { max-width: 860px; margin: 0 auto; }
        header.top strong { display: block; font-size: 1.1rem; }
        header.top span { color: #c5cee0; font-size: .92rem; }
        main { padding: 20px 16px 56px; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 22px; margin-bottom: 18px; }
        .letter { padding: 0; overflow: hidden; }
        .letter iframe { display: block; width: 100%; height: 70vh; border: 0; background: #fff; }
        .letter .text { white-space: pre-wrap; font-family: Georgia, serif; padding: 28px; }
        .authority { max-width: 752px; margin: 0 auto; padding: 0 16px 28px; font-family: Georgia, serif; }
        .authority img { display: block; height: 60px; max-width: 100%; object-fit: contain; object-position: left; }
        .authority strong, .authority span { display: block; }
        h1 { font-size: 1.3rem; margin: 0 0 6px; }
        p { margin: 0 0 14px; }
        .muted { color: var(--muted); }
        label.check { display: flex; gap: 12px; align-items: flex-start; font-weight: 500; margin-bottom: 18px; }
        label.check input { width: 20px; height: 20px; margin-top: 2px; flex: none; accent-color: var(--brand); }
        .field { margin-bottom: 18px; }
        .field > label, .field > .label { display: block; font-weight: 600; margin-bottom: 6px; }
        input[type=text], textarea { width: 100%; padding: 10px 12px; border: 1px solid #b9c1d0; border-radius: 8px; font: inherit; color: inherit; background: #fff; }
        input.code { max-width: 200px; font-size: 1.3rem; letter-spacing: .3em; }
        .tabs { display: inline-flex; border: 1px solid #b9c1d0; border-radius: 8px; overflow: hidden; margin-bottom: 10px; }
        .tabs button { border: 0; border-radius: 0; background: #fff; padding: 7px 16px; }
        .tabs button[aria-pressed=true] { background: var(--ink); color: #fff; }
        .pad { position: relative; border: 1px dashed #8d98ad; border-radius: 8px; background: #fff; }
        .pad canvas { display: block; width: 100%; height: 170px; touch-action: none; cursor: crosshair; }
        .pad button { position: absolute; right: 8px; top: 8px; padding: 4px 10px; font-size: .85rem; }
        .typed { border: 1px solid var(--line); border-radius: 8px; padding: 22px; min-height: 80px; font: italic 1.9rem/1.2 "Segoe Script", "Brush Script MT", Georgia, serif; overflow-wrap: anywhere; }
        .row { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; }
        button, a.button { font: inherit; font-weight: 600; border-radius: 8px; padding: 10px 18px; border: 1px solid #b9c1d0; background: #fff; color: var(--ink); cursor: pointer; text-decoration: none; display: inline-block; }
        button.primary, a.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
        button.danger { background: var(--bad); border-color: var(--bad); color: #fff; }
        button.quiet-danger { border-color: transparent; color: var(--bad); }
        button:disabled { opacity: .5; cursor: default; }
        :focus-visible { outline: 3px solid #63b7bf; outline-offset: 2px; }
        .error { background: #fdecea; color: #8a1c1c; border: 1px solid #f0bdb8; border-radius: 8px; padding: 10px 12px; }
        .warn { border-left: 4px solid var(--bad); padding-left: 12px; font-weight: 500; }
    </style>
</head>
<body>
@isset($heading)
    <header class="top"><div><strong>{{ $heading }}</strong><span>{{ $subheading ?? '' }}</span></div></header>
@endisset
<main>{{ $slot }}</main>
</body>
</html>
