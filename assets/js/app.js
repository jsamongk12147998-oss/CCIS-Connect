(function () {
    const b = document.body;
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const BASEP = meta('base'),
        TOKEN = meta('csrf');
    const mob = () => innerWidth < 992;

    /* ---- Sidebar: mini rail on desktop, drawer on tablet/mobile ---- */
    const tg = document.getElementById('tg'),
        tgm = document.getElementById('tgm'),
        ov = document.getElementById('ov');
    try {
        if (!mob() && localStorage.getItem('sb') === 'mini') b.classList.add('sb-mini');
    } catch (e) {}
    if (tg)
        tg.addEventListener('click', () => {
            b.classList.toggle('sb-open');
            tg.setAttribute('aria-expanded', b.classList.contains('sb-open'));
        });
    if (tgm)
        tgm.addEventListener('click', () => {
            b.classList.toggle('sb-mini');
            try {
                localStorage.setItem('sb', b.classList.contains('sb-mini') ? 'mini' : 'full');
            } catch (e) {}
        });
    if (ov) ov.addEventListener('click', () => b.classList.remove('sb-open'));
    addEventListener('keydown', (e) => {
        if (e.key === 'Escape') b.classList.remove('sb-open');
    });

    /* ---- Toasts ---- */
    window.toast = function (msg, type) {
        const box = document.getElementById('toasts');
        if (!box || !window.bootstrap) return;
        const el = document.createElement('div');
        el.className = 'toast align-items-center text-bg-' + (type === 'danger' ? 'danger' : 'success') + ' border-0';
        el.setAttribute('role', type === 'danger' ? 'alert' : 'status');
        const d = document.createElement('div');
        d.className = 'd-flex';
        const t = document.createElement('div');
        t.className = 'toast-body';
        t.textContent = msg;
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'btn-close btn-close-white me-2 m-auto';
        x.setAttribute('data-bs-dismiss', 'toast');
        x.setAttribute('aria-label', 'Close');
        d.append(t, x);
        el.append(d);
        box.append(el);
        el.addEventListener('hidden.bs.toast', () => el.remove());
        new bootstrap.Toast(el, { delay: 3500 }).show();
    };

    /* ---- Confirm modal: returns Promise<boolean>; optional text prompt for reasons ---- */
    window.confirmModal = function (msg, okLabel, opts) {
        opts = opts || {};
        return new Promise((res) => {
            const m = document.createElement('div');
            m.className = 'modal fade';
            m.tabIndex = -1;
            m.setAttribute('role', 'dialog');
            m.setAttribute('aria-modal', 'true');
            m.innerHTML =
                '<div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content"><div class="modal-body"><p class="mb-0 cm-msg"></p></div><div class="modal-footer border-0 pt-0"><button type="button" class="btn btn-light btn-sm" data-no>Cancel</button><button type="button" class="btn btn-sm" data-yes></button></div></div></div>';
            m.querySelector('.cm-msg').textContent = msg;
            const yes = m.querySelector('[data-yes]');
            yes.textContent = okLabel || 'Delete';
            yes.className = 'btn btn-sm ' + (opts.safe ? 'btn-success' : 'btn-danger');
            let inp = null;
            if (opts.prompt) {
                inp = document.createElement('input');
                inp.className = 'form-control form-control-sm mt-2';
                inp.maxLength = 255;
                inp.placeholder = opts.prompt;
                inp.setAttribute('aria-label', opts.prompt);
                m.querySelector('.modal-body').append(inp);
            }
            document.body.append(m);
            const bm = new bootstrap.Modal(m);
            let v = false;
            yes.onclick = () => {
                if (inp && !inp.value.trim()) return inp.focus();
                v = true;
                bm.hide();
            };
            m.querySelector('[data-no]').onclick = () => bm.hide();
            m.addEventListener('hidden.bs.modal', () => {
                const val = inp ? inp.value.trim() : '';
                m.remove();
                res(inp ? (v ? val : false) : v);
            });
            bm.show();
        });
    };
    document.addEventListener('submit', async (e) => {
        const f = e.target;
        if (!f.dataset || !f.dataset.confirm || f.dataset.ok) return;
        e.preventDefault();
        if (await confirmModal(f.dataset.confirm, f.dataset.okLabel || 'Confirm', { safe: f.dataset.safe === '1' })) {
            f.dataset.ok = '1';
            f.requestSubmit(e.submitter || undefined);
        }
    });
    /* ---- Button loading state (prevents double submit) ---- */
    document.addEventListener('submit', (e) => {
        const f = e.target;
        if (e.defaultPrevented || f.classList.contains('cform') || f.hasAttribute('data-noload')) return;
        const btn = e.submitter || f.querySelector('button:not([type]),button[type=submit]');
        if (btn && !btn.classList.contains('is-loading'))
            setTimeout(() => {
                btn.classList.add('is-loading');
                btn.setAttribute('aria-busy', 'true');
            }, 0);
    });
    addEventListener('pageshow', () => document.querySelectorAll('.is-loading').forEach((x) => x.classList.remove('is-loading')));

    /* ---- Bookmarks (save / unsave) ---- */
    document.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-bm]');
        if (!b || b.disabled) return;
        e.preventDefault();
        const [type, id] = b.dataset.bm.split(':');
        b.disabled = true;
        try {
            const f = new FormData();
            f.append('csrf', TOKEN); f.append('type', type); f.append('id', id);
            const r = await fetch(BASEP + '/api/bookmarks.php', { method: 'POST', body: f, credentials: 'same-origin' });
            if (!r.ok) throw new Error();
            const { saved } = await r.json();
            document.querySelectorAll('[data-bm="' + b.dataset.bm + '"]').forEach((x) => {
                x.classList.toggle('on', saved);
                x.setAttribute('aria-pressed', String(saved));
                x.setAttribute('aria-label', saved ? 'Remove from saved' : 'Save for later');
                const i = x.querySelector('i'), t = x.querySelector('.t');
                if (i) i.className = 'fa-bookmark fa-' + (saved ? 'solid' : 'regular');
                if (t) t.textContent = saved ? 'Saved' : 'Save';
            });
            if (b.hasAttribute('data-remove-row') && !saved) b.closest('.mini').remove();
            toast(saved ? 'Saved for later.' : 'Removed from saved.');
        } catch (x) { toast('Could not update saved items.', 'danger'); }
        b.disabled = false;
    });

    /* ---- Copy link helper ---- */
    document.addEventListener('click', async (e) => {
        const a = e.target.closest('[data-copy-link]');
        if (!a) return;
        e.preventDefault();
        const url = location.origin + a.dataset.copyLink;
        try {
            await navigator.clipboard.writeText(url);
            toast('Link copied.');
        } catch (x) {
            prompt('Copy this link:', url);
        }
    });

    /* ---- Global search: suggestions, clear, keyboard, mobile expand ---- */
    (function () {
        const form = document.getElementById('gsearch'),
            inp = document.getElementById('gsq'),
            clr = document.getElementById('gsclr'),
            box = document.getElementById('gsug'),
            bar = document.getElementById('topbar'),
            open = document.getElementById('gsopen'),
            back = document.getElementById('gsback');
        if (!form || !inp) return;
        let timer = 0, ctl = null, seq = 0, active = -1, last = '';
        const opts = () => Array.from(box.querySelectorAll('.gs-opt'));
        const hide = () => {
            box.hidden = true;
            inp.setAttribute('aria-expanded', 'false');
            inp.removeAttribute('aria-activedescendant');
            active = -1;
        };
        const show = () => {
            box.hidden = false;
            inp.setAttribute('aria-expanded', 'true');
        };
        const setActive = (i) => {
            const o = opts();
            o.forEach((x, k) => x.setAttribute('aria-selected', k === i ? 'true' : 'false'));
            active = i;
            if (o[i]) {
                inp.setAttribute('aria-activedescendant', o[i].id);
                o[i].scrollIntoView({ block: 'nearest' });
            } else inp.removeAttribute('aria-activedescendant');
        };
        const marked = (txt, toks) => {
            const f = document.createDocumentFragment();
            if (!toks || !toks.length) { f.append(txt); return f; }
            const re = new RegExp('(' + toks.map((t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'ig');
            txt.split(re).forEach((p, i) => {
                if (i % 2) { const m = document.createElement('mark'); m.textContent = p; f.append(m); } else if (p) f.append(p);
            });
            return f;
        };
        const msg = (t) => { box.textContent = ''; const d = document.createElement('div'); d.className = 'gs-msg'; d.setAttribute('role', 'status'); d.textContent = t; box.append(d); show(); };
        function draw(r, q) {
            box.textContent = '';
            if (r.min) return msg('Type at least 2 characters to search.');
            if (!r.groups.length) return msg('No matches for “' + q + '”. Press Enter to search everything.');
            let n = 0;
            r.groups.forEach((g) => {
                const h = document.createElement('div');
                h.className = 'gs-grp'; h.setAttribute('role', 'presentation'); h.textContent = g.label;
                box.append(h);
                g.items.forEach((it) => {
                    const a = document.createElement('a');
                    a.className = 'gs-opt'; a.href = it.href; a.id = 'gso' + n++; a.setAttribute('role', 'option'); a.setAttribute('aria-selected', 'false');
                    const gi = document.createElement('span'); gi.className = 'gi'; gi.innerHTML = '<i class="fa fa-' + g.icon + '" aria-hidden="true"></i>';
                    const t = document.createElement('span'); t.className = 'gt';
                    const b = document.createElement('b'); b.append(marked(it.title, r.tokens));
                    const s = document.createElement('small'); s.textContent = it.sub;
                    t.append(b, s); a.append(gi, t); box.append(a);
                });
            });
            const all = document.createElement('a');
            all.className = 'gs-all'; all.href = BASEP + '/search.php?q=' + encodeURIComponent(q);
            all.textContent = 'See all results for “' + q + '”';
            box.append(all);
            show();
        }
        async function fetchSug() {
            const q = inp.value.trim();
            if (q === last) return;
            last = q;
            if (ctl) ctl.abort();
            if (q.length < 2) { q.length ? msg('Type at least 2 characters to search.') : hide(); return; }
            ctl = new AbortController();
            const my = ++seq;
            box.setAttribute('aria-busy', 'true');
            try {
                const res = await fetch(BASEP + '/api/search.php?q=' + encodeURIComponent(q), { signal: ctl.signal, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (my !== seq) return;
                if (res.status === 429) return msg('Too many searches. Please wait a moment.');
                if (!res.ok) return msg('Suggestions are unavailable. Press Enter to search.');
                draw(await res.json(), q);
            } catch (e) {
                if (e.name !== 'AbortError') msg('Suggestions are unavailable. Press Enter to search.');
            } finally { if (my === seq) box.removeAttribute('aria-busy'); }
        }
        inp.addEventListener('input', () => {
            clr.hidden = inp.value === '';
            clearTimeout(timer);
            timer = setTimeout(fetchSug, 250);
        });
        inp.addEventListener('focus', () => { if (inp.value.trim().length >= 2 && box.children.length) show(); });
        clr.addEventListener('click', () => { inp.value = ''; clr.hidden = true; last = ''; hide(); inp.focus(); });
        inp.addEventListener('keydown', (e) => {
            const o = opts();
            if (e.key === 'ArrowDown') { if (!box.hidden && o.length) { e.preventDefault(); setActive((active + 1) % o.length); } }
            else if (e.key === 'ArrowUp') { if (!box.hidden && o.length) { e.preventDefault(); setActive((active - 1 + o.length) % o.length); } }
            else if (e.key === 'Enter') { if (!box.hidden && active > -1 && o[active]) { e.preventDefault(); location.href = o[active].href; } }
            else if (e.key === 'Escape') {
                e.preventDefault(); /* Chrome would otherwise clear type=search itself, even when we only mean to close the list */
                if (!box.hidden) { hide(); e.stopPropagation(); }
                else if (inp.value) { inp.value = ''; clr.hidden = true; last = ''; }
                else closeMobile();
            }
        });
        form.addEventListener('submit', (e) => { if (inp.value.trim() === '') { e.preventDefault(); inp.focus(); } });
        document.addEventListener('click', (e) => { if (!form.contains(e.target)) hide(); });
        /* Mobile: search icon expands the field across the toolbar */
        function openMobile() { bar.classList.add('searching'); open.setAttribute('aria-expanded', 'true'); inp.focus(); }
        function closeMobile() { if (!bar.classList.contains('searching')) return; bar.classList.remove('searching'); open.setAttribute('aria-expanded', 'false'); hide(); open.focus(); }
        if (open) open.addEventListener('click', openMobile);
        if (back) back.addEventListener('click', closeMobile);
        addEventListener('resize', () => { if (innerWidth >= 768) { bar.classList.remove('searching'); open && open.setAttribute('aria-expanded', 'false'); } });
        /* "/" focuses search (when not typing in a field) */
        document.addEventListener('keydown', (e) => {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const t = e.target;
            if (t && (t.isContentEditable || /^(input|textarea|select)$/i.test(t.tagName))) return;
            e.preventDefault();
            if (innerWidth < 768) openMobile(); else inp.focus();
        });
    })();

    /* ---- Notification bell ---- */
    const bell = document.getElementById('nbtn');
    if (!bell) return;
    const cnt = document.getElementById('ncount'),
        list = document.getElementById('nlist'),
        tabs = document.querySelectorAll('.nf-tabs button');
    let cat = 'all';
    const ICONS = { connection: 'user-group', reaction: 'thumbs-up', comment: 'comment', mention: 'at', announcement: 'bullhorn', bill: 'droplet', payment: 'receipt', event: 'calendar-day', security: 'shield-halved', research: 'flask', discussion: 'comments' };
    const post = (d) => {
        const f = new FormData();
        f.append('csrf', TOKEN);
        for (const k in d) f.append(k, d[k]);
        return fetch(BASEP + '/api/notifications.php', { method: 'POST', body: f }).then((r) => r.json());
    };
    const setCount = (n) => {
        cnt.textContent = n > 99 ? '99+' : n;
        cnt.hidden = !n;
        bell.setAttribute('aria-label', 'Notifications, ' + n + ' unread');
    };
    function render(items) {
        list.textContent = '';
        if (!items.length) {
            const p = document.createElement('div');
            p.className = 'empty-st';
            p.innerHTML = '<div class="ei"><i class="fa fa-bell-slash" aria-hidden="true"></i></div><h3>You are all caught up</h3><p class="mb-0">New activity will show up here.</p>';
            list.append(p);
            return;
        }
        items.forEach((n) => {
            const a = document.createElement('a');
            a.href = n.href;
            a.className = 'notif-item' + (n.is_read == 1 ? '' : ' unread');
            const i = document.createElement('span');
            i.className = 'ni';
            i.innerHTML = '<i class="fa fa-' + (ICONS[n.type] || 'bell') + '" aria-hidden="true"></i>';
            const w = document.createElement('div');
            const t = document.createElement('b');
            t.textContent = n.title;
            const m = document.createElement('span');
            m.textContent = n.message;
            const s = document.createElement('small');
            s.textContent = n.ago;
            w.append(t, m, s);
            a.append(i, w);
            if (n.is_read != 1) {
                const r = document.createElement('button');
                r.type = 'button';
                r.className = 'btn btn-sm btn-light ms-auto align-self-start';
                r.title = 'Mark as read';
                r.setAttribute('aria-label', 'Mark as read');
                r.innerHTML = '<i class="fa fa-check" aria-hidden="true"></i>';
                r.addEventListener('click', async (ev) => {
                    ev.preventDefault();
                    ev.stopPropagation();
                    const x = await post({ action: 'read', id: n.id });
                    setCount(x.unread || 0);
                    load();
                });
                a.append(r);
            }
            list.append(a);
        });
    }
    async function load() {
        try {
            const r = await (await fetch(BASEP + '/api/notifications.php?action=list&cat=' + encodeURIComponent(cat))).json();
            if (r.items) {
                setCount(r.unread);
                render(r.items);
            }
        } catch (e) {}
    }
    tabs.forEach((t) =>
        t.addEventListener('click', () => {
            cat = t.dataset.cat;
            tabs.forEach((x) => x.setAttribute('aria-selected', x === t));
            load();
        })
    );
    load();
    setInterval(() => {
        if (!document.hidden) load();
    }, 60000);
    bell.addEventListener('show.bs.dropdown', load);
    document.getElementById('nreadall').addEventListener('click', async () => {
        const r = await post({ action: 'read_all' });
        setCount(r.unread || 0);
        load();
    });
})();
