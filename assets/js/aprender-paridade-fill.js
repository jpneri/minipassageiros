/**
 * Preenche .aprender-revisao-surface no Aprender: só texto de feedback (abelha + balão), sem duplicar a UI do exercício.
 * Usado só no modo Aprender; praticar não carrega este ficheiro.
 */
(function () {
    'use strict';

    function parseImagePoints(raw, depth) {
        depth = depth || 0;
        if (depth > 3 || raw == null) return [];
        if (typeof raw === 'string') {
            const text = raw.trim();
            if (!text || text === '[]' || text === '{}') return [];
            try {
                const parsed = JSON.parse(text);
                const out = parseImagePoints(parsed, depth + 1);
                if (out.length > 0) return out;
            } catch (_) {
                return [];
            }
            return [];
        }
        if (Array.isArray(raw)) {
            const out = [];
            for (let i = 0; i < raw.length; i++) {
                const pt = raw[i];
                if (Array.isArray(pt) && pt.length >= 2) {
                    const x = Number(pt[0]);
                    const y = Number(pt[1]);
                    if (Number.isFinite(x) && Number.isFinite(y)) out.push({ x, y });
                    continue;
                }
                if (pt && typeof pt === 'object') {
                    const x = Number(pt.x ?? pt.X ?? pt[0]);
                    const y = Number(pt.y ?? pt.Y ?? pt[1]);
                    if (Number.isFinite(x) && Number.isFinite(y)) out.push({ x, y });
                }
            }
            return out;
        }
        if (typeof raw === 'object') {
            if (Array.isArray(raw.points)) return parseImagePoints(raw.points, depth + 1);
            if (Array.isArray(raw.coordenadas)) return parseImagePoints(raw.coordenadas, depth + 1);
            if (raw.coordenadas_json != null) return parseImagePoints(raw.coordenadas_json, depth + 1);
            const x = Number(raw.x ?? raw.X);
            const y = Number(raw.y ?? raw.Y);
            if (Number.isFinite(x) && Number.isFinite(y)) return [{ x, y }];
        }
        return [];
    }

    function pickAnswerRawFromResponseRow(row) {
        if (!row || typeof row !== 'object') return undefined;
        const coordCandidates = [row.coordenadas_json, row.coordenadas, row.resposta];
        for (let i = 0; i < coordCandidates.length; i++) {
            const c = coordCandidates[i];
            if (parseImagePoints(c).length > 0) return c;
        }
        return row.resposta_escolha ?? row.resposta ?? row.answer ?? row.letra ?? row.valor ?? undefined;
    }

    function mpAnswersByPageFlat(answersByPage) {
        if (!answersByPage || typeof answersByPage !== 'object' || Array.isArray(answersByPage)) {
            return {};
        }
        const out = {};
        Object.keys(answersByPage).forEach((k) => {
            if (k === 'byPage' || k === 'byExerciseId') return;
            out[k] = answersByPage[k];
        });
        if (answersByPage.byPage && typeof answersByPage.byPage === 'object') {
            Object.assign(out, answersByPage.byPage);
        }
        return out;
    }

    function resolveImageMultiUserRaw(page, exIdKey, nestedByPage, userAnswers) {
        const flatUa = mpAnswersByPageFlat(userAnswers);
        const candidates = [];
        candidates.push(flatUa[page], flatUa[String(page)], nestedByPage);
        if (exIdKey) {
            candidates.push(userAnswers[exIdKey], userAnswers[Number(exIdKey)]);
        }
        let fallback = undefined;
        for (let i = 0; i < candidates.length; i++) {
            const c = candidates[i];
            if (c === undefined || c === null) continue;
            if (fallback === undefined) fallback = c;
            if (parseImagePoints(c).length > 0) return c;
        }
        return fallback;
    }

    function imageMultiNormToCover(fx, fy, w, h, nw, nh) {
        if (!nw || !nh) return null;
        const s = Math.max(w / nw, h / nh);
        const ox = (w - nw * s) / 2;
        const oy = (h - nh * s) / 2;
        return { x: fx * nw * s + ox, y: fy * nh * s + oy };
    }

    function projectReviewPointToContainer(point, mapContainer, mapImage) {
        const x = Number(point && point.x);
        const y = Number(point && point.y);
        if (!Number.isFinite(x) || !Number.isFinite(y)) return null;
        const cRect = mapContainer.getBoundingClientRect();
        const imgRect = mapImage.getBoundingClientRect();
        const imgLeft = imgRect.left - cRect.left;
        const imgTop = imgRect.top - cRect.top;
        const imgW = imgRect.width || cRect.width;
        const imgH = imgRect.height || cRect.height;
        if (x >= 0 && x <= 1.0001 && y >= 0 && y <= 1.0001) {
            const nw = Number(mapImage.naturalWidth) || 0;
            const nh = Number(mapImage.naturalHeight) || 0;
            if (nw > 0 && nh > 0) {
                const pos = imageMultiNormToCover(x, y, imgW, imgH, nw, nh);
                if (pos) return { left: imgLeft + pos.x, top: imgTop + pos.y };
            }
            return null;
        }
        if (x >= 0 && x <= imgW + 1 && y >= 0 && y <= imgH + 1) {
            return { left: imgLeft + x, top: imgTop + y };
        }
        return { left: x, top: y };
    }

    function reviewMarkerDefaultMessage(kind) {
        if (kind === 'matched') return 'Marcou este ponto corretamente.';
        if (kind === 'correct_missed') return 'Devia ter marcado aqui.';
        if (kind === 'wrong_user') return 'Marcou no local incorreto.';
        if (kind === 'expected') return 'Este é o local correto da resposta.';
        return '';
    }

    function setReviewMarkerTipOpenClass(marker, open) {
        if (!marker) return;
        marker.classList.toggle('revisar-page-6-map-marker--tip-open', !!open);
    }

    function bindReviewMapMarkerTips(marker, card, mapContainer) {
        if (!marker || !card || !mapContainer) return;
        let hideTimer = null;
        let pinned = false;
        function showCard() {
            if (hideTimer) {
                clearTimeout(hideTimer);
                hideTimer = null;
            }
            card.classList.add('revisar-page-6-map-marker-card--visible');
            setReviewMarkerTipOpenClass(marker, true);
        }
        function hideCardNow() {
            if (hideTimer) {
                clearTimeout(hideTimer);
                hideTimer = null;
            }
            card.classList.remove('revisar-page-6-map-marker-card--visible');
            setReviewMarkerTipOpenClass(marker, false);
        }
        function scheduleHide() {
            if (pinned) return;
            hideTimer = setTimeout(function () {
                card.classList.remove('revisar-page-6-map-marker-card--visible');
                setReviewMarkerTipOpenClass(marker, false);
                hideTimer = null;
            }, 160);
        }
        function closeAllOtherTips() {
            mapContainer.querySelectorAll('.revisar-page-6-map-marker--interactive').forEach(function (m) {
                if (m === marker) return;
                m._reviewTipPinned = false;
                const c = m.querySelector('.revisar-page-6-map-marker-card');
                if (c) c.classList.remove('revisar-page-6-map-marker-card--visible');
                setReviewMarkerTipOpenClass(m, false);
            });
        }
        marker.addEventListener('mouseenter', showCard);
        marker.addEventListener('mouseleave', scheduleHide);
        card.addEventListener('mouseenter', showCard);
        card.addEventListener('mouseleave', scheduleHide);
        function stopTipBubble(e) {
            e.stopPropagation();
        }
        card.addEventListener('click', stopTipBubble);
        card.addEventListener('pointerup', stopTipBubble);
        /* pointerup: funciona bem em tablet; evita depender só de click + inert bloqueava interação no live layer */
        marker.addEventListener('pointerup', function (e) {
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            e.stopPropagation();
            closeAllOtherTips();
            pinned = !pinned;
            marker._reviewTipPinned = pinned;
            if (pinned) showCard();
            else hideCardNow();
        });
        /* O click após pointerup não pode ir ao mapContainer (fecha todos os tooltips) */
        marker.addEventListener('click', function (e) {
            e.stopPropagation();
        });
        if (!mapContainer._mpReviewTipBackdrop) {
            mapContainer._mpReviewTipBackdrop = true;
            mapContainer.addEventListener('click', function () {
                mapContainer.querySelectorAll('.revisar-page-6-map-marker--interactive').forEach(function (m) {
                    m._reviewTipPinned = false;
                    const c = m.querySelector('.revisar-page-6-map-marker-card');
                    if (c) c.classList.remove('revisar-page-6-map-marker-card--visible');
                    setReviewMarkerTipOpenClass(m, false);
                });
            });
        }
    }

    function appendReviewMarker(mountEl, left, top, kind, tipOpts, tipHitArea) {
        const k = (kind === 'expected' || kind === 'wrong_user' || kind === 'correct_missed') ? kind : 'matched';
        const o = tipOpts || {};
        const marker = document.createElement('div');
        const classByKind = {
            matched: 'revisar-page-6-map-marker revisar-page-6-map-marker-correct',
            correct_missed: 'revisar-page-6-map-marker revisar-page-6-map-marker-correct-missed',
            expected: 'revisar-page-6-map-marker revisar-page-6-map-marker-expected',
            wrong_user: 'revisar-page-6-map-marker revisar-page-6-map-marker-incorrect',
        };
        marker.className = (classByKind[k] || classByKind.matched) + ' revisar-page-6-map-marker--interactive';
        marker.style.position = 'absolute';
        marker.style.left = left + 'px';
        marker.style.top = top + 'px';
        marker.style.transform = 'translate(-50%, -50%)';
        const msg = (o.message != null && String(o.message).trim() !== '')
            ? String(o.message).trim()
            : reviewMarkerDefaultMessage(k);
        const card = document.createElement('div');
        card.className = 'revisar-page-6-map-marker-card';
        const cardText = document.createElement('span');
        cardText.className = 'revisar-page-6-map-marker-card-text';
        cardText.textContent = msg;
        card.appendChild(cardText);
        marker.appendChild(card);
        const iconWrap = document.createElement('span');
        iconWrap.className = 'revisar-page-6-map-marker-icon';
        if (k === 'matched' || k === 'correct_missed') {
            iconWrap.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>';
        } else if (k === 'expected') {
            iconWrap.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.2"><circle cx="12" cy="12" r="4"/><circle cx="12" cy="12" r="9" stroke-opacity="0.85"/></svg>';
        } else {
            iconWrap.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><polygon fill="white" points="20 9 18 9 16 15 14 9 12 9 14.75 16 12 23 14 23 16 17 18 23 20 23 17.25 16 20 9"/></svg>';
        }
        marker.appendChild(iconWrap);
        mountEl.appendChild(marker);
        bindReviewMapMarkerTips(marker, card, tipHitArea || mountEl);
    }

    function mpParidadeClearLiveCorrectionOnePage(pageEl) {
        if (!pageEl) return;
        var dragReview = pageEl.querySelector('.mp-aprender-drag-review-wrap');
        if (dragReview) {
            dragReview.style.display = 'none';
            var c5 = dragReview.querySelector('.revisar-page-5-correct-answers');
            var u5 = dragReview.querySelector('.revisar-page-5-user-answers');
            if (c5) c5.innerHTML = '';
            if (u5) u5.innerHTML = '';
        }
        var playVert5 = pageEl.querySelector('.page-5-answers-vertical');
        if (playVert5) playVert5.style.display = '';

        var matchReview = pageEl.querySelector('.mp-aprender-column-match-review-wrap');
        if (matchReview) {
            matchReview.style.display = 'none';
            var leftList = matchReview.querySelector('.revisar-page-7-left-list');
            if (leftList) leftList.innerHTML = '';
            matchReview.querySelectorAll('.revisar-page-7-comparison-container .revisar-page-7-answers-vertical').forEach(function (col) {
                col.innerHTML = '';
            });
        }
        var grid7 = pageEl.querySelector('.page-7-answers-multi-grid');
        if (grid7) grid7.style.display = '';

        pageEl.querySelectorAll('.revisar-page-6-map-marker').forEach(function (m) { m.remove(); });
        pageEl.querySelectorAll('.revisar-page-6-regions-svg').forEach(function (s) { s.remove(); });
        pageEl.querySelectorAll('.page-3-answer-btn').forEach(function (btn) {
            btn.classList.remove('revisar-page-3-answer-correct', 'revisar-page-3-answer-gabarito', 'revisar-page-3-answer-incorrect');
        });
        var tfWrap = pageEl.querySelector('.page-4-true-false-buttons');
        if (tfWrap) {
            var t = tfWrap.querySelector('.page-4-true-btn');
            var f = tfWrap.querySelector('.page-4-false-btn');
            if (t) {
                t.style.display = '';
                t.classList.remove('revisar-page-4-true-selected');
            }
            if (f) {
                f.style.display = '';
                f.classList.remove('revisar-page-4-false-selected');
            }
        }
        pageEl.querySelectorAll('.page-5-answer-btn-vertical').forEach(function (btn) {
            btn.classList.remove('revisar-page-5-answer-correct', 'revisar-page-5-answer-incorrect');
            var p = btn.querySelector('svg path');
            if (p) p.setAttribute('fill', '#6B7280');
        });
        pageEl.querySelectorAll('.page-7-answer-btn-multi').forEach(function (btn) {
            btn.classList.remove('revisar-page-7-match-correct', 'revisar-page-7-match-incorrect');
        });
        pageEl.querySelectorAll('.mp-aprender-page8-correction-wrap').forEach(function (w) { w.remove(); });
        pageEl.querySelectorAll('.page-8-fill-input').forEach(function (inp) {
            inp.classList.remove('revisar-page-8-input-correct', 'revisar-page-8-input-incorrect');
            inp.style.display = '';
        });
        pageEl.querySelectorAll('.page-9-lacuna').forEach(function (lac) {
            var wrap = lac.querySelector('.mp-aprender-page9-correction-wrap');
            if (wrap) wrap.remove();
            var r = lac.getAttribute('data-mp-page9-restore');
            if (r !== null) {
                lac.textContent = r;
                lac.removeAttribute('data-mp-page9-restore');
            }
            lac.classList.remove(
                'revisar-page-9-lacuna-correct',
                'revisar-page-9-lacuna-incorrect',
                'mp-aprender-page9-lacuna-shows-correction'
            );
        });
        pageEl.querySelectorAll('.page-9-word-option-btn').forEach(function (btn) {
            btn.classList.remove('revisar-page-9-option-wrong-pick');
        });
        delete pageEl._mpAprenderParidadeMapRedraw;
    }

    window.mpClearAprenderParidadeLiveCorrectionVisuals = function (pageEl) {
        if (pageEl) {
            mpParidadeClearLiveCorrectionOnePage(pageEl);
            return;
        }
        document.querySelectorAll('.page[data-page-num]').forEach(mpParidadeClearLiveCorrectionOnePage);
    };

    window.mpApplyAprenderParidadeLiveCorrectionVisuals = function (pageEl, exercicio, page, userAnswers, normalizeLetterList) {
        if (!pageEl || !exercicio) return;
        if (typeof window.mpEnrichExercisePayload === 'function') {
            exercicio = window.mpEnrichExercisePayload(exercicio);
        }
        var live = pageEl.querySelector('.aprender-live-layer');
        if (!live || !live.classList.contains('aprender-live-layer--behind-feedback')) return;
        mpParidadeClearLiveCorrectionOnePage(pageEl);
        var tipo = exercicio.tipo || '';
        var norm = typeof normalizeLetterList === 'function' ? normalizeLetterList : function () { return []; };

        if (tipo === 'multiple_choice' || tipo === 'multiple_selection') {
            var correctSource = tipo === 'multiple_selection'
                ? (exercicio.respostas_corretas ?? exercicio.resposta_correta)
                : exercicio.resposta_correta;
            var correctLetters = norm(correctSource);
            var rawUser = userAnswers[page] ?? userAnswers[String(page)];
            var userLetters = norm(rawUser);
            var userGotAll = correctLetters.length > 0
                && userLetters.length === correctLetters.length
                && userLetters.every(function (l) { return correctLetters.indexOf(l) !== -1; });
            var opcoes = exercicio.opcoes || [];
            pageEl.querySelectorAll('.page-3-answer-btn').forEach(function (btn) {
                var letter = String(btn.getAttribute('data-answer') || '').trim().toUpperCase();
                var isCorrect = correctLetters.indexOf(letter) !== -1;
                var isUser = userLetters.indexOf(letter) !== -1;
                btn.classList.remove(
                    'revisar-page-3-answer-correct',
                    'revisar-page-3-answer-gabarito',
                    'revisar-page-3-answer-incorrect',
                    'selected'
                );
                if (isCorrect) {
                    if (userLetters.length === 0) {
                        btn.classList.add('revisar-page-3-answer-gabarito');
                    } else {
                        btn.classList.add('revisar-page-3-answer-correct');
                    }
                } else if (isUser && !userGotAll) {
                    btn.classList.add('revisar-page-3-answer-incorrect');
                }
                if (typeof window.mpEnsureMcBtnText === 'function' && letter) {
                    var opcao = null;
                    for (var oi = 0; oi < opcoes.length; oi++) {
                        if (String(opcoes[oi].letra || '').trim().toUpperCase() === letter) {
                            opcao = opcoes[oi];
                            break;
                        }
                    }
                    if (!opcao || !window.mpMcOptionVisibleText || !window.mpMcOptionVisibleText(opcao)) {
                        var domText = typeof window.mpReadMcOptionTextFromBtn === 'function'
                            ? window.mpReadMcOptionTextFromBtn(btn)
                            : '';
                        if (domText) {
                            opcao = { letra: letter, texto: domText, tipo_opcao: 'texto' };
                        }
                    }
                    window.mpEnsureMcBtnText(btn, opcao);
                }
            });
            return;
        }

        if (tipo === 'true_false') {
            var rc = exercicio.resposta_correta;
            var correctAns = (rc === true || rc === 'true' || rc === 1 || rc === '1') ? 'true' : 'false';
            var ua = userAnswers[page];
            var userAns = ua === true || ua === 'true' || ua === 1 || ua === '1' ? 'true'
                : (ua === false || ua === 'false' || ua === 0 || ua === '0' ? 'false' : String(ua || ''));
            var wrap = pageEl.querySelector('.page-4-true-false-buttons');
            var trueBtn = pageEl.querySelector('.page-4-true-btn');
            var falseBtn = pageEl.querySelector('.page-4-false-btn');
            if (!wrap || !trueBtn || !falseBtn) return;
            trueBtn.classList.remove('revisar-page-4-true-selected');
            falseBtn.classList.remove('revisar-page-4-false-selected');
            if (userAns === 'true') {
                falseBtn.style.display = 'none';
                trueBtn.style.display = '';
                trueBtn.classList.add('revisar-page-4-true-selected');
            } else if (userAns === 'false') {
                trueBtn.style.display = 'none';
                falseBtn.style.display = '';
                falseBtn.classList.add('revisar-page-4-false-selected');
            } else if (correctAns === 'true') {
                falseBtn.style.display = 'none';
                trueBtn.style.display = '';
                trueBtn.classList.add('revisar-page-4-true-selected');
            } else {
                trueBtn.style.display = 'none';
                falseBtn.style.display = '';
                falseBtn.classList.add('revisar-page-4-false-selected');
            }
            return;
        }

        if (tipo === 'drag_order') {
            var section = pageEl.querySelector('.page-5-question-section');
            var playCol = pageEl.querySelector('.page-5-answers-vertical');
            var opcoes = exercicio.opcoes;
            var correctOrder = exercicio.ordem_correta || [];
            if (!section || !playCol || !opcoes || !opcoes.length) return;

            var wrap = section.querySelector('.mp-aprender-drag-review-wrap');
            if (!wrap) {
                wrap = document.createElement('div');
                wrap.className = 'mp-aprender-drag-review-wrap';
                wrap.style.display = 'none';
                wrap.innerHTML =
                    '<div class="revisar-page-5-comparison-container">' +
                    '<div class="revisar-page-5-answer-column">' +
                    '<h3 class="revisar-page-5-column-title">Resposta Certa:</h3>' +
                    '<div class="revisar-page-5-answers-vertical revisar-page-5-correct-answers"></div>' +
                    '</div>' +
                    '<div class="revisar-page-5-answer-column">' +
                    '<h3 class="revisar-page-5-column-title">Sua Resposta:</h3>' +
                    '<div class="revisar-page-5-answers-vertical revisar-page-5-user-answers"></div>' +
                    '</div>' +
                    '</div>';
                playCol.parentNode.insertBefore(wrap, playCol.nextSibling);
            }

            var correctAnswersContainer = wrap.querySelector('.revisar-page-5-correct-answers');
            var userAnswersContainer = wrap.querySelector('.revisar-page-5-user-answers');
            if (!correctAnswersContainer || !userAnswersContainer) return;

            function findOpcao(id) {
                var sid = String(id);
                for (var i = 0; i < opcoes.length; i++) {
                    if (String(opcoes[i].id) === sid) return opcoes[i];
                }
                return null;
            }

            function appendDragRow(container, opcao, classSuffix, pathFill) {
                if (!container || !opcao) return;
                var row = document.createElement('div');
                row.className = 'revisar-page-5-answer-btn-vertical' + (classSuffix ? ' ' + classSuffix : '');
                row.style.pointerEvents = 'none';
                row.style.cursor = 'default';
                row.innerHTML =
                    '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="6" viewBox="0 0 14 6" fill="none">' +
                    '<path d="M1 4C0.446875 4 0 4.44688 0 5C0 5.55312 0.446875 6 1 6H13C13.5531 6 14 5.55312 14 5C14 4.44688 13.5531 4 13 4H1ZM1 0C0.446875 0 0 0.446875 0 1C0 1.55313 0.446875 2 1 2H13C13.5531 2 14 1.55313 14 1C14 0.446875 13.5531 0 13 0H1Z" fill="' +
                    pathFill +
                    '"></path></svg>' +
                    '<span class="revisar-page-5-answer-text"></span>';
                row.querySelector('.revisar-page-5-answer-text').textContent = opcao.texto || '';
                container.appendChild(row);
            }

            correctAnswersContainer.innerHTML = '';
            userAnswersContainer.innerHTML = '';
            correctOrder.forEach(function (id) {
                var o = findOpcao(id);
                if (o) appendDragRow(correctAnswersContainer, o, 'revisar-page-5-answer-correct', '#10B981');
            });

            var userOrder = userAnswers[page] || [];
            if (Array.isArray(userOrder) && userOrder.length > 0) {
                userOrder.forEach(function (id) {
                    var opcao = findOpcao(id);
                    if (!opcao) return;
                    function indexInOrder(arr, x) {
                        var sx = String(x);
                        for (var j = 0; j < arr.length; j++) {
                            if (String(arr[j]) === sx) return j;
                        }
                        return -1;
                    }
                    var correctIndex = indexInOrder(correctOrder, id);
                    var userIndex = indexInOrder(userOrder, id);
                    var isItemCorrect = correctIndex === userIndex;
                    appendDragRow(
                        userAnswersContainer,
                        opcao,
                        isItemCorrect ? 'revisar-page-5-answer-correct' : 'revisar-page-5-answer-incorrect',
                        isItemCorrect ? '#10B981' : '#EF4444'
                    );
                });
            }

            playCol.style.display = 'none';
            wrap.style.display = '';
            return;
        }

        if (tipo === 'column_matching') {
            function fillCmReviewEl(el, item) {
                if (!el || !item) return;
                if (typeof window.mpCmFillImageOptionEl === 'function') {
                    window.mpCmFillImageOptionEl(el, item);
                    return;
                }
                el.textContent = item.texto || '';
            }

            var colL = exercicio.coluna_esquerda;
            var colR = exercicio.coluna_direita;
            var rels = userAnswers[page] || [];
            var correctRels = exercicio.relacionamentos_corretos || [];
            var correctMap = {};
            correctRels.forEach(function (rel) {
                correctMap[String(rel.esquerda)] = String(rel.direita);
            });
            var userMap = {};
            if (Array.isArray(rels)) {
                rels.forEach(function (rel) {
                    userMap[String(rel.esquerda)] = String(rel.direita);
                });
            }

            function attrQuote(v) {
                return String(v).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
            }

            if (!Array.isArray(colL) || !Array.isArray(colR) || colL.length === 0) {
                pageEl.querySelectorAll('.page-7-answer-btn-multi').forEach(function (btn) {
                    btn.classList.remove('revisar-page-7-match-correct', 'revisar-page-7-match-incorrect');
                });
                Object.keys(userMap).forEach(function (leftId) {
                    var rightId = userMap[leftId];
                    var ok = correctMap[leftId] === rightId;
                    var leftBtn = pageEl.querySelector(
                        '.page-7-answer-btn-multi[data-column="left"][data-answer="' + attrQuote(leftId) + '"]'
                    );
                    var rightBtn = pageEl.querySelector(
                        '.page-7-answer-btn-multi[data-column="right"][data-answer="' + attrQuote(rightId) + '"]'
                    );
                    var cls = ok ? 'revisar-page-7-match-correct' : 'revisar-page-7-match-incorrect';
                    if (leftBtn) leftBtn.classList.add(cls);
                    if (rightBtn) rightBtn.classList.add(cls);
                });
                return;
            }

            var qSection = pageEl.querySelector('.page-7-question-section');
            var grid = pageEl.querySelector('.page-7-answers-multi-grid');
            if (!qSection || !grid) return;

            var mwrap = qSection.querySelector('.mp-aprender-column-match-review-wrap');
            if (!mwrap) {
                mwrap = document.createElement('div');
                mwrap.className = 'mp-aprender-column-match-review-wrap';
                mwrap.style.display = 'none';
                mwrap.innerHTML =
                    '<div class="revisar-page-7-matching-container">' +
                    '<div class="revisar-page-7-left-list"></div>' +
                    '<div class="revisar-page-7-comparison-container">' +
                    '<div class="revisar-page-7-answer-column">' +
                    '<h3 class="revisar-page-7-column-title">Resposta Certa:</h3>' +
                    '<div class="revisar-page-7-answers-vertical"></div>' +
                    '</div>' +
                    '<div class="revisar-page-7-answer-column">' +
                    '<h3 class="revisar-page-7-column-title">Sua Resposta:</h3>' +
                    '<div class="revisar-page-7-answers-vertical"></div>' +
                    '</div>' +
                    '</div>' +
                    '</div>';
                grid.parentNode.insertBefore(mwrap, grid.nextSibling);
            }

            var leftList = mwrap.querySelector('.revisar-page-7-left-list');
            var answerCols = mwrap.querySelectorAll('.revisar-page-7-comparison-container .revisar-page-7-answer-column .revisar-page-7-answers-vertical');
            var correctAnswersContainer = answerCols[0];
            var userAnswersContainer = answerCols[1];
            if (!leftList || !correctAnswersContainer || !userAnswersContainer) return;

            leftList.innerHTML = '';
            correctAnswersContainer.innerHTML = '';
            userAnswersContainer.innerHTML = '';

            colL.forEach(function (leftItem) {
                var li = document.createElement('div');
                li.className = 'revisar-page-7-list-item';
                fillCmReviewEl(li, leftItem);
                leftList.appendChild(li);
            });

            colL.forEach(function (leftItem) {
                var rightId = correctMap[String(leftItem.id)];
                var rightItem = colR.find(function (item) { return String(item.id) === String(rightId); });
                if (rightItem) {
                    var btn = document.createElement('div');
                    btn.className = 'revisar-page-7-answer-btn-vertical revisar-page-7-answer-correct';
                    fillCmReviewEl(btn, rightItem);
                    btn.style.pointerEvents = 'none';
                    btn.style.cursor = 'default';
                    correctAnswersContainer.appendChild(btn);
                }
            });

            colL.forEach(function (leftItem) {
                var userRightId = userMap[String(leftItem.id)];
                var correctRightId = correctMap[String(leftItem.id)];
                if (userRightId) {
                    var rightItem = colR.find(function (item) { return String(item.id) === String(userRightId); });
                    if (rightItem) {
                        var btn2 = document.createElement('div');
                        var isCorrect = String(userRightId) === String(correctRightId);
                        btn2.className = 'revisar-page-7-answer-btn-vertical ' + (isCorrect ? 'revisar-page-7-answer-correct' : 'revisar-page-7-answer-incorrect');
                        fillCmReviewEl(btn2, rightItem);
                        btn2.style.pointerEvents = 'none';
                        btn2.style.cursor = 'default';
                        userAnswersContainer.appendChild(btn2);
                    }
                } else {
                    var emptyBtn = document.createElement('div');
                    emptyBtn.className = 'revisar-page-7-answer-btn-vertical revisar-page-7-answer-incorrect';
                    emptyBtn.textContent = '-';
                    emptyBtn.style.pointerEvents = 'none';
                    emptyBtn.style.cursor = 'default';
                    userAnswersContainer.appendChild(emptyBtn);
                }
            });

            grid.style.display = 'none';
            mwrap.style.display = '';
            if (typeof window.mpHydrateProtectedExerciseImages === 'function') {
                window.mpHydrateProtectedExerciseImages(mwrap);
            }
            return;
        }

        if (tipo === 'text_input') {
            var lacunas = exercicio.lacunas || [];
            var userArr = userAnswers[page] || [];
            var inputs = pageEl.querySelectorAll('.page-8-fill-input');
            lacunas.forEach(function (lac, index) {
                var inp = inputs[index];
                if (!inp) return;
                var correctAnswer = String(lac.resposta_correta || '').trim();
                var correctLower = correctAnswer.toLowerCase();
                var userAnswer = String(
                    userArr[index] !== undefined && userArr[index] !== null ? userArr[index] : inp.value
                ).trim();
                var userLower = userAnswer.toLowerCase();
                inp.classList.remove('revisar-page-8-input-correct', 'revisar-page-8-input-incorrect');
                inp.style.display = '';
                if (correctLower === '' && userLower === '') return;
                var isCorrect = correctLower !== '' && userLower === correctLower;
                if (isCorrect) {
                    inp.classList.add('revisar-page-8-input-correct');
                    return;
                }
                inp.classList.add('revisar-page-8-input-incorrect');
                if (userAnswer && correctAnswer) {
                    inp.style.display = 'none';
                    var wrap = document.createElement('span');
                    wrap.className = 'mp-aprender-page8-correction-wrap revisar-page-8-answers-container';
                    var wEl = document.createElement('span');
                    wEl.className = 'revisar-page-8-wrong-answer';
                    wEl.textContent = userAnswer;
                    var cEl = document.createElement('span');
                    cEl.className = 'revisar-page-8-correct-answer';
                    cEl.textContent = correctAnswer;
                    wrap.appendChild(wEl);
                    wrap.appendChild(document.createTextNode(' '));
                    wrap.appendChild(cEl);
                    inp.insertAdjacentElement('afterend', wrap);
                } else if (correctAnswer) {
                    inp.style.display = 'none';
                    var solo = document.createElement('span');
                    solo.className = 'mp-aprender-page8-correction-wrap revisar-page-8-correct-answer';
                    solo.textContent = correctAnswer;
                    inp.insertAdjacentElement('afterend', solo);
                }
            });
            return;
        }

        if (tipo === 'fill_blanks') {
            var correctWords = exercicio.lacunas ? exercicio.lacunas.map(function (l) { return l.palavra; }).sort() : [];
            var userWords = userAnswers[page] || [];
            var allOk = correctWords.length > 0 && correctWords.length === userWords.length
                && correctWords.every(function (word, index) {
                    return word.toLowerCase().trim() === String(userWords[index] || '').toLowerCase().trim();
                });
            var sortedLacunas = exercicio.lacunas
                ? exercicio.lacunas.slice().sort(function (a, b) { return (a.posicao || 0) - (b.posicao || 0); })
                : [];
            var blanks = Array.from(pageEl.querySelectorAll('.page-9-sentence-text .page-9-lacuna'));
            sortedLacunas.forEach(function (lac, index) {
                var blank = blanks[index];
                if (!blank) return;
                blank.classList.remove('revisar-page-9-lacuna-correct', 'revisar-page-9-lacuna-incorrect');
                var cwRaw = String(lac.palavra || '').trim();
                var cw = cwRaw.toLowerCase();
                var userDisplay = String(blank.textContent || '').trim();
                var uw = userDisplay.toLowerCase();
                if (cwRaw === '') return;
                if (!blank.classList.contains('filled') && userDisplay === '') return;
                if (uw === cw) {
                    blank.classList.add('revisar-page-9-lacuna-correct');
                    return;
                }
                blank.classList.add('revisar-page-9-lacuna-incorrect', 'mp-aprender-page9-lacuna-shows-correction');
                blank.setAttribute('data-mp-page9-restore', userDisplay);
                blank.textContent = '';
                var wrap = document.createElement('span');
                wrap.className = 'mp-aprender-page9-correction-wrap revisar-page-9-words-container';
                if (userDisplay) {
                    var wEl = document.createElement('span');
                    wEl.className = 'revisar-page-9-word-wrong';
                    wEl.textContent = userDisplay;
                    wrap.appendChild(wEl);
                    wrap.appendChild(document.createTextNode(' '));
                }
                var cEl = document.createElement('span');
                cEl.className = 'revisar-page-9-word-correct';
                cEl.textContent = cwRaw;
                wrap.appendChild(cEl);
                blank.appendChild(wrap);
            });
            if (!allOk && Array.isArray(userWords)) {
                var correctSet = {};
                correctWords.forEach(function (w) { correctSet[String(w).toLowerCase().trim()] = true; });
                pageEl.querySelectorAll('.page-9-word-option-btn').forEach(function (btn) {
                    var w = String(btn.getAttribute('data-word') || '').toLowerCase().trim();
                    if (!w) return;
                    if (btn.classList.contains('used') && !correctSet[w]) btn.classList.add('revisar-page-9-option-wrong-pick');
                });
            }
            return;
        }

        function drawMapDragMarkers() {
            if (tipo !== 'map_drag') return;
            var mapContainer = pageEl.querySelector('.page-6-map-container');
            if (!mapContainer) return;
            var correctCoord = exercicio.coordenada_correta || null;
            var userAnswer = userAnswers[page];
            var userCoord = null;
            if (userAnswer && typeof userAnswer === 'object' && userAnswer.x !== undefined && userAnswer.y !== undefined) {
                userCoord = { x: userAnswer.x, y: userAnswer.y };
            }
            mapContainer.querySelectorAll('.revisar-page-6-map-marker').forEach(function (m) { m.remove(); });
            var isCorrect = false;
            if (correctCoord && userCoord) {
                var distance = Math.sqrt(
                    Math.pow(userCoord.x - correctCoord.x, 2) + Math.pow(userCoord.y - correctCoord.y, 2)
                );
                isCorrect = distance <= 40;
            }
            if (mapContainer && correctCoord) {
                if (userCoord && !isCorrect) {
                    appendReviewMarker(mapContainer, correctCoord.x, correctCoord.y, 'matched', { message: 'Devia ter marcado aqui.' }, mapContainer);
                    appendReviewMarker(mapContainer, userCoord.x, userCoord.y, 'wrong_user', {}, mapContainer);
                } else if (userCoord && isCorrect) {
                    appendReviewMarker(mapContainer, userCoord.x, userCoord.y, 'matched', {}, mapContainer);
                } else {
                    appendReviewMarker(mapContainer, correctCoord.x, correctCoord.y, 'matched', {
                        message: 'Não marcou. O local correto era aqui.',
                    }, mapContainer);
                }
            }
        }

        function drawImageMultiMarkersAprender() {
            if (tipo !== 'image_multi_points') return;
            var mapContainer = pageEl.querySelector('.page-6-map-container');
            var mapImage = pageEl.querySelector('.page-6-map-image');
            if (!mapContainer || !mapImage) return;
            var coordRaw = exercicio.coordenada_correta;
            if (typeof coordRaw === 'string') {
                try { coordRaw = JSON.parse(coordRaw); } catch (_) { coordRaw = []; }
            }
            if (!Array.isArray(coordRaw)) coordRaw = [];
            var exIdKey = exercicio && exercicio.id != null ? String(exercicio.id) : '';
            var nestedByPage = userAnswers && userAnswers.byPage
                ? (userAnswers.byPage[page] ?? userAnswers.byPage[String(page)])
                : undefined;
            var rawUserCoords = resolveImageMultiUserRaw(page, exIdKey, nestedByPage, userAnswers);
            var userArr = parseImagePoints(rawUserCoords);
            var Mp = window.MpImageMultiRegions;
            if (!Mp || typeof Mp.regionsFromCoordenadaCorreta !== 'function') return;
            var userArrNorm = typeof Mp.normalizeUserPoint === 'function'
                ? userArr.map(function (pt) { return Mp.normalizeUserPoint(pt); })
                : userArr.slice();
            var regions = Mp.regionsFromCoordenadaCorreta(coordRaw);
            var assign = typeof Mp.assignUsersToRegions === 'function'
                ? Mp.assignUsersToRegions(userArr, regions)
                : { matchedForRegion: [], used: new Set() };
            var markersMount = mapContainer.querySelector('.page-6-map-markers') || mapContainer;
            markersMount.querySelectorAll('.revisar-page-6-map-marker').forEach(function (m) { m.remove(); });
            mapContainer.querySelectorAll('.revisar-page-6-regions-svg').forEach(function (s) { s.remove(); });
            var projectedUser = userArrNorm.map(function (pt) {
                return projectReviewPointToContainer(pt, mapContainer, mapImage);
            });
            if (regions.length > 0 && typeof Mp.polygonCentroid === 'function') {
                regions.forEach(function (poly, regionIdx) {
                    if (assign.matchedForRegion[regionIdx]) return;
                    var c = Mp.polygonCentroid(poly);
                    var cNorm = typeof Mp.normalizeUserPoint === 'function' ? Mp.normalizeUserPoint(c) : c;
                    var posCentroid = projectReviewPointToContainer(cNorm, mapContainer, mapImage);
                    if (!posCentroid) return;
                    appendReviewMarker(markersMount, posCentroid.left, posCentroid.top, 'correct_missed', {}, mapContainer);
                });
            }
            var usedSet = assign.used && typeof assign.used.has === 'function' ? assign.used : new Set();
            for (var j = 0; j < projectedUser.length; j++) {
                var userPos = projectedUser[j];
                if (!userPos || !Number.isFinite(userPos.left) || !Number.isFinite(userPos.top)) continue;
                if (usedSet.has(j)) {
                    appendReviewMarker(markersMount, userPos.left, userPos.top, 'matched', {}, mapContainer);
                } else {
                    appendReviewMarker(markersMount, userPos.left, userPos.top, 'wrong_user', {}, mapContainer);
                }
            }
        }

        if (tipo === 'map_drag') {
            pageEl._mpAprenderParidadeMapRedraw = drawMapDragMarkers;
            var runMap = function () { drawMapDragMarkers(); };
            runMap();
            requestAnimationFrame(function () {
                runMap();
                requestAnimationFrame(runMap);
            });
            setTimeout(runMap, 80);
            setTimeout(runMap, 250);
            return;
        }

        if (tipo === 'image_multi_points') {
            pageEl._mpAprenderParidadeMapRedraw = drawImageMultiMarkersAprender;
            var mapIm = pageEl.querySelector('.page-6-map-image');
            function scheduleIm() {
                var run = function () { drawImageMultiMarkersAprender(); };
                run();
                requestAnimationFrame(function () {
                    run();
                    requestAnimationFrame(run);
                });
                setTimeout(run, 80);
                setTimeout(run, 250);
            }
            if (mapIm && mapIm.complete && mapIm.naturalWidth > 0) scheduleIm();
            else if (mapIm) mapIm.addEventListener('load', scheduleIm, { once: true });
            else scheduleIm();
        }
    };

    /**
     * @param {HTMLElement} surfaceRoot — .aprender-revisao-surface
     * @param {object} exercicio
     * @param {number} page
     * @param {object} userAnswers — mapa completo (igual collectUserAnswers)
     * @param {function} normalizeLetterList — (v) => string[]
     */
    window.mpFillAprenderParidadeSurface = function (surfaceRoot, exercicio, page, userAnswers, normalizeLetterList) {
        if (!surfaceRoot || !exercicio) return;
        if (typeof window.mpEnrichExercisePayload === 'function') {
            exercicio = window.mpEnrichExercisePayload(exercicio);
        }
        const tipo = exercicio.tipo || '';
        const block = surfaceRoot;

        if (tipo === 'multiple_choice' || tipo === 'multiple_selection') {
            const feedbackText = block.querySelector('.revisar-page-3-feedback-text');
            const normalizeLetterListFn = typeof normalizeLetterList === 'function' ? normalizeLetterList : function (v) { return []; };

            const correctSource = tipo === 'multiple_selection'
                ? (exercicio.respostas_corretas ?? exercicio.resposta_correta)
                : exercicio.resposta_correta;
            const correctLetters = normalizeLetterListFn(correctSource);
            const rawUserAnswer = userAnswers[page] ?? userAnswers[String(page)];
            const userLetters = normalizeLetterListFn(rawUserAnswer);
            if (feedbackText) {
                feedbackText.textContent =
                    typeof window.mpBuildMcFeedbackMessage === 'function'
                        ? window.mpBuildMcFeedbackMessage(userLetters, correctLetters)
                        : correctLetters.length > 1
                            ? 'Resposta incorreta. As opções corretas são ' + correctLetters.join(', ') + '.'
                            : 'Resposta incorreta. A opção correta é ' + (correctLetters[0] || '?') + '.';
            }
            return;
        }

        if (tipo === 'true_false') {
            const feedbackText = block.querySelector('.revisar-page-4-feedback-text');
            const feedbackBubble = block.querySelector('.revisar-page-4-feedback-bubble');
            const correctAnswer = exercicio.resposta_correta ? 'true' : 'false';
            const userAnswer = userAnswers[page] || '';
            const isCorrect = userAnswer === correctAnswer;
            if (feedbackText) {
                const correctText = exercicio.resposta_correta ? 'Verdadeiro' : 'Falso';
                feedbackText.innerHTML = isCorrect
                    ? `É "<strong>${correctText}!</strong>" Marcou a resposta certa!`
                    : `Marcou "${userAnswer === 'true' ? 'Verdadeiro' : 'Falso'}" mas a resposta correta é "<strong>${correctText}!</strong>"`;
                if (feedbackBubble) {
                    feedbackBubble.style.width = 'auto';
                    feedbackBubble.style.minWidth = '200px';
                    feedbackBubble.style.maxWidth = '90%';
                }
            }
            return;
        }

        if (tipo === 'drag_order') {
            const feedbackText = block.querySelector('.revisar-page-5-feedback-text');
            const correctOrder = exercicio.ordem_correta || [];
            const userOrder = userAnswers[page] || [];
            const isCorrect = JSON.stringify(correctOrder) === JSON.stringify(userOrder);
            if (feedbackText) {
                feedbackText.textContent = isCorrect ? 'Ordenou corretamente!' : 'Ordenou da forma errada.';
            }
            return;
        }

        if (tipo === 'column_matching') {
            const feedbackText = block.querySelector('.revisar-page-7-feedback-text');
            const correctRelationships = exercicio.relacionamentos_corretos || [];
            const userRelationships = userAnswers[page] || [];
            const correctMap = {};
            correctRelationships.forEach((rel) => {
                correctMap[rel.esquerda] = rel.direita;
            });
            const userMap = {};
            userRelationships.forEach((rel) => {
                userMap[rel.esquerda] = rel.direita;
            });
            let allCorrect = true;
            if (exercicio.coluna_esquerda && exercicio.coluna_direita) {
                exercicio.coluna_esquerda.forEach((leftItem) => {
                    const userRightId = userMap[leftItem.id];
                    const correctRightId = correctMap[leftItem.id];
                    if (userRightId) {
                        const rightItem = exercicio.coluna_direita.find(item => item.id === userRightId);
                        if (rightItem) {
                            if (userRightId !== correctRightId) allCorrect = false;
                        }
                    } else {
                        allCorrect = false;
                    }
                });
            }
            if (feedbackText) {
                feedbackText.textContent = allCorrect
                    ? 'Relacionou todas as colunas corretamente!'
                    : 'Organizou da forma errada.';
            }
            return;
        }

        if (tipo === 'text_input') {
            const feedbackText = block.querySelector('.revisar-page-8-feedback-text');
            const correctAnswersArray = exercicio.lacunas
                ? exercicio.lacunas.map(l => (l.resposta_correta || '').toLowerCase().trim())
                : [];
            const userAnswersArray = userAnswers[page] || [];
            const allCorrect = correctAnswersArray.length > 0
                && correctAnswersArray.length === userAnswersArray.length
                && correctAnswersArray.every((correct, index) => {
                    const userAnswer = (userAnswersArray[index] || '').toLowerCase().trim();
                    return userAnswer === correct;
                });
            if (feedbackText) {
                feedbackText.textContent = allCorrect
                    ? 'Preencheu todas as lacunas corretamente!'
                    : 'Enviou a resposta errada.';
            }
            return;
        }

        if (tipo === 'fill_blanks') {
            const feedbackText = block.querySelector('.revisar-page-9-feedback-text');
            const correctWords = exercicio.lacunas ? exercicio.lacunas.map(l => l.palavra).sort() : [];
            const userWords = userAnswers[page] || [];
            const allCorrect = correctWords.length > 0
                && correctWords.length === userWords.length
                && correctWords.every((word, index) =>
                    word.toLowerCase().trim() === (userWords[index] || '').toLowerCase().trim());
            if (feedbackText) {
                feedbackText.textContent = allCorrect
                    ? 'Preencheu todas as palavras corretamente!'
                    : 'Enviou a resposta errada.';
            }
            return;
        }

        if (tipo === 'map_drag') {
            const feedbackText = block.querySelector('.revisar-page-6-feedback-text');
            const correctCoord = exercicio.coordenada_correta || null;
            const userAnswer = userAnswers[page];
            let userCoord = null;
            if (userAnswer && typeof userAnswer === 'object' && userAnswer.x !== undefined && userAnswer.y !== undefined) {
                userCoord = { x: userAnswer.x, y: userAnswer.y };
            }
            let isCorrect = false;
            if (correctCoord && userCoord) {
                const distance = Math.sqrt(
                    Math.pow(userCoord.x - correctCoord.x, 2) +
                    Math.pow(userCoord.y - correctCoord.y, 2)
                );
                isCorrect = distance <= 40;
            }
            if (feedbackText) {
                if (isCorrect) feedbackText.textContent = 'Marcou a localização correta!';
                else if (userCoord) feedbackText.textContent = 'Marcou a região errada.';
                else feedbackText.textContent = 'Não marcou nenhuma localização.';
            }
            return;
        }

        if (tipo === 'image_multi_points') {
            const feedbackText = block.querySelector('.revisar-page-6-feedback-text');
            let coordRaw = exercicio.coordenada_correta;
            if (typeof coordRaw === 'string') {
                try { coordRaw = JSON.parse(coordRaw); } catch (_) { coordRaw = []; }
            }
            if (!Array.isArray(coordRaw)) coordRaw = [];
            const exIdKey = exercicio && exercicio.id != null ? String(exercicio.id) : '';
            const nestedByPage = userAnswers && userAnswers.byPage
                ? (userAnswers.byPage[page] ?? userAnswers.byPage[String(page)])
                : undefined;
            const rawUserCoords = resolveImageMultiUserRaw(page, exIdKey, nestedByPage, userAnswers);
            const userArr = parseImagePoints(rawUserCoords);
            const Mp = window.MpImageMultiRegions;
            let regions = [];
            if (Mp && typeof Mp.regionsFromCoordenadaCorreta === 'function') {
                regions = Mp.regionsFromCoordenadaCorreta(coordRaw);
            }
            const isCorrect = Mp && typeof Mp.matchUserPointsToRegions === 'function'
                ? Mp.matchUserPointsToRegions(userArr, regions)
                : false;

            if (feedbackText) {
                if (!Mp || typeof Mp.regionsFromCoordenadaCorreta !== 'function') {
                    feedbackText.textContent = 'Não foi possível carregar as regiões corretas.';
                } else if (regions.length === 0) {
                    feedbackText.textContent = userArr.length > 0 ? 'Sem regiões definidas no exercício.' : 'Não marcou nenhum ponto.';
                } else if (isCorrect) {
                    feedbackText.textContent = regions.length === 1
                        ? 'Marcou o ponto correto!'
                        : 'Marcou todos os pontos corretos!';
                } else if (userArr.length > 0) {
                    feedbackText.textContent = 'Alguns cliques não ficaram nas áreas corretas.';
                } else {
                    feedbackText.textContent = 'Não marcou nenhum ponto.';
                }
            }
        }
    };
})();
