// CSP-compatible confirmations, including Enter-key form submission.
document.addEventListener('submit',event=>{
 const message=event.target.getAttribute('data-confirm')||event.submitter?.getAttribute('data-confirm');
 if(message&&!window.confirm(message)){event.preventDefault();event.stopImmediatePropagation();}
},true);
(() => {
  // v1.6.7 — global toast replacing alert(): fixed bottom, auto-dismiss 4s.
  window.toast = function(msg, type) {
    type = type === 'error' ? 'error' : (type === 'success' ? 'success' : 'info');
    const bg = type === 'error' ? '#b3261e' : (type === 'success' ? '#1e7e34' : '#323232');
    const el = document.createElement('div');
    el.className = 'mininote-toast mininote-toast-' + type;
    el.setAttribute('role', 'status');
    el.textContent = String(msg || '');
    el.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9999;max-width:min(92vw,420px);padding:10px 16px;border-radius:10px;font-size:14px;line-height:1.7;color:#fff;background:' + bg + ';box-shadow:0 8px 30px rgba(0,0,0,.25);opacity:0;transition:opacity .2s;pointer-events:none;';
    document.body.appendChild(el);
    requestAnimationFrame(() => { el.style.opacity = '1'; });
    setTimeout(() => { el.style.opacity = '0'; setTimeout(() => el.remove(), 250); }, 4000);
  };

  const root = document.documentElement;
  // v1.6.7 — three-mode theme (light/dark/system) with dynamic theme-color.
  const themeMeta = document.querySelector('meta[name="theme-color"]');
  const systemPrefersDark = () => window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
  const applyTheme = mode => {
    const dark = mode === 'system' ? systemPrefersDark() : mode === 'dark';
    if (dark) root.dataset.theme = 'dark'; else delete root.dataset.theme;
    if (themeMeta) themeMeta.content = dark ? '#101216' : '#f5f6f8';
    document.querySelectorAll('[data-theme-toggle]').forEach(btn => {
      const label = btn.querySelector('[data-theme-label]');
      if (label) label.textContent = mode === 'system' ? 'خودکار' : (dark ? 'تیره' : 'روشن');
      const use = btn.querySelector('use');
      if (use) use.setAttribute('href', dark ? '#i-moon' : '#i-sun');
    });
  };
  let themeMode = 'light';
  try { themeMode = localStorage.getItem('theme') || 'light'; } catch (e) {}
  if (!['light', 'dark', 'system'].includes(themeMode)) themeMode = 'light';
  applyTheme(themeMode);
  document.querySelectorAll('[data-theme-toggle]').forEach(btn => btn.addEventListener('click', () => {
    themeMode = themeMode === 'light' ? 'dark' : (themeMode === 'dark' ? 'system' : 'light');
    try { localStorage.setItem('theme', themeMode); } catch (e) {}
    applyTheme(themeMode);
  }));
  if (window.matchMedia) matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
    if (themeMode === 'system') applyTheme('system');
  });

  const currentPalette = localStorage.getItem('palette') || root.dataset.palette || 'indigo';
  root.dataset.palette = currentPalette;
  document.querySelectorAll('[data-palette-choice]').forEach(btn => {
    btn.classList.toggle('active', btn.dataset.paletteChoice === currentPalette);
    btn.addEventListener('click', () => {
      const palette = btn.dataset.paletteChoice || 'indigo';
      root.dataset.palette = palette;
      localStorage.setItem('palette', palette);
      document.querySelectorAll('[data-palette-choice]').forEach(x => x.classList.toggle('active', x === btn));
    });
  });

  const sidebar=document.querySelector('.sidebar');
  const menuButtons=[...document.querySelectorAll('[data-menu-toggle]')];
  const backdrop=document.createElement('button');backdrop.type='button';backdrop.className='sidebar-backdrop';backdrop.hidden=true;backdrop.setAttribute('aria-label','بستن فهرست');document.body.append(backdrop);
  const setMenu=open=>{sidebar?.classList.toggle('open',open);backdrop.hidden=!open;menuButtons.forEach(btn=>btn.setAttribute('aria-expanded',String(open)));if(open)sidebar?.querySelector('a')?.focus();};
  menuButtons.forEach(btn=>btn.addEventListener('click',()=>setMenu(!sidebar?.classList.contains('open'))));
  backdrop.addEventListener('click',()=>setMenu(false));
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&sidebar?.classList.contains('open')){setMenu(false);menuButtons.find(btn=>btn.offsetParent)?.focus();}});
  matchMedia('(min-width: 761px)').addEventListener('change',e=>{if(e.matches)setMenu(false);});

  document.querySelectorAll('.sortable-list').forEach(list => {
    let dragged = null;
    const sortType = String(list.dataset.sort || '');
    const supported = ['project','template','checklist'].includes(sortType);
    const rows = () => [...list.querySelectorAll('[draggable="true"][data-id]')];
    const siblingRows = row => rows().filter(x => (x.dataset.parentId || '0') === (row.dataset.parentId || '0'));
    const postJson = async payload => {
      const res = await fetch('action.php', {
        method:'POST', credentials:'same-origin', cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':window.CSRF},
        body:JSON.stringify(payload)
      });
      const data = await res.json().catch(()=>({ok:false,error:'پاسخ نامعتبر سرور'}));
      if (!res.ok || !data.ok) throw new Error(data.error || 'ذخیره ترتیب ناموفق بود.');
      return data;
    };
    const saveOrder = async (parentId=null) => {
      let group = rows();
      if (parentId !== null) group = group.filter(x => (x.dataset.parentId || '0') === String(parentId));
      const ids = group.map(x => Number(x.dataset.id)).filter(Boolean);
      if (!ids.length || !supported) return;
      await postJson({action:'reorder',type:sortType,ids});
    };

    // Reliable mobile path: swap siblings on the server, then reload the canonical tree.
    if (supported) {
      rows().forEach(row => {
        if (row.querySelector(':scope > .mobile-order-controls')) return;
        const box = document.createElement('div');
        box.className = 'mobile-order-controls';
        box.innerHTML = '<button type="button" data-move="up" aria-label="انتقال به بالا">↑</button><button type="button" data-move="down" aria-label="انتقال به پایین">↓</button>';
        row.appendChild(box);
        const sib = siblingRows(row), idx = sib.indexOf(row);
        const up = box.querySelector('[data-move="up"]'), down = box.querySelector('[data-move="down"]');
        if (up) up.disabled = idx <= 0;
        if (down) down.disabled = idx < 0 || idx >= sib.length - 1;
        box.addEventListener('click', async e => {
          const b = e.target.closest('button[data-move]');
          if (!b || b.disabled) return;
          box.querySelectorAll('button').forEach(x => x.disabled = true);
          try {
            await postJson({action:'move_item',type:sortType,id:Number(row.dataset.id),direction:b.dataset.move});
            window.location.reload();
          } catch (err) {
            box.querySelectorAll('button').forEach(x => x.disabled = false);
            toast(err?.message || 'جابجایی ذخیره نشد.', 'error');
          }
        });
      });
    }

    list.addEventListener('dragstart', e => {
      if (e.target.closest('input,textarea,button,a,summary') || list.querySelector('.checklist-inline-form.is-editing')) { e.preventDefault(); return; }
      dragged = e.target.closest('[draggable="true"]');
      if (!dragged) return;
      dragged.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
    });
    list.addEventListener('dragend', async () => {
      if (!dragged) return;
      const parentId = dragged.dataset.parentId ?? null;
      dragged.classList.remove('dragging');
      dragged = null;
      try { await saveOrder(parentId); window.location.reload(); } catch (_) { window.location.reload(); }
    });
    list.addEventListener('dragover', e => {
      e.preventDefault();
      if (!dragged) return;
      const pid = dragged.dataset.parentId || '0';
      const siblings = rows().filter(el => !el.classList.contains('dragging') && (el.dataset.parentId || '0') === pid);
      const next = siblings.find(el => e.clientY <= el.getBoundingClientRect().top + el.offsetHeight / 2);
      if (next) list.insertBefore(dragged, next); else if (siblings.length) siblings[siblings.length-1].after(dragged);
    });
  });
})();

