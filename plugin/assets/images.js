(() => {
  'use strict';
  const config = window.jycImages, dialog = document.getElementById('jyc-image-editor');
  if (!config || !dialog || !window.fetch || !dialog.showModal) return;
  const surface = dialog.querySelector('.jyc-image-surface');
  if (!surface) return;
  let inlineHost = null, savedStale = false, reviewContext = null;
  const primaryForm = () => inlineHost?.closest('dialog')?.querySelector('.jyc-review-pass');
  const isOpen = () => dialog.open || !!inlineHost?.closest('dialog[open]');
  const find = selector => surface.querySelector(selector);
  const choices = find('[data-image-choices]');
  const canvas = find('canvas'), ctx = canvas.getContext('2d');
  const placeholder = find('[data-image-placeholder]');
  // The editor is shown right away; the image area holds a placeholder until the original loads.
  function showPlaceholder(text) { placeholder.textContent = text; placeholder.hidden = false; canvas.hidden = true; }
  const feedback = find('.jyc-image-feedback'), reason = find('[data-image-reason]');
  const frame = find('.jyc-image-canvas'), zoomLevel = find('[data-image-zoom-level]');
  let zoom = 0; // 0 fits the frame; otherwise CSS pixels per image pixel.
  let current = null, original = null, boxes = [], drag = null, busy = false, saving = false, sequence = 0;
  let gallery = [], galleryIndex = 0, scopeNote = '';
  // Explain which images are listed: only the flagged ones, or all of them for older reports.
  function describeScope(scope) {
    if (!scope) return '';
    if (scope.flagged === null && scope.total > 1) return `无法确定是哪张图片有问题，因此列出了全部 ${scope.total} 张；重新检查后会只列出有问题的图片。`;
    if (scope.flagged && scope.flagged < scope.total) return `只列出有问题的 ${scope.flagged} 张图片（共 ${scope.total} 张）。`;
    return '';
  }
  const drafts = new Map(), viewed = new Set();
  const unviewed = () => gallery.length > 1 ? gallery.filter(image => !viewed.has(image.id)) : [];
  const passing = form => ['approve','acknowledge'].includes(form?.querySelector('[name="intent"]')?.value);
  const previousImage = find('[data-image-prev]'), nextImage = find('[data-image-next]'), imagePosition = find('[data-image-position]');
  const pendingDrafts = () => [...drafts.entries()].filter(([id,draft]) => id !== current?.id && draft.boxes.length);
  function status(text, type = 'info') {
    feedback.textContent = text; feedback.dataset.type = type;
    feedback.setAttribute('role', type === 'error' ? 'alert' : 'status');
    if (type === 'error') { feedback.focus({preventScroll: true}); feedback.scrollIntoView({block: 'nearest'}); }
  }
  function controls() {
    surface.querySelectorAll('button,input,select').forEach(node => { node.disabled = busy && (!node.matches('[data-image-close]') || saving); });
    find('[data-image-save]').disabled = busy || !current || !boxes.length;
    surface.querySelectorAll('[data-image-zoom-out],[data-image-zoom-in],[data-image-zoom-fit],[data-image-zoom-actual]').forEach(node => { node.disabled = !original || saving; });
    find('[data-image-undo]').disabled = busy || !boxes.length;
    find('[data-image-reset]').disabled = busy || !boxes.length;
    find('[data-image-count]').textContent = boxes.length ? `已框选 ${boxes.length} 处` : '尚未框选';
    choices.hidden = gallery.length < 2;
    previousImage.disabled = busy || galleryIndex <= 0;
    nextImage.disabled = busy || galleryIndex >= gallery.length - 1;
    const shown = gallery[galleryIndex];
    imagePosition.textContent = gallery.length ? `第 ${galleryIndex + 1} / ${gallery.length} 张 · ${shown.title || '未命名图片'}${shown.reasons?.length ? ' · 问题：' + shown.reasons.join('；') : ''}` : '';
    surface.setAttribute('aria-busy', String(busy));
    const review = inlineHost?.closest('dialog');
    if (review) {
      review.querySelectorAll('form button,form input,form select,form textarea').forEach(node => { node.disabled = saving || savedStale; });
      const form = primaryForm(), button = form?.querySelector('button[type="submit"]');
      form?.querySelectorAll('button,input,select,textarea').forEach(node => {node.disabled = busy || saving;});
      if (button) {
        button.dataset.imageBaseLabel ||= button.textContent;
        const approving = form.querySelector('[name="intent"]').value === 'approve';
        const unseen = passing(form) ? unviewed().length : 0;
        button.textContent = saving ? '正在保存图片…' : pendingDrafts().length ? (boxes.length ? '保存当前图片' : '继续处理待保存图片') : boxes.length ? (approving ? '保存打码并通过公开' : '保存打码并确认复核') : unseen ? `还有 ${unseen} 张图片未查看` : button.dataset.imageBaseLabel;
        button.disabled = busy || saving;
      }
      review.querySelectorAll('[data-jyc-close-item]').forEach(node => { node.disabled = saving; });
    }
  }
  async function request(action, values, timeout = 180000) {
    const data = new FormData(); data.set('action', `jyc_image_${action}`); data.set('nonce', config.nonce);
    Object.entries(values).forEach(([key,value]) => data.set(key, value));
    const controller = new AbortController(), timer = setTimeout(() => controller.abort(), timeout);
    try {
      const response = await fetch(config.ajaxUrl, {method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
      let result; try { result = await response.json(); } catch (_) { throw new Error('页面验证已过期或服务器未返回有效结果，请刷新后重试。'); }
      if (!result.success) throw new Error(result.data?.message || '图片处理未完成。');
      return result.data;
    } finally { clearTimeout(timer); }
  }
  function drawBox(box, pending = false) {
    const x = Math.floor(box.x * canvas.width), y = Math.floor(box.y * canvas.height);
    const w = Math.max(1, Math.ceil(box.w * canvas.width)), h = Math.max(1, Math.ceil(box.h * canvas.height));
    if (pending) { ctx.save(); ctx.fillStyle = 'rgba(34,113,177,.2)'; ctx.fillRect(x,y,w,h); ctx.strokeStyle = '#2271b1'; ctx.lineWidth = 2; ctx.strokeRect(x,y,w,h); ctx.restore(); return; }
    if (box.mode === 'solid') { ctx.fillStyle = '#1d2327'; ctx.fillRect(x,y,w,h); return; }
    if (box.mode === 'gaussian') { blurRegion(x,y,w,h); return; }
    const block = Math.max(2, Math.round(Math.max(8, Math.min(current.width,current.height)/50) * canvas.width/current.width));
    const tile = document.createElement('canvas'); tile.width = Math.max(1,Math.ceil(w/block)); tile.height = Math.max(1,Math.ceil(h/block));
    tile.getContext('2d').drawImage(canvas,x,y,w,h,0,0,tile.width,tile.height);
    ctx.save(); ctx.imageSmoothingEnabled = false; ctx.drawImage(tile,0,0,tile.width,tile.height,x,y,w,h); ctx.restore();
  }
  // Same blur strength and edge handling as Images::paint() on the server, so the preview
  // matches the saved image without a server round trip.
  function blurRegion(x, y, w, h) {
    const sigma = Math.max(4, Math.min(24, Math.min(current.width, current.height) / 40)) * canvas.width / current.width;
    const pad = Math.ceil(sigma * 3);
    const padded = document.createElement('canvas'); padded.width = w + pad * 2; padded.height = h + pad * 2;
    const p = padded.getContext('2d');
    p.drawImage(canvas, x, y, w, h, pad, pad, w, h);
    // Repeat edge pixels into the padding so nothing outside the box bleeds in.
    p.drawImage(canvas, x, y, 1, h, 0, pad, pad, h);
    p.drawImage(canvas, x + w - 1, y, 1, h, pad + w, pad, pad, h);
    p.drawImage(padded, 0, pad, padded.width, 1, 0, 0, padded.width, pad);
    p.drawImage(padded, 0, pad + h - 1, padded.width, 1, 0, pad + h, padded.width, pad);
    const blurred = document.createElement('canvas'); blurred.width = padded.width; blurred.height = padded.height;
    const b = blurred.getContext('2d');
    b.filter = `blur(${sigma}px)`;
    if (b.filter === 'none') {
      // Older browsers without canvas filters: approximate with a smoothed down-and-up scale.
      const small = document.createElement('canvas');
      small.width = Math.max(1, Math.round(padded.width / sigma)); small.height = Math.max(1, Math.round(padded.height / sigma));
      small.getContext('2d').drawImage(padded, 0, 0, small.width, small.height);
      b.drawImage(small, 0, 0, blurred.width, blurred.height);
    } else {
      b.drawImage(padded, 0, 0);
    }
    ctx.drawImage(blurred, pad, pad, w, h, x, y, w, h);
  }
  // Committed boxes only change outside a drag, so a drag reuses the image with them applied
  // instead of re-blurring every box on each pointer move.
  let baked = null, frameRequested = false;
  function redraw() {
    if (!original) return;
    if (!drag || !baked || baked.width !== canvas.width || baked.height !== canvas.height) {
      ctx.clearRect(0,0,canvas.width,canvas.height); ctx.drawImage(original,0,0,canvas.width,canvas.height);
      boxes.forEach(box => drawBox(box));
      baked ||= document.createElement('canvas'); baked.width = canvas.width; baked.height = canvas.height;
      baked.getContext('2d').drawImage(canvas,0,0);
    } else {
      ctx.clearRect(0,0,canvas.width,canvas.height); ctx.drawImage(baked,0,0);
    }
    if (drag) drawBox(rectangle(drag.start,drag.end),true);
    controls();
  }
  function boxesChanged() {
    redraw(); status(boxes.length ? '框选已更新，预览即保存效果，确认后保存。' : '框选已清除。');
  }
  function displayedScale() { return canvas.getBoundingClientRect().width / canvas.width || 1; }
  // Zoom keeps the image point under the cursor in place when an anchor event is given.
  function applyZoom(scale, anchor = null) {
    const before = canvas.getBoundingClientRect();
    const spot = anchor && before.width ? {x: (anchor.clientX - before.left) / before.width, y: (anchor.clientY - before.top) / before.height} : null;
    zoom = scale;
    if (zoom) {
      Object.assign(canvas.style, {maxWidth: 'none', maxHeight: 'none', width: `${Math.round(canvas.width * zoom)}px`, height: `${Math.round(canvas.height * zoom)}px`});
      frame.dataset.zoomed = '';
    } else {
      Object.assign(canvas.style, {maxWidth: '', maxHeight: '', width: '', height: ''});
      delete frame.dataset.zoomed;
    }
    if (spot) {
      const after = canvas.getBoundingClientRect();
      frame.scrollLeft += after.left + spot.x * after.width - anchor.clientX;
      frame.scrollTop += after.top + spot.y * after.height - anchor.clientY;
    }
    zoomLevel.textContent = zoom ? `${Math.round(zoom * 100)}%` : `适应窗口 · ${Math.round(displayedScale() * 100)}%`;
  }
  function zoomBy(factor, anchor = null) {
    if (!original) return;
    applyZoom(Math.min(8, Math.max(0.1, (zoom || displayedScale()) * factor)), anchor);
  }
  frame.addEventListener('wheel', event => {
    if (!original || !(event.ctrlKey || event.metaKey)) return;
    event.preventDefault(); zoomBy(event.deltaY < 0 ? 1.1 : 1 / 1.1, event);
  }, {passive: false});
  const point = event => { const bounds = canvas.getBoundingClientRect(); return {x: Math.min(1,Math.max(0,(event.clientX-bounds.left)/bounds.width)), y: Math.min(1,Math.max(0,(event.clientY-bounds.top)/bounds.height))}; };
  const rectangle = (a,b) => ({x: Math.min(a.x,b.x), y: Math.min(a.y,b.y), w: Math.abs(a.x-b.x), h: Math.abs(a.y-b.y), mode: find('[data-image-mode]').value});
  canvas.addEventListener('pointerdown',event => {
    if (busy || !original || boxes.length >= 30 || event.button !== 0) return;
    event.preventDefault(); canvas.setPointerCapture(event.pointerId); drag = {start: point(event), end: point(event), pointer: event.pointerId}; redraw();
  });
  canvas.addEventListener('pointermove',event => {
    if (!drag || drag.pointer !== event.pointerId) return;
    drag.end = point(event);
    if (!frameRequested) { frameRequested = true; requestAnimationFrame(() => { frameRequested = false; if (drag) redraw(); }); }
  });
  canvas.addEventListener('pointerup',event => {
    if (!drag || drag.pointer !== event.pointerId) return;
    const box = rectangle(drag.start,point(event)); drag = null;
    if (box.w * canvas.width >= 2 && box.h * canvas.height >= 2) {boxes.push(box);boxesChanged();} else redraw();
  });
  canvas.addEventListener('pointercancel',() => { drag = null; redraw(); });
  canvas.addEventListener('keydown',event => { if (!busy && ['Backspace','Delete'].includes(event.key)) {event.preventDefault();boxes.pop();boxesChanged();} });
  async function switchImage(index) {
    if (busy || index < 0 || index >= gallery.length || index === galleryIndex) return;
    if (current) drafts.set(current.id,{boxes: boxes.map(box => ({...box})),reason: reason.value,mode: find('[data-image-mode]').value});
    galleryIndex = index;
    await load(gallery[index].id,0,true);
  }
  previousImage.addEventListener('click',() => switchImage(galleryIndex - 1));
  nextImage.addEventListener('click',() => switchImage(galleryIndex + 1));
  choices.addEventListener('keydown',event => {
    if (!['ArrowLeft','ArrowRight'].includes(event.key)) return;
    event.preventDefault(); switchImage(galleryIndex + (event.key === 'ArrowLeft' ? -1 : 1));
  });
  async function load(id = 0, task = 0, keepGallery = false) {
    if (!keepGallery) {gallery = []; galleryIndex = 0; drafts.clear(); viewed.clear(); reviewContext = null; scopeNote = '';}
    const thisSequence = ++sequence; busy = true; current = null; original = null; boxes = []; drag = null; reason.value = ''; showPlaceholder('正在读取原图…'); find('[data-image-caption]').textContent = '正在读取图片信息…'; controls(); status('正在读取原图及 OSS 信息…');
    try {
      const data = await request('load',{id,task,review_task:reviewContext?.task_id || primaryForm()?.querySelector('[name="task_id"]')?.value || 0});
      if (thisSequence !== sequence) return;
      if (!reviewContext && data.review_context) reviewContext = data.review_context;
      if (data.scope) scopeNote = describeScope(data.scope);
      if (data.choices) {
        gallery = data.choices; galleryIndex = 0;
        await load(gallery[0].id,0,true); return;
      }
      const response = await fetch(data.preview,{credentials: 'same-origin'});
      if (!response.ok || !response.headers.get('Content-Type')?.startsWith('image/')) throw new Error('原图预览读取失败或已变化，请关闭后重新打开。');
      // createImageBitmap decodes off the main thread and, unlike Image.decode(), does not
      // wait for the page to be visible.
      const image = await createImageBitmap(await response.blob());
      if (thisSequence !== sequence) return;
      original?.close?.(); current = data; original = image; viewed.add(data.id); canvas.width = image.width; canvas.height = image.height;
      find('[data-image-caption]').textContent = `${data.title || '未命名图片'} · ${data.width} × ${data.height} · ${data.storage}`;
      if (data.public_url) { const link = document.createElement('a'); const url = new URL(data.public_url,location.href); if (['http:','https:'].includes(url.protocol)) {link.href=url.href;link.textContent='查看原链接';link.target='_blank';link.rel='noopener';find('[data-image-caption]').append(document.createTextNode(' · '),link);} }
      const draft = drafts.get(data.id);
      if (draft) {boxes = draft.boxes.map(box => ({...box})); reason.value = draft.reason; find('[data-image-mode]').value = draft.mode;}
      placeholder.hidden = true; canvas.hidden = false; redraw(); applyZoom(0);
      status((scopeNote ? scopeNote + ' ' : '') + (draft?.boxes.length ? '已恢复这张图片尚未保存的框选。' : '拖动框选需要遮挡的区域，保存前可以撤销。'));
    } catch (error) {
      if (thisSequence === sequence) showPlaceholder('图片未能读取，原因见上方提示。');
      status(error.name === 'AbortError' ? '读取超时，请关闭后重试。' : error.message,'error');
    }
    finally { if (thisSequence === sequence) { busy = false; controls(); } }
  }
  async function save(combined = false) {
    if (busy || !current) return;
    if (!boxes.length) {status('请先框选需要打码的区域。','error'); return;}
    busy = true; saving = true; controls(); status('正在备份、打码并同步图片，请勿重复提交…');
    let submitAfterSave = false, nextDraft = null;
    try {
      const result = await request('save',{id:current.id,revision:current.revision,boxes:JSON.stringify(boxes),reason:primaryForm()?.querySelector('[name="reason"]')?.value || reason.value,
        review_task:reviewContext?.task_id || 0,review_fingerprint:reviewContext?.fingerprint || '',review_nonce:reviewContext?.nonce || ''});
      if (inlineHost) {
        if (!result.review || !result.review_context) throw new Error('图片已保存，但复核信息未更新，请重新打开窗口核对。');
        savedStale = true; reviewContext = result.review_context;
        const form = primaryForm();
        form.querySelector('[name="task_id"]').value = result.review.task_id;
        form.querySelector('[name="fingerprint"]').value = result.review.fingerprint;
        let ticket = form.querySelector('[name="image_review_ticket"]');
        if (!ticket) {ticket = document.createElement('input'); ticket.type = 'hidden'; ticket.name = 'image_review_ticket'; form.append(ticket);}
        ticket.value = result.review.ticket;
        if (result.type === 'warning') form.dataset.imageSaveNotice = [form.dataset.imageSaveNotice,result.message].filter(Boolean).join(' ');
      }
      drafts.delete(result.id); await load(result.id,0,true);
      nextDraft = pendingDrafts()[0];
      submitAfterSave = combined && !nextDraft;
      if (isOpen()) status(result.message + (nextDraft ? ` 还有 ${pendingDrafts().length} 张图片待保存，接下来继续处理。` : ''),result.type || 'success');
    } catch (error) { status(error.name === 'AbortError' ? '等待保存结果超时，操作可能仍在执行。请先重新打开确认，避免重复提交。' : error.message,'error'); }
    finally { saving = false; busy = false; controls(); }
    if (submitAfterSave) primaryForm()?.requestSubmit();
    else if (nextDraft) {const index = gallery.findIndex(image => image.id === nextDraft[0]); if(index >= 0) await switchImage(index);}
  }
  document.addEventListener('submit',event => {
    if (!inlineHost?.closest('dialog')?.contains(event.target)) return;
    // Unsaved boxes and drafts belong to the main review button; any passing decision waits
    // until every listed image has been shown.
    const primary = event.target === primaryForm(), editing = primary && (boxes.length || pendingDrafts().length);
    const unseen = editing || !passing(event.target) ? [] : unviewed();
    if ((primary && (busy || saving)) || editing || unseen.length) {
      event.preventDefault(); event.stopImmediatePropagation();
      if (busy || saving) return;
      if (boxes.length) save(true);
      else if (pendingDrafts().length) {const index = gallery.findIndex(image => image.id === pendingDrafts()[0][0]); if(index >= 0) switchImage(index);}
      // Passing the content covers every listed image, so each one is shown first.
      else {const index = gallery.findIndex(image => image.id === unseen[0].id); status(`通过前请先查看全部 ${gallery.length} 张图片，还有 ${unseen.length} 张未查看。`); if(index >= 0) switchImage(index);}
    }
  },true);
  document.addEventListener('click',event => {
    const target = event.target.closest('[data-jyc-image-id],[data-jyc-image-task]');
    if (!target || target.matches('[data-jyc-inline-image]')) return; event.preventDefault();
    if (saving) return;
    if (inlineHost) { inlineHost = null; dialog.append(surface); cleanup(); }
    document.querySelectorAll('dialog.jyc-item-review[open]').forEach(node => node.close());
    if (!dialog.open) dialog.showModal();
    load(Number(target.dataset.jycImageId)||0,Number(target.dataset.jycImageTask)||0);
  });
  document.addEventListener('click',event => {
    if (!surface.contains(event.target) && !dialog.contains(event.target)) return;
    if (event.target.closest('[data-image-close]') && !saving) dialog.close();
    if (event.target.closest('[data-image-undo]') && !busy) {boxes.pop();boxesChanged();}
    if (event.target.closest('[data-image-reset]') && !busy) {boxes=[];boxesChanged();}
    if (event.target.closest('[data-image-zoom-in]')) zoomBy(1.25);
    if (event.target.closest('[data-image-zoom-out]')) zoomBy(1 / 1.25);
    if (event.target.closest('[data-image-zoom-fit]')) applyZoom(0);
    if (event.target.closest('[data-image-zoom-actual]')) applyZoom(1);
    if (event.target.closest('[data-image-save]')) save();
  });
  dialog.addEventListener('cancel',event => { if (saving) event.preventDefault(); });
  function cleanup() {
    original?.close?.(); baked = null;
    sequence++; busy=false; current=null; original=null; boxes=[]; savedStale=false; gallery=[]; galleryIndex=0; drafts.clear(); viewed.clear(); reviewContext=null;
  }
  dialog.addEventListener('close',() => {if (!inlineHost) cleanup();});
  document.addEventListener('jyc:review-open',event => {
    const host = event.target.querySelector('[data-jyc-inline-image]');
    if (!host || saving) return;
    if (inlineHost === host) return;
    if (dialog.open) dialog.close();
    cleanup(); inlineHost = host; host.querySelector('[data-image-loading]')?.remove(); host.append(surface);
    surface.querySelectorAll('[data-image-close]').forEach(node => {node.hidden = true;});
    load(Number(host.dataset.jycImageId)||0,Number(host.dataset.jycImageTask)||0);
  });
  document.addEventListener('close',event => {
    if (inlineHost && event.target.contains(inlineHost)) {
      inlineHost = null; dialog.append(surface); cleanup();
      surface.querySelectorAll('[data-image-close]').forEach(node => {node.hidden = false;});
    }
  },true);
  document.addEventListener('cancel',event => {if (saving && inlineHost && event.target.contains(inlineHost)) event.preventDefault();},true);
  document.addEventListener('click',event => {
    if (saving && inlineHost?.closest('dialog')?.contains(event.target)) {event.preventDefault();event.stopImmediatePropagation();}
  },true);
  const automatic = document.querySelector('[data-jyc-image-auto]'); if (automatic) automatic.click();
})();
