/**
 * ============================================================================
 * MpAtividadePreview — componente reutilizável de pré-visualização de atividade
 * ----------------------------------------------------------------------------
 * Encapsula o modal "olho" originalmente embebido no template
 * `templates/atividades/professor-percursos.html.twig` para que possa ser
 * usado em qualquer página onde se renderize uma lista de atividades.
 *
 * Requisitos no DOM:
 *   - Incluir o partial `templates/partials/atividade-preview-modal.html.twig`
 *     (já contém os IDs `atividade-preview-*` exigidos por este script).
 *   - Bootstrap 5 (window.bootstrap.Modal).
 *   - CSS de `assets/css/atividade-preview.css`.
 *
 * API pública (em window.MpAtividadePreview):
 *
 *   renderEyeButton(atividadeId, disciplinaId, titulo, opts?) -> string
 *     Devolve o HTML de um botão "olho" pronto a ser concatenado dentro de
 *     um item da lista (label/li/div).
 *     opts.visibleOn: 'hover' (default) | 'always'
 *     opts.className: classe extra opcional
 *
 *   wireEyeButtons(containerEl, options?) -> void
 *     Liga delegadamente o click dos botões olho dentro de containerEl. Pode
 *     ser chamado várias vezes (idempotente: usa flag data-mp-preview-wired).
 *     options:
 *       getAtividade(id) -> objecto com pelo menos { id, disciplina_id, titulo,
 *                            ano_letivo_nome|ano, tema, professor_nome, imagem }
 *       headerTitle:   string  (default: 'Pré-visualizar atividade')
 *       headerSubtitle: string (default: 'Vê como esta atividade aparece antes de a usar.')
 *       footerLabel:   string  (default: '' — esconde o botão de ação)
 *       footerIcon:    string  (default: 'fas fa-plus')
 *       hideFooterAction: bool (default: false; se footerLabel vazio também esconde)
 *       onSelect(id):  callback do botão de ação primária (e.g. ticar checkbox)
 *       buildHref(id, disciplinaId) -> string (default: '/dash/atividades/detalhes/:did/:aid')
 *       discMap:       { [id]: { nome, cor } } (opcional, para enriquecer chips)
 *
 *   open(atividadeId, disciplinaId, options?) -> void
 *     Abre o modal programaticamente. As mesmas options do wireEyeButtons.
 *
 *   close() -> void
 *     Fecha o modal e limpa o estado.
 *
 *   setDiscMap(map) -> void
 *     Configura o mapa global de disciplinas usado por todos os consumidores
 *     que não passem `options.discMap` explicitamente.
 * ============================================================================
 */