(() => {
  const uploadForms = [...document.querySelectorAll('form')].filter(form => {
    const a = form.querySelector('input[name="action"]')?.value;
    return a === 'upload_project_zip' || a === 'upload_project_file' || a === 'upload_library_file' || a === 'import_bookmarks';
  });

  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
  const formatUploadSpeed = bps => bps>=1048576?(bps/1048576).toFixed(1)+' MB/s':bps>=1024?Math.round(bps/1024)+' KB/s':Math.round(bps)+' B/s';

  const jsonFetch = async (payload, phase = 'ارسال درخواست', retries = 0) => {
    let lastError = null;
    for (let attempt = 0; attempt <= retries; attempt++) {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 45000);
      try {
        const res = await fetch('action.php', {
          method: 'POST',
          credentials: 'same-origin',
          cache: 'no-store',
          headers: {'Content-Type':'application/json','X-CSRF-Token':window.CSRF},
          body: JSON.stringify(payload),
          signal: controller.signal
        });
        clearTimeout(timer);
        let data = null;
        try { data = await res.json(); } catch (_) {}
        if (!res.ok || !data?.ok) throw new Error(data?.error || `خطای سرور (${res.status})`);
        return data;
      } catch (err) {
        clearTimeout(timer);
        lastError = err;
        if (attempt < retries) await sleep(650 * (attempt + 1));
      }
    }
    const msg = lastError?.name === 'AbortError'
      ? `مهلت ارتباط با سرور در مرحله «${phase}» تمام شد.`
      : `${phase}: ${lastError?.message || 'ارتباط با سرور قطع شد.'}`;
    throw new Error(msg);
  };

  const blobToBase64Url = blob => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onerror = () => reject(new Error('خواندن قطعه فایل در مرورگر ناموفق بود.'));
    reader.onload = () => {
      const value = String(reader.result || '');
      const pos = value.indexOf(',');
      const b64 = pos >= 0 ? value.slice(pos + 1) : value;
      resolve(b64.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, ''));
    };
    reader.readAsDataURL(blob);
  });

  // Send file chunks as a normal, small form POST instead of a large JSON/base64
  // request. This is intentionally boring HTTP: it avoids a class of shared-host
  // ModSecurity/WAF rules that reset the connection before PHP can answer.
  const formChunkFetch = async payload => {
    const params = new URLSearchParams();
    Object.entries(payload).forEach(([key, value]) => params.set(key, String(value ?? '')));
    params.set('_csrf', String(window.CSRF || ''));

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 45000);
    try {
      const res = await fetch('action.php', {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},
        body: params.toString(),
        signal: controller.signal
      });
      let data = null;
      try { data = await res.json(); } catch (_) {}
      if (!res.ok || !data?.ok) {
        const err = new Error(data?.error || `خطای سرور (${res.status})`);
        err.status = res.status;
        err.expectedOffset = Number(data?.expected_offset);
        throw err;
      }
      return data;
    } finally {
      clearTimeout(timer);
    }
  };

  const addProgress = form => {
    let box = form.querySelector('.chunk-upload-progress');
    if (!box) {
      box = document.createElement('div');
      box.className = 'chunk-upload-progress';
      box.innerHTML = '<div class="chunk-upload-track"><i></i></div><small>آماده آپلود…</small>';
      form.appendChild(box);
    }
    return {box, bar: box.querySelector('i'), text: box.querySelector('small')};
  };

  uploadForms.forEach(form => {
    form.addEventListener('submit', async e => {
      e.preventDefault();
      if (form.dataset.uploading === '1') return;
      const action = form.querySelector('input[name="action"]')?.value;
      const isProject = action === 'upload_project_zip' || action === 'upload_project_file';
      const isLibrary = action === 'upload_library_file';
      const fileInput = form.querySelector('input[type="file"]');
      const file = fileInput?.files?.[0];
      if (!file) return;

      const button = form.querySelector('button[type="submit"], button:not([type])');
      const oldText = button?.textContent || '';
      const progress = addProgress(form);
      let uploadId = '';
      form.dataset.uploading = '1';
      if (button) { button.disabled = true; button.textContent = 'در حال آپلود…'; }
      progress.box.classList.remove('error');
      progress.bar.style.width = '0%';
      progress.text.textContent = 'شروع ارتباط با سرور…';

      try {
        const fd = new FormData(form);
        const fields = {};
        if (isProject) {
          fields.project_id = fd.get('project_id');
          fields.version_label = fd.get('version_label') || '';
          fields.file_note = fd.get('file_note') || '';
        } else if (isLibrary) {
          fields.file_note = fd.get('file_note') || '';
        } else {
          fields.folder_prefix = fd.get('folder_prefix') || '';
          fields.preserve_folders = fd.has('preserve_folders') ? 1 : 0;
          fields.auto_classify = fd.has('auto_classify') ? 1 : 0;
          fields.clean_tracking = fd.has('clean_tracking') ? 1 : 0;
          fields.import_mode = fd.get('import_mode') || 'import';
        }

        // v1.6.7 — client-side idempotency key: if the response is lost but the
        // session was created, a retry can be matched to the same key server-side.
        const clientUploadKey=(window.crypto&&crypto.randomUUID)?crypto.randomUUID().replace(/-/g,''):Array.from({length:32},()=>Math.floor(Math.random()*16).toString(16)).join('');
        const init = await jsonFetch({
          action:'upload_init', kind:isProject?'project':(isLibrary?'library':'bookmarks'), filename:file.name, size:file.size, fields, client_upload_key:clientUploadKey
        }, 'شروع آپلود', 1);
        uploadId = init.upload_id;

        let chunkSize = Math.max(8192, Number(init.chunk_size) || 131072);
        const minChunk = Math.max(4096, Number(init.min_chunk_size) || 16384);
        const maxChunk = Math.max(chunkSize, Number(init.max_chunk_size) || 524288);
        let offset = Math.min(file.size,Math.max(0,Number(init.received)||0));
        let successStreak = 0;
        const uploadStartedAt = performance.now();

        while (offset < file.size) {
          const remaining = file.size - offset;
          const thisSize = Math.min(chunkSize, remaining);
          const chunk = file.slice(offset, offset + thisSize);
          const encoded = await blobToBase64Url(chunk);

          const warmElapsed=Math.max(.2,(performance.now()-uploadStartedAt)/1000);
          const warmSpeed=offset/warmElapsed;
          progress.text.textContent = `ارسال ${Math.round((offset/file.size)*100)}٪ — قطعه ${Math.round(thisSize/1024)} KB${offset>0?` · ${formatUploadSpeed(warmSpeed)}`:''}`;

          try {
            const result = await formChunkFetch({
              action:'upload_chunk',
              upload_id:uploadId,
              offset,
              data:encoded
            });
            const serverReceived = Number(result.received);
            offset = Number.isFinite(serverReceived) && serverReceived >= offset
              ? serverReceived
              : offset + chunk.size;
            successStreak++;

            // Slowly recover speed after a network fallback, but never exceed the
            // WAF-safe request size returned by the server.
            if (successStreak >= 4 && chunkSize < maxChunk) {
              chunkSize = Math.min(maxChunk, Math.max(chunkSize + 32768, Math.round(chunkSize * 1.2)));
              successStreak = 0;
            }
          } catch (err) {
            // If the request reached PHP but the browser missed the response,
            // action.php tells us the exact byte position and retries are idempotent.
            if (Number.isFinite(err?.expectedOffset) && err.expectedOffset >= 0) {
              offset = err.expectedOffset;
              successStreak = 0;
              continue;
            }

            // A true Firefox NetworkError usually means the proxy/WAF reset the
            // request before PHP saw it. Automatically shrink the body and retry.
            if ((err?.name === 'TypeError' || err?.name === 'AbortError' || /NetworkError|Failed to fetch|network/i.test(err?.message || '')) && chunkSize > minChunk) {
              chunkSize = Math.max(minChunk, Math.floor(chunkSize / 2));
              successStreak = 0;
              progress.text.textContent = `ارتباط قطع شد؛ تلاش مجدد با قطعه کوچک‌تر (${Math.round(chunkSize/1024)} KB)…`;
              await sleep(800);
              continue;
            }

            if (chunkSize <= minChunk && (err?.name === 'TypeError' || /NetworkError|Failed to fetch|network/i.test(err?.message || ''))) {
              throw new Error(`ارسال فایل حتی با قطعه ${Math.round(minChunk/1024)}KB توسط هاست قطع شد. احتمالاً WAF/ModSecurity درخواست POST را مسدود می‌کند.`);
            }
            throw err;
          }

          const pct = Math.min(100, Math.round((offset / file.size) * 100));
          progress.bar.style.width = pct + '%';
          const elapsed=Math.max(.2,(performance.now()-uploadStartedAt)/1000);
          const speed=offset/elapsed; const eta=speed>0?Math.ceil((file.size-offset)/speed):0;
          progress.text.textContent = `آپلود ${pct}٪ — ${formatUploadSpeed(speed)}${eta>0?` · حدود ${eta} ثانیه`:''}`;
        }

        progress.text.textContent = isProject ? 'بررسی و ثبت فایل پروژه…' : (isLibrary ? 'ثبت فایل در کتابخانه…' : 'تحلیل و پردازش بوک‌مارک‌ها…');
        const done = await jsonFetch({action:'upload_finalize', upload_id:uploadId}, 'نهایی‌سازی فایل', 1);
        progress.bar.style.width = '100%';
        progress.text.textContent = 'انجام شد؛ در حال بارگذاری نتیجه…';
        window.location.href = done.redirect || window.location.href;
      } catch (err) {
        progress.box.classList.add('error');
        const message = err?.name === 'AbortError'
          ? 'مهلت ارتباط با سرور تمام شد.'
          : (err?.message || 'ارتباط با سرور قطع شد.');
        progress.text.textContent = 'آپلود ناموفق: ' + message;
        if (uploadId) {
          jsonFetch({action:'upload_cancel', upload_id:uploadId}, 'لغو آپلود').catch(()=>{});
        }
        form.dataset.uploading = '0';
        if (button) { button.disabled = false; button.textContent = oldText; }
      }
    });
  });
})();


