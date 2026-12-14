/* VeriScholar - student log in / sign up helpers
 *  1. Live countdown for the e-mail verification code (and the Resend cooldown)
 *  2. After "Create Account" is completed, the log-in form is filled in automatically
 */
(function () {
    'use strict';

    var KEY = 'vs_signup_prefill';
    var MAX_AGE_MS = 30 * 60 * 1000;   // forget the saved details after 30 minutes
    var $ = function (id) { return document.getElementById(id); };

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    /* ---------------- 1. Verification code countdown ---------------- */
    function initOtpCountdown() {
        var timer = $('otpTimer');
        if (!timer) { return; }

        var valueEl = $('otpTimerValue'), textEl = $('otpTimerText');
        var verifyBtn = $('otpVerifyBtn'), codeInput = $('otp');
        var left = parseInt(timer.dataset.seconds, 10) || 0;

        var resendBtn = $('otpResendBtn');
        var cooldown = resendBtn ? (parseInt(resendBtn.dataset.cooldown, 10) || 0) : 0;
        var resendLabel = resendBtn ? resendBtn.textContent : '';

        function render() {
            if (left > 0) {
                valueEl.textContent = pad(Math.floor(left / 60)) + ':' + pad(left % 60);
                timer.classList.toggle('otp-timer-low', left <= 60);
            } else {
                timer.classList.remove('otp-timer-low');
                timer.classList.add('otp-timer-expired');
                textEl.innerHTML = '<strong>Code expired.</strong> Click “Resend Code” to get a new one.';
                if (verifyBtn) { verifyBtn.disabled = true; }
                if (codeInput) { codeInput.disabled = true; }
            }
            if (resendBtn) {
                if (cooldown > 0) {
                    resendBtn.disabled = true;
                    resendBtn.textContent = resendLabel + ' (' + cooldown + 's)';
                } else {
                    resendBtn.disabled = false;
                    resendBtn.textContent = resendLabel;
                }
            }
        }

        render();
        var iv = setInterval(function () {
            if (left > 0) { left--; }
            if (cooldown > 0) { cooldown--; }
            render();
            if (left === 0 && cooldown === 0) { clearInterval(iv); }
        }, 1000);
    }

    /* ---------------- 2. Auto-fill the log-in form after sign up ---------------- */
    function initSignupRemember() {
        var form = $('signupForm');
        if (!form) { return; }
        form.addEventListener('submit', function () {
            var no = $('email'), pw = $('password');
            if (!no || !pw || !no.value || !pw.value) { return; }
            try {
                // sessionStorage lives only in this browser tab and is wiped when the tab closes
                sessionStorage.setItem(KEY, JSON.stringify({ no: no.value.trim(), pw: pw.value, t: Date.now() }));
            } catch (e) { /* storage blocked: the server still pre-fills the email */ }
        });
    }

    function initLoginPrefill() {
        var form = $('loginForm');
        if (!form) { return; }
        var raw = null;
        try { raw = sessionStorage.getItem(KEY); } catch (e) { return; }
        if (!raw) { return; }

        var data = null;
        try { data = JSON.parse(raw); } catch (e) { /* ignore */ }

        // Only use it right after an account was created; otherwise just discard it.
        var justCreated = form.dataset.prefill === '1';
        if (justCreated && data && Date.now() - data.t < MAX_AGE_MS) {
            var no = $('l_email'), pw = $('l_password');
            if (no && !no.value) { no.value = data.no; }
            if (pw) { pw.value = data.pw; pw.focus(); }
        }
        // The log-in page never needs to keep the password around
        try { sessionStorage.removeItem(KEY); } catch (e) { /* ignore */ }
    }

    document.addEventListener('DOMContentLoaded', function () {
        initOtpCountdown();
        initSignupRemember();
        initLoginPrefill();
    });
})();