(function () {
    'use strict';

    if (typeof window === 'undefined') return;
    if (window.MpAtividadePreview) return; // singleton

    // ---------- Estado do modal (partilhado entre todos os abrimentos) ----------
    var previewCache         = new Map();      // id -> data
    var previewAbortCtrl     = null;
    var previewModalInstance = null;
    var previewAtualId       = 0;
    var previewAtualDiscId   = 0;
    var previewOpts          = {};             // options da chamada actual
    var globalDiscMap        = {};

    // Stacking helper (modal-sobre-modal). Apenas o backdrop precisa de ajuste
    // dinâmico — o modal em si tem z-index 1080 fixo via CSS
    // (.prof-modal-preview.modal { z-index: 1080; }).
    var originalZ = { backdrop: '' };

    // ---------- Helpers internos ----------
    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function token() {
        var body = document.body;
        if (body && body.dataset && body.dataset.sessionApiToken) {
            var s = String(body.dataset.sessionApiToken).trim();
            if (s) return s;
        }
        return localStorage.getItem('mini_passageiros_api_key')
            || sessionStorage.getItem('mini_passageiros_api_key')
            || localStorage.getItem('token')
            || sessionStorage.getItem('token')
            || '';
    }

    // Normaliza todas as variações conhecidas para o formato canónico
    // "Nº ano" (sem ponto). Aceita: "5", "5a", "5A", "5o", "5º", "5°",
    // "5 º", "5º ano", "5.º ano", "5.º Ano", etc.
    function normalizeAnoLabel(s) {
        s = String(s || '').trim();
        if (!s) return '';
        var m = s.match(/^(\d{1,2})\s*\.?\s*[aoº°]?\s*(?:ano)?$/i);
        if (m && m[1]) return m[1] + 'º ano';
        return s;
    }

    function rotuloProfessor(nome) {
        if (typeof window.mpRotuloProfessorPainel === 'function') {
            try { return window.mpRotuloProfessorPainel(nome); } catch (e) { /* ignore */ }
        }
        return String(nome || '').trim();
    }

    function formatarTamanhoAnexo(bytes) {
        var n = parseInt(String(bytes || 0), 10);
        if (!n || n < 0) return '';
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }

    // Mapeamento canónico de disciplinas -> classes de cor (mesma paleta do
    // template `professor-percursos`).
    var DISC_CLS = {
        'Português': 'disciplina-portugues',
        'Matemática': 'disciplina-matematica',
        'Ciências Naturais': 'disciplina-ciencias',
        'Ciências': 'disciplina-ciencias',
        'História e Geografia': 'disciplina-historia',
        'Inglês': 'disciplina-ingles',
        'Educação Física': 'disciplina-fisica',
        'Educação Visual': 'disciplina-visual',
        'Educação Musical': 'disciplina-musical',
        'Educação Tecnológica': 'disciplina-tecnologica',
        'TIC': 'disciplina-tecnologica',
        'Cidadania': 'disciplina-portugues',
        'Filosofia': 'disciplina-visual',
        'Economia': 'disciplina-historia',
        'Física-Química': 'disciplina-ciencias',
        'Geometria': 'disciplina-matematica',
        'Grupo disciplinar de Ciências Naturais': 'disciplina-ciencias',
        'Grupo disciplinar de História e Geografia': 'disciplina-historia'
    };

    // ---------- DOM refs (lazy) ----------
    function $(id) { return document.getElementById(id); }
    function modalEl() { return $('atividade-preview-modal'); }

    /**
     * Quando o preview é aberto sobre outro modal Bootstrap, o NOVO backdrop
     * (criado por Bootstrap quando o preview faz .show()) recebe z-index
     * default ~1050, o que o deixa POR BAIXO do preview (que está em 1080
     * via CSS) — mas também POR BAIXO do modal de fundo (também 1055). Isto
     * provoca o sintoma "o backdrop do preview tapa o modal de fundo, parece
     * outro modal a ser fechado". Elevamos o backdrop do preview para
     * 1075 (entre o modal de fundo e o preview) para ficar correctamente
     * empilhado: [modal de fundo 1055] < [backdrop preview 1075] < [preview 1080].
     * Não tocamos no z-index do próprio modal (CSS já cuida disso).
     */
    function bumpBackdropIfStacked() {
        // Só precisamos elevar o backdrop se já existe outro modal aberto.
        var jaAberto = false;
        document.querySelectorAll('.modal.show').forEach(function (m) {
            if (m.id !== 'atividade-preview-modal') jaAberto = true;
        });
        if (!jaAberto) return;
        // O backdrop do preview é criado por Bootstrap DEPOIS do .show()
        // (no mesmo tick mas após o reflow). Diferimos para apanhar o último.
        setTimeout(function () {
            var bds = document.querySelectorAll('.modal-backdrop.show');
            if (!bds.length) return;
            var last = bds[bds.length - 1];
            originalZ.backdrop = last.style.zIndex || '';
            last.style.zIndex = '1075';
        }, 0);
    }

    function ensureModalInstance() {
        var el = modalEl();
        if (!el || typeof window.bootstrap === 'undefined' || !window.bootstrap.Modal) return null;
        if (!previewModalInstance) {
            previewModalInstance = new window.bootstrap.Modal(el, { backdrop: true, keyboard: true });
            el.addEventListener('hidden.bs.modal', function () {
                previewAtualId = 0;
                previewAtualDiscId = 0;
                previewOpts = {};
                if (previewAbortCtrl) {
                    try { previewAbortCtrl.abort(); } catch (e) { /* ignore */ }
                    previewAbortCtrl = null;
                }
                originalZ.backdrop = '';
            });
        }
        return previewModalInstance;
    }

    function setPreviewBanner(src) {
        var wrap = $('atividade-preview-banner-wrap');
        var img  = $('atividade-preview-cover');
        if (!wrap || !img) return;
        var url = String(src || '').trim();
        if (!url) {
            wrap.classList.add('d-none');
            img.removeAttribute('src');
            return;
        }
        img.onload  = function () { wrap.classList.remove('d-none'); };
        img.onerror = function () { wrap.classList.add('d-none'); img.removeAttribute('src'); };
        img.src = url;
        img.alt = '';
    }

    /**
     * Item 6 Fase 1: o backend devolve `a.disciplinas` (array). Iteramos todas
     * — não há mais "disciplina principal". Para atividades antigas (apenas com
     * `a.disciplina_nome` populado) montamos um array de 1 elemento como
     * fallback para não regredir o visual.
     */
    function disciplinasFromAtividade(a, opts) {
        if (Array.isArray(a.disciplinas) && a.disciplinas.length) {
            return a.disciplinas;
        }
        var dm = (opts && opts.discMap) || globalDiscMap || {};
        var did = a.disciplina_id != null ? parseInt(String(a.disciplina_id), 10) : 0;
        var nome = String(a.disciplina_nome || (dm[did] && dm[did].nome) || '').trim();
        if (!nome) return [];
        return [{ id: did || 0, nome: nome, slug: '' }];
    }

    function renderChips(a, opts) {
        var box = $('atividade-preview-meta-chips');
        if (!box) return;
        box.innerHTML = '';
        if (!a) return;
        var ano  = normalizeAnoLabel(a.ano_letivo_nome || a.ano || a.ano_nome || '');
        var tema = String(a.tema || a.atividade_tema || a.tema_nome || '').trim();
        var prof = String(a.professor_nome || a.professor || '').trim();

        // 1) Um chip por disciplina (ordem alfabética, sem "principal").
        var disciplinas = disciplinasFromAtividade(a, opts);
        disciplinas
            .slice()
            .sort(function (x, y) { return String(x.nome).localeCompare(String(y.nome), 'pt'); })
            .forEach(function (d) {
                var nomeDisc = String(d && d.nome || '').trim();
                if (!nomeDisc) return;
                var extra = DISC_CLS[nomeDisc] || '';
                var chip = document.createElement('span');
                chip.className = 'prof-modal-preview__chip' + (extra ? ' ' + extra : '');
                chip.innerHTML = '<i class="fas fa-book" aria-hidden="true"></i>';
                var s = document.createElement('span');
                s.textContent = nomeDisc;
                chip.appendChild(s);
                box.appendChild(chip);
            });

        // 2) Restantes chips (ano / tema / professor) — comportamento inalterado.
        var defs = [
            { icon: 'fas fa-graduation-cap',      text: ano,  extra: 'prof-modal-preview__chip--ano' },
            { icon: 'fas fa-tag',                 text: tema, extra: '' },
            { icon: 'fas fa-chalkboard-teacher',  text: prof ? rotuloProfessor(prof) : '', extra: 'prof-modal-preview__chip--prof' }
        ];
        defs.forEach(function (d) {
            if (!d.text) return;
            var chip = document.createElement('span');
            chip.className = 'prof-modal-preview__chip' + (d.extra ? ' ' + d.extra : '');
            chip.innerHTML = '<i class="' + d.icon + '" aria-hidden="true"></i>';
            var s = document.createElement('span');
            s.textContent = d.text;
            chip.appendChild(s);
            box.appendChild(chip);
        });
    }

    function showSkeleton(show) {
        var sk = $('atividade-preview-skeleton');
        var inner = $('atividade-preview-inner');
        if (sk) sk.classList.toggle('d-none', !show);
        if (inner) inner.classList.toggle('d-none', show);
    }

    function showError(msg) {
        var err = $('atividade-preview-erro');
        var span = $('atividade-preview-erro-msg');
        showSkeleton(false);
        if (!err) return;
        if (span) span.textContent = msg || 'Não foi possível carregar a pré-visualização.';
        err.classList.remove('d-none');
    }

    function clearError() {
        var err = $('atividade-preview-erro');
        if (err) err.classList.add('d-none');
    }

    function buildDefaultHref(id, disciplinaId) {
        if (id > 0 && disciplinaId > 0) {
            return '/dash/atividades/detalhes/' + disciplinaId + '/' + id;
        }
        return '';
    }

    function updateFooter(id, disciplinaId, opts) {
        var btn   = $('atividade-preview-selecionar');
        var abrir = $('atividade-preview-abrir');

        // CTA "Abrir página completa"
        if (abrir) {
            var hrefBuilder = (opts && typeof opts.buildHref === 'function')
                ? opts.buildHref
                : buildDefaultHref;
            var href = '';
            try { href = String(hrefBuilder(id, disciplinaId) || ''); } catch (e) { href = ''; }
            if (href) {
                abrir.setAttribute('href', href);
                abrir.removeAttribute('aria-disabled');
                abrir.classList.remove('disabled');
            } else {
                abrir.setAttribute('href', '#');
                abrir.setAttribute('aria-disabled', 'true');
                abrir.classList.add('disabled');
            }
        }

        // CTA primária (Selecionar para atribuir / Selecionar para o percurso / etc).
        // `footerLabel`, `footerIcon` e `footerClass` podem ser strings ou
        // funções (id, did) => string — permite estado dinâmico (e.g.
        // "Selecionar" vs "Remover" consoante já esteja selecionado).
        if (btn) {
            var rawLabel = opts && opts.footerLabel;
            var label = typeof rawLabel === 'function'
                ? String(rawLabel(id, disciplinaId) || '')
                : String(rawLabel || '');
            var hide  = (opts && opts.hideFooterAction === true) || !label;
            if (hide) {
                btn.classList.add('d-none');
                btn.classList.remove('is-remover');
                btn.innerHTML = '';
            } else {
                var rawIcon = opts && opts.footerIcon;
                var icon = typeof rawIcon === 'function'
                    ? String(rawIcon(id, disciplinaId) || 'fas fa-plus')
                    : String(rawIcon || 'fas fa-plus');
                var rawCls = opts && opts.footerClass;
                var cls = typeof rawCls === 'function'
                    ? String(rawCls(id, disciplinaId) || '')
                    : String(rawCls || '');
                btn.classList.remove('d-none');
                btn.classList.toggle('is-remover', cls.indexOf('is-remover') !== -1);
                btn.innerHTML = '<i class="' + esc(icon) + '" aria-hidden="true"></i> ' + esc(label);
            }
        }
    }

    function renderPreview(data, opts) {
        clearError();
        var d = data || {};
        setPreviewBanner(d.imagem_principal || d.miniatura_atividade || '');

        var resumo = $('atividade-preview-resumo');
        var temConteudo = false;
        if (resumo) {
            var html = String(d.conteudo_html || '').trim();
            if (html) {
                resumo.classList.remove('prof-modal-preview__resumo--empty');
                resumo.innerHTML = html;
                temConteudo = true;
            } else {
                resumo.classList.add('prof-modal-preview__resumo--empty');
                resumo.innerHTML = '<i class="fa-regular fa-file-lines" aria-hidden="true"></i>'
                    + '<span>Esta atividade não tem texto explicativo.</span>';
            }
        }

        var pWrap  = $('atividade-preview-perguntas-wrap');
        var pList  = $('atividade-preview-perguntas');
        var pCount = $('atividade-preview-perguntas-count');
        var perguntas = Array.isArray(d.perguntas)
            ? d.perguntas
            : (d.conteudo && Array.isArray(d.conteudo.perguntas) ? d.conteudo.perguntas : []);
        if (pWrap && pList) {
            if (perguntas.length) {
                pList.innerHTML = '';
                perguntas.forEach(function (p) {
                    var li = document.createElement('li');
                    li.textContent = String((p && (p.pergunta || p.texto)) || '').trim() || 'Pergunta sem texto';
                    pList.appendChild(li);
                });
                if (pCount) pCount.textContent = '(' + perguntas.length + ')';
                pWrap.classList.remove('d-none');
            } else {
                pWrap.classList.add('d-none');
                pList.innerHTML = '';
                if (pCount) pCount.textContent = '';
            }
        }

        var aWrap  = $('atividade-preview-anexos-wrap');
        var aList  = $('atividade-preview-anexos');
        var aCount = $('atividade-preview-anexos-count');
        var anexos = Array.isArray(d.anexos) ? d.anexos : [];
        if (aWrap && aList) {
            if (anexos.length) {
                aList.innerHTML = '';
                anexos.forEach(function (an) {
                    var li = document.createElement('li');
                    var nome = String((an && (an.nome_arquivo || an.nome)) || 'anexo');
                    li.textContent = nome;
                    var tam = formatarTamanhoAnexo(an && an.tamanho);
                    if (tam) {
                        var s = document.createElement('span');
                        s.className = 'prof-modal-preview__anexo-meta';
                        s.textContent = '(' + tam + ')';
                        li.appendChild(s);
                    }
                    aList.appendChild(li);
                });
                if (aCount) aCount.textContent = '(' + anexos.length + ')';
                aWrap.classList.remove('d-none');
            } else {
                aWrap.classList.add('d-none');
                aList.innerHTML = '';
                if (aCount) aCount.textContent = '';
            }
        }

        var resumoWrap = $('atividade-preview-resumo-wrap');
        var emptyEl    = $('atividade-preview-empty');
        var tudoVazio  = !temConteudo && perguntas.length === 0 && anexos.length === 0;
        if (resumoWrap) resumoWrap.classList.toggle('d-none', tudoVazio);
        if (emptyEl)    emptyEl.classList.toggle('d-none', !tudoVazio);

        var abrirFooter = $('atividade-preview-abrir');
        if (abrirFooter) abrirFooter.classList.toggle('d-none', tudoVazio);
        var footerEl = document.querySelector('#atividade-preview-modal .prof-modal-preview__footer');
        if (footerEl) footerEl.classList.toggle('prof-modal-preview__footer--solo', tudoVazio);

        showSkeleton(false);
        var body = document.querySelector('#atividade-preview-modal .prof-modal-preview__body');
        if (body) body.setAttribute('aria-busy', 'false');
    }

    function wireFooterOnce() {
        var btn = $('atividade-preview-selecionar');
        if (btn && !btn.getAttribute('data-wired')) {
            btn.setAttribute('data-wired', '1');
            btn.addEventListener('click', function () {
                var id = previewAtualId;
                if (!id) return;
                var cb = previewOpts && typeof previewOpts.onSelect === 'function'
                    ? previewOpts.onSelect
                    : null;
                if (cb) {
                    try { cb(id, previewAtualDiscId); } catch (e) { /* ignore */ }
                }
                if (previewModalInstance) {
                    try { previewModalInstance.hide(); } catch (e) { /* ignore */ }
                }
            });
        }
        var abrir = $('atividade-preview-abrir');
        if (abrir && !abrir.getAttribute('data-wired')) {
            abrir.setAttribute('data-wired', '1');
            abrir.addEventListener('click', function (e) {
                if (this.classList.contains('disabled')) e.preventDefault();
            });
        }
        var emptyBtn = $('atividade-preview-empty-abrir');
        if (emptyBtn && !emptyBtn.getAttribute('data-wired')) {
            emptyBtn.setAttribute('data-wired', '1');
            emptyBtn.addEventListener('click', function () {
                var a = $('atividade-preview-abrir');
                if (a && !a.classList.contains('disabled')) a.click();
            });
        }
    }

    // ---------- API pública ----------
    function renderEyeButton(atividadeId, disciplinaId, titulo, opts) {
        opts = opts || {};
        var safeTitulo = esc(String(titulo || 'atividade'));
        var visibleOn  = opts.visibleOn === 'always' ? 'always' : 'hover';
        var extra      = opts.className ? (' ' + String(opts.className)) : '';
        return ''
            + '<button type="button" class="prof-modal-percurso__eye' + extra + '" '
            + 'data-mp-preview-eye="1" '
            + 'data-visible-on="' + esc(visibleOn) + '" '
            + 'data-atividade-id="' + esc(String(atividadeId)) + '" '
            + 'data-disciplina-id="' + esc(String(disciplinaId || 0)) + '" '
            + 'aria-label="Pré-visualizar atividade «' + safeTitulo + '»" '
            + 'title="Pré-visualizar">'
            + '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'
            +   '<path fill="currentColor" d="M12 5c-7 0-10 7-10 7s3 7 10 7 10-7 10-7-3-7-10-7zm0 11.5A4.5 4.5 0 1 1 16.5 12 4.5 4.5 0 0 1 12 16.5zm0-7A2.5 2.5 0 1 0 14.5 12 2.5 2.5 0 0 0 12 9.5z"/>'
            + '</svg>'
            + '</button>';
    }

    function wireEyeButtons(container, options) {
        if (!container) return;
        if (container.getAttribute('data-mp-preview-wired') === '1') {
            // O container já tem listener delegado — só guardamos as últimas options
            // como "default" para todos os eye-buttons dentro dele.
            container.__mpPreviewOptions = options || {};
            return;
        }
        container.setAttribute('data-mp-preview-wired', '1');
        container.__mpPreviewOptions = options || {};
        container.addEventListener('click', function (ev) {
            var t = ev.target;
            if (!t || !t.closest) return;
            var btn = t.closest('button[data-mp-preview-eye="1"]');
            if (!btn || !container.contains(btn)) return;
            ev.preventDefault();
            ev.stopPropagation();
            var id  = parseInt(String(btn.getAttribute('data-atividade-id') || '0'), 10);
            var did = parseInt(String(btn.getAttribute('data-disciplina-id') || '0'), 10);
            if (!id) return;
            open(id, did, container.__mpPreviewOptions || {});
        });
    }

    function open(atividadeId, disciplinaId, options) {
        var id  = parseInt(String(atividadeId || 0), 10);
        var did = parseInt(String(disciplinaId || 0), 10);
        if (!id) return;
        options = options || {};
        previewOpts = options;

        // Resolve metadata local da atividade (se o consumidor providenciar getAtividade).
        var a = null;
        if (typeof options.getAtividade === 'function') {
            try { a = options.getAtividade(id) || null; } catch (e) { a = null; }
        }
        if (!a) {
            a = { id: id, disciplina_id: did, titulo: '' };
        }
        if ((!did || did === 0) && a.disciplina_id != null) {
            did = parseInt(String(a.disciplina_id), 10) || 0;
        }

        previewAtualId     = id;
        previewAtualDiscId = did;

        // Cabeçalho (título + subtítulo customizáveis).
        var tEl = $('atividade-preview-titulo');
        if (tEl) tEl.textContent = String(options.headerTitle || 'Pré-visualizar atividade');
        var sEl = $('atividade-preview-subtitulo');
        if (sEl) sEl.textContent = String(options.headerSubtitle || 'Vê como esta atividade aparece antes de a usar.');

        var nomeEl = $('atividade-preview-nome');
        if (nomeEl) nomeEl.textContent = String(a.titulo || a.nome || 'Sem título');

        renderChips(a, options);
        setPreviewBanner(a.imagem || a.imagem_principal || a.miniatura_atividade || '');
        updateFooter(id, did, options);
        clearError();

        var body = document.querySelector('#atividade-preview-modal .prof-modal-preview__body');
        if (body) body.setAttribute('aria-busy', 'true');

        wireFooterOnce();

        var inst = ensureModalInstance();
        if (inst) inst.show();
        bumpBackdropIfStacked();

        if (previewCache.has(id)) {
            renderPreview(previewCache.get(id), options);
            return;
        }

        showSkeleton(true);

        if (previewAbortCtrl) {
            try { previewAbortCtrl.abort(); } catch (e) { /* ignore */ }
        }
        previewAbortCtrl = (typeof window.AbortController === 'function')
            ? new window.AbortController()
            : null;

        var tkn = token();
        var headers = {
            'Accept': 'application/json',
            'Content-Type': 'application/json'
        };
        if (tkn) headers['Authorization'] = 'Bearer ' + tkn;

        var fetchOpts = {
            method: 'POST',
            headers: headers,
            body: JSON.stringify({ disciplina_id: did, atividade_id: id })
        };
        if (previewAbortCtrl) fetchOpts.signal = previewAbortCtrl.signal;

        fetch(window.location.origin + '/api/v1/atividades/por-disciplina', fetchOpts)
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function (payload) {
                if (previewAtualId !== id) return;
                var data = (payload && payload.data) ? payload.data : payload;
                previewCache.set(id, data);
                renderPreview(data, options);
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') return;
                if (previewAtualId !== id) return;
                showError('Não foi possível carregar a pré-visualização.');
            });
    }

    function close() {
        if (previewModalInstance) {
            try { previewModalInstance.hide(); } catch (e) { /* ignore */ }
        }
    }

    function setDiscMap(map) {
        globalDiscMap = map || {};
    }

    window.MpAtividadePreview = {
        renderEyeButton: renderEyeButton,
        wireEyeButtons:  wireEyeButtons,
        open:            open,
        close:           close,
        setDiscMap:      setDiscMap
    };
})();
