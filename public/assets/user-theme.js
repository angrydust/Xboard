(function () {
  'use strict';

  var STORAGE_KEY = 'vueuse-color-scheme';
  var MODES = ['auto', 'light', 'dark'];
  var mql = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function isZhLocale() {
    var lang = (localStorage.getItem('lang') || navigator.language || 'zh').toLowerCase();
    return lang.indexOf('zh') !== -1;
  }

  function getStoredMode() {
    try {
      var val = localStorage.getItem(STORAGE_KEY);
      if (val === 'light' || val === 'dark' || val === 'auto') {
        return val;
      }
    } catch (_) {}
    return 'auto';
  }

  function getIconSvg(mode) {
    if (mode === 'auto') {
      // Monitor/Auto icon matching 1em mdi style
      return (
        '<svg class="inline-block" viewBox="0 0 24 24" width="1em" height="1em" data-xb-user-theme-icon="auto">' +
        '<path fill="currentColor" d="M21 16H3V4h18m0-2H3c-1.11 0-2 .89-2 2v12a2 2 0 0 0 2 2h7v2H8v2h8v-2h-2v-2h7a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2Z"/>' +
        '</svg>'
      );
    }
    if (mode === 'dark') {
      return (
        '<svg class="inline-block" viewBox="0 0 24 24" width="1em" height="1em" data-xb-user-theme-icon="dark">' +
        '<path fill="currentColor" d="M2 12a10 10 0 0 0 13 9.54a10 10 0 0 1 0-19.08A10 10 0 0 0 2 12"/>' +
        '</svg>'
      );
    }
    return (
      '<svg class="inline-block" viewBox="0 0 24 24" width="1em" height="1em" data-xb-user-theme-icon="light">' +
      '<path fill="currentColor" d="M12 7a5 5 0 0 1 5 5a5 5 0 0 1-5 5a5 5 0 0 1-5-5a5 5 0 0 1 5-5m0 2a3 3 0 0 0-3 3a3 3 0 0 0 3 3a3 3 0 0 0 3-3a3 3 0 0 0-3-3m0-7h1v3h-2V2h1m0 17h1v3h-2v-3h1M3.55 4.96l1.41-1.41l1.79 1.8l-1.41 1.41l-1.79-1.8m14.1 14.1l1.41-1.41l1.79 1.8l-1.41 1.41l-1.79-1.8M2 12v-1h3v2H2v-1m17 0v-1h3v2h-3v-1M4.96 20.45l-1.41-1.41l1.8-1.79l1.41 1.41l-1.8 1.79m14.1-14.1l-1.41-1.41l1.8-1.79l1.41 1.41l-1.8 1.79Z"/>' +
      '</svg>'
    );
  }

  function getTooltipText(mode) {
    var zh = isZhLocale();
    if (mode === 'auto') {
      return zh ? '主题：自动（跟随系统）· 点击切换为浅色' : 'Theme: Auto (System) · Click for Light';
    }
    if (mode === 'light') {
      return zh ? '主题：浅色模式 · 点击切换为深色' : 'Theme: Light · Click for Dark';
    }
    return zh ? '主题：深色模式 · 点击切换为自动' : 'Theme: Dark · Click for Auto';
  }

  function isUserThemeButton(el) {
    if (!el) return false;
    if (el.getAttribute && el.getAttribute('data-xb-user-theme-btn') === '1') return true;
    if (!el.classList || !el.classList.contains('cursor-pointer')) return false;
    var svg = el.querySelector('svg');
    if (!svg) return false;
    if (svg.getAttribute('data-xb-user-theme-icon')) return true;
    var path = svg.querySelector('path');
    var d = path ? (path.getAttribute('d') || '') : '';
    return d.indexOf('M2 12a10 10') === 0 || d.indexOf('M1 13h3v-2H1m12 9h-2v3h2') !== -1;
  }

  function findThemeButton() {
    var cached = document.querySelector('[data-xb-user-theme-btn="1"]');
    if (cached) return cached;
    var candidates = document.querySelectorAll('.cursor-pointer');
    for (var i = 0; i < candidates.length; i++) {
      if (isUserThemeButton(candidates[i])) {
        candidates[i].setAttribute('data-xb-user-theme-btn', '1');
        return candidates[i];
      }
    }
    return null;
  }

  function syncButtonVisual(mode) {
    var btn = findThemeButton();
    if (!btn) return;
    var svg = btn.querySelector('svg');
    if (!svg || svg.getAttribute('data-xb-user-theme-icon') !== mode) {
      btn.innerHTML = getIconSvg(mode);
    }
    var tip = getTooltipText(mode);
    if (btn.getAttribute('title') !== tip) {
      btn.setAttribute('title', tip);
      btn.setAttribute('aria-label', tip);
    }
  }

  function applyHtmlClass(mode) {
    var isDark = mode === 'dark' || (mode === 'auto' && Boolean(mql && mql.matches));
    if (isDark) {
      document.documentElement.classList.add('dark');
    } else {
      document.documentElement.classList.remove('dark');
    }
    syncButtonVisual(mode);
  }

  function notifyVueUse(oldValue, newValue) {
    try {
      window.dispatchEvent(new CustomEvent('vueuse-storage', {
        detail: {
          key: STORAGE_KEY,
          oldValue: oldValue,
          newValue: newValue,
          storageArea: window.localStorage,
        },
      }));
    } catch (_) {}
    try {
      window.dispatchEvent(new StorageEvent('storage', {
        key: STORAGE_KEY,
        oldValue: oldValue,
        newValue: newValue,
        storageArea: window.localStorage,
      }));
    } catch (_) {}
  }

  function cycleTheme() {
    var prev = getStoredMode();
    var idx = MODES.indexOf(prev);
    var next = MODES[(idx + 1) % MODES.length];
    try {
      localStorage.setItem(STORAGE_KEY, next);
    } catch (_) {}
    notifyVueUse(prev, next);
    applyHtmlClass(next);
  }

  applyHtmlClass(getStoredMode());

  if (mql) {
    var onSystemChange = function () {
      if (getStoredMode() === 'auto') {
        applyHtmlClass('auto');
      }
    };
    if (typeof mql.addEventListener === 'function') {
      mql.addEventListener('change', onSystemChange);
    } else if (typeof mql.addListener === 'function') {
      mql.addListener(onSystemChange);
    }
  }

  // Capture click on ThemeMode icon to cycle: auto -> light -> dark -> auto
  document.addEventListener('click', function (e) {
    var el = e.target;
    while (el && el !== document.body && el !== document.documentElement) {
      if (isUserThemeButton(el)) {
        el.setAttribute('data-xb-user-theme-btn', '1');
        e.preventDefault();
        e.stopImmediatePropagation();
        cycleTheme();
        return;
      }
      el = el.parentElement;
    }
  }, true);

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
