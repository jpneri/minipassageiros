// JavaScript para a página revisar

let currentPage = 3;
 const totalPages = 11;
let userAnswers = {};
let exerciseData = null;
let correctAnswers = {};
let cachedAnswersByExerciseId = {};
let cachedRowsByExerciseId = {};
/** Respostas do utilizador por exercicio_id (prioridade na revisão image_multi_points). */
let reviewAnswersByExerciseId = {};
/**
 * Cópia imutável das respostas por exercicio_id gravadas no submeter (cache.answersByExerciseId).
 * O número de `page` na revisão pode não coincidir com o do aprender (API aprender vs praticar → lista diferente);
 * este mapa é a fonte fiável por id.
 */
let submitSnapshotAnswersByExerciseId = {};

function hasMeaningfulValue(value) {
    if (value === undefined || value === null) return false;
    if (typeof value === 'string') {
        const trimmed = value.trim();
        return trimmed !== '' && trimmed !== '[]' && trimmed !== '{}';
    }
    if (Array.isArray(value)) return value.length > 0;
    if (typeof value === 'object') return Object.keys(value).length > 0;
    return true;
}

function fillCmReviewItemEl(el, item) {
    if (!el || !item) return;
    if (typeof window.mpCmFillImageOptionEl === 'function') {
        window.mpCmFillImageOptionEl(el, item);
        return;
    }
    el.textContent = item.texto || '';
}

/**
 * Escolhe o valor da resposta do utilizador a partir de uma linha da API / cache.
 * Inclui coordenadas_json (pontos na imagem), que antes era ignorado e impedia a revisão de mostrar as marcações.
 */
function pickAnswerRawFromResponseRow(row) {
    if (!row || typeof row !== 'object') return undefined;
    const coordCandidates = [row.coordenadas_json, row.coordenadas, row.resposta];
    for (let i = 0; i < coordCandidates.length; i++) {
        const c = coordCandidates[i];
        if (parseImagePoints(c).length > 0) return c;
    }
    return row.resposta_escolha
        ?? row.resposta
        ?? row.answer
        ?? row.letra
        ?? row.valor
        ?? undefined;
}

