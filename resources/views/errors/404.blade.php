@php($locale = request()->getPreferredLanguage(['en', 'id']))
<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>404 {{ __('core/errors.page_title.404', [], $locale) }}</title>
</head>
<body style="font-family: sans-serif; text-align: center; padding: 4rem 1rem;">
    <h1>404</h1>
    <p>{{ __('core/errors.page_title.404', [], $locale) }}</p>
    <p><a href="{{ url('/') }}">{{ __('core/errors.page_title.back_home', [], $locale) }}</a></p>
</body>
</html>
