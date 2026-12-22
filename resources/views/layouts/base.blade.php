<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'حاضر نداء') | HADER CALL</title>
<link rel="stylesheet" href="/assets/app.css">
<link rel="icon" href="/assets/icon-192.png">
@stack('head')
</head>
<body class="@yield('body')">
@yield('root')
@stack('scripts')
</body>
</html>
