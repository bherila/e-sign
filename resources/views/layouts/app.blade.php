<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    @viteReactRefresh
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) ? $title.' — ' : '' }}{{ config('app.name') }}</title>
    <meta name="color-scheme" content="dark light">
    <meta name="darkreader-lock">
    <script>
      (function() {
        try {
          var theme = localStorage.getItem('theme') || 'system';
          var d = document.documentElement;
          var isDark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
          if (isDark) d.classList.add('dark'); else d.classList.remove('dark');
        } catch (e) { /* no-op */ }
      })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/navbar.tsx'])
    @stack('head')
    <script>(_=>{let a})()</script>
  </head>
  <body class="min-h-screen flex flex-col">
    <header class="site-header border-b border-gray-200 dark:border-[#3E3E3A] min-h-14">
      {{--
        The navigation is composed by App\Http\View\AppNavigation from membership rows, the
        same source the policy reads, so every link it offers is a page the person may open.
        There is deliberately no "is admin" flag: authority is a workspace membership row.
      --}}
      <div id="navbar" data-navigation="{{ json_encode($navigation ?? ['productName' => config('app.name'), 'authenticated' => auth()->check(), 'userName' => null, 'logoutUrl' => null, 'workspaces' => [], 'current' => null], JSON_THROW_ON_ERROR) }}"></div>
    </header>

    <main class="flex-1 px-4 py-6 sm:px-6 lg:px-8">
      @yield('content')
    </main>

    <footer class="border-t border-gray-200 dark:border-[#3E3E3A] py-6 text-sm text-center text-gray-600 dark:text-[#A1A09A]">
      © {{ date('Y') }}
    </footer>

    @stack('scripts')
  </body>
</html>
