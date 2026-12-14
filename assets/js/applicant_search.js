/* Staff > Applicant List: suggest students while typing in the Search box (2+ letters). */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var input = document.getElementById('q');
        if (!input || !input.dataset.suggestUrl || !window.VSSuggest) { return; }
        var form = input.form;

        VSSuggest.attach(input, {
            minChars: 2,
            source: function (text) {
                return fetch(input.dataset.suggestUrl + '&q=' + encodeURIComponent(text), { credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : []; })
                    .then(function (rows) {
                        return rows.map(function (r) { return { label: r.name, sub: r.email, value: r.name }; });
                    });
            },
            onPick: function () { if (form) { form.submit(); } }   // show that student right away
        });
    });
})();
