(function () {
  'use strict';

  var STORAGE_KEY = 'vite-ui-theme';
  var MODES = ['system', 'light', 'dark'];
  var mql = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function isZhLocale() {
    var lang = (localStorage.getItem('i18nextLng') || navigator.language || 'zh').toLowerCase();
    return lang.indexOf('zh') !== -1;
  }

  function getStoredMode() {
    try {
      var val = localStorage.getItem(STORAGE_KEY);
      if (val === 'light' || val === 'dark' || val === 'system') {
        return val;
      }
    } catch (_) {}
    return 'system';
  }

  function setStoredMode(mode) {
    try {
      localStorage.setItem(STORAGE_KEY, mode);
    } catch (_) {}
  }

  function resolveEffectiveTheme(mode) {
    if (mode === 'light' || mode === 'dark') {
      return mode;
    }
    return mql && mql.matches ? 'dark' : 'light';
  }

  function getIconSvg(mode) {
    if (mode === 'system') {
      // Tabler-style monitor/auto icon (20x20)
      return (
        '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" ' +
        'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ' +
        'data-xb-theme-icon="system">' +
        '<path d="M3 5a1 1 0 0 1 1 -1h16a1 1 0 0 1 1 1v10a1 1 0 0 1 -1 1h-16a1 1 0 0 1 -1 -1v-10z" />' +
        '<path d="M7 20h10" />' +
        '<path d="M9 16v4" />' +
        '<path d="M15 16v4" />' +
        '</svg>'
      );
    }
    if (mode === 'dark') {
      return (
        '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" ' +
        'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ' +
        'data-xb-theme-icon="dark">' +
        '<path d="M12 3c.132 0 .263 0 .393 0a7.5 7.5 0 0 0 7.92 12.446a9 9 0 1 1 -8.313 -12.454z" />' +
        '</svg>'
      );
    }
    return (
      '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" ' +
      'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" ' +
      'data-xb-theme-icon="light">' +
      '<path d="M12 12m-4 0a4 4 0 1 0 8 0a4 4 0 1 0 -8 0" />' +
      '<path d="M3 12h1m8 -9v1m8 8h1m-9 8v1m-6.4 -15.4l.7 .7m12.1 -.7l-.7 .7m0 11.4l.7 .7m-12.1 -.7l-.7 .7" />' +
      '</svg>'
    );
  }

  function getTooltipText(mode) {
    var zh = isZhLocale();
    if (mode === 'system') {
      return zh ? '主题：自动（跟随系统）· 点击切换为浅色' : 'Theme: Auto (System) · Click for Light';
    }
    if (mode === 'light') {
      return zh ? '主题：浅色模式 · 点击切换为深色' : 'Theme: Light · Click for Dark';
    }
    return zh ? '主题：深色模式 · 点击切换为自动' : 'Theme: Dark · Click for Auto';
  }

  function isAdminThemeButton(btn) {
    if (!btn || btn.tagName !== 'BUTTON') return false;
    if (btn.getAttribute('data-xb-theme-btn') === '1') return true;
    if (!btn.classList || !btn.classList.contains('rounded-full')) return false;
    var svg = btn.querySelector('svg');
    if (!svg) return false;
    if (svg.getAttribute('data-xb-theme-icon')) return true;
    var cls = (svg.getAttribute('class') || '');
    if (cls.indexOf('tabler-icon-moon') !== -1 || cls.indexOf('tabler-icon-sun') !== -1) {
      return true;
    }
    var path = svg.querySelector('path');
    var d = path ? (path.getAttribute('d') || '') : '';
    return d.indexOf('M12 3c.132') === 0 || d.indexOf('M12 12m-4 0') === 0;
  }

  function findThemeButton() {
    var cached = document.querySelector('button[data-xb-theme-btn="1"]');
    if (cached) return cached;
    var buttons = document.querySelectorAll('button.rounded-full');
    for (var i = 0; i < buttons.length; i++) {
      if (isAdminThemeButton(buttons[i])) {
        buttons[i].setAttribute('data-xb-theme-btn', '1');
        return buttons[i];
      }
    }
    return null;
  }

  function syncButtonVisual(mode) {
    var btn = findThemeButton();
    if (!btn) return;
    var currentIcon = btn.querySelector('svg');
    var desired = mode;
    if (!currentIcon || currentIcon.getAttribute('data-xb-theme-icon') !== desired) {
      btn.innerHTML = getIconSvg(desired);
    }
    var tip = getTooltipText(desired);
    if (btn.getAttribute('title') !== tip) {
      btn.setAttribute('title', tip);
      btn.setAttribute('aria-label', tip);
    }
  }

  function applyTheme(mode) {
    var resolved = resolveEffectiveTheme(mode);
    var root = document.documentElement;
    root.classList.remove('light', 'dark');
    root.classList.add(resolved);
    var meta = document.querySelector("meta[name='theme-color']");
    if (meta) {
      meta.setAttribute('content', resolved === 'dark' ? '#020817' : '#fff');
    }
    syncButtonVisual(mode);
  }

  function cycleTheme() {
    var current = getStoredMode();
    var idx = MODES.indexOf(current);
    var next = MODES[(idx + 1) % MODES.length];
    setStoredMode(next);
    applyTheme(next);
  }

  // Ensure default is 'system' if unset
  try {
    if (!localStorage.getItem(STORAGE_KEY)) {
      localStorage.setItem(STORAGE_KEY, 'system');
    }
  } catch (_) {}

  applyTheme(getStoredMode());

  // Listen to OS color scheme changes
  if (mql) {
    var onSystemChange = function () {
      if (getStoredMode() === 'system') {
        applyTheme('system');
      }
    };
    if (typeof mql.addEventListener === 'function') {
      mql.addEventListener('change', onSystemChange);
    } else if (typeof mql.addListener === 'function') {
      mql.addListener(onSystemChange);
    }
  }

  // Capture click on theme toggle button to cycle: system -> light -> dark -> system
  document.addEventListener('click', function (e) {
    var target = e.target && e.target.closest ? e.target.closest('button') : null;
    if (!target || !isAdminThemeButton(target)) return;
    target.setAttribute('data-xb-theme-btn', '1');
    e.preventDefault();
    e.stopImmediatePropagation();
    cycleTheme();
  }, true);

  // Sync button icon after SPA mounts/re-renders
  var scheduled = false;
  function scheduleSync() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(function () {
      scheduled = false;
      syncButtonVisual(getStoredMode());
    });
  }

  function startObserver() {
    if (!document.body) return;
    var observer = new MutationObserver(scheduleSync);
    observer.observe(document.body, { childList: true, subtree: true });
    scheduleSync();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startObserver);
  } else {
    startObserver();
  }
})();
