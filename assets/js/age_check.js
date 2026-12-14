/* Application Form: shows the student's age from the birthday and blocks the application below 18.
 * "Today" comes from the server (data-today, Asia/Manila) so the result matches the server-side check. */
(function () {
    'use strict';

    function parse(v) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || '');
        if (!m) { return null; }
        var y = +m[1], mo = +m[2], d = +m[3];
        var dt = new Date(Date.UTC(y, mo - 1, d));
        if (dt.getUTCFullYear() !== y || dt.getUTCMonth() !== mo - 1 || dt.getUTCDate() !== d) { return null; }   // e.g. Feb 30
        return { y: y, m: mo, d: d, key: v };
    }

    /* Full years between birth and today: one less if this year's birthday has not come yet. */
    function ageOn(b, t) {
        var a = t.y - b.y;
        if (t.m < b.m || (t.m === b.m && t.d < b.d)) { a--; }
        return a;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var input = document.getElementById('birthday');
        var out = document.getElementById('age-check');
        var form = document.getElementById('applyForm');
        if (!input || !out || !form) { return; }

        var today = parse(input.dataset.today) || (function () {
            var n = new Date();
            return { y: n.getFullYear(), m: n.getMonth() + 1, d: n.getDate() };
        })();
        var minAge = parseInt(input.dataset.minAge, 10) || 18;
        var submit = document.getElementById('applySubmit');
        var ok = false;

        function update() {
            var b = parse(input.value), msg = '', cls = '';
            ok = false;
            if (!input.value) {
                msg = '';
            } else if (!b || b.y < 1900) {
                msg = 'Please enter a valid birthday.'; cls = 'bad';
            } else if (b.key > (today.y + '-' + String(today.m).padStart(2, '0') + '-' + String(today.d).padStart(2, '0'))) {
                msg = 'Your birthday cannot be a future date.'; cls = 'bad';
            } else {
                var age = ageOn(b, today);
                if (age >= minAge) {
                    ok = true; cls = 'ok';
                    msg = 'Age: ' + age + ' years old. You can proceed with your application.';
                } else {
                    cls = 'bad';
                    msg = 'Age: ' + age + ' years old. Only applicants who are ' + minAge + ' years old and above can apply.';
                }
            }
            out.textContent = msg;
            out.className = 'age-check' + (cls ? ' ' + cls : '');
            input.classList.toggle('is-invalid', cls === 'bad');
            input.setCustomValidity(cls === 'bad' ? msg : '');
            if (submit) { submit.disabled = !!input.value && !ok; }
        }

        input.addEventListener('input', update);
        input.addEventListener('change', update);
        form.addEventListener('submit', function (ev) {
            update();
            if (!ok) {
                ev.preventDefault();
                if (!input.value) {
                    out.textContent = 'Please enter your birthday.';
                    out.className = 'age-check bad';
                    input.classList.add('is-invalid');
                }
                input.focus();
                input.scrollIntoView({ block: 'center', behavior: 'smooth' });
            }
        });
        update();
    });
})();