function parseImagePoints(raw, depth = 0) {
    if (depth > 3 || raw == null) return [];

    if (typeof raw === 'string') {
        const text = raw.trim();
        if (!text || text === '[]' || text === '{}') return [];
        try {
            const parsed = JSON.parse(text);
            const out = parseImagePoints(parsed, depth + 1);
            if (out.length > 0) return out;
            if (typeof parsed === 'string' && parsed.trim().startsWith('[')) {
                return parseImagePoints(JSON.parse(parsed), depth + 1);
            }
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

/** Igual a aprender.js — revisão standalone não carrega aprender.js. */
function mpAnswersByPageFlat(answersByPage) {
    if (!answersByPage || typeof answersByPage !== 'object' || Array.isArray(answersByPage)) return {};
    if (answersByPage.byPage && typeof answersByPage.byPage === 'object' && !Array.isArray(answersByPage.byPage)) {
        return answersByPage.byPage;
    }
    return answersByPage;
}

function mpBuildAnswersByExerciseIdMap(exercicios, answersByPage) {
    const out = {};
    const flat = mpAnswersByPageFlat(answersByPage);
    if (!Array.isArray(exercicios)) return out;
    exercicios.forEach((ex) => {
        if (!ex || ex.id == null || ex.page == null) return;
        const p = Number(ex.page);
        const v = flat[p] !== undefined ? flat[p] : flat[String(p)];
        if (v !== undefined) out[String(ex.id)] = v;
    });
    return out;
}

/**
 * Garante que image_multi_points na revisão usa os mesmos cliques que o aprender gravou em userAnswers por página
 * (evita cache answersByExerciseId vazio/errado — mesmo tipo de problema das alternativas).
 */
function syncImageMultiAnswersFromUserAnswers(exercicios) {
    if (!Array.isArray(exercicios) || !userAnswers || typeof userAnswers !== 'object' || Array.isArray(userAnswers)) return;
    const byEx = mpBuildAnswersByExerciseIdMap(exercicios, userAnswers);
    Object.keys(byEx).forEach((k) => {
        const v = byEx[k];
        if (parseImagePoints(v).length === 0) return;
        if (parseImagePoints(reviewAnswersByExerciseId[k]).length > 0) return;
        reviewAnswersByExerciseId[k] = v;
        cachedAnswersByExerciseId[k] = v;
    });
}

function getResponseRowScore(row) {
    if (!row || typeof row !== 'object') return 0;
    let score = 0;
    if (hasMeaningfulValue(row.resposta_escolha)) score += 2;
    if (row.resposta_booleana !== undefined && row.resposta_booleana !== null) score += 2;
    if (parseImagePoints(row.coordenadas_json ?? row.coordenadas ?? row.resposta).length > 0) score += 4;
    if (hasMeaningfulValue(row.resposta_ordem_json)) score += 2;
    if (hasMeaningfulValue(row.relacionamentos_json)) score += 2;
    if (hasMeaningfulValue(row.frase_completa)) score += 2;
    if (hasMeaningfulValue(row.lacunas_json)) score += 2;
    return score;
}

function getReviewAuthToken() {
    return localStorage.getItem('mini_passageiros_api_key')
        || localStorage.getItem('token')
        || sessionStorage.getItem('mini_passageiros_api_key')
        || sessionStorage.getItem('token')
        || '';
}

function isProtectedAnexoUrl(url) {
    if (!url) return false;
    try {
        const parsed = new URL(url, window.location.origin);
        return /\/api\/v1\/crm\/anexos\/arquivo\/\d+$/i.test(parsed.pathname);
    } catch (_) {
        return false;
    }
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

    // Formato novo: coordenadas normalizadas 0..1.
    if (x >= 0 && x <= 1.0001 && y >= 0 && y <= 1.0001) {
        const nw = Number(mapImage.naturalWidth) || 0;
        const nh = Number(mapImage.naturalHeight) || 0;
        if (nw > 0 && nh > 0) {
            const pos = imageMultiNormToCover(x, y, imgW, imgH, nw, nh);
            if (pos) return { left: imgLeft + pos.x, top: imgTop + pos.y };
        }
        // Sem naturalWidth ainda: não adivinhar com object-fit:cover (evita marcas no canto errado)
        return null;
    }

    // Formato legado: pixel relativo a imagem.
    if (x >= 0 && x <= imgW + 1 && y >= 0 && y <= imgH + 1) {
        return { left: imgLeft + x, top: imgTop + y };
    }

    // Formato legado: pixel relativo ao container.
    return { left: x, top: y };
}

/**
 * Escolhe o payload da resposta do utilizador para image_multi_points.
 * Prioridade: snapshot por exercicio_id (cache no submeter) — evita confundir páginas quando a lista de exercícios
 * na revisão (ex.: modo praticar) não coincide com a do aprender. Depois: por página, id nas respostas, API/cache.
 */
function resolveImageMultiUserRaw(page, exIdKey, nestedByPage, rowByExercise, rawFromLegacy) {
    const flatUa = mpAnswersByPageFlat(userAnswers);
    const candidates = [];
    if (exIdKey) {
        candidates.push(submitSnapshotAnswersByExerciseId[exIdKey]);
    }
    candidates.push(flatUa[page], flatUa[String(page)], nestedByPage);
    if (exIdKey) {
        candidates.push(userAnswers[exIdKey], userAnswers[Number(exIdKey)]);
        candidates.push(reviewAnswersByExerciseId[exIdKey], cachedAnswersByExerciseId[exIdKey]);
    }
    candidates.push(rawFromLegacy);
    if (rowByExercise) {
        candidates.push(pickAnswerRawFromResponseRow(rowByExercise));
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
        hideTimer = setTimeout(() => {
            card.classList.remove('revisar-page-6-map-marker-card--visible');
            setReviewMarkerTipOpenClass(marker, false);
            hideTimer = null;
        }, 160);
    }

    function closeAllOtherTips() {
        mapContainer.querySelectorAll('.revisar-page-6-map-marker--interactive').forEach((m) => {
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
    const stopTipBubble = (e) => e.stopPropagation();
    card.addEventListener('click', stopTipBubble);
    card.addEventListener('pointerup', stopTipBubble);

    marker.addEventListener('pointerup', (e) => {
        if (e.pointerType === 'mouse' && e.button !== 0) return;
        e.stopPropagation();
        closeAllOtherTips();
        pinned = !pinned;
        marker._reviewTipPinned = pinned;
        if (pinned) showCard();
        else hideCardNow();
    });
    marker.addEventListener('click', (e) => {
        e.stopPropagation();
    });

    if (!mapContainer._mpReviewTipBackdrop) {
        mapContainer._mpReviewTipBackdrop = true;
        mapContainer.addEventListener('click', () => {
            mapContainer.querySelectorAll('.revisar-page-6-map-marker--interactive').forEach((m) => {
                m._reviewTipPinned = false;
                const c = m.querySelector('.revisar-page-6-map-marker-card');
                if (c) c.classList.remove('revisar-page-6-map-marker-card--visible');
                setReviewMarkerTipOpenClass(m, false);
            });
        });
    }
}

/**
 * @param {HTMLElement} mountEl - onde o marcador é inserido (ex.: .revisar-page-6-map-markers ou o contentor do mapa)
 * @param {'matched'|'correct_missed'|'expected'|'wrong_user'} kind - matched: acertou na região; correct_missed: centro da região correta não acertada; wrong_user: clique errado/extra
 * @param {object} [tipOpts] - { message?: string }
 * @param {HTMLElement} [tipHitArea] - área para fechar tooltips ao clicar fora (por defeito = mountEl); use o contentor do mapa se mountEl for só a camada de marcadores
 */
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
    marker.className = `${classByKind[k]} revisar-page-6-map-marker--interactive`;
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

// Variáveis para modo de revisão (totalReviewPages definido no DOMContentLoaded quando standalone)
let isReviewMode = false;
let currentReviewPage = 1;
let totalReviewPages = 0;

/** Injeta linhas da API (respostasSalvas / GET) nos mapas por exercicio_id. */
function mergeRespostaRowsIntoAnswerMaps(rows) {
    if (!Array.isArray(rows)) return;
    rows.forEach((row) => {
        if (!row || row.exercicio_id == null) return;
        const key = String(row.exercicio_id);
        const prev = cachedRowsByExerciseId[key];
        if (!prev || getResponseRowScore(row) > getResponseRowScore(prev)) {
            cachedRowsByExerciseId[key] = row;
        }
        const raw = pickAnswerRawFromResponseRow(row);
        const nPts = parseImagePoints(raw).length;
        if (nPts > 0) {
            cachedAnswersByExerciseId[key] = raw;
            reviewAnswersByExerciseId[key] = raw;
        } else if (hasMeaningfulValue(raw) && cachedAnswersByExerciseId[key] === undefined) {
            cachedAnswersByExerciseId[key] = raw;
        }
    });
}

// Função para carregar dados do cache
function loadExerciseData() {
    window.__mpRevisaoTimeoutExcedido = false;
    reviewAnswersByExerciseId = {};
    submitSnapshotAnswersByExerciseId = {};
    if (Array.isArray(window.respostasSalvas)) {
        mergeRespostaRowsIntoAnswerMaps(window.respostasSalvas);
    }

    if (window.disciplinaId !== null && window.atividadeId !== null) {
        const cacheKey = `exercise_${window.disciplinaId}_${window.atividadeId}`;
        const cachedData = localStorage.getItem(cacheKey) || sessionStorage.getItem(cacheKey);
        if (cachedData) {
            try {
                const data = JSON.parse(cachedData);
                window.__mpRevisaoTimeoutExcedido = !!data.timeout_excedido;
                if (data.answersByExerciseId && typeof data.answersByExerciseId === 'object' && !Array.isArray(data.answersByExerciseId)) {
                    Object.keys(data.answersByExerciseId).forEach((aid) => {
                        submitSnapshotAnswersByExerciseId[String(aid)] = data.answersByExerciseId[aid];
                    });
                }
                if (typeof data.userAnswers === 'string') {
                    try { userAnswers = JSON.parse(data.userAnswers); } catch (_) { userAnswers = {}; }
                } else {
                    userAnswers = data.userAnswers || {};
                }
                cachedAnswersByExerciseId = {};
                cachedRowsByExerciseId = {};
                correctAnswers = data.correctAnswers || {};
                if (Array.isArray(data.respostasDetalhadas)) {
                    mergeRespostaRowsIntoAnswerMaps(data.respostasDetalhadas);
                }
                // Normaliza formatos de cache antigos/novos:
                // - novo: data.exercicios = array
                // - antigo: data.exercicios = objeto completo { titulo, exercicios: [...] }
                let cachedExercises = null;
                if (Array.isArray(data.exercicios)) {
                    cachedExercises = data.exercicios;
                } else if (data.exercicios && Array.isArray(data.exercicios.exercicios)) {
                    cachedExercises = data.exercicios.exercicios;
                }
                if (cachedExercises) {
                    // Mapeia respostas do cache por exercicio_id para suportar revisão com paginação diferente.
                    const byPageRaw = (userAnswers && typeof userAnswers === 'object' && !Array.isArray(userAnswers))
                        ? (userAnswers.byPage && typeof userAnswers.byPage === 'object' ? userAnswers.byPage : userAnswers)
                        : {};
                    if (Array.isArray(cachedExercises)) {
                        cachedExercises.forEach(ex => {
                            if (!ex || ex.id == null || ex.page == null) return;
                            const pageKey = String(ex.page);
                            const answer = byPageRaw[pageKey] ?? byPageRaw[Number(pageKey)];
                            if (answer !== undefined) {
                                cachedAnswersByExerciseId[String(ex.id)] = answer;
                            }
                        });
                    }
                    const fallback = (window.exerciciosData && typeof window.exerciciosData === 'object') ? window.exerciciosData : {};
                    // Mescla com dados frescos vindos do servidor para não perder metadados
                    // (ex.: descricao), preservando respostas e estrutura do cache.
                    if (Array.isArray(fallback.exercicios) && fallback.exercicios.length > 0) {
                        const serverById = new Map();
                        const serverByPage = new Map();
                        fallback.exercicios.forEach(ex => {
                            if (ex && ex.id != null) serverById.set(String(ex.id), ex);
                            if (ex && ex.page != null) serverByPage.set(String(ex.page), ex);
                        });
                        cachedExercises = cachedExercises.map(ex => {
                            const byId = ex && ex.id != null ? serverById.get(String(ex.id)) : null;
                            const byPage = ex && ex.page != null ? serverByPage.get(String(ex.page)) : null;
                            const source = byId || byPage || {};
                            const merged = {
                                ...ex,
                                ...source,
                                descricao: (source && source.descricao && String(source.descricao).trim() !== '') ? source.descricao : ((ex && ex.descricao) || ''),
                                titulo: (source && source.titulo && String(source.titulo).trim() !== '') ? source.titulo : ((ex && ex.titulo) || '')
                            };
                            if (source && source.id != null) merged.id = source.id;
                            if (source && source.page != null) merged.page = source.page;
                            if (source && source.tipo) merged.tipo = source.tipo;
                            if (source && source.resposta_correta !== undefined) merged.resposta_correta = source.resposta_correta;
                            if (source && source.lacunas) merged.lacunas = source.lacunas;
                            if (source && source.relacionamentos_corretos) merged.relacionamentos_corretos = source.relacionamentos_corretos;
                            if (source && source.coluna_esquerda) {
                                merged.coluna_esquerda = mergeCmColunaForReview(ex.coluna_esquerda, source.coluna_esquerda);
                            }
                            if (source && source.coluna_direita) {
                                merged.coluna_direita = mergeCmColunaForReview(ex.coluna_direita, source.coluna_direita);
                            }
                            if (source && source.opcoes && Array.isArray(source.opcoes)) {
                                const t = normalizeTipoRevisao(merged.tipo || merged.tipo_exercicio || source.tipo);
                                if (t === 'multiple_choice' || t === 'multiple_selection') {
                                    merged.opcoes = mergeMcOpcoesForReview(merged.opcoes, source.opcoes);
                                } else if (t === 'drag_order') {
                                    merged.opcoes = mergeDragOpcoesForReview(merged.opcoes, source.opcoes);
                                } else {
                                    merged.opcoes = source.opcoes;
                                }
                            }
                            if (source && source.lacunas) {
                                merged.lacunas = mergeLacunasForReview(ex.lacunas, source.lacunas);
                            }
                            if (source && source.frase) merged.frase = source.frase;
                            if (source && source.ordem_correta) merged.ordem_correta = source.ordem_correta;
                            const tipoSrc = source && (source.tipo || source.tipo_exercicio);
                            if (
                                source
                                && normalizeTipoRevisao(tipoSrc) === 'image_multi_points'
                                && !mpCoordenadaCorretaLooksEmpty(source.coordenada_correta)
                            ) {
                                merged.coordenada_correta = source.coordenada_correta;
                            } else if (source && source.coordenada_correta) {
                                merged.coordenada_correta = source.coordenada_correta;
                            }
                            return merged;
                        });
                    }
                    exerciseData = { ...fallback, exercicios: cachedExercises };
                } else {
                    exerciseData = window.exerciciosData || null;
                }
                if (!exerciseData && window.exerciciosData) exerciseData = window.exerciciosData;
                if (data.answersByExerciseId && typeof data.answersByExerciseId === 'object' && !Array.isArray(data.answersByExerciseId)) {
                    Object.keys(data.answersByExerciseId).forEach((aid) => {
                        const v = data.answersByExerciseId[aid];
                        if (parseImagePoints(v).length > 0) {
                            reviewAnswersByExerciseId[String(aid)] = v;
                        }
                    });
                }
                const exercisesForReview = (exerciseData && Array.isArray(exerciseData.exercicios)) ? exerciseData.exercicios : [];
                const byPageForReview = (userAnswers && typeof userAnswers === 'object' && !Array.isArray(userAnswers))
                    ? (userAnswers.byPage && typeof userAnswers.byPage === 'object' ? userAnswers.byPage : userAnswers)
                    : {};
                exercisesForReview.forEach((ex) => {
                    if (!ex || ex.id == null || ex.page == null) return;
                    const k = String(ex.id);
                    // Não deixar [] / objeto vazio bloquear a cópia a partir de userAnswers por página
                    if (parseImagePoints(reviewAnswersByExerciseId[k]).length > 0) return;
                    const ans = byPageForReview[String(ex.page)] ?? byPageForReview[Number(ex.page)];
                    if (ans !== undefined) reviewAnswersByExerciseId[k] = ans;
                });
                // localStorage apagou mapas vindos de respostasSalvas — voltar a mesclar o que o servidor enviou no HTML
                if (Array.isArray(window.respostasSalvas)) {
                    mergeRespostaRowsIntoAnswerMaps(window.respostasSalvas);
                }
                syncImageMultiAnswersFromUserAnswers(
                    (exerciseData && Array.isArray(exerciseData.exercicios)) ? exerciseData.exercicios : []
                );
                if (!correctAnswers || Object.keys(correctAnswers).length === 0) {
                    extractCorrectAnswersFromJSON();
                }
                return true;
            } catch (e) {
                /* cache inválido ou indisponível */
            }
        }
    }
    if (window.exerciciosData) {
        exerciseData = window.exerciciosData;
        extractCorrectAnswersFromJSON();
    }
    syncImageMultiAnswersFromUserAnswers(
        (exerciseData && Array.isArray(exerciseData.exercicios)) ? exerciseData.exercicios : []
    );
    return false;
}

async function hydrateAnswersFromApi() {
    try {
        if (window.disciplinaId == null || window.atividadeId == null) return [];
        const token = getReviewAuthToken();
        if (!token) return [];
        const url = `/api/v1/exercicios/respostas/${window.disciplinaId}/${window.atividadeId}`;
        const resp = await fetch(url, {
            headers: { 'Authorization': `Bearer ${token}` }
        });
        if (!resp.ok) return [];
        const json = await resp.json().catch(() => null);
        const rows = json && json.success && json.data && Array.isArray(json.data.respostas)
            ? json.data.respostas
            : [];
        if (rows.length > 0) {
            mergeRespostaRowsIntoAnswerMaps(rows);
            window.respostasSalvas = rows;
        }
        return rows;
    } catch (_) {
        // Fallback silencioso: revisão já tenta usar cache local.
        return [];
    }
}

/**
 * Quando o cache/revisão perdeu coordenada_correta mas o PHP já a enviou em window.exerciciosData.
 */
function syncImageMultiGabaritoFromEmbutidoPhp() {
    const server = typeof window !== 'undefined' ? window.exerciciosData : null;
    if (!server || !Array.isArray(server.exercicios) || server.exercicios.length === 0) return;
    const byId = Object.create(null);
    server.exercicios.forEach((ex) => {
        if (!ex || ex.id == null) return;
        if (normalizeTipoRevisao(ex.tipo || ex.tipo_exercicio) !== 'image_multi_points') return;
        if (mpCoordenadaCorretaLooksEmpty(ex.coordenada_correta)) return;
        byId[String(ex.id)] = ex.coordenada_correta;
    });
    if (Object.keys(byId).length === 0) return;

    function patchCollection(arr) {
        if (!Array.isArray(arr)) return;
        for (let i = 0; i < arr.length; i++) {
            const ex = arr[i];
            if (!ex || ex.id == null) continue;
            if (normalizeTipoRevisao(ex.tipo || ex.tipo_exercicio) !== 'image_multi_points') continue;
            if (!mpCoordenadaCorretaLooksEmpty(ex.coordenada_correta)) continue;
            const list = byId[String(ex.id)];
            if (list == null) continue;
            ex.coordenada_correta = Array.isArray(list) ? list.slice() : list;
            delete ex.resposta_correta;
        }
    }

    patchCollection(window.exerciciosRevisao);
    if (exerciseData && Array.isArray(exerciseData.exercicios)) {
        patchCollection(exerciseData.exercicios);
    }
}

/** True se não houver gabarito útil em coordenada_correta (image_multi_points). */
function mpCoordenadaCorretaLooksEmpty(coord) {
    if (coord == null || coord === '') return true;
    if (Array.isArray(coord) && coord.length === 0) return true;
    if (typeof coord === 'string') {
        const t = coord.trim();
        if (t === '' || t === '[]' || t.toLowerCase() === 'null') return true;
        try {
            const p = JSON.parse(t);
            if (Array.isArray(p) && p.length === 0) return true;
        } catch (_) { /* manter false se JSON inválido mas string longa */ }
    }
    return false;
}

/**
 * Preenche coordenada_correta via POST /exercicios/coordenadas-corretas-por-ids quando o HTML veio sem gabarito.
 * Usa a mesma origem que o GET de respostas (evita falhas de API_BASE_URL só no PHP).
 */
async function enrichImageMultiCoordenadaFromApi() {
    syncImageMultiGabaritoFromEmbutidoPhp();
    const token = getReviewAuthToken();
    if (!token) return;
    const collections = [];
    if (window.exerciciosData && Array.isArray(window.exerciciosData.exercicios)) {
        collections.push(window.exerciciosData.exercicios);
    }
    if (exerciseData && Array.isArray(exerciseData.exercicios)) {
        collections.push(exerciseData.exercicios);
    }
    if (window.exerciciosRevisao && Array.isArray(window.exerciciosRevisao)) {
        collections.push(window.exerciciosRevisao);
    }
    const idsSet = new Set();
    for (let ci = 0; ci < collections.length; ci++) {
        const arr = collections[ci];
        for (let i = 0; i < arr.length; i++) {
            const ex = arr[i];
            if (!ex || ex.id == null) continue;
            const tipo = normalizeTipoRevisao(ex.tipo || ex.tipo_exercicio);
            if (tipo !== 'image_multi_points') continue;
            if (!mpCoordenadaCorretaLooksEmpty(ex.coordenada_correta)) continue;
            const n = Number(ex.id);
            if (Number.isFinite(n) && n > 0) idsSet.add(n);
        }
    }
    const ids = Array.from(idsSet);
    if (ids.length === 0) return;
    try {
        const resp = await fetch('/api/v1/exercicios/coordenadas-corretas-por-ids', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': `Bearer ${token}`
            },
            body: JSON.stringify({ ids })
        });
        if (!resp.ok) return;
        const json = await resp.json().catch(() => null);
        if (!json || !json.success || !json.data) return;
        const porId = json.data.por_id;
        if (!porId || typeof porId !== 'object') return;
        function applyCoordLista(arr) {
            if (!Array.isArray(arr)) return;
            for (let i = 0; i < arr.length; i++) {
                const ex = arr[i];
                if (!ex || ex.id == null) continue;
                const tipo = normalizeTipoRevisao(ex.tipo || ex.tipo_exercicio);
                if (tipo !== 'image_multi_points') continue;
                if (!mpCoordenadaCorretaLooksEmpty(ex.coordenada_correta)) continue;
                const idStr = String(Number(ex.id));
                const lista = porId[idStr];
                if (!Array.isArray(lista) || lista.length === 0) continue;
                ex.coordenada_correta = lista;
                delete ex.resposta_correta;
            }
        }
        applyCoordLista(window.exerciciosData && window.exerciciosData.exercicios);
        applyCoordLista(exerciseData && exerciseData.exercicios);
        applyCoordLista(window.exerciciosRevisao);
        extractCorrectAnswersFromJSON();
    } catch (_) {
        /* silencioso */
    }
}

// Função para extrair respostas corretas do JSON do exercício
function extractCorrectAnswersFromJSON() {
    if (!exerciseData || !exerciseData.exercicios) return;
    
    exerciseData.exercicios.forEach(exercicio => {
        const page = exercicio.page;
        const tipo = normalizeTipoRevisao(exercicio.tipo || exercicio.tipo_exercicio);
        if (tipo !== 'introducao' && tipo !== 'video') {
            if (tipo === 'multiple_choice' && exercicio.resposta_correta) {
                correctAnswers[page] = exercicio.resposta_correta;
            } else if (tipo === 'multiple_selection') {
                const rawSel = exercicio.respostas_corretas ?? exercicio.resposta_correta;
                if (rawSel) {
                    let arr = [];
                    if (Array.isArray(rawSel)) {
                        arr = rawSel.map(v => String(v).trim().toUpperCase()).filter(Boolean);
                    } else if (typeof rawSel === 'string') {
                        const t = rawSel.trim();
                        if (t.startsWith('[') && t.endsWith(']')) {
                            try {
                                const p = JSON.parse(t);
                                arr = Array.isArray(p) ? p.map(v => String(v).trim().toUpperCase()).filter(Boolean) : [];
                            } catch (_) { arr = []; }
                        }
                        if (arr.length === 0 && t) {
                            const letters = t.match(/\b[A-Za-z]\b/g);
                            if (letters && letters.length) {
                                arr = letters.map(v => v.toUpperCase());
                            } else {
                                arr = t.split(/[,\s;/|]+/).map(s => s.trim().toUpperCase()).filter(Boolean);
                            }
                        }
                    }
                    if (arr.length > 0) correctAnswers[page] = arr.slice().sort();
                }
            } else if (tipo === 'true_false' && exercicio.resposta_correta !== undefined) {
                correctAnswers[page] = exercicio.resposta_correta ? 'true' : 'false';
            } else if (tipo === 'drag_order' && exercicio.ordem_correta) {
                correctAnswers[page] = exercicio.ordem_correta;
            } else if (tipo === 'column_matching' && exercicio.relacionamentos_corretos) {
                // Converte relacionamentos para formato de validação
                correctAnswers[page] = exercicio.relacionamentos_corretos.map(rel => ({
                    esquerda: rel.esquerda.toString(),
                    direita: rel.direita.toString()
                }));
            } else if (tipo === 'map_drag') {
                // Salva coordenadas corretas se existirem, senão apenas 'answered'
                if (exercicio.coordenada_correta) {
                    correctAnswers[page] = exercicio.coordenada_correta;
                } else {
                    correctAnswers[page] = 'answered';
                }
            } else if (tipo === 'image_multi_points') {
                let coordImp = exercicio.coordenada_correta;
                if (typeof coordImp === 'string') {
                    try { coordImp = JSON.parse(coordImp); } catch (e) { coordImp = null; }
                }
                if (coordImp && Array.isArray(coordImp) && coordImp.length > 0) {
                    correctAnswers[page] = coordImp;
                } else {
                    correctAnswers[page] = 'answered';
                }
            } else if (tipo === 'text_input' && exercicio.lacunas) {
                // Extrai respostas corretas das lacunas
                const correctBlanks = exercicio.lacunas
                    .filter(l => l.resposta_correta)
                    .map(l => l.resposta_correta.toLowerCase().trim());
                if (correctBlanks.length > 0) {
                    correctAnswers[page] = correctBlanks;
                }
            } else if (tipo === 'fill_blanks' && exercicio.lacunas) {
                correctAnswers[page] = exercicio.lacunas.map(l => l.palavra).sort();
            }
        }
    });
}

// Retorna o bloco da página de revisão por data-page-num (legado; preferir findReviewBlockForExercise)
function getReviewBlock(pageNum) {
    return document.querySelector(`.revisar-content-area .revisar-page[data-page-num="${pageNum}"]`);
}

/** Normaliza tipo vindo da API (casing, alias). */
function normalizeTipoRevisao(t) {
    let s = String(t == null ? '' : t).trim().toLowerCase().replace(/-/g, '_');
    if (s === 'image_multi' || s === 'multi_image') s = 'image_multi_points';
    return s;
}

function buildExerciciosLookup(allExercicios) {
    const byId = Object.create(null);
    const list = Array.isArray(allExercicios) ? allExercicios : [];
    list.forEach((ex) => {
        if (!ex || typeof ex !== 'object') return;
        if (ex.id != null && String(ex.id).trim() !== '') {
            byId[String(ex.id)] = ex;
        }
    });
    return { byId, list };
}

/** Texto visível de opção MC (ignora placeholder do editor). */
function mpReviewMcOptionText(op) {
    if (!op || typeof op !== 'object') return '';
    const raw = String(op.texto ?? op.text ?? op.label ?? op.descricao ?? '').trim();
    if (!raw) return '';
    if (/^Texto da opção\s+[A-Za-zÀ-ÿ0-9]+\s*(\(como o aluno vê\))?$/i.test(raw)) return '';
    return raw;
}

/** Junta opções MC de várias fontes (PHP, cache, Twig), preservando texto e imagem por letra. */
function mergeMcOpcoesForReview() {
    if (typeof window.mpMergeMcOpcoesForReview === 'function') {
        return window.mpMergeMcOpcoesForReview.apply(null, arguments);
    }
    return [];
}

function mergeCmColunaForReview() {
    if (typeof window.mpMergeCmColunaForReview === 'function') {
        return window.mpMergeCmColunaForReview.apply(null, arguments);
    }
    var out = [];
    for (var i = 0; i < arguments.length; i++) {
        if (Array.isArray(arguments[i])) out = out.concat(arguments[i]);
    }
    return out;
}

function mergeDragOpcoesForReview() {
    if (typeof window.mpMergeDragOpcoesForReview === 'function') {
        return window.mpMergeDragOpcoesForReview.apply(null, arguments);
    }
    return [];
}

function mergeLacunasForReview() {
    if (typeof window.mpMergeLacunasForReview === 'function') {
        return window.mpMergeLacunasForReview.apply(null, arguments);
    }
    return [];
}

function mpCollectMcOptionTextFallback(answersGrid) {
    const fallback = Object.create(null);
    if (!answersGrid) return fallback;
    answersGrid.querySelectorAll('.revisar-page-3-answer-btn, .page-3-answer-btn').forEach(function (btn) {
        const L = String(btn.getAttribute('data-answer') || '').trim().toUpperCase();
        if (!L) return;
        const v = typeof window.mpReadMcOptionTextFromBtn === 'function'
            ? window.mpReadMcOptionTextFromBtn(btn)
            : '';
        if (v) fallback[L] = v;
    });
    return fallback;
}

function mpMcReviewLettersMatch(answersGrid, opcoesMerged) {
    const btns = answersGrid.querySelectorAll('.revisar-page-3-answer-btn, .page-3-answer-btn');
    if (!btns.length || !opcoesMerged.length || btns.length !== opcoesMerged.length) return false;
    const domLetters = Array.from(btns).map(function (b) {
        return String(b.getAttribute('data-answer') || '').trim().toUpperCase();
    }).sort();
    const dataLetters = opcoesMerged.map(function (o) {
        return String(o.letra || '').trim().toUpperCase();
    }).sort();
    return domLetters.join('\0') === dataLetters.join('\0');
}

function mpApplyMcReviewCorrectionToBtn(btn, optionLetter, correctLetters, userLetters, userGotAllCorrect) {
    const isCorrect = correctLetters.includes(optionLetter);
    const isUserAnswer = userLetters.includes(optionLetter);
    btn.classList.remove('revisar-page-3-answer-correct', 'revisar-page-3-answer-gabarito', 'revisar-page-3-answer-incorrect', 'selected');
    if (isCorrect) {
        if (userLetters.length === 0) {
            btn.classList.add('revisar-page-3-answer-gabarito');
        } else {
            btn.classList.add('revisar-page-3-answer-correct');
        }
    } else if (isUserAnswer && !userGotAllCorrect) {
        btn.classList.add('revisar-page-3-answer-incorrect');
    }
    btn.style.pointerEvents = 'none';
    btn.style.cursor = 'default';
}

/**
 * Garante payload completo no lookup (todos os tipos; cache costuma vir sem texto/imagem).
 */
function enrichReviewLookupWithServerOpcoes(lookup) {
    enrichReviewLookupWithServerPayload(lookup);
}

function enrichReviewLookupWithServerPayload(lookup) {
    if (!lookup || !lookup.byId) return;
    const srvList = (typeof window !== 'undefined' && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios))
        ? window.exerciciosData.exercicios
        : [];
    srvList.forEach((sv) => {
        if (!sv || sv.id == null) return;
        const k = String(sv.id);
        const cur = lookup.byId[k];
        if (cur) {
            const enriched = typeof window.mpEnrichExercisePayload === 'function'
                ? window.mpEnrichExercisePayload(Object.assign({}, cur, sv))
                : Object.assign({}, sv, cur);
            Object.assign(cur, enriched);
        } else {
            lookup.byId[k] = Object.assign({}, sv);
            lookup.list.push(lookup.byId[k]);
        }
    });
}

/**
 * Injeta coordenada_correta de window.exerciciosData (HTML/PHP) no lookup da revisão
 * quando exerciseData veio do cache sem gabarito.
 */
function enrichReviewLookupWithServerGabarito(lookup) {
    if (!lookup || !lookup.byId || !lookup.list) return;
    const srvList = (typeof window !== 'undefined' && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios))
        ? window.exerciciosData.exercicios
        : [];
    srvList.forEach((sv) => {
        if (!sv || sv.id == null) return;
        const tipo = normalizeTipoRevisao(sv.tipo || sv.tipo_exercicio);
        if (tipo !== 'image_multi_points') return;
        if (mpCoordenadaCorretaLooksEmpty(sv.coordenada_correta)) return;
        const k = String(sv.id);
        const cur = lookup.byId[k];
        if (cur) {
            if (mpCoordenadaCorretaLooksEmpty(cur.coordenada_correta)) {
                cur.coordenada_correta = Array.isArray(sv.coordenada_correta) ? sv.coordenada_correta.slice() : sv.coordenada_correta;
                delete cur.resposta_correta;
            }
        } else {
            const copy = { ...sv };
            lookup.byId[k] = copy;
            lookup.list.push(copy);
        }
    });
}

/**
 * Cruza a linha do Twig (window.exerciciosRevisao) com exerciseData.exercicios
 * para obter coordenada_correta, opcoes, etc., mesmo após cache desalinhado.
 */
function mergeExerciseForReview(slim, lookup) {
    if (!slim || typeof slim !== 'object') return slim;
    const id = slim.id != null ? String(slim.id) : '';
    const fromId = id && lookup.byId[id] ? lookup.byId[id] : null;
    const page = slim.page != null ? Number(slim.page) : NaN;
    const tipoSlim = normalizeTipoRevisao(slim.tipo || slim.tipo_exercicio);
    let fromMatch = null;
    if (!fromId && Number.isFinite(page) && tipoSlim) {
        fromMatch = lookup.list.find((ex) => {
            if (!ex || typeof ex !== 'object') return false;
            if (ex.tipo === 'introducao' || ex.tipo === 'video') return false;
            const p = ex.page != null ? Number(ex.page) : NaN;
            const tt = normalizeTipoRevisao(ex.tipo || ex.tipo_exercicio);
            return Number.isFinite(p) && p === page && tt === tipoSlim;
        });
    }
    let rich = fromId || fromMatch;
    let merged = rich ? Object.assign({}, slim, rich) : Object.assign({}, slim);
    const srv = id && typeof window !== 'undefined' && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios)
        ? window.exerciciosData.exercicios.find((e) => e && String(e.id) === id)
        : null;
    if (tipoSlim === 'multiple_choice' || tipoSlim === 'multiple_selection') {
        merged.opcoes = mergeMcOpcoesForReview(
            slim && slim.opcoes,
            rich && rich.opcoes,
            srv && srv.opcoes
        );
    }
    if (tipoSlim === 'column_matching') {
        merged.coluna_esquerda = mergeCmColunaForReview(
            slim && slim.coluna_esquerda,
            rich && rich.coluna_esquerda,
            srv && srv.coluna_esquerda
        );
        merged.coluna_direita = mergeCmColunaForReview(
            slim && slim.coluna_direita,
            rich && rich.coluna_direita,
            srv && srv.coluna_direita
        );
        merged.relacionamentos_corretos = merged.relacionamentos_corretos
            || (rich && rich.relacionamentos_corretos)
            || (srv && srv.relacionamentos_corretos);
    }
    if (tipoSlim === 'drag_order') {
        merged.opcoes = mergeDragOpcoesForReview(
            slim && slim.opcoes,
            rich && rich.opcoes,
            srv && srv.opcoes
        );
        merged.ordem_correta = merged.ordem_correta || (rich && rich.ordem_correta) || (srv && srv.ordem_correta);
    }
    if (tipoSlim === 'text_input' || tipoSlim === 'fill_blanks') {
        merged.lacunas = mergeLacunasForReview(
            slim && slim.lacunas,
            rich && rich.lacunas,
            srv && srv.lacunas
        );
        if (tipoSlim === 'fill_blanks') {
            merged.frase = merged.frase || (rich && rich.frase) || (srv && srv.frase);
            merged.palavras_opcoes = merged.palavras_opcoes || (rich && rich.palavras_opcoes) || (srv && srv.palavras_opcoes);
        }
    }
    if (tipoSlim === 'image_multi_points' && mpCoordenadaCorretaLooksEmpty(merged.coordenada_correta) && id) {
        const srv = typeof window !== 'undefined' && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios)
            ? window.exerciciosData.exercicios.find((e) => e && String(e.id) === id && normalizeTipoRevisao(e.tipo || e.tipo_exercicio) === 'image_multi_points')
            : null;
        if (srv && !mpCoordenadaCorretaLooksEmpty(srv.coordenada_correta)) {
            merged = Object.assign({}, merged, {
                coordenada_correta: Array.isArray(srv.coordenada_correta) ? srv.coordenada_correta.slice() : srv.coordenada_correta
            });
            delete merged.resposta_correta;
        }
    }
    return merged;
}

/** Localiza o .revisar-page gerado pelo Twig (data-exercicio-id ou página+tipo). */
function findReviewBlockForExercise(slim) {
    const area = document.querySelector('.revisar-content-area');
    if (!area || !slim) return null;
    const id = slim.id != null && String(slim.id).trim() !== '' ? String(slim.id) : '';
    const pageStr = slim.page != null ? String(slim.page) : '';
    const tipo = normalizeTipoRevisao(slim.tipo || slim.tipo_exercicio);
    if (id) {
        const esc = id.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        const byId = area.querySelector('.revisar-page[data-exercicio-id="' + esc + '"]');
        if (byId) return byId;
    }
    if (pageStr === '') return null;
    const escP = pageStr.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    const pages = area.querySelectorAll('.revisar-page[data-page-num="' + escP + '"]');
    for (let i = 0; i < pages.length; i++) {
        const el = pages[i];
        if (normalizeTipoRevisao(el.getAttribute('data-tipo')) === tipo) return el;
    }
    if (pages.length === 1) return pages[0];
    return null;
}