/* v1.2.8 — universal clipboard helpers + explicit copy/paste controls */
(() => {
  const toast = message => {
    let el = document.querySelector('.clipboard-toast');
    if (!el) {
      el = document.createElement('div');
      el.className = 'clipboard-toast';
      document.body.appendChild(el);
    }
    el.textContent = message;
    el.classList.add('show');
    clearTimeout(el._timer);
    el._timer = setTimeout(() => el.classList.remove('show'), 1700);
  };

  const fallbackCopy = text => {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    const ok = document.execCommand('copy');
    ta.remove();
    return ok;
  };

  const writeText = async text => {
    const value = String(text ?? '');
    if (!value) { toast('چیزی برای کپی وجود ندارد.'); return false; }
    try {
      if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(value);
      else if (!fallbackCopy(value)) throw new Error('copy failed');
      toast('کپی شد');
      return true;
    } catch (_) {
      if (fallbackCopy(value)) { toast('کپی شد'); return true; }
      toast('مرورگر اجازه کپی نداد.');
      return false;
    }
  };

  document.addEventListener('click', e => {
    const btn = e.target.closest('.copy-direct');
    if (!btn) return;
    e.preventDefault();
    e.stopPropagation();
    writeText(btn.dataset.copyValue || '');
  });

  // Inputs keep a Paste helper only. Copy is intentionally limited to readable titles/descriptions/content.
  const skipTypes = new Set(['hidden','file','password','checkbox','radio','submit','button','reset','image','color','range','date','time','datetime-local','month','week','number']);
  document.querySelectorAll('input, textarea').forEach(control => {
    if (control.closest('.clipboard-field') || control.classList.contains('task-title-input') || control.matches('#capture-text,[data-jalali-date],input[type="time"]') || control.disabled || control.readOnly || control.classList.contains('rich-editor-source')) return;
    const type = (control.getAttribute('type') || 'text').toLowerCase();
    if (control.tagName === 'INPUT' && (skipTypes.has(type)||!control.matches('input[type=url],[data-paste-helper]'))) return;
    const wrap = document.createElement('span'); wrap.className = 'clipboard-field';
    control.parentNode.insertBefore(wrap, control); wrap.appendChild(control);
    const actions = document.createElement('span'); actions.className = 'clipboard-field-actions';
    actions.innerHTML = '<button type="button" data-field-paste title="جای‌گذاری از کلیپ‌بورد">↧</button>'; wrap.appendChild(actions);
    actions.querySelector('[data-field-paste]').addEventListener('click', async () => {
      control.focus(); try {
        if (!navigator.clipboard?.readText) throw new Error('Clipboard API unavailable');
        const text = await navigator.clipboard.readText(); control.value = text;
        control.dispatchEvent(new Event('input', {bubbles:true})); control.dispatchEvent(new Event('change', {bubbles:true})); toast('جای‌گذاری شد');
      } catch (_) { toast('دسترسی Paste داده نشد؛ داخل فیلد Ctrl+V بزن.'); }
    });
  });

  // A single unobtrusive Copy button follows readable text on hover, so copy is available across the UI without littering every card.
  const selector = '.content code,.content .inline-resource-link';
  const float = document.createElement('button');
  float.type = 'button';
  float.className = 'copy-hover-button';
  float.textContent = '⧉ کپی';
  document.body.appendChild(float);
  let target = null;
  let hideTimer = null;

  const showFor = el => {
    // v1.6.7 — the hover copy button is mouse-only; skip it entirely on touch devices.
    if (window.matchMedia && matchMedia('(hover: none)').matches) return;
    if (!el || el.closest('form,button,.copy-pair,.clipboard-field')) return;
    const text = (el.innerText || el.textContent || '').trim();
    if (!text) return;
    target = el;
    const r = el.getBoundingClientRect();
    float.style.top = Math.max(6, r.top - 30) + 'px';
    float.style.left = Math.max(6, Math.min(window.innerWidth - 74, r.left)) + 'px';
    float.classList.add('show');
  };
  const scheduleHide = () => {
    clearTimeout(hideTimer);
    hideTimer = setTimeout(() => { float.classList.remove('show'); target = null; }, 180);
  };
  document.addEventListener('pointerover', e => {
    if (e.pointerType === 'touch') return;
    const el = e.target.closest?.(selector);
    if (el) { clearTimeout(hideTimer); showFor(el); }
  });
  document.addEventListener('pointerout', e => {
    if (e.target.closest?.(selector)) scheduleHide();
  });
  float.addEventListener('pointerover', () => clearTimeout(hideTimer));
  float.addEventListener('pointerout', scheduleHide);
  float.addEventListener('click', () => { if (target) writeText((target.innerText || target.textContent || '').trim()); });
})();

/* v1.2.9 — persistent collapsible panels */
(() => {
  document.querySelectorAll('details.collapsible-panel[data-collapse-key]').forEach(details => {
    const key = `mininote:collapse:${details.dataset.collapseKey}`;
    try {
      const saved = localStorage.getItem(key);
      if (saved === 'open') details.open = true;
      if (saved === 'closed') details.open = false;
    } catch (_) {}
    details.addEventListener('toggle', () => {
      try { localStorage.setItem(key, details.open ? 'open' : 'closed'); } catch (_) {}
    });
  });
})();

