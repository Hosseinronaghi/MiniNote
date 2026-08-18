(() => {
  const root = document.documentElement;
  document.querySelectorAll('[data-theme-toggle]').forEach(btn => btn.addEventListener('click', () => {
    const dark = root.dataset.theme === 'dark';
    if (dark) delete root.dataset.theme; else root.dataset.theme = 'dark';
    localStorage.setItem('theme', dark ? 'light' : 'dark');
  }));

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

  document.querySelector('[data-menu-toggle]')?.addEventListener('click', () => {
    document.querySelector('.sidebar')?.classList.toggle('open');
  });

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
            alert(err?.message || 'جابجایی ذخیره نشد.');
          }
        });
      });
    }

    list.addEventListener('dragstart', e => {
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
      try { await saveOrder(parentId); } catch (_) { window.location.reload(); }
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

        const init = await jsonFetch({
          action:'upload_init', kind:isProject?'project':(isLibrary?'library':'bookmarks'), filename:file.name, size:file.size, fields
        }, 'شروع آپلود', 1);
        uploadId = init.upload_id;

        let chunkSize = Math.max(8192, Number(init.chunk_size) || 131072);
        const minChunk = Math.max(4096, Number(init.min_chunk_size) || 16384);
        const maxChunk = Math.max(chunkSize, Number(init.max_chunk_size) || 524288);
        let offset = 0;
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
    if (control.closest('.clipboard-field') || control.disabled || control.readOnly || control.classList.contains('rich-editor-source')) return;
    const type = (control.getAttribute('type') || 'text').toLowerCase();
    if (control.tagName === 'INPUT' && skipTypes.has(type)) return;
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
  const selector = [
    '.content h1','.content h2','.content h3','.content p','.content code',
    '.content .file-title','.content .dashboard-row b',
    '.content .stage-display-title','.content .stage-display-description','.content .task-display-content',
    '.content .note-card h3','.content .note-card p','.content .project-card h3','.content .project-card p'
  ].join(',');
  const float = document.createElement('button');
  float.type = 'button';
  float.className = 'copy-hover-button';
  float.textContent = '⧉ کپی';
  document.body.appendChild(float);
  let target = null;
  let hideTimer = null;

  const showFor = el => {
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

    const sync = () => { source.value = editor.innerHTML.trim(); };
    const focus = () => { editor.focus(); };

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
        alert(mode.value === 'template' ? 'یک قالب انتخاب کن.' : 'یک چک‌لیست انتخاب کن.');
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
(() => {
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

  document.querySelectorAll('form').forEach(form => {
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
        const res=await fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin'});
        if(!res.ok) throw new Error(`HTTP ${res.status}`);
        window.location.reload();
      }catch(err){
        form.dataset.mediaUploading='0'; if(button){button.disabled=false;button.textContent=old;}
        alert('آپلود رسانه انجام نشد. دوباره تلاش کن.');
      }
    });
  });
})();

// v1.3.0 — reusable in-browser voice recorder for entity media managers.
(() => {
  const fa = value => String(value).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[Number(d)]);
  const supportedMime = () => {
    if (!window.MediaRecorder) return '';
    const candidates = ['audio/webm;codecs=opus','audio/ogg;codecs=opus','audio/mp4','audio/webm'];
    return candidates.find(x => !MediaRecorder.isTypeSupported || MediaRecorder.isTypeSupported(x)) || '';
  };
  document.querySelectorAll('[data-voice-recorder]').forEach(box => {
    const manager = box.closest('.entity-media-manager');
    const uploadForm = manager?.querySelector('form input[name="action"][value="upload_entity_media"]')?.closest('form');
    const startBtn=box.querySelector('[data-voice-start]'), stopBtn=box.querySelector('[data-voice-stop]'), saveBtn=box.querySelector('[data-voice-save]');
    const preview=box.querySelector('[data-voice-preview]'), status=box.querySelector('[data-voice-status]'), timerEl=box.querySelector('[data-voice-time]'), caption=box.querySelector('[data-voice-caption]');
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
        fd.set('caption',String(caption?.value||'')); fd.set('display_mode','inline');
        fd.append('media_file',blob,`voice-${new Date().toISOString().replace(/[:.]/g,'-')}.${ext}`);
        const res=await fetch(window.location.href,{method:'POST',body:fd,credentials:'same-origin'});
        if(!res.ok)throw new Error(`HTTP ${res.status}`); window.location.reload();
      } catch (err) { saveBtn.disabled=false; startBtn.disabled=false; status.textContent='ذخیره ویس ناموفق بود؛ دوباره تلاش کن.'; }
    });
    window.addEventListener('beforeunload',()=>{cleanupStream();if(objectUrl)URL.revokeObjectURL(objectUrl);},{once:true});
  });
})();
document.querySelectorAll('[data-bulk-select-all]').forEach(master=>master.addEventListener('change',()=>{const form=master.closest('form');if(!form)return;form.querySelectorAll('input[name="ids[]"]').forEach(cb=>cb.checked=master.checked);}));
