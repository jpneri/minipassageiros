document.addEventListener('DOMContentLoaded', function () {
    var RESEND_COOLDOWN_SEC = 60;
    var FEEDBACK_VISIBLE_MS = 3500;

    var form = document.getElementById('recuperarForm');
    var formPanel = document.getElementById('recuperarFormPanel');
    var successPanel = document.getElementById('recuperarSuccessPanel');
    var alertEl = document.getElementById('recuperarAlert');
    var alertText = document.getElementById('recuperarAlertText');
    var submitBtn = document.getElementById('recuperarSubmit');
    var emailInput = document.getElementById('email');
    var resendBtn = document.getElementById('recuperarResendBtn');
    var resendHint = document.getElementById('recuperarResendHint');
    var resendCountdown = document.getElementById('recuperarResendCountdown');
    var resendFeedback = document.getElementById('recuperarResendFeedback');
    var successEmailEl = document.getElementById('recuperarSuccessEmail');
    var backHomeLink = document.querySelector('.auth-success-back .forgot-link');

    if (!form || !submitBtn) return;

    var savedEmail = '';
    var lastSentAt = 0;
    var cooldownTimer = null;
    var feedbackTimer = null;
    var feedbackFadeTimer = null;

    function hideAlert() {
        if (!alertEl) return;
        alertEl.hidden = true;
        if (alertText) alertText.textContent = '';
    }

    function showAlert(message) {
        if (!alertEl || !alertText) return;
        alertText.textContent = message;
        alertEl.hidden = false;
    }

    function formatCountdown(totalSec) {
        var m = Math.floor(totalSec / 60);
        var s = totalSec % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    function stopCooldownTimer() {
        if (cooldownTimer) {
            clearInterval(cooldownTimer);
            cooldownTimer = null;
        }
    }

    function hideResendFeedback() {
        if (feedbackTimer) {
            clearTimeout(feedbackTimer);
            feedbackTimer = null;
        }
        if (feedbackFadeTimer) {
            clearTimeout(feedbackFadeTimer);
            feedbackFadeTimer = null;
        }
        if (resendFeedback) {
            resendFeedback.hidden = true;
            resendFeedback.textContent = '';
            resendFeedback.classList.remove('is-error', 'is-hiding');
        }
    }

    function showResendFeedback(message, isError) {
        hideResendFeedback();
        if (!resendFeedback) return;

        resendFeedback.textContent = message;
        resendFeedback.classList.toggle('is-error', !!isError);
        resendFeedback.hidden = false;

        if (!isError) {
            feedbackTimer = setTimeout(function () {
                resendFeedback.classList.add('is-hiding');
                feedbackFadeTimer = setTimeout(hideResendFeedback, 300);
            }, FEEDBACK_VISIBLE_MS);
        }
    }

    function clearRecoveryState() {
        savedEmail = '';
        lastSentAt = 0;
        stopCooldownTimer();
        hideResendFeedback();
        sessionStorage.removeItem('mp_recovery_email');
        sessionStorage.removeItem('mp_recovery_sent_at');
    }

    function markRecoverySent(email) {
        savedEmail = email;
        lastSentAt = Date.now();
    }

    function startResendCooldown() {
        stopCooldownTimer();

        function tick() {
            if (!lastSentAt) {
                if (resendHint) resendHint.hidden = true;
                if (resendBtn) {
                    resendBtn.hidden = false;
                    resendBtn.disabled = false;
                }
                return;
            }

            var elapsed = Math.floor((Date.now() - lastSentAt) / 1000);
            var remaining = RESEND_COOLDOWN_SEC - elapsed;

            if (remaining > 0) {
                if (resendHint) resendHint.hidden = false;
                if (resendCountdown) resendCountdown.textContent = formatCountdown(remaining);
                if (resendBtn) {
                    resendBtn.hidden = true;
                    resendBtn.disabled = true;
                }
            } else {
                stopCooldownTimer();
                if (resendHint) resendHint.hidden = true;
                if (resendBtn) {
                    resendBtn.hidden = false;
                    resendBtn.disabled = false;
                }
            }
        }

        tick();
        cooldownTimer = setInterval(tick, 1000);
    }

    function showSuccessPanel(isResend) {
        if (formPanel) formPanel.hidden = true;
        if (successPanel) successPanel.hidden = false;

        if (successEmailEl) {
            successEmailEl.textContent = savedEmail;
        }

        if (isResend) {
            showResendFeedback('✓ Reenviámos o e-mail.', false);
        } else {
            hideResendFeedback();
        }

        startResendCooldown();
    }

    async function submitRecovery(email) {
        var response = await fetch('/recuperar-palavra-passe', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ email: email })
        });

        var data = await response.json();
        return !!(data && data.success);
    }

    clearRecoveryState();

    if (emailInput) {
        emailInput.addEventListener('input', function () {
            emailInput.classList.remove('error');
            hideAlert();
        });
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        hideAlert();

        var email = (emailInput && emailInput.value) ? emailInput.value.trim() : '';
        if (!email) {
            if (emailInput) emailInput.classList.add('error');
            showAlert('Indica o teu e-mail.');
            return;
        }

        var originalHtml = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span>A enviar…</span>';

        try {
            var ok = await submitRecovery(email);
            if (ok) {
                markRecoverySent(email);
                showSuccessPanel(false);
                return;
            }

            showAlert('Não foi possível enviar o link. Tenta novamente.');
        } catch (err) {
            showAlert('Erro de rede. Tenta novamente.');
        } finally {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalHtml;
        }
    });

    if (resendBtn) {
        resendBtn.addEventListener('click', async function () {
            if (!savedEmail) return;

            resendBtn.disabled = true;
            resendBtn.innerHTML = '<span>A reenviar…</span>';
            hideResendFeedback();

            try {
                var ok = await submitRecovery(savedEmail);
                if (ok) {
                    markRecoverySent(savedEmail);
                    showSuccessPanel(true);
                } else {
                    showResendFeedback('Não foi possível reenviar. Tenta novamente mais tarde.', true);
                    startResendCooldown();
                }
            } catch (err) {
                showResendFeedback('Erro de rede. Tenta novamente.', true);
                startResendCooldown();
            } finally {
                resendBtn.innerHTML = '<span>Reenviar e-mail</span>';
            }
        });
    }

    if (backHomeLink) {
        backHomeLink.addEventListener('click', function () {
            clearRecoveryState();
        });
    }
});
