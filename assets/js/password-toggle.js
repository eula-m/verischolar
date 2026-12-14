(function () {
    'use strict';
    function addPasswordToggle(input) {
        if (!input || input.dataset.passwordToggleReady === '1') return;
        input.dataset.passwordToggleReady = '1';

        var wrapper = document.createElement('div');
        wrapper.className = 'password-field-wrap';
        input.parentNode.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        // Preserve spacing previously applied directly to the input.
        ['mb-1', 'mb-2', 'mb-3', 'mb-4', 'mb-5'].forEach(function (cls) {
            if (input.classList.contains(cls)) {
                input.classList.remove(cls);
                wrapper.classList.add(cls);
            }
        });

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'password-toggle-btn';
        button.setAttribute('aria-label', 'Show password');
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute('title', 'Show password');
        button.innerHTML = '<i class="bi bi-eye" aria-hidden="true"></i>';
        // Inline positioning is intentional: it keeps the eye control inside the field
        // even if a cached or partially loaded stylesheet misses the component rules.
        button.style.position = 'absolute';
        button.style.right = '10px';
        button.style.top = '50%';
        button.style.transform = 'translateY(-50%)';
        button.style.zIndex = '5';
        button.style.width = '38px';
        button.style.height = '38px';
        button.style.display = 'grid';
        button.style.placeItems = 'center';
        button.style.border = '0';
        button.style.borderRadius = '9px';
        button.style.background = 'transparent';
        button.style.color = '#762126';
        button.style.padding = '0';
        button.style.fontSize = '1.1rem';
        button.style.cursor = 'pointer';
        button.style.lineHeight = '1';
        wrapper.style.position = 'relative';
        wrapper.style.display = 'block';
        wrapper.style.width = '100%';
        wrapper.appendChild(button);

        button.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.innerHTML = show
                ? '<i class="bi bi-eye-slash" aria-hidden="true"></i>'
                : '<i class="bi bi-eye" aria-hidden="true"></i>';
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            button.setAttribute('title', show ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
        });
    }

    function initPasswordToggles(root) {
        (root || document).querySelectorAll('input[type="password"]').forEach(addPasswordToggle);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { initPasswordToggles(document); });
    } else {
        initPasswordToggles(document);
    }
})();
