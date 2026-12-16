{{-- What staff see with no connection: the one page the staff app keeps.
     Nothing personal and nothing that goes stale. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="{{ config('pwa.staff_theme_color', '#1a1a1a') }}">
    <title>{{ __('No connection') }} &mdash; {{ $setting->title ?? config('app.name') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px 16px; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; color: #1f2d3d; background: #f6f8fb; line-height: 1.55; }
        .sheet { max-width: 440px; width: 100%; background: #fff; border: 1px solid #e3e8ef; border-radius: 14px; padding: 28px 24px; text-align: center; }
        h1 { font-size: 20px; margin: 8px 0 6px; }
        p { color: #6b7a8d; margin: 0 0 18px; }
        button { background: #1a1a1a; color: #fff; border: 0; border-radius: 8px; padding: 10px 18px; font-size: 15px; cursor: pointer; }
        img { width: 56px; height: 56px; object-fit: contain; }
    </style>
</head>
<body>
    <div class="sheet">
        <img src="{{ \App\Support\AppIcons::url(192) }}" alt="">
        <h1>{{ __('No connection') }}</h1>
        <p>{{ __('The staff portal needs the internet: every page is loaded fresh, so nothing you see is out of date. Check your connection and try again.') }}</p>
        <button type="button" onclick="location.reload()">{{ __('Try again') }}</button>
    </div>
</body>
</html>
