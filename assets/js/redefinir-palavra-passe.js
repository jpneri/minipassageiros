document.addEventListener('DOMContentLoaded', function () {
    var card = document.getElementById('redefinirCard');
    var form = document.getElementById('redefinirForm');
    var alertEl = document.getElementById('redefinirAlert');
    var alertText = document.getElementById('redefinirAlertText');
    var successEl = document.getElementById('redefinirSuccess');
    var submitBtn = document.getElementById('redefinirSubmit');
    var tokenInput = document.getElementById('resetToken');
    var inputNova = document.getElementById('nova-senha');
    var inputConf = document.getElementById('confirmar-senha');

    if (!form || !submitBtn || !inputNova || !inputConf || typeof MpSenhaStrength === 'undefined') {
        return;
    }

    function hideAlert() {
        if (alertEl) alertEl.hidden = true;
        if (alertText) alertText.textContent = '';
    }

    function showAlert(message) {
        if (!alertEl || !alertText) return;
        alertText.textContent = message;
        alertEl.hidden = false;
    }

    MpSenhaStrength.bindSenhaStrength({
        root: card,
        inputNova: inputNova,
        inputConf: inputConf,
        btnSalvar: submitBtn,
        strengthBar: document.getElementById('senha-strength-bar'),
        strengthLabel: document.getElementById('senha-strength-label'),
        strengthValue: document.getElementById('senha-strength-value'),
        matchText: document.getElementById('senha-match-text'),
        regraLen: document.getElementById('regra-len'),
        regraUpper: document.getElementById('regra-upper'),
        regraLower: document.getElementById('regra-lower'),
        regraNumber: document.getElementById('regra-number'),
        regraSymbol: document.getElementById('regra-symbol')
    });

    document.querySelectorAll('.eye-icon[data-target]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var targetId = btn.getAttribute('data-target');
            var input = targetId ? document.getElementById(targetId) : null;
            if (!input) return;
            var type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
        });
        btn.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                btn.click();
            }
        });
    });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        hideAlert();

        var token = tokenInput ? tokenInput.value.trim() : '';
        var nova = inputNova.value.trim();
        var conf = inputConf.value.trim();

        if (!MpSenhaStrength.isSenhaValida(nova)) {
            showAlert(MpSenhaStrength.validationMessage());
            return;
        }
        if (nova !== conf) {
            showAlert('A confirmação não coincide com a nova palavra-passe.');
            return;
        }

        var originalHtml = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span>A guardar…</span>';

        try {
            var response = await fetch('/redefinir-palavra-passe', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    token: token,
                    senha: nova,
                    confirmar_senha: conf
                })
            });

            var data = await response.json();

            if (data && data.success) {
                if (successEl) successEl.hidden = false;
                form.hidden = true;
                var redirectUrl = (data && data.redirect_url) ? data.redirect_url : '/';
                setTimeout(function () {
                    if (window.mpNavigate) window.mpNavigate(redirectUrl);
                    else window.location.replace(redirectUrl);
                }, 1500);
                return;
            }

            showAlert((data && data.message) ? data.message : 'Não foi possível atualizar a palavra-passe.');
        } catch (err) {
            showAlert('Erro de rede. Tenta novamente.');
        } finally {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalHtml;
        }
    });
});
