/**
 * Configurações: preferências (PATCH) e alteração de senha (PUT).
 */
(function () {
    'use strict';

    var root = document.getElementById('configuracoes-app');
    if (!root) {
        return;
    }

    const CONFIG_SKEL_MIN_MS = 320;
    const CONFIG_SKEL_FADE_MS = 480;
    const configSkelStart = (typeof performance !== 'undefined' && performance.now) ? performance.now() : 0;

    function prefersReducedMotion() {
        try {
            return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        } catch (e) {
            return false;
        }
    }

    function ocultarSkeletonConfiguracoesComTransicao() {
        const skel = document.getElementById('configuracoes-page-skeleton');
        if (!skel || skel.hidden) {
            return;
        }

        function finalizar() {
            skel.hidden = true;
            skel.setAttribute('aria-hidden', 'true');
            skel.removeAttribute('aria-busy');
            skel.classList.remove('configuracoes-page-skel--exiting');
        }

        if (prefersReducedMotion()) {
            finalizar();
            return;
        }

        let done = false;
        function once() {
            if (done) return;
            done = true;
            finalizar();
        }

        requestAnimationFrame(function () {
            skel.classList.add('configuracoes-page-skel--exiting');
        });

        skel.addEventListener('transitionend', function onEnd(ev) {
            if (ev.target !== skel || ev.propertyName !== 'opacity') {
                return;
            }
            skel.removeEventListener('transitionend', onEnd);
            once();
        });

        window.setTimeout(once, CONFIG_SKEL_FADE_MS);
    }

    function agendarOcultacaoSkeletonConfiguracoes() {
        const wait = Math.max(
            0,
            CONFIG_SKEL_MIN_MS - ((typeof performance !== 'undefined' && performance.now) ? (performance.now() - configSkelStart) : 0)
        );
        window.setTimeout(ocultarSkeletonConfiguracoesComTransicao, wait);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', agendarOcultacaoSkeletonConfiguracoes, { once: true });
    } else {
        agendarOcultacaoSkeletonConfiguracoes();
    }

    var base = (root.getAttribute('data-api-base') || '').replace(/\/$/, '');
    var token = root.getAttribute('data-token') || '';

    var saveTimer = null;

    function checked(id) {
        var el = document.getElementById(id);
        if (!el) {
            return false;
        }
        return !!el.checked;
    }

    function profPlataforma() {
        var el = document.getElementById('prof-plataforma');
        if (!el || el.disabled) {
            return false;
        }
        return !!el.checked;
    }

    function collectPrefs() {
        var modoBtn = document.querySelector('.accessibility-btn[data-acc-group="modo"].active');
        var tamBtn = document.querySelector('.accessibility-btn[data-acc-group="tamanho"].active');

        return {
            preferencias: {
                notificacoes: {
                    mensagensProfessores: {
                        plataforma: profPlataforma(),
                        email: checked('prof-email')
                    },
                    atividadesPlataforma: {
                        plataforma: checked('ativ-plataforma'),
                        email: checked('ativ-email')
                    },
                    resultadosAtividades: {
                        plataforma: checked('result-plataforma'),
                        email: checked('result-email')
                    },
                    novidadesPlataforma: {
                        plataforma: checked('novid-plataforma'),
                        email: checked('novid-email')
                    }
                },
                acessibilidade: {
                    modoVisualizacao: modoBtn
                        ? modoBtn.getAttribute('data-acc-value')
                        : 'Claro',
                    tamanhoTexto: tamBtn
                        ? tamBtn.getAttribute('data-acc-value')
                        : 'Médio'
                }
            }
        };
    }

    function doSave() {
        if (!base || !token) {
            return;
        }
        var body = collectPrefs();
        fetch(base + '/api/v1/auth/me/preferencias', {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                Authorization: 'Bearer ' + token
            },
            body: JSON.stringify(body)
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { res: res, data: data };
                });
            })
            .then(function (pair) {
                var data = pair.data;
                if (!pair.res.ok) {
                    return;
                }
                if (
                    data &&
                    data.success &&
                    data.data &&
                    data.data.preferencias &&
                    data.data.preferencias.acessibilidade &&
                    window.MiniPassageirosA11y &&
                    typeof window.MiniPassageirosA11y.applyAccessibility === 'function'
                ) {
                    window.MiniPassageirosA11y.applyAccessibility(
                        data.data.preferencias.acessibilidade,
                        { clearPending: true }
                    );
                } else if (
                    window.MiniPassageirosA11y &&
                    typeof window.MiniPassageirosA11y.clearPreferencePending === 'function'
                ) {
                    window.MiniPassageirosA11y.clearPreferencePending();
                }
            })
            .catch(function () {});
    }

    /** Notificações: debounce para evitar rajadas de PATCH. */
    function scheduleSave() {
        if (!base || !token) {
            return;
        }
        if (saveTimer) {
            clearTimeout(saveTimer);
        }
        saveTimer = setTimeout(function () {
            saveTimer = null;
            doSave();
        }, 350);
    }

    /** Acessibilidade: grava de imediato (UI já foi aplicada de forma optimista). */
    function saveImmediately() {
        if (!base || !token) {
            return;
        }
        if (saveTimer) {
            clearTimeout(saveTimer);
            saveTimer = null;
        }
        doSave();
    }

    document.querySelectorAll('.accessibility-btn[data-acc-group]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var g = btn.getAttribute('data-acc-group');
            if (!g) {
                return;
            }
            document.querySelectorAll('.accessibility-btn[data-acc-group="' + g + '"]').forEach(function (b) {
                b.classList.remove('active');
            });
            btn.classList.add('active');
            var prefs = collectPrefs();
            if (
                window.MiniPassageirosA11y &&
                typeof window.MiniPassageirosA11y.applyAccessibility === 'function'
            ) {
                window.MiniPassageirosA11y.applyAccessibility(prefs.preferencias.acessibilidade, {
                    setPending: true
                });
            }
            saveImmediately();
        });
    });

    if (base && token) {
        [
            'prof-email',
            'ativ-plataforma',
            'ativ-email',
            'result-plataforma',
            'result-email',
            'novid-plataforma',
            'novid-email'
        ].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) {
                el.addEventListener('change', scheduleSave);
            }
        });

        var profPlatEl = document.getElementById('prof-plataforma');
        if (profPlatEl && !profPlatEl.disabled) {
            profPlatEl.addEventListener('change', scheduleSave);
        }
    }

    /* ——— Desativar conta ——— */
    var FRASE_DESATIVAR_CONTA = 'DESATIVAR A MINHA CONTA';
    var btnExcluirConta = document.querySelector('.btn-excluir-conta');
    var modalExcluirEl = document.getElementById('modalExcluirConta');
    var btnConfirmarExcluirConta = document.getElementById('btn-confirmar-excluir-conta');
    var excluirFeedbackEl = document.getElementById('excluir-conta-feedback');
    var excluirSenhaEl = document.getElementById('excluir-conta-senha');
    var excluirFraseEl = document.getElementById('excluir-conta-frase');
    var excluirFraseBlocoEl = document.getElementById('excluir-frase-bloco');
    var excluirFraseReferenciaEl = document.getElementById('excluir-frase-referencia');
    var excluirFraseDicaEl = document.getElementById('excluir-frase-dica');
    var textoOriginalExcluirFraseDica = excluirFraseDicaEl
        ? excluirFraseDicaEl.textContent.trim()
        : '';
    var avisoColarFraseTimer = null;
    var excluirSenhaVerifyMsgEl = document.getElementById('excluir-senha-verify-msg');
    var textoOriginalBtnDesativar = btnConfirmarExcluirConta ? btnConfirmarExcluirConta.textContent : '';
    var senhaVerificadaParaDesativar = false;
    var snapshotSenhaVerificada = '';
    var verifyDebounceTimer = null;
    var verifyAbortController = null;

    function resetExcluirFeedback() {
        if (!excluirFeedbackEl) {
            return;
        }
        excluirFeedbackEl.classList.add('d-none');
        excluirFeedbackEl.classList.remove('alert-success', 'alert-danger');
        excluirFeedbackEl.textContent = '';
    }

    function showExcluirFeedback(isSuccess, text) {
        if (!excluirFeedbackEl) {
            return;
        }
        excluirFeedbackEl.classList.remove('d-none', 'alert-success', 'alert-danger');
        excluirFeedbackEl.classList.add(isSuccess ? 'alert-success' : 'alert-danger');
        excluirFeedbackEl.textContent = text;
    }

    function setExcluirSenhaVerifyMsg(texto, tipo) {
        if (!excluirSenhaVerifyMsgEl) {
            return;
        }
        excluirSenhaVerifyMsgEl.textContent = texto || '';
        excluirSenhaVerifyMsgEl.classList.toggle('d-none', !texto);
        excluirSenhaVerifyMsgEl.classList.remove('text-danger', 'text-muted');
        if (tipo === 'erro') {
            excluirSenhaVerifyMsgEl.classList.add('text-danger');
        } else if (tipo === 'info') {
            excluirSenhaVerifyMsgEl.classList.add('text-muted');
        }
    }

    function esconderBlocoFraseDesativar() {
        senhaVerificadaParaDesativar = false;
        snapshotSenhaVerificada = '';
        if (excluirFraseBlocoEl) {
            excluirFraseBlocoEl.classList.add('d-none');
            excluirFraseBlocoEl.setAttribute('hidden', 'hidden');
            excluirFraseBlocoEl.setAttribute('aria-hidden', 'true');
        }
        if (excluirFraseEl) {
            excluirFraseEl.value = '';
        }
    }

    function restaurarExcluirFraseDica() {
        if (avisoColarFraseTimer) {
            clearTimeout(avisoColarFraseTimer);
            avisoColarFraseTimer = null;
        }
        if (excluirFraseDicaEl && textoOriginalExcluirFraseDica) {
            excluirFraseDicaEl.textContent = textoOriginalExcluirFraseDica;
            excluirFraseDicaEl.classList.remove('excluir-frase-dica--aviso');
        }
    }

    function avisoColarFraseBloqueado() {
        if (!excluirFraseDicaEl) {
            return;
        }
        excluirFraseDicaEl.textContent = 'Não é permitido colar ou largar texto aqui — escreve manualmente.';
        excluirFraseDicaEl.classList.add('excluir-frase-dica--aviso');
        if (avisoColarFraseTimer) {
            clearTimeout(avisoColarFraseTimer);
        }
        avisoColarFraseTimer = setTimeout(function () {
            avisoColarFraseTimer = null;
            restaurarExcluirFraseDica();
        }, 4000);
    }

    function mostrarBlocoFraseDesativar() {
        if (!excluirFraseBlocoEl) {
            return;
        }
        restaurarExcluirFraseDica();
        excluirFraseBlocoEl.classList.remove('d-none');
        excluirFraseBlocoEl.removeAttribute('hidden');
        excluirFraseBlocoEl.setAttribute('aria-hidden', 'false');
        if (excluirFraseEl) {
            excluirFraseEl.focus();
        }
    }

    function limparFormDesativarConta() {
        if (verifyAbortController) {
            try {
                verifyAbortController.abort();
            } catch (e) {}
            verifyAbortController = null;
        }
        if (verifyDebounceTimer) {
            clearTimeout(verifyDebounceTimer);
            verifyDebounceTimer = null;
        }
        if (excluirSenhaEl) {
            excluirSenhaEl.value = '';
        }
        if (excluirFraseEl) {
            excluirFraseEl.value = '';
        }
        esconderBlocoFraseDesativar();
        restaurarExcluirFraseDica();
        setExcluirSenhaVerifyMsg('', '');
    }

    function atualizarEstadoExcluirConta() {
        if (!btnConfirmarExcluirConta) {
            return;
        }
        var fraseOk =
            !!(excluirFraseEl && excluirFraseEl.value.trim().toUpperCase() === FRASE_DESATIVAR_CONTA);
        btnConfirmarExcluirConta.disabled = !(senhaVerificadaParaDesativar && fraseOk);
    }

    function agendarVerificarSenhaDesativar() {
        if (verifyDebounceTimer) {
            clearTimeout(verifyDebounceTimer);
            verifyDebounceTimer = null;
        }
        if (verifyAbortController) {
            try {
                verifyAbortController.abort();
            } catch (e) {}
            verifyAbortController = null;
        }

        var pwd = excluirSenhaEl ? excluirSenhaEl.value : '';
        if (!pwd.trim()) {
            esconderBlocoFraseDesativar();
            setExcluirSenhaVerifyMsg('', '');
            atualizarEstadoExcluirConta();
            return;
        }

        if (pwd !== snapshotSenhaVerificada) {
            senhaVerificadaParaDesativar = false;
            esconderBlocoFraseDesativar();
        }

        verifyDebounceTimer = setTimeout(function () {
            verifyDebounceTimer = null;
            var p = excluirSenhaEl ? excluirSenhaEl.value.trim() : '';
            if (!p) {
                setExcluirSenhaVerifyMsg('', '');
                atualizarEstadoExcluirConta();
                return;
            }

            if (senhaVerificadaParaDesativar && p === snapshotSenhaVerificada) {
                atualizarEstadoExcluirConta();
                return;
            }

            verifyAbortController = new AbortController();
            var signal = verifyAbortController.signal;
            setExcluirSenhaVerifyMsg('A verificar\u2026', 'info');

            fetch(base + '/api/v1/auth/me/verify-password', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    Authorization: 'Bearer ' + token
                },
                body: JSON.stringify({ password: p }),
                signal: signal
            })
                .then(function (res) {
                    return res.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        return { res: res, data: data };
                    });
                })
                .then(function (pair) {
                    if (signal.aborted) {
                        return;
                    }
                    verifyAbortController = null;
                    if (pair.res.ok && pair.data && pair.data.success) {
                        snapshotSenhaVerificada = p;
                        senhaVerificadaParaDesativar = true;
                        setExcluirSenhaVerifyMsg('', '');
                        mostrarBlocoFraseDesativar();
                    } else {
                        senhaVerificadaParaDesativar = false;
                        snapshotSenhaVerificada = '';
                        esconderBlocoFraseDesativar();
                        var em =
                            (pair.data && pair.data.message) ||
                            (pair.data && pair.data.error && pair.data.error.message) ||
                            'Palavra-passe incorreta.';
                        setExcluirSenhaVerifyMsg(em, 'erro');
                    }
                    atualizarEstadoExcluirConta();
                })
                .catch(function (err) {
                    if (signal.aborted || (err && err.name === 'AbortError')) {
                        return;
                    }
                    verifyAbortController = null;
                    senhaVerificadaParaDesativar = false;
                    snapshotSenhaVerificada = '';
                    esconderBlocoFraseDesativar();
                    setExcluirSenhaVerifyMsg('Erro de rede. Tenta novamente.', 'erro');
                    atualizarEstadoExcluirConta();
                });
        }, 480);
    }

    if (btnExcluirConta && modalExcluirEl && btnConfirmarExcluirConta && base && token && typeof bootstrap !== 'undefined') {
        var modalExcluir = bootstrap.Modal.getOrCreateInstance(modalExcluirEl);

        modalExcluirEl.addEventListener('shown.bs.modal', function () {
            resetExcluirFeedback();
            limparFormDesativarConta();
            atualizarEstadoExcluirConta();
            if (excluirSenhaEl) {
                excluirSenhaEl.focus();
            }
        });

        modalExcluirEl.addEventListener('hidden.bs.modal', function () {
            if (verifyAbortController) {
                try {
                    verifyAbortController.abort();
                } catch (e) {}
                verifyAbortController = null;
            }
            if (verifyDebounceTimer) {
                clearTimeout(verifyDebounceTimer);
                verifyDebounceTimer = null;
            }
            resetExcluirFeedback();
            limparFormDesativarConta();
            atualizarEstadoExcluirConta();
            btnExcluirConta.disabled = false;
            if (btnConfirmarExcluirConta) {
                btnConfirmarExcluirConta.textContent = textoOriginalBtnDesativar;
            }
        });

        if (excluirSenhaEl) {
            excluirSenhaEl.addEventListener('input', function () {
                var atual = excluirSenhaEl.value;
                if (senhaVerificadaParaDesativar && atual !== snapshotSenhaVerificada) {
                    senhaVerificadaParaDesativar = false;
                    snapshotSenhaVerificada = '';
                    esconderBlocoFraseDesativar();
                    setExcluirSenhaVerifyMsg('', '');
                }
                agendarVerificarSenhaDesativar();
                atualizarEstadoExcluirConta();
            });
        }
        if (excluirFraseReferenciaEl) {
            ['copy', 'cut'].forEach(function (ev) {
                excluirFraseReferenciaEl.addEventListener(ev, function (e) {
                    e.preventDefault();
                });
            });
        }
        if (excluirFraseEl) {
            excluirFraseEl.addEventListener('beforeinput', function (e) {
                if (e.inputType === 'insertFromPaste' || e.inputType === 'insertFromDrop') {
                    e.preventDefault();
                    avisoColarFraseBloqueado();
                }
            });
            excluirFraseEl.addEventListener('paste', function (e) {
                e.preventDefault();
                avisoColarFraseBloqueado();
            });
            excluirFraseEl.addEventListener('drop', function (e) {
                e.preventDefault();
                avisoColarFraseBloqueado();
            });
            excluirFraseEl.addEventListener('dragover', function (e) {
                e.preventDefault();
            });
            excluirFraseEl.addEventListener('input', function () {
                var el = excluirFraseEl;
                var start = el.selectionStart;
                var end = el.selectionEnd;
                el.value = el.value.toUpperCase();
                if (start !== null && end !== null) {
                    el.setSelectionRange(start, end);
                }
                atualizarEstadoExcluirConta();
            });
        }

        btnExcluirConta.addEventListener('click', function () {
            modalExcluir.show();
        });

        btnConfirmarExcluirConta.addEventListener('click', function () {
            var pwd = excluirSenhaEl ? excluirSenhaEl.value.trim() : '';
            var frase = excluirFraseEl ? excluirFraseEl.value.trim().toUpperCase() : '';
            if (!pwd.trim() || frase !== FRASE_DESATIVAR_CONTA) {
                atualizarEstadoExcluirConta();
                return;
            }

            var desativacaoConcluida = false;
            btnExcluirConta.disabled = true;
            btnConfirmarExcluirConta.disabled = true;
            resetExcluirFeedback();
            btnConfirmarExcluirConta.textContent = 'A desativar\u2026';

            fetch(base + '/api/v1/auth/me', {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    Authorization: 'Bearer ' + token
                },
                body: JSON.stringify({
                    password: pwd,
                    confirmacao: frase
                })
            })
                .then(function (res) {
                    return res.json().catch(function () {
                        return {};
                    }).then(function (data) {
                        return { res: res, data: data };
                    });
                })
                .then(function (pair) {
                    if (pair.res.ok && pair.data && pair.data.success) {
                        desativacaoConcluida = true;
                        showExcluirFeedback(true, pair.data.message || 'Conta desativada com sucesso.');
                        setTimeout(function () {
                            try {
                                localStorage.removeItem('mini_passageiros_api_key');
                                localStorage.removeItem('token');
                                sessionStorage.removeItem('mini_passageiros_api_key');
                                sessionStorage.removeItem('token');
                            } catch (e) {}
                            window.location.href = '/logout';
                        }, 700);
                        return;
                    }

                    var msg =
                        (pair.data && pair.data.message) ||
                        (pair.data && pair.data.error && pair.data.error.message) ||
                        'Não foi possível desativar a conta.';
                    showExcluirFeedback(false, msg);
                })
                .catch(function () {
                    showExcluirFeedback(false, 'Erro de rede ao desativar a conta. Tenta novamente.');
                })
                .then(function () {
                    if (desativacaoConcluida) {
                        return;
                    }
                    btnConfirmarExcluirConta.textContent = textoOriginalBtnDesativar;
                    btnConfirmarExcluirConta.disabled = false;
                    btnExcluirConta.disabled = false;
                    atualizarEstadoExcluirConta();
                });
        });
    }

    /* ——— Alterar senha ——— */
    var modalEl = document.getElementById('modalAlterarSenha');
    var feedbackEl = document.getElementById('alterar-senha-feedback');
    var inputNova = document.getElementById('nova-senha');
    var inputConf = document.getElementById('confirmar-senha');
    var btnSalvar = document.getElementById('btn-salvar-nova-senha');
    var strengthBar = document.getElementById('senha-strength-bar');
    var strengthLabel = document.getElementById('senha-strength-label');
    var strengthValue = document.getElementById('senha-strength-value');
    var matchText = document.getElementById('senha-match-text');
    var regraLen = document.getElementById('regra-len');
    var regraUpper = document.getElementById('regra-upper');
    var regraLower = document.getElementById('regra-lower');
    var regraNumber = document.getElementById('regra-number');
    var regraSymbol = document.getElementById('regra-symbol');

    function resetFeedback() {
        if (!feedbackEl) {
            return;
        }
        feedbackEl.classList.add('d-none');
        feedbackEl.classList.remove('alert-success', 'alert-danger');
        feedbackEl.textContent = '';
    }

    function showFeedback(isSuccess, text) {
        if (!feedbackEl) {
            return;
        }
        feedbackEl.classList.remove('d-none', 'alert-success', 'alert-danger');
        feedbackEl.classList.add(isSuccess ? 'alert-success' : 'alert-danger');
        feedbackEl.textContent = text;
    }

    function limparCamposSenha() {
        if (inputNova) {
            inputNova.value = '';
        }
        if (inputConf) {
            inputConf.value = '';
        }
    }

    var atualizarSegurancaSenha = function () { return false; };
    if (typeof MpSenhaStrength !== 'undefined' && inputNova && inputConf) {
        atualizarSegurancaSenha = MpSenhaStrength.bindSenhaStrength({
            root: modalEl,
            inputNova: inputNova,
            inputConf: inputConf,
            btnSalvar: btnSalvar,
            strengthBar: strengthBar,
            strengthLabel: strengthLabel,
            strengthValue: strengthValue,
            matchText: matchText,
            regraLen: regraLen,
            regraUpper: regraUpper,
            regraLower: regraLower,
            regraNumber: regraNumber,
            regraSymbol: regraSymbol
        });
    }

    if (modalEl) {
        modalEl.querySelectorAll('.eye-icon[data-target]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-target');
                var input = targetId ? document.getElementById(targetId) : null;
                if (!input) {
                    return;
                }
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
    }

    if (modalEl && inputNova && inputConf && btnSalvar && base && token && typeof bootstrap !== 'undefined') {
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);

        modalEl.addEventListener('hidden.bs.modal', function () {
            resetFeedback();
            limparCamposSenha();
            atualizarSegurancaSenha();
        });

        modalEl.addEventListener('shown.bs.modal', function () {
            resetFeedback();
            limparCamposSenha();
            atualizarSegurancaSenha();
            inputNova.focus();
        });

        btnSalvar.addEventListener('click', function () {
            resetFeedback();
            var nova = (inputNova.value || '').trim();
            var conf = (inputConf.value || '').trim();

            if (typeof MpSenhaStrength !== 'undefined' && !MpSenhaStrength.isSenhaValida(nova)) {
                showFeedback(false, MpSenhaStrength.validationMessage());
                atualizarSegurancaSenha();
                return;
            }
            if (nova !== conf) {
                showFeedback(false, 'A confirmação não coincide com a nova palavra-passe.');
                atualizarSegurancaSenha();
                return;
            }

            btnSalvar.disabled = true;

            fetch(base + '/api/v1/auth/me', {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    Authorization: 'Bearer ' + token
                },
                body: JSON.stringify({ senha: nova })
            })
                .then(function (res) {
                    return res.json().then(function (data) {
                        return { res: res, data: data };
                    });
                })
                .then(function (_ref) {
                    var res = _ref.res;
                    var data = _ref.data;
                    if (res.ok && data && data.success) {
                        showFeedback(true, data.message || 'Palavra-passe atualizada com sucesso.');
                        limparCamposSenha();
                        setTimeout(function () {
                            modal.hide();
                        }, 1200);
                    } else {
                        var msg =
                            (data && data.message) ||
                            (data && data.error && data.error.message) ||
                            'Não foi possível atualizar a palavra-passe.';
                        showFeedback(false, msg);
                    }
                })
                .catch(function () {
                    showFeedback(false, 'Erro de rede. Tente novamente.');
                })
                .then(function () {
                    btnSalvar.disabled = false;
                });
        });
    }

    // Copiar código único (Meu ID de Professor / Aluno / Tutor)
    (function initCopiarCodigoUnico() {
        var btn = document.getElementById('btn-copiar-codigo-unico');
        var input = document.getElementById('conta-codigo-unico');
        if (!btn || !input) {
            return;
        }

        var labelEl = btn.querySelector('.btn-copiar-codigo__label');
        var resetTimer = null;

        function copyToClipboard(text) {
            if (navigator && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                return navigator.clipboard.writeText(text);
            }
            return new Promise(function (resolve, reject) {
                try {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'absolute';
                    ta.style.left = '-9999px';
                    document.body.appendChild(ta);
                    ta.select();
                    var ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    if (ok) resolve();
                    else reject(new Error('execCommand failed'));
                } catch (e) {
                    reject(e);
                }
            });
        }

        function showCopiedState() {
            btn.classList.add('is-copied');
            if (labelEl) {
                labelEl.textContent = 'Copiado!';
            }
            btn.setAttribute('aria-label', 'Código copiado');
            if (resetTimer) {
                clearTimeout(resetTimer);
            }
            resetTimer = setTimeout(function () {
                btn.classList.remove('is-copied');
                if (labelEl) {
                    labelEl.textContent = 'Copiar';
                }
                btn.setAttribute('aria-label', 'Copiar código');
            }, 2000);
        }

        btn.addEventListener('click', function () {
            var codigo = (input.value || '').trim();
            if (!codigo) {
                return;
            }
            copyToClipboard(codigo)
                .then(showCopiedState)
                .catch(function () {
                    if (labelEl) {
                        labelEl.textContent = 'Erro';
                    }
                    btn.setAttribute('aria-label', 'Não foi possível copiar');
                    if (resetTimer) {
                        clearTimeout(resetTimer);
                    }
                    resetTimer = setTimeout(function () {
                        if (labelEl) {
                            labelEl.textContent = 'Copiar';
                        }
                        btn.setAttribute('aria-label', 'Copiar código');
                    }, 2000);
                });
        });
    })();

    // -------------------------------------------------------------------------
    // Removido em Jun 2026: handler de "Aluno — alterar Ano letivo + Currículo
    // adaptado". O DOM correspondente (`.profile-field-group--ano-letivo`,
    // `#aluno-ano-letivo`, `#aluno-curriculo-adaptado`, `#aluno-ano-letivo-actions`,
    // `#btn-salvar-ano-letivo`, `#btn-cancelar-ano-letivo`, `#aluno-ano-letivo-feedback`)
    // foi retirado do template `configuracoes/index.html.twig` — a edição do
    // ano letivo do perfil-criança faz-se em `/perfis → Editar perfil`. A rota
    // PUT /api/v1/auth/me com `ano_letivo_id` / `curriculo_adaptado` continua
    // funcional do lado do back-end (ProgressaoAnoService) para alunos
    // legados que ainda precisem dela noutro fluxo.
    // -------------------------------------------------------------------------
})();
