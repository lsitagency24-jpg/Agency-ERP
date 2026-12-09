<!doctype html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="app-base" content="{{ $basePath }}">
    <meta name="app-build" content="{{ \App\Support\BuildId::get() }}">
    <title>LSIT Business OS</title>
    <script src="{{ asset('theme-init.js') }}?v={{ \App\Support\BuildId::get() }}"></script>
    @vite(['resources/css/app.css', 'resources/js/main.tsx'])
</head>
<body>
    <div id="root"></div>
    <noscript>LSIT Business OS needs JavaScript to run.</noscript>
</body>
</html>
