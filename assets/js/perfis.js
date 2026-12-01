/**
 * Tela "Quem vai embarcar hoje?" — seleção e criação de perfis-criança.
 *
 * Modos:
 *  - USE_API = false (Fase A): dados mock; criar/ativar fazem console.log + redirect.
 *  - USE_API = true  (Fase B): chama /api/v1/perfis-crianca, /municipios, /escolas.
 *
 * Esta variável é controlada pela presença de `data-token` na .perfis-page (vazio = Fase A).
 */
(function () {
    'use strict';

    var pageEl = document.getElementById('perfisPage');
    var token = (pageEl && pageEl.dataset.token) ? pageEl.dataset.token : '';
    var USE_API = !!token;

    if (token) {
        try {
            localStorage.setItem('mini_passageiros_api_key', token);
            localStorage.setItem('token', token);
        } catch (e) {}
    }

    var gridEl = document.getElementById('perfisGrid');
    var modalEl = document.getElementById('modalNovoPerfil');
    var formEl = document.getElementById('formNovoPerfil');

    /**
     * ID do perfil que está a ser editado no modal. null = modo "criar".
     * Determina se `submitNovoPerfil` faz POST ou PUT, e o texto do título/botão.
     */
    var editandoPerfilId = null;

    /** Instância Flatpickr do campo "Data de Nascimento" no modal. */
    var dataNascPicker = null;

    /**
     * Conjunto de IDs de perfis selecionados em modo gestão (Set para dedupe O(1)).
     * Limpo ao sair do modo gestão.
     */
    var perfisSelecionados = new Set();

    /** Cache da última lista renderizada — usado por "Selecionar todos". */
    var perfisAtuais = [];

    /* =================================================================
       1) MOCK DATA (Fase A)
       ================================================================= */
    var MOCK_PERFIS = [
        { id: 1, nome: 'Mateus', idade: 8,  ciclo_escolar: '1_ciclo', avatar: 'boy_1',  ultimo_login_em: 'Hoje, 10:24' },
        { id: 2, nome: 'Sofia',  idade: 11, ciclo_escolar: '2_ciclo', avatar: 'girl_1', ultimo_login_em: 'Ontem, 16:30' },
        { id: 3, nome: 'Tomás',  idade: 9,  ciclo_escolar: '1_ciclo', avatar: 'boy_2',  ultimo_login_em: 'Hoje, 09:12' },
        { id: 4, nome: 'Inês',   idade: 12, ciclo_escolar: '2_ciclo', avatar: 'girl_2', ultimo_login_em: 'Há 3 dias' }
    ];

    /** Slugs de avatar suportados (mantidos em sincronia com o backend e o modal). */
    var AVATARES_VALIDOS = ['boy_1', 'boy_2', 'girl_1', 'girl_2'];
    var AVATAR_FALLBACK = 'boy_1';

    function avatarSrc(slug) {
        var s = (AVATARES_VALIDOS.indexOf(slug) !== -1) ? slug : AVATAR_FALLBACK;
        return '/assets/img/auth/avatar_' + s + '.png';
    }

    var MOCK_MUNICIPIOS = [
        { id: 1, nome: 'Lisboa' },
        { id: 2, nome: 'Almada' },
        { id: 3, nome: 'Cascais' },
        { id: 4, nome: 'Sintra' },
        { id: 5, nome: 'Oeiras' }
    ];

    var MOCK_ESCOLAS_BY_MUNI = {
        1: [{ id: 11, nome: 'Escola Básica do Lumiar' }, { id: 12, nome: 'Escola Secundária Marquês de Pombal' }],
        2: [{ id: 21, nome: 'Escola Básica do Pragal' }],
        3: [{ id: 31, nome: 'Escola Básica de Carcavelos' }],
        4: [{ id: 41, nome: 'Escola Básica de Queluz' }],
        5: [{ id: 51, nome: 'Escola Básica de Algés' }]
    };

    /* =================================================================
       2) Helpers
       ================================================================= */
    function authHeaders() {
        var headers = { 'Content-Type': 'application/json' };
        if (token) headers['Authorization'] = 'Bearer ' + token;
        return headers;
    }

    function apiGet(path) {
        return fetch(path, { headers: authHeaders() }).then(function (r) { return r.json(); });
    }
    function apiPost(path, body) {
        return fetch(path, { method: 'POST', headers: authHeaders(), body: JSON.stringify(body || {}) })
            .then(function (r) { return r.json(); });
    }
    function apiPut(path, body) {
        return fetch(path, { method: 'PUT', headers: authHeaders(), body: JSON.stringify(body || {}) })
            .then(function (r) { return r.json(); });
    }
    function apiDelete(path) {
        return fetch(path, { method: 'DELETE', headers: authHeaders() })
            .then(function (r) { return r.json(); });
    }

    function cicloLabel(c) {
        if (c === '1_ciclo') return '1º Ciclo';
        if (c === '2_ciclo') return '2º Ciclo';
        if (c === 'ambos')   return 'Ambos';
        return '';
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function calcularIdade(dataNascimento) {
        if (!dataNascimento) return null;
        var birth = new Date(dataNascimento);
        if (isNaN(birth.getTime())) return null;
        var today = new Date();
        var idade = today.getFullYear() - birth.getFullYear();
        var m = today.getMonth() - birth.getMonth();
        if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) idade--;
        return idade;
    }

    function getMaxDataNasc() {
        var d = new Date();
        d.setFullYear(d.getFullYear() - 1);
        return d;
    }

    /** Mês inicial ao abrir sem data — ~8 anos atrás (idade típica de criança). */
    function getDefaultViewDataNasc() {
        var view = new Date();
        view.setFullYear(view.getFullYear() - 8);
        var max = getMaxDataNasc();
        return view > max ? max : view;
    }

    function jumpToDefaultViewDataNasc(instance) {
        if (!instance || instance.selectedDates.length) return;
        instance.jumpToDate(getDefaultViewDataNasc(), false);
    }

    function getMinYearDataNasc() {
        return new Date().getFullYear() - 18;
    }

    function getMaxYearDataNasc() {
        return getMaxDataNasc().getFullYear();
    }

    function closeDataNascYearPanel(instance) {
        if (!instance || !instance._mpYearPanel) return;
        instance._mpYearPanel.hidden = true;
        if (instance._mpYearBtn) {
            instance._mpYearBtn.setAttribute('aria-expanded', 'false');
            instance._mpYearBtn.classList.remove('is-open');
        }
    }

    function syncDataNascYearPicker(instance) {
        if (!instance) return;
        var y = instance.currentYear;
        if (instance._mpYearBtn) {
            var label = instance._mpYearBtn.querySelector('.mp-perfil-datepicker__year-btn-label');
            if (label) label.textContent = String(y);
        }
        if (instance._mpYearGrid) {
            instance._mpYearGrid.querySelectorAll('.mp-perfil-datepicker__year-option').forEach(function (btn) {
                var selected = parseInt(btn.dataset.year, 10) === y;
                btn.classList.toggle('is-selected', selected);
                btn.setAttribute('aria-selected', selected ? 'true' : 'false');
            });
        }
    }

    /** Chip + grelha de anos (sem <select> nativo). */
    function setupDataNascYearPicker(instance) {
        if (!instance || !instance.calendarContainer) return;
        var currentMonthEl = instance.calendarContainer.querySelector('.flatpickr-current-month');
        var monthsEl = instance.calendarContainer.querySelector('.flatpickr-months');
        if (!currentMonthEl || !monthsEl || currentMonthEl.querySelector('.mp-perfil-datepicker__year-btn')) return;

        var minY = getMinYearDataNasc();
        var maxY = getMaxYearDataNasc();

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'mp-perfil-datepicker__year-btn';
        btn.setAttribute('aria-label', 'Escolher ano');
        btn.setAttribute('aria-expanded', 'false');
        btn.innerHTML = ''
            + '<span class="mp-perfil-datepicker__year-btn-label">' + instance.currentYear + '</span>'
            + '<span class="mp-perfil-datepicker__year-chevron" aria-hidden="true"></span>';

        var panel = document.createElement('div');
        panel.className = 'mp-perfil-datepicker__year-panel';
        panel.hidden = true;
        panel.setAttribute('role', 'listbox');
        panel.setAttribute('aria-label', 'Anos disponíveis');

        var grid = document.createElement('div');
        grid.className = 'mp-perfil-datepicker__year-grid';

        for (var year = maxY; year >= minY; year--) {
            (function (y) {
                var ybtn = document.createElement('button');
                ybtn.type = 'button';
                ybtn.className = 'mp-perfil-datepicker__year-option';
                ybtn.dataset.year = String(y);
                ybtn.textContent = String(y);
                ybtn.setAttribute('role', 'option');
                ybtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    instance.changeYear(y);
                    syncDataNascYearPicker(instance);
                    closeDataNascYearPanel(instance);
                });
                grid.appendChild(ybtn);
            })(year);
        }

        panel.appendChild(grid);
        monthsEl.insertAdjacentElement('afterend', panel);

        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (instance._mpYearPanel && !instance._mpYearPanel.hidden) {
                closeDataNascYearPanel(instance);
                return;
            }
            syncDataNascYearPicker(instance);
            panel.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            btn.classList.add('is-open');
            var selected = grid.querySelector('.mp-perfil-datepicker__year-option.is-selected');
            if (selected && typeof selected.scrollIntoView === 'function') {
                selected.scrollIntoView({ block: 'nearest' });
            }
        });

        currentMonthEl.appendChild(btn);
        instance._mpYearBtn = btn;
        instance._mpYearPanel = panel;
        instance._mpYearGrid = grid;

        if (!instance._mpYearOutsideBound) {
            instance._mpYearOutsideBound = true;
            document.addEventListener('mousedown', function (e) {
                if (!instance._mpYearPanel || instance._mpYearPanel.hidden) return;
                if (!instance.calendarContainer || !instance.isOpen) return;
                var target = e.target;
                if (instance._mpYearPanel.contains(target)) return;
                if (instance._mpYearBtn && instance._mpYearBtn.contains(target)) return;
                closeDataNascYearPanel(instance);
            });
        }
    }

    function getCicloGrid() {
        return formEl ? formEl.querySelector('[data-required-group="ciclo"]') : null;
    }

    function getCicloValue() {
        var el = document.getElementById('novoPerfilCiclo');
        return el ? el.value : '';
    }

    function setCicloValue(val) {
        var hidden = document.getElementById('novoPerfilCiclo');
        if (hidden) hidden.value = val || '';
        if (!formEl) return;
        formEl.querySelectorAll('.ciclo-option').forEach(function (b) {
            var isSel = !!(val && b.dataset.ciclo === val);
            b.classList.toggle('is-selected', isSel);
            b.setAttribute('aria-checked', isSel ? 'true' : 'false');
        });
    }

    function setCicloLocked(locked, title) {
        var grid = getCicloGrid();
        if (grid) {
            grid.classList.toggle('is-locked', !!locked);
            if (title) grid.setAttribute('title', title);
            else grid.removeAttribute('title');
        }
        if (!formEl) return;
        formEl.querySelectorAll('.ciclo-option').forEach(function (b) {
            b.disabled = !!locked && !b.classList.contains('is-selected');
        });
    }

    function getDataNascValue() {
        var dataEl = document.getElementById('novoPerfilDataNasc');
        return dataEl ? dataEl.value : '';
    }

    function getDataNascVisibleInput() {
        return (dataNascPicker && dataNascPicker.altInput)
            ? dataNascPicker.altInput
            : document.getElementById('novoPerfilDataNasc');
    }

    function syncDataNascHasValue(dateStr) {
        var val = (dateStr != null) ? dateStr : getDataNascValue();
        var visible = getDataNascVisibleInput();
        if (visible) visible.classList.toggle('has-value', !!val);
    }

    function clearDataNascError() {
        setFieldError(getDataNascVisibleInput(), false);
        setInlineErrorMessage('data_nascimento', '');
    }

    function addPerfilDatepickerFooter(fp) {
        var cal = fp.calendarContainer;
        if (!cal || cal.querySelector('.mp-datepicker-footer')) return;

        var footer = document.createElement('div');
        footer.className = 'mp-datepicker-footer';
        footer.setAttribute('role', 'toolbar');
        footer.setAttribute('aria-label', 'Ações do calendário');

        var clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'mp-datepicker-footer__btn mp-datepicker-footer__btn--clear';
        clearBtn.textContent = 'Limpar';
        clearBtn.addEventListener('click', function (e) {
            e.preventDefault();
            fp.clear();
            syncDataNascHasValue('');
            clearDataNascError();
        });

        footer.appendChild(clearBtn);
        cal.appendChild(footer);
    }

    function initDataNascPicker() {
        var dataEl = document.getElementById('novoPerfilDataNasc');
        if (!dataEl || typeof flatpickr === 'undefined') return;

        var ptLocale = (flatpickr.l10ns && flatpickr.l10ns.pt) ? flatpickr.l10ns.pt : {};
        var locale = Object.assign({}, ptLocale, {
            weekdays: Object.assign({}, ptLocale.weekdays || {}, {
                shorthand: ['D', 'S', 'T', 'Q', 'Q', 'S', 'S']
            })
        });

        dataNascPicker = flatpickr(dataEl, {
            locale: locale,
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd/m/Y',
            altInputClass: 'form-input form-input--with-leading form-input--date',
            allowInput: false,
            maxDate: getMaxDataNasc(),
            disableMobile: true,
            monthSelectorType: 'static',
            appendTo: document.body,
            onChange: function (selectedDates, dateStr) {
                syncDataNascHasValue(dateStr);
                clearDataNascError();
            },
            onOpen: function (selectedDates, dateStr, instance) {
                jumpToDefaultViewDataNasc(instance);
                syncDataNascYearPicker(instance);
            },
            onClose: function (selectedDates, dateStr, instance) {
                closeDataNascYearPanel(instance);
            },
            onMonthChange: function (selectedDates, dateStr, instance) {
                syncDataNascYearPicker(instance);
            },
            onYearChange: function (selectedDates, dateStr, instance) {
                syncDataNascYearPicker(instance);
            },
            onReady: function (selectedDates, dateStr, instance) {
                if (instance.calendarContainer) {
                    instance.calendarContainer.classList.add('mp-perfil-datepicker');
                }
                addPerfilDatepickerFooter(instance);
                setupDataNascYearPicker(instance);
                if (instance.altInput) {
                    instance.altInput.setAttribute('aria-label', 'Data de Nascimento');
                    instance.altInput.setAttribute('autocomplete', 'off');
                    instance.altInput.setAttribute('readonly', 'readonly');
                }
                jumpToDefaultViewDataNasc(instance);
                syncDataNascYearPicker(instance);
                syncDataNascHasValue(dateStr);
            }
        });
    }

    /**
     * Formata o "último login" em texto humano: "Agora mesmo", "Há X minutos",
     * "Hoje, HH:MM", "Ontem, HH:MM", "Há X dias" ou "DD/MM/YYYY".
     *
     * Aceita tanto o formato MySQL ("YYYY-MM-DD HH:MM:SS") como ISO 8601.
     * Strings que já não sejam timestamps (ex. mocks "Há 3 dias") são devolvidas
     * tal-qual — assim o JS funciona com mocks e API real sem mudanças extra.
     */
    function formatarUltimoLogin(value) {
        if (!value) return '';
        var s = String(value);

        // Se não cheira a timestamp (não tem dígitos / "-" / ":"), assume já formatado.
        if (!/^\d{4}-\d{2}-\d{2}/.test(s) && !/^\d{4}-\d{2}-\d{2}T/.test(s)) {
            return s;
        }

        var d = new Date(s.indexOf('T') === -1 ? s.replace(' ', 'T') : s);
        if (isNaN(d.getTime())) return s;

        var now = new Date();
        var diffMs = now.getTime() - d.getTime();
        if (diffMs < 0) diffMs = 0;

        var diffMin = Math.floor(diffMs / 60000);
        if (diffMin < 1) return 'Agora mesmo';
        if (diffMin < 60) return 'Há ' + diffMin + (diffMin === 1 ? ' minuto' : ' minutos');

        var pad = function (n) { return n < 10 ? '0' + n : String(n); };
        var hh = pad(d.getHours());
        var mm = pad(d.getMinutes());

        var hoje  = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
        var ontem = hoje - 86400000;
        var dDate = new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();

        if (dDate === hoje)  return 'Hoje, '  + hh + ':' + mm;
        if (dDate === ontem) return 'Ontem, ' + hh + ':' + mm;

        var diffDias = Math.floor((hoje - dDate) / 86400000);
        if (diffDias > 0 && diffDias < 7) return 'Há ' + diffDias + ' dias';

        return pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '/' + d.getFullYear();
    }

    /* =================================================================
       3) Listagem
       ================================================================= */
    function loadPerfis() {
        if (!gridEl) return;
        renderSkeleton(4);

        if (!USE_API) {
            renderPerfis(MOCK_PERFIS);
            return;
        }

        apiGet('/api/v1/perfis-crianca')
            .then(function (resp) {
                // Token expirado / 401: auth-fetch.js já redireciona para /logout.
                // Aqui apenas evitamos pintar lista vazia silenciosamente em outros erros.
                if (resp && resp.error) {
                    console.error('Erro da API ao listar perfis:', resp.message);
                    gridEl.innerHTML = '<div class="perfis-grid__loading">'
                        + escapeHtml(resp.message || 'Não foi possível carregar os perfis.')
                        + '</div>';
                    // Sem perfis carregados → garante que "Gerir Conta" fica disabled.
                    perfisAtuais = [];
                    atualizarEstadoBotaoGerirConta();
                    return;
                }
                var list = (resp && resp.data && Array.isArray(resp.data.perfis)) ? resp.data.perfis : [];
                renderPerfis(list);
            })
            .catch(function (err) {
                console.error('Erro ao carregar perfis:', err);
                gridEl.innerHTML = '<div class="perfis-grid__loading">Não foi possível carregar os perfis.</div>';
                // Erro de rede → desactiva "Gerir Conta" (não há nada para gerir).
                perfisAtuais = [];
                atualizarEstadoBotaoGerirConta();
            });
    }

    /**
     * Sincroniza o estado do botão "Gerir Conta" com a lista corrente:
     * habilita quando há ≥1 perfil; desabilita (+ tooltip) quando lista vazia.
     *
     * Chamada em cada `renderPerfisInner` (sucesso) e nos paths de erro de
     * `loadPerfis`. Por defeito, o HTML já entrega o botão disabled (ver
     * comentário no template), portanto o primeiro update só "liberta" o
     * botão se realmente houver perfis — não há flash entre estados.
     *
     * Se o user estiver em modo gestão e a lista ficar vazia (ex.: removeu
     * o último), também saímos do modo gestão para que o "Concluído" não
     * fique pendurado sem perfis para acompanhar.
     */
    /**
     * Sincroniza o `<h1>` do header consoante o estado da página:
     *   - lista vazia  → "Bem-vindo!"  (a frase canónica "Quem vai embarcar
     *     hoje?" pressupõe haver perfis para escolher; sem nenhum soa mal).
     *   - com perfis   → "Quem vai embarcar hoje?"
     *
     * Em modo gestão (`setModoGerir(true)`) o título é forçado para "Gerir
     * perfis" e esta função só volta a correr quando o modo é desligado.
     */
    function atualizarTituloHeader(vazio) {
        if (!pageEl || pageEl.dataset.mode === 'gerir') return;
        var titulo = document.getElementById('perfisTitulo');
        if (!titulo) return;
        titulo.textContent = vazio ? 'Bem-vindo!' : 'Quem vai embarcar hoje?';
    }

    function atualizarEstadoBotaoGerirConta() {
        var btn = document.getElementById('btnGerirConta');
        if (!btn) return;
        var temPerfis = Array.isArray(perfisAtuais) && perfisAtuais.length > 0;
        if (temPerfis) {
            btn.disabled = false;
            btn.removeAttribute('aria-disabled');
            btn.removeAttribute('title');
        } else {
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
            btn.setAttribute('title', 'Sem perfis para gerir. Crie um perfil primeiro.');
            // Se ficou sem perfis durante a gestão, sai do modo (evita estado
            // "preso" com botão Concluído visível e nada para concluir).
            if (pageEl && pageEl.dataset.mode === 'gerir') {
                setModoGerir(false);
            }
        }
    }

    /**
     * Injecta N cards "skeleton" no grid enquanto a API responde.
     * Cada skeleton espelha a estrutura do .perfil-card real (avatar, badge,
     * linhas de nome/idade/último login) com shimmer amarelo a passar.
     */
    function renderSkeleton(n) {
        if (!gridEl) return;
        gridEl.innerHTML = '';
        for (var i = 0; i < n; i++) {
            var sk = document.createElement('div');
            sk.className = 'perfil-card-skeleton';
            sk.setAttribute('aria-hidden', 'true');
            sk.innerHTML = ''
                + '<div class="perfil-card-skeleton__avatar">'
                +   '<div class="perfil-card-skeleton__badge"></div>'
                + '</div>'
                + '<div class="perfil-card-skeleton__line perfil-card-skeleton__line--nome"></div>'
                + '<div class="perfil-card-skeleton__line perfil-card-skeleton__line--idade"></div>'
                + '<div class="perfil-card-skeleton__line perfil-card-skeleton__line--last"></div>';
            gridEl.appendChild(sk);
        }
        // Centraliza/esconde setas com base no overflow (igual ao render real).
        bindCarousel();
    }

    /**
     * Cross-fade entre skeleton e cards reais.
     * Se há skeletons no grid, faz fade-out (0.22s), só depois substitui.
     * Os cards reais entram com animação CSS `perfil-card-fade-in`.
     */
    function renderPerfis(list) {
        if (!gridEl) return;
        var skeletons = gridEl.querySelectorAll('.perfil-card-skeleton');
        if (skeletons.length > 0) {
            gridEl.classList.add('is-fading-out');
            // Aguarda a transição terminar antes de remover o conteúdo.
            setTimeout(function () {
                gridEl.classList.remove('is-fading-out');
                renderPerfisInner(list);
            }, 220);
        } else {
            renderPerfisInner(list);
        }
    }

    function renderPerfisInner(list) {
        if (!gridEl) return;
        gridEl.innerHTML = '';
        perfisAtuais = Array.isArray(list) ? list.slice() : [];

        // Fase 2 — S2.T4: estado vazio. Quando o tutor ainda não tem perfis
        // (tipicamente recém-registado), mostramos um card de "boas-vindas"
        // visualmente alinhado com a estética da plataforma (SVG ilustrado,
        // não emoji), lado a lado com o card "+ Criar Perfil" que mantém
        // o papel de CTA.
        //
        // - `.perfis-grid` ganha modificador `.is-empty` para o CSS centrar
        //   os dois cards (em vez de os espalhar pelas extremidades).
        // - Header altera o título para algo neutro neste estado — "Quem vai
        //   embarcar hoje?" não faz sentido sem perfis.
        if (perfisAtuais.length === 0) {
            gridEl.classList.add('is-empty');
            atualizarTituloHeader(true);

            var emptyEl = document.createElement('div');
            emptyEl.className = 'perfis-empty';
            emptyEl.setAttribute('role', 'status');
            // Composição com os MESMOS avatares PNG profissionais usados nos
            // perfis-criança reais (avatar_boy_1, avatar_girl_2, avatar_boy_2).
            // Garante coerência visual com o resto da plataforma — quando o
            // tutor criar um perfil, vai escolher um destes mesmos avatares,
            // o que reforça o convite. O CSS aplica rotações alternadas e
            // sobreposição para dar dinamismo.
            emptyEl.innerHTML = ''
                + '<div class="perfis-empty__avatares" aria-hidden="true">'
                +   '<img src="/assets/img/auth/avatar_boy_1.png"  alt="" loading="lazy" decoding="async">'
                +   '<img src="/assets/img/auth/avatar_girl_2.png" alt="" loading="lazy" decoding="async">'
                +   '<img src="/assets/img/auth/avatar_boy_2.png"  alt="" loading="lazy" decoding="async">'
                + '</div>'
                + '<h2 class="perfis-empty__title">Vamos criar o primeiro perfil</h2>'
                + '<p class="perfis-empty__text">'
                + 'Cada criança terá o seu próprio espaço, com avatar, tema e progresso.'
                + '</p>'
                + '<button type="button" class="perfis-empty__cta" data-action="abrir-criar-perfil">'
                +   '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
                +     '<path d="M12 5V19M5 12H19" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"/>'
                +   '</svg>'
                +   '<span>Criar Perfil</span>'
                + '</button>';
            // Liga o click ao mesmo handler do card "+ Criar Perfil" pequeno
            // (que existe mas está escondido por CSS no estado vazio).
            var ctaEl = emptyEl.querySelector('[data-action="abrir-criar-perfil"]');
            if (ctaEl) {
                ctaEl.addEventListener('click', function () { openModalCriarPerfil(); });
            }
            gridEl.appendChild(emptyEl);
        } else {
            gridEl.classList.remove('is-empty');
            atualizarTituloHeader(false);
        }

        // SVGs do modo gestão (Heroicons outline) — extraídos para legibilidade.
        var checkSvg = '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
            + '<path d="M5 12l5 5L20 7" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>'
            + '</svg>';
        var lapisSvg = '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
            + '<path d="M16.862 4.487l1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L6.832 19.82a4.5 4.5 0 0 1-1.897 1.13l-2.685.8.8-2.685a4.5 4.5 0 0 1 1.13-1.897L16.862 4.487zM19.5 7.5l-3-3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>'
            + '</svg>';

        list.forEach(function (p) {
            var idade = (p.idade != null) ? p.idade : calcularIdade(p.data_nascimento);
            // <div> raiz com role="button" — evita <button> aninhados (inválidos em HTML).
            var card = document.createElement('div');
            card.className = 'perfil-card';
            card.setAttribute('role', 'button');
            card.setAttribute('tabindex', '0');
            var avatarSlug = (AVATARES_VALIDOS.indexOf(p.avatar) !== -1) ? p.avatar : AVATAR_FALLBACK;
            card.dataset.id = String(p.id);
            card.dataset.avatar = avatarSlug;
            card.setAttribute('aria-label', 'Ativar perfil ' + p.nome);
            // Badge de notificações não-lidas (S2.T1) — só mostra se >0.
            // Limita a "99+" para não rebentar o layout do círculo.
            var n = Number(p.notificacoes_nao_lidas || 0);
            var badgeHtml = '';
            if (n > 0) {
                var label = (n > 99) ? '99+' : String(n);
                var aria = n === 1
                    ? '1 notificação não lida'
                    : n + ' notificações não lidas';
                badgeHtml = '<span class="perfil-card__notif-badge" '
                    + 'role="status" aria-label="' + aria + '" '
                    + 'title="' + aria + '">' + escapeHtml(label) + '</span>';
            }
            card.innerHTML = ''
                + '<button type="button" class="perfil-card__checkbox" role="checkbox" aria-checked="false" data-action="toggle-select" aria-label="Selecionar perfil ' + escapeHtml(p.nome) + '">' + checkSvg + '</button>'
                + '<div class="perfil-card__avatar">'
                +   (p.ciclo_escolar ? '<span class="perfil-card__ciclo" data-ciclo="' + escapeHtml(p.ciclo_escolar) + '">' + escapeHtml(cicloLabel(p.ciclo_escolar)) + '</span>' : '')
                +   badgeHtml
                +   '<img src="' + avatarSrc(avatarSlug) + '" alt="">'
                +   '<button type="button" class="perfil-card__edit" data-action="edit" aria-label="Editar perfil ' + escapeHtml(p.nome) + '">' + lapisSvg + '</button>'
                + '</div>'
                + '<div class="perfil-card__nome">' + escapeHtml(p.nome) + '</div>'
                + (idade != null ? '<div class="perfil-card__idade">' + idade + ' anos</div>' : '')
                + (p.ultimo_login_em ? '<div class="perfil-card__last">'
                    + '<svg viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg"><circle cx="6" cy="6" r="5" stroke="#9CA3AF" stroke-width="1.2"/><path d="M6 3.5V6L7.6 7.2" stroke="#9CA3AF" stroke-width="1.2" stroke-linecap="round"/></svg>'
                    + escapeHtml(formatarUltimoLogin(p.ultimo_login_em)) + '</div>' : '');

            // Delegação de clicks no card:
            // - data-action="edit": abre modal de edição (lápis)
            // - data-action="toggle-select" ou click no body em modo gestão: toggle seleção
            // - click fora do modo gestão: ativar perfil
            card.addEventListener('click', function (e) {
                var actEl = e.target.closest('[data-action]');
                var act = actEl ? actEl.dataset.action : null;
                if (act === 'edit') { onPerfilEdit(p); return; }
                if (pageEl.dataset.mode === 'gerir') {
                    togglePerfilSelecionado(p.id);
                    return;
                }
                onPerfilClick(p.id);
            });
            // Acessibilidade: Enter/Espaço — fora do modo gestão activa; em modo gestão alterna seleção.
            card.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                e.preventDefault();
                if (pageEl.dataset.mode === 'gerir') togglePerfilSelecionado(p.id);
                else onPerfilClick(p.id);
            });
            // Reaplica visual de "selecionado" caso o user já tivesse este id no Set
            // (acontece quando a lista é re-renderizada após uma operação).
            if (perfisSelecionados.has(p.id)) {
                card.classList.add('is-selected');
                var cb = card.querySelector('.perfil-card__checkbox');
                if (cb) cb.setAttribute('aria-checked', 'true');
            }
            gridEl.appendChild(card);
        });

        // Card "+ Criar Perfil"
        var novoCard = document.createElement('button');
        novoCard.type = 'button';
        novoCard.className = 'perfil-card perfil-card--novo';
        novoCard.innerHTML = ''
            + '<div class="perfil-card__avatar">'
            +   '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">'
            +     '<path d="M12 5V19M5 12H19" stroke="black" stroke-width="2.5" stroke-linecap="round"/>'
            +   '</svg>'
            + '</div>'
            + '<div class="perfil-card__nome">Criar Perfil</div>';
        // Wrap evita que o MouseEvent vire o argumento `perfil` e accione modo edição.
        novoCard.addEventListener('click', function () { openModalCriarPerfil(); });
        gridEl.appendChild(novoCard);

        bindCarousel();
        // Re-sincroniza action bar (label/botões dependem de perfisAtuais.length)
        atualizarActionBar();
        // Habilita/desabilita "Gerir Conta" — fica disabled quando não há perfis.
        atualizarEstadoBotaoGerirConta();
    }

    /* =================================================================
       3b) Carrossel — setas, snap e estado dos bot\u00f5es
       ================================================================= */
    var carouselBound = false;
    function bindCarousel() {
        var carrosel = document.getElementById('perfisCarousel');
        if (!carrosel || !gridEl) return;
        var btnPrev = carrosel.querySelector('.perfis-carousel__nav--prev');
        var btnNext = carrosel.querySelector('.perfis-carousel__nav--next');
        if (!btnPrev || !btnNext) return;

        function step() {
            // Avança ~1 "página", deixando um card de peek para referência visual.
            return Math.max(gridEl.clientWidth - 220, 220);
        }
        function update() {
            var noOverflow = gridEl.scrollWidth <= gridEl.clientWidth + 4;
            // Centra os cards quando cabem todos; alinha à esquerda quando há scroll.
            gridEl.classList.toggle('is-centered', noOverflow);
            if (noOverflow) {
                btnPrev.hidden = true;
                btnNext.hidden = true;
                return;
            }
            btnPrev.hidden = false;
            btnNext.hidden = false;
            var atStart = gridEl.scrollLeft <= 4;
            var atEnd   = gridEl.scrollLeft + gridEl.clientWidth >= gridEl.scrollWidth - 4;
            btnPrev.disabled = atStart;
            btnNext.disabled = atEnd;
        }

        if (!carouselBound) {
            btnPrev.addEventListener('click', function () {
                gridEl.scrollBy({ left: -step(), behavior: 'smooth' });
            });
            btnNext.addEventListener('click', function () {
                gridEl.scrollBy({ left:  step(), behavior: 'smooth' });
            });
            gridEl.addEventListener('scroll', update, { passive: true });
            window.addEventListener('resize', update);
            // ResizeObserver reage a mudanças reais do layout (carregamento de imagens,
            // fontes, mudança de número de cards) — mais robusto do que só "resize" da janela.
            if (typeof ResizeObserver === 'function') {
                try { new ResizeObserver(update).observe(gridEl); } catch (e) { /* noop */ }
            }
            // Após `window.load`, todas as imagens/fontes já mediram → recalcula.
            window.addEventListener('load', update);
            carouselBound = true;
        }

        // Pequeno delay para garantir que o layout dos cards já foi medido.
        requestAnimationFrame(update);
    }

    /* =================================================================
       4) Ativar perfil (ao clicar num card)
       ================================================================= */
    function onPerfilClick(perfilId) {
        if (!USE_API) {
            console.log('[Mock] Ativar perfil', perfilId);
            window.location.replace('/dash/home');
            return;
        }

        // Chama a rota PHP intermediária (`POST /perfis/ativar/{id}`) em vez de
        // bater directamente em `/api/v1/perfis-crianca/{id}/ativar`. Isto é
        // crítico para o modelo "Tutor + perfis-criança": o backend PHP precisa
        // de actualizar `$_SESSION['user']` para a vista efectiva do aluno
        // (com backup do tutor em `$_SESSION['tutor']`). Se chamássemos a API
        // directamente, só o JWT em localStorage mudaria — a sessão PHP
        // continuaria a ser do tutor e todos os controllers/Twig renderizariam
        // dados do tutor.
        //
        // A rota PHP devolve o mesmo formato `{ token, perfil, preferencias }`
        // que o endpoint API, para manter compatibilidade com o resto deste
        // handler. `credentials: 'same-origin'` é o default mas explicito-o
        // para deixar claro que o cookie de sessão é essencial aqui.
        fetch('/perfis/ativar/' + encodeURIComponent(perfilId), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                _csrf: (document.body && document.body.dataset.csrf) ? document.body.dataset.csrf : ''
            })
        })
            .then(function (r) { return r.json(); })
            .then(function (resp) {
                if (!resp || !resp.success) {
                    var msg = (resp && resp.message) ? resp.message : 'Falha ao ativar perfil';
                    console.error('Falha ao ativar perfil:', resp);
                    showError(msg);
                    return;
                }
                var newToken = (resp.data && resp.data.token) ? resp.data.token : null;
                if (newToken) {
                    localStorage.setItem('mini_passageiros_api_key', newToken);
                    localStorage.setItem('token', newToken);
                }
                // Grava o cache de acessibilidade do perfil recém-activado na chave
                // namespaced `mp_a11y_v1:p<perfilId>` — assim, quando o /dash/home
                // carregar, o `mp-a11y-boot.js` encontra o tema/fonte antes do paint
                // e evita o "flash" do tema do perfil anterior. Esta página
                // (/auth/perfis) NÃO carrega `dash-a11y.js`, daí gravarmos
                // directamente em localStorage em vez de depender de
                // `window.MiniPassageirosA11y.applyAccessibility` (que não existe
                // neste contexto).
                var acc = resp.data && resp.data.preferencias && resp.data.preferencias.acessibilidade
                    ? resp.data.preferencias.acessibilidade : null;
                if (acc) {
                    try {
                        var modo = acc.modoVisualizacao || 'Claro';
                        var tam = acc.tamanhoTexto || 'Médio';
                        var eff = 'light';
                        if (modo === 'Escuro') eff = 'dark';
                        else if (modo === 'Auto') {
                            try {
                                eff = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
                            } catch (e) { eff = 'light'; }
                        }
                        var payload = {
                            modoVisualizacao: modo,
                            tamanhoTexto: tam,
                            effectiveTheme: eff,
                            updatedAt: Date.now()
                        };
                        var lsKey = 'mp_a11y_v1:p' + encodeURIComponent(perfilId);
                        localStorage.setItem(lsKey, JSON.stringify(payload));
                    } catch (e) { /* não bloqueia navegação */ }
                }
                if (window.mpNavigate) {
                    window.mpNavigate('/dash/home');
                } else {
                    window.location.replace('/dash/home');
                }
            })
            .catch(function (err) {
                console.error('Erro ao ativar perfil:', err);
                showError('Não foi possível ativar o perfil. Tente novamente.');
            });
    }

    /* =================================================================
       4b) Modo gestão — seleção múltipla + remoção em massa
       ================================================================= */
    /**
     * Alterna o modo "gerir" da página. Em modo gestão:
     *  - Mostra checkbox em cada card (substitui o X individual antigo)
     *  - Mostra lápis amarelo no canto do avatar para edição individual
     *  - Esconde o "+ Criar Perfil"
     *  - Troca o título por "Gerir perfis"
     *  - Mostra "Selecionar todos" e "Concluído" no header
     *  - Action bar aparece quando ≥1 perfil é selecionado
     * Ao sair, limpa a seleção.
     */
    function setModoGerir(on) {
        if (!pageEl) return;
        pageEl.dataset.mode = on ? 'gerir' : '';
        var titulo = document.getElementById('perfisTitulo');
        if (titulo) {
            // Em modo gestão, força "Gerir perfis". A sair, deixa que
            // `atualizarTituloHeader` decida com base no estado actual da
            // lista (vazio → "Bem-vindo!"; com perfis → texto canónico).
            if (on) {
                titulo.textContent = 'Gerir perfis';
            } else {
                atualizarTituloHeader(perfisAtuais.length === 0);
            }
        }
        var btnConcluir = document.getElementById('btnConcluirGerir');
        if (btnConcluir) btnConcluir.hidden = !on;
        if (!on) perfisSelecionados.clear();
        // Action bar sempre visível em modo gestão (label/botões variam consoante N)
        atualizarActionBar();
        // Re-sincroniza UI dos cards (para limpar .is-selected ao sair)
        if (!on && gridEl) {
            gridEl.querySelectorAll('.perfil-card.is-selected').forEach(function (card) {
                card.classList.remove('is-selected');
                var cb = card.querySelector('.perfil-card__checkbox');
                if (cb) cb.setAttribute('aria-checked', 'false');
            });
        }
    }

    /** Alterna a seleção de um perfil (toggle no Set + UI do card + action bar). */
    function togglePerfilSelecionado(id) {
        if (perfisSelecionados.has(id)) perfisSelecionados.delete(id);
        else perfisSelecionados.add(id);
        var card = gridEl ? gridEl.querySelector('.perfil-card[data-id="' + id + '"]') : null;
        if (card) {
            var sel = perfisSelecionados.has(id);
            card.classList.toggle('is-selected', sel);
            var cb = card.querySelector('.perfil-card__checkbox');
            if (cb) cb.setAttribute('aria-checked', sel ? 'true' : 'false');
        }
        atualizarActionBar();
    }

    /** Esvazia a seleção e re-sincroniza UI (cards + action bar). */
    function limparSelecao() {
        perfisSelecionados.clear();
        if (gridEl) {
            gridEl.querySelectorAll('.perfil-card.is-selected').forEach(function (card) {
                card.classList.remove('is-selected');
                var cb = card.querySelector('.perfil-card__checkbox');
                if (cb) cb.setAttribute('aria-checked', 'false');
            });
        }
        atualizarActionBar();
    }

    /** Marca todos os perfis atuais como selecionados. */
    function selecionarTodos() {
        perfisAtuais.forEach(function (p) { perfisSelecionados.add(p.id); });
        if (gridEl) {
            gridEl.querySelectorAll('.perfil-card').forEach(function (card) {
                if (!card.classList.contains('perfil-card--novo')) {
                    card.classList.add('is-selected');
                    var cb = card.querySelector('.perfil-card__checkbox');
                    if (cb) cb.setAttribute('aria-checked', 'true');
                }
            });
        }
        atualizarActionBar();
    }

    /**
     * Sincroniza a action bar com o estado atual:
     *  - Visível sempre que o modo gestão estiver ativo
     *  - Label, check icon e botões variam consoante N (selecionados) e total
     *    | N | Label                              | Sel. todos | Limpar         | Remover N |
     *    |---|------------------------------------|------------|----------------|-----------|
     *    | 0 | "Selecione perfis para remover"    | visível    | escondido      | escondido |
     *    | 1≤N<total | "N selecionado(s)"          | visível    | "Limpar"       | visível   |
     *    | N=total   | "N selecionado(s)"          | escondido  | "Limpar seleção"| visível  |
     */
    function atualizarActionBar() {
        var bar = document.getElementById('perfisActionBar');
        if (!bar) return;
        var modoGestao = pageEl && pageEl.dataset.mode === 'gerir';
        bar.hidden = !modoGestao;
        if (!modoGestao) {
            bar.classList.remove('has-selection');
            return;
        }

        var n = perfisSelecionados.size;
        var total = perfisAtuais.length;
        var todosSel = total > 0 && n === total;

        bar.classList.toggle('has-selection', n > 0);

        var label = document.getElementById('perfisActionBarLabel');
        if (label) {
            label.textContent = (n === 0)
                ? 'Selecione perfis para remover'
                : n + (n === 1 ? ' selecionado' : ' selecionados');
        }

        var btnSelTodos = document.getElementById('btnSelecionarTodos');
        var btnLimpar = document.getElementById('btnLimparSelecao');
        var btnRemover = document.getElementById('btnRemoverSelecionados');
        var btnRemoverCount = document.getElementById('perfisActionBarCountBtn');

        if (btnSelTodos) btnSelTodos.hidden = todosSel;
        if (btnLimpar) {
            btnLimpar.hidden = (n === 0);
            btnLimpar.textContent = todosSel ? 'Limpar seleção' : 'Limpar';
        }
        if (btnRemover) btnRemover.hidden = (n === 0);
        if (btnRemoverCount) btnRemoverCount.textContent = String(n);
    }

    /** Confirma e remove em massa todos os perfis selecionados (Promise.all de DELETE). */
    function removerSelecionados() {
        var ids = Array.from(perfisSelecionados);
        if (ids.length === 0) return;
        var msg = ids.length === 1
            ? 'Remover 1 perfil? Esta ação não pode ser desfeita.'
            : 'Remover ' + ids.length + ' perfis? Esta ação não pode ser desfeita.';

        // Fase 2 — S2.T4: aviso especial quando o tutor está a apagar o
        // último perfil. Sem perfis, o tutor não tem painel para entrar
        // (no modelo Tutor+filhos, tutor não navega na app — só recebe
        // emails) e perde também o acesso às notificações in-app. Mostra
        // mensagem reforçada para evitar surpresa.
        if (ids.length === perfisAtuais.length && perfisAtuais.length > 0) {
            msg = (perfisAtuais.length === 1)
                ? 'Vais remover o teu único perfil. Ficarás sem painéis ' +
                  'até criares um novo perfil-criança. Confirmas?'
                : 'Vais remover TODOS os perfis. Ficarás sem painéis até ' +
                  'criares um novo perfil-criança. Confirmas?';
        }

        var confirmar = function () {
            if (!USE_API) {
                MOCK_PERFIS = MOCK_PERFIS.filter(function (m) { return ids.indexOf(m.id) === -1; });
                limparSelecao();
                renderPerfis(MOCK_PERFIS);
                return;
            }
            var promises = ids.map(function (id) {
                return apiDelete('/api/v1/perfis-crianca/' + encodeURIComponent(id))
                    .then(function (resp) { return { id: id, ok: !!(resp && resp.success), msg: resp && resp.message }; })
                    .catch(function () { return { id: id, ok: false, msg: 'Erro de rede' }; });
            });
            Promise.all(promises).then(function (results) {
                var falhas = results.filter(function (r) { return !r.ok; });
                limparSelecao();
                loadPerfis();
                if (falhas.length > 0) {
                    var detalhe = falhas.length === results.length
                        ? 'Não foi possível remover nenhum dos perfis selecionados.'
                        : 'Removidos ' + (results.length - falhas.length) + ' de ' + results.length + ' perfis. ' + falhas.length + ' falhou(aram).';
                    showError(detalhe);
                }
            });
        };

        if (window.mpCaDialog && typeof window.mpCaDialog.confirm === 'function') {
            window.mpCaDialog.confirm(msg, {
                title: ids.length === 1 ? 'Remover perfil' : 'Remover perfis',
                confirmText: 'Remover',
                cancelText: 'Cancelar'
            }).then(function (ok) { if (ok) confirmar(); });
        } else if (window.confirm(msg)) {
            confirmar();
        }
    }

    /** Abre o modal pré-preenchido para editar um perfil existente (dispara PUT no submit). */
    function onPerfilEdit(p) {
        editandoPerfilId = p.id;
        openModalCriarPerfil(p);
    }

    /* =================================================================
       5) Modal — abrir/fechar e navegação entre passos
       ================================================================= */
    var currentStep = 1;

    /**
     * Abre o modal. Sem argumento → modo "criar" (form vazio).
     * Com `perfil` → modo "editar" (form pré-preenchido, submit dispara PUT).
     */
    function openModalCriarPerfil(perfil) {
        if (!modalEl) return;
        currentStep = 1;
        updateStepUI();
        resetForm();
        atualizarRotuloModal();
        modalEl.hidden = false;
        modalEl.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';

        var doneMunicipios;
        if (USE_API) doneMunicipios = loadMunicipios();
        else { loadMunicipios(MOCK_MUNICIPIOS); doneMunicipios = null; }

        if (perfil) {
            // Aguarda lista de municípios para conseguir selecionar o do perfil
            var preencher = function () { preencherFormComPerfil(perfil); };
            if (doneMunicipios && typeof doneMunicipios.then === 'function') {
                doneMunicipios.then(preencher);
            } else {
                preencher();
            }
        }
    }

    /**
     * Sincroniza os rótulos do modal (título e botão de submit) com o modo atual:
     * "criar" (editandoPerfilId === null) ou "editar".
     */
    function atualizarRotuloModal() {
        if (!modalEl) return;
        var modo = editandoPerfilId ? 'editar' : 'criar';
        modalEl.querySelectorAll('[data-modal-title]').forEach(function (el) {
            el.hidden = (el.dataset.modalTitle !== modo);
        });
        modalEl.querySelectorAll('[data-submit-label]').forEach(function (el) {
            el.hidden = (el.dataset.submitLabel !== modo);
        });
    }

    /** Pré-preenche os campos do formulário com os dados de um perfil existente. */
    function preencherFormComPerfil(p) {
        if (!formEl) return;
        var nomeEl = formEl.querySelector('#novoPerfilNome');
        var dataEl = formEl.querySelector('#novoPerfilDataNasc');
        var munEl = formEl.querySelector('#novoPerfilMunicipio');

        if (nomeEl) nomeEl.value = p.nome || '';
        if (dataNascPicker) {
            if (p.data_nascimento) dataNascPicker.setDate(p.data_nascimento, false);
            else dataNascPicker.clear();
        } else if (dataEl) {
            dataEl.value = p.data_nascimento || '';
        }
        syncDataNascHasValue(p.data_nascimento || '');
        setCicloValue(p.ciclo_escolar || '');
        if (p.ciclo_escolar) {
            setCicloLocked(true, 'O ciclo escolar é definido na criação do perfil e não pode ser alterado.');
        }

        // Avatar
        formEl.querySelectorAll('.avatar-option').forEach(function (b) {
            var isSel = b.dataset.avatar === p.avatar;
            b.classList.toggle('is-selected', isSel);
            b.setAttribute('aria-checked', isSel ? 'true' : 'false');
        });

        // Município + Escola (carrega escolas do município selecionado)
        if (munEl && p.municipio_id) {
            setPerfilSelectValue('novoPerfilMunicipio', String(p.municipio_id));
            var doneEscolas = loadEscolas(p.municipio_id);
            if (doneEscolas && typeof doneEscolas.then === 'function') {
                doneEscolas.then(function () {
                    if (p.escola_id) setPerfilSelectValue('novoPerfilEscola', String(p.escola_id));
                });
            } else if (p.escola_id) {
                setPerfilSelectValue('novoPerfilEscola', String(p.escola_id));
            }
        }

        // Transporte
        if (p.meio_transporte) {
            formEl.querySelectorAll('.transport-option').forEach(function (b) {
                var isSel = b.dataset.transport === p.meio_transporte;
                b.classList.toggle('is-selected', isSel);
                b.setAttribute('aria-checked', isSel ? 'true' : 'false');
            });
        }
    }

    function closeModal() {
        if (!modalEl) return;
        if (dataNascPicker) dataNascPicker.close();
        closeAllPerfilSelects();
        modalEl.hidden = true;
        modalEl.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        // Reset do modo de edição: próxima abertura volta a ser "criar"
        editandoPerfilId = null;
        atualizarRotuloModal();
        // Reverter o ciclo escolar para editável (foi bloqueado em modo edição).
        setCicloLocked(false);
        setCicloValue('');
    }

    function resetForm() {
        if (!formEl) return;
        formEl.reset();
        // Limpa selecções visuais (avatar/transport/ciclo)
        formEl.querySelectorAll('.avatar-option.is-selected').forEach(function (b) {
            b.classList.remove('is-selected'); b.setAttribute('aria-checked', 'false');
        });
        formEl.querySelectorAll('.transport-option.is-selected').forEach(function (b) {
            b.classList.remove('is-selected'); b.setAttribute('aria-checked', 'false');
        });
        setCicloValue('');
        setCicloLocked(false);
        if (dataNascPicker) dataNascPicker.clear();
        syncDataNascHasValue('');
        closeAllPerfilSelects();
        updateEscolaSelectState();
        syncPerfilSelectDisplay('novoPerfilMunicipio');
        syncPerfilSelectDisplay('novoPerfilEscola');
        clearAllErrors();
    }

    /* =================================================================
       5b) Estados de erro (sem alerts) — pinta os campos obrigatórios
       ================================================================= */
    function setFieldError(el, on) {
        if (!el) return;
        if (el.classList && el.classList.contains('mp-perfil-select__native')) {
            var trigger = getPerfilSelectTrigger(el.id);
            if (trigger) trigger.classList.toggle('is-error', !!on);
            return;
        }
        if (on) el.classList.add('is-error');
        else el.classList.remove('is-error');
    }

    function setGroupError(groupEl, on) {
        if (!groupEl) return;
        if (on) groupEl.classList.add('is-error');
        else groupEl.classList.remove('is-error');
    }

    function setInlineErrorText(name, on) {
        if (!formEl) return;
        var p = formEl.querySelector('.field-error-text[data-error-for="' + name + '"]');
        if (!p) return;
        if (on) p.classList.add('is-visible');
        else p.classList.remove('is-visible');
    }

    /**
     * Mostra (ou esconde) uma mensagem de erro inline dinâmica.
     * Diferente do `setInlineErrorText`, que apenas alterna a visibilidade do texto
     * fixo no HTML, esta versão substitui o `textContent` do <p> antes de o exibir.
     */
    function setInlineErrorMessage(name, message) {
        if (!formEl) return;
        var p = formEl.querySelector('.field-error-text[data-error-for="' + name + '"]');
        if (!p) return;
        if (message) {
            p.textContent = message;
            p.classList.add('is-visible');
        } else {
            p.classList.remove('is-visible');
        }
    }

    function clearAllErrors() {
        if (!formEl) return;
        formEl.querySelectorAll('.form-input.is-error').forEach(function (el) { el.classList.remove('is-error'); });
        formEl.querySelectorAll('.is-error').forEach(function (el) {
            // limita-se a containers conhecidos (avatar-grid / transport-grid / ciclo-grid)
            if (el.classList.contains('avatar-grid') || el.classList.contains('transport-grid') || el.classList.contains('ciclo-grid')) {
                el.classList.remove('is-error');
            }
        });
        formEl.querySelectorAll('.field-error-text.is-visible').forEach(function (el) { el.classList.remove('is-visible'); });
    }

    function bindClearOnInput() {
        if (!formEl) return;
        var fields = [
            { id: 'novoPerfilNome',      errorFor: null },
            { id: 'novoPerfilDataNasc',  errorFor: 'data_nascimento' },
            { id: 'novoPerfilMunicipio', errorFor: 'municipio' },
            { id: 'novoPerfilEscola',    errorFor: 'escola' }
        ];
        fields.forEach(function (f) {
            var el = document.getElementById(f.id);
            if (!el) return;
            var clear = function () {
                setFieldError(el, false);
                if (f.errorFor) setInlineErrorText(f.errorFor, false);
            };
            el.addEventListener('input', clear);
            el.addEventListener('change', clear);
        });

        var dataEl = document.getElementById('novoPerfilDataNasc');
        if (dataEl) {
            dataEl.addEventListener('change', function () {
                syncDataNascHasValue();
                clearDataNascError();
            });
        }
    }

    function updateStepUI() {
        var indicators = modalEl.querySelectorAll('[data-step-indicator]');
        indicators.forEach(function (it) {
            var n = Number(it.dataset.stepIndicator);
            it.classList.toggle('is-active', n === currentStep);
        });
        var panels = modalEl.querySelectorAll('[data-step-panel]');
        panels.forEach(function (p) {
            var n = Number(p.dataset.stepPanel);
            p.hidden = n !== currentStep;
        });
        var actions = modalEl.querySelectorAll('[data-step-show]');
        actions.forEach(function (b) {
            var s = Number(b.dataset.stepShow);
            b.hidden = s !== currentStep;
        });
    }

    function goToStep(n) {
        if (n === 2 && !validateStep(1)) return;
        currentStep = n;
        updateStepUI();
    }

    function validateStep(n) {
        if (n === 1) {
            var nomeEl = formEl.querySelector('#novoPerfilNome');
            var dataEl = formEl.querySelector('#novoPerfilDataNasc');
            var dataVisibleEl = getDataNascVisibleInput();
            var cicloGrid = getCicloGrid();
            var avatarBtn = formEl.querySelector('.avatar-option.is-selected');
            var avatarGrid = formEl.querySelector('[data-required-group="avatar"]');

            var nomeOk   = nomeEl && nomeEl.value.trim() !== '';
            var cicloOk  = getCicloValue() !== '';
            var avatarOk = !!avatarBtn;

            // Validação da data de nascimento: tem de existir, ser válida e
            // a criança deve ter pelo menos 1 ano de idade (sem teto máximo).
            var dataVal = getDataNascValue();
            var dataOk = false;
            var dataMsg = '';
            if (dataVal !== '') {
                var idade = calcularIdade(dataVal);
                if (idade === null)      dataMsg = 'Data inválida.';
                else if (idade < 1)      dataMsg = 'A criança deve ter pelo menos 1 ano de idade.';
                else                     dataOk = true;
            }

            setFieldError(nomeEl, !nomeOk);
            setFieldError(dataVisibleEl, !dataOk);
            setGroupError(cicloGrid, !cicloOk);
            setGroupError(avatarGrid, !avatarOk);
            setInlineErrorText('ciclo', !cicloOk);
            setInlineErrorText('avatar', !avatarOk);
            setInlineErrorMessage('data_nascimento', dataOk ? '' : dataMsg);

            if (!nomeOk || !dataOk || !cicloOk || !avatarOk) {
                var firstCicloBtn = cicloGrid ? cicloGrid.querySelector('.ciclo-option') : null;
                var firstInvalid = !nomeOk ? nomeEl : (!dataOk ? dataVisibleEl : (!cicloOk ? firstCicloBtn : null));
                if (firstInvalid && typeof firstInvalid.focus === 'function') firstInvalid.focus();
                return false;
            }
            return true;
        }
        if (n === 2) {
            // Passo 2 (município/escola/transporte) é totalmente opcional:
            // limpa eventuais estados de erro herdados e devolve true.
            var munEl     = formEl.querySelector('#novoPerfilMunicipio');
            var escEl     = formEl.querySelector('#novoPerfilEscola');
            var transGrid = formEl.querySelector('[data-required-group="transporte"]');
            setFieldError(munEl, false);
            setFieldError(escEl, false);
            setGroupError(transGrid, false);
            setInlineErrorText('municipio',  false);
            setInlineErrorText('escola',     false);
            setInlineErrorText('transporte', false);
            return true;
        }
        return true;
    }

    /**
     * Mostra um diálogo de erro elegante (mpCaDialog) com fallback discreto.
     * Não usar para validação local de campos (essa pinta os inputs em vermelho).
     */
    function showError(message) {
        if (window.mpCaDialog && typeof window.mpCaDialog.alert === 'function') {
            window.mpCaDialog.alert(String(message));
        } else {
            // Fallback ultra-defensivo: console + nada de alert nativo.
            console.error('[Perfis] ' + message);
        }
    }

    /* =================================================================
       6) Selecções (avatar / transporte)
       ================================================================= */
    function bindAvatarSelection() {
        if (!formEl) return;
        formEl.querySelectorAll('.ciclo-option').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                formEl.querySelectorAll('.ciclo-option').forEach(function (b) {
                    b.classList.remove('is-selected');
                    b.setAttribute('aria-checked', 'false');
                });
                btn.classList.add('is-selected');
                btn.setAttribute('aria-checked', 'true');
                setCicloValue(btn.dataset.ciclo || '');
                setGroupError(getCicloGrid(), false);
                setInlineErrorText('ciclo', false);
            });
        });
        formEl.querySelectorAll('.avatar-option').forEach(function (btn) {
            btn.addEventListener('click', function () {
                formEl.querySelectorAll('.avatar-option').forEach(function (b) {
                    b.classList.remove('is-selected'); b.setAttribute('aria-checked', 'false');
                });
                btn.classList.add('is-selected');
                btn.setAttribute('aria-checked', 'true');
                // Limpa erro visual da grid e da mensagem inline
                var grid = formEl.querySelector('[data-required-group="avatar"]');
                setGroupError(grid, false);
                setInlineErrorText('avatar', false);
            });
        });
        formEl.querySelectorAll('.transport-option').forEach(function (btn) {
            btn.addEventListener('click', function () {
                formEl.querySelectorAll('.transport-option').forEach(function (b) {
                    b.classList.remove('is-selected'); b.setAttribute('aria-checked', 'false');
                });
                btn.classList.add('is-selected');
                btn.setAttribute('aria-checked', 'true');
                var grid = formEl.querySelector('[data-required-group="transporte"]');
                setGroupError(grid, false);
                setInlineErrorText('transporte', false);
            });
        });
    }

    /* =================================================================
       6b) Select custom — Município / Escola
       ================================================================= */
    var perfilSelectRegistry = {};
    var openPerfilSelectId = null;

    var PERFIL_SELECT_OPTS = {
        novoPerfilMunicipio: {
            placeholder: 'Selecionar município',
            emptyMessage: 'Nenhum município disponível'
        },
        novoPerfilEscola: {
            placeholderDisabled: 'Selecione primeiro o município',
            placeholder: 'Selecionar escola',
            emptyMessage: 'Nenhuma escola encontrada'
        }
    };

    function getPerfilSelectTrigger(id) {
        var state = perfilSelectRegistry[id];
        return state ? state.trigger : null;
    }

    function initPerfilSelects() {
        Object.keys(PERFIL_SELECT_OPTS).forEach(function (id) {
            var sel = document.getElementById(id);
            var wrap = document.querySelector('[data-perfil-select="' + id + '"]');
            if (!sel || !wrap) return;

            var trigger = wrap.querySelector('.mp-perfil-select__trigger');
            var display = wrap.querySelector('.mp-perfil-select__value');
            var menu = wrap.querySelector('.mp-perfil-select__menu');
            if (!trigger || !display || !menu) return;

            perfilSelectRegistry[id] = {
                id: id,
                opts: PERFIL_SELECT_OPTS[id],
                sel: sel,
                wrap: wrap,
                trigger: trigger,
                display: display,
                menu: menu,
                loading: false
            };

            trigger.addEventListener('click', function () {
                if (trigger.disabled || trigger.getAttribute('aria-disabled') === 'true') return;
                if (openPerfilSelectId === id) closePerfilSelect(id);
                else openPerfilSelect(id);
            });
        });

        document.addEventListener('click', onPerfilSelectDocumentClick);
        document.addEventListener('keydown', onPerfilSelectDocumentKeydown);
        window.addEventListener('resize', repositionOpenPerfilSelectMenu);
        document.addEventListener('scroll', onPerfilSelectScroll, true);

        updateEscolaSelectState();
    }

    function onPerfilSelectDocumentClick(e) {
        if (!openPerfilSelectId) return;
        var state = perfilSelectRegistry[openPerfilSelectId];
        if (!state) return;
        var t = e.target;
        if (state.wrap.contains(t)) return;
        if (state.menu.contains(t)) return;
        closePerfilSelect(openPerfilSelectId);
    }

    function onPerfilSelectDocumentKeydown(e) {
        if (e.key === 'Escape' && openPerfilSelectId) {
            closePerfilSelect(openPerfilSelectId);
        }
    }

    function onPerfilSelectScroll(e) {
        if (!openPerfilSelectId) return;
        var state = perfilSelectRegistry[openPerfilSelectId];
        if (!state) return;
        if (state.menu.contains(e.target)) return;
        closePerfilSelect(openPerfilSelectId);
    }

    function closeAllPerfilSelects() {
        if (openPerfilSelectId) closePerfilSelect(openPerfilSelectId);
    }

    function closePerfilSelect(id) {
        var state = perfilSelectRegistry[id];
        if (!state) return;
        state.menu.hidden = true;
        state.wrap.classList.remove('is-open');
        state.trigger.setAttribute('aria-expanded', 'false');
        if (state.menu.parentNode === document.body) {
            state.wrap.appendChild(state.menu);
            state.menu.classList.remove('mp-perfil-select__menu--portaled');
            state.menu.removeAttribute('style');
        }
        if (openPerfilSelectId === id) openPerfilSelectId = null;
    }

    function openPerfilSelect(id) {
        closeAllPerfilSelects();
        var state = perfilSelectRegistry[id];
        if (!state || state.trigger.disabled) return;

        syncPerfilSelectMenu(id);
        document.body.appendChild(state.menu);
        state.menu.classList.add('mp-perfil-select__menu--portaled');
        state.menu.hidden = false;
        state.wrap.classList.add('is-open');
        state.trigger.setAttribute('aria-expanded', 'true');
        openPerfilSelectId = id;
        repositionOpenPerfilSelectMenu();
    }

    function repositionOpenPerfilSelectMenu() {
        if (!openPerfilSelectId) return;
        var state = perfilSelectRegistry[openPerfilSelectId];
        if (!state || state.menu.hidden) return;

        var rect = state.trigger.getBoundingClientRect();
        var maxH = 180;
        var gap = 6;
        var spaceBelow = window.innerHeight - rect.bottom - gap;
        var spaceAbove = rect.top - gap;
        var openUp = spaceBelow < 120 && spaceAbove > spaceBelow;

        state.menu.style.position = 'fixed';
        state.menu.style.left = Math.max(8, rect.left) + 'px';
        state.menu.style.width = Math.min(rect.width, window.innerWidth - 16) + 'px';
        state.menu.style.maxHeight = maxH + 'px';
        state.menu.style.zIndex = '10002';

        if (openUp) {
            state.menu.style.top = 'auto';
            state.menu.style.bottom = (window.innerHeight - rect.top + gap) + 'px';
        } else {
            state.menu.style.bottom = 'auto';
            state.menu.style.top = (rect.bottom + gap) + 'px';
        }
    }

    function getPerfilSelectPlaceholder(id) {
        var state = perfilSelectRegistry[id];
        if (!state) return '';
        if (id === 'novoPerfilEscola') {
            var munSel = document.getElementById('novoPerfilMunicipio');
            if (!munSel || !munSel.value) return state.opts.placeholderDisabled;
            return state.opts.placeholder;
        }
        return state.opts.placeholder;
    }

    function syncPerfilSelectDisplay(id) {
        var state = perfilSelectRegistry[id];
        if (!state) return;
        var val = state.sel.value;
        var label = '';
        if (val) {
            var match = Array.prototype.find.call(state.sel.options, function (opt) {
                return opt.value === val;
            });
            label = match ? match.textContent : val;
        }
        var placeholder = getPerfilSelectPlaceholder(id);
        if (val && label) {
            state.display.textContent = label;
            state.display.classList.remove('is-placeholder');
        } else {
            state.display.textContent = placeholder;
            state.display.classList.add('is-placeholder');
        }
    }

    function syncPerfilSelectMenu(id) {
        var state = perfilSelectRegistry[id];
        if (!state) return;

        var menu = state.menu;
        menu.innerHTML = '';
        var current = state.sel.value;

        if (state.loading) {
            var loadLi = document.createElement('li');
            loadLi.className = 'mp-perfil-select__empty';
            loadLi.textContent = 'A carregar…';
            menu.appendChild(loadLi);
            return;
        }

        if (current) {
            var clearLi = document.createElement('li');
            var clearBtn = document.createElement('button');
            clearBtn.type = 'button';
            clearBtn.className = 'mp-perfil-select__clear';
            clearBtn.textContent = 'Limpar seleção';
            clearBtn.addEventListener('click', function () {
                pickPerfilSelectOption(id, '');
            });
            clearLi.appendChild(clearBtn);
            menu.appendChild(clearLi);
        }

        var options = Array.prototype.filter.call(state.sel.options, function (opt) {
            return opt.value !== '';
        });

        if (options.length === 0) {
            var emptyLi = document.createElement('li');
            emptyLi.className = 'mp-perfil-select__empty';
            emptyLi.textContent = state.opts.emptyMessage || 'Sem opções';
            menu.appendChild(emptyLi);
            return;
        }

        options.forEach(function (opt) {
            var li = document.createElement('li');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mp-perfil-select__option';
            btn.setAttribute('role', 'option');
            btn.setAttribute('aria-selected', opt.value === current ? 'true' : 'false');
            btn.dataset.value = opt.value;
            btn.textContent = opt.textContent;
            if (opt.value === current) btn.classList.add('is-selected');
            btn.addEventListener('click', function () {
                pickPerfilSelectOption(id, opt.value);
            });
            li.appendChild(btn);
            menu.appendChild(li);
        });
    }

    function pickPerfilSelectOption(id, value) {
        var state = perfilSelectRegistry[id];
        if (!state) return;
        state.sel.value = value || '';
        syncPerfilSelectDisplay(id);
        closePerfilSelect(id);
        state.sel.dispatchEvent(new Event('change', { bubbles: true }));
        state.trigger.classList.remove('is-error');
    }

    function setPerfilSelectValue(id, value) {
        var sel = document.getElementById(id);
        if (!sel) return;
        sel.value = value || '';
        syncPerfilSelectDisplay(id);
        if (id === 'novoPerfilMunicipio') updateEscolaSelectState();
    }

    function setPerfilSelectLoading(id, loading) {
        var state = perfilSelectRegistry[id];
        if (!state) return;
        state.loading = !!loading;
        if (openPerfilSelectId === id) syncPerfilSelectMenu(id);
    }

    function updateEscolaSelectState() {
        var munSel = document.getElementById('novoPerfilMunicipio');
        var escState = perfilSelectRegistry.novoPerfilEscola;
        if (!escState) return;
        var hasMunicipio = munSel && !!munSel.value;
        escState.sel.disabled = !hasMunicipio;
        escState.trigger.disabled = !hasMunicipio;
        if (hasMunicipio) {
            escState.trigger.removeAttribute('aria-disabled');
        } else {
            escState.trigger.setAttribute('aria-disabled', 'true');
            escState.sel.value = '';
            syncPerfilSelectDisplay('novoPerfilEscola');
        }
    }

    /* =================================================================
       7) Município/Escola
       ================================================================= */
    /**
     * Popula o `<select>` de municípios. Devolve uma Promise que resolve quando
     * o select estiver pronto — útil para `openModalCriarPerfil` no modo editar,
     * que precisa pré-selecionar o município após carregamento.
     */
    function loadMunicipios(forceList) {
        var sel = document.getElementById('novoPerfilMunicipio');
        if (!sel) return Promise.resolve();
        setPerfilSelectLoading('novoPerfilMunicipio', true);
        sel.innerHTML = '<option value="" selected disabled>Selecionar município</option>';
        syncPerfilSelectDisplay('novoPerfilMunicipio');

        function fill(list) {
            (list || []).forEach(function (m) {
                var opt = document.createElement('option');
                opt.value = String(m.id);
                opt.textContent = m.nome;
                sel.appendChild(opt);
            });
            setPerfilSelectLoading('novoPerfilMunicipio', false);
            syncPerfilSelectMenu('novoPerfilMunicipio');
        }

        if (forceList) { fill(forceList); return Promise.resolve(); }

        if (!USE_API) { fill(MOCK_MUNICIPIOS); return Promise.resolve(); }

        return apiGet('/api/v1/municipios')
            .then(function (resp) {
                var list = (resp && resp.data && Array.isArray(resp.data.municipios)) ? resp.data.municipios : [];
                fill(list);
            })
            .catch(function (e) {
                console.error('Erro ao carregar municípios:', e);
                setPerfilSelectLoading('novoPerfilMunicipio', false);
            });
    }

    function loadEscolas(municipioId) {
        var sel = document.getElementById('novoPerfilEscola');
        if (!sel) return Promise.resolve();

        updateEscolaSelectState();
        var placeholder = municipioId ? 'Selecionar escola' : 'Selecione primeiro o município';
        sel.innerHTML = '<option value="" selected disabled>' + placeholder + '</option>';
        syncPerfilSelectDisplay('novoPerfilEscola');

        if (!municipioId) return Promise.resolve();

        setPerfilSelectLoading('novoPerfilEscola', true);

        function fill(list) {
            (list || []).forEach(function (e) {
                var opt = document.createElement('option');
                opt.value = String(e.id);
                opt.textContent = e.nome;
                sel.appendChild(opt);
            });
            setPerfilSelectLoading('novoPerfilEscola', false);
            syncPerfilSelectMenu('novoPerfilEscola');
        }

        if (!USE_API) {
            fill(MOCK_ESCOLAS_BY_MUNI[Number(municipioId)] || []);
            return Promise.resolve();
        }

        return apiGet('/api/v1/escolas?municipio_id=' + encodeURIComponent(municipioId))
            .then(function (resp) {
                var list = (resp && resp.data && Array.isArray(resp.data.escolas)) ? resp.data.escolas : [];
                fill(list);
            })
            .catch(function (e) {
                console.error('Erro ao carregar escolas:', e);
                setPerfilSelectLoading('novoPerfilEscola', false);
            });
    }

    function bindMunicipioChange() {
        var sel = document.getElementById('novoPerfilMunicipio');
        if (!sel) return;
        sel.addEventListener('change', function () {
            setPerfilSelectValue('novoPerfilEscola', '');
            loadEscolas(sel.value);
        });
    }

    /* =================================================================
       8) Submeter (criar perfil)
       ================================================================= */
    function submitNovoPerfil() {
        if (!validateStep(1)) return;
        if (!validateStep(2)) return;

        var avatarBtn = formEl.querySelector('.avatar-option.is-selected');
        var transportBtn = formEl.querySelector('.transport-option.is-selected');

        var isEdit = editandoPerfilId != null;

        var payload = {
            nome: formEl.querySelector('#novoPerfilNome').value.trim(),
            data_nascimento: formEl.querySelector('#novoPerfilDataNasc').value,
            avatar: avatarBtn ? avatarBtn.dataset.avatar : null,
            municipio_id: formEl.querySelector('#novoPerfilMunicipio').value || null,
            escola_id: formEl.querySelector('#novoPerfilEscola').value || null,
            meio_transporte: transportBtn ? transportBtn.dataset.transport : null
        };
        // Ciclo escolar só vai no payload em modo CRIAR — é imutável depois.
        if (!isEdit) {
            payload.ciclo_escolar = formEl.querySelector('#novoPerfilCiclo').value;
        }

        if (!USE_API) {
            if (isEdit) {
                console.log('[Mock] Editar perfil', editandoPerfilId, payload);
                MOCK_PERFIS = MOCK_PERFIS.map(function (m) {
                    if (m.id !== editandoPerfilId) return m;
                    return {
                        id: m.id,
                        nome: payload.nome,
                        idade: calcularIdade(payload.data_nascimento),
                        ciclo_escolar: payload.ciclo_escolar,
                        avatar: payload.avatar,
                        ultimo_login_em: m.ultimo_login_em
                    };
                });
            } else {
                console.log('[Mock] Criar perfil:', payload);
                MOCK_PERFIS.push({
                    id: Date.now(), nome: payload.nome,
                    idade: calcularIdade(payload.data_nascimento),
                    ciclo_escolar: payload.ciclo_escolar,
                    avatar: payload.avatar,
                    ultimo_login_em: 'Agora mesmo'
                });
            }
            closeModal();
            renderPerfis(MOCK_PERFIS);
            return;
        }

        var req = isEdit
            ? apiPut('/api/v1/perfis-crianca/' + encodeURIComponent(editandoPerfilId), payload)
            : apiPost('/api/v1/perfis-crianca', payload);

        req.then(function (resp) {
                if (!resp || !resp.success) {
                    showError((resp && resp.message) ? resp.message
                        : (isEdit ? 'Não foi possível guardar as alterações.' : 'Não foi possível criar o perfil.'));
                    return;
                }
                closeModal();
                loadPerfis();
            })
            .catch(function (err) {
                console.error(isEdit ? 'Erro ao guardar perfil:' : 'Erro ao criar perfil:', err);
                showError(isEdit ? 'Erro ao guardar perfil. Tente novamente.' : 'Erro ao criar perfil. Tente novamente.');
            });
    }

    /* =================================================================
       9) Bind de eventos do modal
       ================================================================= */
    function bindModalEvents() {
        if (!modalEl) return;

        modalEl.querySelectorAll('[data-close]').forEach(function (b) {
            b.addEventListener('click', closeModal);
        });

        modalEl.querySelectorAll('[data-action]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                var action = btn.dataset.action;
                if (action === 'next')   { e.preventDefault(); goToStep(2); }
                if (action === 'back')   { e.preventDefault(); goToStep(1); }
                if (action === 'cancel') { e.preventDefault(); closeModal(); }
            });
        });

        if (formEl) {
            formEl.addEventListener('submit', function (e) {
                e.preventDefault();
                submitNovoPerfil();
            });
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !modalEl.hidden) closeModal();
        });
    }

    /* =================================================================
       9b) Bind dos botões do modo gestão
       ================================================================= */
    function bindGerirEvents() {
        var btnGerir = document.getElementById('btnGerirConta');
        if (btnGerir) {
            btnGerir.addEventListener('click', function () { setModoGerir(true); });
        }
        var btnConcluir = document.getElementById('btnConcluirGerir');
        if (btnConcluir) {
            btnConcluir.addEventListener('click', function () { setModoGerir(false); });
        }
        // "Selecionar todos" — botão só é visível quando ainda há perfis por selecionar,
        // portanto o handler é sempre "selecionar todos" (a action bar esconde-o quando todos já estão).
        var btnSelTodos = document.getElementById('btnSelecionarTodos');
        if (btnSelTodos) {
            btnSelTodos.addEventListener('click', selecionarTodos);
        }
        // Action bar — "Limpar" e "Remover N"
        var btnLimpar = document.getElementById('btnLimparSelecao');
        if (btnLimpar) {
            btnLimpar.addEventListener('click', limparSelecao);
        }
        var btnRemover = document.getElementById('btnRemoverSelecionados');
        if (btnRemover) {
            btnRemover.addEventListener('click', removerSelecionados);
        }
    }

    /* =================================================================
       10) Inicialização
       ================================================================= */
    document.addEventListener('DOMContentLoaded', function () {
        initPerfilSelects();
        initDataNascPicker();
        bindModalEvents();
        bindAvatarSelection();
        bindMunicipioChange();
        bindClearOnInput();
        bindGerirEvents();
        loadPerfis();
        carregarOrfaos();

        if (pageEl && pageEl.dataset.abrirModal === '1') {
            openModalCriarPerfil();
        }
    });

    /* =================================================================
       11) S3.T2 — banner de perfis órfãos (Fase 1 → Fase 2)
       -------------------------------------------------------------------
       Perfis-criança criados antes da migração Fase 2 não têm `usuario_id`
       e portanto não podem ser activados (o `/ativar` agora exige aluno-real).
       Verificamos o endpoint /orfaos no boot; se houver algum, mostramos o
       banner com um botão "Importar" por perfil que chama o backend para
       criar o `usuarios` correspondente.
       ================================================================= */
    function carregarOrfaos() {
        if (!USE_API) return;
        var banner = document.getElementById('perfisOrfaosBanner');
        var lista  = document.getElementById('perfisOrfaosLista');
        if (!banner || !lista) return;

        apiGet('/api/v1/perfis-crianca/orfaos')
            .then(function (resp) {
                if (!resp || resp.error) { banner.hidden = true; return; }
                var perfis = (resp.data && Array.isArray(resp.data.perfis)) ? resp.data.perfis : [];
                if (perfis.length === 0) { banner.hidden = true; return; }
                renderOrfaos(perfis, lista);
                banner.hidden = false;
            })
            .catch(function () { banner.hidden = true; });
    }

    function renderOrfaos(perfis, lista) {
        lista.innerHTML = '';
        perfis.forEach(function (p) {
            var li = document.createElement('li');
            li.className = 'perfis-orfaos__item';
            li.setAttribute('data-perfil-id', String(p.id));
            li.innerHTML = ''
                + '<span class="perfis-orfaos__nome">' + escapeHtml(p.nome || 'Sem nome') + '</span>'
                + '<button type="button" class="perfis-orfaos__btn">Migrar</button>';
            var btn = li.querySelector('button');
            btn.addEventListener('click', function () { importarOrfao(p.id, li, btn); });
            lista.appendChild(li);
        });
    }

    function importarOrfao(perfilId, li, btn) {
        btn.disabled = true;
        btn.textContent = 'A migrar…';
        apiPost('/api/v1/perfis-crianca/' + perfilId + '/importar', {})
            .then(function (resp) {
                if (!resp || resp.error) {
                    li.classList.add('perfis-orfaos__item--erro');
                    btn.disabled = false;
                    btn.textContent = 'Tentar novamente';
                    var antigoErro = li.querySelector('.perfis-orfaos__erro');
                    if (antigoErro) antigoErro.remove();
                    var msg = document.createElement('span');
                    msg.className = 'perfis-orfaos__erro';
                    msg.textContent = (resp && resp.message) ? resp.message : 'Falha ao migrar.';
                    li.insertBefore(msg, btn);
                    return;
                }
                li.classList.add('perfis-orfaos__item--ok');
                btn.textContent = 'Migrado';
                // Quando todos estiverem feitos, esconde o banner e recarrega
                // a grelha para os perfis migrados ficarem activáveis.
                var pendentes = document.querySelectorAll('.perfis-orfaos__item:not(.perfis-orfaos__item--ok)');
                if (pendentes.length === 0) {
                    setTimeout(function () {
                        var banner = document.getElementById('perfisOrfaosBanner');
                        if (banner) banner.hidden = true;
                        loadPerfis();
                    }, 800);
                }
            })
            .catch(function () {
                li.classList.add('perfis-orfaos__item--erro');
                btn.disabled = false;
                btn.textContent = 'Tentar novamente';
            });
    }

    // Expõe alguns hooks para debug/testes (não-essencial em produção)
    window.MpPerfis = {
        open: openModalCriarPerfil,
        close: closeModal,
        reload: loadPerfis
    };
})();