/* v1.2.9 — lightweight rich text editor for notes */
(() => {
  document.querySelectorAll('.rich-note-form').forEach(form => {
    const editor = form.querySelector('.rich-editor');
    const source = form.querySelector('.rich-editor-source');
    const toolbar = form.querySelector('.rich-toolbar');
    if (!editor || !source || !toolbar) return;

    const tabs = form.querySelector('.studio-editor-tabs');
    let visual = true;
    const sync = () => { if (visual) source.value = editor.innerHTML.trim(); };
    const focus = () => { editor.focus(); };
    // Import source as inert nodes. Rebuild only the formatting tags the server stores.
    const importSource = value => {
      const parsed = document.createElement('template');
      parsed.innerHTML = value.replace(/\r\n?/g, '\n');
      const allowed = new Set(['p','br','strong','b','em','i','u','h2','h3','ul','ol','li','blockquote','a','div']);
      const skip = new Set(['script','style','iframe','object','embed','template']);
      const insert = (node, parent, depth) => {
        if (depth > 100) return;
        if (node.nodeType === Node.TEXT_NODE) { parent.append(document.createTextNode(node.data)); return; }
        if (node.nodeType !== Node.ELEMENT_NODE || skip.has(node.localName)) return;
        const name = node.localName;
        let target = parent;
        if (allowed.has(name)) {
          target = document.createElement(name === 'div' ? 'p' : name);
          if (name === 'a') {
            const href = node.getAttribute('href') || '';
            try { const url = new URL(href); if (['https:', 'http:'].includes(url.protocol)) target.href = url.href; } catch (_) {}
          }
          parent.append(target);
        }
        node.childNodes.forEach(child => insert(child,target,depth+1));
      };
      const fragment = document.createDocumentFragment();
      if (!parsed.content.querySelector('*')) value.split(/\r?\n/).forEach((line,i) => {if(i)fragment.append(document.createElement('br'));fragment.append(document.createTextNode(line));});
      else parsed.content.childNodes.forEach(node => insert(node,fragment,0));
      editor.replaceChildren(fragment);
    };
    if (tabs) {
      const switchTo = next => {
        if (next === visual) return;
        if (next) importSource(source.value); else sync();
        visual = next; editor.hidden = !visual; toolbar.hidden = !visual; source.hidden = visual;
        tabs.querySelectorAll('button').forEach(button => button.setAttribute('aria-pressed',String((button.dataset.editorMode==='visual')===visual)));
        (visual ? editor : source).focus();
      };
      tabs.hidden = false; editor.hidden = false; toolbar.hidden = false; source.hidden = true;
      tabs.addEventListener('click', event => {const button=event.target.closest('[data-editor-mode]');if(button)switchTo(button.dataset.editorMode==='visual');});
    }

    toolbar.addEventListener('mousedown', e => {
      if (e.target.closest('button')) e.preventDefault();
    });
    toolbar.addEventListener('click', e => {
      const btn = e.target.closest('button');
      if (!btn) return;
      focus();
      if (btn.dataset.richCmd) {
        document.execCommand(btn.dataset.richCmd, false, null);
      } else if (btn.dataset.richBlock) {
        document.execCommand('formatBlock', false, btn.dataset.richBlock);
      } else if (btn.hasAttribute('data-rich-link')) {
        const href = prompt('آدرس لینک را وارد کن:', 'https://');
        if (href && /^https?:\/\//i.test(href.trim())) document.execCommand('createLink', false, href.trim());
      }
      sync();
    });
    editor.addEventListener('input', sync);
    editor.addEventListener('paste', e => {
      e.preventDefault();
      const text = (e.clipboardData || window.clipboardData)?.getData('text/plain') || '';
      document.execCommand('insertText', false, text);
      sync();
    });
    form.addEventListener('submit', sync);
    sync();
  });
})();

// v1.2.12 — subtle public landing typing animation.
(() => {
  const el = document.querySelector('[data-code-typing]');
  if (!el || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
  const lines = ['shipSomethingGood();','organizeBeforeBuild();','notes.capture(idea);','projects.nextStep();'];
  let line = 0, pos = 0, deleting = false;
  const tick = () => {
    const text = lines[line];
    if (!deleting) {
      pos++;
      el.textContent = text.slice(0, pos);
      if (pos >= text.length) { deleting = true; setTimeout(tick, 1500); return; }
    } else {
      pos--;
      el.textContent = text.slice(0, Math.max(0,pos));
      if (pos <= 0) { deleting = false; line = (line + 1) % lines.length; }
    }
    setTimeout(tick, deleting ? 34 : 58);
  };
  el.textContent = '';
  tick();
})();

// v1.2.12 — smart bookmark metadata. Everything stays editable.
(() => {
  document.querySelectorAll('[data-fetch-link-meta]').forEach(button => {
    button.addEventListener('click', async () => {
      const form = button.closest('.smart-link-form');
      if (!form) return;
      const input = form.querySelector('[name="url"]');
      const status = form.querySelector('[data-smart-meta-status]');
      const url = input?.value?.trim();
      if (!url) { if (status) status.textContent = 'اول آدرس سایت را وارد کن.'; input?.focus(); return; }
      const old = button.textContent;
      button.disabled = true; button.textContent = 'در حال دریافت…';
      if (status) { status.textContent = 'در حال خواندن عنوان و مشخصات صفحه…'; status.classList.remove('bad'); }
      try {
        const res = await fetch('action.php', {
          method:'POST', credentials:'same-origin', cache:'no-store',
          headers:{'Content-Type':'application/json','X-CSRF-Token':window.CSRF},
          body:JSON.stringify({action:'link_metadata',url})
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.ok) throw new Error(data.error || `خطای سرور (${res.status})`);
        const set = (name, value) => { const el=form.querySelector(`[name="${name}"]`); if(el && value !== undefined && value !== null && String(value)!=='') el.value=String(value); };
        set('url', data.url); set('title', data.title); set('description', data.description); set('folder', data.folder); set('favicon_url', data.favicon);
        const type = form.querySelector('[name="link_type"]'); if (type && data.link_type && [...type.options].some(o => o.value===data.link_type)) type.value=data.link_type;
        if (Array.isArray(data.tags) && data.tags.length) set('tags', data.tags.join('، '));
        if (status) {
          const esc = value => String(value || '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
          status.innerHTML = data.duplicate_id
            ? `⚠ این آدرس قبلاً با عنوان «${esc(data.duplicate_title)}» ثبت شده است. <a href="index.php?page=link&id=${Number(data.duplicate_id)}">مشاهده</a>`
            : '✓ اطلاعات پیشنهادی دریافت شد؛ قبل از ذخیره هر بخشی را خواستی تغییر بده.';
          if (data.duplicate_id) status.classList.add('bad');
        }
      } catch (err) {
        if (status) { status.textContent = `دریافت خودکار ناموفق بود: ${err?.message || 'خطای ارتباط'}. می‌توانی اطلاعات را دستی وارد کنی.`; status.classList.add('bad'); }
      } finally { button.disabled=false; button.textContent=old; }
    });
  });
})();

// Auto-preview on paste for a brand-new bookmark; existing records are never overwritten automatically.
(() => {
  document.querySelectorAll('.smart-link-form').forEach(form => {
    const id = Number(form.querySelector('[name="id"]')?.value || 0);
    if (id) return;
    const url = form.querySelector('[name="url"]');
    const title = form.querySelector('[name="title"]');
    const button = form.querySelector('[data-fetch-link-meta]');
    if (!url || !button) return;
    url.addEventListener('paste', () => setTimeout(() => {
      if (url.value.trim() && !(title?.value || '').trim() && !button.disabled) button.click();
    }, 120));
  });
})();


// v1.2.14 — Persian digits for visible counters and dates without touching form values/URLs.
(() => {
  const fa = s => String(s).replace(/[0-9]/g, d => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
  const skip = el => el.closest('input,textarea,select,code,pre,.ltr-url,[dir="ltr"],script,style');
  const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const nodes=[]; while(walk.nextNode()) nodes.push(walk.currentNode);
  nodes.forEach(n => { if(n.parentElement && !skip(n.parentElement) && /\d/.test(n.nodeValue||'')) n.nodeValue=fa(n.nodeValue); });
})();

// v1.2.14 — quick-create menu on dashboard.
(() => {
  const btn=document.querySelector('[data-quick-create]'); if(!btn)return;
  const wrap=btn.closest('.quick-create'); btn.addEventListener('click',e=>{e.stopPropagation();wrap.classList.toggle('open')});
  document.addEventListener('click',()=>wrap.classList.remove('open'));
})();

// v1.2.14 — public bookmark metadata preview. Editable before submission.
(() => {
  document.querySelectorAll('[data-public-fetch-link-meta]').forEach(button => button.addEventListener('click', async () => {
    const form=button.closest('.smart-public-link-form'), input=form?.querySelector('[name="url"]'), status=form?.querySelector('[data-public-meta-status]');
    if(!form||!input?.value.trim())return;
    const old=button.textContent;button.disabled=true;button.textContent='در حال دریافت…';
    try{
      const res=await fetch((window.APP_BASE||'')+'/public-action.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':window.CSRF},body:JSON.stringify({action:'link_metadata',url:input.value.trim()})});
      const data=await res.json();if(!res.ok||!data.ok)throw new Error(data.error||'خطا');
      const set=(n,v)=>{const el=form.querySelector(`[name="${n}"]`);if(el&&v!=null&&String(v)!=='')el.value=String(v)};
      set('url',data.url);set('title',data.title);set('description',data.description);set('folder',data.folder);set('link_type',data.link_type);set('favicon_url',data.favicon);if(data.tags) set('tags',Array.isArray(data.tags)?data.tags.join('، '):data.tags);
      if(status)status.textContent='✓ اطلاعات دریافت شد؛ قبل از ارسال هر بخش را خواستی تغییر بده.';
    }catch(err){if(status)status.textContent='دریافت خودکار ناموفق بود؛ می‌توانی اطلاعات را دستی وارد کنی.'}
    finally{button.disabled=false;button.textContent=old}
  }));
})();

// v1.2.21 — Jalali date picker rendered in a body-level popover so panels cannot clip it.
(() => {
  const faNum=n=>String(n).replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[+d]);
  const en=s=>String(s).replace(/[۰-۹]/g,d=>'۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
  function g2j(gy,gm,gd){const gdm=[0,31,59,90,120,151,181,212,243,273,304,334];let jy=gy<=1600?0:979;gy-=gy<=1600?621:1600;let gy2=gm>2?gy+1:gy;let days=365*gy+Math.floor((gy2+3)/4)-Math.floor((gy2+99)/100)+Math.floor((gy2+399)/400)-80+gd+gdm[gm-1];jy+=33*Math.floor(days/12053);days%=12053;jy+=4*Math.floor(days/1461);days%=1461;if(days>365){jy+=Math.floor((days-1)/365);days=(days-1)%365;}let jm=days<186?1+Math.floor(days/31):7+Math.floor((days-186)/30);let jd=1+(days<186?days%31:(days-186)%30);return[jy,jm,jd];}
  const today=()=>{const d=new Date();return g2j(d.getFullYear(),d.getMonth()+1,d.getDate())};
  let active=null;
  const close=()=>{if(active){active.remove();active=null}};
  window.initJalaliInputs=()=>{
  document.querySelectorAll('[data-jalali-date]').forEach(input=>{
    if(input.dataset.pickerReady)return;input.dataset.pickerReady='1';
    const btn=document.createElement('button');btn.type='button';btn.className='date-picker-btn';btn.textContent='▦';btn.title='انتخاب تاریخ شمسی';input.insertAdjacentElement('afterend',btn);
    let cur=today(); const parse=()=>{const m=en(input.value).match(/(\d{4})\D(\d{1,2})\D(\d{1,2})/);if(m)cur=[+m[1],+m[2],+m[3]]}; const leap=y=>[1,5,9,13,17,22,26,30].includes(y%33); const daysIn=(y,m)=>m<=6?31:m<=11?30:(leap(y)?30:29);
    const open=()=>{close();parse();const pop=document.createElement('div');pop.className='jalali-popover jalali-popover-portal';document.body.appendChild(pop);active=pop;
      const position=()=>{const r=input.getBoundingClientRect();const w=Math.min(300,window.innerWidth-24);let left=Math.max(12,Math.min(window.innerWidth-w-12,r.right-w));let top=r.bottom+8;if(top+340>window.innerHeight)top=Math.max(12,r.top-340);pop.style.width=w+'px';pop.style.left=left+'px';pop.style.top=top+'px'};
      const render=()=>{const[y,m]=cur;pop.innerHTML=`<header><button type="button" data-prev>‹</button><b>${faNum(y)} / ${faNum(String(m).padStart(2,'0'))}</b><button type="button" data-next>›</button></header><div class="jalali-week"><span>ش</span><span>ی</span><span>د</span><span>س</span><span>چ</span><span>پ</span><span>ج</span></div><div class="jalali-days">${Array.from({length:daysIn(y,m)},(_,i)=>`<button type="button" data-day="${i+1}">${faNum(i+1)}</button>`).join('')}</div>`;pop.querySelector('[data-prev]').onclick=()=>{cur[1]--;if(cur[1]<1){cur[1]=12;cur[0]--}render()};pop.querySelector('[data-next]').onclick=()=>{cur[1]++;if(cur[1]>12){cur[1]=1;cur[0]++}render()};pop.querySelectorAll('[data-day]').forEach(x=>x.onclick=()=>{input.value=`${cur[0]}/${String(cur[1]).padStart(2,'0')}/${String(+x.dataset.day).padStart(2,'0')}`;input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));close()});position()};render();
      const reposition=()=>active===pop&&position();window.addEventListener('resize',reposition,{once:true});window.addEventListener('scroll',reposition,{once:true,capture:true});
    };
    btn.addEventListener('click',e=>{e.preventDefault();e.stopPropagation();open()}); input.addEventListener('focus',()=>{});
  });
  };window.initJalaliInputs();
  document.addEventListener('click',e=>{if(active&&!e.target.closest('.jalali-popover')&&!e.target.closest('.date-picker-btn'))close()});
  document.addEventListener('keydown',e=>{if(e.key==='Escape')close()});
})();

// v1.2.22 — preview a workflow template inside a project stage before applying it.
(() => {
  document.querySelectorAll('.project-stage-template-select').forEach(select => {
    const targetId = select.dataset.templatePreviewTarget;
    const target = targetId ? document.getElementById(targetId) : null;
    if (!target) return;
    const refresh = () => {
      const value = String(select.value || '');
      target.querySelectorAll('[data-template-preview]').forEach(card => {
        card.hidden = !value || card.dataset.templatePreview !== value;
      });
      target.classList.toggle('has-selection', !!value);
    };
    select.addEventListener('change', refresh);
    refresh();
  });
})();

// v1.2.23 — create a project stage manually, from a workflow template, or from a checklist.
(() => {
  document.querySelectorAll('.stage-source-form').forEach(form => {
    const mode = form.querySelector('[data-stage-source-select]');
    const hidden = form.querySelector('[data-stage-source-value]');
    if (!mode || !hidden) return;
    const refresh = () => {
      const value = mode.value || 'manual';
      form.querySelectorAll('[data-stage-source-box]').forEach(box => {
        box.hidden = box.dataset.stageSourceBox !== value;
      });
      const source = form.querySelector(`[data-stage-source-id="${value}"]`);
      hidden.value = source ? (source.value || '0') : '0';
    };
    mode.addEventListener('change', refresh);
    form.querySelectorAll('[data-stage-source-id]').forEach(select => select.addEventListener('change', refresh));
    form.addEventListener('submit', e => {
      refresh();
      if ((mode.value === 'template' || mode.value === 'checklist') && (!hidden.value || hidden.value === '0')) {
        e.preventDefault();
        toast(mode.value === 'template' ? 'یک قالب انتخاب کن.' : 'یک چک‌لیست انتخاب کن.', 'info');
      }
    });
    refresh();
  });
})();

// v1.2.32 — image lightbox for admin, public and share media.
(() => {
  let box = null;
  const ensureBox = () => {
    if (box) return box;
    box = document.createElement('div');
    box.className = 'media-lightbox';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-label', 'نمایش بزرگ تصویر');
    box.innerHTML = '<button type="button" class="media-lightbox-close" aria-label="بستن">×</button><img alt="">';
    document.body.appendChild(box);
    const close = () => {
      box.classList.remove('is-open');
      document.body.classList.remove('media-lightbox-open');
      setTimeout(() => { if (!box.classList.contains('is-open')) box.querySelector('img').removeAttribute('src'); }, 200);
    };
    box.querySelector('.media-lightbox-close').addEventListener('click', close);
    box.addEventListener('click', e => { if (e.target === box) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && box.classList.contains('is-open')) close(); });
    box._close = close;
    return box;
  };
  document.addEventListener('click', e => {
    const trigger = e.target.closest('.media-lightbox-trigger');
    if (!trigger) return;
    e.preventDefault();
    const src = trigger.dataset.lightboxSrc;
    if (!src) return;
    const lightbox = ensureBox();
    const img = lightbox.querySelector('img');
    img.src = src;
    img.alt = trigger.dataset.lightboxAlt || '';
    lightbox.classList.add('is-open');
    document.body.classList.add('media-lightbox-open');
  });
})();

