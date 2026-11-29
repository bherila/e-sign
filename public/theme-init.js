// Applies the saved light/dark choice before first paint. A same-origin file rather than an
// inline script, because the Content-Security-Policy (`script-src 'self'`) refuses inline ones.
(function () {
  try {
    var theme = localStorage.getItem('theme') || 'system';
    var d = document.documentElement;
    var isDark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (isDark) d.classList.add('dark'); else d.classList.remove('dark');
  } catch (e) { /* no-op */ }
})();
