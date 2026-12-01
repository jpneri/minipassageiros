/**
 * Aba «Respostas» em /dash/atividades/detalhes — só renderizada para o dono da atividade.
 * Visual alinhado a /dash/minhas-atividades (prof-meus-alunos-card + paginação).
 * Dados: GET /api/v1/professores/atividades/:id/respostas-meus-alunos
 */
(function () {
    'use strict';

    function getToken() {
        var t = (window.__mpDetalhesAtribuir && window.__mpDetalhesAtribuir.apiTokenInitial) || '';
        if (t) return t;
        try {
            return localStorage.getItem('mini_passageiros_api_key') || localStorage.getItem('token') || '';
        } catch (e) {
            return '';
        }
    }

    function escHtml(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var cfg = window.__mpDetalhesRespostasAtividade;
        var tabPanel = document.getElementById('tab-respostas');
        if (!cfg || !tabPanel || !cfg.atividadeId) return;

        var card = document.getElementById('atvRespostasCard');
        var tbody = document.getElementById('atvRespostasTbody');
        var loading = document.getElementById('atvRespostasLoading');
        var erro = document.getElementById('atvRespostasErro');
        var busca = document.getElementById('atvRespostasBusca');
        var btnOrd = document.getElementById('atvRespostasBtnOrdenar');
        var btnFiltrar = document.getElementById('atvRespostasBtnFiltrar');
        var pager = document.getElementById('atvRespostasPager');
        var btnPrev = document.getElementById('atvRespostasPrev');
        var btnNext = document.getElementById('atvRespostasNext');
        var pageNums = document.getElementById('atvRespostasPageNums');
        if (!card || !tbody || !loading || !erro || !pager || !pageNums || !btnPrev || !btnNext) return;

        var allRows = [];
        var filtered = [];
        var page = 1;
        var pageSize = 8;
        var loaded = false;
        var loadingReq = false;
        /** @type {'dataDesc'|'dataAsc'|'nomeAsc'} */
        var sortMode = 'dataDesc';

        var tabsWrap = document.querySelector('.atividade-tabs-wrapper');
        if (!tabsWrap) return;

        function setLoading(on) {
            if (!loading) return;
            if (on) {
                loading.style.display = 'block';
                loading.classList.remove('atv-respostas-skel-outer--exiting');
            } else {
                loading.style.display = 'none';
            }
            loading.setAttribute('aria-busy', on ? 'true' : 'false');
        }

        function prefersReducedMotion() {
            try {
                return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            } catch (e) {
                return false;
            }
        }

        function showErro(msg) {
            erro.textContent = msg || 'Não foi possível carregar as respostas.';
            erro.style.display = 'flex';
        }

        function hideErro() {
            erro.textContent = '';
            erro.style.display = 'none';
        }

        /** Mesmo padrão visual que /dash/percursos-aprendizagem: ícone fa-arrow-down-a-z + classe is-sort-desc (rotação 180°). */
        function updateSortButtonUI() {
            if (!btnOrd) return;
            btnOrd.classList.toggle('is-sort-desc', sortMode === 'dataDesc');
            if (sortMode === 'dataDesc') {
                btnOrd.title = 'Ordenar: data (mais recente primeiro)';
            } else if (sortMode === 'dataAsc') {
                btnOrd.title = 'Ordenar: data (mais antiga primeiro)';
            } else {
                btnOrd.title = 'Ordenar: nome (A–Z)';
            }
        }

        function applyFilter() {
            var q = busca && busca.value ? busca.value.trim().toLowerCase() : '';
            if (!q) {
                filtered = allRows.slice();
            } else {
                filtered = allRows.filter(function (r) {
                    var n = (r.nome || '').toLowerCase();
                    var e = (r.escola || '').toLowerCase();
                    return n.indexOf(q) !== -1 || e.indexOf(q) !== -1;
                });
            }
            applySort();
            page = 1;
            renderPage();
        }

        function applySort() {
            filtered.sort(function (a, b) {
                if (sortMode === 'nomeAsc') {
                    return (a.nome || '').localeCompare(b.nome || '', 'pt', { sensitivity: 'base' });
                }
                var ta = a.dataEnvioRaw || '';
                var tb = b.dataEnvioRaw || '';
                if (ta === tb) return (a.nome || '').localeCompare(b.nome || '', 'pt', { sensitivity: 'base' });
                if (sortMode === 'dataAsc') return ta < tb ? -1 : 1;
                return ta > tb ? -1 : 1;
            });
        }

        function cycleSort() {
            if (sortMode === 'dataDesc') sortMode = 'dataAsc';
            else if (sortMode === 'dataAsc') sortMode = 'nomeAsc';
            else sortMode = 'dataDesc';
            updateSortButtonUI();
            applyFilter();
        }

        function renderPagination(totalPages) {
            totalPages = Math.max(1, totalPages);
            pageNums.innerHTML = '';
            pager.hidden = false;
            for (var i = 1; i <= totalPages; i++) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'pagination-btn pagination-number' + (i === page ? ' active' : '');
                b.textContent = String(i);
                b.addEventListener(
                    'click',
                    (function (pi) {
                        return function () {
                            page = pi;
                            renderPage();
                        };
                    })(i)
                );
                pageNums.appendChild(b);
            }
            btnPrev.disabled = page <= 1;
            btnNext.disabled = page >= totalPages;
        }

        function renderPage() {
            var total = filtered.length;
            var totalPages = Math.max(1, Math.ceil(total / pageSize));
            if (page > totalPages) page = totalPages;
            var start = (page - 1) * pageSize;
            var slice = filtered.slice(start, start + pageSize);

            if (total === 0) {
                tbody.innerHTML =
                    '<tr class="respostas-table-empty"><td colspan="5" class="respostas-table-empty-cell">' +
                    '<div class="atividades-empty-state atividades-empty-state--center atividades-empty-state--in-detail" role="status">' +
                    '<h3 class="atividades-empty-state__title">Sem respostas</h3>' +
                    '<p class="atividades-empty-state__desc">Ainda não há envios desta atividade por alunos com vínculo ou atribuição sua.</p></div></td></tr>';
                renderPagination(1);
                return;
            }

            tbody.innerHTML = slice
                .map(function (r) {
                    var nota = r.nota != null ? String(r.nota) : '—';
                    var badgeClass = nota !== '—' ? 'nota-badge nota-matematica' : 'nota-badge';
                    return (
                        '<tr>' +
                        '<td>' + escHtml(r.nome) + '</td>' +
                        '<td>' + escHtml(r.escola) + '</td>' +
                        '<td>' + escHtml(r.ano) + '</td>' +
                        '<td>' + escHtml(r.data) + '</td>' +
                        '<td><span class="' + badgeClass + '">' + escHtml(nota) + '</span></td>' +
                        '</tr>'
                    );
                })
                .join('');

            renderPagination(totalPages);
        }

        function load() {
            if (loaded || loadingReq) return;
            var tok = getToken();
            if (!tok) {
                showErro('Sessão inválida. Inicie sessão novamente.');
                return;
            }
            loadingReq = true;
            hideErro();
            card.hidden = true;
            pager.hidden = true;
            card.classList.remove('atv-respostas-card--in');
            pager.classList.remove('atv-respostas-pager--in');
            setLoading(true);

            var loadStartedAt = Date.now();
            /** Mínimo curto só para evitar flash se a API responder instantaneamente. */
            var minSkelMs = prefersReducedMotion() ? 0 : 90;
            var url =
                window.location.origin +
                '/api/v1/professores/atividades/' +
                encodeURIComponent(String(cfg.atividadeId)) +
                '/respostas-meus-alunos';
            if (cfg.disciplinaId > 0) {
                url += '?disciplina_id=' + encodeURIComponent(String(cfg.disciplinaId));
            }

            function finishWithError() {
                loadingReq = false;
                setLoading(false);
                loading.classList.remove('atv-respostas-skel-outer--exiting');
            }

            function revealContent() {
                var reduced = prefersReducedMotion();

                function showCardAndPager() {
                    setLoading(false);
                    loading.classList.remove('atv-respostas-skel-outer--exiting');
                    card.hidden = false;
                    pager.hidden = false;
                    requestAnimationFrame(function () {
                        requestAnimationFrame(function () {
                            card.classList.add('atv-respostas-card--in');
                            pager.classList.add('atv-respostas-pager--in');
                            loadingReq = false;
                        });
                    });
                }

                function fadeSkeletonThenShow() {
                    if (reduced) {
                        showCardAndPager();
                        return;
                    }
                    loading.classList.add('atv-respostas-skel-outer--exiting');
                    var fallbackId = setTimeout(function () {
                        loading.removeEventListener('transitionend', onTe);
                        showCardAndPager();
                    }, 320);

                    function onTe(ev) {
                        if (ev.target !== loading || ev.propertyName !== 'opacity') return;
                        clearTimeout(fallbackId);
                        loading.removeEventListener('transitionend', onTe);
                        showCardAndPager();
                    }
                    loading.addEventListener('transitionend', onTe);
                }

                var elapsed = Date.now() - loadStartedAt;
                var wait = Math.max(0, minSkelMs - elapsed);
                setTimeout(fadeSkeletonThenShow, wait);
            }

            fetch(url, {
                headers: { Authorization: 'Bearer ' + tok, Accept: 'application/json' },
            })
                .then(function (res) {
                    return res.json().then(function (body) {
                        return { res: res, body: body };
                    });
                })
                .then(function (o) {
                    if (o.res.status === 403) {
                        showErro('Não tem permissão para ver estas respostas.');
                        finishWithError();
                        return;
                    }
                    if (!o.res.ok || !o.body || o.body.success !== true) {
                        var m =
                            (o.body && o.body.error && o.body.error.message) ||
                            (o.body && o.body.message) ||
                            'Erro ao carregar.';
                        showErro(m);
                        finishWithError();
                        return;
                    }
                    var data = o.body.data || {};
                    allRows = Array.isArray(data.respostas) ? data.respostas : [];
                    loaded = true;
                    updateSortButtonUI();
                    applyFilter();
                    pager.hidden = true;
                    revealContent();
                })
                .catch(function () {
                    showErro('Erro de rede. Tente novamente.');
                    finishWithError();
                });
        }

        tabsWrap.addEventListener('click', function (ev) {
            var t = ev.target && ev.target.closest ? ev.target.closest('[data-tab="respostas"]') : null;
            if (!t || t.hasAttribute('hidden')) return;
            load();
        });

        if (busca) {
            busca.addEventListener('input', function () {
                if (!loaded) return;
                applyFilter();
            });
        }
        if (btnOrd) {
            btnOrd.addEventListener('click', function () {
                if (!loaded) return;
                cycleSort();
            });
        }
        if (btnFiltrar && busca) {
            btnFiltrar.addEventListener('click', function () {
                busca.focus();
                try {
                    busca.select();
                } catch (e) {}
            });
        }
        btnPrev.addEventListener('click', function () {
            if (page > 1) {
                page--;
                renderPage();
            }
        });
        btnNext.addEventListener('click', function () {
            var totalPages = Math.max(1, Math.ceil(filtered.length / pageSize));
            if (page < totalPages) {
                page++;
                renderPage();
            }
        });

        updateSortButtonUI();
    });
})();