// v1.2.34 — robust Android/WebView media file selection.
window.initMediaUploads=()=>{
  const extForMime = mime => ({
    'image/jpeg':'jpg','image/png':'png','image/webp':'webp','image/gif':'gif','image/bmp':'bmp','image/tiff':'tiff','image/svg+xml':'svg',
    'audio/mpeg':'mp3','audio/wav':'wav','audio/x-wav':'wav','audio/mp4':'m4a','audio/aac':'aac','audio/ogg':'ogg','audio/flac':'flac','audio/opus':'opus',
    'video/mp4':'mp4','video/webm':'webm','video/quicktime':'mov','video/x-m4v':'m4v','video/x-msvideo':'avi','video/x-matroska':'mkv','video/mpeg':'mpeg'
  }[String(mime||'').toLowerCase()] || '');
  const safeUploadName = file => {
    let name = String(file?.name || '');
    const bad = !name || /^content:\/\//i.test(name) || !/\.[A-Za-z0-9]{1,8}$/.test(name);
    if (!bad) return name;
    const ext = extForMime(file?.type) || 'bin';
    return `media-${Date.now()}.${ext}`;
  };

  document.querySelectorAll('form').forEach(form => {if(form.dataset.mediaUploadReady)return;form.dataset.mediaUploadReady='1';
    if (form.querySelector('input[name="action"]')?.value !== 'upload_entity_media') return;
    const input = form.querySelector('input[type="file"][name="media_file"]');
    if (!input) return;
    const label = input.closest('label');
    if (label) label.classList.add('entity-media-file-label');
    const info = document.createElement('small');
    info.className = 'entity-media-file-name';
    input.insertAdjacentElement('afterend', info);
    const preview = document.createElement('div');
    preview.className = 'entity-media-local-preview';
    info.insertAdjacentElement('afterend', preview);
    let objectUrl = '';
    input.addEventListener('change', () => {
      if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl=''; }
      preview.classList.remove('is-visible'); preview.innerHTML='';
      const file = input.files?.[0];
      if (!file) { info.textContent=''; return; }
      const normalized=safeUploadName(file);
      info.textContent = normalized + (file.type ? ` · ${file.type}` : '');
      if (String(file.type||'').startsWith('image/')) {
        objectUrl=URL.createObjectURL(file);
        const img=document.createElement('img'); img.src=objectUrl; img.alt='پیش‌نمایش تصویر انتخاب‌شده';
        preview.appendChild(img); preview.classList.add('is-visible');
      }
    });
    form.addEventListener('submit', async e => {
      const file=input.files?.[0]; if(!file) return;
      // Explicit FormData filename prevents Android content:// values from becoming the uploaded filename.
      e.preventDefault();
      if(form.dataset.mediaUploading==='1') return;
      form.dataset.mediaUploading='1';
      const button=form.querySelector('button[type="submit"],button:not([type])');
      const old=button?.textContent||''; if(button){button.disabled=true;button.textContent='در حال آپلود…';}
      try{
        const fd=new FormData(form); fd.set('media_file',file,safeUploadName(file));
        const res=await fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin',redirect:'manual'});
        if(res.type!=='opaqueredirect' && !(res.status>=300&&res.status<400) && !res.ok) throw new Error(`HTTP ${res.status}`);
        window.location.reload();
      }catch(err){
        form.dataset.mediaUploading='0'; if(button){button.disabled=false;button.textContent=old;}
        toast('آپلود رسانه انجام نشد. دوباره تلاش کن.', 'error');
      }
    });
  });
};
window.initMediaUploads();

