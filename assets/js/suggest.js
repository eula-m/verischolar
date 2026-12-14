/* VeriScholar - small reusable "suggestions" dropdown for text inputs.
 *
 *   VSSuggest.attach(inputEl, {
 *       minChars : 2,
 *       source   : function (text) { return Promise.resolve([ {label:'Laguna', sub:'optional', value:'Laguna'} ]); },
 *       onPick   : function (item) { ... }      // called after the input was filled with item.value
 *   });
 */
(function (global) {
    'use strict';

    var uid = 0;

    function attach(input, opts) {
        opts = opts || {};
        var minChars = opts.minChars == null ? 1 : opts.minChars;
        var delay = opts.delay == null ? 150 : opts.delay;
        var items = [], active = -1, timer = null, seq = 0;

        var listId = 'vs-suggest-' + (++uid);
        var list = document.createElement('ul');
        list.className = 'vs-suggest d-none';
        list.id = listId;
        list.setAttribute('role', 'listbox');

        // The dropdown is positioned relative to the input's wrapper
        var wrap = input.parentNode;
        if (!wrap.classList.contains('vs-suggest-wrap')) {
            wrap.classList.add('vs-suggest-wrap');
        }
        input.insertAdjacentElement('afterend', list);

        input.setAttribute('autocomplete', 'off');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-controls', listId);

        function close() {
            list.classList.add('d-none');
            input.setAttribute('aria-expanded', 'false');
            active = -1;
        }

        function highlight(i) {
            var lis = list.children;
            for (var k = 0; k < lis.length; k++) { lis[k].classList.toggle('active', k === i); }
            active = i;
            if (lis[i]) { lis[i].scrollIntoView({ block: 'nearest' }); }
        }

        function pick(i) {
            var it = items[i];
            if (!it) { return; }
            input.value = it.value != null ? it.value : it.label;
            close();
            if (opts.onPick) { opts.onPick(it); }
        }

        function render(text) {
            list.innerHTML = '';
            if (!items.length) { close(); return; }
            var re = null;
            try { re = new RegExp('(' + text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'i'); } catch (e) { /* ignore */ }
            items.forEach(function (it, i) {
                var li = document.createElement('li');
                li.setAttribute('role', 'option');
                var main = document.createElement('span');
                main.className = 'vs-s-main';
                // bold the part the user typed (built with text nodes, so nothing is injected as HTML)
                var label = String(it.label), m = re ? re.exec(label) : null;
                if (m) {
                    main.appendChild(document.createTextNode(label.slice(0, m.index)));
                    var b = document.createElement('strong');
                    b.textContent = m[0];
                    main.appendChild(b);
                    main.appendChild(document.createTextNode(label.slice(m.index + m[0].length)));
                } else {
                    main.textContent = label;
                }
                li.appendChild(main);
                if (it.sub) {
                    var sub = document.createElement('small');
                    sub.className = 'vs-s-sub';
                    sub.textContent = it.sub;
                    li.appendChild(sub);
                }
                // mousedown (not click) so the input doesn't lose focus first
                li.addEventListener('mousedown', function (ev) { ev.preventDefault(); pick(i); });
                li.addEventListener('mousemove', function () { if (active !== i) { highlight(i); } });
                list.appendChild(li);
            });
            active = -1;
            list.classList.remove('d-none');
            input.setAttribute('aria-expanded', 'true');
        }

        function run() {
            var text = input.value.trim();
            if (text.length < minChars) { items = []; close(); return; }
            var mine = ++seq;
            Promise.resolve(opts.source(text)).then(function (res) {
                if (mine !== seq || document.activeElement !== input) { return; }   // stale answer
                items = res || [];
                render(text);
            }).catch(function () { items = []; close(); });
        }

        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(run, delay);
        });
        input.addEventListener('focus', function () { if (input.value.trim().length >= minChars) { run(); } });
        input.addEventListener('blur', function () { setTimeout(close, 120); });
        input.addEventListener('keydown', function (ev) {
            var open = !list.classList.contains('d-none');
            if (ev.key === 'ArrowDown') {
                if (!open) { run(); return; }
                ev.preventDefault(); highlight((active + 1) % items.length);
            } else if (ev.key === 'ArrowUp' && open) {
                ev.preventDefault(); highlight((active - 1 + items.length) % items.length);
            } else if (ev.key === 'Enter' && open && active >= 0) {
                ev.preventDefault(); pick(active);
            } else if (ev.key === 'Escape' && open) {
                ev.preventDefault(); close();
            }
        });

        return { close: close, refresh: run };
    }

    global.VSSuggest = { attach: attach };
})(window);
