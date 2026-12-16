<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  @if(!empty($logo))
    <link rel="icon" href="{{$logo}}" />
    <link rel="shortcut icon" href="{{$logo}}" />
    <link rel="apple-touch-icon" href="{{$logo}}" />
  @endif
  <script>
    (function () {
      var KEY = 'vueuse-color-scheme';
      var mql = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
      var applyUserSystemTheme = function () {
        var current = null;
        try {
          current = localStorage.getItem(KEY);
        } catch (_) {}
        if (current && current !== 'auto') return;
        var root = document.documentElement;
        if (mql && mql.matches) {
          root.classList.add('dark');
        } else {
          root.classList.remove('dark');
        }
      };
      applyUserSystemTheme();
      if (mql) {
        if (typeof mql.addEventListener === 'function') {
          mql.addEventListener('change', applyUserSystemTheme);
        } else if (typeof mql.addListener === 'function') {
          mql.addListener(applyUserSystemTheme);
        }
      }
    })();
  </script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js"></script>
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: '{{$title}}',
      assets_path: '/theme/{{$theme}}/assets',
      theme: {
        color: '{{ $theme_config['theme_color'] ?? "default" }}',
      },
      version: '{{$version}}',
      background_url: '{{$theme_config['background_url']}}',
      description: '{{$description}}',
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR'
      ],
      logo: '{{$logo}}'
    }
  </script>
  <div id="app"></div>
  {!! $theme_config['custom_html'] !!}
</body>

</html>