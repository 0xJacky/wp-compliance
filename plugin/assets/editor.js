(() => {
  'use strict';
  // After a publish click the post is held 待审 while it is checked. Show how the check is going
  // in the editor and, once the post is published, update the editor without a page reload.
  const config = window.jycEditor;
  const wp = window.wp || {};
  if (!config || !wp.data || !wp.apiFetch || !window.fetch) return;
  const NOTICE = 'jyc-publication';
  const editor = () => wp.data.select('core/editor');
  const notices = () => wp.data.dispatch('core/notices');
  // The editor's own save notice ("草稿已保存") misleads for a post held for its check.
  const SAVE_NOTICES = ['editor-save', 'SAVE_POST_NOTICE_ID'];
  let timer = 0, watching = false, saving = false, delay = 0, failures = 0;

  async function state(id) {
    const body = new URLSearchParams({action: 'jyc_publication_state', _wpnonce: config.nonce, post: String(id)});
    const response = await fetch(config.ajaxUrl, {method: 'POST', credentials: 'same-origin', body});
    const json = await response.json();
    if (!json.success) throw new Error(json.data?.message || '无法读取检查结果。');
    return json.data;
  }
  function show(type, message, actions = []) {
    notices().createNotice(type, message, {id: NOTICE, isDismissible: type !== 'info', actions});
  }
  // Load the published post into the editor so its status and buttons change at once.
  async function reload() {
    const type = editor().getCurrentPostType();
    const id = editor().getCurrentPostId();
    const base = wp.data.select('core').getPostType(type)?.rest_base || (type === 'page' ? 'pages' : 'posts');
    const record = await wp.apiFetch({path: `/wp/v2/${base}/${id}?context=edit`});
    wp.data.dispatch('core').receiveEntityRecords('postType', type, [record], undefined, true);
  }
  function later() {
    // Quick at first, when most checks finish; then every eight seconds.
    delay = Math.min(delay ? delay + 1000 : 1500, 8000);
    timer = window.setTimeout(poll, delay);
  }
  async function poll() {
    timer = 0;
    let current;
    try {
      current = await state(editor().getCurrentPostId());
      failures = 0;
    } catch (error) {
      if (++failures >= 5) {
        watching = false;
        show('warning', `${error.message} 刷新页面可查看最新状态。`);
        return;
      }
      later();
      return;
    }
    if (current.state === 'checking') {
      SAVE_NOTICES.forEach(id => notices().removeNotice(id));
      show('info', current.message);
      later();
      return;
    }
    watching = false;
    if (current.state === 'published' || current.state === 'scheduled') {
      try {
        await reload();
      } catch (error) {
        show('success', `${current.message} 刷新页面可看到最新状态。`);
        return;
      }
      show('success', current.message, current.link ? [{label: '查看文章', url: current.link}] : []);
    } else if (current.state === 'review' || current.state === 'failed') {
      // The publish panel would offer to publish the same content again.
      wp.data.dispatch('core/editor').closePublishSidebar?.();
      show(current.state === 'review' ? 'warning' : 'error', current.message,
        config.reviewUrl ? [{label: '查看审核结果', url: config.reviewUrl}] : []);
    } else {
      notices().removeNotice(NOTICE);
    }
  }
  function watch() {
    if (watching) return;
    watching = true;
    delay = 0;
    failures = 0;
    window.clearTimeout(timer);
    poll();
  }
  wp.data.subscribe(() => {
    const ed = editor();
    if (!ed || !ed.getCurrentPostId()) return;
    const was = saving;
    saving = ed.isSavingPost() && !ed.isAutosavingPost();
    // Start outside this listener: changing notices from inside it would call it again.
    if (was && !saving && ed.didPostSaveRequestSucceed() && ed.getCurrentPostAttribute('status') === 'pending') {
      window.setTimeout(watch, 0);
    }
  });
  // A post reopened while its check is still running picks up where it left off.
  const start = () => {
    const ed = editor();
    if (ed?.getCurrentPostId() && ed.getCurrentPostAttribute('status') === 'pending') watch();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
