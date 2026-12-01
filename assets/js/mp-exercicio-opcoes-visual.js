/**
 * Suporte visual partilhado: opções imagem (MC/CM) no Aprender e na Revisão.
 */
(function () {
    'use strict';

    var PROTECTED_IMG_SELECTOR = [
        '.page-6-map-image',
        '.revisar-page-6-map-image',
        '.aprender-revisao-surface .revisar-page-6-map-image',
        '.page-3-answer-img',
        '.revisar-page-3-answer-img',
        '.page-7-answer-img',
        '.revisar-page-7-answer-img',
        '.mp-ex-image'
    ].join(', ');

    function getAuthToken() {
        return localStorage.getItem('mini_passageiros_api_key')
            || localStorage.getItem('token')
            || sessionStorage.getItem('mini_passageiros_api_key')
            || sessionStorage.getItem('token')
            || '';
    }

    function isSignedAnexoUrl(url) {
        if (!url) return false;
        try {
            var parsed = new URL(url, window.location.origin);
            return parsed.searchParams.has('sig') && parsed.searchParams.has('exp');
        } catch (_) {
            return false;
        }
    }

    function isProtectedAnexoUrl(url) {
        if (!url) return false;
        if (isSignedAnexoUrl(url)) return false;
        try {
            var parsed = new URL(url, window.location.origin);
            return /\/api\/v1\/crm\/anexos\/arquivo\/\d+$/i.test(parsed.pathname);
        } catch (_) {
            return false;
        }
    }

    function escapeAttr(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;');
    }

    function findMcOpcao(exercicio, letter) {
        var L = String(letter || '').trim().toUpperCase();
        var opcoes = exercicio && exercicio.opcoes;
        if (!Array.isArray(opcoes)) return null;
        for (var i = 0; i < opcoes.length; i++) {
            var o = opcoes[i];
            if (String(o.letra || '').trim().toUpperCase() === L) return o;
        }
        return null;
    }

    function mpIsMcPlaceholderText(texto) {
        var t = String(texto || '').trim();
        if (!t) return true;
        return /^Texto da opção\s+[A-Za-zÀ-ÿ0-9]+\s*(\(como o aluno vê\))?$/i.test(t);
    }

    function mpJoinLettersPt(letters) {
        var arr = (Array.isArray(letters) ? letters : [letters])
            .map(function (l) {
                return String(l || '').trim().toUpperCase();
            })
            .filter(Boolean);
        if (arr.length === 0) return '';
        if (arr.length === 1) return arr[0];
        if (arr.length === 2) return arr[0] + ' e ' + arr[1];
        return arr.slice(0, -1).join(', ') + ' e ' + arr[arr.length - 1];
    }

    /** Rótulo curto para feedback (letra; texto real só em opções só-texto). */
    function mpMcOptionShortLabel(opcao, letter) {
        var L = String(letter || (opcao && opcao.letra) || '').trim().toUpperCase();
        if (!L) return '?';
        if (!opcao) return L;
        var img = String(opcao.imagem_url || '').trim();
        var texto = String(opcao.texto || '').trim();
        if (mpIsMcPlaceholderText(texto)) texto = '';
        if (img) return L;
        if (texto && texto.length <= 56) return L + ' («' + texto + '»)';
        return L;
    }

    function mpFormatMcOptionLabels(exercicio, letters) {
        var arr = Array.isArray(letters) ? letters : [letters];
        return mpJoinLettersPt(
            arr.map(function (l) {
                return mpMcOptionShortLabel(findMcOpcao(exercicio, l), l);
            })
        );
    }

    /**
     * Mensagem de feedback MC / seleção múltipla (Aprender / Revisão).
     * @param {string[]} userLetters
     * @param {string[]} correctLetters
     */
    function mpBuildMcFeedbackMessage(userLetters, correctLetters) {
        var user = Array.isArray(userLetters) ? userLetters : [];
        var correct = Array.isArray(correctLetters) ? correctLetters : [];
        var correctLabel = mpJoinLettersPt(correct);
        var hasMultiple = correct.length > 1;
        var answered = user.length > 0;
        var gotAll =
            answered &&
            correct.length > 0 &&
            user.length === correct.length &&
            user.every(function (l) {
                return correct.indexOf(l) !== -1;
            });

        if (!answered) {
            return hasMultiple
                ? 'Não respondeste. As opções corretas são ' + correctLabel + '.'
                : 'Não respondeste. A opção correta é ' + correctLabel + '.';
        }
        if (gotAll) {
            return 'Muito bem! Resposta correta.';
        }
        return hasMultiple
            ? 'Resposta incorreta. As opções corretas são ' + correctLabel + '.'
            : 'Resposta incorreta. A opção correta é ' + correctLabel + '.';
    }

    function mpCmItemIsImagem(item) {
        var img = String(item && item.imagem_url || '').trim();
        if (!img) return false;
        var tipo = String(item && item.tipo_opcao || 'texto').toLowerCase();
        return tipo !== 'texto';
    }

    function mpCmImageOptionInnerHtml(item) {
        var img = String(item.imagem_url || '').trim();
        return '<span class="page-7-answer-img-wrap revisar-page-7-answer-img-wrap">' +
            '<img class="page-7-answer-img revisar-page-7-answer-img" src="' + escapeAttr(img) + '" alt="Item">' +
            '</span>';
    }

    function mpCmFillImageOptionEl(el, item) {
        if (!el || !item) return false;
        el.textContent = '';

        if (mpCmItemIsImagem(item)) {
            el.classList.add('revisar-page-7-answer-btn-vertical--image');
            if (el.classList.contains('revisar-page-7-list-item')) {
                el.classList.add('revisar-page-7-list-item--image');
            }
            if (el.classList.contains('page-7-answer-btn-multi')) {
                el.classList.add('page-7-answer-btn-multi--image');
            }
            el.innerHTML = mpCmImageOptionInnerHtml(item);
            return true;
        }

        el.classList.remove(
            'revisar-page-7-answer-btn-vertical--image',
            'revisar-page-7-list-item--image',
            'page-7-answer-btn-multi--image',
            'page-7-answer-btn-multi--image-caption',
            'revisar-page-7-answer-btn-vertical--image-caption'
        );
        el.textContent = item.texto || '';
        return false;
    }

    function mpMcOptionIsImage(opcao) {
        var img = String(opcao && opcao.imagem_url || '').trim();
        if (!img) return false;
        var tipo = String(opcao && opcao.tipo_opcao || '').toLowerCase();
        return tipo !== 'texto';
    }

    function mpMcOptionVisibleText(opcao) {
        var textoVis = String(opcao && opcao.texto || '').trim();
        if (mpIsMcPlaceholderText(textoVis)) textoVis = '';
        if (!textoVis) {
            var alt = String(opcao && (opcao.text || opcao.label) || '').trim();
            if (alt && !mpIsMcPlaceholderText(alt)) textoVis = alt;
        }
        return textoVis;
    }

    function mpReadMcOptionTextFromBtn(btn) {
        if (!btn) return '';
        var selectors = [
            '.revisar-page-3-answer-text',
            '.page-3-answer-text',
            '.revisar-page-3-answer-img-caption',
            '.page-3-answer-img-caption'
        ];
        for (var i = 0; i < selectors.length; i++) {
            var el = btn.querySelector(selectors[i]);
            if (!el) continue;
            var v = String(el.textContent || '').trim();
            if (v && !mpIsMcPlaceholderText(v)) return v;
        }
        return '';
    }

    /** Garante texto visível em opções só-texto (Aprender após «Corrigir» / revisão). */
    function mpEnsureMcBtnText(btn, opcao) {
        if (!btn || !opcao || mpMcOptionIsImage(opcao)) return;
        var texto = mpMcOptionVisibleText(opcao);
        if (!texto) return;
        var textEl = btn.querySelector('.revisar-page-3-answer-text, .page-3-answer-text');
        if (textEl) {
            if (!String(textEl.textContent || '').trim()) {
                textEl.textContent = texto;
            }
        }
    }

    function mpReviewItemText(item) {
        if (!item || typeof item !== 'object') return '';
        var raw = String(item.texto ?? item.text ?? item.label ?? '').trim();
        if (!raw || mpIsMcPlaceholderText(raw)) return '';
        return raw;
    }

    function mpMergeCmItemForReview(prev, next) {
        if (!next || typeof next !== 'object') return prev || null;
        if (!prev || typeof prev !== 'object') return Object.assign({}, next);
        var texto = mpReviewItemText(next) || mpReviewItemText(prev);
        var img = String(next.imagem_url || '').trim() || String(prev.imagem_url || '').trim();
        var tipoRaw = String(next.tipo_opcao || prev.tipo_opcao || (img ? 'imagem' : 'texto')).toLowerCase();
        var tipo = tipoRaw === 'texto' ? 'texto' : (img ? 'imagem' : tipoRaw);
        return Object.assign({}, prev, next, {
            id: prev.id != null ? prev.id : next.id,
            texto: texto,
            imagem_url: img || null,
            tipo_opcao: tipo
        });
    }

    function mpMergeCmColunaForReview() {
        var byId = Object.create(null);
        for (var i = 0; i < arguments.length; i++) {
            var arr = arguments[i];
            if (!Array.isArray(arr)) continue;
            arr.forEach(function (item) {
                if (!item || item.id == null) return;
                var id = String(item.id);
                byId[id] = mpMergeCmItemForReview(byId[id], item);
            });
        }
        return Object.keys(byId).map(function (k) { return byId[k]; });
    }

    function mpMergeDragOpcaoForReview(prev, next) {
        if (!next || typeof next !== 'object') return prev || null;
        if (!prev || typeof prev !== 'object') return Object.assign({}, next);
        var texto = mpReviewItemText(next) || mpReviewItemText(prev);
        return Object.assign({}, prev, next, {
            id: prev.id != null ? prev.id : next.id,
            texto: texto
        });
    }

    function mpMergeDragOpcoesForReview() {
        var byId = Object.create(null);
        for (var i = 0; i < arguments.length; i++) {
            var arr = arguments[i];
            if (!Array.isArray(arr)) continue;
            arr.forEach(function (op) {
                if (!op || op.id == null) return;
                var id = String(op.id);
                byId[id] = mpMergeDragOpcaoForReview(byId[id], op);
            });
        }
        return Object.keys(byId).map(function (k) { return byId[k]; });
    }

    function mpMergeLacunaForReview(prev, next) {
        if (!next || typeof next !== 'object') return prev || null;
        if (!prev || typeof prev !== 'object') return Object.assign({}, next);
        var merged = Object.assign({}, prev, next);
        ['palavra', 'resposta_correta', 'texto_antes', 'texto_depois'].forEach(function (key) {
            var v = String(next[key] ?? prev[key] ?? '').trim();
            if (v) merged[key] = next[key] ?? prev[key];
        });
        if (Array.isArray(next.respostas_aceites) && next.respostas_aceites.length) {
            merged.respostas_aceites = next.respostas_aceites;
        } else if (Array.isArray(prev.respostas_aceites) && prev.respostas_aceites.length) {
            merged.respostas_aceites = prev.respostas_aceites;
        }
        if (next.posicao != null) merged.posicao = next.posicao;
        else if (prev.posicao != null) merged.posicao = prev.posicao;
        return merged;
    }

    function mpMergeLacunasForReview() {
        var byKey = Object.create(null);
        for (var i = 0; i < arguments.length; i++) {
            var arr = arguments[i];
            if (!Array.isArray(arr)) continue;
            arr.forEach(function (lac, idx) {
                if (!lac || typeof lac !== 'object') return;
                var key = lac.posicao != null ? 'p:' + lac.posicao : 'i:' + idx;
                byKey[key] = mpMergeLacunaForReview(byKey[key], lac);
            });
        }
        return Object.keys(byKey)
            .sort()
            .map(function (k) { return byKey[k]; })
            .sort(function (a, b) {
                return Number(a.posicao || 0) - Number(b.posicao || 0);
            });
    }

    function mpMergeMcOpcoesForReview() {
        var byLetter = Object.create(null);
        for (var i = 0; i < arguments.length; i++) {
            var arr = arguments[i];
            if (!Array.isArray(arr)) continue;
            arr.forEach(function (op) {
                if (!op || typeof op !== 'object') return;
                var L = String(op.letra || '').trim().toUpperCase();
                if (!L) return;
                var prev = byLetter[L] || {};
                var texto = mpMcOptionVisibleText(op) || mpMcOptionVisibleText(prev);
                var img = String(op.imagem_url || '').trim() || String(prev.imagem_url || '').trim();
                var tipo = String(op.tipo_opcao || prev.tipo_opcao || (img ? 'imagem' : 'texto')).toLowerCase();
                byLetter[L] = Object.assign({}, prev, op, {
                    letra: L,
                    texto: texto,
                    imagem_url: img || null,
                    tipo_opcao: img && tipo !== 'texto' ? 'imagem' : (tipo === 'imagem' && !img ? 'texto' : tipo)
                });
            });
        }
        return Object.keys(byLetter).sort().map(function (L) { return byLetter[L]; });
    }

    function mpFindServerExercise(exercicio) {
        var srvList = (typeof window !== 'undefined' && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios))
            ? window.exerciciosData.exercicios
            : [];
        if (!exercicio || srvList.length === 0) return null;
        var id = exercicio.id != null ? String(exercicio.id) : '';
        if (id) {
            for (var i = 0; i < srvList.length; i++) {
                if (srvList[i] && String(srvList[i].id) === id) return srvList[i];
            }
        }
        var page = exercicio.page != null ? Number(exercicio.page) : NaN;
        if (Number.isFinite(page)) {
            for (var j = 0; j < srvList.length; j++) {
                if (srvList[j] && Number(srvList[j].page) === page) return srvList[j];
            }
        }
        return null;
    }

    /** Junta payload slim (cache) com dados completos do servidor — revisão e paridade Aprender. */
    function mpEnrichExercisePayload(exercicio) {
        if (!exercicio || typeof exercicio !== 'object') return exercicio;
        var srv = mpFindServerExercise(exercicio);
        if (!srv) return exercicio;
        var tipo = String(exercicio.tipo || exercicio.tipo_exercicio || srv.tipo || '').toLowerCase();
        var merged = Object.assign({}, srv, exercicio);
        merged.tipo = merged.tipo || srv.tipo;

        if (tipo === 'multiple_choice' || tipo === 'multiple_selection') {
            merged.opcoes = mpMergeMcOpcoesForReview(srv.opcoes, exercicio.opcoes);
            if (tipo === 'multiple_selection') {
                merged.respostas_corretas = exercicio.respostas_corretas ?? srv.respostas_corretas ?? exercicio.resposta_correta ?? srv.resposta_correta;
            }
        } else if (tipo === 'column_matching') {
            merged.coluna_esquerda = mpMergeCmColunaForReview(srv.coluna_esquerda, exercicio.coluna_esquerda);
            merged.coluna_direita = mpMergeCmColunaForReview(srv.coluna_direita, exercicio.coluna_direita);
            merged.relacionamentos_corretos = exercicio.relacionamentos_corretos || srv.relacionamentos_corretos || merged.relacionamentos_corretos;
        } else if (tipo === 'drag_order') {
            merged.opcoes = mpMergeDragOpcoesForReview(srv.opcoes, exercicio.opcoes);
            merged.ordem_correta = exercicio.ordem_correta || srv.ordem_correta || merged.ordem_correta;
        } else if (tipo === 'text_input' || tipo === 'fill_blanks') {
            merged.lacunas = mpMergeLacunasForReview(srv.lacunas, exercicio.lacunas);
            if (tipo === 'fill_blanks') {
                merged.frase = String(exercicio.frase || srv.frase || merged.frase || '').trim() || merged.frase;
                merged.palavras_opcoes = exercicio.palavras_opcoes || srv.palavras_opcoes || merged.palavras_opcoes;
            }
        } else if (tipo === 'map_drag' || tipo === 'image_multi_points') {
            if (exercicio.coordenada_correta != null && exercicio.coordenada_correta !== '') {
                merged.coordenada_correta = exercicio.coordenada_correta;
            } else if (srv.coordenada_correta != null) {
                merged.coordenada_correta = srv.coordenada_correta;
            }
        } else if (tipo === 'true_false') {
            if (exercicio.resposta_correta !== undefined) merged.resposta_correta = exercicio.resposta_correta;
            else if (srv.resposta_correta !== undefined) merged.resposta_correta = srv.resposta_correta;
        }

        if (!merged.titulo && srv.titulo) merged.titulo = srv.titulo;
        if (!merged.descricao && srv.descricao) merged.descricao = srv.descricao;
        if (!merged.imagem_url && srv.imagem_url) merged.imagem_url = srv.imagem_url;

        return merged;
    }

    function mpMcOptionDomParts(opcao) {
        var letra = opcao.letra;
        var mcImg = mpMcOptionIsImage(opcao) ? String(opcao.imagem_url || '').trim() : '';
        var textoVis = mpMcOptionVisibleText(opcao);
        var alt = textoVis || ('Opção ' + letra);
        if (mcImg) {
            var expandBtn = typeof window.mpMcOptionExpandBtnHtml === 'function'
                ? window.mpMcOptionExpandBtnHtml()
                : '';
            var captionClass = textoVis ? ' revisar-page-3-answer-btn--image-caption' : '';
            var captionHtml = textoVis
                ? '<span class="revisar-page-3-answer-img-caption">' + escapeAttr(textoVis) + '</span>'
                : '';
            return {
                classSuffix: ' revisar-page-3-answer-btn--image' + captionClass,
                innerHtml:
                    '<span class="revisar-page-3-answer-row">' +
                    '<span class="revisar-page-3-answer-img-wrap">' +
                    '<img class="revisar-page-3-answer-img" src="' + escapeAttr(mcImg) + '" alt="' + escapeAttr(alt) + '">' +
                    expandBtn +
                    '<span class="revisar-page-3-answer-img-meta">' +
                    '<span class="revisar-page-3-answer-letter">' + escapeAttr(letra) + '.</span>' +
                    captionHtml +
                    '</span>' +
                    '</span>' +
                    '</span>'
            };
        }
        return {
            classSuffix: '',
            innerHtml:
                '<span class="revisar-page-3-answer-row">' +
                '<span class="revisar-page-3-answer-letter">' + escapeAttr(letra) + '.</span>' +
                '<span class="revisar-page-3-answer-text">' + escapeAttr(textoVis) + '</span>' +
                '</span>'
        };
    }

    async function hydrateProtectedExerciseImages(root) {
        var scope = root && root.querySelectorAll ? root : document;
        var token = getAuthToken();
        if (!token) return;

        var imgs = Array.from(scope.querySelectorAll(PROTECTED_IMG_SELECTOR));
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            var rawSrc = (img.getAttribute('src') || '').trim();
            if (!rawSrc || !isProtectedAnexoUrl(rawSrc)) continue;
            if (img.dataset.authHydrated === '1') continue;

            try {
                var absoluteSrc = new URL(rawSrc, window.location.origin).toString();
                var response = await fetch(absoluteSrc, {
                    headers: { Authorization: 'Bearer ' + token }
                });
                if (!response.ok) {
                    if (window.MpAprenderInspector) {
                        window.MpAprenderInspector.recordOutroPedido('imagem_protegida_http', {
                            url: absoluteSrc,
                            httpStatus: response.status,
                            statusText: response.statusText
                        });
                    }
                    continue;
                }
                var blob = await response.blob();
                img.src = URL.createObjectURL(blob);
                img.dataset.authHydrated = '1';
            } catch (error) {
                if (window.MpAprenderInspector) {
                    window.MpAprenderInspector.recordOutroPedido('imagem_protegida_excecao', {
                        url: rawSrc,
                        mensagem: error && error.message ? error.message : String(error)
                    });
                }
            }
        }
    }

    window.mpHydrateProtectedExerciseImages = hydrateProtectedExerciseImages;
    window.mpFormatMcOptionLabels = mpFormatMcOptionLabels;
    window.mpBuildMcFeedbackMessage = mpBuildMcFeedbackMessage;
    window.mpJoinLettersPt = mpJoinLettersPt;
    window.mpReadMcOptionTextFromBtn = mpReadMcOptionTextFromBtn;
    window.mpEnsureMcBtnText = mpEnsureMcBtnText;
    window.mpMcOptionIsImage = mpMcOptionIsImage;
    window.mpMcOptionVisibleText = mpMcOptionVisibleText;
    window.mpMergeMcOpcoesForReview = mpMergeMcOpcoesForReview;
    window.mpMergeCmColunaForReview = mpMergeCmColunaForReview;
    window.mpMergeDragOpcoesForReview = mpMergeDragOpcoesForReview;
    window.mpMergeLacunasForReview = mpMergeLacunasForReview;
    window.mpEnrichExercisePayload = mpEnrichExercisePayload;
    window.mpMcOptionDomParts = mpMcOptionDomParts;
    window.mpCmFillImageOptionEl = mpCmFillImageOptionEl;
    window.mpCmItemIsImagem = mpCmItemIsImagem;
    window.mpIsProtectedAnexoUrl = isProtectedAnexoUrl;
})();
