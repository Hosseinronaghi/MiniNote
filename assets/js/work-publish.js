(() => {
    const hydrate = container => container.querySelectorAll('.mn-document-inline').forEach(host => {
        if (!host.shadowRoot) {
            const template = host.querySelector('template[shadowrootmode]');
            if (!template || !host.attachShadow) return;
            host.attachShadow({mode:'open'}).append(template.content);
            template.remove();
        }
        host.shadowRoot.querySelectorAll('[data-mn-fragment]').forEach(link => {
            link.tabIndex = 0;
            const jump = () => host.shadowRoot.getElementById(link.dataset.mnFragment)?.scrollIntoView({block:'start'});
            link.addEventListener('click',jump);
            link.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();jump();}});
        });
    });
    hydrate(document);
    document.querySelectorAll('.work-placement select[name=editor_status]').forEach(select=>{
        const panel=select.closest('.work-placement');
        const help=panel.querySelector('[data-placement-help]');
        const update=()=>{
            const status=select.value;
            panel.querySelector('[data-public-only]').hidden=status!=='public';
            panel.querySelector('[data-password-only]').hidden=status!=='password';
            panel.querySelector('[data-publish-extra]').hidden=!status||status==='private';
            help.textContent=({public:'با ذخیره، صفحه برای همه قابل مشاهده است.',private:'با ذخیره، محتوا خصوصی می‌ماند.',password:'فقط با آدرس و رمز باز می‌شود.',unlisted:'هرکس آدرس را داشته باشد می‌تواند صفحه را ببیند.'})[status]||'با ذخیره، دسترسی فعلی تغییر نمی‌کند.';
        };
        select.addEventListener('change',update);update();
    });
    const preview = document.querySelector('[data-note-html-preview]');
    if (preview) {
        const panel = preview.closest('.mn-html-import');
        const draft = panel.querySelector('[data-html-draft]');
        const status = panel.querySelector('[data-html-preview-status]');
        const file = panel.querySelector('input[type=file]');
        let attempt = 0;
        preview.form.addEventListener('submit', async event => {
            if (event.submitter !== preview) return;
            event.preventDefault();
            if (!file.files.length) {
                file.setCustomValidity('ابتدا فایل HTML یا ZIP را انتخاب کنید.');
                file.reportValidity();
                return;
            }
            const seq=++attempt;
            const data=new FormData();
            data.set('csrf',preview.form.elements.csrf.value);
            data.set('id',preview.form.elements.id.value);
            data.set('note_html',file.files[0]);
            data.set('inline_preview','1');
            status.textContent='در حال ساخت پیش‌نمایش…';status.hidden=false;
            try {
                const response=await fetch(preview.formAction,{method:'POST',body:data});
                const text=await response.text();
                if(seq!==attempt)return;
                const parsed=new DOMParser().parseFromString(text,'text/html');
                if(!response.ok)throw Error(parsed.querySelector('p')?.textContent||'پیش‌نمایش ساخته نشد.');
                // Parse into an inert template so the same hydrator works for dynamically inserted documents.
                const t=document.createElement('template');t.innerHTML=text;
                if(!t.content.querySelector('.mn-document-inline'))throw Error('محتوای قابل نمایش پیدا نشد.');
                draft.replaceChildren(t.content);hydrate(draft);draft.hidden=false;status.hidden=true;
            } catch(error) {
                if(seq!==attempt)return;
                status.textContent=error.message||'پیش‌نمایش ساخته نشد.';
            }
        });
        file.addEventListener('change', () => {
            ++attempt;file.setCustomValidity('');draft.hidden=true;draft.replaceChildren();status.hidden=true;
        });
    }
    document.querySelectorAll('[data-work-copy]').forEach(button => button.addEventListener('click', async () => {
        const status = button.parentElement.querySelector('[data-copy-status]');
        try { await navigator.clipboard.writeText(button.dataset.workCopy); status.textContent = 'کپی شد'; }
        catch (_) { status.textContent = 'آدرس را از پیوند انتخاب و کپی کنید.'; }
    }));
    document.querySelectorAll('[data-work-embed]').forEach(button => {
        button.hidden = false;
        const stage = button.closest('[data-embed-stage]');if(stage)stage.hidden=false;
        button.addEventListener('click', () => {
            const frame = document.createElement('iframe');
            frame.title = 'پخش‌کنندهٔ رسانه';
            frame.src = button.dataset.workEmbed;
            frame.allow = 'fullscreen; encrypted-media; picture-in-picture';
            frame.allowFullscreen = true;
            frame.referrerPolicy = 'strict-origin-when-cross-origin';
            frame.className = 'work-embed';
            button.replaceWith(frame);
        }, {once:true});
    });
    document.querySelectorAll('[data-work-player]').forEach(media => {
        const card = media.closest('.work-player');
        const get = name => card.querySelector('[data-player-' + name + ']');
        const controls = get('controls'), seek = get('seek'), play = get('play'), mute = get('mute');
        const volume = get('volume'), message = get('message'), stage = get('stage');
        if (!controls || !seek || !play || !mute || !volume) return;
        const key = 'mn-position:' + location.pathname + ':' + media.dataset.workPlayer + ':' + (new URL(media.src || location.href, location.href).pathname);
        const duration = () => Number.isFinite(media.duration) && media.duration > 0 ? media.duration : 0;
        const digits = new Intl.NumberFormat('fa-IR', {useGrouping:false});
        const time = value => {
            const seconds = Math.floor(Math.max(0,Number(value)||0)), minutes = Math.floor(seconds/60);
            return digits.format(minutes)+':'+digits.format(seconds%60).padStart(2,'۰');
        };
        const position = value => {
            if (duration() && Number.isFinite(value)) {
                try { media.currentTime=Math.max(0,Math.min(value,duration())); } catch (_) {}
            }
        };
        const update = () => {
            seek.disabled=!duration();seek.max=duration();seek.value=media.currentTime;
            get('clock').value=time(media.currentTime)+' / '+(duration()?time(duration()):'—');
            play.textContent=media.paused?'پخش':'مکث';
            mute.textContent=media.muted?'وصل صدا':'بی‌صدا';mute.setAttribute('aria-pressed',String(media.muted));
            volume.value=media.volume;
        };
        const announce = text => {message.textContent=text;message.hidden=!text;};
        let last = 0;
        const save = force => {
            if(!duration() || media.ended || (!force && Math.abs(last-media.currentTime)<3))return;
            last=media.currentTime;
            try { localStorage.setItem(key,String(last)); } catch (_) {}
        };
        const resume = () => {
            try {
                const previous=Number(localStorage.getItem(key));
                if(previous>0&&previous<duration()-1)position(previous);
            } catch (_) {}
            if(media.videoWidth&&media.videoHeight)stage.classList.toggle('work-portrait',media.videoHeight>media.videoWidth);
            update();
        };
        media.addEventListener('loadedmetadata',resume);
        ['durationchange','timeupdate','play','pause','volumechange','ended'].forEach(event=>media.addEventListener(event,update));
        media.addEventListener('timeupdate',()=>save(false));
        media.addEventListener('pause',()=>save(true));
        media.addEventListener('seeked',()=>save(true));
        media.addEventListener('ended',()=>{try{localStorage.removeItem(key);}catch(_){}});
        media.addEventListener('error',()=>announce('این رسانه در دسترس نیست یا قالب آن پشتیبانی نمی‌شود.'));
        play.addEventListener('click',()=>{if(media.paused){announce('');media.play().catch(()=>announce('پخش شروع نشد. منبع یا قالب فایل را بررسی کنید.'));}else media.pause();});
        seek.addEventListener('input',()=>position(Number(seek.value)));
        card.querySelectorAll('[data-player-jump]').forEach(button=>button.addEventListener('click',()=>position(media.currentTime+Number(button.dataset.playerJump))));
        mute.addEventListener('click',()=>{media.muted=!media.muted;});
        volume.addEventListener('input',()=>{media.volume=Number(volume.value);media.muted=media.volume===0;});
        card.querySelector('[data-work-speed]')?.addEventListener('change',event=>{media.playbackRate=Number(event.target.value)||1;});
        const full = get('full'), pip = get('pip'), captions = get('captions');
        if(full&&(document.fullscreenEnabled&&card.requestFullscreen||typeof media.webkitEnterFullscreen==='function')){
            full.hidden=false;
            full.addEventListener('click',async()=>{try{if(document.fullscreenElement)await document.exitFullscreen();else if(document.fullscreenEnabled&&card.requestFullscreen)await card.requestFullscreen();else media.webkitEnterFullscreen();}catch(_){announce('نمای تمام‌صفحه در دسترس نیست.');}});
            document.addEventListener('fullscreenchange',()=>full.textContent=document.fullscreenElement===card?'خروج از تمام‌صفحه':'تمام‌صفحه');
        }
        if(pip&&document.pictureInPictureEnabled&&media.requestPictureInPicture){
            pip.hidden=false;
            pip.addEventListener('click',async()=>{try{if(document.pictureInPictureElement===media)await document.exitPictureInPicture();else await media.requestPictureInPicture();}catch(_){announce('برای تصویر در تصویر ابتدا ویدیو را پخش کنید.');}});
        }
        const cue = get('cue'), textTrack = media.textTracks?.[0];
        const renderCue = () => {
            if(!cue || !textTrack)return;
            cue.textContent = textTrack.mode==='disabled' ? '' : Array.from(textTrack.activeCues || [],item => item.getCueAsHTML().textContent).join('\n');
            cue.hidden = !cue.textContent;
        };
        if(cue)textTrack?.addEventListener('cuechange',renderCue);
        captions?.addEventListener('click',()=>{
            const track=media.textTracks[0];if(!track)return;
            track.mode=track.mode==='disabled'?(cue?'hidden':'showing'):'disabled';
            captions.setAttribute('aria-pressed',String(track.mode!=='disabled'));renderCue();
        });
        if(media.tagName==='VIDEO')media.addEventListener('click',()=>play.click());
        controls.hidden=false;media.controls=false;
        if(media.readyState>=1)resume();else update();
    });
    document.querySelectorAll('[data-studio-media]').forEach(form => {
        const source=form.elements.source;
        const update=()=>form.querySelectorAll('[data-media-for]').forEach(field=>{
            const visible=field.dataset.mediaFor.split(' ').includes(source.value);
            field.hidden=!visible;
            field.querySelectorAll('input,select').forEach(control=>{control.disabled=!visible;});
        });
        source.addEventListener('change',update);update();
    });
    document.querySelectorAll('[data-bulk-select]').forEach(form => {
        const boxes = [...(document.querySelectorAll('input[name="ids[]"]') || [])].filter(box=>box.form===form);
        const all = form.querySelector('[data-bulk-all]');
        const counter = form.querySelector('[data-bulk-count]');
        const update = () => {
            const n = boxes.filter(box=>box.checked).length;
            all.checked = n > 0 && n === boxes.length;
            all.indeterminate = n > 0 && n < boxes.length;
            counter.textContent = n ? n.toLocaleString('fa-IR')+' انتخاب' : '';
            form.querySelectorAll('[data-bulk-action]').forEach(button=>{button.hidden=!n;});
        };
        all.addEventListener('change',()=>{boxes.forEach(box=>box.checked=all.checked);update();});
        boxes.forEach(box=>box.addEventListener('change',update));update();
    });
})();
