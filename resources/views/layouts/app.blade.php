<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'MoM')</title>
    <link rel="stylesheet" href="{{ asset('css/mom.css') }}">
</head>
<body>
    @yield('content')
</body>
</html>
