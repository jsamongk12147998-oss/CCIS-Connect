/* Feed interactions: reactions, comments, delete/report, load more, composer, @mentions. Needs CSRF + BASEURL (set in foot()). */
const EM = { like: '👍 Like', love: '❤️ Love', celebrate: '👏 Celebrate', helpful: '💡 Helpful' };
async function api(d) {
    const f = new FormData();
    f.append('csrf', CSRF);
    for (const k in d) f.append(k, d[k]);
    try {
        return await (await fetch(BASEURL + '/api/posts/action.php', { method: 'POST', body: f })).json();
    } catch (e) {
        return { error: 'Network error. Please try again.' };
    }
}
document.addEventListener('click', async (e) => {
    const t = e.target.closest('button,a'),
        post = t && t.closest('.post');
    if (t && t.id === 'more') {
        t.classList.add('is-loading');
        const r = await api({ action: 'list', before: t.dataset.last, type: t.dataset.type || '' });
        t.classList.remove('is-loading');
        if (r.error) return toast(r.error, 'danger');
        document.getElementById('feed').insertAdjacentHTML('beforeend', r.html);
        r.more ? (t.dataset.last = r.last) : t.remove();
        return;
    }
    if (!post || !t) return;
    if (t.dataset.react !== undefined) {
        const r = await api({ action: 'react', post_id: post.dataset.id, type: t.dataset.react });
        if (r.error) return toast(r.error, 'danger');
        post.querySelector('.rc').innerHTML = (r.icons || '👍') + ' <span class="n">' + r.rc + '</span>';
        const b = post.querySelector('.rx>.ab');
        b.className = 'ab' + (r.mine ? ' on pop' : '');
        b.textContent = EM[r.mine || 'like'];
        b.dataset.react = r.mine || 'like';
    } else if (t.hasAttribute('data-ctoggle')) {
        e.preventDefault();
        const box = post.querySelector('.cbox');
        box.hidden = !box.hidden;
        if (!box.hidden) {
            box.querySelector('input').focus();
            if (!box.dataset.loaded) {
                box.querySelector('.clist').innerHTML = '<div class="sk sk-line w-75"></div>';
                const r = await api({ action: 'comments', post_id: post.dataset.id });
                box.querySelector('.clist').innerHTML = r.html || '';
                box.dataset.loaded = 1;
            }
        }
    } else if (t.hasAttribute('data-del-post')) {
        e.preventDefault();
        if (!(await confirmModal('Delete this post? Administrators can still restore it.'))) return;
        const r = await api({ action: 'delete_post', post_id: post.dataset.id });
        r.error ? toast(r.error, 'danger') : (post.remove(), toast('Post deleted.'));
    } else if (t.hasAttribute('data-report-post')) {
        e.preventDefault();
        const why = await confirmModal('Report this post to CCIS administrators?', 'Report', { prompt: 'Reason (required)' });
        if (!why) return;
        const r = await api({ action: 'report_post', post_id: post.dataset.id, reason: why });
        r.error ? toast(r.error, 'danger') : toast('Thanks. An administrator will review this post.');
    } else if (t.hasAttribute('data-report-comment')) {
        e.preventDefault();
        const c = t.closest('.cm');
        const why = await confirmModal('Report this comment?', 'Report', { prompt: 'Reason (required)' });
        if (!why) return;
        const r = await api({ action: 'report_comment', post_id: post.dataset.id, comment_id: c.dataset.cid, reason: why });
        r.error ? toast(r.error, 'danger') : toast('Thanks. An administrator will review this comment.');
    } else if (t.hasAttribute('data-del-comment')) {
        e.preventDefault();
        if (!(await confirmModal('Delete this comment?'))) return;
        const c = t.closest('.cm'),
            r = await api({ action: 'delete_comment', post_id: post.dataset.id, comment_id: c.dataset.cid });
        if (r.error) return toast(r.error, 'danger');
        c.remove();
        post.querySelector('.cc').textContent = r.cc;
    }
});
document.addEventListener('submit', async (e) => {
    if (!e.target.classList.contains('cform')) return;
    e.preventDefault();
    const post = e.target.closest('.post'),
        i = e.target.content,
        btn = e.target.querySelector('button');
    if (!i.value.trim()) return;
    btn.disabled = true;
    const r = await api({ action: 'comment', post_id: post.dataset.id, content: i.value });
    btn.disabled = false;
    if (r.error) return toast(r.error, 'danger');
    post.querySelector('.clist').insertAdjacentHTML('beforeend', r.html);
    post.querySelector('.cc').textContent = r.cc;
    i.value = '';
});

