<!DOCTYPE html>
{{-- Placeholder Telegram Mini App shell: proves the initData → /api/mini-app/state round trip until the designed Mini App replaces it. --}}
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ config('app.name') }}</title>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>body{font-family:system-ui,sans-serif;margin:24px;font-size:16px;line-height:1.5}pre{white-space:pre-wrap;font-size:13px}</style>
</head>
<body>
    <h1 style="font-size:20px">{{ config('app.name') }}</h1>
    <pre id="state">…</pre>
    <script>
        const webApp = window.Telegram && window.Telegram.WebApp;
        webApp && webApp.ready();
        fetch(@js(route('mini-app.state', absolute: false)), {headers: {'Accept': 'application/json', 'Authorization': 'tma ' + (webApp ? webApp.initData : '')}})
            .then((response) => response.json())
            .then((data) => { document.getElementById('state').textContent = JSON.stringify(data, null, 2); })
            .catch(() => { document.getElementById('state').textContent = 'Error'; });
    </script>
</body>
</html>