/**
 * Resposta do utilizador para revisão (página, exercicio_id, respostas em array legado, snapshot do submeter).
 */
function resolveReviewUserAnswerRaw(page, exercicio, reviewIndex) {
    const exId = exercicio && exercicio.id != null ? String(exercicio.id) : '';
    const ri = Number(reviewIndex);
    const idx = Number.isFinite(ri) ? ri : 0;

    const byPage = userAnswers[page] ?? userAnswers[String(page)] ?? userAnswers[idx + 1] ?? userAnswers[String(idx + 1)];
    if (byPage !== undefined) return byPage;

    if (exId) {
        if (submitSnapshotAnswersByExerciseId[exId] !== undefined) return submitSnapshotAnswersByExerciseId[exId];
        const fromCachedMap = cachedAnswersByExerciseId[exId];
        if (fromCachedMap !== undefined) return fromCachedMap;
        const byId = userAnswers[exId] ?? userAnswers[Number(exId)];
        if (byId !== undefined) return byId;
        const fromReview = reviewAnswersByExerciseId[exId];
        if (fromReview !== undefined) return fromReview;
    }

    if (userAnswers && typeof userAnswers === 'object' && !Array.isArray(userAnswers)) {
        const nestedByPage = userAnswers.byPage && (userAnswers.byPage[page] ?? userAnswers.byPage[String(page)]);
        if (nestedByPage !== undefined) return nestedByPage;
        if (exId) {
            const nestedById = userAnswers.byExerciseId && (userAnswers.byExerciseId[exId] ?? userAnswers.byExerciseId[Number(exId)]);
            if (nestedById !== undefined) return nestedById;
        }
    }

    const rows = Array.isArray(userAnswers)
        ? userAnswers
        : (Array.isArray(userAnswers?.respostas) ? userAnswers.respostas : []);
    if (rows.length > 0) {
        const found = rows.find((row) => {
            if (!row || typeof row !== 'object') return false;
            const rowExId = row.exercicio_id ?? row.exercicioId ?? row.id;
            const rowPage = row.page ?? row.pagina;
            if (exId && rowExId != null && String(rowExId) === exId) return true;
            if (rowPage != null && Number(rowPage) === Number(page)) return true;
            return false;
        });
        if (found) {
            if (found.resposta_booleana === true || found.resposta_booleana === 1) return 'true';
            if (found.resposta_booleana === false || found.resposta_booleana === 0) return 'false';
            const coord = pickAnswerRawFromResponseRow(found);
            if (parseImagePoints(coord).length > 0) return coord;
            return found.resposta_escolha
                ?? found.resposta
                ?? found.answer
                ?? found.letra
                ?? found.valor
                ?? found.resposta_ordem_json
                ?? found.relacionamentos_json
                ?? found.frase_completa
                ?? found.lacunas_json
                ?? undefined;
        }
    }
    return undefined;
}

function normalizeReviewTrueFalseAnswer(raw) {
    if (raw === true || raw === 1 || raw === '1') return 'true';
    if (raw === false || raw === 0 || raw === '0') return 'false';
    if (typeof raw === 'string') {
        const t = raw.trim().toLowerCase();
        if (t === 'true' || t === 'verdadeiro') return 'true';
        if (t === 'false' || t === 'falso') return 'false';
    }
    return '';
}

function coerceReviewArrayAnswer(raw) {
    if (raw === undefined || raw === null) return [];
    if (Array.isArray(raw)) return raw;
    if (typeof raw === 'string') {
        const s = raw.trim();
        if (s === '' || s === '[]') return [];
        try {
            const p = JSON.parse(s);
            return Array.isArray(p) ? p : [];
        } catch (_) {
            return [];
        }
    }
    return [];
}

const MP_REVISAO_HINT_TEXT =
    'Não há resposta registada nesta questão. Se o tempo da atividade terminou antes de responderes, a tua escolha pode não ter ficado guardada no sistema.';

/** Preferir fila abelha + balão; fallback se não existir contentor de feedback. */
function findReviewUnansweredHintMount(block) {
    if (!block) return null;
    const fb = block.querySelector('[class*="-feedback-container"]');
    if (fb) return { el: fb, mode: 'append' };
    const anchor =
        block.querySelector('h2[class*="-question-text"]')
        || block.querySelector('.revisar-page-8-question-description')
        || block.querySelector('.revisar-page-9-bee-and-sentence')
        || block.querySelector('[class*="-question-section"]');
    return anchor ? { el: anchor, mode: 'afterend' } : null;
}

function detachReviewUnansweredHintPlacement(wrap) {
    if (!wrap || !wrap._mpHintPlace) return;
    window.removeEventListener('resize', wrap._mpHintPlace);
    if (wrap._mpHintRo) {
        wrap._mpHintRo.disconnect();
        wrap._mpHintRo = null;
    }
    wrap._mpHintPlace = null;
}

function syncReviewUnansweredHintInFeedbackPosition(wrap) {
    if (!wrap || !wrap.parentElement) return;
    const container = wrap.parentElement;
    const domBubble = container.querySelector('[class*="-feedback-bubble"]');
    const pad = 8;
    const btnHalf = 13;
    const c = container.getBoundingClientRect();
    const b = domBubble ? domBubble.getBoundingClientRect() : { width: 0, height: 0, top: 0, left: 0, right: 0, bottom: 0 };
    let leftPx;
    let topPx;
    if (domBubble && (b.width >= 1 || b.height >= 1)) {
        leftPx = Math.round(b.right - c.left + pad);
        topPx = Math.round(b.top - c.top + b.height / 2 - btnHalf);
    } else {
        /* Página inativa (display:none), balão ainda sem layout, ou seletor: mantém visível à direita do contentor */
        const fallbackW = Math.max(c.width, 120);
        const fallbackH = Math.max(c.height, 48);
        leftPx = Math.round(fallbackW - 26 - pad);
        topPx = Math.round(fallbackH / 2 - btnHalf);
    }
    leftPx = Math.max(0, leftPx);
    topPx = Math.max(0, topPx);
    wrap.style.left = leftPx + 'px';
    wrap.style.top = topPx + 'px';
}

function attachReviewUnansweredHintPlacement(wrap) {
    if (!wrap.classList.contains('mp-revisao-sem-resposta-hint--in-feedback')) return;
    detachReviewUnansweredHintPlacement(wrap);
    const place = function () {
        syncReviewUnansweredHintInFeedbackPosition(wrap);
    };
    wrap._mpHintPlace = place;
    window.addEventListener('resize', place);
    requestAnimationFrame(function () {
        requestAnimationFrame(place);
    });
    if (typeof ResizeObserver !== 'undefined' && wrap.parentElement) {
        wrap._mpHintRo = new ResizeObserver(place);
        wrap._mpHintRo.observe(wrap.parentElement);
        const domBubble = wrap.parentElement.querySelector('[class*="-feedback-bubble"]');
        if (domBubble) wrap._mpHintRo.observe(domBubble);
    }
    let tries = 0;
    const retry = function () {
        if (!wrap.parentElement) return;
        const bubbleEl = wrap.parentElement.querySelector('[class*="-feedback-bubble"]');
        const br = bubbleEl ? bubbleEl.getBoundingClientRect() : { width: 0, height: 0 };
        syncReviewUnansweredHintInFeedbackPosition(wrap);
        if ((br.width < 1 && br.height < 1) && tries++ < 12) {
            requestAnimationFrame(retry);
        }
    };
    setTimeout(retry, 0);
    setTimeout(retry, 120);
    setTimeout(retry, 400);
}

/** Só a página ativa: rect dos outros .revisar-page costuma ser 0. */
function syncActiveReviewUnansweredHintPositions() {
    const active = document.querySelector('.revisar-content-area .revisar-page.active');
    if (!active) return;
    active.querySelectorAll('.mp-revisao-sem-resposta-hint--in-feedback').forEach(syncReviewUnansweredHintInFeedbackPosition);
}

function setReviewUnansweredInfoHint(block, visible) {
    if (!block) return;
    const sel = '.mp-revisao-sem-resposta-hint';
    const existing = block.querySelector(sel);
    if (!visible) {
        if (existing) {
            detachReviewUnansweredHintPlacement(existing);
            const par = existing.parentElement;
            existing.remove();
            if (par && par.classList.contains('mp-revisao-feedback-container--float-hint')
                && !par.querySelector('.mp-revisao-sem-resposta-hint')) {
                par.classList.remove('mp-revisao-feedback-container--float-hint');
            }
        }
        return;
    }
    if (existing) return;
    const mount = findReviewUnansweredHintMount(block);
    if (!mount) return;
    const wrap = document.createElement('div');
    wrap.className = 'mp-revisao-sem-resposta-hint'
        + (mount.mode === 'append' ? ' mp-revisao-sem-resposta-hint--in-feedback' : '');
    wrap.setAttribute('role', 'note');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mp-revisao-sem-resposta-hint__btn';
    btn.setAttribute('aria-label', 'Informação sobre resposta em falta');
    btn.innerHTML =
        '<svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>';
    const bubble = document.createElement('div');
    bubble.className = 'mp-revisao-sem-resposta-hint__bubble';
    const idSuffix = String(
        block.getAttribute('data-exercicio-id')
        ?? block.getAttribute('data-review-index')
        ?? 'x'
    ).replace(/\W/g, '') || 'x';
    bubble.id = 'mp-revisao-sem-resposta-hint-bubble-' + idSuffix;
    bubble.setAttribute('role', 'tooltip');
    const bubbleText = document.createElement('span');
    bubbleText.className = 'mp-revisao-sem-resposta-hint__bubble-text';
    bubbleText.textContent = MP_REVISAO_HINT_TEXT;
    bubble.appendChild(bubbleText);
    btn.setAttribute('aria-describedby', bubble.id);
    wrap.appendChild(btn);
    wrap.appendChild(bubble);
    if (mount.mode === 'append') {
        mount.el.classList.add('mp-revisao-feedback-container--float-hint');
        mount.el.appendChild(wrap);
        attachReviewUnansweredHintPlacement(wrap);
    } else {
        mount.el.insertAdjacentElement('afterend', wrap);
    }
}

/**
 * Páginas com display:none têm getBoundingClientRect() ≈ 0 — os marcadores iam todos para o canto.
 * Chamar após tornar a .revisar-page ativa (updatePage / navegação).
 */
function refreshActiveImageMultiReviewDraw() {
    const area = document.querySelector('.revisar-content-area');
    if (!area) return;
    area.querySelectorAll('.revisar-page.active').forEach((el) => {
        if (normalizeTipoRevisao(el.getAttribute('data-tipo')) !== 'image_multi_points') return;
        if (typeof el._mpRedrawImageMulti === 'function') el._mpRedrawImageMulti();
    });
}

/**
 * Altura do cartão na revisão standalone (.revisar-container).
 * text_input / fill_blanks (páginas 8–9): mínimo 628px, base na caixa visual do bloco da pergunta; só cresce se precisar.
 */
function adjustCardHeight() {
    const container = document.querySelector('.revisar-container');
    const activePage =
        document.querySelector('.revisar-content-area .revisar-page.active') ||
        document.querySelector('.revisar-page.active');
    if (!container || !activePage) return;

    const pageContent = isReviewMode
        ? activePage.querySelector('[class*="-question-section"]')
        : activePage.querySelector('.revisar-page-' + currentPage + '-question-section');
    if (!pageContent) return;

    const startH = Math.round(container.getBoundingClientRect().height);
    const savedInlineHeight = container.style.height;
    container.style.height = 'auto';

    const contentRect = pageContent.getBoundingClientRect();
    const containerRect = container.getBoundingClientRect();
    const contentTopOffset = contentRect.top - containerRect.top;
    const contentHeight = pageContent.scrollHeight;

    container.style.height = savedInlineHeight;

    const navBottomInsetPx = 14;
    const navButtonRowPx = 48;
    const contentToNavGapPx = 8;

    const tipo = normalizeTipoRevisao(activePage.getAttribute('data-tipo'));
    const isLacunasStyleRevisao =
        tipo === 'text_input' ||
        tipo === 'fill_blanks' ||
        activePage.classList.contains('revisar-page-8') ||
        activePage.classList.contains('revisar-page-9');

    let totalNeededHeight;
    if (isLacunasStyleRevisao) {
        const visualBottomPx = Math.ceil(contentRect.bottom - containerRect.top);
        const scrollBottomPx = Math.ceil(contentTopOffset + contentHeight);
        const contentBottomPx = Math.max(visualBottomPx, scrollBottomPx);
        totalNeededHeight = contentBottomPx + contentToNavGapPx + navButtonRowPx + navBottomInsetPx;
    } else {
        totalNeededHeight =
            contentTopOffset + contentHeight + contentToNavGapPx + navButtonRowPx + navBottomInsetPx;
    }

    let minHeight;
    let targetHeight;
    if (isLacunasStyleRevisao) {
        minHeight = 628;
        targetHeight = Math.max(minHeight, totalNeededHeight);
    } else {
        minHeight = 395;
        targetHeight = Math.max(minHeight, Math.ceil(totalNeededHeight) - 45);
    }

    function applyHeightPx(px) {
        container.style.height = px + 'px';
    }

    const reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reducedMotion) {
        applyHeightPx(targetHeight);
        return;
    }
    if (startH === targetHeight) {
        applyHeightPx(targetHeight);
        return;
    }
    applyHeightPx(startH);
    requestAnimationFrame(function () {
        requestAnimationFrame(function () {
            applyHeightPx(targetHeight);
        });
    });
}

/** Depois de innerHTML / imagens: vários passes para a altura bater certo com o layout. */
function scheduleRevisarCardHeightReflow() {
    const run = function () {
        adjustCardHeight();
        syncActiveReviewUnansweredHintPositions();
    };
    run();
    requestAnimationFrame(run);
    requestAnimationFrame(function () {
        requestAnimationFrame(run);
    });
    setTimeout(run, 0);
    setTimeout(run, 150);
    setTimeout(run, 400);
}

