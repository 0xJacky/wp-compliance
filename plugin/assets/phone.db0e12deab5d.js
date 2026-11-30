(() => {
  const config = window.JYC;
  if (!config) return;
  const dialog = document.getElementById('jyc-phone-dialog');
  const states = new Map();
  let previousFocus = null;
  let sessionPending = null;
  const canComment = session => !!session && (session.can_comment === true || session.verified === true);
  const safeTarget = value => {
    try { const url = new URL(value || location.href, location.href); if (url.origin === location.origin) { url.searchParams.delete('jyc_phone'); return url.href; } } catch (_) {}
    return location.origin + location.pathname + location.search + '#respond';
  };
  const draftKey = () => { const url = new URL(safeTarget(location.href)); return 'jyc-comment-draft:' + url.pathname + url.search; };
  function preserveDraft() {
    const field = document.querySelector('textarea#comment, #commentform textarea[name="comment"]');
    if (!field || !field.value) return;
    try { sessionStorage.setItem(draftKey(), JSON.stringify({text: field.value, at: Date.now()})); } catch (_) {}
  }
  function restoreDraft() {
    try {
      const stored = sessionStorage.getItem(draftKey());
      if (!stored) return true;
      const draft = JSON.parse(stored);
      if (Date.now() - draft.at > 300000) { sessionStorage.removeItem(draftKey()); return true; }
      const field = document.querySelector('textarea#comment, #commentform textarea[name="comment"]');
      if (field && field.getClientRects().length) { if (!field.value && typeof draft.text === 'string') field.value = draft.text; sessionStorage.removeItem(draftKey()); return true; }
      return false;
    } catch (_) { return true; }
  }
  function visit(target) {
    preserveDraft();
    const url = new URL(safeTarget(target));
    if (url.origin === location.origin && url.pathname === location.pathname && url.search === location.search) {
      history.replaceState(history.state, '', url.href); location.reload();
    } else location.assign(url.href);
  }
  async function request(url, options = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 30000);
    try {
      const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', ...options, signal: controller.signal});
      let data;
      try { data = await response.json(); } catch (_) { throw new Error('服务暂时不可用，请稍后重试。'); }
      if (!response.ok || data.success === false) { const error = new Error(data.message || data.data?.message || '请求失败，请稍后重试。'); error.code = data.code || data.data?.code || ''; throw error; }
      return data;
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('请求超时，请稍后重试。');
      if (error instanceof TypeError) throw new Error('网络暂时不可用，请稍后重试。');
      throw error;
    } finally { clearTimeout(timer); }
  }
  function freshSession() {
    if (!sessionPending) sessionPending = request(config.sessionUrl).finally(() => { sessionPending = null; });
    return sessionPending;
  }
  document.querySelectorAll('[data-jyc-phone-form]').forEach(form => {
    const root = form.closest('[data-jyc-auth]');
    const send = form.querySelector('[data-jyc-send]');
    const submit = form.querySelector('[data-jyc-submit]');
    const status = form.querySelector('[data-jyc-status]');
    const state = {form, root, ready: null, session: null, challenge: '', challengePhone: '', retryAt: 0, timer: null, sending: false, verifying: false};
    const message = text => { status.textContent = text; };
    const accountLink = root.querySelector('[data-jyc-account]');
    state.target = value => {
      form.elements.redirect_to.value = safeTarget(value);
      const native = new URL(config.nativeLogin, location.href); native.searchParams.set('redirect_to', form.elements.redirect_to.value); accountLink.href = native.href;
    };
    state.target(form.elements.redirect_to.value);
    state.load = (force = false) => {
      if (!state.ready || force) {
        state.ready = freshSession().then(result => {
          const session = result.data;
          if (!session || typeof session.csrf !== 'string') throw new Error('验证会话未准备好，请重试。');
          state.session = session;
          root.querySelector('[data-jyc-title]').textContent = session.phone_exempt ? '可以直接评论' : session.verified ? '手机号已验证' : (session.logged_in ? '绑定手机号' : '手机号登录');
          root.querySelector('[data-jyc-hint]').textContent = canComment(session) ? '可以返回原页面继续评论。' : (session.logged_in ? '验证手机号后，继续使用当前账号发表评论。' : '首次验证会自动创建账号，前台使用昵称。');
          form.hidden = canComment(session);
          root.querySelector('[data-jyc-verified]').hidden = !canComment(session);
          root.querySelector('[data-jyc-verified]').textContent = session.phone_exempt ? '管理员无需验证手机号，可以继续评论。' : '你的账号已完成手机号验证，可以继续评论。';
          root.querySelector('[data-jyc-continue]').hidden = !canComment(session);
          if (!state.verifying) submit.textContent = session.logged_in ? '验证并继续' : '登录并继续';
          return session;
        }).catch(error => { state.ready = null; message(error.message); throw error; });
      }
      return state.ready;
    };
    const call = async (path, body) => {
      const session = await state.load();
      return request(config.api + path, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-JYC-CSRF': session.csrf, ...(session.nonce ? {'X-WP-Nonce': session.nonce} : {})}, body: JSON.stringify(body)});
    };
    const countdown = () => {
      const seconds = Math.max(0, Math.ceil((state.retryAt - Date.now()) / 1000));
      send.disabled = seconds > 0;
      send.textContent = seconds > 0 ? `${seconds} 秒后重发` : '获取验证码';
      if (!seconds && state.timer) { clearInterval(state.timer); state.timer = null; }
    };
    form.elements.phone.addEventListener('input', () => {
      if (state.challenge && form.elements.phone.value !== state.challengePhone) {
        state.challenge = ''; form.elements.code.value = ''; state.retryAt = 0; countdown(); message('手机号已改变，请重新获取验证码。');
      }
    });
    send.addEventListener('click', async () => {
      if (state.sending || Date.now() < state.retryAt) return;
      const phone = form.elements.phone.value.trim();
      if (!/^1[3-9][0-9]{9}$/.test(phone)) { message('请输入中国大陆 11 位手机号。'); form.elements.phone.focus(); return; }
      if (!form.elements.consent.checked) { message('请先阅读并同意隐私政策。'); form.elements.consent.focus(); return; }
      state.sending = true; send.disabled = true; message('正在发送验证码…');
      try {
        const session = await state.load(true);
        if (canComment(session)) return;
        const result = await call('send', {phone, consent: true});
        if (form.elements.phone.value.trim() !== phone) { state.challenge = ''; message('手机号已改变，请重新获取验证码。'); return; }
        state.challenge = result.challenge; state.challengePhone = phone;
        message('验证码已发送，5 分钟内有效。');
        state.retryAt = Date.now() + Math.max(1, Number(result.retry_after) || 60) * 1000;
        if (state.timer) clearInterval(state.timer);
        countdown(); state.timer = setInterval(countdown, 1000); form.elements.code.focus();
      } catch (error) { message(error.message); } finally { state.sending = false; if (Date.now() >= state.retryAt) send.disabled = false; }
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (state.verifying) return;
      if (!state.challenge || form.elements.phone.value.trim() !== state.challengePhone) { message('请先获取当前手机号的验证码。'); return; }
      if (!form.elements.consent.checked) { message('请先阅读并同意隐私政策。'); form.elements.consent.focus(); return; }
      if (!/^[0-9]{6}$/.test(form.elements.code.value)) { message('请输入六位验证码。'); form.elements.code.focus(); return; }
      state.verifying = true; submit.disabled = true; submit.textContent = '正在验证…'; message('正在验证…');
      try {
        const session = await state.load(true);
        if (canComment(session)) return;
        const result = await call('verify', {challenge: state.challenge, code: form.elements.code.value, redirect_to: form.elements.redirect_to.value});
        state.challenge = ''; message('验证成功，正在返回…');
        if (!dialog || !dialog.contains(form) || dialog.open) visit(result.redirect);
        else state.ready = null;
      } catch (error) { message(error.message); } finally { state.verifying = false; submit.disabled = false; submit.textContent = state.session?.logged_in ? '验证并继续' : '登录并继续'; }
    });
    root.querySelector('[data-jyc-continue]').addEventListener('click', () => visit(form.elements.redirect_to.value));
    states.set(form, state); send.disabled = false; submit.disabled = false;
    if (!dialog || !dialog.contains(form)) state.load().catch(() => {});
  });
  function fallback(target) {
    const url = new URL(config.nativeLogin, location.href); url.searchParams.set('jyc_phone', '1'); url.searchParams.set('redirect_to', safeTarget(target));
    location.assign(url.href);
  }
  function open(target, trigger) {
    target = safeTarget(target);
    // A theme may embed wp-login.php in an iframe. Open the parent article's dialog.
    if (window.parent !== window) {
      try {
        if (window.parent.location.origin === location.origin && window.parent.document.getElementById('jyc-phone-dialog')) {
          window.parent.postMessage({type: 'jyc:phone-open', redirect: window.parent.location.href}, location.origin); return;
        }
      } catch (_) {}
    }
    if (!dialog || typeof dialog.showModal !== 'function') { fallback(target); return; }
    const state = states.get(dialog.querySelector('[data-jyc-phone-form]'));
    if (!state) { fallback(target); return; }
    previousFocus = trigger || document.activeElement; state.target(target);
    if (!dialog.open) dialog.showModal();
    document.documentElement.classList.add('jyc-auth-open');
    (state.form.hidden ? state.root.querySelector('[data-jyc-continue]') : state.form.elements.phone).focus();
    const initialFocus = document.activeElement;
    state.load(true).then(session => {
      if (dialog.open && document.activeElement === initialFocus) (canComment(session) ? state.root.querySelector('[data-jyc-continue]') : state.form.elements.phone).focus();
    }).catch(() => {});
  }
  document.addEventListener('click', event => {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const anchor = event.target instanceof Element ? event.target.closest('a,button[data-jyc-phone-open]') : null;
    if (!anchor) return;
    if (anchor.hasAttribute('data-jyc-account')) {
      event.preventDefault(); event.stopImmediatePropagation();
      const current = new URL(location.href);
      const native = new URL(config.nativeLogin, location.href);
      if (dialog?.open && current.pathname === native.pathname && !current.searchParams.has('jyc_phone')) dialog.close();
      else { preserveDraft(); location.assign(safeTarget(anchor.href)); }
      return;
    }
    let target = location.href;
    let isTrigger = anchor.hasAttribute('data-jyc-phone-open');
    if (anchor instanceof HTMLAnchorElement) {
      try {
        const url = new URL(anchor.href, location.href);
        isTrigger = isTrigger || (url.origin === location.origin && url.searchParams.get('jyc_phone') === '1');
        target = url.searchParams.get('redirect_to') || location.href;
      } catch (_) { return; }
    }
    if (!isTrigger) return;
    event.preventDefault(); event.stopImmediatePropagation(); open(target, anchor);
  }, true);
  window.addEventListener('message', event => {
    if (event.origin === location.origin && event.source !== window && event.data?.type === 'jyc:phone-open') open(event.data.redirect, document.activeElement);
  });
  if (dialog) {
    dialog.addEventListener('keydown', event => {
      if (event.key !== 'Tab') return;
      const controls = Array.from(dialog.querySelectorAll('button:not([disabled]),a[href],input:not([type=hidden]):not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])')).filter(el => el.getClientRects().length > 0);
      if (!controls.length) return;
      const index = controls.indexOf(document.activeElement);
      const next = (index + (event.shiftKey ? -1 : 1) + controls.length) % controls.length;
      event.preventDefault(); controls[next].focus();
    });
    dialog.querySelector('[data-jyc-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => {
      const rect = dialog.getBoundingClientRect();
      if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
    });
    dialog.addEventListener('close', () => {
      document.documentElement.classList.remove('jyc-auth-open');
      if (previousFocus?.isConnected && typeof previousFocus.focus === 'function') previousFocus.focus();
    });
    if (new URL(location.href).searchParams.get('jyc_phone') === '1') open(location.href, null);
  }
  const commentForm = document.getElementById('commentform');
  if (commentForm) {
    let checked = false, checking = false, submitting = false, replay = false;
    const commentTarget = () => { const url = new URL(safeTarget(location.href)); if (document.getElementById('respond')) url.hash = 'respond'; return url.href; };
    const showCommentAuth = session => {
      if (canComment(session)) {
        (commentForm.closest('#respond') || commentForm).querySelectorAll('.jyc-comment-auth').forEach(node => node.remove());
        return;
      }
      if (commentForm.querySelector('[data-jyc-phone-open]')) return;
      const prompt = document.createElement('p'); prompt.className = 'jyc-comment-auth';
      prompt.append(document.createTextNode(session.logged_in ? '发表评论前请先 ' : '登录后即可发表评论。'));
      const link = document.createElement('a'); link.textContent = session.logged_in ? '验证手机号' : '手机号登录';
      link.setAttribute('data-jyc-phone-open', '');
      const url = new URL(config.nativeLogin, location.href); url.searchParams.set('jyc_phone', '1'); url.searchParams.set('redirect_to', commentTarget()); link.href = url.href;
      prompt.append(link); commentForm.prepend(prompt);
    };
    // Custom theme comment forms may bypass comment_form_defaults. Adapt on interaction.
    commentForm.addEventListener('focusin', async () => {
      restoreDraft();
      if (checked || checking) return;
      checking = true;
      try { const result = await freshSession(); showCommentAuth(result.data); checked = true; } catch (_) {} finally { checking = false; }
    });
    const nativeSubmit = submitter => {
      replay = true;
      try {
        if (typeof commentForm.requestSubmit === 'function') commentForm.requestSubmit(submitter || undefined);
        else if (commentForm.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}))) HTMLFormElement.prototype.submit.call(commentForm);
      } finally { replay = false; }
    };
    commentForm.addEventListener('submit', async event => {
      if (replay) { replay = false; return; }
      event.preventDefault(); event.stopImmediatePropagation();
      if (submitting) return;
      submitting = true;
      const submitter = event.submitter;
      try {
        const result = await freshSession(); const session = result.data;
        if (!canComment(session)) { if (session) showCommentAuth(session); open(commentTarget(), submitter); return; }
        nativeSubmit(submitter);
      } catch (error) { replay = false; if (error.code === 'jyc_disabled') nativeSubmit(submitter); else open(commentTarget(), submitter); } finally { submitting = false; }
    }, true);
    if (!restoreDraft() && typeof IntersectionObserver === 'function') {
      const observer = new IntersectionObserver(entries => { if (entries.some(entry => entry.isIntersecting) && restoreDraft()) observer.disconnect(); });
      observer.observe(commentForm); setTimeout(() => observer.disconnect(), 300000);
    }
  } else restoreDraft();
})();
