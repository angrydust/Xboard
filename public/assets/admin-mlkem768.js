(function () {
  'use strict';

  var WIDGET_ID = 'xboard-reality-mlkem768-control';
  var CHECKBOX_ID = 'xboard-reality-mlkem768-checkbox';
  var nodesCache = [];

  function isZhLocale() {
    var lang = (localStorage.getItem('i18nextLng') || navigator.language || 'zh').toLowerCase();
    return lang.indexOf('zh') !== -1;
  }

  function updateNodesCacheFromJson(payload) {
    if (!payload || !Array.isArray(payload.data)) {
      return;
    }
    nodesCache = payload.data;
    // Refresh injected control if a modal is already open and user hasn't toggled it yet
    syncCheckboxState(false);
  }

  function isGetNodesUrl(url) {
    return typeof url === 'string' && url.indexOf('/server/manage/getNodes') !== -1;
  }

  function isSaveNodeUrl(url) {
    return typeof url === 'string' && url.indexOf('/server/manage/save') !== -1;
  }

  function getActiveCheckbox() {
    return document.getElementById(CHECKBOX_ID);
  }

  function patchSavePayload(rawBody) {
    var checkbox = getActiveCheckbox();
    if (!checkbox || typeof rawBody !== 'string') {
      return rawBody;
    }
    try {
      var parsed = JSON.parse(rawBody);
      if (!parsed || typeof parsed !== 'object') {
        return rawBody;
      }
      var ps = parsed.protocol_settings;
      if (ps && typeof ps === 'object' && (String(ps.tls) === '2' || (ps.reality_settings && typeof ps.reality_settings === 'object'))) {
        if (!ps.reality_settings || typeof ps.reality_settings !== 'object') {
          ps.reality_settings = {};
        }
        ps.reality_settings.support_x25519mlkem768 = Boolean(checkbox.checked);
        return JSON.stringify(parsed);
      }
    } catch (_) {
      // Ignore non-JSON bodies
    }
    return rawBody;
  }

  // Intercept window.fetch
  if (typeof window.fetch === 'function') {
    var originalFetch = window.fetch;
    window.fetch = function (input, init) {
      var url = typeof input === 'string' ? input : (input && input.url ? input.url : '');
      var nextInit = init;

      if (isSaveNodeUrl(url) && init && typeof init.body === 'string') {
        nextInit = Object.assign({}, init, {
          body: patchSavePayload(init.body),
        });
      }

      var promise = originalFetch.call(this, input, nextInit);

      if (isGetNodesUrl(url)) {
        promise.then(function (resp) {
          try {
            resp.clone().json().then(updateNodesCacheFromJson).catch(function () {});
          } catch (_) {}
        }).catch(function () {});
      }

      return promise;
    };
  }

  // Intercept XMLHttpRequest (used by axios)
  if (typeof window.XMLHttpRequest === 'function') {
    var origOpen = XMLHttpRequest.prototype.open;
    var origSend = XMLHttpRequest.prototype.send;

    XMLHttpRequest.prototype.open = function (method, url) {
      this.__xbUrl = typeof url === 'string' ? url : '';
      return origOpen.apply(this, arguments);
    };

    XMLHttpRequest.prototype.send = function (body) {
      var xhr = this;
      var url = xhr.__xbUrl || '';

      if (isGetNodesUrl(url)) {
        xhr.addEventListener('load', function () {
          try {
            if (xhr.status >= 200 && xhr.status < 300 && typeof xhr.responseText === 'string') {
              updateNodesCacheFromJson(JSON.parse(xhr.responseText));
            }
          } catch (_) {}
        });
      }

      if (isSaveNodeUrl(url) && typeof body === 'string') {
        body = patchSavePayload(body);
      }

      return origSend.call(this, body);
    };
  }

  function findFormValue(form, name) {
    if (!form) return '';
    var el = form.querySelector('[name="' + name + '"]');
    return el && typeof el.value === 'string' ? el.value.trim() : '';
  }

  function matchCurrentNode(form) {
    if (!form || !nodesCache.length) {
      return null;
    }

    var pubKey = findFormValue(form, 'reality_settings.public_key');
    var privKey = findFormValue(form, 'reality_settings.private_key');
    var shortId = findFormValue(form, 'reality_settings.short_id');
    var name = findFormValue(form, 'name');
    var host = findFormValue(form, 'host');
    var port = findFormValue(form, 'port');

    // 1. Strong match by public_key / private_key
    if (pubKey || privKey) {
      for (var i = 0; i < nodesCache.length; i++) {
        var n = nodesCache[i];
        var rs = n && n.protocol_settings && n.protocol_settings.reality_settings;
        if (!rs) continue;
        if (pubKey && rs.public_key === pubKey && (!privKey || rs.private_key === privKey)) {
          return n;
        }
        if (privKey && rs.private_key === privKey) {
          return n;
        }
      }
    }

    // 2. Fallback match by name + host + port
    if (name && host) {
      for (var j = 0; j < nodesCache.length; j++) {
        var node = nodesCache[j];
        if (!node) continue;
        if (
          String(node.name || '') === name &&
          String(node.host || '') === host &&
          (!port || String(node.port || '') === port)
        ) {
          return node;
        }
      }
    }

    // 3. Fallback match by short_id + host
    if (shortId && host) {
      for (var k = 0; k < nodesCache.length; k++) {
        var item = nodesCache[k];
        var r = item && item.protocol_settings && item.protocol_settings.reality_settings;
        if (r && r.short_id === shortId && String(item.host || '') === host) {
          return item;
        }
      }
    }

    return null;
  }

  function updateSwitchVisual(checkbox) {
    var track = checkbox.parentElement && checkbox.parentElement.querySelector('[data-xb-switch-track]');
    var thumb = checkbox.parentElement && checkbox.parentElement.querySelector('[data-xb-switch-thumb]');
    if (!track || !thumb) return;

    if (checkbox.checked) {
      track.style.backgroundColor = 'hsl(var(--primary, 222.2 47.4% 11.2%))';
      thumb.style.transform = 'translateX(16px)';
    } else {
      track.style.backgroundColor = 'hsl(var(--input, 214.3 31.8% 91.4%))';
      thumb.style.transform = 'translateX(0px)';
    }
  }

  function syncCheckboxState(force) {
    var checkbox = getActiveCheckbox();
    if (!checkbox) return;
    if (!force && checkbox.dataset.userTouched === '1') return;

    var form = checkbox.closest('form');
    var matched = matchCurrentNode(form);
    var enabled = Boolean(
      matched &&
      matched.protocol_settings &&
      matched.protocol_settings.reality_settings &&
      matched.protocol_settings.reality_settings.support_x25519mlkem768
    );

    checkbox.checked = enabled;
    updateSwitchVisual(checkbox);
  }

  function buildControlElement() {
    var zh = isZhLocale();
    var wrapper = document.createElement('div');
    wrapper.id = WIDGET_ID;
    wrapper.style.marginTop = '12px';
    wrapper.style.padding = '10px 12px';
    wrapper.style.border = '1px solid hsl(var(--border, 214.3 31.8% 91.4%))';
    wrapper.style.borderRadius = '8px';
    wrapper.style.display = 'flex';
    wrapper.style.alignItems = 'center';
    wrapper.style.justifyContent = 'space-between';
    wrapper.style.gap = '12px';

    var textBox = document.createElement('div');
    textBox.style.minWidth = '0';

    var label = document.createElement('label');
    label.htmlFor = CHECKBOX_ID;
    label.textContent = zh ? '支持 X25519MLKEM768' : 'Support X25519MLKEM768';
    label.style.display = 'block';
    label.style.fontSize = '12px';
    label.style.fontWeight = '500';
    label.style.fontFamily = 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace';
    label.style.cursor = 'pointer';

    var desc = document.createElement('p');
    desc.textContent = zh
      ? '启用后量子混合密钥交换（适配 Xray-core v26.9.8+ REALITY 与 Mihomo 订阅下发）'
      : 'Enable post-quantum hybrid key exchange for Xray-core v26.9.8+ REALITY & Mihomo subscriptions';
    desc.style.margin = '4px 0 0 0';
    desc.style.fontSize = '11px';
    desc.style.opacity = '0.7';
    desc.style.lineHeight = '1.4';

    textBox.appendChild(label);
    textBox.appendChild(desc);

    var switchLabel = document.createElement('label');
    switchLabel.style.position = 'relative';
    switchLabel.style.display = 'inline-flex';
    switchLabel.style.alignItems = 'center';
    switchLabel.style.cursor = 'pointer';
    switchLabel.style.flexShrink = '0';

    var checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.id = CHECKBOX_ID;
    checkbox.style.position = 'absolute';
    checkbox.style.opacity = '0';
    checkbox.style.width = '1px';
    checkbox.style.height = '1px';
    checkbox.style.margin = '0';

    var track = document.createElement('span');
    track.setAttribute('data-xb-switch-track', '1');
    track.style.width = '36px';
    track.style.height = '20px';
    track.style.borderRadius = '9999px';
    track.style.display = 'inline-flex';
    track.style.alignItems = 'center';
    track.style.padding = '2px';
    track.style.boxSizing = 'border-box';
    track.style.transition = 'background-color 150ms ease';
    track.style.backgroundColor = 'hsl(var(--input, 214.3 31.8% 91.4%))';

    var thumb = document.createElement('span');
    thumb.setAttribute('data-xb-switch-thumb', '1');
    thumb.style.width = '16px';
    thumb.style.height = '16px';
    thumb.style.borderRadius = '9999px';
    thumb.style.backgroundColor = '#ffffff';
    thumb.style.boxShadow = '0 1px 2px rgba(0,0,0,0.2)';
    thumb.style.transition = 'transform 150ms ease';

    track.appendChild(thumb);
    switchLabel.appendChild(checkbox);
    switchLabel.appendChild(track);

    checkbox.addEventListener('change', function () {
      checkbox.dataset.userTouched = '1';
      updateSwitchVisual(checkbox);
    });

    wrapper.appendChild(textBox);
    wrapper.appendChild(switchLabel);
    return wrapper;
  }

  function findInsertionAnchor(shortIdInput) {
    // Walk up from input -> relative wrapper -> form item container
    var el = shortIdInput;
    for (var depth = 0; depth < 4 && el && el.parentElement; depth++) {
      el = el.parentElement;
      if (el.querySelector('label')) {
        return el;
      }
    }
    return shortIdInput.parentElement;
  }

  function tryInject() {
    var shortIdInput = document.querySelector('input[name="reality_settings.short_id"]');
    var existing = document.getElementById(WIDGET_ID);

    if (!shortIdInput) {
      if (existing) {
        existing.remove();
      }
      return;
    }

    if (existing) {
      syncCheckboxState(false);
      return;
    }

    var anchor = findInsertionAnchor(shortIdInput);
    if (!anchor || !anchor.parentElement) {
      return;
    }

    var control = buildControlElement();
    anchor.parentElement.insertBefore(control, anchor.nextSibling);

    // Sync right away and once more after React Hook Form finishes hydrating values
    syncCheckboxState(true);
    setTimeout(function () {
      syncCheckboxState(false);
    }, 120);
  }

  var scheduled = false;
  function scheduleInject() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(function () {
      scheduled = false;
      tryInject();
    });
  }

  function initObserver() {
    if (!document.body) return;
    var observer = new MutationObserver(scheduleInject);
    observer.observe(document.body, { childList: true, subtree: true });
    scheduleInject();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initObserver);
  } else {
    initObserver();
  }
})();