// Função para preencher dados nas páginas de revisão
function populateReviewPages() {
    if ((!exerciseData || !Array.isArray(exerciseData.exercicios)) && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios)) {
        exerciseData = window.exerciciosData;
        extractCorrectAnswersFromJSON();
    }
    if (!exerciseData || !exerciseData.exercicios) {
        return;
    }
    const lookup = buildExerciciosLookup(exerciseData.exercicios);
    enrichReviewLookupWithServerGabarito(lookup);
    enrichReviewLookupWithServerPayload(lookup);
    const reviewRows = Array.isArray(window.exerciciosRevisao) && window.exerciciosRevisao.length > 0
        ? window.exerciciosRevisao
        : exerciseData.exercicios.filter(function (e) {
            return e && e.tipo !== 'introducao' && e.tipo !== 'video';
        });

    reviewRows.forEach(function (slimRow, reviewIndex) {
        const exercicio = typeof window.mpEnrichExercisePayload === 'function'
            ? window.mpEnrichExercisePayload(mergeExerciseForReview(slimRow, lookup))
            : mergeExerciseForReview(slimRow, lookup);
        const block = findReviewBlockForExercise(slimRow);
        if (!block) return;
        setReviewUnansweredInfoHint(block, false);
        let page = Number(exercicio.page != null ? exercicio.page : slimRow.page);
        if (!Number.isFinite(page)) {
            page = reviewIndex + 1;
        }
        exercicio.tipo = normalizeTipoRevisao(exercicio.tipo || exercicio.tipo_exercicio);

        // Página 3 - Múltipla escolha / seleção múltipla
        if (exercicio.tipo === 'multiple_choice' || exercicio.tipo === 'multiple_selection') {
            const questionText = block.querySelector('.revisar-page-3-question-text');
            const questionDesc = block.querySelector('.revisar-page-3-question-description');
            const answersGrid = block.querySelector('.revisar-page-3-answers-grid');
            
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) {
                const desc = exercicio.descricao || '';
                if (desc !== '') {
                    questionDesc.textContent = desc;
                }
            }
            
            if (answersGrid && exercicio.opcoes) {
                const normalizeLetterList = (value) => {
                    let raw = value;
                    if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
                        raw = raw.resposta_escolha
                            ?? raw.resposta
                            ?? raw.answer
                            ?? raw.letra
                            ?? raw.valor
                            ?? '';
                    }
                    if (typeof raw === 'string') {
                        const t = raw.trim();
                        if (t.startsWith('[') && t.endsWith(']')) {
                            try { raw = JSON.parse(t); } catch (_) { raw = t; }
                        }
                    }
                    let arr = [];
                    if (Array.isArray(raw)) {
                        arr = raw;
                    } else if (raw !== undefined && raw !== null && String(raw).trim() !== '') {
                        const text = String(raw).trim();
                        // Prioriza capturar letras isoladas (A, B, C...) em formatos como:
                        // "A e C", "A/C", "A; C", "A, C"
                        const isolatedLetters = text.match(/\b[A-Za-z]\b/g);
                        if (isolatedLetters && isolatedLetters.length > 0) {
                            arr = isolatedLetters;
                        } else {
                            arr = text.split(/[,;|/]+/);
                        }
                    }
                    return Array.from(new Set(arr.map(v => String(v).trim().toUpperCase()).filter(Boolean)));
                };
                const rawUserAnswer = resolveReviewUserAnswerRaw(page, exercicio, reviewIndex);

                const correctSource = exercicio.tipo === 'multiple_selection'
                    ? (exercicio.respostas_corretas ?? exercicio.resposta_correta)
                    : exercicio.resposta_correta;
                const correctLetters = normalizeLetterList(correctSource);
                const userLetters = normalizeLetterList(rawUserAnswer);
                const userGotAllCorrect = correctLetters.length > 0
                    && userLetters.length === correctLetters.length
                    && userLetters.every(l => correctLetters.includes(l));

                // Preserva texto já renderizado pelo Twig (fallback se cache vier sem opcoes.texto)
                const opcaoTextFallback = mpCollectMcOptionTextFallback(answersGrid);

                const opcoesMerged = mergeMcOpcoesForReview(
                    exercicio.opcoes,
                    Array.isArray(window.exerciciosRevisao) && window.exerciciosRevisao[reviewIndex]
                        ? window.exerciciosRevisao[reviewIndex].opcoes
                        : null
                );

                opcoesMerged.forEach(function (op) {
                    const L = String(op.letra || '').trim().toUpperCase();
                    if (!mpReviewMcOptionText(op) && opcaoTextFallback[L]) {
                        op.texto = opcaoTextFallback[L];
                    }
                });

                const applyMcFeedback = function () {
                    const feedbackText = block.querySelector('.revisar-page-3-feedback-text');
                    if (feedbackText) {
                        feedbackText.textContent =
                            typeof window.mpBuildMcFeedbackMessage === 'function'
                                ? window.mpBuildMcFeedbackMessage(userLetters, correctLetters)
                                : correctLetters.length > 1
                                    ? 'Resposta incorreta. As opções corretas são ' + correctLetters.join(', ') + '.'
                                    : 'Resposta incorreta. A opção correta é ' + (correctLetters[0] || '?') + '.';
                    }
                    setReviewUnansweredInfoHint(block, userLetters.length === 0);
                };

                // Preferir correção in-place: evita perder texto ao reconstruir o grid
                if (mpMcReviewLettersMatch(answersGrid, opcoesMerged)) {
                    answersGrid.querySelectorAll('.revisar-page-3-answer-btn, .page-3-answer-btn').forEach(function (btn) {
                        const optionLetter = String(btn.getAttribute('data-answer') || '').trim().toUpperCase();
                        const opcao = opcoesMerged.find(function (o) {
                            return String(o.letra || '').trim().toUpperCase() === optionLetter;
                        });
                        if (typeof window.mpEnsureMcBtnText === 'function') {
                            window.mpEnsureMcBtnText(btn, opcao);
                        }
                        mpApplyMcReviewCorrectionToBtn(
                            btn, optionLetter, correctLetters, userLetters, userGotAllCorrect
                        );
                    });
                    applyMcFeedback();
                    return;
                }

                // Reconstrói o grid só quando letras/estrutura não coincidem com o DOM
                answersGrid.innerHTML = '';
                opcoesMerged.forEach((opcao, index) => {
                    const optionLetter = String(opcao.letra || '').trim().toUpperCase();
                    const opcaoForDom = Object.assign({}, opcao);
                    if (!mpReviewMcOptionText(opcaoForDom) && opcaoTextFallback[optionLetter]) {
                        opcaoForDom.texto = opcaoTextFallback[optionLetter];
                    }
                    const btn = document.createElement('button');
                    const parts = typeof window.mpMcOptionDomParts === 'function'
                        ? window.mpMcOptionDomParts(opcaoForDom)
                        : {
                            classSuffix: '',
                            innerHtml: '<span class="revisar-page-3-answer-row"><span class="revisar-page-3-answer-letter">'
                                + opcaoForDom.letra + '.</span><span class="revisar-page-3-answer-text">' + (opcaoForDom.texto || '') + '</span></span>'
                        };
                    btn.className = 'revisar-page-3-answer-btn' + (parts.classSuffix || '');
                    btn.setAttribute('data-answer', opcao.letra);

                    mpApplyMcReviewCorrectionToBtn(
                        btn, optionLetter, correctLetters, userLetters, userGotAllCorrect
                    );

                    btn.innerHTML = parts.innerHtml;
                    answersGrid.appendChild(btn);
                });

                applyMcFeedback();
            }
        }

        // True/False
        if (exercicio.tipo === 'true_false') {
            const questionText = block.querySelector('.revisar-page-4-question-text');
            const questionDesc = block.querySelector('.revisar-page-4-question-description');
            const buttonsContainer = block.querySelector('.revisar-page-4-true-false-buttons');
            const feedbackText = block.querySelector('.revisar-page-4-feedback-text');
            const feedbackBubble = block.querySelector('.revisar-page-4-feedback-bubble');
            
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) {
                const desc = exercicio.descricao || '';
                if (desc !== '') {
                    questionDesc.textContent = desc;
                }
            }
            
            const correctAnswer = exercicio.resposta_correta ? 'true' : 'false';
            const userAnswer = normalizeReviewTrueFalseAnswer(resolveReviewUserAnswerRaw(page, exercicio, reviewIndex));
            const isCorrect = userAnswer !== '' && userAnswer === correctAnswer;
            const unansweredTf = userAnswer === '';

            // Limpa os botões existentes e cria dinamicamente
            if (buttonsContainer) {
                buttonsContainer.innerHTML = '';
                buttonsContainer.classList.toggle('revisar-page-4-tf--unanswered', unansweredTf);

                const trueBtn = document.createElement('button');
                trueBtn.className = 'revisar-page-4-true-btn';
                trueBtn.setAttribute('data-answer', 'true');
                trueBtn.style.pointerEvents = 'none';
                trueBtn.style.cursor = 'default';
                trueBtn.innerHTML = `
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3">
                        <polyline points="20 6 9 17 4 12"></polyline>
                    </svg>
                    <span>Verdadeiro</span>
                `;

                const falseBtn = document.createElement('button');
                falseBtn.className = 'revisar-page-4-false-btn';
                falseBtn.setAttribute('data-answer', 'false');
                falseBtn.style.pointerEvents = 'none';
                falseBtn.style.cursor = 'default';
                falseBtn.innerHTML = `
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="3">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                    <span>Falso</span>
                `;

                if (unansweredTf) {
                    buttonsContainer.appendChild(trueBtn);
                    buttonsContainer.appendChild(falseBtn);
                    if (correctAnswer === 'true') {
                        trueBtn.classList.add('revisar-page-4-review-gabarito');
                        falseBtn.classList.add('revisar-page-4-review-dim');
                    } else {
                        falseBtn.classList.add('revisar-page-4-review-gabarito');
                        trueBtn.classList.add('revisar-page-4-review-dim');
                    }
                } else if (userAnswer === 'true') {
                    trueBtn.classList.add('revisar-page-4-true-selected');
                    buttonsContainer.appendChild(trueBtn);
                } else {
                    falseBtn.classList.add('revisar-page-4-false-selected');
                    buttonsContainer.appendChild(falseBtn);
                }
            }

            if (feedbackText) {
                const correctText = exercicio.resposta_correta ? 'Verdadeiro' : 'Falso';
                if (unansweredTf) {
                    feedbackText.innerHTML = 'Não respondeste. A opção correta é <strong>' + correctText + '</strong>.';
                } else if (isCorrect) {
                    feedbackText.innerHTML = `É "<strong>${correctText}!</strong>" Marcaste a resposta certa!`;
                } else {
                    feedbackText.innerHTML = `Marcaste "${userAnswer === 'true' ? 'Verdadeiro' : 'Falso'}" mas a resposta correta é "<strong>${correctText}!</strong>"`;
                }
                if (feedbackBubble) {
                    feedbackBubble.style.width = 'auto';
                    feedbackBubble.style.minWidth = '200px';
                    feedbackBubble.style.maxWidth = '90%';
                }
            }
            setReviewUnansweredInfoHint(block, unansweredTf);
        }
        
        // Drag Order
        if (exercicio.tipo === 'drag_order') {
            const questionText = block.querySelector('.revisar-page-5-question-text');
            const questionDesc = block.querySelector('.revisar-page-5-question-description');
            const correctAnswersContainer = block.querySelector('.revisar-page-5-correct-answers');
            const userAnswersContainer = block.querySelector('.revisar-page-5-user-answers');
            const feedbackText = block.querySelector('.revisar-page-5-feedback-text');
            
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) {
                const desc = exercicio.descricao || '';
                if (desc !== '') {
                    questionDesc.textContent = desc;
                }
            }
            
            // Ordem correta do JSON
            const correctOrder = exercicio.ordem_correta || [];
            let userOrder = coerceReviewArrayAnswer(resolveReviewUserAnswerRaw(page, exercicio, reviewIndex));

            const orderIdsEqual = (a, b) => Array.isArray(a) && Array.isArray(b) && a.length > 0 && a.length === b.length
                && a.every((id, i) => String(id) === String(b[i]));
            /* Cache antigo: página por abrir gravava a ordem do HTML (= gabarito). Com tempo esgotado, isso fingia acerto. */
            const phantomTimeoutOrder = !!(window.__mpRevisaoTimeoutExcedido && orderIdsEqual(userOrder, correctOrder));
            const unansweredOrder = userOrder.length === 0 || phantomTimeoutOrder;
            const isCorrect = !unansweredOrder && orderIdsEqual(userOrder, correctOrder);
            
            // Preenche coluna "Resposta Certa"
            if (correctAnswersContainer && exercicio.opcoes) {
                correctAnswersContainer.innerHTML = '';
                correctOrder.forEach(id => {
                    const opcao = exercicio.opcoes.find(opt => opt.id === id);
                    if (opcao) {
                        const btn = document.createElement('div');
                        btn.className = 'revisar-page-5-answer-btn-vertical revisar-page-5-answer-correct';
                        btn.innerHTML = `
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="6" viewBox="0 0 14 6" fill="none">
                                <path d="M1 4C0.446875 4 0 4.44688 0 5C0 5.55312 0.446875 6 1 6H13C13.5531 6 14 5.55312 14 5C14 4.44688 13.5531 4 13 4H1ZM1 0C0.446875 0 0 0.446875 0 1C0 1.55313 0.446875 2 1 2H13C13.5531 2 14 1.55313 14 1C14 0.446875 13.5531 0 13 0H1Z" fill="#10B981"/>
                            </svg>
                            <span class="revisar-page-5-answer-text">${opcao.texto}</span>
                        `;
                        btn.style.pointerEvents = 'none';
                        btn.style.cursor = 'default';
                        correctAnswersContainer.appendChild(btn);
                    }
                });
            }
            
            // Preenche coluna "Sua Resposta"
            if (userAnswersContainer && exercicio.opcoes) {
                userAnswersContainer.innerHTML = '';
                /* phantomTimeoutOrder deixa userOrder preenchido mas unansweredOrder=true — não mostrar caixas verdes */
                if (!unansweredOrder && userOrder.length > 0) {
                    userOrder.forEach(id => {
                        const opcao = exercicio.opcoes.find(opt => opt.id === id);
                        if (opcao) {
                            const btn = document.createElement('div');
                            const correctIndex = correctOrder.indexOf(id);
                            const userIndex = userOrder.indexOf(id);
                            const isItemCorrect = correctIndex === userIndex;

                            btn.className = `revisar-page-5-answer-btn-vertical ${isItemCorrect ? 'revisar-page-5-answer-correct' : 'revisar-page-5-answer-incorrect'}`;
                            btn.innerHTML = `
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="6" viewBox="0 0 14 6" fill="none">
                                <path d="M1 4C0.446875 4 0 4.44688 0 5C0 5.55312 0.446875 6 1 6H13C13.5531 6 14 5.55312 14 5C14 4.44688 13.5531 4 13 4H1ZM1 0C0.446875 0 0 0.446875 0 1C0 1.55313 0.446875 2 1 2H13C13.5531 2 14 1.55313 14 1C14 0.446875 13.5531 0 13 0H1Z" fill="${isItemCorrect ? '#10B981' : '#EF4444'}"/>
                            </svg>
                            <span class="revisar-page-5-answer-text">${opcao.texto}</span>
                        `;
                            btn.style.pointerEvents = 'none';
                            btn.style.cursor = 'default';
                            userAnswersContainer.appendChild(btn);
                        }
                    });
                } else {
                    const ph = document.createElement('div');
                    ph.className = 'revisar-page-5-answer-btn-vertical revisar-page-5-answer-row-empty';
                    ph.setAttribute('role', 'status');
                    ph.innerHTML = `
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="6" viewBox="0 0 14 6" fill="none" aria-hidden="true">
                            <path d="M1 4C0.446875 4 0 4.44688 0 5C0 5.55312 0.446875 6 1 6H13C13.5531 6 14 5.55312 14 5C14 4.44688 13.5531 4 13 4H1ZM1 0C0.446875 0 0 0.446875 0 1C0 1.55313 0.446875 2 1 2H13C13.5531 2 14 1.55313 14 1C14 0.446875 13.5531 0 13 0H1Z" fill="#9CA3AF"/>
                        </svg>
                        <span class="revisar-page-5-answer-text">Não foi enviada uma ordenação nesta questão.</span>
                    `;
                    userAnswersContainer.appendChild(ph);
                }
            }

            if (feedbackText) {
                feedbackText.textContent = unansweredOrder
                    ? 'Não há ordenação registada — compara com a ordem correta ao lado.'
                    : (isCorrect ? 'Ordenaste corretamente!' : 'Ordenaste de forma incorreta.');
            }
            setReviewUnansweredInfoHint(block, unansweredOrder);
        }
        
        // Column Matching
        if (exercicio.tipo === 'column_matching') {
            const questionText = block.querySelector('.revisar-page-7-question-text');
            const questionDesc = block.querySelector('.revisar-page-7-question-description');
            const leftList = block.querySelector('.revisar-page-7-left-list');
            const correctColumn = block.querySelectorAll('.revisar-page-7-answer-column')[0];
            const correctAnswersContainer = correctColumn ? correctColumn.querySelector('.revisar-page-7-answers-vertical') : null;
            const userColumn = block.querySelectorAll('.revisar-page-7-answer-column')[1];
            const userAnswersContainer = userColumn ? userColumn.querySelector('.revisar-page-7-answers-vertical') : null;
            const feedbackText = block.querySelector('.revisar-page-7-feedback-text');
            
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) {
                const desc = exercicio.descricao || '';
                if (desc !== '') {
                    questionDesc.textContent = desc;
                }
            }
            
            // Relacionamentos corretos do JSON
            const correctRelationships = exercicio.relacionamentos_corretos || [];
            const rawRel = resolveReviewUserAnswerRaw(page, exercicio, reviewIndex);
            let userRelationships = [];
            if (Array.isArray(rawRel)) {
                userRelationships = rawRel;
            } else {
                userRelationships = coerceReviewArrayAnswer(rawRel);
            }
            const unansweredMatching = userRelationships.length === 0;
            
            // Cria um mapa para facilitar a busca: esquerda -> direita
            const correctMap = {};
            correctRelationships.forEach(rel => {
                correctMap[rel.esquerda] = rel.direita;
            });
            
            const userMap = {};
            userRelationships.forEach(rel => {
                userMap[rel.esquerda] = rel.direita;
            });
            
            // Preenche lista à esquerda
            if (leftList && exercicio.coluna_esquerda) {
                leftList.innerHTML = '';
                exercicio.coluna_esquerda.forEach(item => {
                    const listItem = document.createElement('div');
                    listItem.className = 'revisar-page-7-list-item';
                    fillCmReviewItemEl(listItem, item);
                    leftList.appendChild(listItem);
                });
            }
            
            // Preenche coluna "Resposta Certa"
            if (correctAnswersContainer && exercicio.coluna_esquerda && exercicio.coluna_direita) {
                correctAnswersContainer.innerHTML = '';
                exercicio.coluna_esquerda.forEach(leftItem => {
                    const rightId = correctMap[leftItem.id];
                    const rightItem = exercicio.coluna_direita.find(item => item.id === rightId);
                    if (rightItem) {
                        const btn = document.createElement('div');
                        btn.className = 'revisar-page-7-answer-btn-vertical revisar-page-7-answer-correct';
                        fillCmReviewItemEl(btn, rightItem);
                        btn.style.pointerEvents = 'none';
                        btn.style.cursor = 'default';
                        correctAnswersContainer.appendChild(btn);
                    }
                });
            }
            
            // Preenche coluna "Sua Resposta"
            if (userAnswersContainer && exercicio.coluna_esquerda && exercicio.coluna_direita) {
                userAnswersContainer.innerHTML = '';
                exercicio.coluna_esquerda.forEach(leftItem => {
                    const userRightId = userMap[leftItem.id];
                    const correctRightId = correctMap[leftItem.id];
                    
                    if (userRightId) {
                        const rightItem = exercicio.coluna_direita.find(item => item.id === userRightId);
                        if (rightItem) {
                            const btn = document.createElement('div');
                            // Verifica se o relacionamento está correto
                            const isCorrect = userRightId === correctRightId;
                            btn.className = `revisar-page-7-answer-btn-vertical ${isCorrect ? 'revisar-page-7-answer-correct' : 'revisar-page-7-answer-incorrect'}`;
                            fillCmReviewItemEl(btn, rightItem);
                            btn.style.pointerEvents = 'none';
                            btn.style.cursor = 'default';
                            userAnswersContainer.appendChild(btn);
                        }
                    } else {
                        // Se o usuário não relacionou este item, mostra vazio ou placeholder
                        const btn = document.createElement('div');
                        btn.className = 'revisar-page-7-answer-btn-vertical revisar-page-7-answer-incorrect';
                        btn.textContent = '-';
                        btn.style.pointerEvents = 'none';
                        btn.style.cursor = 'default';
                        userAnswersContainer.appendChild(btn);
                    }
                });
            }
            
            // Verifica se todas as respostas estão corretas
            let allCorrect = true;
            if (userRelationships.length === correctRelationships.length) {
                correctRelationships.forEach(correctRel => {
                    const userRel = userRelationships.find(rel => 
                        rel.esquerda === correctRel.esquerda && rel.direita === correctRel.direita
                    );
                    if (!userRel) {
                        allCorrect = false;
                    }
                });
            } else {
                allCorrect = false;
            }
            
            if (feedbackText) {
                feedbackText.textContent = unansweredMatching
                    ? 'Não há associações registadas — vê a coluna correta ao lado.'
                    : (allCorrect
                        ? 'Relacionaste todas as colunas corretamente!'
                        : 'Algumas associações estão incorretas ou em falta.');
            }
            setReviewUnansweredInfoHint(block, unansweredMatching);
            if (typeof window.mpHydrateProtectedExerciseImages === 'function') {
                window.mpHydrateProtectedExerciseImages(block);
            }
        }
        
        // Text Input (Fill in the Blanks)
        if (exercicio.tipo === 'text_input') {
            const questionDesc = block.querySelector('.revisar-page-8-question-description');
            const fillBlanksContainer = block.querySelector('.revisar-page-8-fill-blanks-container');
            const fillBlanksText = block.querySelector('.revisar-page-8-fill-blanks-text');
            const feedbackText = block.querySelector('.revisar-page-8-feedback-text');

            if (questionDesc) questionDesc.textContent = exercicio.descricao || '';
            
            const correctAnswersArray = exercicio.lacunas
                ? exercicio.lacunas.map((l) => {
                    if (Array.isArray(l.respostas_aceites) && l.respostas_aceites.length) {
                        return l.respostas_aceites.map((x) => String(x).toLowerCase().trim()).filter(Boolean);
                    }
                    const s = (l.resposta_correta || '').toLowerCase().trim();
                    return s ? [s] : [];
                })
                : [];
            const rawTextInput = resolveReviewUserAnswerRaw(page, exercicio, reviewIndex);
            const userAnswersArray = Array.isArray(rawTextInput) ? rawTextInput : coerceReviewArrayAnswer(rawTextInput);
            const nLacunas = exercicio.lacunas ? exercicio.lacunas.length : 0;
            const anyLacunaFilled = nLacunas > 0 && exercicio.lacunas.some((_, index) => String(userAnswersArray[index] || '').trim() !== '');
            const unansweredTextInput = nLacunas > 0 && !anyLacunaFilled;

            const allCorrect = correctAnswersArray.length > 0 &&
                correctAnswersArray.length === userAnswersArray.length &&
                correctAnswersArray.every((acceptableList, index) => {
                    const userAnswer = (userAnswersArray[index] || '').toLowerCase().trim();
                    return acceptableList.some((a) => userAnswer === a);
                });
            
            // Constrói o texto da frase com as respostas
            if (fillBlanksText && exercicio.lacunas) {
                let htmlContent = '';
                
                exercicio.lacunas.forEach((lacuna, index) => {
                    // Adiciona texto antes da lacuna
                    if (lacuna.texto_antes) {
                        htmlContent += lacuna.texto_antes + ' ';
                    }
                    
                    // Resposta do usuário e resposta correta
                    const userAnswer = (userAnswersArray[index] || '').trim();
                    const acceptableTi = Array.isArray(lacuna.respostas_aceites) && lacuna.respostas_aceites.length
                        ? lacuna.respostas_aceites.map((x) => String(x).trim()).filter(Boolean)
                        : [(lacuna.resposta_correta || '').trim()].filter(Boolean);
                    const correctAnswer = acceptableTi[0] || '';
                    const isCorrect = acceptableTi.some((c) => userAnswer.toLowerCase() === c.toLowerCase());
                    
                    // Se há resposta errada e correta, envolve em um container com linha única
                    if (userAnswer && !isCorrect && correctAnswer) {
                        htmlContent += `<span class="revisar-page-8-answers-container">`;
                        htmlContent += `<span class="revisar-page-8-wrong-answer">${userAnswer}</span> `;
                        htmlContent += `<span class="revisar-page-8-correct-answer">${correctAnswer}</span>`;
                        htmlContent += `</span>`;
                    } else if (correctAnswer) {
                        if (!userAnswer) {
                            htmlContent += `<span class="revisar-page-8-answers-container revisar-page-8-answers-container--empty">`;
                            htmlContent += `<span class="revisar-page-8-lacuna-missing">Em branco</span>`;
                            htmlContent += `<span class="revisar-page-8-correct-answer">${correctAnswer}</span>`;
                            htmlContent += `</span>`;
                        } else {
                            htmlContent += `<span class="revisar-page-8-correct-answer">${correctAnswer}</span>`;
                        }
                    }
                    
                    // Adiciona texto depois da lacuna
                    if (lacuna.texto_depois) {
                        htmlContent += ' ' + lacuna.texto_depois;
                    }
                    
                    // Adiciona espaço se não for a última lacuna
                    if (index < exercicio.lacunas.length - 1) {
                        htmlContent += ' ';
                    }
                });
                
                fillBlanksText.innerHTML = htmlContent;
            }
            
            if (feedbackText) {
                feedbackText.textContent = unansweredTextInput
                    ? 'Não há texto nas lacunas — vê a solução no enunciado.'
                    : (allCorrect ? 'Preenchiste todas as lacunas corretamente!' : 'Uma ou mais lacunas estão incorretas ou em falta.');
            }
            setReviewUnansweredInfoHint(block, unansweredTextInput);
        }
        
        // Fill Blanks (Complete Words with Options)
        if (exercicio.tipo === 'fill_blanks') {
            const sentenceText = block.querySelector('.revisar-page-9-sentence-text');
            const feedbackText = block.querySelector('.revisar-page-9-feedback-text');
            
            // Palavras corretas do JSON (ordenadas alfabeticamente para comparação)
            const correctWords = exercicio.lacunas 
                ? exercicio.lacunas.map(l => l.palavra).sort()
                : [];
            const rawFill = resolveReviewUserAnswerRaw(page, exercicio, reviewIndex);
            const userWords = Array.isArray(rawFill) ? rawFill : coerceReviewArrayAnswer(rawFill);
            const unansweredFill = correctWords.length > 0 && userWords.length === 0;

            const allCorrect = correctWords.length > 0 &&
                correctWords.length === userWords.length &&
                correctWords.every((word, index) =>
                    word.toLowerCase().trim() === (userWords[index] || '').toLowerCase().trim()
                );
            
            // Cria um mapa das palavras corretas por posição
            const correctWordsByPosition = {};
            if (exercicio.lacunas) {
                exercicio.lacunas.forEach(lacuna => {
                    correctWordsByPosition[lacuna.posicao] = lacuna.palavra;
                });
            }
            
            // Cria um conjunto das palavras do usuário para verificar se cada palavra correta foi escolhida
            const userWordsSet = new Set(userWords.map(w => w.toLowerCase().trim()));
            
            // Constrói a frase com as palavras preenchidas
            if (sentenceText && exercicio.frase) {
                // Divide a frase por lacunas com 6+ underscores (evita sobras "__")
                const partes = String(exercicio.frase).split(/_{6,}/g);
                let htmlContent = '';
                
                // Ordena as lacunas por posição para garantir ordem correta na frase
                const sortedLacunas = exercicio.lacunas 
                    ? [...exercicio.lacunas].sort((a, b) => a.posicao - b.posicao)
                    : [];
                
                partes.forEach((parte, index) => {
                    // Adiciona a parte da frase
                    htmlContent += parte;
                    
                    // Se não for a última parte, adiciona as palavras (usuário e correta)
                    if (index < partes.length - 1 && sortedLacunas[index]) {
                        const lacuna = sortedLacunas[index];
                        const correctWord = lacuna.palavra || '';
                        const correctWordLower = correctWord.toLowerCase().trim();
                        
                        // Verifica se o usuário escolheu esta palavra correta
                        const userChoseCorrect = userWordsSet.has(correctWordLower);
                        
                        // Encontra a palavra errada do usuário (se houver) que foi colocada nesta posição
                        // Como não temos a ordem exata, vamos assumir que se o usuário não escolheu a correta,
                        // ele escolheu uma palavra errada (que não está nas palavras corretas)
                        let userWrongWord = '';
                        if (!userChoseCorrect && userWords.length > 0) {
                            // Encontra uma palavra do usuário que não está nas corretas
                            const wrongWord = userWords.find(w => 
                                !correctWords.some(cw => cw.toLowerCase().trim() === w.toLowerCase().trim())
                            );
                            if (wrongWord) {
                                userWrongWord = wrongWord;
                            }
                        }
                        
                        htmlContent += '<span class="revisar-page-9-words-container'
                            + (unansweredFill ? ' revisar-page-9-words-container--empty' : '')
                            + '">';

                        if (unansweredFill && correctWord) {
                            htmlContent += `<span class="revisar-page-9-lacuna-missing">Em branco</span>`;
                            htmlContent += `<span class="revisar-page-9-word-correct">${correctWord}</span>`;
                        } else {
                            if (userWrongWord && !userChoseCorrect) {
                                htmlContent += `<span class="revisar-page-9-word-wrong">${userWrongWord}</span> `;
                            }
                            if (correctWord) {
                                htmlContent += `<span class="revisar-page-9-word-correct">${correctWord}</span>`;
                            }
                        }

                        htmlContent += '</span>';
                    }
                });
                
                sentenceText.innerHTML = htmlContent;
            }
            
            if (feedbackText) {
                feedbackText.textContent = unansweredFill
                    ? 'Não escolheste palavras nas lacunas — a solução aparece na frase.'
                    : (allCorrect ? 'Preenchiste todas as palavras corretamente!' : 'Uma ou mais palavras estão incorretas ou em falta.');
            }
            setReviewUnansweredInfoHint(block, unansweredFill);
        }
        
        // Map Drag
        if (exercicio.tipo === 'map_drag') {
            const questionText = block.querySelector('.revisar-page-6-question-text');
            const questionDesc = block.querySelector('.revisar-page-6-question-description');
            const mapContainer = block.querySelector('.revisar-page-6-map-container');
            const feedbackText = block.querySelector('.revisar-page-6-feedback-text');
            
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) {
                const desc = exercicio.descricao || '';
                if (desc !== '') {
                    questionDesc.textContent = desc;
                }
            }
            
            const correctCoord = exercicio.coordenada_correta || null;
            let userAnswer = resolveReviewUserAnswerRaw(page, exercicio, reviewIndex);
            if (typeof userAnswer === 'string' && userAnswer.trim().startsWith('{')) {
                try {
                    userAnswer = JSON.parse(userAnswer);
                } catch (_) {
                    userAnswer = null;
                }
            }
            let userCoord = null;

            if (userAnswer && typeof userAnswer === 'object' && userAnswer.x !== undefined && userAnswer.y !== undefined) {
                userCoord = { x: Number(userAnswer.x), y: Number(userAnswer.y) };
            }
            
            // Validação com raio de 40px
            let isCorrect = false;
            if (correctCoord && userCoord) {
                const distance = Math.sqrt(
                    Math.pow(userCoord.x - correctCoord.x, 2) + 
                    Math.pow(userCoord.y - correctCoord.y, 2)
                );
                isCorrect = distance <= 40;
            }
            
            const existingMarkers = mapContainer.querySelectorAll('.revisar-page-6-map-marker');
            existingMarkers.forEach((m) => m.remove());

            if (mapContainer && correctCoord) {
                if (userCoord && !isCorrect) {
                    appendReviewMarker(mapContainer, correctCoord.x, correctCoord.y, 'matched', {
                        message: 'Devia ter marcado aqui.',
                    });
                    appendReviewMarker(mapContainer, userCoord.x, userCoord.y, 'wrong_user', {});
                } else if (userCoord && isCorrect) {
                    appendReviewMarker(mapContainer, userCoord.x, userCoord.y, 'matched', {});
                } else {
                    appendReviewMarker(mapContainer, correctCoord.x, correctCoord.y, 'matched', {
                        message: 'Não marcou. O local correto era aqui.',
                    });
                }
            }
            
            if (feedbackText) {
                if (isCorrect) {
                    feedbackText.textContent = 'Marcaste a localização correta!';
                } else if (userCoord) {
                    feedbackText.textContent = 'Marcaste a região errada.';
                } else {
                    feedbackText.textContent = 'Não marcaste nenhuma localização — o ponto indicado é o correto.';
                }
            }
            setReviewUnansweredInfoHint(block, !userCoord);
        }

        // Image multi points — regiões (polígonos) + cliques normalizados
        if (exercicio.tipo === 'image_multi_points') {
            const questionText = block.querySelector('.revisar-page-6-question-text');
            const questionDesc = block.querySelector('.revisar-page-6-question-description');
            const mapContainer = block.querySelector('.revisar-page-6-map-container');
            const mapImage = block.querySelector('.revisar-page-6-map-image');
            const feedbackText = block.querySelector('.revisar-page-6-feedback-text');
            if (questionText) questionText.textContent = exercicio.titulo || '';
            if (questionDesc) questionDesc.textContent = exercicio.descricao || '';
            let coordRaw = exercicio.coordenada_correta;
            if (typeof coordRaw === 'string') {
                try { coordRaw = JSON.parse(coordRaw); } catch (_) { coordRaw = []; }
            }
            if (!Array.isArray(coordRaw)) coordRaw = [];
            const exIdKey = exercicio && exercicio.id != null ? String(exercicio.id) : '';
            let isCorrect = false;

            function drawImageMultiMarkers() {
                if (!mapContainer || !mapImage) return;
                const cRect = mapContainer.getBoundingClientRect();
                const iRect = mapImage.getBoundingClientRect();
                if (cRect.width < 2 || cRect.height < 2 || iRect.width < 2 || iRect.height < 2) {
                    return;
                }
                const nwCheck = Number(mapImage.naturalWidth) || 0;
                const nhCheck = Number(mapImage.naturalHeight) || 0;
                if (nwCheck < 1 || nhCheck < 1) {
                    return;
                }
                const markersMount = mapContainer.querySelector('.revisar-page-6-map-markers') || mapContainer;
                markersMount.querySelectorAll('.revisar-page-6-map-marker').forEach(m => m.remove());
                mapContainer.querySelectorAll('.revisar-page-6-regions-svg').forEach(s => s.remove());

                const nestedByPage = userAnswers && typeof userAnswers === 'object' && !Array.isArray(userAnswers)
                    ? (userAnswers.byPage && (userAnswers.byPage[page] ?? userAnswers.byPage[String(page)]))
                    : undefined;
                const rowsLegacy = Array.isArray(userAnswers)
                    ? userAnswers
                    : (Array.isArray(userAnswers?.respostas) ? userAnswers.respostas : []);
                const foundLegacy = rowsLegacy.length > 0
                    ? rowsLegacy.find((row) => {
                        if (!row || typeof row !== 'object') return false;
                        const rowExId = row.exercicio_id ?? row.exercicioId ?? row.id;
                        const rowPage = row.page ?? row.pagina;
                        if (exIdKey && rowExId != null && String(rowExId) === exIdKey) return true;
                        if (rowPage != null && Number(rowPage) === Number(page)) return true;
                        return false;
                    })
                    : null;
                const rawFromLegacy = foundLegacy
                    ? pickAnswerRawFromResponseRow(foundLegacy)
                    : undefined;
                const rowByExercise = exIdKey ? cachedRowsByExerciseId[exIdKey] : null;
                const rawUserCoords = resolveImageMultiUserRaw(page, exIdKey, nestedByPage, rowByExercise, rawFromLegacy);
                const userArr = parseImagePoints(rawUserCoords);

                const Mp = window.MpImageMultiRegions;
                if (!Mp || typeof Mp.regionsFromCoordenadaCorreta !== 'function') {
                    if (feedbackText) feedbackText.textContent = 'Não foi possível carregar as regiões corretas.';
                    setReviewUnansweredInfoHint(block, userArr.length === 0);
                    return;
                }
                // Mesmo pipeline que mp_image_multi_regions (assign) — a projeção antes usava coords brutas e caía no ramo legado (cantos errados).
                const userArrNorm = typeof Mp.normalizeUserPoint === 'function'
                    ? userArr.map((pt) => Mp.normalizeUserPoint(pt))
                    : userArr.slice();
                const regions = Mp.regionsFromCoordenadaCorreta(coordRaw);
                const assign = typeof Mp.assignUsersToRegions === 'function'
                    ? Mp.assignUsersToRegions(userArr, regions)
                    : { matchedForRegion: [], used: new Set() };
                isCorrect = typeof Mp.matchUserPointsToRegions === 'function'
                    ? Mp.matchUserPointsToRegions(userArr, regions)
                    : false;

                const projectedUser = userArrNorm.map((pt) => projectReviewPointToContainer(pt, mapContainer, mapImage));

                // Regiões por marcar: só centróide azul (área certa onde faltou clique).
                if (regions.length > 0 && typeof Mp.polygonCentroid === 'function') {
                    regions.forEach((poly, regionIdx) => {
                        if (assign.matchedForRegion[regionIdx]) return;
                        const c = Mp.polygonCentroid(poly);
                        const cNorm = typeof Mp.normalizeUserPoint === 'function' ? Mp.normalizeUserPoint(c) : c;
                        const posCentroid = projectReviewPointToContainer(cNorm, mapContainer, mapImage);
                        if (!posCentroid) return;
                        appendReviewMarker(markersMount, posCentroid.left, posCentroid.top, 'correct_missed', {}, mapContainer);
                    });
                }

                // Cada clique gravado: sempre no sítio projetado — verde se caiu numa região, vermelho se não.
                const usedSet = assign.used && typeof assign.used.has === 'function' ? assign.used : new Set();
                for (let j = 0; j < projectedUser.length; j++) {
                    const userPos = projectedUser[j];
                    if (!userPos || !Number.isFinite(userPos.left) || !Number.isFinite(userPos.top)) continue;
                    if (usedSet.has(j)) {
                        appendReviewMarker(markersMount, userPos.left, userPos.top, 'matched', {}, mapContainer);
                    } else {
                        appendReviewMarker(markersMount, userPos.left, userPos.top, 'wrong_user', {}, mapContainer);
                    }
                }

                if (feedbackText) {
                    if (regions.length === 0) {
                        feedbackText.textContent = userArr.length > 0 ? 'Sem regiões definidas no exercício.' : 'Não marcaste nenhum ponto.';
                    } else if (isCorrect) {
                        feedbackText.textContent = regions.length === 1
                            ? 'Marcaste o ponto correto!'
                            : 'Marcaste todos os pontos corretos!';
                    } else if (userArr.length > 0) {
                        feedbackText.textContent = 'Alguns cliques não ficaram nas áreas corretas.';
                    } else {
                        feedbackText.textContent = 'Não marcaste nenhum ponto — vê as áreas corretas assinaladas na imagem.';
                    }
                }
                setReviewUnansweredInfoHint(block, userArr.length === 0);
            }

            block._mpRedrawImageMulti = drawImageMultiMarkers;

            if (!block._mpImageMultiIo && typeof IntersectionObserver !== 'undefined') {
                block._mpImageMultiIo = new IntersectionObserver((entries) => {
                    entries.forEach((en) => {
                        if (!en.isIntersecting) return;
                        const br = en.boundingClientRect;
                        if (br.width < 2 || br.height < 2) return;
                        if (typeof block._mpRedrawImageMulti === 'function') {
                            requestAnimationFrame(() => {
                                block._mpRedrawImageMulti();
                                requestAnimationFrame(() => block._mpRedrawImageMulti());
                            });
                        }
                    });
                }, { root: null, threshold: 0.01 });
                block._mpImageMultiIo.observe(block);
            }

            if (mapImage) {
                const url = (exercicio.texto || '').trim();
                if (url) {
                    if (isProtectedAnexoUrl(url)) {
                        const token = getReviewAuthToken();
                        if (token) {
                            fetch(new URL(url, window.location.origin).toString(), {
                                headers: { 'Authorization': `Bearer ${token}` }
                            })
                                .then(resp => (resp.ok ? resp.blob() : null))
                                .then(blob => {
                                    if (blob) {
                                        mapImage.src = URL.createObjectURL(blob);
                                    } else {
                                        mapImage.src = url;
                                    }
                                })
                                .catch(() => { mapImage.src = url; });
                        } else {
                            mapImage.src = url;
                        }
                    } else {
                        mapImage.src = url;
                    }
                }

                function scheduleImageMultiMarkerDraw() {
                    const run = () => drawImageMultiMarkers();
                    run();
                    requestAnimationFrame(() => {
                        run();
                        requestAnimationFrame(run);
                    });
                    setTimeout(run, 80);
                    setTimeout(run, 300);
                }
                if (mapImage.complete && mapImage.naturalWidth > 0) {
                    scheduleImageMultiMarkerDraw();
                } else {
                    mapImage.addEventListener('load', scheduleImageMultiMarkerDraw, { once: true });
                }
            } else {
                drawImageMultiMarkers();
            }

        }
        
        // Outros tipos de página podem ser adicionados aqui
    });
    scheduleRevisarCardHeightReflow();
    if (typeof window.mpHydrateProtectedExerciseImages === 'function') {
        window.mpHydrateProtectedExerciseImages(document);
    }
}

