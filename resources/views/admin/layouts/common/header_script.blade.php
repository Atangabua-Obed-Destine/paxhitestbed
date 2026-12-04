        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <meta http-equiv="X-UA-Compatible" content="IE=edge" />
        <meta name="robots" content="noindex" />
        <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- The staff portal installs as its own app (App\Http\Controllers\Admin\StaffPwaController);
         on its own host (staff.paxhi.org) separately from the student app. --}}
    @if(config('pwa.enabled'))
        <link rel="manifest" href="{{ route('admin.pwa.manifest') }}">
        <meta name="theme-color" content="{{ config('pwa.staff_theme_color', '#1a1a1a') }}">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ __(':school Staff', ['school' => config('pwa.short_name') ?: config('app.name')]) }}">
        <link rel="apple-touch-icon" href="{{ asset('pwa/icon-192.png') }}">
        <script>
            if ('serviceWorker' in navigator) {
                window.addEventListener('load', function () {
                    navigator.serviceWorker.register(@json(route('admin.pwa.sw')), { scope: @json(rtrim(url('admin'), '/') . '/') }).catch(function () {});
                });
            }
        </script>
    @endif

        @if(isset($setting))
        <!-- App Title -->
        <title>@yield('title') | {{ $setting->meta_title ?? '' }}</title>
        
        <meta name="description" content="{!! str_limit(strip_tags($setting->meta_description), 160, ' ...') !!}">
        <meta name="keywords" content="{!! strip_tags($setting->meta_keywords) !!}">

        @if(upload_exists('setting/'.$setting->favicon_path))
        <!-- App favicon -->
        <link rel="shortcut icon" href="{{ upload_asset('setting/'.$setting->favicon_path) }}" type="image/x-icon">
        @endif
        @endif

        @if(empty($setting))
        <!-- App Title -->
        <title>@yield('title')</title>
        @endif

        <!-- fontawesome icon -->
        <link rel="stylesheet" href="{{ asset('dashboard/fonts/fontawesome/css/fontawesome-all.min.css') }}">
        <!-- data tables css -->
        <link rel="stylesheet" href="{{ asset('dashboard/plugins/data-tables/css/datatables.min.css') }}">
        <!-- select2 css -->
        <link rel="stylesheet" href="{{ asset('dashboard/plugins/select2/css/select2.min.css') }}">
        <!-- material datetimepicker css -->
        <link rel="stylesheet" href="{{ asset('dashboard/plugins/material-datetimepicker/css/bootstrap-material-datetimepicker.css') }}">
        <!-- minicolors css -->
        <link rel="stylesheet" href="{{ asset('dashboard/plugins/mini-color/css/jquery.minicolors.css') }}">
        <!-- toastr css -->
        <link rel="stylesheet" href="{{ asset('dashboard/plugins/toastr/css/toastr.min.css') }}">

        
        <!-- page css -->
        @yield('page_css')


        <!-- vendor css -->
        <link rel="stylesheet" href="{{ asset('dashboard/css/style.css') }}?v={{ @filemtime(public_path('dashboard/css/style.css')) }}" type="text/css" media="screen, print">
        
        <!-- Admin Header Responsive CSS -->
        <link rel="stylesheet" href="{{ asset('dashboard/css/admin-header-responsive.css') }}?v={{ @filemtime(public_path('dashboard/css/admin-header-responsive.css')) }}" type="text/css" media="screen, print">

        <!-- Desktop workspace: title bar with menus, tabs, icon rail, status bar (wide screens) -->
        {{-- A screen opened in a workspace tab shows only its content; marked here,
             before anything is drawn, so the full layout never flashes inside the tab. --}}
        <script>try { if (window.parent !== window && window.parent.WS_SHELL) document.documentElement.classList.add('ws-framed'); } catch (e) {}</script>
        <link rel="stylesheet" href="{{ asset('dashboard/css/workspace.css') }}?v={{ @filemtime(public_path('dashboard/css/workspace.css')) }}" type="text/css" media="screen, print">

        <!-- Shared admin components: stat cards, KPI tiles, plain banners -->
        <link rel="stylesheet" href="{{ asset('dashboard/css/admin-ui.css') }}?v={{ @filemtime(public_path('dashboard/css/admin-ui.css')) }}" type="text/css" media="screen, print">

        <!-- Page specific styles -->
        @stack('styles')

        @php 
        $version = App\Models\Language::version(); 
        @endphp
        @if($version->direction == 1)
        <!-- RTL css -->
        <link rel="stylesheet" href="{{ asset('dashboard/css/layouts/rtl.css') }}" type="text/css" media="screen, print">
        @endif