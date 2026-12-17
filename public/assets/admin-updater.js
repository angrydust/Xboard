(function () {
  'use strict';

  var BTN_ID = 'xboard-admin-update-btn';
  var MODAL_ID = 'xboard-admin-update-modal';
  var TOAST_ID = 'xboard-admin-update-toast';

  var capturedAuth = '';
  var updateState = null;
  var isChecking = false;
  var isUpdating = false;
  var autoCheckedOnce = false;

  // Capture Authorization header from existing axios/XHR calls
  if (typeof window.XMLHttpRequest === 'function') {
    var origSetHeader = XMLHttpRequest.prototype.setRequestHeader;
    XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
      if (typeof name === 'string' && name.toLowerCase() === 'authorization' && typeof value === 'string' && value.trim()) {
        capturedAuth = value.trim();
      }
      return origSetHeader.apply(this, arguments);
    };
  }

  function isZhLocale() {
    var lang = (localStorage.getItem('i18nextLng') || navigator.language || 'zh').toLowerCase();
    return lang.indexOf('zh') !== -1;
  }

  function getAuthToken() {
    if (capturedAuth) return capturedAuth;
    try {
      var raw = localStorage.getItem('access_token');
      if (!raw) return '';
      if (raw.charAt(0) === '{') {
        var parsed = JSON.parse(raw);
        if (parsed && typeof parsed.value === 'string' && parsed.value) {
          return parsed.value;
        }
      }
      return raw;
    } catch (_) {
      return '';
    }
  }

  function getApiUrl(suffix) {
    var base = (window.settings && window.settings.base_url) || '/';
    if (base.charAt(base.length - 1) !== '/') base += '/';
    var securePath = (window.settings && window.settings.secure_path) || '';
    return base + 'api/v2/' + securePath + suffix;
  }

  function isDarkActive() {
    return document.documentElement.classList.contains('dark');
  }

  function showToast(text, type) {
    var existing = document.getElementById(TOAST_ID);
    if (existing) existing.remove();

    var toast = document.createElement('div');
    toast.id = TOAST_ID;
    toast.textContent = text;
    var dark = isDarkActive();
    var bg = type === 'error'
      ? '#dc2626'
      : type === 'warn'
        ? '#d97706'
        : type === 'success'
          ? '#16a34a'
          : (dark ? '#1e293b' : '#0f172a');

    toast.style.cssText = [
      'position:fixed',
      'top:18px',
      'right:18px',
      'z-index:99999',
      'max-width:420px',
      'padding:10px 14px',
      'border-radius:8px',
      'font-size:13px',
      'line-height:1.45',
      'color:#fff',
      'background:' + bg,
      'box-shadow:0 10px 25px rgba(0,0,0,0.22)',
      'transition:opacity 200ms ease',
    ].join(';');

    document.body.appendChild(toast);
    setTimeout(function () {
      toast.style.opacity = '0';
      setTimeout(function () {
        if (toast.parentNode) toast.parentNode.removeChild(toast);
      }, 220);
    }, 3600);
  }

  function findHeaderAnchor() {
    var themeBtn = document.querySelector('button[data-xb-theme-btn="1"]');
    if (themeBtn && themeBtn.parentElement) return themeBtn;
    var buttons = document.querySelectorAll('button.rounded-full');
    for (var i = 0; i < buttons.length; i++) {
      var svg = buttons[i].querySelector('svg');
      if (!svg) continue;
      var cls = svg.getAttribute('class') || '';
      if (svg.getAttribute('data-xb-theme-icon') || cls.indexOf('tabler-icon-moon') !== -1 || cls.indexOf('tabler-icon-sun') !== -1) {
        return buttons[i];
      }
    }
    return null;
  }

  function escapeHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function renderButton() {
    var btn = document.getElementById(BTN_ID);
    if (!btn) return;

    var zh = isZhLocale();
    var dark = isDarkActive();
    var hasUpdate = Boolean(updateState && updateState.has_update);
    var canWeb = Boolean(updateState && updateState.can_web_update);
    var count = updateState && updateState.ahead_by ? updateState.ahead_by : 0;

    var baseStyle = [
      'display:inline-flex',
      'align-items:center',
      'gap:6px',
      'height:32px',
      'padding:0 11px',
      'margin-right:6px',
      'border-radius:9999px',
      'font-size:12px',
      'font-weight:500',
      'cursor:pointer',
      'transition:all 150ms ease',
      'white-space:nowrap',
      'line-height:1',
    ];

    if (isUpdating) {
      btn.disabled = true;
      btn.style.cssText = baseStyle.concat([
        'border:1px solid #2563eb',
        'background:#2563eb',
        'color:#ffffff',
        'opacity:0.85',
        'cursor:wait',
      ]).join(';');
      btn.innerHTML = '<span>' + (zh ? '正在更新并重启...' : 'Updating...') + '</span>';
      return;
    }

    btn.disabled = false;

    if (isChecking) {
      btn.style.cssText = baseStyle.concat([
        'border:1px solid ' + (dark ? 'rgba(255,255,255,0.16)' : 'rgba(15,23,42,0.14)'),
        'background:transparent',
        'color:' + (dark ? '#e2e8f0' : '#334155'),
        'opacity:0.75',
      ]).join(';');
      btn.innerHTML = '<span>' + (zh ? '检查更新中...' : 'Checking...') + '</span>';
      return;
    }

    if (hasUpdate && canWeb) {
      btn.style.cssText = baseStyle.concat([
        'border:1px solid #2563eb',
        'background:#2563eb',
        'color:#ffffff',
        'box-shadow:0 2px 8px rgba(37,99,235,0.28)',
      ]).join(';');
      var badge = count > 0 ? ' <span style="background:rgba(255,255,255,0.22);padding:1px 6px;border-radius:9999px;font-size:11px;">+' + count + '</span>' : '';
      btn.innerHTML = '<span>' + (zh ? '一键更新并重启' : 'Update & Restart') + '</span>' + badge;
      btn.title = zh
        ? ('发现新版本 ' + (updateState.latest_version || '') + '，点击查看日志并一键更新')
        : ('New version ' + (updateState.latest_version || '') + ' available');
      return;
    }

    if (hasUpdate && !canWeb) {
      btn.style.cssText = baseStyle.concat([
        'border:1px solid #d97706',
        'background:' + (dark ? 'rgba(217,119,6,0.22)' : '#fef3c7'),
        'color:' + (dark ? '#fbbf24' : '#b45309'),
      ]).join(';');
      var cliBadge = count > 0 ? ' <span style="background:rgba(217,119,6,0.25);padding:1px 6px;border-radius:9999px;font-size:11px;">+' + count + '</span>' : '';
      btn.innerHTML = '<span>' + (zh ? '需命令行更新' : 'CLI Update Required') + '</span>' + cliBadge;
      btn.title = (updateState && updateState.block_reason) || (zh ? '当前更新需在命令行执行' : 'CLI update required');
      return;
    }

    // Default / up to date
    btn.style.cssText = baseStyle.concat([
      'border:1px solid ' + (dark ? 'rgba(255,255,255,0.16)' : 'rgba(15,23,42,0.14)'),
      'background:transparent',
      'color:' + (dark ? '#e2e8f0' : '#334155'),
    ]).join(';');
    btn.innerHTML = '<span>' + (zh ? '检查更新' : 'Check Updates') + '</span>';
    btn.title = updateState && updateState.current_version
      ? ((zh ? '当前版本: ' : 'Current: ') + updateState.current_version)
      : (zh ? '检查 GitHub 最新版本' : 'Check GitHub updates');
  }

  function closeModal() {
    var existing = document.getElementById(MODAL_ID);
    if (existing) existing.remove();
  }

  function openUpdateModal(info) {
    closeModal();
    var zh = isZhLocale();
    var dark = isDarkActive();
    var canWeb = Boolean(info && info.can_web_update);

    var overlay = document.createElement('div');
    overlay.id = MODAL_ID;
    overlay.style.cssText = [
      'position:fixed',
      'inset:0',
      'z-index:99998',
      'background:rgba(0,0,0,0.52)',
      'display:flex',
      'align-items:center',
      'justify-content:center',
      'padding:16px',
    ].join(';');

    var card = document.createElement('div');
    card.style.cssText = [
      'width:100%',
      'max-width:540px',
      'max-height:85vh',
      'overflow-y:auto',
      'border-radius:12px',
      'padding:20px',
      'background:' + (dark ? '#0f172a' : '#ffffff'),
      'color:' + (dark ? '#f1f5f9' : '#0f172a'),
      'border:1px solid ' + (dark ? 'rgba(255,255,255,0.12)' : 'rgba(15,23,42,0.1)'),
      'box-shadow:0 20px 50px rgba(0,0,0,0.35)',
      'font-size:13px',
    ].join(';');

    var logsHtml = '';
    var logs = Array.isArray(info.update_logs) ? info.update_logs : [];
    if (logs.length > 0) {
      logsHtml = '<div style="margin-top:12px;max-height:220px;overflow-y:auto;border-radius:8px;padding:10px 12px;background:' +
        (dark ? 'rgba(255,255,255,0.04)' : '#f8fafc') +
        ';border:1px solid ' + (dark ? 'rgba(255,255,255,0.08)' : '#e2e8f0') + ';">' +
        logs.map(function (item) {
          return '<div style="padding:4px 0;display:flex;gap:8px;align-items:flex-start;">' +
            '<code style="font-size:11px;padding:1px 5px;border-radius:4px;background:' +
            (dark ? 'rgba(59,130,246,0.2)' : '#dbeafe') + ';color:' + (dark ? '#93c5fd' : '#1d4ed8') + ';flex-shrink:0;">' +
            escapeHtml(item.version) + '</code>' +
            '<span style="word-break:break-word;">' + escapeHtml(item.message) + '</span>' +
            '</div>';
        }).join('') +
        '</div>';
    }

    var warnHtml = '';
    if (!canWeb) {
      var dockerFiles = Array.isArray(info.docker_files) && info.docker_files.length
        ? '<div style="margin-top:6px;font-size:12px;opacity:0.9;">' +
          (zh ? '涉及环境文件：' : 'Affected environment files: ') +
          '<code>' + escapeHtml(info.docker_files.join(', ')) + '</code></div>'
        : '';
      var cliCmd = info.cli_command || 'docker compose pull && docker compose up -d';
      warnHtml = '<div style="margin-top:12px;padding:12px;border-radius:8px;background:' +
        (dark ? 'rgba(217,119,6,0.16)' : '#fffbeb') +
        ';border:1px solid #d97706;color:' + (dark ? '#fcd34d' : '#92400e') + ';">' +
        '<div style="font-weight:600;margin-bottom:4px;">' + (zh ? '此更新无法在 Web 端直接完成' : 'Web hot-update is not available for this release') + '</div>' +
        '<div>' + escapeHtml(info.block_reason || (zh ? '请在宿主机命令行执行更新。' : 'Please update via CLI on your host.')) + '</div>' +
        dockerFiles +
        '<div style="margin-top:10px;display:flex;align-items:center;gap:8px;">' +
        '<code id="xb-cli-cmd" style="flex:1;padding:8px 10px;border-radius:6px;background:' +
        (dark ? '#020617' : '#ffffff') + ';color:' + (dark ? '#f8fafc' : '#0f172a') +
        ';border:1px solid ' + (dark ? 'rgba(255,255,255,0.15)' : '#cbd5e1') + ';font-size:12px;overflow-x:auto;">' +
        escapeHtml(cliCmd) + '</code>' +
        '<button type="button" id="xb-copy-cli-btn" style="padding:7px 12px;border-radius:6px;border:none;background:#d97706;color:#fff;cursor:pointer;font-size:12px;font-weight:500;flex-shrink:0;">' +
        (zh ? '复制命令' : 'Copy') + '</button>' +
        '</div>' +
        '</div>';
    } else if (info.requires_composer || info.requires_migration) {
      var notes = [];
      if (info.requires_composer) notes.push(zh ? '包含 Composer 依赖更新（耗时约 30~90 秒）' : 'Includes Composer dependency updates');
      if (info.requires_migration) notes.push(zh ? '包含数据库结构迁移（将自动执行 migrate）' : 'Includes database migrations');
      warnHtml = '<div style="margin-top:12px;padding:10px 12px;border-radius:8px;background:' +
        (dark ? 'rgba(37,99,235,0.14)' : '#eff6ff') +
        ';border:1px solid rgba(37,99,235,0.35);font-size:12px;">' +
        escapeHtml(notes.join('；')) + '</div>';
    }

    var titleText = canWeb
      ? (zh ? '发现新版本，可一键更新并重启' : 'New Update Available')
      : (zh ? '发现新版本（需命令行更新）' : 'New Update (CLI Required)');

    card.innerHTML =
      '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">' +
        '<h3 style="margin:0;font-size:16px;font-weight:600;">' + escapeHtml(titleText) + '</h3>' +
        '<button type="button" id="xb-modal-close" style="background:none;border:none;color:inherit;font-size:18px;cursor:pointer;opacity:0.7;">&times;</button>' +
      '</div>' +
      '<div style="margin-top:8px;font-size:12px;opacity:0.8;">' +
        escapeHtml(info.repo || '') + ' (' + escapeHtml(info.branch || 'master') + ') · ' +
        '<code>' + escapeHtml(info.current_version || 'unknown') + '</code> &rarr; <code>' + escapeHtml(info.latest_version || '') + '</code>' +
      '</div>' +
      warnHtml +
      logsHtml +
      '<div style="margin-top:16px;display:flex;justify-content:flex-end;gap:8px;">' +
        '<button type="button" id="xb-modal-recheck" style="padding:7px 12px;border-radius:6px;border:1px solid ' +
        (dark ? 'rgba(255,255,255,0.18)' : '#cbd5e1') + ';background:transparent;color:inherit;cursor:pointer;font-size:12px;">' +
        (zh ? '重新检查' : 'Recheck') + '</button>' +
        '<button type="button" id="xb-modal-cancel" style="padding:7px 12px;border-radius:6px;border:1px solid ' +
        (dark ? 'rgba(255,255,255,0.18)' : '#cbd5e1') + ';background:transparent;color:inherit;cursor:pointer;font-size:12px;">' +
        (zh ? '关闭' : 'Close') + '</button>' +
        (canWeb
          ? '<button type="button" id="xb-modal-confirm" style="padding:7px 14px;border-radius:6px;border:none;background:#2563eb;color:#fff;cursor:pointer;font-size:12px;font-weight:500;">' +
            (zh ? '确认一键更新并重启' : 'Update & Restart Now') + '</button>'
          : '') +
      '</div>';

    overlay.appendChild(card);
    document.body.appendChild(overlay);

    overlay.addEventListener('click', function (e) {
      if (e.target === overlay && !isUpdating) closeModal();
    });
    var closeBtn = document.getElementById('xb-modal-close');
    var cancelBtn = document.getElementById('xb-modal-cancel');
    var recheckBtn = document.getElementById('xb-modal-recheck');
    var confirmBtn = document.getElementById('xb-modal-confirm');
    var copyBtn = document.getElementById('xb-copy-cli-btn');

    if (closeBtn) closeBtn.onclick = function () { if (!isUpdating) closeModal(); };
    if (cancelBtn) cancelBtn.onclick = function () { if (!isUpdating) closeModal(); };
    if (recheckBtn) {
      recheckBtn.onclick = function () {
        closeModal();
        checkUpdates(true, true);
      };
    }
    if (copyBtn) {
      copyBtn.onclick = function () {
        var cmdEl = document.getElementById('xb-cli-cmd');
        var text = cmdEl ? cmdEl.textContent : '';
        if (navigator.clipboard && text) {
          navigator.clipboard.writeText(text).then(function () {
            showToast(zh ? '已复制命令行更新指令' : 'CLI command copied', 'success');
          }).catch(function () {});
        }
      };
    }
    if (confirmBtn) {
      confirmBtn.onclick = function () {
        executeWebUpdate(confirmBtn);
      };
    }
  }

  function checkUpdates(force, interactive) {
    if (isChecking || isUpdating) return;
    var token = getAuthToken();
    if (!token) return;

    isChecking = true;
    renderButton();

    var url = getApiUrl('/update/check') + (force ? '?force=1' : '');
    fetch(url, {
      method: 'GET',
      headers: {
        'Accept': 'application/json',
        'Authorization': token,
      },
    })
      .then(function (resp) {
        if (resp.status === 401 || resp.status === 403) {
          return null;
        }
        return resp.json();
      })
      .then(function (payload) {
        isChecking = false;
        if (!payload || !payload.data) {
          renderButton();
          if (interactive) {
            showToast(isZhLocale() ? '检查更新失败，请稍后重试' : 'Failed to check updates', 'error');
          }
          return;
        }

        updateState = payload.data;
        renderButton();

        if (updateState.error) {
          if (interactive) showToast(updateState.error, 'error');
          return;
        }

        if (updateState.has_update) {
          if (interactive) {
            openUpdateModal(updateState);
          } else if (!updateState.can_web_update) {
            showToast(
              isZhLocale()
                ? '检测到新版本，但包含环境/镜像变更，需使用命令行更新（点击右上角查看详情）'
                : 'New update requires CLI/Docker update (click top-right button for details)',
              'warn'
            );
          }
        } else if (interactive) {
          showToast(
            isZhLocale()
              ? ('当前已是最新版本 (' + (updateState.current_version || '') + ')')
              : ('Already up to date (' + (updateState.current_version || '') + ')'),
            'success'
          );
        }
      })
      .catch(function (err) {
        isChecking = false;
        renderButton();
        if (interactive) {
          showToast((isZhLocale() ? '检查更新失败: ' : 'Check failed: ') + (err && err.message ? err.message : ''), 'error');
        }
      });
  }

  function executeWebUpdate(confirmBtn) {
    if (isUpdating) return;
    var token = getAuthToken();
    if (!token) return;

    var zh = isZhLocale();
    isUpdating = true;
    renderButton();
    if (confirmBtn) {
      confirmBtn.disabled = true;
      confirmBtn.textContent = zh ? '正在拉取代码并重启...' : 'Updating & restarting...';
    }

    fetch(getApiUrl('/update/execute'), {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'Authorization': token,
      },
      body: '{}',
    })
      .then(function (resp) {
        return resp.json().then(function (data) {
          return { ok: resp.ok, payload: data };
        });
      })
      .then(function (res) {
        isUpdating = false;
        var payload = res.payload || {};
        if (res.ok && payload.data && payload.data.success) {
          closeModal();
          updateState = null;
          renderButton();
          showToast(
            zh ? '更新完成！服务正在平滑重启，3 秒后自动刷新页面...' : 'Updated! Reloading in 3s...',
            'success'
          );
          setTimeout(function () {
            window.location.reload();
          }, 3000);
          return;
        }

        renderButton();
        if (confirmBtn) {
          confirmBtn.disabled = false;
          confirmBtn.textContent = zh ? '确认一键更新并重启' : 'Update & Restart Now';
        }
        var errMsg = (payload.message) || (payload.data && payload.data.message) || (zh ? '更新失败' : 'Update failed');
        showToast(errMsg, 'error');
        if (payload.data && payload.data.cli_command) {
          updateState = Object.assign({}, updateState || {}, {
            can_web_update: false,
            block_reason: errMsg,
            cli_command: payload.data.cli_command,
            docker_files: payload.data.docker_files || [],
          });
          renderButton();
          openUpdateModal(updateState);
        }
      })
      .catch(function (err) {
        isUpdating = false;
        renderButton();
        if (confirmBtn) {
          confirmBtn.disabled = false;
          confirmBtn.textContent = zh ? '确认一键更新并重启' : 'Update & Restart Now';
        }
        showToast((zh ? '更新请求异常: ' : 'Update error: ') + (err && err.message ? err.message : ''), 'error');
      });
  }

  function ensureButtonMounted() {
    var anchor = findHeaderAnchor();
    if (!anchor || !anchor.parentElement) return;

    var existing = document.getElementById(BTN_ID);
    if (!existing) {
      var btn = document.createElement('button');
      btn.id = BTN_ID;
      btn.type = 'button';
      btn.addEventListener('click', function () {
        if (updateState && updateState.has_update) {
          openUpdateModal(updateState);
        } else {
          checkUpdates(true, true);
        }
      });
      anchor.parentElement.insertBefore(btn, anchor);
    }

    renderButton();

    if (!autoCheckedOnce && getAuthToken()) {
      autoCheckedOnce = true;
      checkUpdates(false, false);
    }
  }

  var scheduled = false;
  function scheduleMount() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(function () {
      scheduled = false;
      ensureButtonMounted();
    });
  }

  function init() {
    if (!document.body) return;
    var observer = new MutationObserver(scheduleMount);
    observer.observe(document.body, { childList: true, subtree: true });
    // Also react when html class switches between light/dark
    var htmlObserver = new MutationObserver(function () {
      renderButton();
    });
    htmlObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    scheduleMount();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
