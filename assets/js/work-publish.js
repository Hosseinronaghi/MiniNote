(() => {
    document.querySelectorAll('[data-work-embed]').forEach(button => {
        button.hidden = false;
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
        const speed = card?.querySelector('[data-work-speed]');
        speed?.addEventListener('change', () => { media.playbackRate = Number(speed.value) || 1; });
        const base = new URL(window.APP_BASE || '.', window.location.href).pathname;
        const key = 'mn-position:' + base + ':' + media.dataset.workPlayer;
        let last = 0;
        media.addEventListener('loadedmetadata', () => {
            try {
                const previous = Number(sessionStorage.getItem(key));
                if (previous > 0 && Number.isFinite(media.duration) && previous < media.duration - 1) media.currentTime = previous;
            } catch (_) {}
        });
        media.addEventListener('timeupdate', () => {
            if (Math.abs(last - media.currentTime) < 3 || !Number.isFinite(media.duration)) return;
            last = media.currentTime;
            try { sessionStorage.setItem(key, String(last)); } catch (_) {}
        });
        media.addEventListener('ended', () => {try { sessionStorage.removeItem(key); } catch (_) {}});
    });
    document.querySelectorAll('[data-bulk-select]').forEach(form => {
        const boxes = [...(document.querySelectorAll('input[name="ids[]"]') || [])].filter(box=>box.form===form);
        const all = form.querySelector('[data-bulk-all]');
        const counter = form.querySelector('[data-bulk-count]');
        const update = () => {
            const n = boxes.filter(box=>box.checked).length;
            all.checked = n > 0 && n === boxes.length;
            all.indeterminate = n > 0 && n < boxes.length;
            counter.textContent = n.toLocaleString('fa-IR')+' انتخاب';
        };
        all.addEventListener('change',()=>{boxes.forEach(box=>box.checked=all.checked);update();});
        boxes.forEach(box=>box.addEventListener('change',update));update();
    });
})();