// v1.3.0 — reusable in-browser voice recorder for entity media managers.
window.initVoiceRecorders=()=>{
  const fa = value => String(value).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
  const supportedMime = () => {
    if (!window.MediaRecorder) return '';
    const candidates = ['audio/webm;codecs=opus','audio/ogg;codecs=opus','audio/mp4','audio/webm'];
    return candidates.find(x => !MediaRecorder.isTypeSupported || MediaRecorder.isTypeSupported(x)) || '';
  };
  document.querySelectorAll('[data-voice-recorder]').forEach(box => {if(box.dataset.voiceReady)return;box.dataset.voiceReady='1';
    const manager = box.closest('.entity-media-manager');
    const uploadForm = manager?.querySelector('form input[name="action"][value="upload_entity_media"]')?.closest('form');
    const startBtn=box.querySelector('[data-voice-start]'), stopBtn=box.querySelector('[data-voice-stop]'), saveBtn=box.querySelector('[data-voice-save]');
    const preview=box.querySelector('[data-voice-preview]'), status=box.querySelector('[data-voice-status]'), timerEl=box.querySelector('[data-voice-time]'), caption=box.querySelector('[data-voice-caption]'), transcript=box.querySelector('[data-voice-transcript]'), dictate=box.querySelector('[data-voice-dictate]');
    if (!uploadForm || !startBtn || !stopBtn || !saveBtn) return;
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
      startBtn.disabled=true; status.textContent='ضبط مستقیم در این مرورگر پشتیبانی نمی‌شود؛ می‌توانی فایل صوتی را آپلود کنی.'; return;
    }
    let recorder=null, stream=null, chunks=[], blob=null, objectUrl='', startedAt=0, timer=null, mime='';
    const stopTimer=()=>{if(timer){clearInterval(timer);timer=null;}};
    const showTime=()=>{const sec=Math.max(0,Math.floor((Date.now()-startedAt)/1000));const m=String(Math.floor(sec/60)).padStart(2,'0'),s=String(sec%60).padStart(2,'0');timerEl.textContent=fa(`${m}:${s}`);};
    const cleanupStream=()=>{stream?.getTracks().forEach(t=>t.stop());stream=null;};
    startBtn.addEventListener('click', async () => {
      try {
        if(objectUrl){URL.revokeObjectURL(objectUrl);objectUrl='';} preview.hidden=true; preview.removeAttribute('src'); blob=null; chunks=[];
        status.textContent='در حال درخواست دسترسی به میکروفون…';
        stream=await navigator.mediaDevices.getUserMedia({audio:true}); mime=supportedMime();
        recorder=new MediaRecorder(stream,mime?{mimeType:mime}:undefined);
        recorder.addEventListener('dataavailable',e=>{if(e.data?.size)chunks.push(e.data);});
        recorder.addEventListener('stop',()=>{
          stopTimer(); cleanupStream();
          const finalMime=recorder?.mimeType || mime || 'audio/webm'; blob=new Blob(chunks,{type:finalMime});
          objectUrl=URL.createObjectURL(blob); preview.src=objectUrl; preview.hidden=false; saveBtn.disabled=!blob.size;
          status.textContent=blob.size?'ویس آماده است؛ پیش‌نمایش را گوش کن و سپس ذخیره کن.':'فایل صوتی خالی بود؛ دوباره ضبط کن.';
          startBtn.disabled=false; stopBtn.disabled=true;
        });
        recorder.start(500); startedAt=Date.now(); showTime(); timer=setInterval(showTime,1000);
        startBtn.disabled=true; stopBtn.disabled=false; saveBtn.disabled=true; status.textContent='در حال ضبط…';
      } catch (err) { cleanupStream(); stopTimer(); startBtn.disabled=false; stopBtn.disabled=true; status.textContent='دسترسی به میکروفون داده نشد یا ضبط شروع نشد.'; }
    });
    stopBtn.addEventListener('click',()=>{if(recorder && recorder.state!=='inactive')recorder.stop();});
    saveBtn.addEventListener('click', async () => {
      if(!blob?.size)return; saveBtn.disabled=true; startBtn.disabled=true; status.textContent='در حال ذخیره ویس…';
      try {
        const fd=new FormData(uploadForm); fd.delete('media_file');
        const type=(blob.type||'audio/webm').split(';')[0];
        const ext=type.includes('ogg')?'ogg':type.includes('mp4')?'m4a':'webm';
        fd.set('caption',String(caption?.value||'')); fd.set('transcript',String(transcript?.value||'')); fd.set('display_mode','inline');
        fd.append('media_file',blob,`voice-${new Date().toISOString().replace(/[:.]/g,'-')}.${ext}`);
        const res=await fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin',redirect:'manual'});
        if(res.type!=='opaqueredirect' && !(res.status>=300&&res.status<400) && !res.ok)throw new Error(`HTTP ${res.status}`); window.location.reload();
      } catch (err) { saveBtn.disabled=false; startBtn.disabled=false; status.textContent='ذخیره ویس ناموفق بود؛ دوباره تلاش کن.'; }
    });
    const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
    if(dictate){if(!SR){dictate.disabled=true;dictate.title='تبدیل گفتار به متن در این مرورگر پشتیبانی نمی‌شود.';}else{dictate.addEventListener('click',()=>{const rec=new SR();rec.lang=document.documentElement.lang==='fa'?'fa-IR':'fa-IR';rec.interimResults=true;let final='';dictate.disabled=true;dictate.textContent='در حال شنیدن…';rec.onresult=e=>{let inter='';for(let i=e.resultIndex;i<e.results.length;i++){const t=e.results[i][0].transcript;if(e.results[i].isFinal)final+=t+' ';else inter+=t;}if(transcript)transcript.value=(transcript.value?transcript.value+' ':'')+final+inter;final='';};rec.onerror=()=>{};rec.onend=()=>{dictate.disabled=false;dictate.innerHTML='<svg class="icon" aria-hidden="true"><use href="#i-mic"/></svg> تبدیل گفتار به متن';};rec.start();});}}
    window.addEventListener('beforeunload',()=>{cleanupStream();if(objectUrl)URL.revokeObjectURL(objectUrl);},{once:true});
  });
};
window.initVoiceRecorders();
document.querySelectorAll('[data-bulk-select-all]').forEach(master=>master.addEventListener('change',()=>{const form=master.closest('form');if(!form)return;form.querySelectorAll('input[name="ids[]"]').forEach(cb=>cb.checked=master.checked);}));


