// JavaScript para a página aprender

/* Ordem fixa: exercícios, opções MC/MS e itens de ordenar seguem `ordem_exercicios`.
   Correlacionar colunas: embaralha texto↔texto e imagem↔imagem na mesma linha (servidor + fallback JS). */

let currentPage = 1;
let totalPages = 0; // Calculado no DOMContentLoaded: suporta qualquer quantidade de cards (add/remove na ordem)
let userAnswers = {};

// Variáveis para modo de revisão
let isReviewMode = false;
let currentReviewPage = 1;
const totalReviewPages = 7;

// Variáveis para o cronômetro
let startTime = Date.now();
let timerInterval = null;
let timerDeadlineMs = null;
let hasTimeLimit = false;
let timeLimitSeconds = 0;
let timeoutTriggered = false;
let isSubmittingActivity = false;
let latestPersistPromise = null;
/** Marca de tempo quando o véu «O tempo acabou» é mostrado (mín. 3s visível antes dos resultados). */
let mpTimeoutSplashShownAt = 0;
const MP_TIMEOUT_SPLASH_MIN_MS = 3000;

/** Definido em DOMContentLoaded: `processActivitySubmit` vive no closure do handler, não no escopo global. */
let processActivitySubmitForTimeout = null;

/** Praticar c/ limite: cronómetro só após 1.ª interação na primeira questão (ou já resumido além dela). */
let practiceTimerPendingFirstInteraction = false;
let practiceTimerFirstQuestionPageNum = 1;

function getFirstQuestionPageNumFromData() {
    const list = window.exerciciosData?.exercicios;
    if (!Array.isArray(list) || list.length === 0) return 1;
    const skip = new Set(['introducao', 'video']);
    for (let i = 0; i < list.length; i++) {
        const ex = list[i];
        const t = String(ex?.tipo || '').toLowerCase();
        if (!skip.has(t)) {
            const p = Number(ex.page);
            return Number.isFinite(p) && p >= 1 ? p : 1;
        }
    }
    const p0 = Number(list[0]?.page);
    return Number.isFinite(p0) && p0 >= 1 ? p0 : 1;
}

function showPracticeTimerFullDurationStatic() {
    if (timeLimitSeconds > 0) {
        setTimerDisplayValue(timeLimitSeconds);
    }
}