/* ---- Composer ---- */
(function () {
    const box = document.getElementById('composer');
    if (!box) return;
    const ta = box.querySelector('textarea'),
        form = box.querySelector('form');
    const open = () => box.classList.add('open');
    ta.addEventListener('focus', open);
    const show = (id, on) => {
        const el = document.getElementById(id);
        if (el) el.classList.toggle('show', on);
        open();
    };
    box.querySelectorAll('[data-tool]').forEach((b) =>
        b.addEventListener('click', () => {
            const k = b.dataset.tool;
            if (k === 'photo') return form.querySelector('input[type=file]').click();
            if (k === 'link') {
                show('cx-link', true);
                return form.link_url.focus();
            }
            if (k === 'tag') {
                open();
                ta.focus();
                ta.setRangeText('@', ta.selectionStart, ta.selectionEnd, 'end');
                ta.dispatchEvent(new Event('input'));
            }
        })
    );
    const file = form.querySelector('input[type=file]');
    file.addEventListener('change', () => {
        const n = document.getElementById('cx-file');
        n.textContent = file.files[0] ? file.files[0].name : '';
        show('cx-file-w', !!file.files[0]);
    });
    form.querySelectorAll('input[name=ptype]').forEach((r) =>
        r.addEventListener('change', () => {
            show('cx-ann', r.value === 'announcement' && r.checked);
            const t = form.querySelector('[name=title]');
            if (t) t.required = r.value === 'announcement' && r.checked;
        })
    );
    if (location.search.includes('compose=1')) {
        open();
        ta.focus();
        box.scrollIntoView({ block: 'center' });
    }
    /* @mention autocomplete */
    const people = window.MENTIONS || [];
    let pop = null,
        sel = 0,
        items = [];
    const close = () => {
        if (pop) pop.remove();
        pop = null;
    };
    const token = () => {
        const v = ta.value.slice(0, ta.selectionStart);
        const m = v.match(/(^|\s)@([\p{L}.'-]*(?: [\p{L}.'-]*)?)$/u);
        return m ? { q: m[2].toLowerCase(), at: v.length - m[2].length - 1 } : null;
    };
    ta.addEventListener('input', () => {
        const tk = token();
        if (!tk) return close();
        items = people.filter((p) => p.n.toLowerCase().includes(tk.q)).slice(0, 6);
        if (!items.length) return close();
        if (!pop) {
            pop = document.createElement('div');
            pop.className = 'mention-pop';
            pop.setAttribute('role', 'listbox');
            ta.parentElement.style.position = 'relative';
            ta.parentElement.append(pop);
            pop.style.top = ta.offsetTop + ta.offsetHeight + 2 + 'px';
        }
        sel = 0;
        pop.innerHTML = '';
        items.forEach((p, i) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = i === 0 ? 'sel' : '';
            b.setAttribute('role', 'option');
            b.textContent = p.n + (p.p ? ' · ' + p.p : '');
            b.addEventListener('mousedown', (ev) => {
                ev.preventDefault();
                pick(p);
            });
            pop.append(b);
        });
    });
    function pick(p) {
        const tk = token();
        if (!tk) return;
        ta.setRangeText('@' + p.n + ' ', tk.at, ta.selectionStart, 'end');
        close();
        ta.focus();
    }
    ta.addEventListener('keydown', (e) => {
        if (!pop) return;
        const bs = pop.children;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            bs[sel].classList.remove('sel');
            sel = (sel + (e.key === 'ArrowDown' ? 1 : bs.length - 1)) % bs.length;
            bs[sel].classList.add('sel');
        } else if (e.key === 'Enter' || e.key === 'Tab') {
            e.preventDefault();
            pick(items[sel]);
        } else if (e.key === 'Escape') close();
    });
    ta.addEventListener('blur', () => setTimeout(close, 120));
})();

/* Highlight a post opened from a notification link */
(function () {
    const m = location.search.match(/[?&]post=(\d+)/);
    const el = m && document.getElementById('post-' + m[1]);
    if (el) {
        el.classList.add('flash');
        el.scrollIntoView({ block: 'center' });
    }
})();
