{{--
    Shell of the offer customer link pages. Self-contained: no CDN, fonts, analytics or third-party images
    (addendum A4.5). Never indexed (meta + X-Robots-Tag), no referrer. $og: link-preview tags in the offer's language.
--}}
@php($accent = $accent ?? \App\Models\OfferTemplate::DEFAULT_ACCENT)
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $pageTitle ?? ($og['title'] ?? $og['site_name']) }}@if (isset($og['title'])) — {{ $og['site_name'] }}@endif</title>
    @isset($og['description'])
        <meta name="description" content="{{ $og['description'] }}">
    @endisset
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ $og['site_name'] }}">
    @isset($og['title'])
        <meta property="og:title" content="{{ $og['title'] }}">
        <meta property="og:description" content="{{ $og['description'] }}">
        <meta property="og:url" content="{{ $og['url'] }}">
        <meta property="og:locale" content="{{ $og['locale'] }}">
        @if ($og['image'])
            <meta property="og:image" content="{{ $og['image'] }}">
        @endif
        <meta name="twitter:card" content="{{ $og['image'] ? 'summary_large_image' : 'summary' }}">
    @endisset
    @include('offer-document.styles')
    <style>
        :root { --acc: {{ $accent }}; --ink: #0f172a; --soft: #475569; --line: #e2e8f0; --bg: #f1f5f9; --ok: #16a34a; }
        * { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; }
        body { margin: 0; background: var(--bg); color: var(--ink); font: 15px/1.5 -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
        a { color: inherit; }
        .lh { background: var(--acc); color: #fff; padding: 14px max(16px, env(safe-area-inset-left)); }
        .lh-row, .strip-row, .foot-row, .pro-body { max-width: 1180px; margin: 0 auto; }
        .lh-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
        .lh-brand { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .lh-logo { height: 40px; width: auto; max-width: 160px; background: #fff; border-radius: 8px; padding: 4px; }
        .lh-mark { display: inline-flex; width: 40px; height: 40px; border-radius: 9px; background: rgba(255,255,255,.18); align-items: center; justify-content: center; font-weight: 800; }
        .lh-name { display: block; font-weight: 800; font-size: 16px; }
        .lh-sub { display: block; font-size: 13px; opacity: .85; }
        .lh-contact { display: flex; gap: 14px; font-size: 13.5px; flex-wrap: wrap; opacity: .95; }
        .strip { background: #fff; border-bottom: 1px solid var(--line); padding: 10px 16px; }
        .strip-row { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; font-size: 14px; color: var(--soft); }
        .strip-row b { color: var(--ink); }
        .pro-body { display: grid; grid-template-columns: minmax(0, 1fr) 340px; gap: 24px; padding: 24px 16px 40px; align-items: start; }
        .sheet { background: #fff; border-radius: 6px; box-shadow: 0 2px 14px rgba(15,23,42,.10); padding: 44px 46px; }
        .side { position: sticky; top: 16px; display: grid; gap: 16px; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 16px; }
        .lbl { font-size: 12.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--soft); }
        .sum-total { font-size: 26px; font-weight: 800; margin: 4px 0 0; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .sum-total span, .muted { color: var(--soft); font-weight: 500; }
        .sum-total span { font-size: 16px; }
        .kv { display: grid; grid-template-columns: auto 1fr; gap: 6px 12px; margin: 14px 0; font-size: 14px; }
        .kv dt { color: var(--soft); } .kv dd { margin: 0; text-align: right; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 48px; padding: 0 16px; border-radius: 8px; border: 1px solid var(--line); background: #fff; color: var(--ink); font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
        .btn:hover { background: #f8fafc; }
        .btn.solid { background: var(--acc); border-color: var(--acc); color: #fff; }
        .btn.solid:hover { filter: brightness(1.08); }
        .btn.full { width: 100%; }
        /* Redesign 2026-12: 40px buttons with a mouse on wide screens; 48px stays for touch and phones. */
        @media (min-width: 861px) and (pointer: fine) { .btn { min-height: 40px; font-size: 14px; } .fld input { min-height: 40px; font-size: 15px; } }
        .btn:focus-visible, .nm:focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
        .two { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-top: 8px; }
        .fine { font-size: 13px; color: var(--soft); margin: 12px 0 0; }
        .mgr-name { font-weight: 800; font-size: 16px; margin-top: 4px; }
        .mgr-line { display: block; margin-top: 4px; font-size: 14.5px; color: var(--soft); text-decoration: none; }
        .foot { padding: 18px 16px 28px; font-size: 13px; color: var(--soft); }
        .foot-row { display: flex; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .banner { background: #fef3c7; color: #92400e; border-bottom: 1px solid #fcd34d; padding: 10px 16px; text-align: center; font-size: 14px; font-weight: 600; }
        .compact { display: none; }
        .notice { max-width: 560px; margin: 48px auto; padding: 0 16px; }
        .notice .card { text-align: center; padding: 30px 22px; }
        .notice h1 { font-size: 22px; margin: 14px 0 8px; }
        .notice .ic { width: 64px; height: 64px; border-radius: 50%; margin: 0 auto; display: flex; align-items: center; justify-content: center; }
        .notice .mgr { margin: 16px 0; padding: 12px; border-radius: 10px; background: #f8fafc; font-size: 14.5px; }
        .notice .mgr b { display: block; font-size: 16px; }
        /* Accept dialog */
        dialog { border: 0; border-radius: 16px; padding: 22px; width: min(480px, calc(100% - 24px)); box-shadow: 0 20px 50px rgba(15,23,42,.3); color: var(--ink); }
        dialog::backdrop { background: rgba(15,23,42,.45); }
        dialog h2 { margin: 0 0 6px; font-size: 19px; }
        .sum-box { background: #f8fafc; border-radius: 10px; padding: 12px; margin: 14px 0; }
        .sum-box .tt { font-size: 22px; font-weight: 800; font-variant-numeric: tabular-nums; }
        .fld { margin: 12px 0; }
        .fld label { display: block; font-weight: 700; font-size: 14px; margin-bottom: 4px; }
        .fld input { width: 100%; min-height: 48px; border: 1.5px solid var(--line); border-radius: 10px; padding: 0 12px; font: inherit; font-size: 16px; }
        .fld input:focus { outline: none; border-color: var(--acc); }
        .fld.err input { border-color: #dc2626; }
        .fld .em { color: #b91c1c; font-size: 13.5px; font-weight: 600; margin-top: 4px; }
        .req { color: #dc2626; }
        .acts { display: grid; grid-template-columns: 1fr 1.6fr; gap: 8px; margin-top: 16px; }
        /* Compact one-row lines (also on phones): name · qty+unit · price · disc · total */
        .lt { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 13.5px; font-variant-numeric: tabular-nums; }
        .lt th { font-size: 11.5px; font-weight: 700; color: var(--soft); text-align: right; padding: 6px 4px; border-bottom: 1px solid var(--line); white-space: nowrap; overflow: hidden; }
        .lt th:first-child, .lt td:first-child { text-align: left; }
        .lt td { padding: 9px 4px; border-bottom: 1px solid var(--line); text-align: right; white-space: nowrap; vertical-align: middle; overflow: hidden; }
        /* The name is the row's tap target: 44px tall (padding pulled into the cell by the negative margin). */
        .lt .nm { all: unset; box-sizing: border-box; display: block; width: 100%; min-height: 44px; line-height: 20px; padding: 12px 0; margin: -9px 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; cursor: pointer; font-weight: 600; }
        /* S11b: optional product image before the name (template tick); the name still truncates with "…". */
        .lt .nm-wrap { display: flex; align-items: center; gap: 6px; min-width: 0; }
        .lt .nm-wrap .nm { flex: 1 1 auto; min-width: 0; }
        .lt .lt-img { flex: none; width: 28px; height: 28px; object-fit: contain; border: 1px solid var(--line); border-radius: 4px; background: #fff; }
        .lt .u { color: var(--soft); font-size: 12px; }
        .lt .tot { font-weight: 700; }
        .lt tr.more td { white-space: normal; text-align: left; color: var(--soft); font-size: 13px; background: #f8fafc; padding-top: 6px; }
        .lt-cap { font-size: 12.5px; color: var(--soft); padding: 6px 4px; }
        .m-bar { display: none; }
        details.term { background: #fff; border: 1px solid var(--line); border-radius: 8px; padding: 0 14px; }
        details.term summary { min-height: 48px; display: flex; align-items: center; font-weight: 700; cursor: pointer; }
        details.term p { margin: 0 0 12px; white-space: pre-line; }
        .ttl-row { display: flex; justify-content: space-between; gap: 10px; padding: 3px 0; }
        @media (max-width: 1140px) {
            .pro-body { grid-template-columns: minmax(0, 1fr); }
            .side { position: static; order: -1; grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 860px) {
            .pro-body, .lh-contact, .strip { display: none; }
            .compact { display: grid; gap: 12px; padding: 14px 12px calc(96px + env(safe-area-inset-bottom)); }
            .m-bar { display: grid; grid-template-columns: 1fr 1fr 1.5fr; gap: 6px; position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 1px solid var(--line); padding: 8px 8px max(8px, env(safe-area-inset-bottom)); z-index: 5; }
            .m-bar .btn { padding: 0 6px; font-size: 15px; }
            .acts { grid-template-columns: 1fr; }
            dialog { width: 100%; max-width: 100%; margin: auto 0 0; border-radius: 16px 16px 0 0; max-height: 92dvh; padding-bottom: max(22px, env(safe-area-inset-bottom)); }
        }
        @media print {
            .lh, .strip, .side, .foot, .banner, .compact, .m-bar, dialog { display: none !important; }
            body { background: #fff; }
            .pro-body { display: block !important; padding: 0; }
            .sheet { box-shadow: none; padding: 0; }
            @page { size: A4; margin: 14mm 13mm 16mm; }
        }
    </style>
</head>
<body>
    @yield('content')
</body>
</html>