function startPracticeTimerAfterInteractionCleanup() {
    if (!practiceTimerPendingFirstInteraction) return;
    practiceTimerPendingFirstInteraction = false;
    document.removeEventListener('pointerdown', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
    document.removeEventListener('click', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
    document.removeEventListener('keydown', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
}

function tryStartPracticeTimerAfterFirstQuestionInteraction(e) {
    if (!practiceTimerPendingFirstInteraction || !hasTimeLimit) return;
    if (practiceTimerFirstQuestionPageNum <= 0) return;

    if (currentPage > totalPages) {
        startPracticeTimerAfterInteractionCleanup();
        return;
    }

    if (currentPage > practiceTimerFirstQuestionPageNum) {
        startPracticeTimerAfterInteractionCleanup();
        startTimer();
        return;
    }

    if (currentPage !== practiceTimerFirstQuestionPageNum) return;

    const t = e.target;
    if (!t || !t.closest) return;
    if (t.closest('.close-btn, .header-container, .nav-buttons-container, #boosterActions')) return;

    const pageEl = t.closest('.page.active');
    if (!pageEl) return;
    const pn = parseInt(pageEl.getAttribute('data-page-num'), 10);
    if (!Number.isFinite(pn) || pn !== practiceTimerFirstQuestionPageNum) return;

    startPracticeTimerAfterInteractionCleanup();
    startTimer();
}

function ensurePracticeTimerStartedIfPastFirstQuestion() {
    if (!hasTimeLimit || !practiceTimerPendingFirstInteraction) return;
    if (practiceTimerFirstQuestionPageNum <= 0 || totalPages <= 0) return;
    if (currentPage > totalPages) return;
    if (currentPage > practiceTimerFirstQuestionPageNum && currentPage <= totalPages) {
        startPracticeTimerAfterInteractionCleanup();
        startTimer();
    }
}

function formatTimeMMSS(totalSeconds) {
    const safe = Math.max(0, Math.floor(Number(totalSeconds) || 0));
    const minutes = Math.floor(safe / 60);
    const seconds = safe % 60;
    return String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
}

/** Atualiza o relógio (minutos + segundos em nós separados para pulsar só os segundos). */
function setTimerDisplayValue(totalSeconds) {
    const safe = Math.max(0, Math.floor(Number(totalSeconds) || 0));
    const minutes = Math.floor(safe / 60);
    const seconds = safe % 60;
    const mm = String(minutes).padStart(2, '0');
    const ss = String(seconds).padStart(2, '0');
    const minEl = document.getElementById('timerMin');
    const secEl = document.getElementById('timerSec');
    const wrap = document.getElementById('timerDisplay');
    if (minEl && secEl) {
        minEl.textContent = mm;
        secEl.textContent = ss;
    } else if (wrap) {
        wrap.textContent = mm + ':' + ss;
    }
}

function setClockUrgentState(urgent) {
    const clockWrap = document.getElementById('clockWrap');
    if (!clockWrap) return;
    clockWrap.classList.toggle('mp-clock--urgent', !!urgent);
}

function showMpTimeoutSplash() {
    const splash = document.getElementById('mpTimeoutSplash');
    if (!splash) return;
    mpTimeoutSplashShownAt = Date.now();
    splash.removeAttribute('hidden');
    splash.setAttribute('aria-hidden', 'false');
}

function hideMpTimeoutSplash() {
    const splash = document.getElementById('mpTimeoutSplash');
    if (!splash) return;
    splash.setAttribute('hidden', '');
    splash.setAttribute('aria-hidden', 'true');
    mpTimeoutSplashShownAt = 0;
}

// Função para atualizar o cronômetro
function updateTimer() {
    if (!document.getElementById('timerDisplay')) return;

    if (hasTimeLimit && timerDeadlineMs) {
        const remaining = Math.ceil((timerDeadlineMs - Date.now()) / 1000);
        setTimerDisplayValue(remaining);
        setClockUrgentState(remaining <= 10 && remaining > 0);
        if (remaining <= 0 && !timeoutTriggered) {
            timeoutTriggered = true;
            onTimeLimitExceeded();
        }
        return;
    }

    setClockUrgentState(false);
    const elapsed = Math.floor((Date.now() - startTime) / 1000);
    setTimerDisplayValue(elapsed);
}

// Iniciar o cronômetro
function startTimer() {
    timeoutTriggered = false;
    startTime = Date.now();
    if (hasTimeLimit && timeLimitSeconds > 0) {
        timerDeadlineMs = Date.now() + (timeLimitSeconds * 1000);
    } else {
        timerDeadlineMs = null;
    }
    if (timerInterval) {
        clearInterval(timerInterval);
    }
    timerInterval = setInterval(updateTimer, 1000);
    updateTimer(); // Atualiza imediatamente
}

// Parar o cronômetro
function stopTimer() {
    if (timerInterval) {
        clearInterval(timerInterval);
        timerInterval = null;
    }
    setClockUrgentState(false);
}

function onTimeLimitExceeded() {
    stopTimer();
    showMpTimeoutSplash();
    if (typeof processActivitySubmitForTimeout === 'function') {
        processActivitySubmitForTimeout(true);
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const aprenderSearchParams = new URLSearchParams(window.location.search || '');
    const resumePageRaw = aprenderSearchParams.get('resume_page');
    const fromRevisaoFlag = aprenderSearchParams.get('from_revisao') === '1';
    const skipCacheClear = fromRevisaoFlag
        || (resumePageRaw != null && String(resumePageRaw).trim() !== '');

    const pathForModo = window.location.pathname || '';
    const isPraticarActivityPath = /\/praticar\/\d+\/\d+/.test(pathForModo);
    const modoUrl = isPraticarActivityPath ? 'praticar' : aprenderSearchParams.get('modo');
    if (modoUrl === 'aprender' || modoUrl === 'praticar') {
        try {
            sessionStorage.setItem('mp_last_aprender_modo', modoUrl);
        } catch (_) {}
    } else if (/\/aprender\/\d+\/\d+/.test(pathForModo)) {
        try {
            sessionStorage.setItem('mp_last_aprender_modo', 'aprender');
        } catch (_) {}
    }

    // totalPages = quantidade de cards na ordem (pode ser qualquer N; add/remove cards na ordem_json)
    if (window.exerciciosData && window.exerciciosData.exercicios) {
        totalPages = window.exerciciosData.exercicios.length;
    }

    if (resumePageRaw != null && String(resumePageRaw).trim() !== '' && totalPages > 0) {
        const pr = parseInt(resumePageRaw, 10);
        const maxP = Math.max(1, totalPages + 2);
        if (Number.isFinite(pr) && pr >= 1 && pr <= maxP) {
            currentPage = pr;
        }
        aprenderSearchParams.delete('resume_page');
        aprenderSearchParams.delete('from_revisao');
        const cleanQs = aprenderSearchParams.toString();
        const cleanUrl = window.location.pathname + (cleanQs ? `?${cleanQs}` : '') + window.location.hash;
        try {
            window.history.replaceState({}, '', cleanUrl);
        } catch (_) {}
    } else if (fromRevisaoFlag) {
        const pClean = new URLSearchParams(window.location.search || '');
        pClean.delete('from_revisao');
        const cleanQs = pClean.toString();
        const cleanUrl = window.location.pathname + (cleanQs ? `?${cleanQs}` : '') + window.location.hash;
        try {
            window.history.replaceState({}, '', cleanUrl);
        } catch (_) {}
    }

    // Limpa o cache do localStorage ao acessar a URL do exercício (exceto ao voltar da revisão com respostas em cache)
    const urlPath = window.location.pathname;
    const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
    if (match && !skipCacheClear) {
        const disciplinaId = match[1];
        const atividadeId = match[2];
        const cacheKey = `exercise_${disciplinaId}_${atividadeId}`;
        localStorage.removeItem(cacheKey);
    }

    // Algumas imagens de exercícios vêm de rota protegida (ex.: /api/v1/crm/anexos/arquivo/{id})
    // e precisam do token no fetch para renderizar no <img>.
    function getAuthToken() {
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
            if (parsed.searchParams.has('sig') && parsed.searchParams.has('exp')) {
                return false;
            }
            return /\/api\/v1\/crm\/anexos\/arquivo\/\d+$/i.test(parsed.pathname);
        } catch (_) {
            return false;
        }
    }

    async function hydrateProtectedExerciseImages(root) {
        if (typeof window.mpHydrateProtectedExerciseImages === 'function') {
            await window.mpHydrateProtectedExerciseImages(root || document);
        }
    }

    function mpExtrairYouTubeId(rawUrl) {
        const raw = String(rawUrl || '').trim();
        if (!raw) return null;
        try {
            const u = new URL(raw, window.location.origin);
            const host = (u.hostname || '').toLowerCase();
            const path = u.pathname || '';
            if (host.includes('youtu.be')) {
                const id = path.replace(/^\/+/, '').split(/[/?#]/)[0];
                return id ? id : null;
            }
            if (host.includes('youtube.com') || host.includes('youtube-nocookie.com')) {
                const v = u.searchParams.get('v');
                if (v) return v;
                const m = path.match(/\/(embed|shorts|live)\/([A-Za-z0-9_-]{6,})/);
                if (m && m[2]) return m[2];
            }
        } catch (_) {
            const m = raw.match(/(?:youtu\.be\/|youtube\.com\/(?:watch\?v=|embed\/|shorts\/|live\/))([A-Za-z0-9_-]{6,})/i);
            if (m && m[1]) return m[1];
        }
        return null;
    }

    function mpNormalizarUrlYoutubeEmbed(rawUrl) {
        const raw = String(rawUrl || '').trim();
        if (!raw) return '';
        if (/youtube-nocookie\.com\/embed\//i.test(raw)) return raw;
        const id = mpExtrairYouTubeId(raw);
        if (!id) return '';
        return 'https://www.youtube-nocookie.com/embed/' + id;
    }

    function initVideoEmbeds() {
        const list = window.exerciciosData?.exercicios;
        if (!Array.isArray(list) || !list.length) return;
        list.forEach(function(ex) {
            const tipo = String(ex?.tipo || '').toLowerCase();
            if (tipo !== 'video') return;
            const pageNum = Number(ex.page);
            if (!Number.isFinite(pageNum) || pageNum <= 0) return;

            const pageEl = document.querySelector('.page[data-page-num="' + pageNum + '"][data-tipo="video"]');
            if (!pageEl) return;
            const wrap = pageEl.querySelector('.mp-video-simple');
            if (!wrap) return;
            const iframe = wrap.querySelector('.mp-video-simple__iframe');
            if (!iframe) return;

            const raw = String(wrap.getAttribute('data-video-url') || ex.video || ex.video_url || '').trim();
            const embedBase = mpNormalizarUrlYoutubeEmbed(raw);
            if (!embedBase) return;

            const src = embedBase + (embedBase.includes('?') ? '&' : '?') + 'rel=0&modestbranding=1&playsinline=1&enablejsapi=1';

            // Estado inicial: shield ativo (click fora -> volta shield), loading visível até carregar.
            wrap.classList.add('is-shielded');
            wrap.classList.remove('is-loaded');

            // Guarda src para poder restaurar após "parar" ao sair do card.
            iframe.dataset.mpVideoSrc = src;

            // Handler para remover shield ao clicar no vídeo (o shield é um botão por cima do iframe).
            const shield = wrap.querySelector('.mp-video-simple__shield');
            if (shield && !shield.dataset.mpBound) {
                shield.dataset.mpBound = '1';
                shield.addEventListener('click', function(e) {
                    e.preventDefault();
                    wrap.classList.remove('is-shielded');
                });
            }

            // Evita ficar preso no loading: sempre marca loaded em load/error.
            iframe.addEventListener('load', function() {
                wrap.classList.add('is-loaded');
            }, { once: true });
            iframe.addEventListener('error', function() {
                wrap.classList.add('is-loaded');
            }, { once: true });

            iframe.src = src;
        });
    }
    
    // Configuração de timer por atividade: sem limite (0) ou com limite em minutos.
    hasTimeLimit = Number(window.exerciciosData?.usar_tempo_limite ?? 0) === 1;
    const limiteMinutos = Number(window.exerciciosData?.tempo_limite_minutos ?? 0);
    timeLimitSeconds = Number.isFinite(limiteMinutos) && limiteMinutos > 0 ? Math.floor(limiteMinutos * 60) : 0;
    if (hasTimeLimit && timeLimitSeconds <= 0) {
        hasTimeLimit = false;
    }

    // "Aula" (Aprender apenas): só cards de introdução/texto e vídeo, sem timer/boosters/revisão/resultado.
    const LEARNING_ONLY_TYPES = new Set(['introducao', 'video']);
    const isLearningOnlyLesson = Array.isArray(window.exerciciosData?.exercicios)
        && window.exerciciosData.exercicios.length > 0
        && window.exerciciosData.exercicios.every(ex => LEARNING_ONLY_TYPES.has(String(ex?.tipo || '').toLowerCase()));
    if (isLearningOnlyLesson) {
        hasTimeLimit = false;
        timeLimitSeconds = 0;
    }
    /* Aprender: sem tempo limite nem UI de cronómetro (só Praticar usa temporizador da atividade). */
    if (String(window.modoExercicio || '').toLowerCase() === 'aprender') {
        hasTimeLimit = false;
        timeLimitSeconds = 0;
        timerDeadlineMs = null;
    }
    const clockWrap = document.getElementById('clockWrap');
    if (clockWrap) {
        clockWrap.style.display = (hasTimeLimit && !isLearningOnlyLesson) ? '' : 'none';
    }

    /** Título do header: fade só na 1.ª abertura desta URL nesta sessão (antes de trabalho pesado no DOM). */
    function initMpAprenderHeaderTitleFirstFade() {
        const titleEl = document.getElementById('mpAprenderHeaderTitle');
        if (!titleEl) return;
        const storageKey = 'mpAprenderHeaderTitleFade:' + String(location.pathname || '') + String(location.search || '');
        const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        let alreadySeen = false;
        try {
            alreadySeen = sessionStorage.getItem(storageKey) === '1';
        } catch (_) {}
        if (alreadySeen) return;
        if (reduceMotion) {
            try {
                sessionStorage.setItem(storageKey, '1');
            } catch (_) {}
            return;
        }
        titleEl.classList.add('mp-header-title--await-fade');
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                titleEl.classList.add('mp-header-title--first-fade');
            });
        });
        let settled = false;
        function settle() {
            if (settled) return;
            settled = true;
            try {
                sessionStorage.setItem(storageKey, '1');
            } catch (_) {}
            titleEl.classList.remove('mp-header-title--await-fade', 'mp-header-title--first-fade');
            titleEl.removeEventListener('animationend', onAnimEnd);
        }
        function onAnimEnd(e) {
            if (e.target !== titleEl) return;
            const n = e.animationName || '';
            if (n && String(n).indexOf('mpHeaderTitleFadeIn') === -1) return;
            settle();
        }
        titleEl.addEventListener('animationend', onAnimEnd);
        setTimeout(function () {
            if (!settled) settle();
        }, 1300);
    }
    initMpAprenderHeaderTitleFirstFade();

    initVideoEmbeds();

    hydrateProtectedExerciseImages();

    practiceTimerFirstQuestionPageNum = getFirstQuestionPageNumFromData();
    practiceTimerPendingFirstInteraction = false;

    // Praticar c/ limite: só arranca o cronómetro após interação na 1.ª questão (não intro/vídeo),
    // ou logo ao carregar se o aluno já está resumido para uma página à frente dessa.
    if (hasTimeLimit) {
        if (currentPage > practiceTimerFirstQuestionPageNum) {
            startTimer();
        } else {
            practiceTimerPendingFirstInteraction = true;
            stopTimer();
            timerDeadlineMs = null;
            showPracticeTimerFullDurationStatic();
            document.addEventListener('pointerdown', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
            document.addEventListener('click', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
            document.addEventListener('keydown', tryStartPracticeTimerAfterFirstQuestionInteraction, true);
        }
    } else {
        stopTimer();
    }

    // Botão de fechar
    const closeBtn = document.querySelector('.close-btn');
    if (closeBtn) {
        closeBtn.addEventListener('click', function() {
            // Extrai disciplinaId e atividadeId da URL
            const urlPath = window.location.pathname;
            const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
            if (match) {
                const disciplinaId = match[1];
                const atividadeId = match[2];
                if (window.mpNavigate) window.mpNavigate(`/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`, { hideLoader: true });
                else window.location.href = `/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`;
            } else {
                window.history.back();
            }
        });
    }

    function parseActivityRouteParams() {
        const urlPath = window.location.pathname || '';
        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
        if (!match) return { disciplinaId: null, atividadeId: null };
        return { disciplinaId: Number(match[1]), atividadeId: Number(match[2]) };
    }

    function normalizeLetterList(raw) {
        if (Array.isArray(raw)) {
            return raw.map(v => String(v).trim().toUpperCase()).filter(Boolean);
        }
        if (raw == null) return [];
        if (typeof raw === 'string') {
            const txt = raw.trim();
            if (!txt) return [];
            if ((txt.startsWith('[') && txt.endsWith(']')) || (txt.startsWith('{') && txt.endsWith('}'))) {
                try { return normalizeLetterList(JSON.parse(txt)); } catch (_) {}
            }
            const letters = txt.match(/\b[A-Za-z]\b/g);
            if (letters && letters.length > 0) {
                return letters.map(v => v.toUpperCase());
            }
            return txt.split(/[,\s;/|]+/).map(v => String(v).trim().toUpperCase()).filter(Boolean);
        }
        if (typeof raw === 'object') {
            const candidate = raw.letra ?? raw.answer ?? raw.resposta ?? raw.value ?? null;
            return normalizeLetterList(candidate);
        }
        return [String(raw).trim().toUpperCase()].filter(Boolean);
    }

    /** Múltipla escolha com mais do que uma letra correta (ex.: JSON ["A","B"]) — comportamento de seleção múltipla. */
    function isPage3MultiLetterChoice(ex) {
        if (!ex || ex.tipo !== 'multiple_choice') return false;
        return normalizeLetterList(ex.resposta_correta).length > 1;
    }

    const routeCtx = parseActivityRouteParams();
    const boosterState = {
        enabled: !isLearningOnlyLesson && String(window.modoExercicio || '').toLowerCase() === 'praticar',
        atividadeId: routeCtx.atividadeId,
        disciplinaId: routeCtx.disciplinaId,
        saldos: {
            congelar_tempo: 0,
            eliminar_alternativa: 0,
            eliminar_pergunta: 0
        },
        configurados: {
            congelar_tempo: false,
            eliminar_alternativa: false,
            eliminar_pergunta: false
        },
        eliminatedPages: new Set(),
        isLoading: false
    };
    const BOOSTER_ACTIVE_COLORS = {
        congelar_tempo: '#22C55E',
        eliminar_alternativa: '#3B82F6',
        eliminar_pergunta: '#EF4444'
    };
    const BOOSTER_INACTIVE_COLOR = '#9CA3AF';

    const boosterActionsWrap = document.getElementById('boosterActions');
    const boosterButtonsByCode = {
        congelar_tempo: document.getElementById('boosterBtnCongelarTempo'),
        eliminar_alternativa: document.getElementById('boosterBtnEliminarAlternativa'),
        eliminar_pergunta: document.getElementById('boosterBtnEliminarPergunta')
    };
    const boosterBadgesByCode = {
        congelar_tempo: document.getElementById('boosterBadgeCongelarTempo'),
        eliminar_alternativa: document.getElementById('boosterBadgeEliminarAlternativa'),
        eliminar_pergunta: document.getElementById('boosterBadgeEliminarPergunta')
    };

    function getCurrentExercise() {
        if (!window.exerciciosData || !Array.isArray(window.exerciciosData.exercicios)) return null;
        return window.exerciciosData.exercicios.find(ex => Number(ex.page) === Number(currentPage)) || null;
    }

    function getCurrentExerciseId() {
        const ex = getCurrentExercise();
        if (!ex || ex.id == null) return null;
        const id = Number(ex.id);
        return Number.isFinite(id) && id > 0 ? id : null;
    }

    function canBoosterBeUsedOnCurrentExercise(code) {
        const ex = getCurrentExercise();
        if (!boosterState.enabled || !ex) return false;
        if (ex.tipo === 'introducao' || ex.tipo === 'video') return false;
        if (boosterState.eliminatedPages.has(Number(currentPage))) return false;

        if (code === 'congelar_tempo') {
            return !!(hasTimeLimit && timerDeadlineMs);
        }
        if (code === 'eliminar_alternativa') {
            return ex.tipo === 'multiple_choice' || ex.tipo === 'multiple_selection' || ex.tipo === 'fill_blanks';
        }
        if (code === 'eliminar_pergunta') {
            return true;
        }
        return false;
    }

    function updateBoosterButtonsUI() {
        if (boosterActionsWrap) {
            boosterActionsWrap.style.display = boosterState.enabled ? 'flex' : 'none';
        }
        Object.keys(boosterButtonsByCode).forEach((code) => {
            const btn = boosterButtonsByCode[code];
            const badge = boosterBadgesByCode[code];
            const restante = Math.max(0, Number(boosterState.saldos[code] || 0));
            const configurado = !!boosterState.configurados[code];
            const eligibleNow = canBoosterBeUsedOnCurrentExercise(code);
            const canUse = boosterState.enabled && restante > 0 && eligibleNow;
            if (badge) {
                badge.textContent = String(restante);
                // Se não está configurado (quantidade 0 no banco), não mostra contador.
                // Se está configurado e esgotou, mostra explicitamente "0".
                badge.style.display = configurado ? 'flex' : 'none';
            }
            if (!btn) return;
            btn.disabled = !canUse;
            btn.style.backgroundColor = canUse
                ? (BOOSTER_ACTIVE_COLORS[code] || '#3B82F6')
                : BOOSTER_INACTIVE_COLOR;
            btn.style.opacity = '1';
            btn.style.pointerEvents = canUse ? 'auto' : 'none';
        });
    }

    async function callBoosterApi(path, payload, method = 'POST') {
        const token = getAuthToken();
        const options = {
            method,
            headers: { 'Content-Type': 'application/json' }
        };
        if (token) options.headers.Authorization = `Bearer ${token}`;
        if (method !== 'GET') {
            options.body = JSON.stringify(payload || {});
        }
        const resp = await fetch(path, options);
        const json = await resp.json().catch(() => null);
        if (!resp.ok || !json || !json.success) {
            throw new Error((json && json.message) ? json.message : `Erro HTTP ${resp.status}`);
        }
        return json.data || {};
    }

    async function initBoostersSession() {
        if (!boosterState.enabled || !boosterState.atividadeId) {
            updateBoosterButtonsUI();
            return;
        }
        try {
            Object.keys(boosterState.configurados).forEach((code) => {
                boosterState.configurados[code] = false;
            });
            const data = await callBoosterApi('/api/v1/boosters/sessao/iniciar', {
                atividade_id: boosterState.atividadeId
            });
            const list = Array.isArray(data.boosters) ? data.boosters : [];
            list.forEach((row) => {
                const code = String(row.codigo || '').toLowerCase();
                if (code in boosterState.saldos) {
                    boosterState.configurados[code] = true;
                    boosterState.saldos[code] = Math.max(0, Number(row.restante ?? 0));
                }
            });
        } catch (err) {
            if (window.MpAprenderInspector) {
                window.MpAprenderInspector.recordOutroPedido('boosters_sessao_iniciar_falhou', {
                    mensagem: err && err.message ? err.message : String(err),
                    stack: err && err.stack
                });
            }
        } finally {
            updateBoosterButtonsUI();
        }
    }

    function applyCongelarTempoBooster(previewOnly = false) {
        if (!hasTimeLimit || !timerDeadlineMs) {
            return { ok: false, message: 'Este booster só funciona em atividades com tempo limite.' };
        }
        if (previewOnly) return { ok: true };
        timerDeadlineMs += 10000;
        updateTimer();
        return { ok: true };
    }

    function applyEliminarAlternativaBooster(previewOnly = false) {
        const ex = getCurrentExercise();
        if (!ex) return { ok: false, message: 'Exercício atual não encontrado.' };
        const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        if (!pageElement) return { ok: false, message: 'Página atual não encontrada.' };

        if (ex.tipo === 'multiple_choice' || ex.tipo === 'multiple_selection') {
            const correctLetters = normalizeLetterList(correctAnswers[currentPage]);
            const candidates = Array.from(pageElement.querySelectorAll('.page-3-answer-btn')).filter((btn) => {
                if (btn.classList.contains('booster-hidden')) return false;
                if (btn.classList.contains('selected')) return false;
                const letter = String(btn.getAttribute('data-answer') || '').trim().toUpperCase();
                return letter && !correctLetters.includes(letter);
            });
            if (candidates.length === 0) {
                return { ok: false, message: 'Não há alternativa errada disponível para eliminar.' };
            }
            if (previewOnly) return { ok: true };
            const choice = candidates[Math.floor(Math.random() * candidates.length)];
            choice.classList.add('booster-hidden');
            choice.disabled = true;
            choice.style.display = 'none';
            return { ok: true };
        }

        if (ex.tipo === 'fill_blanks') {
            const correctWords = Array.isArray(ex.lacunas)
                ? ex.lacunas.map(l => String(l && l.palavra || '').trim().toLowerCase()).filter(Boolean)
                : [];
            const candidates = Array.from(pageElement.querySelectorAll('.page-9-word-option-btn')).filter((btn) => {
                if (btn.classList.contains('booster-hidden') || btn.classList.contains('used')) return false;
                const word = String(btn.getAttribute('data-word') || btn.textContent || '').trim().toLowerCase();
                return word && !correctWords.includes(word);
            });
            if (candidates.length === 0) {
                return { ok: false, message: 'Não há palavra errada disponível para eliminar.' };
            }
            if (previewOnly) return { ok: true };
            const choice = candidates[Math.floor(Math.random() * candidates.length)];
            choice.classList.add('booster-hidden');
            choice.disabled = true;
            choice.style.display = 'none';
            return { ok: true };
        }

        return { ok: false, message: 'Este booster só funciona em múltipla escolha e preencher lacunas.' };
    }

    function applyEliminarPerguntaBooster(previewOnly = false) {
        const ex = getCurrentExercise();
        if (!ex || ex.tipo === 'introducao' || ex.tipo === 'video') {
            return { ok: false, message: 'Este booster só pode ser usado em perguntas avaliativas.' };
        }
        if (previewOnly) return { ok: true };
        boosterState.eliminatedPages.add(Number(currentPage));
        updateNextButtonState();
        if (currentPage < totalPages) {
            currentPage++;
            updatePage();
        }
        return { ok: true };
    }

    async function consumeBooster(boosterCode) {
        if (!boosterState.enabled || !boosterState.atividadeId) return;
        if (boosterState.isLoading) return;
        const restante = Number(boosterState.saldos[boosterCode] || 0);
        if (restante <= 0) return;

        const exercicioIdAntes = getCurrentExerciseId();
        const tipoAntes = getCurrentPageExerciseType() || null;
        const pageAntes = currentPage;

        let preview = { ok: false, message: 'Booster inválido.' };
        if (boosterCode === 'congelar_tempo') preview = applyCongelarTempoBooster(true);
        if (boosterCode === 'eliminar_alternativa') preview = applyEliminarAlternativaBooster(true);
        if (boosterCode === 'eliminar_pergunta') preview = applyEliminarPerguntaBooster(true);
        if (!preview.ok) {
            await window.mpCaDialog.alert(preview.message || 'Não foi possível usar o booster nesta pergunta.');
            return;
        }

        boosterState.isLoading = true;
        try {
            const data = await callBoosterApi('/api/v1/boosters/usar', {
                atividade_id: boosterState.atividadeId,
                booster_codigo: boosterCode,
                exercicio_id: exercicioIdAntes,
                dados_json: { page: pageAntes, tipo: tipoAntes }
            });
            let applyResult = { ok: false, message: 'Booster inválido.' };
            if (boosterCode === 'congelar_tempo') applyResult = applyCongelarTempoBooster(false);
            if (boosterCode === 'eliminar_alternativa') applyResult = applyEliminarAlternativaBooster(false);
            if (boosterCode === 'eliminar_pergunta') applyResult = applyEliminarPerguntaBooster(false);
            if (!applyResult.ok) {
                await window.mpCaDialog.alert(applyResult.message || 'Não foi possível usar o booster nesta pergunta.');
                return;
            }
            boosterState.saldos[boosterCode] = Math.max(0, Number(data.restante ?? 0));
            updateBoosterButtonsUI();
        } catch (err) {
            await window.mpCaDialog.alert('Não foi possível consumir o booster agora. Tenta novamente.');
        } finally {
            boosterState.isLoading = false;
        }
    }

    Object.keys(boosterButtonsByCode).forEach((code) => {
        const btn = boosterButtonsByCode[code];
        if (!btn) return;
        btn.addEventListener('click', function() {
            consumeBooster(code);
        });
    });

    initBoostersSession();

    const MP_APRENDER_CARD_SHELL_MIN = 628;
    let mpAprenderCardShellRo = null;
    let mpAprenderCardShellResizeTimer = null;

    function measureMpAprenderCardShellTargetHeight(shell) {
        if (!shell) return MP_APRENDER_CARD_SHELL_MIN;
        const main = shell.querySelector('.main-content');
        if (!main) return MP_APRENDER_CARD_SHELL_MIN;
        const prevShellMin = shell.style.minHeight;
        const prevShellHeight = shell.style.height;
        const prevMainFlex = main.style.flex;
        const prevShellTransition = shell.style.transition;
        shell.style.transition = 'none';
        shell.style.minHeight = '0';
        shell.style.height = 'auto';
        main.style.flex = '0 0 auto';
        void shell.offsetHeight;
        const raw = Math.ceil(shell.scrollHeight);
        const h = Math.max(raw, MP_APRENDER_CARD_SHELL_MIN);
        main.style.flex = prevMainFlex;
        shell.style.minHeight = prevShellMin;
        shell.style.height = prevShellHeight;
        shell.style.transition = prevShellTransition;
        return h;
    }

    function applyMpAprenderCardShellHeight(shell, targetPx, withTransition) {
        shell.style.transition = withTransition ? '' : 'none';
        shell.style.minHeight = '0';
        shell.style.height = `${targetPx}px`;
        if (!withTransition) {
            void shell.offsetHeight;
            shell.style.transition = '';
        }
    }

    function runMpAprenderCardShellHeightSync(animate) {
        const shell = document.getElementById('mpAprenderCardShell');
        if (!shell) return;
        const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const alreadyInit = shell.dataset.mpCardShellReady === '1';
        const target = measureMpAprenderCardShellTargetHeight(shell);
        const doAnimate = animate && alreadyInit && !reduceMotion;

        if (shell._mpCardShellTransitionEnd) {
            shell.removeEventListener('transitionend', shell._mpCardShellTransitionEnd);
            shell._mpCardShellTransitionEnd = null;
        }
        if (shell._mpCardShellAnimFallback) {
            clearTimeout(shell._mpCardShellAnimFallback);
            shell._mpCardShellAnimFallback = null;
        }
        shell.classList.remove('mp-aprender-card-shell--height-anim');

        if (!doAnimate) {
            applyMpAprenderCardShellHeight(shell, target, false);
            shell.dataset.mpCardShellReady = '1';
            return;
        }

        const start = Math.round(shell.getBoundingClientRect().height);
        if (Math.abs(start - target) < 4) {
            applyMpAprenderCardShellHeight(shell, target, false);
            return;
        }

        shell.style.transition = 'none';
        shell.style.minHeight = '0';
        shell.style.height = `${start}px`;
        void shell.offsetHeight;
        shell.classList.add('mp-aprender-card-shell--height-anim');
        shell.style.transition = '';

        const cleanupAnimClass = function () {
            if (shell._mpCardShellAnimFallback) {
                clearTimeout(shell._mpCardShellAnimFallback);
                shell._mpCardShellAnimFallback = null;
            }
            shell.classList.remove('mp-aprender-card-shell--height-anim');
        };

        const onEnd = function (e) {
            if (e.target !== shell || e.propertyName !== 'height') return;
            shell.removeEventListener('transitionend', onEnd);
            shell._mpCardShellTransitionEnd = null;
            cleanupAnimClass();
        };
        shell._mpCardShellTransitionEnd = onEnd;
        shell.addEventListener('transitionend', onEnd);
        shell._mpCardShellAnimFallback = setTimeout(function () {
            shell.removeEventListener('transitionend', onEnd);
            shell._mpCardShellTransitionEnd = null;
            cleanupAnimClass();
        }, 650);

        requestAnimationFrame(function () {
            shell.style.height = `${target}px`;
        });
    }

    function initMpAprenderCardShellObservers() {
        const shell = document.getElementById('mpAprenderCardShell');
        const main = shell && shell.querySelector('.main-content');
        if (!main || mpAprenderCardShellRo || typeof ResizeObserver === 'undefined') return;
        let debounceT = null;
        mpAprenderCardShellRo = new ResizeObserver(function () {
            clearTimeout(debounceT);
            debounceT = setTimeout(function () {
                runMpAprenderCardShellHeightSync(false);
            }, 120);
        });
        mpAprenderCardShellRo.observe(main);
    }

    window.addEventListener('resize', function () {
        clearTimeout(mpAprenderCardShellResizeTimer);
        mpAprenderCardShellResizeTimer = setTimeout(function () {
            runMpAprenderCardShellHeightSync(false);
        }, 150);
    });

    /** Só uma vez: fade animado na chegada inicial ao primeiro card (ou ecrã vazio); depois nunca mais. */
    let mpAprenderShellArrivalFadeDone = false;

    /**
     * @param {{ context?: 'exercise'|'review'|'empty' }} opts
     */
    function mpAprenderShellFadeIn(opts) {
        const shell = document.getElementById('mpAprenderCardShell');
        if (!shell) return;
        const ctx = opts && opts.context ? opts.context : 'exercise';
        const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (mpAprenderShellArrivalFadeDone) {
            shell.classList.add('mp-aprender-shell-fade-in');
            return;
        }

        const isEmpty = ctx === 'empty';
        const isFirstExerciseCard = ctx === 'exercise' && Number(currentPage) === 1;
        const isFirstReviewCard = ctx === 'review' && Number(currentReviewPage) === 1;
        const qualifiesArrivalFade = isEmpty || isFirstExerciseCard || isFirstReviewCard;

        mpAprenderShellArrivalFadeDone = true;

        if (!qualifiesArrivalFade || reduceMotion) {
            shell.classList.add('mp-aprender-shell-fade-in');
            return;
        }

        shell.classList.remove('mp-aprender-shell-fade-in');
        void shell.offsetWidth;
        requestAnimationFrame(function () {
            shell.classList.add('mp-aprender-shell-fade-in');
        });
    }

    function mpPageContentPrefersReducedMotion() {
        return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    function bindMpPageSoftEnterCleanup(rootEl) {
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
    }

    /** Mesmo frame que o fade do shell — 1.ª pintura da atividade (evita conteúdo “seco” e só depois animação). */
    function runMpPageContentSoftEnterNow(rootEl) {
        if (!rootEl || mpPageContentPrefersReducedMotion()) return;
        if (rootEl._mpPageSoftEnterFallback) {
            clearTimeout(rootEl._mpPageSoftEnterFallback);
            rootEl._mpPageSoftEnterFallback = null;
        }
        if (rootEl._mpPageSoftEnterEnd) {
            rootEl.removeEventListener('animationend', rootEl._mpPageSoftEnterEnd);
            rootEl._mpPageSoftEnterEnd = null;
        }
        rootEl.classList.remove('mp-page-soft-enter');
        void rootEl.offsetWidth;
        rootEl.classList.add('mp-page-soft-enter');
        bindMpPageSoftEnterCleanup(rootEl);
    }

    /** Entrada suave do conteúdo a cada troca de página (exercício ou revisão inline). */
    function runMpPageContentSoftEnter(rootEl) {
        if (!rootEl || mpPageContentPrefersReducedMotion()) return;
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
            bindMpPageSoftEnterCleanup(rootEl);
        });
    }

    // Função para obter o tipo de exercício da página atual
    function getCurrentPageExerciseType() {
        if (!window.exerciciosData || !window.exerciciosData.exercicios) {
            return null;
        }
        const cp = Number(currentPage);
        const exercicio = window.exerciciosData.exercicios.find(e => Number(e.page) === cp);
        return exercicio ? exercicio.tipo : null;
    }

    // Função para verificar se a página atual foi respondida
    function isCurrentPageAnswered() {
        const exerciseType = getCurrentPageExerciseType();
        if (boosterState.eliminatedPages.has(Number(currentPage))) {
            return true;
        }
        
        // Páginas sem exercício (introdução, vídeo) sempre permitem avançar
        if (exerciseType === 'introducao' || exerciseType === 'video') {
            return true;
        }
        
        // Múltipla escolha / seleção múltipla (só a página atual — não misturar com outras perguntas)
        if (exerciseType === 'multiple_choice' || exerciseType === 'multiple_selection') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageElement) return false;
            const selected = pageElement.querySelectorAll('.page-3-answer-btn.selected');
            const ex = window.exerciciosData?.exercicios?.find(e => Number(e.page) === Number(currentPage));
            if (exerciseType === 'multiple_selection') {
                const need = normalizeLetterList(ex?.respostas_corretas ?? ex?.resposta_correta).length;
                if (need > 0) return selected.length === need;
                return selected.length >= 1;
            }
            if (ex && isPage3MultiLetterChoice(ex)) {
                const need = normalizeLetterList(ex.resposta_correta).length;
                return need > 0 && selected.length === need;
            }
            return selected.length >= 1;
        }
        
        // Verdadeiro/Falso
        if (exerciseType === 'true_false') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            return pageElement && (
                pageElement.querySelector('.page-4-true-btn.selected') !== null || 
                pageElement.querySelector('.page-4-false-btn.selected') !== null
            );
        }
        
        // Drag Order
        if (exerciseType === 'drag_order') {
            const answersContainer = document.querySelector(`.page[data-page-num="${currentPage}"] .page-5-answers-vertical`);
            if (answersContainer && page5InitialOrder.length > 0) {
                const currentItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
                if (currentItems.length === page5InitialOrder.length) {
                    // Compara ordem atual com inicial
                    for (let i = 0; i < currentItems.length; i++) {
                        const currentDataAnswer = currentItems[i].getAttribute('data-answer');
                        const initialDataAnswer = page5InitialOrder[i];
                        if (currentDataAnswer !== initialDataAnswer) {
                            return true; // Houve reordenação
                        }
                    }
                }
            }
            return false;
        }
        
        // Map Drag
        if (exerciseType === 'map_drag') {
            // Procura por qualquer marcador de mapa na página atual
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (pageElement) {
                const mapMarker = pageElement.querySelector('[id^="mapMarker"]');
                return mapMarker && mapMarker.style.display !== 'none' && 
                       (mapMarker.style.left !== '' || mapMarker.style.top !== '');
            }
            return false;
        }

        // Image multi points: um clique por região correta definida no exercício
        if (exerciseType === 'image_multi_points') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageElement) return false;
            const markersContainer = pageElement.querySelector('.page-6-map-markers');
            const markers = markersContainer ? markersContainer.querySelectorAll('.page-6-map-marker') : [];
            const need = getImageMultiRegionCountForPage(currentPage);
            if (need <= 0) return markers.length > 0;
            return markers.length === need;
        }
        
        // Column Matching
        if (exerciseType === 'column_matching') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageElement) return false;

            // Modo Aprender (paridade): se já revelou a correção neste card, não bloquear o avanço
            // mesmo que o estado interno de conexões tenha sido reinicializado ao voltar.
            if (isModoAprenderParidade && typeof isModoAprenderParidade === 'function') {
                if (pageElement.dataset && pageElement.dataset.mpAprenderParidadeDone === '1') {
                    return true;
                }
            }
            
            const leftButtons = Array.from(pageElement.querySelectorAll('.page-7-answer-btn-multi[data-column="left"]'));
            if (leftButtons.length === 0) return false;

            // Verifica se todos os itens da coluna esquerda têm uma conexão
            if (Object.keys(page7Connections).length !== leftButtons.length) {
                return false;
            }

            for (const btn of leftButtons) {
                const leftId = btn.getAttribute('data-answer');
                if (!page7Connections.hasOwnProperty(leftId)) {
                    return false;
                }
            }
            
            return true;
        }
        
        // Text Input
        if (exerciseType === 'text_input') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageElement) return false;
            const inputs = pageElement.querySelectorAll('.page-8-fill-input');
            if (inputs.length === 0) return true;
            return Array.from(inputs).every(input => input.value.trim() !== '');
        }
        
        // Fill Blanks
        if (exerciseType === 'fill_blanks') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageElement) return false;
            ensurePage9Lacunas(pageElement);
            const blanks = pageElement.querySelectorAll('.page-9-lacuna');
            if (blanks.length === 0) return true;
            return Array.from(blanks).every(blank => blank.classList.contains('filled') && blank.textContent.trim() !== '');
        }
        
        return false;
    }

    // Função para atualizar o estado do botão "próximo"
    function updateNextButtonState() {
        const nextBtn = document.getElementById('nextBtn');
        if (!nextBtn) return;

        if (totalPages <= 0) {
            nextBtn.classList.add('disabled');
            nextBtn.style.opacity = '0.3';
            nextBtn.style.cursor = 'not-allowed';
            nextBtn.style.pointerEvents = 'none';
            return;
        }

        const isLastPage = currentPage >= totalPages;

        const isAnswered = isCurrentPageAnswered();

        if (isLastPage || !isAnswered) {
            nextBtn.classList.add('disabled');
            const aguardaRespostaAntesCorrigir = !isLastPage
                && !isAnswered
                && currentExerciseNeedsCorrigirStep()
                && aprenderParidadeCorrecaoPorMostrar();
            nextBtn.style.opacity = aguardaRespostaAntesCorrigir ? '0.62' : '0.3';
            nextBtn.style.cursor = 'not-allowed';
            nextBtn.style.pointerEvents = 'none';
        } else {
            nextBtn.classList.remove('disabled');
            nextBtn.style.opacity = '1';
            nextBtn.style.cursor = 'pointer';
            nextBtn.style.pointerEvents = 'auto';
        }
        applyAprenderForwardButtonLabels();
    }

    function isModoAprenderParidade() {
        return String(window.modoExercicio || '').toLowerCase() === 'aprender';
    }

    function currentPageHasAprenderParidadeSurface() {
        const pageEl = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        return !!(pageEl && pageEl.querySelector('[data-aprender-paridade-surface]'));
    }

    /** Exercícios com card de feedback no modo Aprender (exclui texto/vídeo). */
    function currentExerciseNeedsCorrigirStep() {
        if (!isModoAprenderParidade()) return false;
        const ex = getCurrentExercise();
        if (!ex || ex.tipo === 'introducao' || ex.tipo === 'video') return false;
        return currentPageHasAprenderParidadeSurface();
    }

    /** Ainda não clicou em «Corrigir» nesta página (feedback escondido). */
    function aprenderParidadeCorrecaoPorMostrar() {
        const pe = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        return !!(pe && pe.dataset.mpAprenderParidadeDone !== '1');
    }

    function applyAprenderForwardButtonLabels() {
        const nextBtn = document.getElementById('nextBtn');
        if (nextBtn) {
            const label = nextBtn.querySelector('.next-btn-label');
            const arrow = nextBtn.querySelector('.next-btn-arrow');
            if (!isModoAprenderParidade()) {
                nextBtn.classList.remove('mp-next-mode-corrigir');
                if (label) {
                    label.hidden = true;
                    label.textContent = '';
                }
                if (arrow) arrow.style.display = '';
                nextBtn.setAttribute('aria-label', 'Avançar');
            } else {
                const mostrarTextoCorrigir = currentExerciseNeedsCorrigirStep() && aprenderParidadeCorrecaoPorMostrar();
                if (mostrarTextoCorrigir) {
                    nextBtn.classList.add('mp-next-mode-corrigir');
                    if (label) {
                        label.hidden = false;
                        label.textContent = 'Corrigir';
                    }
                    if (arrow) arrow.style.display = 'none';
                    nextBtn.setAttribute('aria-label', 'Corrigir');
                } else {
                    nextBtn.classList.remove('mp-next-mode-corrigir');
                    if (label) {
                        label.hidden = true;
                        label.textContent = '';
                    }
                    if (arrow) arrow.style.display = '';
                    nextBtn.setAttribute('aria-label', 'Avançar');
                }
            }
        }
        updateLastPageSubmitButtonState();
    }

    function syncSubmitBtnFinalizeAppearance(submitBtn) {
        if (!submitBtn) return;
        const labelSpan = submitBtn.querySelector('.submit-btn-label');
        const iconFinish = submitBtn.querySelector('.submit-btn-icon--finish');
        const iconSend = submitBtn.querySelector('.submit-btn-icon--send');
        const label = labelSpan ? String(labelSpan.textContent).trim() : '';
        const finalize = label === 'Finalizar' || label === 'Concluir';
        submitBtn.classList.toggle('mp-submit-finalizar', finalize);
        if (iconFinish) {
            iconFinish.hidden = !finalize;
            iconFinish.style.removeProperty('display');
        }
        if (iconSend) {
            iconSend.hidden = finalize;
            iconSend.style.removeProperty('display');
        }
    }

    function updateLastPageSubmitButtonState() {
        const submitBtn = document.getElementById('submitBtn');
        if (!submitBtn || submitBtn.style.display === 'none') return;
        const isLastExercisePage = totalPages > 0 && currentPage === totalPages;
        if (!isLastExercisePage) return;

        const labelSpan = submitBtn.querySelector('.submit-btn-label');
        const modoAprenderUi = String(window.modoExercicio || '').toLowerCase() === 'aprender';
        const defaultLabel = isLearningOnlyLesson ? 'Concluir' : modoAprenderUi ? 'Finalizar' : 'Submeter';

        if (!isModoAprenderParidade() || !currentExerciseNeedsCorrigirStep()) {
            submitBtn.classList.remove('mp-submit-mode-corrigir');
            if (labelSpan) labelSpan.textContent = defaultLabel;
            submitBtn.setAttribute('aria-label', defaultLabel);
            const answered = isCurrentPageAnswered();
            if (!answered) {
                submitBtn.classList.add('disabled');
                submitBtn.style.opacity = '0.3';
                submitBtn.style.pointerEvents = 'none';
                submitBtn.style.cursor = 'not-allowed';
            } else {
                submitBtn.classList.remove('disabled');
                submitBtn.style.opacity = '1';
                submitBtn.style.pointerEvents = 'auto';
                submitBtn.style.cursor = 'pointer';
            }
            syncSubmitBtnFinalizeAppearance(submitBtn);
            return;
        }

        const pageEl = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        const done = pageEl && pageEl.dataset.mpAprenderParidadeDone === '1';
        const answered = isCurrentPageAnswered();
        const aguardaRespostaComCorrigir = !answered && !done;

        if (!answered) {
            submitBtn.classList.add('disabled');
            submitBtn.style.pointerEvents = 'none';
            submitBtn.style.cursor = 'not-allowed';
            if (aguardaRespostaComCorrigir) {
                submitBtn.style.opacity = '0.62';
                if (labelSpan) labelSpan.textContent = 'Corrigir';
                submitBtn.classList.add('mp-submit-mode-corrigir');
                submitBtn.setAttribute('aria-label', 'Corrigir');
            } else {
                submitBtn.style.opacity = '0.3';
                if (labelSpan) labelSpan.textContent = defaultLabel;
                submitBtn.classList.remove('mp-submit-mode-corrigir');
                submitBtn.setAttribute('aria-label', defaultLabel);
            }
            syncSubmitBtnFinalizeAppearance(submitBtn);
            return;
        }

        submitBtn.classList.remove('disabled');
        submitBtn.style.opacity = '1';
        submitBtn.style.pointerEvents = 'auto';
        submitBtn.style.cursor = 'pointer';

        if (!done) {
            if (labelSpan) labelSpan.textContent = 'Corrigir';
            submitBtn.classList.add('mp-submit-mode-corrigir');
            submitBtn.setAttribute('aria-label', 'Corrigir');
        } else {
            if (labelSpan) labelSpan.textContent = defaultLabel;
            submitBtn.classList.remove('mp-submit-mode-corrigir');
            submitBtn.setAttribute('aria-label', defaultLabel);
        }
        syncSubmitBtnFinalizeAppearance(submitBtn);
    }

    /** Pergunta visível; feedback em overlay. inert + pointer-events impedem alterar resposta após revelar.
     *  Mapa / imagem com pontos: não usar inert no live — bloqueava hover/clique nos marcadores de revisão (tooltip). */
    function setAprenderLiveLayerParidadeState(live, answered) {
        if (!live) return;
        live.hidden = false;
        const pageEl = live.closest('.page[data-page-num]');
        const tipo = (pageEl && pageEl.getAttribute('data-tipo')) || '';
        const mapComTooltips = tipo === 'map_drag' || tipo === 'image_multi_points';
        if (answered) {
            live.classList.add('aprender-live-layer--behind-feedback');
            if ('inert' in HTMLElement.prototype) {
                live.inert = mapComTooltips ? false : true;
            }
        } else {
            live.classList.remove('aprender-live-layer--behind-feedback');
            if ('inert' in HTMLElement.prototype) {
                live.inert = false;
            }
        }
    }

    var MP_APRENDER_FEEDBACK_GAP_PX = 20;

    function clearAprenderParidadeFeedbackOverlayLayout(surface) {
        if (!surface) return;
        surface.style.top = '';
        surface.style.bottom = '';
    }

    /** Coloca o balão sempre a MP_APRENDER_FEEDBACK_GAP_PX px abaixo do fundo da camada da pergunta. */
    function layoutAprenderParidadeFeedbackOverlay(pageEl) {
        if (!pageEl || !isModoAprenderParidade()) return;
        const surface = pageEl.querySelector('[data-aprender-paridade-surface].aprender-revisao-surface--feedback-only');
        const live = pageEl.querySelector('.aprender-live-layer');
        if (!surface || !live) return;
        if (surface.hidden || pageEl.dataset.mpAprenderParidadeDone !== '1') {
            clearAprenderParidadeFeedbackOverlayLayout(surface);
            return;
        }
        const pageRect = pageEl.getBoundingClientRect();
        const liveRect = live.getBoundingClientRect();
        var topPx = liveRect.bottom - pageRect.top + MP_APRENDER_FEEDBACK_GAP_PX;
        surface.style.bottom = 'auto';
        surface.style.top = Math.max(0, Math.round(topPx)) + 'px';
    }

    function scheduleLayoutAprenderParidadeFeedback(pageEl) {
        if (!pageEl) return;
        const run = function () {
            layoutAprenderParidadeFeedbackOverlay(pageEl);
        };
        /* Um rAF + um timeout após o fim típico do mp-aprender-feedback-in — evita vários getBoundingClientRect
           em sequência (efeito “travado” ao revelar correção). */
        requestAnimationFrame(run);
        setTimeout(run, 520);
    }

    function syncAprenderCorrecaoViewportBackground() {
        if (!isModoAprenderParidade()) {
            document.body.classList.remove('mp-aprender-correcao-ativa');
            return;
        }
        const pe = document.querySelector('.page.active[data-page-num]');
        if (!pe || pe.classList.contains('page-results-good') || pe.classList.contains('page-results-bad')) {
            document.body.classList.remove('mp-aprender-correcao-ativa');
            return;
        }
        const surface = pe.querySelector('[data-aprender-paridade-surface].aprender-revisao-surface--feedback-only');
        const showCorrecao = pe.dataset.mpAprenderParidadeDone === '1' && surface && !surface.hidden;
        document.body.classList.toggle('mp-aprender-correcao-ativa', !!showCorrecao);
    }

    function resetAprenderParidadeUi() {
        if (typeof window.mpClearAprenderParidadeLiveCorrectionVisuals === 'function') {
            window.mpClearAprenderParidadeLiveCorrectionVisuals();
        }
        document.querySelectorAll('.page[data-page-num]').forEach((pe) => {
            delete pe.dataset.mpAprenderParidadeDone;
            pe.querySelectorAll('.mp-aprender-correcao-veil').forEach(function (v) {
                v.remove();
            });
            const live = pe.querySelector('.aprender-live-layer');
            const surface = pe.querySelector('[data-aprender-paridade-surface]');
            setAprenderLiveLayerParidadeState(live, false);
            if (surface) {
                surface.querySelectorAll('.aprender-revisao-feedback-wrap').forEach(function (w) {
                    w.classList.remove('mp-aprender-feedback-entrance--hold');
                });
                clearAprenderParidadeFeedbackOverlayLayout(surface);
                surface.hidden = true;
                surface.setAttribute('aria-hidden', 'true');
                delete surface._mpRedrawImageMulti;
                surface.querySelectorAll('.revisar-page-6-map-marker').forEach((m) => m.remove());
            }
        });
        syncAprenderCorrecaoViewportBackground();
    }

    function tryRevealAprenderParidadeIfReady() {
        if (!isModoAprenderParidade() || typeof window.mpFillAprenderParidadeSurface !== 'function') return;
        const pageEl = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        if (!pageEl || pageEl.classList.contains('page-results-good') || pageEl.classList.contains('page-results-bad')) return;
        const surface = pageEl.querySelector('[data-aprender-paridade-surface]');
        if (!surface) return;
        if (!isCurrentPageAnswered()) return;
        if (pageEl.dataset.mpAprenderParidadeDone === '1') return;
        const ex = getCurrentExercise();
        if (!ex || ex.tipo === 'introducao' || ex.tipo === 'video') return;
        const collected = collectUserAnswers();
        const veil = document.createElement('div');
        veil.className = 'mp-aprender-correcao-veil';
        veil.setAttribute('aria-hidden', 'true');
        pageEl.appendChild(veil);
        void pageEl.offsetWidth;
        var feedbackWrap = surface.querySelector('.aprender-revisao-feedback-wrap');
        var useFeedbackHold = !!(feedbackWrap && !mpPageContentPrefersReducedMotion());
        try {
            window.mpFillAprenderParidadeSurface(surface, ex, currentPage, collected, normalizeLetterList);
            feedbackWrap = surface.querySelector('.aprender-revisao-feedback-wrap');
            useFeedbackHold = !!(feedbackWrap && !mpPageContentPrefersReducedMotion());
            if (useFeedbackHold && feedbackWrap) {
                feedbackWrap.classList.add('mp-aprender-feedback-entrance--hold');
            }
            const live = pageEl.querySelector('.aprender-live-layer');
            setAprenderLiveLayerParidadeState(live, true);
            if (typeof window.mpApplyAprenderParidadeLiveCorrectionVisuals === 'function') {
                window.mpApplyAprenderParidadeLiveCorrectionVisuals(pageEl, ex, currentPage, collected, normalizeLetterList);
            }
            pageEl.dataset.mpAprenderParidadeDone = '1';
        } catch (err) {
            veil.remove();
            surface.querySelectorAll('.aprender-revisao-feedback-wrap').forEach(function (w) {
                w.classList.remove('mp-aprender-feedback-entrance--hold');
            });
            throw err;
        }
        applyAprenderForwardButtonLabels();
        function finishCorrecaoReveal() {
            surface.hidden = false;
            surface.setAttribute('aria-hidden', 'false');
            layoutAprenderParidadeFeedbackOverlay(pageEl);
            syncAprenderCorrecaoViewportBackground();
            hydrateProtectedExerciseImages(pageEl);
            if (useFeedbackHold && feedbackWrap) {
                requestAnimationFrame(function () {
                    veil.remove();
                    feedbackWrap.classList.remove('mp-aprender-feedback-entrance--hold');
                    void feedbackWrap.offsetWidth;
                    scheduleLayoutAprenderParidadeFeedback(pageEl);
                });
            } else {
                veil.remove();
                scheduleLayoutAprenderParidadeFeedback(pageEl);
            }
        }
        /* Um frame: correção por baixo do véu; no seguinte, véu fora + animação do balão já visível (véu cobria o feedback). */
        requestAnimationFrame(finishCorrecaoReveal);
        setTimeout(function () {
            runMpAprenderCardShellHeightSync(true);
        }, 450);
        setTimeout(function () {
            runMpAprenderCardShellHeightSync(false);
        }, 560);
    }

    function syncAprenderParidadeLayerVisibility() {
        if (!isModoAprenderParidade()) return;
        document.querySelectorAll('.page[data-page-num]').forEach((pageEl) => {
            if (!pageEl.classList.contains('active')) return;
            if (pageEl.classList.contains('page-results-good') || pageEl.classList.contains('page-results-bad')) return;
            const surface = pageEl.querySelector('[data-aprender-paridade-surface]');
            const live = pageEl.querySelector('.aprender-live-layer');
            if (pageEl.dataset.mpAprenderParidadeDone === '1') {
                setAprenderLiveLayerParidadeState(live, true);
                if (surface) {
                    surface.hidden = false;
                    if (typeof surface._mpRedrawImageMulti === 'function') {
                        requestAnimationFrame(() => surface._mpRedrawImageMulti());
                    }
                }
                if (typeof pageEl._mpAprenderParidadeMapRedraw === 'function') {
                    requestAnimationFrame(() => pageEl._mpAprenderParidadeMapRedraw());
                }
                scheduleLayoutAprenderParidadeFeedback(pageEl);
            } else {
                setAprenderLiveLayerParidadeState(live, false);
                if (surface) {
                    clearAprenderParidadeFeedbackOverlayLayout(surface);
                    surface.hidden = true;
                }
            }
        });
        syncAprenderCorrecaoViewportBackground();
    }

    var mpAprenderParidadeResizeTimer = null;
    window.addEventListener('resize', function () {
        if (!isModoAprenderParidade()) return;
        clearTimeout(mpAprenderParidadeResizeTimer);
        mpAprenderParidadeResizeTimer = setTimeout(function () {
            const pe = document.querySelector('.page.active[data-page-num]');
            layoutAprenderParidadeFeedbackOverlay(pe);
            if (pe && typeof pe._mpAprenderParidadeMapRedraw === 'function') {
                pe._mpAprenderParidadeMapRedraw();
            }
        }, 100);
    });

    // Botões de navegação
    const nextBtn = document.getElementById('nextBtn');
    const prevBtn = document.getElementById('prevBtn');

    if (nextBtn) {
        nextBtn.addEventListener('click', function() {
            // Não permite avançar se o botão estiver desabilitado
            if (this.classList.contains('disabled')) {
                return;
            }

            if (!isReviewMode && isModoAprenderParidade() && currentExerciseNeedsCorrigirStep()) {
                const pageEl = document.querySelector(`.page[data-page-num="${currentPage}"]`);
                if (pageEl && isCurrentPageAnswered() && pageEl.dataset.mpAprenderParidadeDone !== '1') {
                    tryRevealAprenderParidadeIfReady();
                    applyAprenderForwardButtonLabels();
                    return;
                }
            }
            
            if (isReviewMode) {
                if (currentReviewPage < totalReviewPages) {
                    currentReviewPage++;
                    updateReviewPage();
                }
            } else {
                if (currentPage < totalPages) {
                    currentPage++;
                    updatePage();
                    if (window.MpAprenderInspector && typeof window.__mpAprenderCollectAnswers === 'function') {
                        window.MpAprenderInspector.syncAnswersFromCollector(window.__mpAprenderCollectAnswers, 'apos_avancar');
                    }
                }
            }
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function() {
            if (isReviewMode) {
                if (currentReviewPage > 1) {
                    currentReviewPage--;
                    updateReviewPage();
                }
            } else {
            if (currentPage > 1) {
                currentPage--;
                updatePage();
                if (window.MpAprenderInspector && typeof window.__mpAprenderCollectAnswers === 'function') {
                    window.MpAprenderInspector.syncAnswersFromCollector(window.__mpAprenderCollectAnswers, 'apos_recuar');
                }
                }
            }
        });
    }

    // Botões de resposta (múltipla escolha) - Page 2
    const answerButtons = document.querySelectorAll('.page-2-answer-btn');
    answerButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            // Remove seleção anterior
            answerButtons.forEach(b => b.classList.remove('selected'));
            // Adiciona seleção atual
            this.classList.add('selected');
        });
    });

    // Botões de resposta (múltipla escolha / seleção múltipla) — limpar só dentro da mesma .page
    document.querySelectorAll('.page-3-answer-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            const pageEl = this.closest('.page');
            if (!pageEl) return;
            const pageNum = Number(pageEl.getAttribute('data-page-num'));
            const ex = window.exerciciosData?.exercicios?.find(e => Number(e.page) === pageNum);
            const tipo = ex?.tipo || '';
            const multi = tipo === 'multiple_selection' || (tipo === 'multiple_choice' && isPage3MultiLetterChoice(ex));
            if (multi) {
                this.classList.toggle('selected');
            } else {
                pageEl.querySelectorAll('.page-3-answer-btn').forEach(b => b.classList.remove('selected'));
                this.classList.add('selected');
            }
            updateNextButtonState();
        });
    });

    // Verdadeiro/Falso: delegação (vários exercícios V/F na mesma atividade; página correta via data-page-num)
    const contentAreaEl = document.querySelector('.content-area');
    if (contentAreaEl) {
        contentAreaEl.addEventListener('click', function(e) {
            const tBtn = e.target.closest('.page-4-true-btn');
            const fBtn = e.target.closest('.page-4-false-btn');
            if (!tBtn && !fBtn) return;
            const pageEl = (tBtn || fBtn).closest('.page');
            if (!pageEl) return;
            const pageNum = parseInt(pageEl.getAttribute('data-page-num'), 10);
            if (!Number.isFinite(pageNum) || pageNum !== currentPage) return;

            const trueEl = pageEl.querySelector('.page-4-true-btn');
            const falseEl = pageEl.querySelector('.page-4-false-btn');
            if (tBtn) {
                if (trueEl) trueEl.classList.add('selected');
                if (falseEl) falseEl.classList.remove('selected');
            } else {
                if (falseEl) falseEl.classList.add('selected');
                if (trueEl) trueEl.classList.remove('selected');
            }
            updateNextButtonState();
            if (isModoAprenderParidade()) {
                return;
            }
            setTimeout(() => {
                if (currentPage === pageNum && currentPage < totalPages) {
                    currentPage++;
                    updatePage();
                }
            }, 200);
        });
    }

    // Funcionalidade de drag and drop para reordenar opções verticais (página 5)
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
    
    // Ordem inicial dos itens da página 5 (reordenar) - para validar se houve mudança
    let page5InitialOrder = [];
    let page5CorrectOrder = []; // Ordem correta do JSON para validação
    
    function initDragAndDrop() {
        const answersContainer = document.querySelector('.page-5-answers-vertical');
        if (!answersContainer) return;
        
        // Limpa estado anterior e remove listeners antigos
        cleanupDragState();
        
        const items = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
        
        // Salva a ordem correta do JSON (se ainda não foi salva)
        if (page5CorrectOrder.length === 0 && items.length > 0) {
            page5CorrectOrder = items.map(item => item.getAttribute('data-answer'));
        }
        
        const orderedItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));

        if (page5InitialOrder.length === 0) {
            page5InitialOrder = orderedItems.map(item => item.getAttribute('data-answer'));
        }

        orderedItems.forEach((item, index) => {
            item.dataset.index = index;
            item.removeAttribute('draggable');
            
            // Remove listeners antigos se existirem
            const newItem = item.cloneNode(true);
            item.parentNode.replaceChild(newItem, item);
        });
        
        // Re-seleciona os itens após clonar
        const freshItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
        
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
                const allItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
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
                const allItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
                allItems.forEach(i => i.classList.remove('drag-over'));
                
                // Atualiza índices
                const updatedItems = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
                updatedItems.forEach((item, index) => {
                    item.dataset.index = index;
                });

                const dragPageEl = answersContainer.closest('.page');
                if (dragPageEl) {
                    dragPageEl.dataset.mpDragOrderInteracted = '1';
                }
                
                // Atualiza o estado do botão após reordenar
                updateNextButtonState();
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

    // Sistema de ligação visual para página 7
    let page7Connections = {}; // { leftId: rightId } - usando IDs em vez de índices

    function shuffleArrayInPlace(arr) {
        for (let i = arr.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            const tmp = arr[i];
            arr[i] = arr[j];
            arr[j] = tmp;
        }
        return arr;
    }

    function isCmImageButton(btn) {
        return !!(btn && btn.classList.contains('page-7-answer-btn-multi--image'));
    }

    /** Embaralha por tipo: imagens primeiro; texto↔texto e imagem↔imagem na mesma linha. */
    function shuffleCmGridColumns(grid) {
        if (!grid) return;

        const overlay = grid.querySelector('.page-7-lines-overlay');
        if (overlay) overlay.remove();

        const leftBtns = Array.from(grid.querySelectorAll('.page-7-answer-btn-multi[data-column="left"]'));
        const rightBtns = Array.from(grid.querySelectorAll('.page-7-answer-btn-multi[data-column="right"]'));
        if (leftBtns.length === 0 && rightBtns.length === 0) return;

        const leftText = leftBtns.filter(function (b) { return !isCmImageButton(b); });
        const leftImg = leftBtns.filter(isCmImageButton);
        const rightText = rightBtns.filter(function (b) { return !isCmImageButton(b); });
        const rightImg = rightBtns.filter(isCmImageButton);

        if (leftText.length > 1) shuffleArrayInPlace(leftText);
        if (rightText.length > 1) shuffleArrayInPlace(rightText);
        if (leftImg.length > 1) shuffleArrayInPlace(leftImg);
        if (rightImg.length > 1) shuffleArrayInPlace(rightImg);

        const orderedLeft = leftImg.concat(leftText);
        const orderedRight = rightImg.concat(rightText);

        Array.from(grid.querySelectorAll('.page-7-answer-btn-multi')).forEach(function (btn) {
            btn.remove();
        });

        const max = Math.max(orderedLeft.length, orderedRight.length);
        for (let i = 0; i < max; i++) {
            if (orderedLeft[i]) grid.appendChild(orderedLeft[i]);
            if (orderedRight[i]) grid.appendChild(orderedRight[i]);
        }
    }
    
    function initPage7Connections() {
        // Reseta conexões existentes
        page7Connections = {};
        const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        const gridContainer = pageElement ? pageElement.querySelector('.page-7-answers-multi-grid') : null;
        if (!gridContainer) return;

        shuffleCmGridColumns(gridContainer);
        
        // Remove todas as seleções iniciais
        gridContainer.querySelectorAll('.page-7-answer-btn-multi').forEach(btn => {
            btn.classList.remove('selected');
        });
        
        // Remove overlay existente se houver
        const existingOverlay = gridContainer.querySelector('.page-7-lines-overlay');
        if (existingOverlay) {
            existingOverlay.remove();
        }
        
        // Garante que o grid tenha position relative
        gridContainer.style.position = 'relative';
        
        // Cria SVG overlay para desenhar linhas
        const overlay = document.createElement('div');
        overlay.className = 'page-7-lines-overlay';
        overlay.style.position = 'absolute';
        overlay.style.top = '0';
        overlay.style.left = '0';
        overlay.style.width = '100%';
        overlay.style.height = '100%';
        overlay.style.pointerEvents = 'none';
        overlay.style.zIndex = '20';
        overlay.style.overflow = 'visible';
        
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.style.position = 'absolute';
        svg.style.top = '0';
        svg.style.left = '0';
        svg.style.width = '100%';
        svg.style.height = '100%';
        svg.style.overflow = 'visible';
        overlay.appendChild(svg);
        
        // Adiciona overlay ao grid
        gridContainer.appendChild(overlay);
        
        const answerButtons = Array.from(gridContainer.querySelectorAll('.page-7-answer-btn-multi'));
        
        function getColumn(btn) {
            return btn.getAttribute('data-column') === 'right' ? 'right' : 'left';
        }
        
        function drawLines() {
            // Limpa linhas anteriores
            svg.innerHTML = '';
            
            if (Object.keys(page7Connections).length === 0) return;
            
            // Obtém dimensões do grid
            const gridRect = gridContainer.getBoundingClientRect();
            const gridWidth = gridRect.width;
            const gridHeight = gridRect.height;
            
            // Atualiza dimensões do SVG com valores absolutos
            svg.setAttribute('width', gridWidth.toString());
            svg.setAttribute('height', gridHeight.toString());
            svg.setAttribute('viewBox', `0 0 ${gridWidth} ${gridHeight}`);
            
            // Busca os botões novamente para garantir que estão atualizados
            const currentButtons = Array.from(gridContainer.querySelectorAll('.page-7-answer-btn-multi'));
            
            Object.keys(page7Connections).forEach(leftId => {
                const rightId = page7Connections[leftId];
                
                // Encontra os botões pelos IDs
                const leftBtn = currentButtons.find(btn => btn.getAttribute('data-column') === 'left' && btn.getAttribute('data-answer') === leftId);
                const rightBtn = currentButtons.find(btn => btn.getAttribute('data-column') === 'right' && btn.getAttribute('data-answer') === rightId);
                
                if (!leftBtn || !rightBtn) return;
                
                const leftRect = leftBtn.getBoundingClientRect();
                const rightRect = rightBtn.getBoundingClientRect();
                
                // Calcula coordenadas relativas ao grid
                const x1 = leftRect.right - gridRect.left;
                const y1 = leftRect.top + leftRect.height / 2 - gridRect.top;
                const x2 = rightRect.left - gridRect.left;
                const y2 = rightRect.top + rightRect.height / 2 - gridRect.top;
                
                // Calcula pontos de controle para curva suave
                const controlX = (x1 + x2) / 2;
                const controlY1 = y1;
                const controlY2 = y2;
                
                // Cria linha curva SVG usando path
                const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
                const d = `M ${x1} ${y1} Q ${controlX} ${(y1 + y2) / 2} ${x2} ${y2}`;
                path.setAttribute('d', d);
                path.setAttribute('stroke', '#FFD700');
                path.setAttribute('stroke-width', '2.5');
                path.setAttribute('stroke-dasharray', '6,4');
                path.setAttribute('fill', 'none');
                path.setAttribute('stroke-linecap', 'round');
                svg.appendChild(path);
            });
        }
        
        function updateLines() {
            requestAnimationFrame(() => {
                drawLines();
            });
        }
        
        // Função para atualizar linhas durante animação de colunas
        function animateLinesUpdate() {
            const startTime = Date.now();
            const duration = 500; // Duração da animação CSS (0.5s)
            
            function update() {
                const elapsed = Date.now() - startTime;
                if (elapsed < duration) {
                    drawLines();
                    requestAnimationFrame(update);
                } else {
                    // Atualiza uma última vez após a animação
                    drawLines();
                }
            }
            
            requestAnimationFrame(update);
        }
        
        // Remove listeners antigos clonando os botões
        answerButtons.forEach(btn => {
            const newBtn = btn.cloneNode(true);
            btn.parentNode.replaceChild(newBtn, btn);
        });
        
        // Re-seleciona os botões após clonar
        const freshButtons = Array.from(gridContainer.querySelectorAll('.page-7-answer-btn-multi'));
        
        freshButtons.forEach((btn) => {
            btn.addEventListener('click', function() {
                const column = getColumn(this);
                const btnId = this.getAttribute('data-answer');
                const wasSelected = this.classList.contains('selected');
                
                // Se já está selecionado e clica novamente, remove seleção e conexão
                if (wasSelected) {
                    this.classList.remove('selected');
                    
                    // Remove conexão se existir (usando ID)
                    if (column === 'left') {
                        if (page7Connections[btnId] !== undefined) {
                            delete page7Connections[btnId];
                        }
                    } else {
                        // Procura e remove conexão que aponta para este botão da direita
                        Object.keys(page7Connections).forEach(leftId => {
                            if (page7Connections[leftId] === btnId) {
                                delete page7Connections[leftId];
                            }
                        });
                    }
                    
                    // Ajusta espaçamento das colunas baseado no número de conexões
                    const hasConnections = Object.keys(page7Connections).length > 0;
                    if (hasConnections) {
                        gridContainer.style.columnGap = '48px';
                    } else {
                        gridContainer.style.columnGap = '';
                    }
                    
                    // Atualiza linhas durante a animação de aproximação
                    animateLinesUpdate();
                    updateNextButtonState(); // Atualiza estado do botão
                    return;
                }
                
                // Adiciona seleção
                this.classList.add('selected');
                
                // Encontra todos os cards selecionados de cada coluna
                let lastSelectedLeft = null;
                let lastSelectedRight = null;
                
                freshButtons.forEach((selectedBtn, idx) => {
                    if (selectedBtn.classList.contains('selected')) {
                        if (getColumn(selectedBtn) === 'left') {
                            lastSelectedLeft = {
                                index: idx,
                                leftId: selectedBtn.getAttribute('data-answer')
                            };
                        } else {
                            lastSelectedRight = {
                                index: idx,
                                rightId: selectedBtn.getAttribute('data-answer')
                            };
                        }
                    }
                });
                
                // Se há pelo menos um card de cada coluna selecionado, cria conexão
                if (lastSelectedLeft && lastSelectedRight) {
                    // IMPORTANTE: Cada card só pode ter UMA conexão
                    // Remove conexões antigas do card da esquerda se existir
                    delete page7Connections[lastSelectedLeft.leftId];
                    
                    // Remove conexões antigas que apontam para o card da direita
                    Object.keys(page7Connections).forEach(leftId => {
                        if (page7Connections[leftId] === lastSelectedRight.rightId) {
                            delete page7Connections[leftId];
                        }
                    });
                    
                    // Cria a nova conexão usando IDs
                    page7Connections[lastSelectedLeft.leftId] = lastSelectedRight.rightId;
                    
                    // Afasta as colunas quando há conexões
                    const hasConnections = Object.keys(page7Connections).length > 0;
                    if (hasConnections) {
                        gridContainer.style.columnGap = '48px';
                    } else {
                        gridContainer.style.columnGap = '';
                    }
                    
                    // Após criar a conexão, desseleciona os cards automaticamente
                    freshButtons[lastSelectedLeft.index].classList.remove('selected');
                    freshButtons[lastSelectedRight.index].classList.remove('selected');
                    
                    // Atualiza linhas durante a animação de afastamento
                    animateLinesUpdate();
                    updateNextButtonState(); // Atualiza estado do botão
                } else {
                    updateLines();
                    updateNextButtonState(); // Atualiza estado do botão
                }
            });
        });
        
        // Redesenha linhas ao redimensionar
        const resizeHandler = () => updateLines();
        window.addEventListener('resize', resizeHandler);
        
        // Desenha linhas iniciais
        setTimeout(updateLines, 100);
    }

    // Sistema de preenchimento de lacunas (página 9)
    let page9WordMapping = {}; // { blankIndex: buttonElement }

    function ensurePage9Lacunas(pageElement) {
        if (!pageElement) return;
        const sentenceEl = pageElement.querySelector('.page-9-sentence-text');
        if (!sentenceEl) return;

        const rawSentence = sentenceEl.textContent || '';
        const trimmed = rawSentence.trim();
        const hasPlaceholder = /_{6,}/.test(rawSentence);
        const hasRenderedLacuna = !!sentenceEl.querySelector('.page-9-lacuna');

        // Se não houver lacuna para renderizar, apenas garante ponto final uma única vez.
        if (!hasPlaceholder) {
            if (trimmed && !trimmed.endsWith('.')) {
                sentenceEl.textContent = rawSentence + '.';
            }
            return;
        }

        if (!hasRenderedLacuna) {
            const parts = rawSentence.split(/_{6,}/g);
            sentenceEl.textContent = '';
            parts.forEach((part, index) => {
                sentenceEl.appendChild(document.createTextNode(part));
                if (index < parts.length - 1) {
                    const lacuna = document.createElement('span');
                    lacuna.className = 'page-9-lacuna';
                    sentenceEl.appendChild(lacuna);
                }
            });
        }

        const renderedText = (sentenceEl.textContent || '').trim();
        if (renderedText && !renderedText.endsWith('.')) {
            sentenceEl.appendChild(document.createTextNode('.'));
        }
    }
    
    function initPage9WordFill() {
        const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
        if (!pageElement) return;
        ensurePage9Lacunas(pageElement);

        const wordOptionButtons = pageElement.querySelectorAll('.page-9-word-option-btn');
        const blankSpaces = pageElement.querySelectorAll('.page-9-lacuna');
        
        // Remove listeners antigos clonando os botões
        wordOptionButtons.forEach(btn => {
            const newBtn = btn.cloneNode(true);
            btn.parentNode.replaceChild(newBtn, btn);
        });
        
        // Re-seleciona os botões após clonar
        const freshWordButtons = Array.from(pageElement.querySelectorAll('.page-9-word-option-btn'));
        const freshBlankSpaces = Array.from(pageElement.querySelectorAll('.page-9-lacuna'));
        
        freshWordButtons.forEach(btn => {
            btn.addEventListener('click', function() {
                // Verifica se este botão já está mapeado para uma lacuna
                let mappedBlankIndex = null;
                Object.keys(page9WordMapping).forEach(blankIdx => {
                    if (page9WordMapping[blankIdx] === this) {
                        mappedBlankIndex = parseInt(blankIdx);
                    }
                });
                
                // Se o botão já está em uma lacuna, remove ele (desseleciona)
                if (mappedBlankIndex !== null) {
                    const blank = freshBlankSpaces[mappedBlankIndex];
                    if (blank) {
                        blank.textContent = '';
                        blank.classList.remove('filled');
                    }
                    delete page9WordMapping[mappedBlankIndex];
                    this.classList.remove('used');
                    updateNextButtonState(); // Atualiza estado do botão
                    return;
                }
                
                // Se o botão não está em nenhuma lacuna, procura uma lacuna vazia
                let emptyBlankIndex = null;
                for (let i = 0; i < freshBlankSpaces.length; i++) {
                    if (!page9WordMapping[i]) {
                        emptyBlankIndex = i;
                        break;
                    }
                }
                
                // Se há lacuna vazia, preenche ela
                if (emptyBlankIndex !== null) {
                    const blank = freshBlankSpaces[emptyBlankIndex];
                    blank.textContent = this.textContent.trim();
                    blank.classList.add('filled');
                    page9WordMapping[emptyBlankIndex] = this;
                    this.classList.add('used');
                    updateNextButtonState(); // Atualiza estado do botão
                }
            });
        });
    }

    function getImageMultiRegionCountForPage(pageNum) {
        const ex = window.exerciciosData?.exercicios?.find(e => Number(e.page) === Number(pageNum));
        if (!ex || ex.tipo !== 'image_multi_points') return 0;
        let c = ex.coordenada_correta;
        if (typeof c === 'string') {
            try { c = JSON.parse(c); } catch (e) { c = null; }
        }
        if (window.MpImageMultiRegions && typeof window.MpImageMultiRegions.regionsFromCoordenadaCorreta === 'function') {
            return window.MpImageMultiRegions.regionsFromCoordenadaCorreta(c || []).length;
        }
        return Array.isArray(c) ? c.length : 0;
    }

    function imageMultiCoverToNorm(cx, cy, w, h, nw, nh) {
        if (!nw || !nh) return null;
        const s = Math.max(w / nw, h / nh);
        const ox = (w - nw * s) / 2;
        const oy = (h - nh * s) / 2;
        const ix = (cx - ox) / s;
        const iy = (cy - oy) / s;
        return { x: Math.max(0, Math.min(1, ix / nw)), y: Math.max(0, Math.min(1, iy / nh)) };
    }
    function imageMultiNormToCover(fx, fy, w, h, nw, nh) {
        if (!nw || !nh) return null;
        const s = Math.max(w / nw, h / nh);
        const ox = (w - nw * s) / 2;
        const oy = (h - nh * s) / 2;
        return { x: fx * nw * s + ox, y: fy * nh * s + oy };
    }

    /**
     * Páginas inativas ficam com display:none — a imagem mede 0×0 e as normas/readbacks falham (ex.: tudo {1,1}).
     * Expõe temporariamente cada card image_multi off-screen para o motor de layout calcular rect/naturalSize.
     */
    function withImageMultiPagesMeasurable(run) {
        const snapshots = [];
        document.querySelectorAll('.page[data-tipo="image_multi_points"]').forEach((pageEl) => {
            const mapImage = pageEl.querySelector('.page-6-map-image');
            if (!mapImage) return;
            const rect = mapImage.getBoundingClientRect();
            if (rect.width >= 2 && rect.height >= 2) return;
            snapshots.push({
                el: pageEl,
                display: pageEl.style.display,
                position: pageEl.style.position,
                left: pageEl.style.left,
                top: pageEl.style.top,
                visibility: pageEl.style.visibility,
                width: pageEl.style.width,
                height: pageEl.style.height,
                zIndex: pageEl.style.zIndex,
                pointerEvents: pageEl.style.pointerEvents,
                flexDirection: pageEl.style.flexDirection,
            });
            pageEl.style.display = 'flex';
            pageEl.style.flexDirection = 'column';
            pageEl.style.position = 'fixed';
            pageEl.style.left = '-99999px';
            pageEl.style.top = '0';
            pageEl.style.visibility = 'hidden';
            pageEl.style.width = 'min(100vw, 800px)';
            pageEl.style.height = 'auto';
            pageEl.style.zIndex = '-1';
            pageEl.style.pointerEvents = 'none';
        });
        if (snapshots.length) {
            void document.documentElement.offsetHeight;
        }
        try {
            return run();
        } finally {
            snapshots.forEach((s) => {
                const el = s.el;
                el.style.display = s.display;
                el.style.position = s.position;
                el.style.left = s.left;
                el.style.top = s.top;
                el.style.visibility = s.visibility;
                el.style.width = s.width;
                el.style.height = s.height;
                el.style.zIndex = s.zIndex;
                el.style.pointerEvents = s.pointerEvents;
                el.style.flexDirection = s.flexDirection;
            });
        }
    }

    // Sistema de contagem de respostas
    // totalQuestions será calculado dinamicamente baseado nas páginas com exercícios
    
    // Respostas corretas definidas para testes
    const correctAnswers = {
        2: 'C', // Página 2 - resposta C
        3: 'true', // Página 3 - Verdadeiro
        4: '2', // Página 4 - segunda opção (data-answer="2")
        5: 'answered', // Página 5 - mapa 1 (sempre correto se movido)
        6: 'answered', // Página 6 - mapa 2 (sempre correto se movido)
        7: null, // Página 7 - será extraído do JSON se for column_matching
        8: 'answered', // Página 8 - preenchimento livre (sempre correto se preenchido)
        9: ['sustentável', 'saudável'] // Página 9 - palavras: "sustentável" e "saudável" (em qualquer ordem)
    };
    
    // Extrai respostas corretas do JSON se disponível
    if (window.exerciciosData && window.exerciciosData.exercicios) {
        window.exerciciosData.exercicios.forEach(exercicio => {
            const page = exercicio.page;
            // Ignora páginas de introdução e vídeo (sem exercício)
            if (exercicio.tipo === 'introducao' || exercicio.tipo === 'video') {
                return;
            }
            
            // Extrai resposta correta baseado no tipo de exercício
            if (exercicio.tipo === 'multiple_choice' && exercicio.resposta_correta) {
                correctAnswers[page] = exercicio.resposta_correta;
            } else if (exercicio.tipo === 'multiple_selection') {
                const raw = exercicio.respostas_corretas ?? exercicio.resposta_correta;
                if (raw) {
                    correctAnswers[page] = normalizeLetterList(raw).slice().sort();
                }
            } else if (exercicio.tipo === 'true_false' && exercicio.resposta_correta !== undefined) {
                correctAnswers[page] = exercicio.resposta_correta ? 'true' : 'false';
            } else if (exercicio.tipo === 'drag_order' && exercicio.ordem_correta) {
                correctAnswers[page] = exercicio.ordem_correta;
            } else if (exercicio.tipo === 'map_drag') {
                // Salva coordenadas corretas se existirem, senão apenas 'answered'
                if (exercicio.coordenada_correta) {
                    correctAnswers[page] = exercicio.coordenada_correta;
                } else {
                    correctAnswers[page] = 'answered';
                }
            } else if (exercicio.tipo === 'image_multi_points') {
                let coord = exercicio.coordenada_correta;
                if (coord) {
                    if (typeof coord === 'string') {
                        try { coord = JSON.parse(coord); } catch (e) { coord = null; }
                    }
                    if (coord && typeof coord === 'object' && !Array.isArray(coord)) {
                        if (Array.isArray(coord.polygon) || (coord.x !== undefined && coord.y !== undefined)) {
                            coord = [coord];
                        }
                    }
                    if (Array.isArray(coord) && coord.length > 0) {
                        correctAnswers[page] = coord;
                    } else {
                        correctAnswers[page] = 'answered';
                    }
                } else {
                    correctAnswers[page] = 'answered';
                }
            } else if (exercicio.tipo === 'column_matching' && exercicio.relacionamentos_corretos) {
                // Converte relacionamentos para formato de validação
                correctAnswers[page] = exercicio.relacionamentos_corretos.map(rel => ({
                    esquerda: rel.esquerda.toString(),
                    direita: rel.direita.toString()
                }));
            } else if (exercicio.tipo === 'text_input' && exercicio.lacunas) {
                const correctBlanks = exercicio.lacunas.map(l => {
                    if (Array.isArray(l.respostas_aceites) && l.respostas_aceites.length > 0) {
                        return l.respostas_aceites.map(a => String(a).toLowerCase().trim()).filter(Boolean);
                    }
                    const s = (l.resposta_correta || '').toLowerCase().trim();
                    return s ? [s] : [];
                }).filter(arr => arr.length > 0);
                if (correctBlanks.length > 0) {
                    correctAnswers[page] = correctBlanks;
                }
            } else if (exercicio.tipo === 'fill_blanks' && exercicio.lacunas) {
                correctAnswers[page] = exercicio.lacunas.map(l => l.palavra).sort();
            }
        });
    }
    
    // Função para coletar respostas do usuário
    function collectUserAnswers() {
        return withImageMultiPagesMeasurable(collectUserAnswersAfterLayout);
    }
    window.__mpAprenderCollectAnswers = collectUserAnswers;

    function collectUserAnswersAfterLayout() {
        const answers = {};
        
        if (!window.exerciciosData || !window.exerciciosData.exercicios) {
            return answers;
        }
        
        // Itera sobre todos os exercícios e coleta respostas baseado no tipo
        window.exerciciosData.exercicios.forEach(exercicio => {
            const page = exercicio.page;
            const tipo = exercicio.tipo;
            
            // Ignora páginas sem resposta
            if (tipo === 'introducao' || tipo === 'video') {
                return;
            }
            
            const pageElement = document.querySelector(`.page[data-page-num="${page}"]`);
            if (!pageElement) return;
            
            // Múltipla escolha / seleção múltipla
            if (tipo === 'multiple_choice' || tipo === 'multiple_selection') {
                const selectedBtns = pageElement.querySelectorAll('.page-3-answer-btn.selected');
                if (selectedBtns.length > 0) {
                    const letters = normalizeLetterList(Array.from(selectedBtns).map(b => b.getAttribute('data-answer')));
                    if (tipo === 'multiple_selection' || letters.length > 1) {
                        answers[page] = letters.slice().sort();
                    } else {
                        answers[page] = letters[0] || '';
                    }
                }
            }
            
            // Verdadeiro/Falso
            if (tipo === 'true_false') {
                const trueBtn = pageElement.querySelector('.page-4-true-btn.selected');
                const falseBtn = pageElement.querySelector('.page-4-false-btn.selected');
                if (trueBtn) {
                    answers[page] = 'true';
                } else if (falseBtn) {
                    answers[page] = 'false';
                }
            }
            
            // Drag Order: só conta resposta depois de o aluno arrastar (senão a ordem do HTML = gabarito em páginas por abrir)
            if (tipo === 'drag_order') {
                if (pageElement.dataset.mpDragOrderInteracted !== '1') {
                    return;
                }
                const answersContainer = pageElement.querySelector('.page-5-answers-vertical');
                if (answersContainer) {
                    const items = Array.from(answersContainer.querySelectorAll('.page-5-answer-btn-vertical'));
                    if (items.length > 0) {
                        const currentOrder = items.map(item => item.getAttribute('data-answer'));
                        answers[page] = currentOrder;
                    }
                }
            }
            
            // Map Drag
            if (tipo === 'map_drag') {
                const mapMarker = pageElement.querySelector('[id^="mapMarker"]');
                if (mapMarker && mapMarker.style.left && mapMarker.style.left !== '') {
                    const mapContainer = pageElement.querySelector('[class*="map-container"]');
                    if (mapContainer) {
                        const x = parseFloat(mapMarker.style.left) || 0;
                        const y = parseFloat(mapMarker.style.top) || 0;
                        answers[page] = { x: x, y: y };
                    } else {
                        answers[page] = 'answered';
                    }
                }
            }

            // Image multi points: coordenadas normalizadas 0-1 (object-fit cover na imagem)
            if (tipo === 'image_multi_points') {
                const markersContainer = pageElement.querySelector('.page-6-map-markers');
                const mapContainer = pageElement.querySelector('.page-6-map-container');
                const mapImage = pageElement.querySelector('.page-6-map-image');
                if (markersContainer && mapContainer) {
                    const markers = markersContainer.querySelectorAll('.page-6-map-marker');
                    if (markers.length > 0) {
                        const cRect = mapContainer.getBoundingClientRect();
                        const imgRect = mapImage ? mapImage.getBoundingClientRect() : null;
                        const nw = mapImage ? mapImage.naturalWidth : 0;
                        const nh = mapImage ? mapImage.naturalHeight : 0;
                        const imgW = imgRect ? imgRect.width : 0;
                        const imgH = imgRect ? imgRect.height : 0;
                        const imgLeft = imgRect ? imgRect.left - cRect.left : 0;
                        const imgTop = imgRect ? imgRect.top - cRect.top : 0;
                        const layoutOk = imgW >= 2 && imgH >= 2 && nw > 0 && nh > 0;
                        const points = Array.from(markers).map((m) => {
                            const relXs = m.getAttribute('data-mp-rel-x');
                            const relYs = m.getAttribute('data-mp-rel-y');
                            if (layoutOk && relXs != null && relYs != null && relXs !== '' && relYs !== '') {
                                const rx = Number(relXs);
                                const ry = Number(relYs);
                                if (Number.isFinite(rx) && Number.isFinite(ry)) {
                                    const fromRel = imageMultiCoverToNorm(
                                        rx * imgW,
                                        ry * imgH,
                                        imgW,
                                        imgH,
                                        nw,
                                        nh
                                    );
                                    if (fromRel) return fromRel;
                                }
                            }
                            const dsx = m.dataset.mpNormX;
                            const dsy = m.dataset.mpNormY;
                            if (dsx != null && dsy != null && String(dsx) !== '' && String(dsy) !== '') {
                                const nx = Number(dsx);
                                const ny = Number(dsy);
                                if (Number.isFinite(nx) && Number.isFinite(ny)) {
                                    return { x: nx, y: ny };
                                }
                            }
                            if (!layoutOk) return null;
                            const px = parseFloat(m.style.left) || 0;
                            const py = parseFloat(m.style.top) || 0;
                            const mx = px - imgLeft;
                            const my = py - imgTop;
                            const norm = imageMultiCoverToNorm(mx, my, imgW, imgH, nw, nh);
                            if (norm) return norm;
                            if (cRect.width >= 2 && cRect.height >= 2) {
                                return { x: px / cRect.width, y: py / cRect.height };
                            }
                            return null;
                        }).filter((pt) => pt != null);
                        if (points.length > 0) {
                            answers[page] = points;
                        }
                    }
                }
            }
            
            // Column Matching
            if (tipo === 'column_matching') {
                if (Object.keys(page7Connections).length > 0) {
                    const relationships = [];
                    Object.keys(page7Connections).forEach(leftId => {
                        const rightId = page7Connections[leftId];
                        relationships.push({
                            esquerda: leftId,
                            direita: rightId
                        });
                    });
                    if (relationships.length > 0) {
                        answers[page] = relationships;
                    }
                }
            }
            
            // Text Input
            if (tipo === 'text_input') {
                const inputs = pageElement.querySelectorAll('.page-8-fill-input');
                const allFilled = Array.from(inputs).every(input => input.value.trim() !== '');
                if (allFilled && inputs.length > 0) {
                    const pageAnswers = Array.from(inputs).map(input => input.value.trim().toLowerCase());
                    answers[page] = pageAnswers;
                }
            }
            
            // Fill Blanks
            if (tipo === 'fill_blanks') {
                const blanks = pageElement.querySelectorAll('.page-9-lacuna.filled');
                if (blanks.length > 0) {
                    answers[page] = Array.from(blanks).map(blank => blank.textContent.trim()).sort();
                }
            }
        });
        
        return answers;
    }
    
    // Função para verificar se a resposta está correta
    function isAnswerCorrect(questionNum, userAnswer) {
        if (userAnswer === undefined || userAnswer === null || userAnswer === '') {
            return false;
        }
        if (!window.exerciciosData || !Array.isArray(window.exerciciosData.exercicios)) {
            return false;
        }
        const exercicio = window.exerciciosData.exercicios.find(ex => Number(ex.page) === Number(questionNum));
        if (!exercicio) {
            return false;
        }

        const tipo = (exercicio.tipo || '').toLowerCase();
        const correct = correctAnswers[questionNum];

        if (tipo === 'multiple_choice' || tipo === 'multiple_selection') {
            const userLetters = normalizeLetterList(userAnswer);
            const correctLetters = normalizeLetterList(correct);
            if (userLetters.length === 0 || correctLetters.length === 0) return false;
            return userLetters.length === correctLetters.length
                && userLetters.every(letter => correctLetters.includes(letter));
        }

        if (tipo === 'true_false') {
            const userBool = userAnswer === true || userAnswer === 'true' || userAnswer === 1 || userAnswer === '1';
            const correctBool = correct === true || correct === 'true' || correct === 1 || correct === '1';
            return userBool === correctBool;
        }

        if (tipo === 'drag_order') {
            if (!Array.isArray(correct) || !Array.isArray(userAnswer) || correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every((correctId, index) => String(userAnswer[index]) === String(correctId));
        }

        if (tipo === 'map_drag') {
            const correctCoord = correct && typeof correct === 'object' && correct.x !== undefined && correct.y !== undefined ? correct : null;
            const userCoord = userAnswer && typeof userAnswer === 'object' && userAnswer.x !== undefined && userAnswer.y !== undefined
                ? { x: Number(userAnswer.x), y: Number(userAnswer.y) }
                : null;
            if (!correctCoord) {
                return userCoord !== null;
            }
            if (!userCoord) {
                return false;
            }
            const distance = Math.sqrt(Math.pow(userCoord.x - Number(correctCoord.x), 2) + Math.pow(userCoord.y - Number(correctCoord.y), 2));
            return distance <= 40;
        }

        if (tipo === 'image_multi_points') {
            let correctRaw = correct;
            if (typeof correctRaw === 'string') {
                try { correctRaw = JSON.parse(correctRaw); } catch (e) { correctRaw = []; }
            }
            const userArr = Array.isArray(userAnswer) ? userAnswer : [];
            const Mp = window.MpImageMultiRegions;
            if (!Mp || typeof Mp.regionsFromCoordenadaCorreta !== 'function' || typeof Mp.matchUserPointsToRegions !== 'function') {
                return false;
            }
            const regions = Mp.regionsFromCoordenadaCorreta(Array.isArray(correctRaw) ? correctRaw : []);
            if (regions.length === 0) {
                return userArr.length > 0;
            }
            return Mp.matchUserPointsToRegions(userArr, regions);
        }

        if (tipo === 'column_matching') {
            if (!Array.isArray(correct) || !Array.isArray(userAnswer) || correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every(correctRel => {
                const ce = String(correctRel.esquerda ?? correctRel.left ?? '');
                const cd = String(correctRel.direita ?? correctRel.right ?? '');
                return userAnswer.some(userRel => {
                    const ue = String(userRel.esquerda ?? userRel.left ?? '');
                    const ud = String(userRel.direita ?? userRel.right ?? '');
                    return ue === ce && ud === cd;
                });
            });
        }

        if (tipo === 'text_input') {
            if (!Array.isArray(correct) || !Array.isArray(userAnswer) || correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every((acceptableList, index) => {
                const userAnswerLower = String(userAnswer[index] || '').toLowerCase().trim();
                if (Array.isArray(acceptableList)) {
                    return acceptableList.some(a => userAnswerLower === String(a || '').toLowerCase().trim());
                }
                return userAnswerLower === String(acceptableList || '').toLowerCase().trim();
            });
        }

        if (tipo === 'fill_blanks') {
            if (!Array.isArray(correct) || !Array.isArray(userAnswer) || correct.length !== userAnswer.length) {
                return false;
            }
            const correctNorm = correct.map(v => String(v).toLowerCase().trim()).sort();
            const userNorm = userAnswer.map(v => String(v).toLowerCase().trim()).sort();
            return correctNorm.every((v, i) => v === userNorm[i]);
        }

        if (Array.isArray(correct) && Array.isArray(userAnswer)) {
            if (correct.length !== userAnswer.length) {
                return false;
            }
            return correct.every(ans => userAnswer.includes(ans));
        }
        return userAnswer === correct;
    }
    
    // Função para calcular a nota
    function calculateScore(options) {
        const opts = options && typeof options === 'object' ? options : {};
        const userAnswers = opts.answers != null ? opts.answers : collectUserAnswers();
        const timeExpired = !!opts.timeExpired;
        let correct = 0;
        let incorrect = 0;

        // Apenas exercícios com tipo "exercicio" no banco (não "complementar") e que têm resposta a corrigir
        if (!window.exerciciosData || !window.exerciciosData.exercicios) {
            return { correct: 0, incorrect: 0, isGood: false };
        }

        const pagesWithExercises = window.exerciciosData.exercicios
            .filter(ex => ex.conta_para_nota === true && ex.tipo !== 'introducao' && ex.tipo !== 'video')
            .filter(ex => !boosterState.eliminatedPages.has(Number(ex.page)))
            .map(ex => ex.page);

        const totalQuestions = pagesWithExercises.length;

        pagesWithExercises.forEach(page => {
            if (isAnswerCorrect(page, userAnswers[page])) {
                correct++;
            } else {
                incorrect++;
            }
        });

        if (timeExpired && totalQuestions > 0) {
            incorrect = totalQuestions - correct;
        }

        const percentage = totalQuestions > 0 ? (correct / totalQuestions) * 100 : 0;
        const isGood = percentage > 50;

        return { correct, incorrect, isGood };
    }

    /** data-page-num real das páginas de resultado no HTML (evita colisão com exercícios). */
    function getResultPagesFromDom() {
        const goodEl = document.querySelector('.page.page-results-good');
        const badEl = document.querySelector('.page.page-results-bad');
        const ng = goodEl ? parseInt(goodEl.getAttribute('data-page-num'), 10) : NaN;
        const nb = badEl ? parseInt(badEl.getAttribute('data-page-num'), 10) : NaN;
        return {
            good: Number.isFinite(ng) ? ng : totalPages + 1,
            bad: Number.isFinite(nb) ? nb : totalPages + 2
        };
    }

    function resolveActivePageElementForCurrentPage() {
        const cp = Number(currentPage);
        const goodEl = document.querySelector('.page.page-results-good');
        const badEl = document.querySelector('.page.page-results-bad');
        const ng = goodEl ? parseInt(goodEl.getAttribute('data-page-num'), 10) : NaN;
        const nb = badEl ? parseInt(badEl.getAttribute('data-page-num'), 10) : NaN;
        if (Number.isFinite(ng) && cp === ng) return goodEl;
        if (Number.isFinite(nb) && cp === nb) return badEl;
        const onlyEx = document.querySelector(`.page[data-page-num="${cp}"]:not(.page-results-good):not(.page-results-bad)`);
        if (onlyEx) return onlyEx;
        return document.querySelector(`.page[data-page-num="${cp}"]`);
    }

    /** Payload de respostas para API / cache de revisão (mesma lógica que no submeter). */
    function buildRespostasParaApiPayload(collectedAnswers) {
        const respostasParaApi = [];
        if (window.exerciciosData && window.exerciciosData.exercicios) {
            window.exerciciosData.exercicios.forEach(ex => {
                if (boosterState.eliminatedPages.has(Number(ex.page))) return;
                if (ex.tipo === 'introducao' || ex.tipo === 'video') return;
                const answer = collectedAnswers[ex.page];
                const status_resposta = isAnswerCorrect(ex.page, answer) ? 'acertou' : 'errou';
                const item = { exercicio_id: ex.id, tipo_exercicio: ex.tipo, status_resposta: status_resposta };
                if ((ex.tipo === 'multiple_choice' || ex.tipo === 'multiple_selection') && answer != null && answer !== '') {
                    item.resposta_escolha = Array.isArray(answer) ? JSON.stringify(answer) : String(answer);
                } else if (ex.tipo === 'true_false' && answer != null) {
                    item.resposta_booleana = (answer === 'true');
                } else if (ex.tipo === 'map_drag' && answer && typeof answer === 'object' && 'x' in answer) {
                    item.coordenada_x = Math.round(Number(answer.x));
                    item.coordenada_y = Math.round(Number(answer.y));
                } else if (ex.tipo === 'image_multi_points' && Array.isArray(answer)) {
                    item.coordenadas_json = answer.map(p => ({
                        x: Number(p.x),
                        y: Number(p.y)
                    }));
                } else if (ex.tipo === 'drag_order' && Array.isArray(answer)) {
                    item.resposta_ordem_json = answer;
                } else if (ex.tipo === 'column_matching' && Array.isArray(answer)) {
                    item.relacionamentos_json = answer;
                } else if (ex.tipo === 'text_input' && Array.isArray(answer)) {
                    item.lacunas_json = answer;
                } else if (ex.tipo === 'fill_blanks' && Array.isArray(answer)) {
                    item.lacunas_json = answer;
                }
                respostasParaApi.push(item);
            });
        }
        return respostasParaApi;
    }

    /** Normaliza respostas indexadas por página (com ou sem .byPage). */
    function answersByPageFlat(answersByPage) {
        if (!answersByPage || typeof answersByPage !== 'object' || Array.isArray(answersByPage)) return {};
        if (answersByPage.byPage && typeof answersByPage.byPage === 'object' && !Array.isArray(answersByPage.byPage)) {
            return answersByPage.byPage;
        }
        return answersByPage;
    }

    /** Mapeia respostas por página para por exercicio_id (revisão image_multi_points). */
    function buildAnswersByExerciseIdMap(exercicios, answersByPage) {
        const out = {};
        const flat = answersByPageFlat(answersByPage);
        if (!Array.isArray(exercicios)) return out;
        exercicios.forEach((ex) => {
            if (!ex || ex.id == null || ex.page == null) return;
            const p = Number(ex.page);
            const v = flat[p] !== undefined ? flat[p] : flat[String(p)];
            if (v !== undefined) out[String(ex.id)] = v;
        });
        return out;
    }

    window.mpAnswersByPageFlat = answersByPageFlat;
    window.mpBuildAnswersByExerciseIdMap = buildAnswersByExerciseIdMap;

    /**
     * URL da página de revisão com ?ret_modo= para alinhar exercícios Aprender vs Praticar.
     * @param {number|null|undefined} focusPageNum
     * @param {number|null|undefined} resumePageForReturn
     */
    function buildRevisaoPageUrl(focusPageNum, resumePageForReturn) {
        const urlPath = window.location.pathname;
        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
        if (!match) return '/dash/aprender/revisao';
        const disciplinaId = match[1];
        const atividadeId = match[2];
        const q = new URLSearchParams();
        const fp = focusPageNum != null ? Number(focusPageNum) : NaN;
        if (Number.isFinite(fp) && fp >= 1) {
            q.set('focus_page', String(fp));
        }
        let resume = resumePageForReturn != null ? Number(resumePageForReturn) : NaN;
        if (!Number.isFinite(resume) && Number.isFinite(fp)) {
            resume = fp;
        }
        if (Number.isFinite(resume) && resume >= 1) {
            q.set('ret_resume_page', String(resume));
        }
        const cur = new URLSearchParams(window.location.search || '');
        let modoRet = cur.get('modo');
        if (modoRet !== 'aprender' && modoRet !== 'praticar') {
            const modoWin = String(window.modoExercicio || '').toLowerCase();
            if (modoWin === 'aprender' || modoWin === 'praticar') {
                modoRet = modoWin;
            } else if (/\/praticar\/\d+\/\d+/.test(urlPath || '')) {
                modoRet = 'praticar';
            } else {
                try {
                    modoRet = sessionStorage.getItem('mp_last_aprender_modo') || '';
                } catch (_) {
                    modoRet = '';
                }
            }
        }
        if (modoRet === 'aprender' || modoRet === 'praticar') {
            q.set('ret_modo', modoRet);
        }
        const qs = q.toString();
        return `/dash/aprender/revisao/${disciplinaId}/${atividadeId}${qs ? `?${qs}` : ''}`;
    }

    window.buildRevisaoPageUrl = buildRevisaoPageUrl;

    /**
     * Grava localStorage/sessionStorage no formato que revisar.js espera e devolve a URL da revisão.
     * @param {number|null|undefined} focusPageNum - data-page-num da atividade (?focus_page=)
     * @param {number|null|undefined} resumePageForReturn - página para retorno «Voltar ao exercício» (?ret_resume_page=)
     */
    function saveRevisaoCacheFromAprender(focusPageNum, resumePageForReturn) {
        const urlPath = window.location.pathname;
        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
        if (!match) return null;
        const disciplinaId = match[1];
        const atividadeId = match[2];
        const collected = collectUserAnswers();
        const respostasParaApi = buildRespostasParaApiPayload(collected);
        const cacheKey = `exercise_${disciplinaId}_${atividadeId}`;
        const modoCache = String(window.modoExercicio || '').toLowerCase();
        const cacheData = {
            disciplinaId: parseInt(disciplinaId, 10),
            atividadeId: parseInt(atividadeId, 10),
            modoExercicio: (modoCache === 'aprender' || modoCache === 'praticar') ? modoCache : undefined,
            userAnswers: collected,
            answersByExerciseId: buildAnswersByExerciseIdMap(
                Array.isArray(window.exerciciosData?.exercicios) ? window.exerciciosData.exercicios : [],
                collected
            ),
            correctAnswers: correctAnswers,
            timeout_excedido: false,
            exercicios: Array.isArray(window.exerciciosData?.exercicios) ? window.exerciciosData.exercicios : [],
            respostasDetalhadas: respostasParaApi
        };
        try {
            localStorage.setItem(cacheKey, JSON.stringify(cacheData));
            sessionStorage.setItem(cacheKey, JSON.stringify(cacheData));
        } catch (_) {}
        return buildRevisaoPageUrl(focusPageNum, resumePageForReturn);
    }

    window.saveRevisaoCacheFromAprender = saveRevisaoCacheFromAprender;

    function applyPage11TimeoutUi(isTimeout) {
        const section = document.getElementById('mpPage11ResultsSection');
        const beeEl = document.getElementById('page11BeeMessage');
        if (!section) return;
        const defaultMsg = beeEl ? beeEl.getAttribute('data-default-msg') : null;
        if (isTimeout) {
            section.classList.add('is-timeout');
            if (beeEl) {
                beeEl.textContent = 'O cronómetro chegou a zero: não é possível continuar a responder nesta tentativa. As respostas que já deste foram guardadas.';
            }
        } else {
            section.classList.remove('is-timeout');
            if (beeEl && defaultMsg) beeEl.textContent = defaultMsg;
        }
    }

    function processActivitySubmit(isTimedOut) {
            if (isSubmittingActivity) return;
            isSubmittingActivity = true;
            startPracticeTimerAfterInteractionCleanup();

            stopTimer();

            if (isLearningOnlyLesson) {
                hideMpTimeoutSplash();
                // Para aula: não há envio/correção/revisão. Finaliza voltando para detalhes da atividade.
                const route = parseActivityRouteParams();
                if (route && route.disciplinaId && route.atividadeId) {
                    const backUrl = `/dash/atividades/detalhes/${route.disciplinaId}/${route.atividadeId}`;
                    if (window.mpNavigate) window.mpNavigate(backUrl, { hideLoader: true });
                    else window.location.href = backUrl;
                } else {
                    window.history.back();
                }
                isSubmittingActivity = false;
                return;
            }

            const userAnswers = collectUserAnswers();
            const score = calculateScore({ timeExpired: isTimedOut, answers: userAnswers });
            if (isTimedOut) {
                score.isGood = false;
            }
            
            // Extrai disciplinaId e atividadeId da URL
            const urlPath = window.location.pathname;
            const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
            if (match) {
                const disciplinaId = match[1];
                const atividadeId = match[2];
                
                const respostasParaApi = buildRespostasParaApiPayload(userAnswers);
                // Salva os dados em localStorage para uso na revisão.
                // Inclui também respostas detalhadas por exercicio_id para evitar ambiguidades por página.
                const cacheKey = `exercise_${disciplinaId}_${atividadeId}`;
                const modoCacheSubmit = isPraticarActivityPath ? 'praticar' : 'aprender';
                const cacheData = {
                    disciplinaId: parseInt(disciplinaId),
                    atividadeId: parseInt(atividadeId),
                    modoExercicio: modoCacheSubmit,
                    userAnswers: userAnswers,
                    answersByExerciseId: buildAnswersByExerciseIdMap(
                        Array.isArray(window.exerciciosData?.exercicios) ? window.exerciciosData.exercicios : [],
                        userAnswers
                    ),
                    correctAnswers: correctAnswers,
                    timeout_excedido: !!isTimedOut,
                    exercicios: Array.isArray(window.exerciciosData?.exercicios) ? window.exerciciosData.exercicios : [],
                    respostasDetalhadas: respostasParaApi
                };
                localStorage.setItem(cacheKey, JSON.stringify(cacheData));
                try {
                    sessionStorage.setItem(cacheKey, JSON.stringify(cacheData));
                } catch (_) {
                    // sem bloqueio: fallback continua no localStorage
                }

                const saveApiBody = {
                    disciplina_id: parseInt(disciplinaId, 10),
                    atividade_id: parseInt(atividadeId, 10),
                    modo: isPraticarActivityPath ? 'praticar' : 'aprender',
                    respostas: respostasParaApi
                };
                if (window.MpAprenderInspector) {
                    window.MpAprenderInspector.syncAnswersFromCollector(window.__mpAprenderCollectAnswers, 'antes_submeter_gravar_api');
                    window.MpAprenderInspector.recordOutroPedido('submeter_payload_cache', {
                        cacheKey: cacheKey,
                        nItensResposta: respostasParaApi.length,
                        amostraPrimeiroItem: respostasParaApi[0] || null
                    });
                }
                const saveApiPromise = fetch('/dash/aprender/salvar-respostas-exercicios', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(saveApiBody)
                })
                .then(r => {
                    const ct = r.headers.get('content-type');
                    if (ct && ct.includes('application/json')) {
                        return r.json().then(data => ({ ok: r.ok, status: r.status, data }));
                    }
                    return r.text().then(text => ({ ok: r.ok, status: r.status, data: { message: text } }));
                })
                .then(({ ok, status, data }) => {
                    if (window.MpAprenderInspector) {
                        window.MpAprenderInspector.recordSalvarRespostasApi({
                            ok: !!(ok && data && data.success),
                            status: status,
                            data: data,
                            url: '/dash/aprender/salvar-respostas-exercicios',
                            pedidoResumo: {
                                disciplina_id: saveApiBody.disciplina_id,
                                atividade_id: saveApiBody.atividade_id,
                                nRespostas: saveApiBody.respostas.length
                            }
                        });
                    }
                })
                .catch(err => {
                    if (window.MpAprenderInspector) {
                        window.MpAprenderInspector.recordSalvarRespostasApi({
                            ok: false,
                            status: null,
                            data: { message: err && err.message ? err.message : String(err) },
                            erroRede: true,
                            pedidoResumo: {
                                disciplina_id: saveApiBody.disciplina_id,
                                atividade_id: saveApiBody.atividade_id,
                                nRespostas: saveApiBody.respostas.length
                            }
                        });
                    }
                });
                
                // Total de questões = apenas exercícios com tipo "exercicio" no banco (não complementar) e com resposta
                let totalQuestions = 0;
                if (window.exerciciosData && window.exerciciosData.exercicios) {
                    totalQuestions = window.exerciciosData.exercicios
                        .filter(ex => ex.conta_para_nota === true && ex.tipo !== 'introducao' && ex.tipo !== 'video')
                        .filter(ex => !boosterState.eliminatedPages.has(Number(ex.page)))
                        .length;
                }
                
                const tituloAtividadeAprender =
                    (window.exerciciosData && typeof window.exerciciosData.titulo === 'string'
                        ? window.exerciciosData.titulo.trim()
                        : '') || '';
                const tempoGastoSegundos = Math.max(0, Math.floor((Date.now() - startTime) / 1000));
                const legacyBody = {
                    disciplinaId: parseInt(disciplinaId, 10),
                    atividadeId: parseInt(atividadeId, 10),
                    correct: score.correct,
                    total: totalQuestions,
                    tempoExcedido: !!isTimedOut,
                    tempoGastoSegundos,
                    ...(tituloAtividadeAprender !== '' ? { atividadeTitulo: tituloAtividadeAprender } : {})
                };
                const saveLegacyPromise = fetch('/dash/respostas/salvar', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify(legacyBody)
                })
                .then(response => {
                    const ct = response.headers.get('content-type');
                    if (ct && ct.includes('application/json')) {
                        return response.json().then(data => ({ ok: response.ok, status: response.status, data }));
                    }
                    return response.text().then(text => ({
                        ok: response.ok,
                        status: response.status,
                        data: { success: false, message: text }
                    }));
                })
                .then(({ ok, status, data }) => {
                    if (window.MpAprenderInspector) {
                        window.MpAprenderInspector.recordSalvarRespostaLegacy({
                            ok: !!(ok && data && data.success),
                            status: status,
                            data: data,
                            url: '/dash/respostas/salvar',
                            pedidoResumo: legacyBody
                        });
                    }
                })
                .catch(err => {
                    if (window.MpAprenderInspector) {
                        window.MpAprenderInspector.recordSalvarRespostaLegacy({
                            ok: false,
                            status: null,
                            data: { message: err && err.message ? err.message : String(err) },
                            erroRede: true,
                            pedidoResumo: legacyBody
                        });
                    }
                });

                latestPersistPromise = Promise.allSettled([saveApiPromise, saveLegacyPromise]);
            }
            
            // Atualiza os contadores
            const correctCount = document.getElementById('correctCount');
            const incorrectCount = document.getElementById('incorrectCount');
            const correctCountBad = document.getElementById('correctCountBad');
            const incorrectCountBad = document.getElementById('incorrectCountBad');
            
            const { good: resultsPageGood, bad: resultsPageBad } = getResultPagesFromDom();
            const modoAprenderSemResultados = String(window.modoExercicio || '').toLowerCase() === 'aprender';

            if (modoAprenderSemResultados) {
                hideMpTimeoutSplash();
                const route = parseActivityRouteParams();
                if (route && route.disciplinaId && route.atividadeId) {
                    const backUrl = `/dash/atividades/detalhes/${route.disciplinaId}/${route.atividadeId}`;
                    if (window.mpNavigate) window.mpNavigate(backUrl, { hideLoader: true });
                    else window.location.href = backUrl;
                } else {
                    window.history.back();
                }
                isSubmittingActivity = false;
                return;
            }

            if (isTimedOut) {
                if (correctCountBad) correctCountBad.textContent = score.correct;
                if (incorrectCountBad) incorrectCountBad.textContent = score.incorrect;
                currentPage = resultsPageBad;

                const badTitle = document.querySelector('.page-11-results-message-bad');
                const badDesc = document.querySelector('.page-11-results-description');
                if (badTitle) badTitle.textContent = 'Tempo esgotado';
                if (badDesc) {
                    badDesc.textContent = 'Na próxima, atente-se mais ao tempo.';
                }
                applyPage11TimeoutUi(true);
            } else if (score.isGood) {
                applyPage11TimeoutUi(false);
                // Resultado bom - página de resultado bom
                if (correctCount) correctCount.textContent = score.correct;
                if (incorrectCount) incorrectCount.textContent = score.incorrect;
                currentPage = resultsPageGood;
                try {
                    ensureMpResultsGoodImage();
                } catch (_) {}
            } else {
                applyPage11TimeoutUi(false);
                // Resultado ruim - página de resultado ruim
                if (correctCountBad) correctCountBad.textContent = score.correct;
                if (incorrectCountBad) incorrectCountBad.textContent = score.incorrect;
                currentPage = resultsPageBad;
            }

            function finishActivitySubmitUi() {
                hideMpTimeoutSplash();
                requestAnimationFrame(function () {
                    updatePage();
                    requestAnimationFrame(function () {
                        isSubmittingActivity = false;
                    });
                });
            }

            if (isTimedOut) {
                let waitMs = 0;
                if (mpTimeoutSplashShownAt > 0) {
                    waitMs = MP_TIMEOUT_SPLASH_MIN_MS - (Date.now() - mpTimeoutSplashShownAt);
                    if (!Number.isFinite(waitMs) || waitMs < 0) waitMs = 0;
                }
                setTimeout(finishActivitySubmitUi, waitMs);
            } else {
                finishActivitySubmitUi();
            }
    }

    processActivitySubmitForTimeout = processActivitySubmit;

    let mpResultsGoodImagePromise = null;
    function mpGetAuthToken() {
        try {
            return sessionStorage.getItem('mini_passageiros_api_key')
                || localStorage.getItem('mini_passageiros_api_key')
                || localStorage.getItem('token')
                || sessionStorage.getItem('token')
                || '';
        } catch (_) {
            return '';
        }
    }
    function mpNormalizeImgUrl(v) {
        const raw = String(v || '').trim();
        if (!raw) return '';
        if (/^https?:\/\//i.test(raw) || raw.startsWith('/')) return raw;
        return '/' + raw.replace(/^\//, '');
    }
    function ensureMpResultsGoodImage() {
        if (mpResultsGoodImagePromise) return mpResultsGoodImagePromise;
        const route = parseActivityRouteParams && parseActivityRouteParams();
        if (!route || !route.disciplinaId || !route.atividadeId) return Promise.resolve();
        const token = mpGetAuthToken();
        if (!token) return Promise.resolve();
        const ph = document.querySelector('.page.page-results-good .page-10-image-placeholder');
        if (!ph) return Promise.resolve();
        mpResultsGoodImagePromise = fetch('/api/v1/atividades/por-disciplina', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': 'Bearer ' + token
            },
            body: JSON.stringify({ disciplina_id: Number(route.disciplinaId), atividade_id: Number(route.atividadeId) })
        })
        .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
        .then(function (res) {
            if (!res || !res.ok || !res.data || !res.data.success || !res.data.data) return;
            const a = res.data.data;
            const url = mpNormalizeImgUrl(a.miniatura_atividade || a.imagem_principal || '');
            if (!url) return;
            ph.innerHTML = '<img class="mp-ex-image" src="' + url.replace(/"/g, '&quot;') + '" alt="Imagem de conclusão">';
        })
        .catch(function () {})
        .finally(function () {
            // Mantém promise para não repetir requests.
        });
        return mpResultsGoodImagePromise;
    }

    // Botão de submeter
    const submitBtn = document.getElementById('submitBtn');
    if (submitBtn) {
        submitBtn.addEventListener('click', function() {
            if (this.classList.contains('disabled')) {
                return;
            }
            if (isModoAprenderParidade() && currentExerciseNeedsCorrigirStep() && totalPages > 0 && currentPage === totalPages) {
                const pageEl = document.querySelector(`.page[data-page-num="${currentPage}"]`);
                if (pageEl && isCurrentPageAnswered() && pageEl.dataset.mpAprenderParidadeDone !== '1') {
                    tryRevealAprenderParidadeIfReady();
                    applyAprenderForwardButtonLabels();
                    return;
                }
            }
            processActivitySubmit(false);
        });
    }

    function mpGetVideoIframeFromPage(pageEl) {
        if (!pageEl) return null;
        const wrap = pageEl.querySelector('.mp-video-simple');
        if (!wrap) return null;
        const iframe = wrap.querySelector('.mp-video-simple__iframe');
        return iframe || null;
    }

    function mpStopVideoInPage(pageEl) {
        const iframe = mpGetVideoIframeFromPage(pageEl);
        if (!iframe) return;
        const srcAtual = String(iframe.getAttribute('src') || '').trim();
        if (!srcAtual) return;
        // Guarda o src original para poder restaurar se o utilizador voltar ao card.
        if (!iframe.dataset.mpVideoSrc) {
            iframe.dataset.mpVideoSrc = srcAtual;
        }
        // Limpa src para parar a reprodução (pausa/para imediatamente).
        iframe.removeAttribute('src');
        const wrap = pageEl.querySelector('.mp-video-simple');
        if (wrap) {
            wrap.classList.remove('is-loaded');
            wrap.classList.add('is-shielded');
        }
    }

    function mpRestoreVideoInPage(pageEl) {
        const iframe = mpGetVideoIframeFromPage(pageEl);
        if (!iframe) return;
        const currentSrc = String(iframe.getAttribute('src') || '').trim();
        if (currentSrc) return;
        const saved = String(iframe.dataset.mpVideoSrc || '').trim();
        if (!saved) return;
        const wrap = pageEl.querySelector('.mp-video-simple');
        if (wrap) {
            wrap.classList.remove('is-loaded');
            // mantém shield até o utilizador clicar no vídeo
            wrap.classList.add('is-shielded');
        }
        iframe.addEventListener('load', function() {
            if (wrap) wrap.classList.add('is-loaded');
        }, { once: true });
        iframe.addEventListener('error', function() {
            if (wrap) wrap.classList.add('is-loaded');
        }, { once: true });
        iframe.setAttribute('src', saved);
    }

    // Ao clicar fora do vídeo, forçamos "desfoco" para esconder os overlays do player do YouTube.
    document.addEventListener('pointerdown', function(ev) {
        const t = ev.target;
        if (!t || !t.closest) return;
        // Se clicou dentro do vídeo, não mexe.
        if (t.closest('.mp-video-simple')) return;
        // Se a página ativa não é vídeo, ignora.
        const activeVideoPage = document.querySelector('.page.active[data-tipo="video"]');
        if (!activeVideoPage) return;
        const wrap = activeVideoPage.querySelector('.mp-video-simple');
        if (!wrap) return;
        // Ativa o shield: o mouse sai do iframe e os controles do YouTube somem.
        wrap.classList.add('is-shielded');
    }, true);

    function updatePage() {
        // Se estávamos num card de vídeo e vamos sair dele, parar o vídeo.
        const prevActiveVideoPage = document.querySelector('.page.active[data-tipo="video"]');

        // Esconde todas as páginas
        document.querySelectorAll('.page').forEach(page => {
            page.classList.remove('active', 'mp-page-soft-enter');
        });

        const emptyStateEl = document.getElementById('aprender-empty-state');
        const progressWrap = document.querySelector('.progress-indicators');
        const submitBtn = document.getElementById('submitBtn');

        if (totalPages <= 0) {
            if (emptyStateEl) emptyStateEl.style.display = '';
            if (progressWrap) progressWrap.style.display = 'none';
            if (prevBtn) prevBtn.style.display = 'none';
            if (nextBtn) nextBtn.style.display = 'none';
            if (submitBtn) submitBtn.style.display = 'none';
            if (boosterActionsWrap) boosterActionsWrap.style.display = 'none';
            updateProgressIndicators();
            updateNextButtonState();
            requestAnimationFrame(() => {
                mpAprenderShellFadeIn({ context: 'empty' });
                runMpAprenderCardShellHeightSync(false);
                initMpAprenderCardShellObservers();
            });
            return;
        }

        if (emptyStateEl) emptyStateEl.style.display = 'none';
        if (progressWrap) progressWrap.style.display = '';

        // Evita card em branco: resume_page ou índice fora do DOM (só em páginas de exercício).
        // Nunca reescrever currentPage nas páginas de resultado (totalPages+1 / totalPages+2), senão o utilizador não vê o resumo.
        if (totalPages > 0 && currentPage <= totalPages) {
            let pageMatch = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (!pageMatch && window.exerciciosData && Array.isArray(window.exerciciosData.exercicios)) {
                const firstEx = window.exerciciosData.exercicios[0];
                if (firstEx != null && firstEx.page != null) {
                    currentPage = Number(firstEx.page);
                    pageMatch = document.querySelector(`.page[data-page-num="${currentPage}"]`);
                }
            }
            if (!pageMatch) {
                const firstEl = document.querySelector('.page[data-page-num]');
                if (firstEl) {
                    const n = parseInt(firstEl.getAttribute('data-page-num'), 10);
                    if (Number.isFinite(n)) currentPage = n;
                }
            }
        }

        // Mostra a página atual (resultados: priorizar .page-results-* para não colidir com data-page-num igual)
        let skipSoftEnterParidade = false;
        const currentPageElement = resolveActivePageElementForCurrentPage();
        if (currentPageElement) {
            currentPageElement.classList.add('active');
            /* Card já em estado «Corrigir»: não animar a .page inteira — senão o mpPageSoftEnter entra depois e cortava o mp-aprender-feedback-in do balão. */
            skipSoftEnterParidade =
                isModoAprenderParidade() && currentPageElement.dataset.mpAprenderParidadeDone === '1';
            /* 1.ª carga: soft-enter vai no mesmo rAF que o fade do shell (fim do updatePage); depois disso, troca de card como antes. */
            if (mpAprenderShellArrivalFadeDone && !skipSoftEnterParidade) {
                runMpPageContentSoftEnter(currentPageElement);
            }
        }

        // Parar vídeo do card anterior (se trocou de página).
        if (prevActiveVideoPage && prevActiveVideoPage !== currentPageElement) {
            mpStopVideoInPage(prevActiveVideoPage);
        }
        // Se entrou num card de vídeo, restaurar o src (caso tenha sido parado).
        if (currentPageElement && currentPageElement.getAttribute('data-tipo') === 'video') {
            mpRestoreVideoInPage(currentPageElement);
        }

        // Atualiza indicadores de progresso
        updateProgressIndicators();

        // Atualiza botões de navegação
        if (prevBtn) {
            // O botão "voltar" só deve sumir na primeira página.
            // (Mesmo que exista uma página "introducao" no meio da atividade, ainda deve ser possível voltar.)
            if (Number(currentPage) === 1) {
                prevBtn.style.display = 'none';
            } else {
                prevBtn.style.display = 'flex';
                prevBtn.style.opacity = '1';
                prevBtn.style.pointerEvents = 'auto';
            }
        }
        
        // Na última página de exercícios, mostra botão de submeter em vez do next
        const isLastExercisePage = totalPages > 0 && currentPage === totalPages;
        const isResultsPage = totalPages > 0 && currentPage > totalPages;
        
        if (isLastExercisePage) {
            if (nextBtn) {
                nextBtn.style.display = 'none';
            }
            if (submitBtn) {
                submitBtn.style.display = 'flex';
            }
            if (isLearningOnlyLesson && submitBtn) {
                const sl = submitBtn.querySelector('.submit-btn-label');
                if (sl) sl.textContent = 'Concluir';
            }
            updateLastPageSubmitButtonState();

            // Auto-conclusão do modo Aprender em atividades só-de-conteúdo:
            // quando o aluno chega à última página de uma "learning only lesson",
            // dispara o endpoint que grava `aprender_concluido_em`. Idempotente no backend
            // (COALESCE) e na sessão (flag global), pelo que repetidos updatePage não duplicam.
            //
            // Gate de tipo de painel: só alunos. Professor a pré-visualizar uma atividade
            // própria não deve "concluí-la". O backend repete este check (defesa em profundidade),
            // mas evitamos aqui o pedido inútil. `__MP_TIPO_PAINEL` vem do template (aprender/index.html.twig).
            const tipoPainelAtivo = String(window.__MP_TIPO_PAINEL || '').toLowerCase();
            if (isLearningOnlyLesson && tipoPainelAtivo === 'aluno' && !window.__mpAprenderConcluidoDisparado) {
                const routeForConclude = (typeof parseActivityRouteParams === 'function')
                    ? parseActivityRouteParams()
                    : null;
                const discIdConclude = routeForConclude ? parseInt(routeForConclude.disciplinaId, 10) : NaN;
                const ativIdConclude = routeForConclude ? parseInt(routeForConclude.atividadeId, 10) : NaN;
                if (Number.isFinite(discIdConclude) && discIdConclude > 0
                    && Number.isFinite(ativIdConclude) && ativIdConclude > 0) {
                    window.__mpAprenderConcluidoDisparado = true;
                    fetch('/dash/aprender/marcar-aprender-concluido', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            disciplina_id: discIdConclude,
                            atividade_id: ativIdConclude
                        }),
                        credentials: 'same-origin'
                    }).catch(() => {
                        // Silencioso: backend é idempotente, próxima oportunidade reconcilia.
                        window.__mpAprenderConcluidoDisparado = false;
                    });
                }
            }
        } else if (isResultsPage) {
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
            if (boosterActionsWrap) boosterActionsWrap.style.display = 'none';
            
            // Box de Corretas e Incorretas - removido navegação ao clicar
            
            // Adiciona listeners para botões de revisão
            const reviewButtons = document.querySelectorAll('.review-btn, .page-11-review-btn');
            reviewButtons.forEach(btn => {
                if (!btn.hasAttribute('data-review-listener')) {
                    btn.setAttribute('data-review-listener', 'true');
                    btn.addEventListener('click', function(e) {
                        e.preventDefault();
                        e.stopPropagation();

                        const revisaoUrl = typeof buildRevisaoPageUrl === 'function'
                            ? buildRevisaoPageUrl(null, null)
                            : null;
                        if (revisaoUrl) {
                            if (window.mpNavigate) window.mpNavigate(revisaoUrl);
                            else window.location.href = revisaoUrl;
                            return;
                        }

                        const urlPath = window.location.pathname;
                        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
                        if (match) {
                            const disciplinaId = match[1];
                            const atividadeId = match[2];
                            const modoQs = /\/praticar\/\d+\/\d+/.test(urlPath) ? '?ret_modo=praticar' : '';
                            const fallbackUrl = `/dash/aprender/revisao/${disciplinaId}/${atividadeId}${modoQs}`;
                            if (window.mpNavigate) window.mpNavigate(fallbackUrl);
                            else window.location.href = fallbackUrl;
                        } else {
                            if (window.mpNavigate) window.mpNavigate('/dash/aprender/revisao');
                            else window.location.href = '/dash/aprender/revisao';
                        }
                    });
                }
            });
        } else {
            // Atualiza boosters (visíveis só em Praticar; em Aprender o bloco nem existe no DOM).
            updateBoosterButtonsUI();
            if (nextBtn) {
                nextBtn.style.display = 'flex';
            }
            if (submitBtn) {
                submitBtn.style.display = 'none';
            }
            
            // Atualiza o estado do botão "próximo" baseado na resposta
            updateNextButtonState();
        }

        // Inicializa funcionalidades baseado no tipo de exercício da página atual
        const exerciseType = getCurrentPageExerciseType();
        
        if (exerciseType === 'drag_order') {
            setTimeout(initDragAndDrop, 100);
        }

        if (exerciseType === 'map_drag') {
            // Inicializa marcador de mapa - procura por qualquer marcador na página atual
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (pageElement) {
                const mapMarker = pageElement.querySelector('[id^="mapMarker"]');
                if (mapMarker) {
                    // Usa função genérica para qualquer marcador de mapa
                    setTimeout(() => {
                        const mapContainer = pageElement.querySelector('[class*="map-container"]');
                        if (mapContainer && mapMarker) {
                            initMapMarkerGeneric(mapMarker, mapContainer);
                        }
                    }, 100);
                }
            }
        }

        if (exerciseType === 'image_multi_points') {
            setTimeout(() => {
                const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
                if (pageElement) {
                    initImageMultiPoints(pageElement);
                }
            }, 100);
        }

        if (exerciseType === 'column_matching') {
            setTimeout(initPage7Connections, 100);
        }

        if (exerciseType === 'fill_blanks') {
            // Reseta mapeamento de palavras
            page9WordMapping = {};
            // Inicializa sistema de preenchimento
            setTimeout(initPage9WordFill, 100);
        }
        
        if (exerciseType === 'text_input') {
            const pageElement = document.querySelector(`.page[data-page-num="${currentPage}"]`);
            if (pageElement) {
                const page8Inputs = pageElement.querySelectorAll('.page-8-fill-input');
                page8Inputs.forEach(input => {
                    input.addEventListener('input', function() {
                        updateNextButtonState(); // Atualiza estado do botão quando input mudar
                    });
                });
            }
        }

        syncAprenderParidadeLayerVisibility();

        if (isModoAprenderParidade()) {
            const peAfterSync = document.querySelector(`.page[data-page-num="${currentPage}"].active`);
            scheduleLayoutAprenderParidadeFeedback(peAfterSync);
        }

        ensurePracticeTimerStartedIfPastFirstQuestion();

        requestAnimationFrame(() => {
            if (!mpAprenderShellArrivalFadeDone) {
                const shell = document.getElementById('mpAprenderCardShell');
                mpAprenderShellArrivalFadeDone = true;
                if (shell) {
                    shell.classList.add('mp-aprender-shell-fade-in');
                }
                if (currentPageElement && !skipSoftEnterParidade && !mpPageContentPrefersReducedMotion()) {
                    runMpPageContentSoftEnterNow(currentPageElement);
                }
            } else {
                mpAprenderShellFadeIn({ context: 'exercise' });
            }
            runMpAprenderCardShellHeightSync(true);
            initMpAprenderCardShellObservers();
            setTimeout(() => {
                runMpAprenderCardShellHeightSync(false);
            }, 340);
            hydrateProtectedExerciseImages(currentPageElement || document);
        });
    }

    function updateProgressIndicators() {
        const segments = document.querySelectorAll('.progress-segment');
        
        // Ativa o segmento correspondente à página atual (baseado em índice 0)
        const activeSegmentIndex = currentPage - 1;
        
        segments.forEach((segment, index) => {
            if (index === activeSegmentIndex) {
                segment.classList.add('active');
            } else {
                segment.classList.remove('active');
            }
        });
    }
    
    // Função genérica para inicializar marcadores de mapa
    function initMapMarkerGeneric(mapMarker, mapContainer) {
        if (!mapMarker || !mapContainer) return;
        
        let isDragging = false;
        let isClickingMarker = false;
        let dragStartX = 0;
        let dragStartY = 0;
        let markerStartX = 0;
        let markerStartY = 0;
        
        const mapImage = mapContainer.querySelector('img');
        if (!mapImage) return;
        
        // Função para posicionar o marcador em um ponto específico
        function positionMarker(x, y) {
            const containerRect = mapContainer.getBoundingClientRect();
            const imageRect = mapImage.getBoundingClientRect();
            
            const relativeX = x - containerRect.left;
            const relativeY = y - containerRect.top;
            
            const imageLeft = imageRect.left - containerRect.left;
            const imageTop = imageRect.top - containerRect.top;
            const imageRight = imageLeft + imageRect.width;
            const imageBottom = imageTop + imageRect.height;
            
            if (relativeX >= imageLeft && relativeX <= imageRight &&
                relativeY >= imageTop && relativeY <= imageBottom) {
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
                updateNextButtonState();
            }
        }
        
        // Clique no mapa para posicionar o marcador
        function handleMapClick(e) {
            if (isClickingMarker) return;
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
        
        mapContainer.addEventListener('click', handleMapClick);
        mapImage.addEventListener('click', handleMapClick);
        mapImage.addEventListener('touchend', handleMapClick);
        
        // Funcionalidade de arrastar o marcador
        function dragStart(e) {
            isClickingMarker = true;
            isDragging = false;
            const containerRect = mapContainer.getBoundingClientRect();
            
            if (e.type === 'touchstart') {
                dragStartX = e.touches[0].clientX;
                dragStartY = e.touches[0].clientY;
            } else {
                dragStartX = e.clientX;
                dragStartY = e.clientY;
            }
            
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
            
            const deltaX = currentX - dragStartX;
            const deltaY = currentY - dragStartY;
            const dragDistance = Math.sqrt(deltaX * deltaX + deltaY * deltaY);
            
            if (dragDistance > 5) {
                isDragging = true;
            }
            
            if (!isDragging) return;
            e.preventDefault();
            
            const newX = containerRect.left + markerStartX + deltaX;
            const newY = containerRect.top + markerStartY + deltaY;
            positionMarker(newX, newY);
        }
        
        function dragEnd(e) {
            if (isClickingMarker) {
                setTimeout(() => {
                    isClickingMarker = false;
                }, 100);
            }
            isDragging = false;
            updateNextButtonState();
        }
        
        mapMarker.addEventListener('mousedown', dragStart);
        mapMarker.addEventListener('touchstart', dragStart, { passive: false });
        document.addEventListener('mousemove', drag);
        document.addEventListener('mouseup', dragEnd);
        document.addEventListener('touchmove', drag, { passive: false });
        document.addEventListener('touchend', dragEnd);
    }

    // Marcador SVG igual ao do map_drag (reutilizado em image_multi_points)
    function createMapMarkerEl() {
        const div = document.createElement('div');
        div.className = 'page-6-map-marker';
        div.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><defs><style>.cls-1{fill:none}.cls-2{fill:white}</style></defs><polygon class="cls-2" points="20 9 18 9 16 15 14 9 12 9 14.75 16 12 23 14 23 16 17 18 23 20 23 17.25 16 20 9"/><rect class="cls-1" width="32" height="32"/></svg>';
        return div;
    }

    function initImageMultiPoints(pageElement) {
        const mapContainer = pageElement.querySelector('.page-6-map-container');
        const mapImage = pageElement.querySelector('.page-6-map-image');
        const markersContainer = pageElement.querySelector('.page-6-map-markers');
        if (!mapContainer || !mapImage || !markersContainer) return;

        const pageNum = Number(pageElement.getAttribute('data-page-num')) || 1;
        if (mapContainer.dataset.imageMultiInit === '1') return;
        mapContainer.dataset.imageMultiInit = '1';
        let lastTouchAt = 0;

        function addMarkerAt(clientX, clientY) {
            const need = getImageMultiRegionCountForPage(pageNum);
            if (need > 0) {
                const currentCount = markersContainer.querySelectorAll('.page-6-map-marker').length;
                if (currentCount >= need) return;
            }
            const containerRect = mapContainer.getBoundingClientRect();
            const imageRect = mapImage.getBoundingClientRect();
            const cx = clientX - imageRect.left;
            const cy = clientY - imageRect.top;
            const nw = mapImage.naturalWidth;
            const nh = mapImage.naturalHeight;
            if (!nw || !nh) return;
            if (cx < 0 || cx > imageRect.width || cy < 0 || cy > imageRect.height) return;
            const norm = imageMultiCoverToNorm(cx, cy, imageRect.width, imageRect.height, nw, nh);
            if (!norm) return;
            const pos = imageMultiNormToCover(norm.x, norm.y, imageRect.width, imageRect.height, nw, nh);
            if (!pos) return;
            const imgLeft = imageRect.left - containerRect.left;
            const imgTop = imageRect.top - containerRect.top;
            const finalX = imgLeft + pos.x;
            const finalY = imgTop + pos.y;
            const marker = createMapMarkerEl();
            const relX = imageRect.width > 0 ? cx / imageRect.width : 0;
            const relY = imageRect.height > 0 ? cy / imageRect.height : 0;
            marker.setAttribute('data-mp-rel-x', String(relX));
            marker.setAttribute('data-mp-rel-y', String(relY));
            marker.dataset.mpNormX = String(norm.x);
            marker.dataset.mpNormY = String(norm.y);
            marker.style.left = finalX + 'px';
            marker.style.top = finalY + 'px';
            function removeMarker(e) {
                e.stopPropagation();
                e.preventDefault();
                marker.remove();
                updateNextButtonState();
            }
            marker.addEventListener('click', removeMarker);
            marker.addEventListener('touchstart', removeMarker, { passive: false });
            markersContainer.appendChild(marker);
            updateNextButtonState();
        }

        function getClientPointFromEvent(e) {
            if (e && e.changedTouches && e.changedTouches[0]) {
                return { x: e.changedTouches[0].clientX, y: e.changedTouches[0].clientY };
            }
            return { x: e.clientX, y: e.clientY };
        }

        function handleContainerClick(e) {
            if (Date.now() - lastTouchAt < 450) return;
            if (e.target.closest('.page-6-map-marker')) return;
            const p = getClientPointFromEvent(e);
            addMarkerAt(p.x, p.y);
        }

        function handleContainerTouchEnd(e) {
            if (e.target.closest('.page-6-map-marker')) return;
            lastTouchAt = Date.now();
            e.preventDefault();
            e.stopPropagation();
            const p = getClientPointFromEvent(e);
            addMarkerAt(p.x, p.y);
        }

        mapContainer.addEventListener('click', handleContainerClick);
        mapContainer.addEventListener('touchend', handleContainerTouchEnd, { passive: false });
    }

    // Funcionalidade de arrastar marcador do mapa
    function initMapMarker() {
        const mapMarker = document.getElementById('mapMarker');
            const mapContainer = document.querySelector('.page-5-map-container');
        
        if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.page-5-map-image');
            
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
                    updateNextButtonState(); // Atualiza estado do botão após mover marcador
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
                updateNextButtonState(); // Atualiza estado do botão após arrastar marcador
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
            const mapMarker = document.getElementById('mapMarker2');
            const mapContainer = document.querySelector('.page-6-map-container');
            
            if (mapMarker && mapContainer) {
            let isDragging = false;
            let isClickingMarker = false;
            let dragStartX = 0;
            let dragStartY = 0;
            let markerStartX = 0;
            let markerStartY = 0;
            
            const mapImage = document.querySelector('.page-6-map-image');
            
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
                    updateNextButtonState(); // Atualiza estado do botão após mover marcador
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
                updateNextButtonState(); // Atualiza estado do botão após arrastar marcador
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

        resetAprenderParidadeUi();

        document.querySelectorAll('.page-7-answers-multi-grid').forEach(function (g) {
            delete g.dataset.page7Shuffled;
        });
        
        // Remove dados do cache do localStorage ao reiniciar
        const urlPath = window.location.pathname;
        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
        if (match) {
            const disciplinaId = match[1];
            const atividadeId = match[2];
            const cacheKey = `exercise_${disciplinaId}_${atividadeId}`;
            localStorage.removeItem(cacheKey);
        }
        
        // Remove todas as seleções
        document.querySelectorAll('.page-2-answer-btn').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.page-5-answer-btn-vertical').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.page-7-answer-btn-multi').forEach(btn => {
            btn.classList.remove('selected');
        });
        
        // Reseta ordem inicial da página 5 (reordenar)
        page5InitialOrder = [];
        page5CorrectOrder = [];
        document.querySelectorAll('.page[data-page-num]').forEach((p) => {
            delete p.dataset.mpDragOrderInteracted;
        });
        
        // Reseta conexões da página 7
        page7Connections = {};
        page7ShuffledLeftOrder = [];
        page7ShuffledRightOrder = [];
        page7LeftIdToIndex = {};
        page7RightIdToIndex = {};
        const page7Overlay = document.querySelector('.page-7-lines-overlay');
        if (page7Overlay) {
            const svg = page7Overlay.querySelector('svg');
            if (svg) svg.innerHTML = '';
        }
        
        // Remove seleção dos botões verdadeiro/falso (todos os cards)
        document.querySelectorAll('.page-4-true-btn, .page-4-false-btn').forEach(btn => {
            btn.classList.remove('selected');
        });
        document.querySelectorAll('.page-3-answer-btn').forEach(btn => {
            btn.classList.remove('selected');
        });
        
        // Reseta o marcador do mapa 1
        const mapMarker = document.getElementById('mapMarker');
        if (mapMarker) {
            mapMarker.style.left = '';
            mapMarker.style.top = '';
            mapMarker.style.display = 'none';
        }
        
        // Reseta o marcador do mapa 2
        const mapMarker2 = document.getElementById('mapMarker2');
        if (mapMarker2) {
            mapMarker2.style.left = '';
            mapMarker2.style.top = '';
            mapMarker2.style.display = 'none';
        }
        
        // Reseta os inputs de preenchimento
        document.querySelectorAll('.page-8-fill-input').forEach(input => {
            input.value = '';
        });
        
        // Reseta as lacunas da página 9
        page9WordMapping = {};
        const blankSpaces = document.querySelectorAll('.page-9-lacuna');
        blankSpaces.forEach(blank => {
            blank.textContent = '';
            blank.classList.remove('filled');
        });
        document.querySelectorAll('.page-9-word-option-btn').forEach(btn => {
            btn.classList.remove('used');
        });
        
        // Atualiza a página
        updatePage();
    }
    
    // Botão "Tentar novamente" (retry-btn - page-10 e page-11) - delegação para garantir que funcione na página de resultados
    document.addEventListener('click', function(e) {
        const retryBtn = e.target.closest('.retry-btn, .page-11-retry-btn');
        if (!retryBtn) return;
        e.preventDefault();
        e.stopPropagation();
        const urlPath = window.location.pathname;
        const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
        if (match) {
            const disciplinaId = match[1];
            const atividadeId = match[2];
            if (window.mpNavigate) window.mpNavigate(`/dash/praticar/${disciplinaId}/${atividadeId}`);
            else window.location.href = `/dash/praticar/${disciplinaId}/${atividadeId}`;
        } else {
            resetTest();
        }
    });

    // Botão "Finalizar" (page-10 e page-11)
    const finishButtons = document.querySelectorAll('.page-11-finish-btn, .page-10-result-btn.finish-btn');
    finishButtons.forEach(btn => {
        btn.addEventListener('click', async function() {
            if (this.getAttribute('data-finishing') === '1') return;
            this.setAttribute('data-finishing', '1');
            try {
                if (latestPersistPromise) {
                    await Promise.race([
                        latestPersistPromise,
                        new Promise(resolve => setTimeout(resolve, 2500))
                    ]);
                }
            } catch (_) {
                // Ignora erro de persistência para não bloquear navegação do utilizador
            }
            // Extrai disciplinaId e atividadeId da URL
            const urlPath = window.location.pathname;
            const match = urlPath.match(/\/(?:aprender|praticar)\/(\d+)\/(\d+)/);
            if (match) {
                const disciplinaId = match[1];
                const atividadeId = match[2];
                if (window.mpNavigate) window.mpNavigate(`/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`);
                else window.location.href = `/dash/atividades/detalhes/${disciplinaId}/${atividadeId}`;
            } else {
                window.history.back();
            }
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
        document.querySelectorAll('.page').forEach(page => {
            page.classList.remove('active', 'mp-page-soft-enter');
        });
        document.querySelectorAll('.review-page').forEach(page => {
            page.classList.remove('active', 'mp-page-soft-enter');
        });
        
        // Mostra a página de revisão atual
        const currentReviewPageElement = document.querySelector(`.review-${currentReviewPage}`);
        if (currentReviewPageElement) {
            currentReviewPageElement.classList.add('active');
            if (currentReviewPage > 1) {
                runMpPageContentSoftEnter(currentReviewPageElement);
            }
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

        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                mpAprenderShellFadeIn({ context: 'review' });
                runMpAprenderCardShellHeightSync(true);
                initMpAprenderCardShellObservers();
                setTimeout(() => {
                    runMpAprenderCardShellHeightSync(false);
                }, 280);
            });
        });
    }
    
    // Função para drag and drop na página de revisão 3
    function initReviewDragAndDrop() {
        const answersContainer = document.querySelector('.review-3-answers-vertical');
        if (!answersContainer) return;
        
        const items = Array.from(answersContainer.querySelectorAll('.review-3-answer-btn-vertical'));
        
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
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.review-3-answer-btn-vertical'));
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
                    
                    const allItems = Array.from(answersContainer.querySelectorAll('.review-3-answer-btn-vertical'));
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
        const mapContainer = document.querySelector('.review-4-map-container');
        const mapImage = document.querySelector('.review-4-map-image');
        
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
        const wordOptionButtons = document.querySelectorAll('.review-7-word-option-btn');
        const blankSpaces = document.querySelectorAll('.review-7-blank-space');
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
    
    // Inicializa a página (que por sua vez inicializa os componentes necessários dinamicamente)
    if (window.MpAprenderInspector && typeof window.__mpAprenderCollectAnswers === 'function') {
        window.MpAprenderInspector.syncAnswersFromCollector(window.__mpAprenderCollectAnswers, 'apos_init_dom');
    }
    updatePage();

});

