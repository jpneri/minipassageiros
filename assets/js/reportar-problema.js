/**
 * Reportar problema — modal flutuante com envio real via POST /api/v1/support/report
 */
(function () {
    'use strict';

    var selectedType = 'bug';

    var TYPE_LABELS = {
        bug: 'Bug',
        broken: 'Não funciona',
        suggestion: 'Sugestão',
        other: 'Outro'
    };

    function $(id) {
        return document.getElementById(id);
    }

    function readApiConfig() {
        var root = $('reportar-app-config') || $('configuracoes-app');
        var base = '';
        var token = '';
        if (root) {
            base = (root.getAttribute('data-api-base') || '').replace(/\/$/, '');
            token = root.getAttribute('data-token') || '';
        }
        if (!token) {
            try {
                token = localStorage.getItem('token') || localStorage.getItem('mini_passageiros_api_key') || '';
            } catch (e) {}
        }
        return { base: base, token: token };
    }

    function collapseContext() {
        var toggle = $('reportContextToggle');
        var body = $('reportContextBody');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
        }
        if (body) {
            body.classList.add('is-collapsed');
        }
    }

    function setReportType(type) {
        selectedType = type || 'bug';
        var typesWrap = $('reportTypes');
        if (!typesWrap) {
            return;
        }
        typesWrap.querySelectorAll('.mp-report-type').forEach(function (el) {
            el.classList.toggle('active', (el.getAttribute('data-type') || '') === selectedType);
        });
    }

    function setSubmitLoading(loading) {
        var btn = $('reportSubmitBtn');
        if (!btn) {
            return;
        }
        btn.disabled = !!loading;
        btn.setAttribute('aria-busy', loading ? 'true' : 'false');
        btn.textContent = loading ? 'A enviar…' : 'Enviar reporte';
    }

    function resetReportForm() {
        selectedType = 'bug';
        var form = $('reportForm');
        var formWrap = $('reportFormWrap');
        var successPanel = $('reportSuccessPanel');
        var errorEl = $('reportFormError');
        var typesWrap = $('reportTypes');

        if (form) {
            form.reset();
        }
        if (formWrap) {
            formWrap.classList.remove('is-hidden');
        }
        if (successPanel) {
            successPanel.classList.remove('is-visible');
        }
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.classList.remove('is-visible');
        }
        if (typesWrap) {
            setReportType('bug');
        }
        setSubmitLoading(false);
        collapseContext();
    }

    function updatePageContext() {
        var pageUrlEl = $('reportPageUrl');
        if (pageUrlEl) {
            pageUrlEl.textContent = window.location.href || document.referrer || window.location.pathname;
        }
    }

    function showError(msg) {
        var errorEl = $('reportFormError');
        if (!errorEl) {
            return;
        }
        errorEl.textContent = msg;
        errorEl.classList.add('is-visible');
    }

    function clearError() {
        var errorEl = $('reportFormError');
        if (!errorEl) {
            return;
        }
        errorEl.textContent = '';
        errorEl.classList.remove('is-visible');
    }

    function openModal(options) {
        options = options || {};
        var modalEl = $('modalReportarProblema');
        if (!modalEl || typeof bootstrap === 'undefined') {
            window.location.href = '/dash/configuracoes?reportar=1';
            return;
        }
        setReportType(options.type || 'bug');
        var assuntoEl = $('reportAssunto');
        if (assuntoEl) {
            assuntoEl.value = options.assunto != null ? String(options.assunto) : '';
        }
        updatePageContext();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    function bindTriggers() {
        document.querySelectorAll('[data-mp-report-open], a[href="#reportar-problema"]').forEach(function (el) {
            el.addEventListener('click', function (ev) {
                ev.preventDefault();
                openModal({
                    type: el.getAttribute('data-mp-report-type'),
                    assunto: el.getAttribute('data-mp-report-assunto')
                });
            });
        });
    }

    function maybeAutoOpen() {
        var params = new URLSearchParams(window.location.search);
        if (params.get('reportar') !== '1') {
            return;
        }
        params.delete('reportar');
        var qs = params.toString();
        var cleanUrl = window.location.pathname + (qs ? '?' + qs : '') + window.location.hash;
        window.history.replaceState({}, '', cleanUrl);
        openModal();
    }

    function submitReport(assunto, descricao) {
        var cfg = readApiConfig();
        if (!cfg.base || !cfg.token) {
            showError('Sessão inválida. Recarrega a página ou inicia sessão novamente.');
            return Promise.resolve(false);
        }

        setSubmitLoading(true);

        return fetch(cfg.base + '/api/v1/support/report', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': 'Bearer ' + cfg.token
            },
            body: JSON.stringify({
                tipo: selectedType,
                assunto: assunto,
                descricao: descricao,
                pagina_url: window.location.href || window.location.pathname
            })
        })
            .then(function (response) {
                return response.json().catch(function () {
                    return {};
                }).then(function (data) {
                    return { response: response, data: data };
                });
            })
            .then(function (result) {
                setSubmitLoading(false);
                var response = result.response;
                var data = result.data || {};

                if (!response.ok || !data.success) {
                    var msg = data.message || 'Não foi possível enviar o reporte. Tenta novamente.';
                    showError(msg);
                    return false;
                }

                var referencia = data.referencia || 'MP-000000';
                var tipoLabel = TYPE_LABELS[data.tipo || selectedType] || data.tipo || selectedType;
                var successRef = $('reportSuccessRef');
                var formWrap = $('reportFormWrap');
                var successPanel = $('reportSuccessPanel');

                if (successRef) {
                    successRef.textContent = 'Referência: ' + referencia + ' · Tipo: ' + tipoLabel;
                }
                if (formWrap) {
                    formWrap.classList.add('is-hidden');
                }
                if (successPanel) {
                    successPanel.classList.add('is-visible');
                }
                return true;
            })
            .catch(function () {
                setSubmitLoading(false);
                showError('Erro de ligação. Verifica a tua internet e tenta novamente.');
                return false;
            });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = $('modalReportarProblema');
        var form = $('reportForm');
        var typesWrap = $('reportTypes');

        if (!modalEl) {
            return;
        }

        window.MpReportarProblema = {
            open: function (type, assunto) {
                openModal({ type: type, assunto: assunto });
            },
            reset: resetReportForm
        };

        if (typeof bootstrap !== 'undefined') {
            modalEl.addEventListener('show.bs.modal', updatePageContext);
            modalEl.addEventListener('hidden.bs.modal', resetReportForm);
        }

        if (typesWrap) {
            typesWrap.addEventListener('click', function (ev) {
                var btn = ev.target.closest('.mp-report-type');
                if (!btn) {
                    return;
                }
                selectedType = btn.getAttribute('data-type') || 'other';
                typesWrap.querySelectorAll('.mp-report-type').forEach(function (el) {
                    el.classList.toggle('active', el === btn);
                });
            });
        }

        var contextToggle = $('reportContextToggle');
        var contextBody = $('reportContextBody');
        if (contextToggle && contextBody) {
            contextToggle.addEventListener('click', function () {
                var expanded = contextToggle.getAttribute('aria-expanded') === 'true';
                contextToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                contextBody.classList.toggle('is-collapsed', expanded);
            });
        }

        if (form) {
            form.addEventListener('submit', function (ev) {
                ev.preventDefault();
                clearError();

                var assunto = ($('reportAssunto').value || '').trim();
                var descricao = ($('reportDescricao').value || '').trim();

                if (!assunto || !descricao) {
                    showError('Preenche o assunto e a descrição.');
                    return;
                }

                submitReport(assunto, descricao);
            });
        }

        bindTriggers();
        maybeAutoOpen();
    });
})();
