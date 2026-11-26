const pw = document.getElementById('pw'),
    eye = document.getElementById('eye'),
    f = document.getElementById('lf'),
    go = document.getElementById('go');
eye.addEventListener('click', () => {
    const s = pw.type === 'password';
    pw.type = s ? 'text' : 'password';
    eye.innerHTML = '<i class="fa-regular fa-eye' + (s ? '' : '-slash') + '"></i>';
    eye.setAttribute('aria-label', s ? 'Hide password' : 'Show password');
});
f.addEventListener('submit', (e) => {
    const v = [...f.querySelectorAll('input[required]')].every((i) => i.value.trim());
    if (!v) {
        e.preventDefault();
        f.querySelectorAll('.fld').forEach((l) => {
            if (!l.querySelector('input').value.trim()) l.style.borderColor = '#ff6b78';
        });
        return;
    }
    go.disabled = true;
    go.innerHTML = '<span><i class="spin"></i>Signing in…</span>';
});
f.querySelectorAll('.fld input').forEach((i) =>
    i.addEventListener('input', () => (i.closest('.fld').style.borderColor = ''))
);