// v1.4.2 — fast completion toggles. Avoid full document POST/redirect for the
// most frequent actions while preserving the ordinary form as a no-JS fallback.
(()=>{
  const map={
    toggle_checklist_item:['checklist_item','item_id'],
    toggle_project_stage:['project_stage','stage_id'],
    toggle_project_template_item:['project_template_item','item_id'],
    toggle_project_checklist_item:['project_checklist_item','item_id']
  };
  let completionQueue=Promise.resolve();
  document.addEventListener('submit',async e=>{
    const form=e.target;if(!(form instanceof HTMLFormElement))return;
    const action=form.querySelector('input[name="action"]')?.value||'';
    if(!map[action]||!window.fetch)return;
    const [kind,idField]=map[action];const id=Number(form.querySelector(`[name="${idField}"]`)?.value||0);if(!id)return;
    e.preventDefault();
    if(form.dataset.saving==='1')return;
    form.dataset.saving='1';
    const btn=form.querySelector('button');if(btn)btn.disabled=true;const row=form.closest('.task-row,.stage-row,.template-stage,.stage-template-subitem');
    const wasDone=!!row?.classList.contains('done');const next=!wasDone;
    btn?.setAttribute('aria-busy','true');btn?.classList.add('is-saving');
    if(row)row.classList.toggle('done',next);if(btn)btn.textContent=next?'✓':'';
    const previous=completionQueue;let releaseCompletion;completionQueue=new Promise(resolve=>releaseCompletion=resolve);
    await previous;
    try{
      const res=await fetch('action.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':window.CSRF||''},body:JSON.stringify({action:'quick_toggle',kind,id})});
      const out=await res.json().catch(()=>({ok:false,error:'پاسخ نامعتبر از سرور'}));
      if(!res.ok||!out.ok)throw new Error(out.error||'ذخیره نشد');
      const done=!!out.done;if(row)row.classList.toggle('done',done);if(btn)btn.textContent=done?'✓':'';
      if(out.project_state)window.updateProjectState?.(out.project_state);
      if(out.checklist_state){const stateSeq=(window.__checklistStateSeq=(window.__checklistStateSeq||0)+1);window.updateChecklistState?.(out.checklist_state,stateSeq);}
    }catch(err){
      if(row)row.classList.toggle('done',wasDone);if(btn)btn.textContent=wasDone?'✓':'';
      toast(err?.message||'ذخیره وضعیت انجام نشد.', 'error');
    }finally{releaseCompletion();form.dataset.saving='0';if(btn)btn.disabled=false;btn?.removeAttribute('aria-busy');btn?.classList.remove('is-saving');}
  },true);
})();


