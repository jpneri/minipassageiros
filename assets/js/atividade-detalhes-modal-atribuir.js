/**
 * Modal «Atribuir atividade a alunos» na página /dash/atividades/detalhes (professor).
 * Reutiliza classes prof-modal-atribuir (professores-aluno-perfil.css).
 */
(function () {
  'use strict';

  function token() {
    var ini = window.__mpDetalhesAtribuir && window.__mpDetalhesAtribuir.apiTokenInitial;
    if (ini) return String(ini);
    return (
      localStorage.getItem('mini_passageiros_api_key') ||
      localStorage.getItem('token') ||
      sessionStorage.getItem('mini_passageiros_api_key') ||
      sessionStorage.getItem('token') ||
      ''
    );
  }

  function atividadeIdFromDom() {
    var el = document.getElementById('modalAtribuirAtividadeDetalhes');
    if (!el) return 0;
    var d = el.getAttribute('data-atividade-id');
    var n = parseInt(String(d || '0'), 10);
    return n > 0 ? n : 0;
  }

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function escolaLabel(row) {
    var s = (row && row.escola_nome ? String(row.escola_nome) : '').trim();
    return s || '—';
  }

  function anoLabel(row) {
    var s = (row && row.ano_letivo_texto != null ? String(row.ano_letivo_texto) : '').trim();
    return s || '—';
  }

  function disciplinaNomes(row) {
    var d = row && row.disciplinas;
    if (!Array.isArray(d)) return [];
    return d.map(function (x) {
      return x && x.nome ? String(x.nome).trim() : '';
    }).filter(Boolean);
  }

  function rowMatchesDisciplina(row, filtro) {
    if (!filtro) return true;
    return disciplinaNomes(row).indexOf(filtro) !== -1;
  }

  /** Resposta: { data: { alunos: [...] } } ou legado { data: [...] }. */
  function alunosArrayFromVinculosBody(body) {
    var data = body && body.data != null ? body.data : null;
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.alunos)) return data.alunos;
    return [];
  }

  function syncTituloAtividade() {
    var span = document.getElementById('atrib-detalhes-titulo-atividade');
    if (!span) return;
    var h = document.querySelector('.atividade-main-title');
    if (h && h.textContent && h.textContent.trim()) {
      span.textContent = h.textContent.trim();
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('modalAtribuirAtividadeDetalhes');
    if (!modalEl) return;

    var listEl = document.getElementById('atrib-detalhes-list');
    var buscaEl = document.getElementById('atrib-detalhes-busca');
    var countEl = document.getElementById('atrib-detalhes-count');
    var confirmEl = document.getElementById('atrib-detalhes-confirmar');
    var feedbackEl = document.getElementById('atrib-detalhes-feedback');
    var ddDiscBtn = document.getElementById('atrib-detalhes-dd-disciplina-btn');
    var ddAnoBtn = document.getElementById('atrib-detalhes-dd-ano-btn');
    var ddEscBtn = document.getElementById('atrib-detalhes-dd-escola-btn');
    var ddDiscMenu = document.getElementById('atrib-detalhes-dd-disciplina-menu');
    var ddAnoMenu = document.getElementById('atrib-detalhes-dd-ano-menu');
    var ddEscMenu = document.getElementById('atrib-detalhes-dd-escola-menu');

    var alunosRaw = null;
    var selectedIds = new Set();
    /** aluno_id → id em atividades_atribuidas (para DELETE). */
    var atribIdPorAluno = {};
    var atribuidaAlunoIds = new Set();
    /** Alunos já atribuídos que o utilizador desmarcou (desatribuir ao confirmar). */
    var alunosParaDesatribuir = new Set();
    var filtroDisc = '';
    var filtroAno = '';
    var filtroEscola = '';

    function setFeedback(type, msg) {
      if (!feedbackEl) return;
      feedbackEl.classList.remove('d-none', 'alert-success', 'alert-danger', 'alert-warning');
      feedbackEl.classList.add(
        type === 'success' ? 'alert-success' : type === 'warning' ? 'alert-warning' : 'alert-danger'
      );
      feedbackEl.textContent = msg;
    }

    function clearFeedback() {
      if (!feedbackEl) return;
      feedbackEl.classList.add('d-none');
      feedbackEl.textContent = '';
    }

    function pendingChangesCount() {
      return selectedIds.size + alunosParaDesatribuir.size;
    }

    function updateSelectedCount() {
      var n = pendingChangesCount();
      if (countEl) countEl.textContent = String(n);
      if (confirmEl) confirmEl.disabled = n === 0;
    }

    function uniqPush(map, key, label) {
      var k = String(key || '').trim();
      if (!k) return;
      if (!map[k]) map[k] = label;
    }

    function setDdLabel(btn, placeholder, val) {
      if (!btn) return;
      var span = btn.querySelector('.prof-modal-atribuir__dd-label');
      if (!span) return;
      span.textContent = val ? String(val) : placeholder;
      btn.classList.toggle('prof-modal-atribuir__dd-btn--active', !!val);
    }

    function fillDdMenu(menuEl, placeholder, values) {
      if (!menuEl) return;
      var keys = Object.keys(values || {}).sort(function (a, b) {
        return a.localeCompare(b, 'pt');
      });
      var html =
        '<li><button class="dropdown-item" type="button" data-value="">' + esc(placeholder) + '</button></li>';
      keys.forEach(function (k) {
        html +=
          '<li><button class="dropdown-item" type="button" data-value="' +
          esc(k) +
          '">' +
          esc(values[k]) +
          '</button></li>';
      });
      menuEl.innerHTML = html;
    }

    function buildFiltersFromRows() {
      var discs = {};
      var anos = {};
      var escolas = {};
      var base = Array.isArray(alunosRaw) ? alunosRaw : [];
      base.forEach(function (row) {
        disciplinaNomes(row).forEach(function (n) {
          uniqPush(discs, n, n);
        });
        var an = anoLabel(row);
        if (an !== '—') uniqPush(anos, an, an);
        var es = escolaLabel(row);
        uniqPush(escolas, es, es);
      });
      fillDdMenu(ddDiscMenu, 'Disciplina', discs);
      fillDdMenu(ddAnoMenu, 'Ano', anos);
      fillDdMenu(ddEscMenu, 'Escola', escolas);
      setDdLabel(ddDiscBtn, 'Disciplina', filtroDisc);
      setDdLabel(ddAnoBtn, 'Ano', filtroAno);
      setDdLabel(ddEscBtn, 'Escola', filtroEscola);
    }

    function renderAlunosList() {
      if (!listEl) return;
      clearFeedback();
      var aid = atividadeIdFromDom();
      if (!aid) {
        listEl.innerHTML =
          '<div class="prof-modal-atribuir__empty"><div class="prof-modal-atribuir__empty-title">Atividade inválida</div>' +
          '<div class="prof-modal-atribuir__empty-sub">Não foi possível identificar a atividade.</div></div>';
        return;
      }

      var base = Array.isArray(alunosRaw) ? alunosRaw : [];
      var q = buscaEl ? String(buscaEl.value || '').trim().toLowerCase() : '';

      var rows = base.filter(function (row) {
        var alunoId = row && row.aluno_id != null ? String(row.aluno_id) : '';
        if (!alunoId) return false;
        if (!rowMatchesDisciplina(row, filtroDisc)) return false;
        if (filtroAno && anoLabel(row) !== filtroAno) return false;
        if (filtroEscola && escolaLabel(row) !== filtroEscola) return false;
        var nome = (row.nome_completo || '').toLowerCase();
        var esc = escolaLabel(row).toLowerCase();
        var an = anoLabel(row).toLowerCase();
        if (q && nome.indexOf(q) === -1 && esc.indexOf(q) === -1 && an.indexOf(q) === -1) return false;
        return true;
      });

      rows.sort(function (a, b) {
        var ida = a && a.aluno_id != null ? String(a.aluno_id) : '';
        var idb = b && b.aluno_id != null ? String(b.aluno_id) : '';
        var jaA = atribuidaAlunoIds.has(ida);
        var jaB = atribuidaAlunoIds.has(idb);
        if (jaA !== jaB) return jaA ? 1 : -1;
        return String(a.nome_completo || '').localeCompare(String(b.nome_completo || ''), 'pt');
      });

      if (rows.length === 0) {
        listEl.innerHTML =
          '<div class="prof-modal-atribuir__empty">' +
          '<div class="prof-modal-atribuir__empty-icon" aria-hidden="true"><i class="fas fa-user-friends"></i></div>' +
          '<div class="prof-modal-atribuir__empty-title">Nenhum aluno encontrado</div>' +
          '<div class="prof-modal-atribuir__empty-sub">Ajusta a pesquisa ou os filtros, ou vincula alunos em Meus Alunos.</div>' +
          '</div>';
        return;
      }

      listEl.innerHTML = rows.slice(0, 100).map(function (row) {
        var id = row && row.aluno_id != null ? String(row.aluno_id) : '';
        var nome = row.nome_completo || 'Aluno';
        var jaAtrib = atribuidaAlunoIds.has(id);
        var vaiRemover = jaAtrib && alunosParaDesatribuir.has(id);
        var meta = esc(anoLabel(row)) + ' • ' + esc(escolaLabel(row));
        var pill = '';
        if (jaAtrib) {
          pill = vaiRemover
            ? ' <span class="prof-modal-atribuir__pill prof-modal-atribuir__pill--warn">Será desatribuído</span>'
            : ' <span class="prof-modal-atribuir__pill">Já atribuído</span>';
        }
        var checked = jaAtrib ? !vaiRemover : selectedIds.has(id);
        var checkedAttr = checked ? ' checked' : '';
        var atrId = jaAtrib && atribIdPorAluno[id] ? String(atribIdPorAluno[id]) : '';
        return (
          '<label class="prof-modal-atribuir__item' +
          (jaAtrib ? ' prof-modal-atribuir__item--atribuido' : '') +
          (vaiRemover ? ' prof-modal-atribuir__item--remover' : '') +
          '" role="listitem">' +
          '<input class="form-check-input prof-modal-atribuir__check" type="checkbox" data-aluno-id="' +
          esc(id) +
          '" data-ja-atribuido="' +
          (jaAtrib ? '1' : '0') +
          '"' +
          (atrId ? ' data-atribuicao-id="' + esc(atrId) + '"' : '') +
          checkedAttr +
          ' />' +
          '<div><div class="prof-modal-atribuir__item-title">' +
          esc(nome) +
          '</div>' +
          '<div class="prof-modal-atribuir__item-meta">' +
          meta +
          pill +
          '</div></div></label>'
        );
      }).join('');
    }

    function loadVinculos() {
      if (!listEl) return Promise.resolve();
      listEl.innerHTML = '<div class="p-3 text-muted small">A carregar alunos…</div>';
      var t = token();
      if (!t) {
        alunosRaw = [];
        buildFiltersFromRows();
        renderAlunosList();
        setFeedback('error', 'Sessão expirada ou sem token. Inicia sessão novamente.');
        return Promise.resolve();
      }
      return fetch(window.location.origin + '/api/v1/vinculos/alunos', {
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + t },
      })
        .then(function (res) {
          if (!res.ok) throw new Error('fetch');
          return res.json();
        })
        .then(function (body) {
          alunosRaw = alunosArrayFromVinculosBody(body);
        })
        .catch(function () {
          alunosRaw = [];
        });
    }

    function loadAtribuidas() {
      atribuidaAlunoIds = new Set();
      atribIdPorAluno = {};
      var aid = atividadeIdFromDom();
      if (!aid) return Promise.resolve();
      var t = token();
      if (!t) return Promise.resolve();
      return fetch(
        window.location.origin + '/api/v1/atribuicoes/enviadas?limit=500&page=1',
        {
          headers: { Accept: 'application/json', Authorization: 'Bearer ' + t },
        }
      )
        .then(function (res) {
          if (!res.ok) throw new Error('fetch');
          return res.json();
        })
        .then(function (body) {
          var data = body && body.data ? body.data : null;
          var list = data && Array.isArray(data.atribuicoes) ? data.atribuicoes : [];
          list.forEach(function (x) {
            var a = x && x.atividade_id != null ? parseInt(String(x.atividade_id), 10) : 0;
            var aluno = x && x.aluno_id != null ? String(x.aluno_id) : '';
            var rowId = x && x.id != null ? parseInt(String(x.id), 10) : 0;
            var gid = x && x.grupo_id != null ? parseInt(String(x.grupo_id), 10) : 0;
            if (a !== aid || !aluno || rowId <= 0) return;
            if (gid > 0) return;
            atribuidaAlunoIds.add(aluno);
            atribIdPorAluno[aluno] = rowId;
          });
        })
        .catch(function () {
          atribuidaAlunoIds = new Set();
          atribIdPorAluno = {};
        });
    }

    function ensureLoaded() {
      selectedIds = new Set();
      alunosParaDesatribuir = new Set();
      updateSelectedCount();
      clearFeedback();
      return loadVinculos()
        .then(function () {
          return loadAtribuidas();
        })
        .then(function () {
          buildFiltersFromRows();
          renderAlunosList();
        });
    }

    function bindDd(menuEl, kind) {
      if (!menuEl) return;
      menuEl.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('button.dropdown-item[data-value]') : null;
        if (!btn) return;
        var v = btn.getAttribute('data-value') || '';
        if (kind === 'disc') filtroDisc = v;
        if (kind === 'ano') filtroAno = v;
        if (kind === 'esc') filtroEscola = v;
        setDdLabel(ddDiscBtn, 'Disciplina', filtroDisc);
        setDdLabel(ddAnoBtn, 'Ano', filtroAno);
        setDdLabel(ddEscBtn, 'Escola', filtroEscola);
        renderAlunosList();
      });
    }

    bindDd(ddDiscMenu, 'disc');
    bindDd(ddAnoMenu, 'ano');
    bindDd(ddEscMenu, 'esc');

    if (buscaEl) {
      buscaEl.addEventListener('input', function () {
        renderAlunosList();
      });
    }

    if (listEl) {
      listEl.addEventListener('change', function (e) {
        var cb = e.target && e.target.closest ? e.target.closest('input[type="checkbox"][data-aluno-id]') : null;
        if (!cb) return;
        var id = cb.getAttribute('data-aluno-id');
        if (!id) return;
        var ja = cb.getAttribute('data-ja-atribuido') === '1';
        if (ja) {
          if (!cb.checked) alunosParaDesatribuir.add(String(id));
          else alunosParaDesatribuir.delete(String(id));
        } else {
          if (cb.checked) selectedIds.add(String(id));
          else selectedIds.delete(String(id));
        }
        updateSelectedCount();
      });
    }

    function listPlaceholderHtml() {
      return '<div class="p-3 text-muted small prof-modal-atribuir__list-initial" aria-hidden="true">A carregar alunos…</div>';
    }

    modalEl.addEventListener('hidden.bs.modal', function () {
      if (listEl) listEl.innerHTML = listPlaceholderHtml();
    });

    modalEl.addEventListener('show.bs.modal', function () {
      syncTituloAtividade();
      if (buscaEl) buscaEl.value = '';
      filtroDisc = '';
      filtroAno = '';
      filtroEscola = '';
      ensureLoaded().then(function () {
        if (buscaEl) buscaEl.focus();
      });
    });

    if (confirmEl) {
      confirmEl.addEventListener('click', function () {
        clearFeedback();
        if (pendingChangesCount() === 0) return;
        var aid = atividadeIdFromDom();
        if (!aid) {
          setFeedback('error', 'Atividade inválida.');
          return;
        }
        var t = token();
        if (!t) {
          setFeedback('error', 'Sem sessão. Inicia sessão novamente.');
          return;
        }
        confirmEl.disabled = true;
        var confirmHtml =
          'Confirmar <i class="fas fa-arrow-right ms-1" aria-hidden="true"></i>';
        confirmEl.textContent = 'A guardar…';

        var novos = Array.from(selectedIds).filter(function (id) {
          return id && !atribuidaAlunoIds.has(String(id));
        });
        var removeAtrIds = Array.from(alunosParaDesatribuir)
          .map(function (alunoId) {
            return atribIdPorAluno[alunoId] || 0;
          })
          .filter(function (x) {
            return x > 0;
          });

        if (alunosParaDesatribuir.size > 0 && removeAtrIds.length === 0) {
          confirmEl.disabled = false;
          confirmEl.innerHTML = confirmHtml;
          setFeedback('error', 'Não foi possível identificar a atribuição para desatribuir. Fecha o modal e abre de novo.');
          return;
        }

        if (novos.length === 0 && removeAtrIds.length === 0) {
          confirmEl.disabled = false;
          confirmEl.innerHTML = confirmHtml;
          setFeedback('warning', 'Nada a guardar.');
          return;
        }

        var okPost = 0;
        var failPost = 0;
        var okDel = 0;
        var failDel = 0;

        function deleteOne(atribId) {
          return fetch(window.location.origin + '/api/v1/atribuicoes/' + encodeURIComponent(String(atribId)), {
            method: 'DELETE',
            headers: {
              Accept: 'application/json',
              Authorization: 'Bearer ' + t,
            },
          })
            .then(function (res) {
              if (!res.ok) throw new Error('fail');
              okDel++;
            })
            .catch(function () {
              failDel++;
            });
        }

        function postOne(alunoId) {
          return fetch(window.location.origin + '/api/v1/atribuicoes', {
            method: 'POST',
            headers: {
              Accept: 'application/json',
              'Content-Type': 'application/json',
              Authorization: 'Bearer ' + t,
            },
            body: JSON.stringify({ atividade_id: aid, aluno_id: parseInt(alunoId, 10) }),
          })
            .then(function (res) {
              if (!res.ok) throw new Error('fail');
              okPost++;
            })
            .catch(function () {
              failPost++;
            });
        }

        var chain = Promise.resolve();
        removeAtrIds.forEach(function (atid) {
          chain = chain.then(function () {
            return deleteOne(atid);
          });
        });
        novos.forEach(function (id) {
          chain = chain.then(function () {
            return postOne(id);
          });
        });

        chain.then(function () {
          confirmEl.disabled = false;
          confirmEl.innerHTML = confirmHtml;
          selectedIds = new Set();
          alunosParaDesatribuir = new Set();
          updateSelectedCount();
          var anyFail = failDel > 0 || failPost > 0;
          return loadAtribuidas().then(function () {
            renderAlunosList();
            if (!anyFail && (removeAtrIds.length > 0 || novos.length > 0)) {
              var parts = [];
              if (okDel > 0) {
                parts.push(okDel === 1 ? '1 desatribuição' : okDel + ' desatribuições');
              }
              if (okPost > 0) {
                parts.push(okPost === 1 ? '1 nova atribuição' : okPost + ' novas atribuições');
              }
              setFeedback('success', parts.join('; ') + '.');
              return;
            }
            if (anyFail && (okDel > 0 || okPost > 0)) {
              setFeedback(
                'warning',
                'Algumas alterações falharam (desatribuir: ' +
                  failDel +
                  ', atribuir: ' +
                  failPost +
                  '). Recarrega e tenta de novo se necessário.'
              );
              return;
            }
            setFeedback('error', 'Não foi possível concluir as alterações. Verifica permissões ou estado da atribuição.');
          });
        }).catch(function () {
          confirmEl.disabled = false;
          confirmEl.innerHTML = confirmHtml;
          setFeedback('error', 'Erro ao guardar. Tenta novamente.');
        });
      });
    }

    updateSelectedCount();
  });
})();
