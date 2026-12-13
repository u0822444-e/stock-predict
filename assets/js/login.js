(function () {
    'use strict';

    var form   = document.getElementById('loginForm');
    var pass   = document.getElementById('password');
    var toggle = document.getElementById('togglePass');

    // Show / hide password
    toggle.addEventListener('click', function () {
        var show = pass.type === 'password';
        pass.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(show));
        toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        toggle.querySelector('.eye-on').classList.toggle('d-none', show);
        toggle.querySelector('.eye-off').classList.toggle('d-none', !show);
        pass.focus();
    });

    // Client-side check + prevent double submit
    form.addEventListener('submit', function (e) {
        var ok = true;
        ['username', 'password'].forEach(function (id) {
            var el = document.getElementById(id);
            var empty = el.value.trim() === '';
            el.classList.toggle('is-invalid', empty);
            if (empty) ok = false;
        });

        if (!ok) {
            e.preventDefault();
            form.querySelector('.is-invalid').focus();
            return;
        }

        var btn = form.querySelector('button[type="submit"]');
        btn.disabled = true;
        btn.textContent = 'Signing in…';
    });

    // Clear the error state as the user types
    form.addEventListener('input', function (e) {
        e.target.classList.remove('is-invalid');
    });
})();