// v1.6.6 — edit the checklist title in its own row, with an ordinary POST fallback.
window.initChecklistEditors=()=>{
  window.updateChecklistState=(state,seq)=>{
    // v1.6.7 — ignore stale toggle responses: only the latest request's state wins.
    if(typeof seq==='number'){
      const last=window.updateChecklistState._seq||0;
      if(seq<last)return;
      window.updateChecklistState._seq=seq;
    }
    const set=(selector,text)=>document.querySelectorAll(selector).forEach(el=>el.textContent=text);
    set('[data-checklist-summary]',state.summary);
    set('[data-checklist-percent-label]',state.percent_label);
    set('[data-checklist-completed]',state.completed_label);
    document.querySelectorAll('[data-checklist-progress]').forEach(el=>el.style.width=`${state.percent}%`);
    for(const item of state.items||[]){
      const row=document.querySelector(`.task-row[data-id="${item.id}"]`);if(!row)continue;
      if(typeof seq==='number'){
        const rs=Number(row.dataset.stateSeq||0);
        if(seq<rs)continue;
        row.dataset.stateSeq=String(seq);
      }
      row.classList.toggle('done',item.done);
      const button=row.querySelector('[data-item-toggle] button');
      if(button){button.textContent=item.done?'✓':'';button.setAttribute('aria-pressed',String(item.done));}
      const completed=row.querySelector('[data-item-completed]');if(completed)completed.textContent=item.completed_label;
    }
  };
  const forms=[...document.querySelectorAll('[data-inline-checklist]')];
  const dirty=form=>form.classList.contains('is-editing')&&[...form.querySelectorAll('input,textarea')].some(el=>el.value!==el.defaultValue);
  const close=form=>{
    form.classList.remove('is-editing');form.querySelector('[name="content"]').readOnly=true;
    const details=form.querySelector('[data-inline-fields]');if(details)details.open=false;
  };
  forms.forEach(form=>{if(form.dataset.inlineReady)return;form.dataset.inlineReady='1';
    const title=form.querySelector('[name="content"]'),status=form.querySelector('[data-inline-status]');
    form.classList.add('is-ready');title.readOnly=true;
    const open=()=>{if(form.dataset.saving==='1')return;form.classList.add('is-editing');title.readOnly=false;status.textContent='';title.focus();title.select();};
    form.querySelector('[data-inline-start]').addEventListener('click',open);
    title.addEventListener('click',()=>{if(title.readOnly)open();});
    const cancel=()=>{if(form.dataset.saving==='1')return;form.reset();close(form);status.textContent='';form.querySelector('[data-inline-start]').focus();};
    form.querySelector('[data-inline-cancel]').addEventListener('click',cancel);
    form.addEventListener('keydown',e=>{
      if(e.key!=='Escape'||!form.classList.contains('is-editing'))return;
      // v1.6.7 — if the Jalali date picker is open, let its own document-level
      // closer handle Escape instead of cancelling the whole edit.
      if(document.querySelector('.jalali-popover'))return;
      e.preventDefault();cancel();
    });
    form.addEventListener('submit',async e=>{
      e.preventDefault();if(form.dataset.saving==='1'||!form.reportValidity())return;
      form.dataset.saving='1';form.setAttribute('aria-busy','true');status.textContent='در حال ذخیره…';
      const payload=Object.fromEntries(new FormData(form));
      const controls=[...form.querySelectorAll('button,input,textarea')];controls.forEach(el=>el.disabled=true);
      try{
        const res=await fetch('action.php',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':window.CSRF||''},body:JSON.stringify(payload)});
        const out=await res.json().catch(()=>({ok:false,error:'پاسخ سرور معتبر نیست.'}));
        // v1.6.7 — on 409 the server returns the fresh revision: adopt it so a
        // retry doesn't deadlock, but still surface the conflict warning.
        if(res.status===409){status.textContent='این مورد جای دیگری تغییر کرده است. متن خودت را کپی کن و صفحه را تازه‌سازی کن؛ ذخیره دوباره روی نسخه جدید بازنویسی نمی‌شود.';}
        if(!res.ok||!out.ok)throw new Error(out.error||'ذخیره نشد.');
        const item=out.item;title.value=item.content;
        form.querySelector('[name="description"]').value=item.description;
        form.querySelector('[name="link_url"]').value=item.link_url;
        // v1.6.7 — refresh reminder inputs from normalized server values when provided.
        if(item.reminder_date!=null){const rd=form.querySelector('[name="reminder_date"]');if(rd)rd.value=item.reminder_date;}
        if(item.reminder_time!=null){const rt=form.querySelector('[name="reminder_time"]');if(rt)rt.value=item.reminder_time;}
        form.querySelector('[name="expected_revision"]').value=item.revision;
        form.querySelectorAll('input,textarea').forEach(el=>el.defaultValue=el.value);
        const row=form.closest('.task-row'),description=row.querySelector('[data-item-description]'),link=row.querySelector('[data-item-link]'),reminder=row.querySelector('[data-item-reminder]');
        description.textContent=item.description;description.hidden=!item.description;
        link.textContent=`↗ ${item.link_url}`;link.setAttribute('href',item.link_url);link.hidden=!item.link_url;
        reminder.textContent=`یادآوری ${item.reminder_label}`;reminder.hidden=!item.reminder_label;
        form.querySelector('[data-copy-value]').dataset.copyValue=item.content;
        close(form);status.textContent='ذخیره شد.';
      }catch(err){status.textContent=err.message||'ذخیره نشد؛ دوباره تلاش کن.';}
      finally{controls.forEach(el=>el.disabled=false);form.dataset.saving='0';form.removeAttribute('aria-busy');}
    });
  });
  window.addEventListener('beforeunload',e=>{if(forms.some(dirty)){e.preventDefault();e.returnValue='';}});
};
window.initChecklistEditors();

// v1.6.7 — global command palette: keyboard navigation, grouping, recents.
(()=>{
  const palette=document.querySelector('[data-command-palette]');
  const input=palette?.querySelector('[data-command-input]');
  const box=palette?.querySelector('.command-results');
  const openPalette=()=>{if(!palette)return;if(input)input.value='';render();palette.hidden=false;setTimeout(()=>input?.focus(),0)};
  const closePalette=()=>{if(palette)palette.hidden=true};
  document.addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){e.preventDefault();palette?.hidden?openPalette():closePalette();}if(e.key==='Escape')closePalette();});
  palette?.addEventListener('click',e=>{if(e.target===palette)closePalette();});
  if(!palette||!input||!box)return;
  const GROUP_ORDER=['رفتن','ساختن','اقدام'];
  const RECENT_KEY='mininote-command-recents';
  const getRecents=()=>{try{const r=JSON.parse(localStorage.getItem(RECENT_KEY)||'[]');return Array.isArray(r)?r:[]}catch(e){return[]}};
  const saveRecent=href=>{try{localStorage.setItem(RECENT_KEY,JSON.stringify([href,...getRecents().filter(h=>h!==href)].slice(0,5)))}catch(e){}};
  const items=[...box.querySelectorAll('a')].map(a=>({el:a,href:a.getAttribute('href')||'',label:(a.textContent||'').trim(),group:a.dataset.commandGroup||'رفتن'}));
  let visible=[],activeIdx=-1;
  const addGroupLabel=g=>{const h=document.createElement('div');h.className='command-group-label';h.textContent=g;box.appendChild(h);};
  const addItem=i=>{
    const a=i.el.cloneNode(true);
    a.setAttribute('role','option');a.tabIndex=-1;
    box.appendChild(a);
    visible.push({a,href:i.href});
  };
  const setActive=i=>{
    if(!visible.length){activeIdx=-1;return;}
    activeIdx=(i+visible.length)%visible.length;
    visible.forEach((v,j)=>{v.a.classList.toggle('is-active',j===activeIdx);v.a.setAttribute('aria-selected',j===activeIdx?'true':'false');});
    visible[activeIdx].a.scrollIntoView({block:'nearest'});
  };
  const activate=i=>{
    const v=visible[i];if(!v)return;
    saveRecent(v.href);closePalette();
    location.href=v.href;
  };
  const render=()=>{
    const q=input.value.trim().toLowerCase();
    box.innerHTML='';visible=[];
    if(!q){
      const recents=getRecents().map(h=>items.find(i=>i.href===h)).filter(Boolean);
      if(recents.length){addGroupLabel('اخیر');recents.forEach(addItem);}
    }
    const matched=items.filter(i=>!q||i.label.toLowerCase().includes(q));
    const byGroup={};
    matched.forEach(i=>{(byGroup[i.group]=byGroup[i.group]||[]).push(i);});
    const shown=new Set(visible.map(v=>v.href));
    GROUP_ORDER.concat(Object.keys(byGroup).filter(g=>!GROUP_ORDER.includes(g))).forEach(g=>{
      const fresh=(byGroup[g]||[]).filter(i=>!shown.has(i.href));
      if(!fresh.length)return;
      addGroupLabel(g);fresh.forEach(i=>{addItem(i);shown.add(i.href);});
    });
    setActive(0);
  };
  input.addEventListener('input',render);
  input.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'){e.preventDefault();setActive(activeIdx+1);}
    else if(e.key==='ArrowUp'){e.preventDefault();setActive(activeIdx-1);}
    else if(e.key==='Enter'&&activeIdx>=0){e.preventDefault();activate(activeIdx);}
  });
  box.addEventListener('click',e=>{
    const a=e.target.closest('a');if(!a)return;
    const idx=visible.findIndex(v=>v.a===a);
    if(idx>=0){e.preventDefault();activate(idx);}
  });

  const modal=document.querySelector('[data-global-voice-modal]');
  const open=document.querySelector('[data-global-voice-open]'),close=document.querySelector('[data-global-voice-close]');
  const start=modal?.querySelector('[data-global-voice-start]'),stop=modal?.querySelector('[data-global-voice-stop]'),save=modal?.querySelector('[data-global-voice-save]');
  const preview=modal?.querySelector('[data-global-voice-preview]'),status=modal?.querySelector('[data-global-voice-status]'),time=modal?.querySelector('[data-global-voice-time]');
  const title=modal?.querySelector('[data-global-voice-title]'),trans=modal?.querySelector('[data-global-voice-transcript]'),target=modal?.querySelector('[data-global-voice-target]');
  let recorder,stream,chunks=[],blob,timer,started=0,recognizer;
  const fa=v=>String(v).replace(/\d/g,d=>'۰۱۲۳۴۵۶۷۸۹'[+d]);
  const cleanup=()=>{stream?.getTracks().forEach(t=>t.stop());stream=null;if(timer)clearInterval(timer);timer=null;try{recognizer?.stop()}catch(e){}try{if(preview&&preview.src&&preview.src.startsWith('blob:')){URL.revokeObjectURL(preview.src);preview.removeAttribute('src');}}catch(e){}};
  open?.addEventListener('click',()=>{modal.hidden=false;});close?.addEventListener('click',()=>{cleanup();modal.hidden=true;});modal?.addEventListener('click',e=>{if(e.target===modal){cleanup();modal.hidden=true;}});
  start?.addEventListener('click',async()=>{try{stream=await navigator.mediaDevices.getUserMedia({audio:true});chunks=[];blob=null;recorder=new MediaRecorder(stream);recorder.ondataavailable=e=>{if(e.data.size)chunks.push(e.data)};recorder.onstop=()=>{cleanup();blob=new Blob(chunks,{type:recorder.mimeType||'audio/webm'});preview.src=URL.createObjectURL(blob);preview.hidden=false;save.disabled=!blob.size;start.disabled=false;stop.disabled=true;status.textContent='آماده ذخیره در صندوق ورودی.';};recorder.start(400);started=Date.now();start.disabled=true;stop.disabled=false;save.disabled=true;timer=setInterval(()=>{const sec=Math.floor((Date.now()-started)/1000);time.textContent=fa(`${String(Math.floor(sec/60)).padStart(2,'0')}:${String(sec%60).padStart(2,'0')}`)},1000);status.textContent='در حال ضبط…';
    const SR=window.SpeechRecognition||window.webkitSpeechRecognition;if(SR){recognizer=new SR();recognizer.lang='fa-IR';recognizer.continuous=true;recognizer.interimResults=false;recognizer.onresult=e=>{for(let i=e.resultIndex;i<e.results.length;i++)if(e.results[i].isFinal)trans.value+=(trans.value?' ':'')+e.results[i][0].transcript};try{recognizer.start()}catch(e){}}
  }catch(e){status.textContent='دسترسی میکروفون داده نشد یا مرورگر ضبط را پشتیبانی نمی‌کند.';}});
  stop?.addEventListener('click',()=>{if(recorder?.state!=='inactive')recorder.stop();});
  save?.addEventListener('click',async()=>{if(!blob)return;save.disabled=true;status.textContent='در حال ذخیره…';const fd=new FormData();fd.set('csrf',window.CSRF||'');fd.set('action','save_quick_voice');fd.set('title',title.value||'');fd.set('transcript',trans.value||'');fd.set('target_mode',target?.value||'inbox');fd.set('target_page',modal?.dataset.contextPage||'');fd.set('target_id',modal?.dataset.contextId||'0');const type=(blob.type||'audio/webm').split(';')[0],ext=type.includes('ogg')?'ogg':type.includes('mp4')?'m4a':'webm';fd.append('media_file',blob,`quick-voice-${Date.now()}.${ext}`);try{const r=await fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin'});const out=await r.json();if(!r.ok||!out.ok)throw new Error(out.error||'ذخیره نشد');status.textContent='✓ ویس ذخیره شد.';setTimeout(()=>{modal.hidden=true;if(out.redirect)location.href=out.redirect;else if((target?.value||'')==='inbox')location.href='index.php?page=inbox';else location.reload();},450);}catch(e){save.disabled=false;status.textContent=e.message||'ذخیره نشد.';}});
})();
