/* Staff > Applicant List > "Send Update": live check of the "List of Applicants" and a final confirmation. */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('update-form');
        var modalEl = document.getElementById('updateModal');
        if (!form || !modalEl) { return; }

        var names = document.getElementById('upd-names');
        var result = document.getElementById('upd-result');
        var link = document.getElementById('upd-link');
        var preview = document.getElementById('upd-preview');
        var resubFields = document.getElementById('resubmission-fields');
        function toggleResubmission() {
            if (resubFields) { resubFields.classList.toggle('d-none', result.value !== 'need_resubmission'); }
            if (link) {
                var requiredForQualified = result.value === 'qualified';
                link.required = requiredForQualified;
                link.setAttribute('aria-required', requiredForQualified ? 'true' : 'false');
            }
        }
        result.addEventListener('change', toggleResubmission);
        toggleResubmission();
        var csrf = form.querySelector('input[name="csrf"]').value;
        var timer = null, seq = 0, last = null;

        function el(tag, cls, text) {
            var n = document.createElement(tag);
            if (cls) { n.className = cls; }
            if (text != null) { n.textContent = text; }
            return n;
        }
        function group(kind, title, items) {
            var box = el('div', 'upd-group ' + kind);
            box.appendChild(el('div', 'upd-group-title', title));
            var ul = el('ul');
            items.forEach(function (it) {
                var li = el('li', null, it.main);
                if (it.sub) { li.appendChild(el('span', 'sub', ' ' + it.sub)); }
                ul.appendChild(li);
            });
            box.appendChild(ul);
            return box;
        }

        function render(data) {
            last = data;
            preview.innerHTML = '';
            if (!data) { return; }
            if (data.matched.length) {
                preview.appendChild(group('ok', 'Will be notified (' + data.matched.length + ')',
                    data.matched.map(function (m) { return { main: m.name, sub: '– ' + m.email }; })));
            }
            if (data.ambiguous.length) {
                preview.appendChild(group('amb', 'More than one match – type the email instead (' + data.ambiguous.length + ')',
                    data.ambiguous.map(function (a) { return { main: '“' + a.input + '”', sub: '→ ' + a.options.join(', ') }; })));
            }
            if (data.unmatched.length) {
                preview.appendChild(group('miss', 'Not found among this scholarship’s applicants (' + data.unmatched.length + ')',
                    data.unmatched.map(function (u) { return { main: u }; })));
            }
        }

        function check() {
            var text = names.value.trim();
            if (!text) { render(null); return; }
            var mine = ++seq;
            var body = new FormData();
            body.append('id', form.dataset.sid);
            body.append('names', text);
            body.append('csrf', csrf);
            fetch(form.dataset.matchUrl, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) { if (mine === seq && data && data.matched) { render(data); } })
                .catch(function () { /* the server checks again on Send */ });
        }

        names.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(check, 400); });
        if (names.value.trim()) { check(); }

        form.addEventListener('submit', function (ev) {
            var problem = '';
            if (!result.value) { problem = 'Please choose Qualified or Not Qualified.'; result.focus(); }
            else if (!names.value.trim()) { problem = 'Please list the applicants who should receive this update.'; names.focus(); }
            else if (result.value === 'need_resubmission' && !form.querySelector('input[name="resubmit_requirements[]"]:checked')) { problem = 'Select at least one requirement to be resubmitted.'; }
            else if (result.value === 'need_resubmission' && !document.getElementById('resubmit-note').value.trim()) { problem = 'Please enter the concern in the Note field.'; }
            else if (result.value === 'qualified' && !link.value.trim()) { problem = 'A group chat link is required for qualified students.'; link.focus(); }
            else if (link.value.trim() && !/^https:\/\//i.test(link.value.trim())) { problem = 'The group chat link must start with https://'; link.focus(); }
            else if (last && !last.matched.length) { problem = 'None of the listed names match an applicant of this scholarship.'; names.focus(); }
            if (problem) { ev.preventDefault(); window.alert(problem); return; }

            var n = last ? last.matched.length : null;
            var who = n === null ? 'the listed applicants' : n + ' student' + (n === 1 ? '' : 's');
            var skipped = last ? last.unmatched.length + last.ambiguous.length : 0;
            var msg = 'Send "' + result.options[result.selectedIndex].text + '" for "' + form.dataset.title + '" to ' + who + '?'
                + (skipped ? '\n\n' + skipped + ' name(s) were not matched and will NOT be notified.' : '')
                + (link.value.trim() ? '\n\nThe group chat link will be included.' : '');
            if (!window.confirm(msg)) { ev.preventDefault(); return; }
            document.getElementById('upd-send').disabled = true;
        });

        // Re-open the dialog when the server sent back an error
        if (modalEl.dataset.open === '1' && typeof bootstrap !== 'undefined') {
            new bootstrap.Modal(modalEl).show();
        }
    });
})();
