(() => {
  'use strict';
  const config = window.jycAdmin;
  const root = document.querySelector('.jyc-admin');
  if (!config || !root || !window.fetch || !window.FormData) return;
  const feedback = root.querySelector('.jyc-feedback');
  const native = root.classList.contains('jyc-native-shell');
  let busy = false, polling = false, timer, version = '', pollFailures = 0, unchangedPolls = 0;
  const labels = {
    scan: '正在扫描历史内容…', work: '正在检查本批任务…', retry: '正在安排重试…',
    settings: '正在保存设置…', refresh_url_reports: '正在保存并提交后台更新…', unlink: '正在解除绑定…', dispose: '正在处理选中内容…',
    review_item: '正在处理这条内容…', bump_rules: '正在更新审核策略…'
  };
  const section = () => root.querySelector('.jyc-tab-content');
  function show(message, type = 'info', focus = false) {
    const settingsFeedback = section()?.dataset.tab === 'settings' ? root.querySelector('[data-jyc-settings-feedback]') : null;
    if (settingsFeedback) {
      feedback.hidden = true;
      root.querySelectorAll(':scope > .notice.is-dismissible').forEach(node => { node.hidden = true; });
      settingsFeedback.hidden = false;
      settingsFeedback.className = `jyc-feedback jyc-feedback-${type}`;
      settingsFeedback.textContent = message;
      settingsFeedback.setAttribute('role', type === 'error' ? 'alert' : 'status');
      if (focus) {settingsFeedback.focus({preventScroll: true});settingsFeedback.scrollIntoView({block: 'nearest'});}
      return;
    }
    root.querySelectorAll(':scope > .notice.is-dismissible').forEach(node => { node.hidden = true; });
    feedback.hidden = false;
    feedback.className = `jyc-feedback jyc-feedback-${type}`;
    feedback.textContent = message;
    feedback.setAttribute('role', type === 'error' ? 'alert' : 'status');
    const localFeedback = root.querySelector('dialog[open] .jyc-item-feedback');
    if (localFeedback) {
      localFeedback.hidden = false;
      localFeedback.dataset.type = type;
      localFeedback.textContent = message;
      localFeedback.setAttribute('role', type === 'error' ? 'alert' : 'status');
      if (focus) { localFeedback.focus({preventScroll: true}); localFeedback.scrollIntoView({block: 'nearest'}); }
      return;
    }
    if (focus) {
      feedback.focus({preventScroll: true});
      feedback.scrollIntoView({block: 'nearest', behavior: 'instant'});
    }
  }
  function refreshLabel(text) {
    const node = root.querySelector('.jyc-refresh-status');
    if (node) { node.hidden = false; node.textContent = text; }
  }
  function interactionPending() {
    const content = section();
    return !!document.querySelector('dialog.jyc-image-editor[open]') || !!content?.querySelector('input[name="task_ids[]"]:checked, details[open], dialog[open]') ||
      !!content?.querySelector('#jyc-reason')?.value.trim() ||
      (!!content?.contains(document.activeElement) && document.activeElement.matches('input, select, textarea'));
  }
  function syncSelection() {
    const content = section();
    const items = [...(content?.querySelectorAll('input[name="task_ids[]"]:not(:disabled)') || [])];
    const selected = items.filter(item => item.checked).length;
    content?.querySelectorAll('[data-jyc-select-all]').forEach(control => {
      control.disabled = items.length === 0;
      control.checked = items.length > 0 && selected === items.length;
      control.indeterminate = selected > 0 && selected < items.length;
    });
    const count = content?.querySelector('[data-jyc-selection-count]');
    if (count) count.textContent = `已选 ${selected} 条`;
  }
  // Own this header control so core's click handler cannot toggle the rows a second time.
  root.addEventListener('click', event => {if (event.target.matches('[data-jyc-select-all]')) event.stopPropagation();});
  document.addEventListener('change', event => {
    const target = event.target;
    if (!root.contains(target) || !target.matches('[data-jyc-select-all],input[name="task_ids[]"]') || busy) return;
    if (target.matches('[data-jyc-select-all]')) {
      section()?.querySelectorAll('input[name="task_ids[]"]:not(:disabled)').forEach(item => {item.checked = target.checked;});
    }
    syncSelection();
  });
  function ready() {
    syncSelection();
    root.querySelectorAll('[data-jyc-refresh]').forEach(node => { node.hidden = false; });
    refreshLabel('进度自动更新');
  }
  function adopt(data, fromAction) {
    if (!data.html) return false;
    const template = document.createElement('template');
    template.innerHTML = data.html.trim();
    const next = template.content.querySelector('.jyc-tab-content');
    if (!next || next.dataset.tab !== section()?.dataset.tab) throw new Error('返回的页面内容不完整，请刷新页面确认结果。');
    const focused = document.activeElement;
    const focusId = root.contains(focused) ? focused.id : '';
    section().replaceWith(next);
    version = data.version || '';
    unchangedPolls = 0;
    if (data.nonce) config.nonce = data.nonce;
    if (data.url) {
      const url = new URL(data.url, location.href);
      if (url.origin === location.origin) {
        history.replaceState(null, '', url.href);
        root.querySelectorAll('.nav-tab').forEach(link => {
          const tab = new URL(link.href).searchParams.get('tab');
          const target = new URL(url.href); target.searchParams.set('tab', tab); link.href = target.href;
        });
      }
    }
    ready();
    if (!fromAction && focusId) document.getElementById(focusId)?.focus({preventScroll: true});
    return true;
  }
  async function jsonRequest(url, data, timeout) {
    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(url, {method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
      let result;
      try { result = await response.json(); }
      catch (_) { throw new Error(response.redirected || response.status === 403 ? '登录或页面验证已过期，请刷新页面后重试。' : '服务器未返回有效结果，请稍后刷新确认。'); }
      if (!result || typeof result.success !== 'boolean' || !result.data) {
        throw new Error('登录或页面验证已过期，请刷新页面后重试。');
      }
      return result;
    } finally { clearTimeout(timeoutId); }
  }
  function updateNative(data, open = false) {
    if (data.nonce) config.nonce = data.nonce;
    const selector = `.jyc-native-review[data-jyc-kind="${data.kind}"][data-jyc-object="${Number(data.object_id)}"]`;
    if (data.row) {
      const row = document.getElementById(`comment-${Number(data.object_id)}`);
      const filter = new URL(location.href).searchParams.get('comment_status') || 'all';
      const status = data.comment_status === 'unapproved' ? 'moderated' : data.comment_status;
      if (row && !['all', 'mine'].includes(filter) && filter !== status) row.remove();
      else if (row) {
        const template = document.createElement('template'); template.innerHTML = data.row.trim();
        const next = template.content.querySelector('tr');
        if (next) {
          row.replaceWith(next);
          // Core binds its moderation links per row, including after quick edits.
          if (window.jQuery && next.parentElement?.wpList) next.parentElement.wpList.process(window.jQuery(next));
          next.querySelectorAll('a.aria-button-if-js').forEach(link => link.setAttribute('role', 'button'));
        }
      }
    } else {
      document.querySelectorAll(selector).forEach(node => { node.outerHTML = data.summary; });
    }
    if (data.counts) {
      for (const [view, key] of Object.entries({all: 'all', moderated: 'moderated', approved: 'approved', spam: 'spam', trash: 'trash'})) {
        const node = document.querySelector(`.subsubsub .${view} .count`);
        if (node) node.textContent = `(${Number(data.counts[key] || 0).toLocaleString()})`;
      }
      document.querySelectorAll('#adminmenu .awaiting-mod .pending-count, #wp-admin-bar-comments .ab-label').forEach(node => { node.textContent = String(data.pending_total); });
    }
    if (open) {
      root.querySelectorAll('dialog[open]').forEach(dialog => dialog.close());
      section().innerHTML = data.dialog;
      const dialog = section().querySelector('dialog');
      if (!dialog) throw new Error('复核窗口暂时无法打开，请重试。');
      dialog.showModal();
      dialog.dispatchEvent(new CustomEvent('jyc:review-open', {bubbles: true}));
    }
  }
  async function loadNative(kind, id) {
    const data = new FormData();
    data.set('action', 'jyc_native_review'); data.set('_wpnonce', config.nonce);
    data.set('kind', kind); data.set('object_id', String(id));
    const response = await jsonRequest(config.ajaxUrl, data, 25000);
    if (!response.success) throw new Error(response.data.message || '暂时无法读取审核任务。');
    return response.data;
  }
  if (native) {
    // Core moderation changes the row class after its AJAX request succeeds.
    // Re-read the recorded decision rather than guessing from a published status.
    const pendingRows = new Map();
    const observer = new MutationObserver(records => {
      for (const record of records) {
        const row = record.target;
        if (!row.matches?.('tr[id^="comment-"]')) continue;
        const widget = row.querySelector('.jyc-native-review[data-jyc-kind="comment"]');
        const state = row.classList.contains('unapproved') ? '0' : row.classList.contains('spam') ? 'spam' : row.classList.contains('trash') ? 'trash' : '1';
        if (!widget || widget.dataset.commentState === state) continue;
        clearTimeout(pendingRows.get(row.id));
        pendingRows.set(row.id, setTimeout(async () => {
          pendingRows.delete(row.id);
          if (!row.isConnected) return;
          try { updateNative(await loadNative('comment', widget.dataset.jycObject)); }
          catch (error) {
            const button = widget.querySelector('[data-jyc-native-open]');
            if (button) button.textContent = '读取结果失败，点击重试';
          }
        }, 200));
      }
    });
    const table = document.getElementById('the-comment-list');
    if (table) observer.observe(table, {attributes: true, attributeFilter: ['class'], subtree: true});
  }
  function schedule(delay = 5000) {
    clearTimeout(timer);
    if (section()?.dataset.tab === 'tasks' || Number(root.querySelector('[data-jyc-url-status]')?.dataset.pending) > 0) timer = setTimeout(() => poll(), section()?.dataset.tab === 'settings' ? Math.min(delay, 2000) : delay);
  }
  async function pollUrlReports() {
    if (busy || polling || document.hidden) { schedule(); return; }
    polling = true;
    const content = section();
    const data = new FormData();
    data.set('action', 'jyc_admin_snapshot'); data.set('_wpnonce', config.nonce); data.set('tab', 'settings');
    try {
      const response = await jsonRequest(config.ajaxUrl, data, 25000);
      if (!response.success || !response.data.url_rules) throw new Error(response.data.message || '暂时无法读取更新进度。');
      const node = content?.querySelector('[data-jyc-url-status]');
      if (!busy && content === section() && node) {
        node.textContent = response.data.message;
        node.dataset.pending = String(response.data.url_rules.pending);
        if (response.data.nonce) config.nonce = response.data.nonce;
      }
    } catch (error) {
      const node = content?.querySelector('[data-jyc-url-status]');
      if (content === section() && node) node.textContent = '更新进度暂时不可用，将稍后重试。';
    } finally { polling = false; schedule(); }
  }
  // Poll every 5 s while results change; back off to 30 s while the list stays the same.
  function pollDelay() {
    return unchangedPolls < 3 ? 5000 : Math.min(30000, 5000 * 2 ** (unchangedPolls - 2));
  }
  async function poll(manual = false) {
    if (section()?.dataset.tab === 'settings') { if (Number(root.querySelector('[data-jyc-url-status]')?.dataset.pending) > 0) await pollUrlReports(); return; }

    if (busy || polling || document.hidden || section()?.dataset.tab !== 'tasks') { schedule(); return; }
    if (interactionPending()) { refreshLabel('正在选择或填写，已暂缓自动更新'); schedule(); return; }
    polling = true;
    if (manual) { refreshLabel('正在更新进度…'); unchangedPolls = 0; }
    const content = section();
    const data = new FormData();
    new URL(location.href).searchParams.forEach((value, key) => data.set(key, value));
    data.set('action', 'jyc_admin_snapshot'); data.set('_wpnonce', config.nonce); data.set('tab', 'tasks'); data.set('version', version);
    let delay;
    try {
      const response = await jsonRequest(config.ajaxUrl, data, 25000);
      if (!response.success) throw new Error(response.data.message || '进度暂时无法更新。');
      // Do not replace a view if the user started interacting while this read was in flight.
      if (!busy && content === section() && !interactionPending()) {
        if (response.data.version !== version) adopt(response.data, false);
        else unchangedPolls++;
        refreshLabel('进度已更新 · ' + new Date().toLocaleTimeString('zh-CN', {hour12: false}));
      }
      pollFailures = 0;
      delay = pollDelay();
    } catch (error) {
      delay = Math.min(60000, 10000 * ++pollFailures);
      refreshLabel(error.name === 'AbortError' ? '进度更新超时，将自动重试' : error.message + ' 将稍后重试。');
    } finally { polling = false; schedule(delay); }
  }
  document.addEventListener('visibilitychange', () => { if (!document.hidden) { clearTimeout(timer); unchangedPolls = 0; poll(); } });
  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !root.contains(form)) return;
    if (busy) { event.preventDefault(); return; }
    const operation = event.submitter?.name === 'operation' ? event.submitter.value : form.querySelector('[name="operation"]')?.value;
    if (!operation) {
      if (form.method.toLowerCase() === 'get') {
        refreshLabel('正在加载所选页面…');
        const submitter = event.submitter; if (submitter) { submitter.disabled = true; submitter.textContent = '正在加载…'; }
      }
      return;
    }
    event.preventDefault();
    const selected = operation === 'dispose' ? [...form.elements].filter(node => node.name === 'task_ids[]' && node.checked).length : 0;
    if (operation === 'dispose' && !selected) {
      show('请先勾选要处理的内容。', 'warning', true); return;
    }
    if (selected > 50) {
      show('每次最多处理 50 条，请减少勾选数量。', 'warning', true); return;
    }
    const data = new FormData(form);
    if (event.submitter?.name) data.set(event.submitter.name, event.submitter.value);
    data.set('_jyc_async', '1');
    if (native) {
      data.set('_jyc_native', '1');
      data.set('comments_listing', new URL(location.href).searchParams.get('comment_status') || 'all');
      data.set('p', new URL(location.href).searchParams.get('p') || '0');
    }
    // Capture fields before disabling buttons, so the request remains complete.
    const buttons = [...root.querySelectorAll('button, input, select, textarea')].map(button => [button, button.disabled]);
    const submitter = event.submitter;
    const original = submitter?.textContent;
    busy = true; clearTimeout(timer); form.setAttribute('aria-busy', 'true');
    buttons.forEach(([button]) => { button.disabled = true; });
    if (submitter?.tagName === 'BUTTON') submitter.textContent = labels[operation] || '正在处理…';
    // WordPress submit_button renders input[type=submit].
    const originalValue = submitter?.value;
    if (submitter?.tagName === 'INPUT') submitter.value = labels[operation] || '正在处理…';
    show(labels[operation] || '正在处理…');
    try {
      const response = await jsonRequest(form.getAttribute('action'), data, 120000);
      const result = response.data;
      if (response.success && form.dataset.imageSaveNotice) {result.message += ' ' + form.dataset.imageSaveNotice; result.type = 'warning';}
      if (response.success) {
        if (native && result.native) updateNative(result.native, true);
        else adopt(result, true);
      }
      show(result.message || '操作已完成。', result.type || (response.success ? 'success' : 'error'), true);
      if (response.success && result.type === 'warning') root.querySelector('[aria-invalid="true"]')?.focus({preventScroll: true});
    } catch (error) {
      show(error.name === 'AbortError' ? '等待结果超时，操作可能仍在执行。请先刷新确认，避免重复提交。' : error.message + ' 操作可能已提交，请先确认结果，避免重复操作。', 'error', true);
    } finally {
      busy = false; form.removeAttribute('aria-busy');
      buttons.forEach(([button, disabled]) => { button.disabled = disabled; });
      if (submitter?.tagName === 'BUTTON') submitter.textContent = original;
      if (submitter?.tagName === 'INPUT') submitter.value = originalValue;
      syncSelection();
      schedule();
    }
  });
  document.addEventListener('click', async event => {
    const target = event.target.closest('a, button');
    if (!target) return;
    if (native && target.matches('[data-jyc-native-open]')) {
      event.preventDefault(); if (busy) return;
      const widget = target.closest('.jyc-native-review');
      if (!widget) return;
      busy = true; const label = target.textContent; target.disabled = true; target.textContent = '正在读取…';
      try { updateNative(await loadNative(widget.dataset.jycKind, widget.dataset.jycObject), true); }
      catch (error) { show(error.name === 'AbortError' ? '读取超时，请重试。' : error.message, 'error', true); }
      finally { busy = false; target.disabled = false; target.textContent = label; }
      return;
    }
    if (!root.contains(target)) return;
    if (busy && (target.tagName === 'A' || target.matches('[data-jyc-refresh]'))) { event.preventDefault(); return; }
    if (target.matches('[data-jyc-generate-name]')) {
      event.preventDefault();
      if (busy) return;
      const input = target.closest('form')?.querySelector('[name="public_name"]');
      if (!input) return;
      const prefixes = ['清风','晨光','竹影','星河','朝露','云帆','松涛','海棠','溪月','晴岚','山泉','秋叶'];
      const suffixes = ['书友','读者','行者','来客'];
      const random = max => {
        const range = 0x100000000, ceiling = range - range % max, bytes = new Uint32Array(1);
        do { crypto.getRandomValues(bytes); } while (bytes[0] >= ceiling);
        return bytes[0] % max;
      };
      let name;
      do { name = prefixes[random(prefixes.length)] + suffixes[random(suffixes.length)] + (100000 + random(900000)); } while (name === input.value);
      input.value = name;
      input.dispatchEvent(new Event('input', {bubbles: true}));
      show(`已生成“${name}”，尚未保存。确认后点击“改名并重新检查”。`, 'info');
      input.focus({preventScroll: true}); input.select();
      return;
    }
    if (target.matches('[data-jyc-open-item]')) {
      event.preventDefault();
      const dialog = document.getElementById(target.dataset.jycOpenItem);
      if (dialog && root.contains(dialog)) { const message = dialog.querySelector('.jyc-item-feedback'); if (message) message.hidden = true; dialog.showModal(); dialog.dispatchEvent(new CustomEvent('jyc:review-open', {bubbles: true})); }
      return;
    }
    if (target.matches('[data-jyc-close-item]')) { event.preventDefault(); target.closest('dialog')?.close(); return; }
    if (target.matches('[data-jyc-refresh]')) { event.preventDefault(); poll(true); return; }
  });
  ready(); schedule();
})();
