/* CCIS Connect: shared client-side validation (UX only; PHP is the authoritative check).
 *  - Passwords:  <input type="password" data-pw-new data-pw-confirm="#confirmId">
 *  - Contact no: <input type="tel" data-contact>   (exactly 11 digits)
 * Rules mirror inc/bootstrap.php: password_error() and contact_error().
 */
(function () {
    'use strict';
    var PW_RULES = [
        { id: 'len', label: 'At least 8 characters', test: function (v) { return v.length >= 8; } },
        { id: 'num', label: 'At least one number', test: function (v) { return /[0-9]/.test(v); } },
        { id: 'spc', label: 'At least one special character (! @ # $ % & *)', test: function (v) { return /[^A-Za-z0-9\s]/.test(v); } },
        { id: 'ws', label: 'No spaces', test: function (v) { return !/\s/.test(v); } },
    ];
    var uid = 0;

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }

    /* ---------- Password ---------- */
    function initPassword(input) {
        var n = ++uid;
        var confirm = input.dataset.pwConfirm ? document.querySelector(input.dataset.pwConfirm) : null;
        var list = el('ul', 'pw-rules');
        list.id = 'pwr' + n;
        list.setAttribute('aria-live', 'polite');
        var items = {};
        var rules = PW_RULES.slice();
        if (confirm) rules.push({ id: 'match', label: 'Confirmation matches', test: function (v) { return v !== '' && v === confirm.value; } });
        rules.forEach(function (r) {
            var li = el('li', 'pw-rule');
            li.innerHTML = '<i class="fa fa-circle" aria-hidden="true"></i><span></span><span class="visually-hidden st"></span>';
            li.children[1].textContent = r.label;
            list.appendChild(li);
            items[r.id] = li;
        });
        var err = el('div', 'invalid-feedback d-block pw-err');
        err.id = 'pwe' + n;
        err.hidden = true;
        /* placed after the toggle wrapper is created (below), directly under THIS field */
        input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + list.id + ' ' + err.id).trim());

        function toggleFor(inp) {
            if (inp.dataset.pwToggle) return;
            inp.dataset.pwToggle = '1';
            var b = el('button', 'pw-toggle');
            b.type = 'button';
            b.setAttribute('aria-label', 'Show password');
            b.setAttribute('aria-pressed', 'false');
            b.innerHTML = '<i class="fa fa-eye" aria-hidden="true"></i>';
            b.addEventListener('click', function () {
                var show = inp.type === 'password';
                inp.type = show ? 'text' : 'password';
                b.setAttribute('aria-pressed', String(show));
                b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                b.firstChild.className = 'fa fa-' + (show ? 'eye-slash' : 'eye');
            });
            var wrap = inp.parentElement;
            wrap.classList.add('pw-wrap');
            wrap.appendChild(b);
        }
        toggleFor(input);
        if (confirm) toggleFor(confirm);
        var anchor = input.parentElement; /* .pw-wrap (or the .fld label): the field's own block */
        anchor.insertAdjacentElement('afterend', list);
        list.insertAdjacentElement('afterend', err);

        function check(touched) {
            var v = input.value, bad = null;
            rules.forEach(function (r) {
                var ok = r.test(v);
                var li = items[r.id];
                li.classList.toggle('ok', ok);
                li.classList.toggle('no', !ok && (touched || v !== ''));
                li.firstChild.className = 'fa fa-' + (ok ? 'circle-check' : 'circle');
                li.lastChild.textContent = ok ? ' (met)' : ' (not met)';
                if (!ok && !bad && (r.id !== 'match' || confirm.value !== '')) bad = r;
            });
            var msg = '';
            if (v !== '' && bad && bad.id !== 'match') msg = bad.label.replace(/^At least/, 'Password needs at least') + (bad.id === 'ws' ? '' : '.');
            if (bad && bad.id === 'ws') msg = 'Password cannot contain spaces.';
            if (bad && bad.id === 'match') msg = 'Passwords do not match.';
            err.hidden = !msg || !touched;
            err.textContent = msg;
            input.setCustomValidity(v !== '' && bad && bad.id !== 'match' ? msg : '');
            if (confirm) confirm.setCustomValidity(confirm.value !== '' && confirm.value !== v ? 'Passwords do not match.' : '');
            input.setAttribute('aria-invalid', String(!!(msg && touched)));
        }
        input.addEventListener('input', function () { check(true); });
        input.addEventListener('blur', function () { check(true); });
        if (confirm) confirm.addEventListener('input', function () { check(true); });
        check(false);
    }

    /* ---------- Contact number ---------- */
    function initContact(input) {
        var n = ++uid;
        input.setAttribute('inputmode', 'numeric');
        input.setAttribute('maxlength', '11');
        input.setAttribute('minlength', '11');
        input.setAttribute('pattern', '[0-9]{11}');
        input.setAttribute('autocomplete', 'tel-national');
        var err = el('div', 'invalid-feedback');
        err.id = 'cne' + n;
        input.insertAdjacentElement('afterend', err);
        input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + err.id).trim());

        function msg(v) {
            if (v === '') return input.required ? 'Enter an 11-digit contact number.' : '';
            if (/[^0-9]/.test(v)) return 'Digits only: no letters, spaces or symbols.';
            if (v.length !== 11) return 'Must be exactly 11 digits (example: 09171234567). You entered ' + v.length + '.';
            return '';
        }
        function check(show) {
            var m = msg(input.value);
            input.setCustomValidity(m);
            err.textContent = m;
            input.classList.toggle('is-invalid', !!m && show);
            input.classList.toggle('is-valid', !m && input.value !== '' && show);
            input.setAttribute('aria-invalid', String(!!m && show));
        }
        input.addEventListener('input', function () { check(true); });
        input.addEventListener('blur', function () { check(true); });
        /* Pasted text is shown as-is and flagged, never silently cut to 11 characters by maxlength. */
        input.addEventListener('paste', function (e) {
            var t = (e.clipboardData || window.clipboardData).getData('text');
            if (/^[0-9]{0,11}$/.test(t)) return;
            e.preventDefault();
            input.value = t;
            check(true);
        });
        var form = input.form;
        if (form && !form.dataset.contactBound) {
            form.dataset.contactBound = '1';
            form.addEventListener('submit', function (e) {
                if (!form.checkValidity()) {
                    e.preventDefault();
                    e.stopImmediatePropagation();
                    form.querySelectorAll('[data-contact]').forEach(function (i) { i.dispatchEvent(new Event('input')); });
                    var f = form.querySelector(':invalid');
                    if (f) f.focus();
                }
            }, true);
        }
        check(false);
        input._ccisRecheck = function () { check(false); };
    }

    function boot(root) {
        (root || document).querySelectorAll('input[data-pw-new]:not([data-bound])').forEach(function (i) { i.dataset.bound = '1'; initPassword(i); });
        (root || document).querySelectorAll('input[data-contact]:not([data-bound])').forEach(function (i) { i.dataset.bound = '1'; initContact(i); });
    }
    window.CCISValidate = { boot: boot, PW_RULES: PW_RULES };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { boot(); });
    else boot();
})();