/** Se a revisão abrir sem ?ret_modo= após Praticar, recarrega com o modo certo (exercícios alinhados). */
function mpEnsureRevisaoModoFromCache() {
    if (window.disciplinaId == null || window.atividadeId == null) return;
    const params = new URLSearchParams(window.location.search || '');
    const retModo = params.get('ret_modo');
    if (retModo === 'aprender' || retModo === 'praticar') return;

    let modo = '';
    try {
        const cacheKey = 'exercise_' + window.disciplinaId + '_' + window.atividadeId;
        const raw = localStorage.getItem(cacheKey) || sessionStorage.getItem(cacheKey);
        if (raw) {
            const data = JSON.parse(raw);
            modo = String(data.modoExercicio || '').toLowerCase();
        }
    } catch (_) {}
    if (modo !== 'praticar') {
        try {
            modo = String(sessionStorage.getItem('mp_last_aprender_modo') || '').toLowerCase();
        } catch (_) {
            modo = '';
        }
    }
    if (modo !== 'praticar') return;

    params.set('ret_modo', 'praticar');
    const qs = params.toString();
    window.location.replace(window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
}

document.addEventListener('DOMContentLoaded', async function() {
    mpEnsureRevisaoModoFromCache();
    // Página de revisão standalone (template dinâmico): só .revisar-content-area, sem .content-area do aprender
    const isStandaloneRevisao = document.querySelector('.revisar-content-area') && !document.querySelector('.content-area');
    if (isStandaloneRevisao) {
        isReviewMode = true;
        const pages = document.querySelectorAll('.revisar-content-area .revisar-page');
        totalReviewPages = pages.length;
        currentReviewPage = 1;
    }

    function revisarPrefersReducedMotion() {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    /** Título do header: fade só na 1.ª abertura desta URL nesta sessão (antes de await / I/O). */
    function initMpRevisarHeaderTitleFirstFade() {
        const titleEl = document.getElementById('mpRevisarHeaderTitle');
        if (!titleEl) return;
        const storageKey = 'mpRevisarHeaderTitleFade:' + String(location.pathname || '') + String(location.search || '');
        let alreadySeen = false;
        try {
            alreadySeen = sessionStorage.getItem(storageKey) === '1';
        } catch (_) {}
        if (alreadySeen) return;
        if (revisarPrefersReducedMotion()) {
            try {
                sessionStorage.setItem(storageKey, '1');
            } catch (_) {}
            return;
        }
        titleEl.classList.add('mp-revisar-header-title--await-fade');
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                titleEl.classList.add('mp-revisar-header-title--first-fade');
            });
        });
        let settled = false;
        function settle() {
            if (settled) return;
            settled = true;
            try {
                sessionStorage.setItem(storageKey, '1');
            } catch (_) {}
            titleEl.classList.remove('mp-revisar-header-title--await-fade', 'mp-revisar-header-title--first-fade');
            titleEl.removeEventListener('animationend', onAnimEnd);
        }
        function onAnimEnd(e) {
            if (e.target !== titleEl) return;
            const n = e.animationName || '';
            if (n && String(n).indexOf('mpRevisarHeaderTitleFadeIn') === -1) return;
            settle();
        }
        titleEl.addEventListener('animationend', onAnimEnd);
        setTimeout(function () {
            if (!settled) settle();
        }, 1300);
    }

    /** Card branco (#mpRevisarCardShell): fade na 1.ª visita à revisão nesta sessão. */
    function initMpRevisarShellFirstFade() {
        const shell = document.getElementById('mpRevisarCardShell');
        if (!shell || !isStandaloneRevisao) return;
        const storageKey = 'mpRevisarShellFade:' + String(location.pathname || '') + String(location.search || '');
        if (revisarPrefersReducedMotion()) {
            shell.classList.add('mp-revisar-shell-fade-in');
            try {
                sessionStorage.setItem(storageKey, '1');
            } catch (_) {}
            return;
        }
        let alreadySeen = false;
        try {
            alreadySeen = sessionStorage.getItem(storageKey) === '1';
        } catch (_) {}
        if (alreadySeen) {
            shell.classList.add('mp-revisar-shell-fade-in');
            return;
        }
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                shell.classList.add('mp-revisar-shell-fade-in');
            });
        });
        try {
            sessionStorage.setItem(storageKey, '1');
        } catch (_) {}
    }

    initMpRevisarHeaderTitleFirstFade();
    initMpRevisarShellFirstFade();

    function buildReturnAprenderExerciseUrl() {
        const urlPath = window.location.pathname || '';
        const match = urlPath.match(/\/revisao\/(\d+)\/(\d+)/);
        if (!match) return null;
        const d = match[1];
        const a = match[2];
        const params = new URLSearchParams(window.location.search || '');
        let resume = params.get('ret_resume_page');
        if (resume == null || String(resume).trim() === '') {
            resume = params.get('focus_page');
        }
        const retModo = params.get('ret_modo');
        let modo = retModo;
        if (modo !== 'aprender' && modo !== 'praticar') {
            try {
                modo = sessionStorage.getItem('mp_last_aprender_modo') || '';
            } catch (_) {
                modo = '';
            }
        }
        const out = new URLSearchParams();
        const pr = parseInt(resume != null && String(resume).trim() !== '' ? resume : '1', 10);
        if (Number.isFinite(pr) && pr >= 1) {
            out.set('resume_page', String(pr));
        }
        out.set('from_revisao', '1');
        const qs = out.toString();
        if (modo === 'praticar') {
            return `/dash/praticar/${d}/${a}${qs ? `?${qs}` : ''}`;
        }
        return `/dash/aprender/${d}/${a}${qs ? `?${qs}` : ''}`;
    }

    // Carrega dados do cache ou do servidor
    loadExerciseData();
    syncImageMultiGabaritoFromEmbutidoPhp();
    const apiRowsRevisao = await hydrateAnswersFromApi();
    await enrichImageMultiCoordenadaFromApi();
    syncImageMultiGabaritoFromEmbutidoPhp();
    extractCorrectAnswersFromJSON();
    if (window.MpAprenderInspector && typeof window.MpAprenderInspector.finalizeRevisaoSnapshot === 'function') {
        window.MpAprenderInspector.finalizeRevisaoSnapshot({
            apiRowsFromBrowser: apiRowsRevisao,
            disciplinaId: window.disciplinaId,
            atividadeId: window.atividadeId
        });
    }
    syncImageMultiAnswersFromUserAnswers(
        (exerciseData && Array.isArray(exerciseData.exercicios))
            ? exerciseData.exercicios
            : (window.exerciciosData && Array.isArray(window.exerciciosData.exercicios) ? window.exerciciosData.exercicios : [])
    );

    // Preenche as páginas com os dados (cores certo/errado e texto do card)
    populateReviewPages();
    if (typeof window.mpHydrateProtectedExerciseImages === 'function') {
        await window.mpHydrateProtectedExerciseImages(document);
    }
    requestAnimationFrame(refreshActiveImageMultiReviewDraw);
    setTimeout(refreshActiveImageMultiReviewDraw, 100);
    
    scheduleRevisarCardHeightReflow();
    
    // Botão de fechar
    const closeBtn = document.querySelector('.revisar-close-btn');
    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            // Extrai disciplinaId e atividadeId da URL ou das variáveis globais
            let disciplinaId = null;
            let atividadeId = null;
            
            // Tenta extrair da URL
            const urlPath = window.location.pathname;
            const match = urlPath.match(/\/revisao\/(\d+)\/(\d+)/);
            if (match) {
                disciplinaId = match[1];
                atividadeId = match[2];
            } else if (window.disciplinaId !== null && window.atividadeId !== null) {
                // Usa variáveis globais se disponíveis
                disciplinaId = window.disciplinaId;
                atividadeId = window.atividadeId;
            }
            
            if (disciplinaId && atividadeId) {
                if (window.mpNavigate) window.mpNavigate(`/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`);
                else window.location.href = `/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`;
            } else {
                window.history.back();
            }
        });
    }

    // Botões de ação
    const actionButtons = document.querySelectorAll('.revisar-action-btn');
    actionButtons.forEach((btn, index) => {
        btn.addEventListener('click', function() {
            // Adicione aqui a lógica específica para cada botão
        });
    });

    // Botões de navegação
    const nextBtn = document.getElementById('revisarNextBtn');
    const prevBtn = document.getElementById('revisarPrevBtn');
    function syncReviewIndexFromDom() {
        const pages = Array.from(document.querySelectorAll('.revisar-content-area .revisar-page'));
        if (pages.length === 0) return;
        totalReviewPages = pages.length;
        const activeIdx = pages.findIndex(p => p.classList.contains('active'));
        if (activeIdx >= 0) {
            currentReviewPage = activeIdx + 1;
        } else {
            currentReviewPage = Math.max(1, Math.min(currentReviewPage, totalReviewPages));
        }
    }

    if (nextBtn) {
        nextBtn.addEventListener('click', function() {
            if (isReviewMode) {
                syncReviewIndexFromDom();
                if (currentReviewPage < totalReviewPages) {
                    currentReviewPage++;
                    updatePage();
                }
            } else {
                if (currentPage < totalPages) {
                    currentPage++;
                    if (currentPage === 2) currentPage = 3;
                    updatePage();
                }
            }
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function() {
            if (isReviewMode) {
                syncReviewIndexFromDom();
                // Caso especial: revisão com apenas 1 página deve permitir "voltar" para a tela anterior.
                if (totalReviewPages <= 1) {
                    let disciplinaId = null;
                    let atividadeId = null;
                    const urlPath = window.location.pathname;
                    const match = urlPath.match(/\/revisao\/(\d+)\/(\d+)/);
                    if (match) {
                        disciplinaId = match[1];
                        atividadeId = match[2];
                    } else if (window.disciplinaId !== null && window.atividadeId !== null) {
                        disciplinaId = window.disciplinaId;
                        atividadeId = window.atividadeId;
                    }
                    if (disciplinaId && atividadeId) {
                        if (window.mpNavigate) window.mpNavigate(`/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`);
                        else window.location.href = `/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`;
                    } else {
                        window.history.back();
                    }
                    return;
                }
                if (currentReviewPage > 1) {
                    currentReviewPage--;
                    updatePage();
                }
            } else {
                if (currentPage > 3) {
                    currentPage--;
                    if (currentPage === 2) currentPage = 3;
                    updatePage();
                }
            }
        });
    }

    // Botão Finalizar
    const finishBtn = document.getElementById('revisarFinishBtn');
    if (finishBtn) {
        finishBtn.addEventListener('click', function() {
            // Extrai disciplinaId e atividadeId da URL ou das variáveis globais
            let disciplinaId = null;
            let atividadeId = null;
            
            // Tenta extrair da URL
            const urlPath = window.location.pathname;
            const match = urlPath.match(/\/revisao\/(\d+)\/(\d+)/);
            if (match) {
                disciplinaId = match[1];
                atividadeId = match[2];
            } else if (window.disciplinaId !== null && window.atividadeId !== null) {
                // Usa variáveis globais se disponíveis
                disciplinaId = window.disciplinaId;
                atividadeId = window.atividadeId;
            }
            
            if (disciplinaId && atividadeId) {
                if (window.mpNavigate) window.mpNavigate(`/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`);
                else window.location.href = `/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`;
            } else {
                window.history.back();
            }
        });
    }

    // Botões de resposta (múltipla escolha) - Page 2
    const answerButtons = document.querySelectorAll('.revisar-page-2-answer-btn');
    answerButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            // Remove seleção anterior
            answerButtons.forEach(b => b.classList.remove('selected'));
            // Adiciona seleção atual
            this.classList.add('selected');
        });
    });

    // Botões de resposta (múltipla escolha) - Page 3
    // Na página de revisão, os botões não são clicáveis, apenas mostram o feedback visual
    const answerButtonsPage3 = document.querySelectorAll('.revisar-page-3-answer-btn');
    answerButtonsPage3.forEach(btn => {
        btn.style.pointerEvents = 'none';
        btn.style.cursor = 'default';
    });

    // Botões Verdadeiro/Falso - Page 4
    // Na página de revisão, os botões não são clicáveis, apenas mostram o feedback visual
    const trueBtn = document.querySelector('.revisar-page-4-true-btn');
    const falseBtn = document.querySelector('.revisar-page-4-false-btn');
    
    if (trueBtn && falseBtn) {
        trueBtn.style.pointerEvents = 'none';
        trueBtn.style.cursor = 'default';
        falseBtn.style.pointerEvents = 'none';
        falseBtn.style.cursor = 'default';
    }

    // Funcionalidade de drag and drop para reordenar opções verticais (página 4)
    let dragState = {
        draggedElement: null,
        placeholder: null,
        isDragging: false,
        startY: 0,
        currentY: 0,
        touchId: null,
        moveHandler: null,
        endHandler: null
    };
    
    function initDragAndDrop() {
        const answersContainer = document.querySelector('.revisar-page-5-answers-vertical');
        if (!answersContainer) return;
        
        // Limpa estado anterior e remove listeners antigos
        cleanupDragState();
        
        const items = Array.from(answersContainer.querySelectorAll('.revisar-page-5-answer-btn-vertical'));
        
        items.forEach((item, index) => {
            item.dataset.index = index;
            item.removeAttribute('draggable');
            
            // Remove listeners antigos se existirem
            const newItem = item.cloneNode(true);
            item.parentNode.replaceChild(newItem, item);
        });
        
        // Re-seleciona os itens após clonar
        const freshItems = Array.from(answersContainer.querySelectorAll('.revisar-page-5-answer-btn-vertical'));
        
        freshItems.forEach((item, index) => {
            item.dataset.index = index;
            
            item.addEventListener('mousedown', (e) => startDrag(e, item, false));
            item.addEventListener('touchstart', (e) => startDrag(e, item, true), { passive: false });
        });
        
        function startDrag(e, item, isTouch) {
            if (dragState.draggedElement) return;
            
            e.preventDefault();
            e.stopPropagation();
            
            const clientY = isTouch ? e.touches[0].clientY : e.clientY;
            const touchId = isTouch ? e.touches[0].identifier : null;
            
            dragState.draggedElement = item;
            dragState.startY = clientY;
            dragState.currentY = clientY;
            dragState.isDragging = false;
            dragState.touchId = touchId;
            
            // Cria placeholder
            const rect = item.getBoundingClientRect();
            dragState.placeholder = document.createElement('div');
            dragState.placeholder.className = 'page-5-answer-btn-vertical drag-placeholder';
            dragState.placeholder.style.height = rect.height + 'px';
            dragState.placeholder.style.margin = '0';
            dragState.placeholder.style.padding = '0';
            
            // Prepara elemento
            item.style.position = 'relative';
            item.style.zIndex = '1000';
            
            // Cria handlers
            dragState.moveHandler = (e) => handleMove(e, isTouch);
            dragState.endHandler = (e) => handleEnd(e, isTouch);
            
            // Adiciona listeners
            if (isTouch) {
                document.addEventListener('touchmove', dragState.moveHandler, { passive: false });
                document.addEventListener('touchend', dragState.endHandler, { passive: false });
                document.addEventListener('touchcancel', dragState.endHandler, { passive: false });
            } else {
                document.addEventListener('mousemove', dragState.moveHandler);
                document.addEventListener('mouseup', dragState.endHandler);
            }
        }
        
        function handleMove(e, isTouch) {
            if (!dragState.draggedElement) return;
            
            let clientY, clientX;
            
            if (isTouch) {
                const touch = Array.from(e.touches).find(t => t.identifier === dragState.touchId);
                if (!touch) return;
                clientY = touch.clientY;
                clientX = touch.clientX;
            } else {
                clientY = e.clientY;
                clientX = e.clientX;
            }
            
            dragState.currentY = clientY;
            const deltaY = dragState.currentY - dragState.startY;
            
            if (Math.abs(deltaY) > 8) {
                if (!dragState.isDragging) {
                    dragState.isDragging = true;
                    dragState.draggedElement.classList.add('dragging');
                    dragState.draggedElement.style.opacity = '0.5';
                    dragState.draggedElement.style.pointerEvents = 'none';
                    
                    // Obtém posição inicial ANTES de mover
                    const rect = dragState.draggedElement.getBoundingClientRect();
                    const containerRect = answersContainer.getBoundingClientRect();
                    
                    // Insere placeholder PRIMEIRO no lugar exato do elemento
                    dragState.placeholder.style.height = rect.height + 'px';
                    answersContainer.insertBefore(dragState.placeholder, dragState.draggedElement);
                    
                    // AGORA muda para absolute e remove do fluxo
                    dragState.draggedElement.style.position = 'absolute';
                    dragState.draggedElement.style.top = (rect.top - containerRect.top) + 'px';
                    dragState.draggedElement.style.left = (rect.left - containerRect.left) + 'px';
                    dragState.draggedElement.style.width = rect.width + 'px';
                    dragState.draggedElement.style.margin = '0';
                    
                    if (isTouch) {
                        document.body.style.overflow = 'hidden';
                    }
                }
                
                // Move visualmente
                const containerRect = answersContainer.getBoundingClientRect();
                const newTop = dragState.startY - containerRect.top + deltaY;
                dragState.draggedElement.style.top = newTop + 'px';
                
                // Encontra item alvo
                const allItems = Array.from(answersContainer.querySelectorAll('.revisar-page-5-answer-btn-vertical'));
                allItems.forEach(i => {
                    if (i !== dragState.draggedElement && i !== dragState.placeholder) {
                        i.classList.remove('drag-over');
                    }
                });
                
                // Encontra item na posição Y
                let targetItem = null;
                for (let item of allItems) {
                    if (item === dragState.draggedElement || item === dragState.placeholder) continue;
                    
                    const rect = item.getBoundingClientRect();
                    if (clientY >= rect.top && clientY <= rect.bottom) {
                        targetItem = item;
                        break;
                    }
                }
                
                if (targetItem) {
                    targetItem.classList.add('drag-over');
                    
                    const rect = targetItem.getBoundingClientRect();
                    const midpoint = rect.top + rect.height / 2;
                    
                    if (clientY < midpoint) {
                        if (dragState.placeholder.parentNode && dragState.placeholder !== targetItem.previousSibling) {
                            answersContainer.insertBefore(dragState.placeholder, targetItem);
                        }
                    } else {
                        if (dragState.placeholder.parentNode) {
                            const next = targetItem.nextSibling;
                            if (next && next !== dragState.placeholder) {
                                answersContainer.insertBefore(dragState.placeholder, next);
                            } else if (next !== dragState.placeholder) {
                                answersContainer.appendChild(dragState.placeholder);
                            }
                        }
                    }
                }
            }
            
            e.preventDefault();
        }
        
        function handleEnd(e, isTouch) {
            if (!dragState.draggedElement) return;
            
            if (isTouch) {
                if (dragState.touchId !== null) {
                    const touch = e.changedTouches ? Array.from(e.changedTouches).find(t => t.identifier === dragState.touchId) : null;
                    if (!touch && e.type !== 'touchcancel') return;
                }
            }
            
            // Remove listeners
            if (dragState.moveHandler) {
                document.removeEventListener('mousemove', dragState.moveHandler);
                document.removeEventListener('touchmove', dragState.moveHandler);
            }
            if (dragState.endHandler) {
                document.removeEventListener('mouseup', dragState.endHandler);
                document.removeEventListener('touchend', dragState.endHandler);
                document.removeEventListener('touchcancel', dragState.endHandler);
            }
            
            if (isTouch) {
                document.body.style.overflow = '';
            }
            
            if (dragState.isDragging) {
                // Move elemento para posição do placeholder
                if (dragState.placeholder && dragState.placeholder.parentNode) {
                    answersContainer.insertBefore(dragState.draggedElement, dragState.placeholder);
                    answersContainer.removeChild(dragState.placeholder);
                }
                
                // Limpa estilos
                const el = dragState.draggedElement;
                el.classList.remove('dragging');
                el.style.opacity = '';
                el.style.transform = '';
                el.style.position = '';
                el.style.zIndex = '';
                el.style.pointerEvents = '';
                el.style.top = '';
                el.style.left = '';
                el.style.width = '';
                el.style.margin = '';
                
                // Remove drag-over
                const allItems = Array.from(answersContainer.querySelectorAll('.revisar-page-5-answer-btn-vertical'));
                allItems.forEach(i => i.classList.remove('drag-over'));
                
                // Atualiza índices
                const updatedItems = Array.from(answersContainer.querySelectorAll('.revisar-page-5-answer-btn-vertical'));
                updatedItems.forEach((item, index) => {
                    item.dataset.index = index;
        });
            } else {
                dragState.draggedElement.style.position = '';
                dragState.draggedElement.style.zIndex = '';
            }
            
            cleanupDragState();
            e.preventDefault();
        }
        
        function cleanupDragState() {
            if (dragState.moveHandler) {
                document.removeEventListener('mousemove', dragState.moveHandler);
                document.removeEventListener('touchmove', dragState.moveHandler);
            }
            if (dragState.endHandler) {
                document.removeEventListener('mouseup', dragState.endHandler);
                document.removeEventListener('touchend', dragState.endHandler);
                document.removeEventListener('touchcancel', dragState.endHandler);
            }
            
            dragState.draggedElement = null;
            dragState.placeholder = null;
            dragState.isDragging = false;
            dragState.startY = 0;
            dragState.currentY = 0;
            dragState.touchId = null;
            dragState.moveHandler = null;
            dragState.endHandler = null;
            document.body.style.overflow = '';
        }
    }

    // Botões de múltipla seleção (página 7)
    const answerButtonsMulti = document.querySelectorAll('.revisar-page-7-answer-btn-multi');
    answerButtonsMulti.forEach(btn => {
        btn.addEventListener('click', function() {
            // Toggle seleção (permite múltiplas seleções)
            this.classList.toggle('selected');
        });
    });

    // Botões de palavras (página 9) - preencher lacunas
    const wordOptionButtons = document.querySelectorAll('.revisar-page-9-word-option-btn');
    const blankSpaces = document.querySelectorAll('.revisar-page-9-blank-space');
    let currentBlankIndex = 0;

    wordOptionButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            if (this.classList.contains('used')) return;
            
            // Preenche a próxima lacuna disponível
            if (currentBlankIndex < blankSpaces.length) {
                const blank = blankSpaces[currentBlankIndex];
                blank.textContent = this.textContent;
                blank.classList.add('filled');
                this.classList.add('used');
                this.classList.remove('selected');
                currentBlankIndex++;
            }
        });
    });

    // Sistema de contagem de respostas
    // totalQuestions agora é calculado dinamicamente em calculateScore()
    
    // Respostas corretas definidas para testes
    const correctAnswers = {
        2: 'C', // Página 2 - resposta C
        3: 'true', // Página 3 - Verdadeiro
        4: '2', // Página 4 - segunda opção (data-answer="2")
        5: 'answered', // Página 5 - mapa 1 (sempre correto se movido)
        6: 'answered', // Página 6 - mapa 2 (sempre correto se movido)
        7: ['1', '3'], // Página 7 - múltipla seleção: primeira e terceira opções (data-answer="1" e "3")
        8: 'answered', // Página 8 - preenchimento livre (sempre correto se preenchido)
        9: ['sustentável', 'saudável'] // Página 9 - palavras: "sustentável" e "saudável" (em qualquer ordem)
    };
    
    // Função para coletar respostas do usuário
    function collectUserAnswers() {
        const answers = {};
        
        // Página 1 - não tem resposta (apenas apresentação)
        
        // Página 2 - múltipla escolha (A, B, C, D)
        const page2Answer = document.querySelector('.revisar-page-2 .revisar-page-2-answer-btn.selected');
        if (page2Answer) {
            answers[2] = page2Answer.getAttribute('data-answer');
        }
        
        // Página 3 - múltipla escolha (A, B, C, D)
        const page3Answer = document.querySelector('.revisar-page-3 .revisar-page-3-answer-btn.selected');
        if (page3Answer) {
            answers[3] = page3Answer.getAttribute('data-answer');
        }
        
        // Página 4 - verdadeiro/falso
        const page4True = document.querySelector('.revisar-page-4 .revisar-page-4-true-btn.selected');
        const page4False = document.querySelector('.revisar-page-4 .revisar-page-4-false-btn.selected');
        if (page4True) {
            answers[4] = 'true';
        } else if (page4False) {
            answers[4] = 'false';
        }
        
        // Página 5 - mapa 1 (sempre conta como respondida se o marcador foi movido)
        const mapMarker = document.getElementById('revisarMapMarker');
        if (mapMarker && mapMarker.style.left && mapMarker.style.left !== '') {
            answers[5] = 'answered';
        }
        
        // Página 6 - mapa 2 (sempre conta como respondida se o marcador foi movido)
        const mapMarker2 = document.getElementById('revisarMapMarker2');
        if (mapMarker2 && mapMarker2.style.left && mapMarker2.style.left !== '') {
            answers[6] = 'answered';
        }
        
        // Página 7 - múltipla seleção
        const page7Answers = Array.from(document.querySelectorAll('.revisar-page-7 .revisar-page-7-answer-btn-multi.selected'))
            .map(btn => btn.getAttribute('data-answer'))
            .sort(); // Ordena para comparação
        if (page7Answers.length > 0) {
            answers[7] = page7Answers;
        }
        
        // Página 8 - preenchimento livre (sempre conta como respondida se preenchida)
        const page8Inputs = document.querySelectorAll('.revisar-page-8 .revisar-page-8-fill-input');
        const page8Filled = Array.from(page8Inputs).every(input => input.value.trim() !== '');
        if (page8Filled) {
            answers[8] = 'answered';
        }
        
        // Página 9 - palavras preenchidas
        const page9Blanks = document.querySelectorAll('.revisar-page-9 .revisar-page-9-blank-space.filled');
        if (page9Blanks.length === 2) {
            answers[9] = Array.from(page9Blanks).map(blank => blank.textContent.trim()).sort();
        }
        
        return answers;
    }
    
    // Função para verificar se a resposta está correta
    function isAnswerCorrect(questionNum, userAnswer) {
        const correct = correctAnswers[questionNum];
        
        if (!userAnswer) {
            return false; // Não respondeu
        }
        
        // Página 5 - validação de drag_order (ordem dos itens)
        if (questionNum === 5 && Array.isArray(correct) && Array.isArray(userAnswer)) {
            // Compara a ordem atual com a ordem correta
            if (correct.length !== userAnswer.length) {
                return false;
            }
            // Verifica se a ordem está correta (comparação elemento por elemento)
            return correct.every((correctId, index) => {
                return userAnswer[index] === correctId;
            });
        }
        
        // Página 6 - mapa (map_drag) ou pontos na imagem (image_multi_points)
        if (questionNum === 6) {
            if (Array.isArray(correct)) {
                const userArr = Array.isArray(userAnswer) ? userAnswer : [];
                const Mp = window.MpImageMultiRegions;
                if (Mp && typeof Mp.regionsFromCoordenadaCorreta === 'function' && typeof Mp.matchUserPointsToRegions === 'function') {
                    const regions = Mp.regionsFromCoordenadaCorreta(correct);
                    if (regions.length === 0) return userArr.length > 0;
                    return Mp.matchUserPointsToRegions(userArr, regions);
                }
                return false;
            }
            // map_drag: coordenada única
            const correctCoord = correct && typeof correct === 'object' && correct.x !== undefined && correct.y !== undefined ? correct : null;
            let userCoord = null;
            if (userAnswer && typeof userAnswer === 'object' && userAnswer.x !== undefined && userAnswer.y !== undefined) {
                userCoord = { x: userAnswer.x, y: userAnswer.y };
            }
            if (!correctCoord) return userCoord !== null;
            if (!userCoord) return false;
            const distance = Math.sqrt(Math.pow(userCoord.x - correctCoord.x, 2) + Math.pow(userCoord.y - correctCoord.y, 2));
            return distance <= 40;
        }
        
        // Página 7 - relacionar colunas (column matching)
        if (questionNum === 7 && Array.isArray(correct) && correct.length > 0 && correct[0].esquerda !== undefined) {
            // Validação de relacionamentos
            if (!Array.isArray(userAnswer)) {
                return false;
            }
            
            // Verifica se todos os relacionamentos corretos estão presentes
            if (correct.length !== userAnswer.length) {
                return false;
            }
            
            // Verifica cada relacionamento
            return correct.every(correctRel => {
                return userAnswer.some(userRel => {
                    return userRel.esquerda === correctRel.esquerda && 
                           userRel.direita === correctRel.direita;
                });
            });
        }
        
        // Página 8 - validação de preenchimento livre (text_input com lacunas)
        if (questionNum === 8 && Array.isArray(correct) && Array.isArray(userAnswer)) {
            // Compara cada resposta do usuário com a resposta correta correspondente
            if (correct.length !== userAnswer.length) {
                return false;
            }
            // Compara cada lacuna (case-insensitive e trim)
            return correct.every((correctAnswer, index) => {
                const userAnswerLower = (userAnswer[index] || '').toLowerCase().trim();
                const correctAnswerLower = correctAnswer.toLowerCase().trim();
                return userAnswerLower === correctAnswerLower;
            });
        }
        
        // Para arrays (múltipla seleção antiga)
        if (Array.isArray(correct) && (typeof correct[0] === 'string' || typeof correct[0] === 'number')) {
            if (!Array.isArray(userAnswer)) {
                return false;
            }
            // Verifica se os arrays têm os mesmos elementos
            if (correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every(ans => userAnswer.includes(ans));
        }
        
        // Para respostas simples
        return userAnswer === correct;
    }
    
    // Função para calcular a nota
    function calculateScore() {
        const userAnswers = collectUserAnswers();
        let correct = 0;
        let incorrect = 0;
        
        // Identifica quais páginas têm exercícios (baseado em correctAnswers)
        // As 2 primeiras páginas não são exercícios, apenas páginas >= 3
        const pagesWithExercises = Object.keys(correctAnswers)
            .map(Number)
            .filter(page => page >= 3 && page <= 9); // Apenas páginas 3-9
        
        const totalQuestions = pagesWithExercises.length;
        
        // Verifica apenas as páginas que têm exercícios
        pagesWithExercises.forEach(page => {
            if (isAnswerCorrect(page, userAnswers[page])) {
                correct++;
            } else if (userAnswers[page]) {
                incorrect++; // Respondeu mas errou
            } else {
                incorrect++; // Não respondeu (considera incorreto)
            }
        });
        
        // Determina se o resultado é bom (70% ou mais de acertos)
        const percentage = totalQuestions > 0 ? (correct / totalQuestions) * 100 : 0;
        const isGood = percentage >= 70;
        
        return { correct, incorrect, isGood };
    }

    // Botão de submeter
    const submitBtn = document.getElementById('submitBtn');
    if (submitBtn) {
        submitBtn.addEventListener('click', function() {
            // Calcula a nota
            const score = calculateScore();
            
            // Atualiza os contadores
            const correctCount = document.getElementById('revisarCorrectCount');
            const incorrectCount = document.getElementById('revisarIncorrectCount');
            const correctCountBad = document.getElementById('revisarCorrectCountBad');
            const incorrectCountBad = document.getElementById('revisarIncorrectCountBad');
            
            if (score.isGood) {
                // Resultado bom - página 10
                if (correctCount) correctCount.textContent = score.correct;
                if (incorrectCount) incorrectCount.textContent = score.incorrect;
                currentPage = 10;
            } else {
                // Resultado ruim - página 11
                if (correctCountBad) correctCountBad.textContent = score.correct;
                if (incorrectCountBad) incorrectCountBad.textContent = score.incorrect;
                currentPage = 11;
            }
            
            updatePage();
        });
    }

    /** Entrada suave do conteúdo ao mudar de card na revisão dinâmica (CSS: .revisar-page.active.mp-page-soft-enter). */
    function runRevisarPageContentSoftEnter(rootEl) {
        if (!rootEl || revisarPrefersReducedMotion()) return;
        if (!document.querySelector('.revisar-content-area')) return;
        if (rootEl._mpPageSoftEnterFallback) {
            clearTimeout(rootEl._mpPageSoftEnterFallback);
            rootEl._mpPageSoftEnterFallback = null;
        }
        if (rootEl._mpPageSoftEnterEnd) {
            rootEl.removeEventListener('animationend', rootEl._mpPageSoftEnterEnd);
            rootEl._mpPageSoftEnterEnd = null;
        }
        rootEl.classList.remove('mp-page-soft-enter');
        requestAnimationFrame(function () {
            void rootEl.offsetWidth;
            rootEl.classList.add('mp-page-soft-enter');
            const onEnd = function (e) {
                if (e.target !== rootEl) return;
                const name = e.animationName || '';
                if (name && String(name).indexOf('mpPageSoftEnter') === -1) return;
                rootEl.removeEventListener('animationend', onEnd);
                rootEl._mpPageSoftEnterEnd = null;
                if (rootEl._mpPageSoftEnterFallback) {
                    clearTimeout(rootEl._mpPageSoftEnterFallback);
                    rootEl._mpPageSoftEnterFallback = null;
                }
                rootEl.classList.remove('mp-page-soft-enter');
            };
            rootEl._mpPageSoftEnterEnd = onEnd;
            rootEl.addEventListener('animationend', onEnd);
            rootEl._mpPageSoftEnterFallback = setTimeout(function () {
                rootEl.removeEventListener('animationend', onEnd);
                rootEl._mpPageSoftEnterEnd = null;
                rootEl._mpPageSoftEnterFallback = null;
                rootEl.classList.remove('mp-page-soft-enter');
            }, 620);
        });
    }
    
    function updatePage() {
        // Em revisão standalone, força modo revisão mesmo com estados antigos no cache.
        if (document.querySelector('.revisar-content-area') && !document.querySelector('.content-area')) {
            isReviewMode = true;
        }

        const allReviewPages = document.querySelectorAll('.revisar-content-area .revisar-page');
        if (isReviewMode) {
            totalReviewPages = allReviewPages.length;
            currentReviewPage = Math.max(1, Math.min(currentReviewPage, totalReviewPages || 1));
        }
        
        // Esconde todas as páginas
        allReviewPages.forEach(page => {
            page.classList.remove('active');
        });
        
        if (isReviewMode && totalReviewPages > 0) {
            // Modo revisão (template dinâmico): mostra a página pelo índice (1-based)
            const currentPageElement = allReviewPages[currentReviewPage - 1];
            if (currentPageElement) {
                currentPageElement.classList.add('active');
                if (document.querySelector('.revisar-content-area') && currentReviewPage > 1) {
                    runRevisarPageContentSoftEnter(currentPageElement);
                }
            }
        } else {
            // Modo atividade (template antigo): mostra pela classe .revisar-page-N
            const currentPageElement = document.querySelector(`.revisar-page-${currentPage}`);
            if (currentPageElement) {
                currentPageElement.classList.add('active');
            }
        }

        // Atualiza indicadores de progresso
        updateProgressIndicators();

        if (isReviewMode && document.querySelector('.revisar-content-area')) {
            requestAnimationFrame(refreshActiveImageMultiReviewDraw);
            requestAnimationFrame(() => requestAnimationFrame(refreshActiveImageMultiReviewDraw));
            setTimeout(refreshActiveImageMultiReviewDraw, 80);
            setTimeout(refreshActiveImageMultiReviewDraw, 320);
        }
        
        // Ajusta altura do card quando necessário
        setTimeout(() => {
            adjustCardHeight();
            syncActiveReviewUnansweredHintPositions();
        }, 50);
        setTimeout(syncActiveReviewUnansweredHintPositions, 200);
        
        if (!isReviewMode && currentPage === 4) {
            const falseBtn = document.querySelector('.revisar-page-4-false-btn');
            if (falseBtn) {
                falseBtn.classList.add('revisar-page-4-false-selected');
            }
        }

        // Atualiza botões de navegação
        const submitBtn = document.getElementById('revisarSubmitBtn') || document.getElementById('submitBtn');
        const finishBtn = document.getElementById('revisarFinishBtn');
        
        if (isReviewMode) {
            // Navegação por índice na página de revisão standalone
            const isSingleReviewPage = totalReviewPages <= 1;
            const isLastReviewPage = isSingleReviewPage || currentReviewPage >= totalReviewPages;
            const navButtonsContainer = document.querySelector('.revisar-nav-buttons-container');
            if (navButtonsContainer) {
                navButtonsContainer.classList.toggle('single-review-page', isSingleReviewPage);
                navButtonsContainer.classList.toggle('last-review-page', isLastReviewPage);
            }

            if (prevBtn) {
                // Em página única (primeira e última), mostrar somente "Finalizar".
                if (isSingleReviewPage) {
                    prevBtn.style.display = 'none';
                    prevBtn.style.opacity = '0';
                    prevBtn.style.pointerEvents = 'none';
                } else {
                    prevBtn.style.display = currentReviewPage <= 1 ? 'none' : 'flex';
                    prevBtn.style.opacity = currentReviewPage > 1 ? '1' : '0.3';
                    prevBtn.style.pointerEvents = currentReviewPage > 1 ? 'auto' : 'none';
                }
            }
            if (nextBtn) {
                nextBtn.style.display = isLastReviewPage ? 'none' : 'flex';
                nextBtn.style.opacity = currentReviewPage < totalReviewPages ? '1' : '0.3';
                nextBtn.style.pointerEvents = currentReviewPage < totalReviewPages ? 'auto' : 'none';
            }
            if (submitBtn) submitBtn.style.display = 'none';
            if (finishBtn) {
                finishBtn.style.display = isLastReviewPage ? 'flex' : 'none';
            }

            // Regra de UX: na última página da revisão, só "voltar" e "finalizar"
            if (isLastReviewPage) {
                const extraButtons = document.querySelectorAll('.revisar-action-btn, #revisarSubmitBtn, #submitBtn');
                extraButtons.forEach(btn => {
                    if (btn) btn.style.display = 'none';
                });
                // Garante que o botão "próximo" não permaneça visível por estados antigos.
                if (nextBtn) {
                    nextBtn.style.display = 'none';
                    nextBtn.style.pointerEvents = 'none';
                    nextBtn.style.opacity = '0';
                }
                // Garante visual consistente do botão voltar nesta tela final.
                if (prevBtn) {
                    if (isSingleReviewPage) {
                        prevBtn.style.display = 'none';
                        prevBtn.style.pointerEvents = 'none';
                        prevBtn.style.opacity = '0';
                    } else {
                        prevBtn.style.display = 'flex';
                        prevBtn.style.opacity = currentReviewPage > 1 ? '1' : '0.3';
                        prevBtn.style.pointerEvents = currentReviewPage > 1 ? 'auto' : 'none';
                    }
                }
            }
        } else if (prevBtn) {
            if (currentPage === 3) {
                prevBtn.style.display = 'none';
            } else {
                prevBtn.style.display = 'flex';
                prevBtn.style.opacity = '1';
                prevBtn.style.pointerEvents = 'auto';
            }
        }
        
        if (!isReviewMode) {
            if (currentPage === 9) {
                if (nextBtn) nextBtn.style.display = 'none';
                if (submitBtn) submitBtn.style.display = 'none';
                if (finishBtn) finishBtn.style.display = 'flex';
            } else if (finishBtn) {
                finishBtn.style.display = 'none';
            }
        }
        
        if (!isReviewMode && (currentPage === 10 || currentPage === 11)) {
            // Na página de resultados, esconde todos os botões de navegação
            if (nextBtn) {
                nextBtn.style.display = 'none';
            }
            if (prevBtn) {
                prevBtn.style.display = 'none';
            }
            if (submitBtn) {
                submitBtn.style.display = 'none';
            }
            
            // Esconde os botões de ação nas páginas de resultados
            const actionButtons = document.querySelector('.action-buttons');
            if (actionButtons) {
                actionButtons.style.display = 'none';
            }
            
            // Nota: A página 10 agora é o mapa, não os resultados
            // Os resultados estão nas páginas 11 e 12 (se existirem)
            
            // Adiciona listeners para botões de revisão
            const reviewButtons = document.querySelectorAll('.revisar-btn');
            reviewButtons.forEach(btn => {
                if (!btn.hasAttribute('data-review-listener')) {
                    btn.setAttribute('data-review-listener', 'true');
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        startReviewMode();
                    });
                }
            });
        } else {
            // Mostra os botões de ação nas outras páginas (exceto página 2 que tem seus próprios)
            if (currentPage !== 2) {
                const actionButtons = document.querySelector('.action-buttons');
                if (actionButtons) {
                    actionButtons.style.display = 'flex';
                }
            } else {
                // Esconde os botões de ação fixos na página 2
                const actionButtons = document.querySelector('.action-buttons');
                if (actionButtons) {
                    actionButtons.style.display = 'none';
                }
            }
            // Mostra o botão de avançar apenas se não estiver na página 9 (que tem o botão Finalizar)
            if (nextBtn) {
                if (currentPage === 9) {
                    nextBtn.style.display = 'none';
                } else {
                    nextBtn.style.display = 'flex';
                    nextBtn.style.opacity = currentPage < totalPages ? '1' : '0.3';
                    nextBtn.style.pointerEvents = currentPage < totalPages ? 'auto' : 'none';
                }
            }
            if (submitBtn) {
                submitBtn.style.display = 'none';
            }
        }

        // Inicializa drag and drop quando a página 5 for exibida
        if (currentPage === 5) {
            setTimeout(initDragAndDrop, 100);
        }

        // Inicializa o marcador quando a página 10 for exibida
        if (currentPage === 10) {
            setTimeout(initMapMarker, 100);
        }

        // Inicializa o marcador quando a página 6 for exibida
        if (currentPage === 6) {
            setTimeout(initMapMarker2, 100);
        }

        // Reseta as lacunas quando a página 9 for exibida
        if (currentPage === 9) {
            currentBlankIndex = 0;
            blankSpaces.forEach(blank => {
                blank.textContent = '';
                blank.classList.remove('filled');
            });
            wordOptionButtons.forEach(btn => {
                btn.classList.remove('used');
            });
        }
    }

    function updateProgressIndicators() {
        const segments = document.querySelectorAll('.revisar-progress-segment');
        if (!segments || segments.length === 0) return;

        let activeSegmentIndex = -1;
        if (isReviewMode) {
            // Template dinâmico: um segmento por página de revisão (índice 0-based)
            activeSegmentIndex = currentReviewPage - 1;
        } else {
            // Template antigo: mapeamento página 3–9 para segmentos 1–7
            if (currentPage === 3) activeSegmentIndex = 1;
            else if (currentPage === 4) activeSegmentIndex = 2;
            else if (currentPage === 5) activeSegmentIndex = 3;
            else if (currentPage === 6) activeSegmentIndex = 4;
            else if (currentPage === 7) activeSegmentIndex = 5;
            else if (currentPage === 8) activeSegmentIndex = 6;
            else if (currentPage === 9) activeSegmentIndex = 7;
            else if (currentPage === 10 || currentPage === 11) activeSegmentIndex = -1;
        }

        segments.forEach((segment, index) => {
            if (index === activeSegmentIndex) {
                segment.classList.add('active');
            } else {
                segment.classList.remove('active');
            }
        });
    }

    // Funcionalidade de arrastar marcador do mapa
    function initMapMarker() {
        const mapMarker = document.getElementById('revisarMapMarker');
            const mapContainer = document.querySelector('.revisar-page-10-map-container');
        
        if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.revisar-page-10-map-image');
            
            // Função para posicionar o marcador em um ponto específico
            function positionMarker(x, y) {
                const containerRect = mapContainer.getBoundingClientRect();
                const imageRect = mapImage.getBoundingClientRect();
                
                // Calcula a posição relativa ao container
                const relativeX = x - containerRect.left;
                const relativeY = y - containerRect.top;
                
                // Verifica se o ponto está dentro da imagem
                const imageLeft = imageRect.left - containerRect.left;
                const imageTop = imageRect.top - containerRect.top;
                const imageRight = imageLeft + imageRect.width;
                const imageBottom = imageTop + imageRect.height;
                
                if (relativeX >= imageLeft && relativeX <= imageRight &&
                    relativeY >= imageTop && relativeY <= imageBottom) {
                    // Limita o marcador dentro dos limites da imagem
                    const markerSize = 24;
                    const minX = imageLeft + markerSize / 2;
                    const minY = imageTop + markerSize / 2;
                    const maxX = imageRight - markerSize / 2;
                    const maxY = imageBottom - markerSize / 2;
                    
                    const finalX = Math.max(minX, Math.min(maxX, relativeX));
                    const finalY = Math.max(minY, Math.min(maxY, relativeY));
                    
                    mapMarker.style.left = finalX + 'px';
                    mapMarker.style.top = finalY + 'px';
                    mapMarker.style.display = 'block';
                }
            }
            
            // Clique no mapa para posicionar o marcador
            function handleMapClick(e) {
                // Se está arrastando o marcador, não processa o click no mapa
                if (isClickingMarker) {
                    return;
                }
                
                // Ignora se o clique foi no marcador
                if (e.target === mapMarker || (mapMarker && mapMarker.contains(e.target))) {
                    return;
                }
                
                e.preventDefault();
                e.stopPropagation();
                
                let x, y;
                if (e.type === 'touchend' && e.changedTouches) {
                    x = e.changedTouches[0].clientX;
                    y = e.changedTouches[0].clientY;
                } else {
                    x = e.clientX;
                    y = e.clientY;
                }
                
                positionMarker(x, y);
            }
            
            // Adiciona listeners de clique no mapa
            mapContainer.addEventListener('click', handleMapClick);
            mapImage.addEventListener('click', handleMapClick);
            mapImage.addEventListener('touchend', handleMapClick);
            
            // Funcionalidade de arrastar o marcador
            function dragStart(e) {
                // Marca que está clicando no marcador para evitar conflito com clique no mapa
                isClickingMarker = true;
                isDragging = false;
                const containerRect = mapContainer.getBoundingClientRect();
                
                // Posição inicial do mouse
                if (e.type === 'touchstart') {
                    dragStartX = e.touches[0].clientX;
                    dragStartY = e.touches[0].clientY;
                } else {
                    dragStartX = e.clientX;
                    dragStartY = e.clientY;
                }
                
                // Posição inicial do marcador
                markerStartX = parseFloat(mapMarker.style.left) || 0;
                markerStartY = parseFloat(mapMarker.style.top) || 0;
                
                e.preventDefault();
                e.stopPropagation();
            }
            
            function drag(e) {
                if (!isClickingMarker) return;
                
                const containerRect = mapContainer.getBoundingClientRect();
                let currentX, currentY;
                
                if (e.type === 'touchmove') {
                    currentX = e.touches[0].clientX;
                    currentY = e.touches[0].clientY;
                } else {
                    currentX = e.clientX;
                    currentY = e.clientY;
                }
                
                // Calcula o deslocamento
                const deltaX = currentX - dragStartX;
                const deltaY = currentY - dragStartY;
                
                // Verifica se moveu o suficiente para considerar como arrasto
                const dragDistance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
                if (dragDistance > 5) {
                    isDragging = true;
                }
                
                if (!isDragging) return;
                
                e.preventDefault();
                
                // Nova posição do marcador
                const newX = containerRect.left + markerStartX + deltaX;
                const newY = containerRect.top + markerStartY + deltaY;
                
                positionMarker(newX, newY);
            }
            
            function dragEnd(e) {
                if (isClickingMarker) {
                    // Pequeno delay para evitar que o click no mapa seja processado
                    setTimeout(() => {
                        isClickingMarker = false;
                    }, 100);
                }
                isDragging = false;
            }
            
            // Listeners de arrasto apenas no marcador
            mapMarker.addEventListener('mousedown', dragStart);
            mapMarker.addEventListener('touchstart', dragStart, { passive: false });
            
            // Listeners globais para o arrasto
            document.addEventListener('mousemove', drag);
            document.addEventListener('mouseup', dragEnd);
            document.addEventListener('touchmove', drag, { passive: false });
            document.addEventListener('touchend', dragEnd);
        }
    }

    // Funcionalidade de arrastar marcador do mapa 2
    function initMapMarker2() {
            const mapMarker = document.getElementById('revisarMapMarker2');
            const mapContainer = document.querySelector('.revisar-page-6-map-container');
            
            if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.revisar-page-6-map-image');
            
            // Função para posicionar o marcador em um ponto específico
            function positionMarker(x, y) {
                const containerRect = mapContainer.getBoundingClientRect();
                const imageRect = mapImage.getBoundingClientRect();
                
                // Calcula a posição relativa ao container
                const relativeX = x - containerRect.left;
                const relativeY = y - containerRect.top;
                
                // Verifica se o ponto está dentro da imagem
                const imageLeft = imageRect.left - containerRect.left;
                const imageTop = imageRect.top - containerRect.top;
                const imageRight = imageLeft + imageRect.width;
                const imageBottom = imageTop + imageRect.height;
                
                if (relativeX >= imageLeft && relativeX <= imageRight &&
                    relativeY >= imageTop && relativeY <= imageBottom) {
                    // Limita o marcador dentro dos limites da imagem
                    const markerSize = 24;
                    const minX = imageLeft + markerSize / 2;
                    const minY = imageTop + markerSize / 2;
                    const maxX = imageRight - markerSize / 2;
                    const maxY = imageBottom - markerSize / 2;
                    
                    const finalX = Math.max(minX, Math.min(maxX, relativeX));
                    const finalY = Math.max(minY, Math.min(maxY, relativeY));
                    
                    mapMarker.style.left = finalX + 'px';
                    mapMarker.style.top = finalY + 'px';
                    mapMarker.style.display = 'block';
                }
            }
            
            // Clique no mapa para posicionar o marcador
            function handleMapClick(e) {
                // Se está arrastando o marcador, não processa o click no mapa
                if (isClickingMarker) {
                    return;
                }
                
                // Ignora se o clique foi no marcador
                if (e.target === mapMarker || (mapMarker && mapMarker.contains(e.target))) {
                    return;
                }
                
                e.preventDefault();
                e.stopPropagation();
                
                let x, y;
                if (e.type === 'touchend' && e.changedTouches) {
                    x = e.changedTouches[0].clientX;
                    y = e.changedTouches[0].clientY;
                } else {
                    x = e.clientX;
                    y = e.clientY;
                }
                
                positionMarker(x, y);
            }
            
            // Adiciona listeners de clique no mapa
            mapContainer.addEventListener('click', handleMapClick);
            mapImage.addEventListener('click', handleMapClick);
            mapImage.addEventListener('touchend', handleMapClick);
            
            // Funcionalidade de arrastar o marcador
            function dragStart(e) {
                // Marca que está clicando no marcador para evitar conflito com clique no mapa
                isClickingMarker = true;
                isDragging = false;
                const containerRect = mapContainer.getBoundingClientRect();
                
                // Posição inicial do mouse
                if (e.type === 'touchstart') {
                    dragStartX = e.touches[0].clientX;
                    dragStartY = e.touches[0].clientY;
                } else {
                    dragStartX = e.clientX;
                    dragStartY = e.clientY;
                }
                
                // Posição inicial do marcador
                markerStartX = parseFloat(mapMarker.style.left) || 0;
                markerStartY = parseFloat(mapMarker.style.top) || 0;
                
                e.preventDefault();
                e.stopPropagation();
            }
            
            function drag(e) {
                if (!isClickingMarker) return;
                
                const containerRect = mapContainer.getBoundingClientRect();
                let currentX, currentY;
                
                if (e.type === 'touchmove') {
                    currentX = e.touches[0].clientX;
                    currentY = e.touches[0].clientY;
                } else {
                    currentX = e.clientX;
                    currentY = e.clientY;
                }
                
                // Calcula o deslocamento
                const deltaX = currentX - dragStartX;
                const deltaY = currentY - dragStartY;
                
                // Verifica se moveu o suficiente para considerar como arrasto
                const dragDistance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
                if (dragDistance > 5) {
                    isDragging = true;
                }
                
                if (!isDragging) return;
                
                e.preventDefault();
                
                // Nova posição do marcador
                const newX = containerRect.left + markerStartX + deltaX;
                const newY = containerRect.top + markerStartY + deltaY;
                
                positionMarker(newX, newY);
            }
            
            function dragEnd(e) {
                if (isClickingMarker) {
                    // Pequeno delay para evitar que o click no mapa seja processado
                    setTimeout(() => {
                        isClickingMarker = false;
                    }, 100);
                }
                isDragging = false;
            }
            
            // Listeners de arrasto apenas no marcador
            mapMarker.addEventListener('mousedown', dragStart);
            mapMarker.addEventListener('touchstart', dragStart, { passive: false });
            
            // Listeners globais para o arrasto
            document.addEventListener('mousemove', drag);
            document.addEventListener('mouseup', dragEnd);
            document.addEventListener('touchmove', drag, { passive: false });
            document.addEventListener('touchend', dragEnd);
        }
    }

    // Função para reiniciar o teste
    function resetTest() {
        // Reseta a página atual para a primeira
        currentPage = 1;
        
        // Limpa todas as respostas do usuário
        userAnswers = {};
        
        // Remove todas as seleções
        document.querySelectorAll('.revisar-page-2-answer-btn').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.revisar-page-5-answer-btn-vertical').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.revisar-page-7-answer-btn-multi').forEach(btn => {
            btn.classList.remove('selected');
        });
        
        // Remove seleção dos botões verdadeiro/falso
        if (trueBtn) trueBtn.classList.remove('selected');
        if (falseBtn) falseBtn.classList.remove('selected');
        
        // Reseta o marcador do mapa 1
        const mapMarker = document.getElementById('revisarMapMarker');
        if (mapMarker) {
            mapMarker.style.left = '';
            mapMarker.style.top = '';
            mapMarker.style.display = 'none';
        }
        
        // Reseta o marcador do mapa 2
        const mapMarker2 = document.getElementById('revisarMapMarker2');
        if (mapMarker2) {
            mapMarker2.style.left = '';
            mapMarker2.style.top = '';
            mapMarker2.style.display = 'none';
        }
        
        // Reseta os inputs de preenchimento
        document.querySelectorAll('.revisar-page-8-fill-input').forEach(input => {
            input.value = '';
        });
        
        // Reseta as lacunas da página 9
        const blankSpaces = document.querySelectorAll('.revisar-page-9-blank-space');
        blankSpaces.forEach(blank => {
            blank.textContent = '';
            blank.classList.remove('filled');
        });
        document.querySelectorAll('.revisar-page-9-word-option-btn').forEach(btn => {
            btn.classList.remove('used');
        });
        currentBlankIndex = 0;
        
        // Atualiza a página
        updatePage();
    }
    
    // Botão "Tentar novamente" (retry-btn)
    const retryButtons = document.querySelectorAll('.retry-btn');
    retryButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            resetTest();
        });
    });

    // Box de Corretas e Incorretas - removido navegação ao clicar

    // Box de Incorretas na página 9 - será adicionado dinamicamente quando a página 9 for exibida

    // Função para iniciar modo de revisão
    function startReviewMode() {
        isReviewMode = true;
        currentReviewPage = 1;
        updateReviewPage();
    }
    
    // Função para atualizar página de revisão
    function updateReviewPage() {
        // Esconde todas as páginas normais e de revisão
        document.querySelectorAll('.revisar-page').forEach(page => {
            page.classList.remove('active');
        });
        document.querySelectorAll('.revisar-page').forEach(page => {
            page.classList.remove('active');
        });
        
        // Mostra a página de revisão atual
        const currentReviewPageElement = document.querySelector(`.revisar-${currentReviewPage}`);
        if (currentReviewPageElement) {
            currentReviewPageElement.classList.add('active');
        }
        
        // Atualiza botões de navegação para revisão
        if (prevBtn) {
            prevBtn.style.display = 'flex';
            prevBtn.style.opacity = currentReviewPage > 1 ? '1' : '0.3';
            prevBtn.style.pointerEvents = currentReviewPage > 1 ? 'auto' : 'none';
        }
        
        if (nextBtn) {
            if (currentReviewPage < totalReviewPages) {
                nextBtn.style.display = 'flex';
                nextBtn.style.opacity = '1';
                nextBtn.style.pointerEvents = 'auto';
            } else {
                nextBtn.style.display = 'none';
            }
        }
        
        // Mostra action buttons nas páginas de revisão
        const actionButtons = document.querySelector('.action-buttons');
        if (actionButtons) {
            actionButtons.style.display = 'flex';
        }
        
        // Inicializa funcionalidades específicas de cada página de revisão
        if (currentReviewPage === 3) {
            setTimeout(() => initReviewDragAndDrop(), 100);
        }
        
        if (currentReviewPage === 4) {
            setTimeout(() => initReviewMapMarker(), 100);
        }
        
        if (currentReviewPage === 7) {
            initReviewWordOptions();
        }
    }
    
    // Função para drag and drop na página de revisão 3
    function initReviewDragAndDrop() {
        const answersContainer = document.querySelector('.revisar-3-answers-vertical');
        if (!answersContainer) return;
        
        const items = Array.from(answersContainer.querySelectorAll('.revisar-3-answer-btn-vertical'));
        
        items.forEach((item, index) => {
            item.dataset.index = index;
            
            const handleStart = (e, isTouch) => {
                e.preventDefault();
                e.stopPropagation();
                
                const clientY = isTouch ? e.touches[0].clientY : e.clientY;
                const startY = clientY;
                const rect = item.getBoundingClientRect();
                
                const placeholder = document.createElement('div');
                placeholder.className = 'review-3-answer-btn-vertical drag-placeholder';
                placeholder.style.height = rect.height + 'px';
                placeholder.style.margin = '0';
                
                item.classList.add('dragging');
                item.style.position = 'absolute';
                item.style.top = rect.top + 'px';
                item.style.left = rect.left + 'px';
                item.style.width = rect.width + 'px';
                item.style.margin = '0';
                item.style.zIndex = '1000';
                
                answersContainer.insertBefore(placeholder, item);
                
                const handleMove = (e) => {
                    e.preventDefault();
                    const currentY = isTouch ? e.touches[0].clientY : e.clientY;
                    const deltaY = currentY - startY;
                    
                    item.style.top = (rect.top + deltaY) + 'px';
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.revisar-3-answer-btn-vertical'));
                    allItems.forEach(i => {
                        if (i !== item && i !== placeholder) {
                            i.classList.remove('drag-over');
                            const iRect = i.getBoundingClientRect();
                            if (currentY >= iRect.top && currentY <= iRect.bottom) {
                                i.classList.add('drag-over');
                            }
                        }
                    });
                };
                
                const handleEnd = (e) => {
                    e.preventDefault();
                    const currentY = isTouch ? (e.changedTouches ? e.changedTouches[0].clientY : currentY) : e.clientY;
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.revisar-3-answer-btn-vertical'));
                    let targetItem = null;
                    
                    for (let i of allItems) {
                        if (i !== item && i !== placeholder) {
                            const iRect = i.getBoundingClientRect();
                            if (currentY >= iRect.top && currentY <= iRect.bottom) {
                                targetItem = i;
                                break;
                            }
                        }
                    }
                    
                    if (targetItem && placeholder.parentNode) {
                        if (currentY < targetItem.getBoundingClientRect().top + targetItem.getBoundingClientRect().height / 2) {
                            answersContainer.insertBefore(item, targetItem);
                        } else {
                            answersContainer.insertBefore(item, targetItem.nextSibling);
                        }
                    }
                    
                    placeholder.remove();
                    item.classList.remove('dragging');
                    item.style.position = '';
                    item.style.top = '';
                    item.style.left = '';
                    item.style.width = '';
                    item.style.margin = '';
                    item.style.zIndex = '';
                    
                    allItems.forEach(i => i.classList.remove('drag-over'));
                    
                    document.removeEventListener('mousemove', handleMove);
                    document.removeEventListener('mouseup', handleEnd);
                    document.removeEventListener('touchmove', handleMove);
                    document.removeEventListener('touchend', handleEnd);
                    document.body.style.overflow = '';
                };
                
                if (isTouch) {
                    document.addEventListener('touchmove', handleMove);
                    document.addEventListener('touchend', handleEnd);
                    document.body.style.overflow = 'hidden';
                } else {
                    document.addEventListener('mousemove', handleMove);
                    document.addEventListener('mouseup', handleEnd);
                }
            };
            
            item.addEventListener('mousedown', (e) => handleStart(e, false));
            item.addEventListener('touchstart', (e) => handleStart(e, true));
        });
    }
    
    // Função para inicializar marcador do mapa na revisão
    function initReviewMapMarker() {
        const mapMarker = document.getElementById('reviewMapMarker');
        const mapContainer = document.querySelector('.revisar-4-map-container');
        const mapImage = document.querySelector('.revisar-4-map-image');
        
        if (!mapMarker || !mapContainer || !mapImage) return;
        
        let isDragging = false;
        
        mapImage.addEventListener('click', function(e) {
            if (!mapMarker.style.display || mapMarker.style.display === 'none') {
                const rect = mapImage.getBoundingClientRect();
                const x = e.clientX - rect.left;
                const y = e.clientY - rect.top;
                
                mapMarker.style.left = (x / rect.width * 100) + '%';
                mapMarker.style.top = (y / rect.height * 100) + '%';
                mapMarker.style.display = 'block';
            }
        });
        
        mapMarker.addEventListener('mousedown', function(e) {
            isDragging = true;
            e.preventDefault();
        });
        
        document.addEventListener('mousemove', function(e) {
            if (!isDragging) return;
            const rect = mapContainer.getBoundingClientRect();
            const x = ((e.clientX - rect.left) / rect.width) * 100;
            const y = ((e.clientY - rect.top) / rect.height) * 100;
            
            mapMarker.style.left = Math.max(0, Math.min(100, x)) + '%';
            mapMarker.style.top = Math.max(0, Math.min(100, y)) + '%';
        });
        
        document.addEventListener('mouseup', function() {
            isDragging = false;
        });
    }
    
    // Função para inicializar opções de palavras na revisão
    function initReviewWordOptions() {
        const wordOptionButtons = document.querySelectorAll('.revisar-7-word-option-btn');
        const blankSpaces = document.querySelectorAll('.revisar-7-blank-space');
        let currentBlankIndex = 0;
        
        wordOptionButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                if (this.classList.contains('used')) return;
                
                if (currentBlankIndex < blankSpaces.length) {
                    const blank = blankSpaces[currentBlankIndex];
                    blank.textContent = this.dataset.word;
                    blank.classList.add('filled');
                    this.classList.add('used');
                    currentBlankIndex++;
                }
            });
        });
    }
    
    // Inicializa os marcadores dos mapas (apenas se existirem no DOM)
    try {
        if (document.getElementById('revisarMapMarker') && document.querySelector('.revisar-page-10-map-container')) {
            initMapMarker();
        }
    } catch (e) { /* ignora em página de revisão dinâmica */ }
    try {
        if (document.querySelector('.revisar-page-6-map-container')) {
            initMapMarker2();
        }
    } catch (e) { /* ignora */ }

    // Deep link vindo do aprender (dev): ?focus_page=N = data-page-num da atividade
    if (isStandaloneRevisao) {
        const fpRaw = new URLSearchParams(window.location.search || '').get('focus_page');
        if (fpRaw != null && String(fpRaw).trim() !== '') {
            const pn = parseInt(fpRaw, 10);
            if (Number.isFinite(pn) && pn >= 1) {
                const pages = Array.from(document.querySelectorAll('.revisar-content-area .revisar-page'));
                const idx = pages.findIndex(p => String(p.getAttribute('data-page-num') || '') === String(pn));
                if (idx >= 0) {
                    currentReviewPage = idx + 1;
                }
            }
        }
    }

    // Inicializa a página (mostra a atual, botões prev/next, progresso)
    updatePage();
});

