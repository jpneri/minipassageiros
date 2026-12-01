/**
 * URLs do assistente: em modo edição (`data-editar-atividade-id`) usa `/dash/criacao-atividade/editar/{id}/…`.
 */
(function () {
  window.mpCaIsEditarAtividade = function () {
    try {
      var id =
        document.body && document.body.dataset && document.body.dataset.editarAtividadeId
          ? String(document.body.dataset.editarAtividadeId).trim()
          : "";
      return !!(id && /^\d+$/.test(id));
    } catch (_) {
      return false;
    }
  };

  window.mpCaPublishButtonLabel = function () {
    return window.mpCaIsEditarAtividade() ? "Publicar alterações" : "Publicar";
  };

  /**
   * Após publicar em modo edição: mostra faixa de sucesso (igual à revisão) e não redireciona.
   * @returns {boolean} true se tratou (edição)
   */
  window.mpCaOnPublishSuccess = function (scopeEl, anchorEl, message) {
    if (!window.mpCaIsEditarAtividade()) return false;
    var iv = window.mpCaInlineValidation;
    var msg = String(message || "Alterações publicadas com sucesso.").trim();
    if (iv && typeof iv.showFieldNotice === "function" && scopeEl && anchorEl) {
      iv.clear(scopeEl);
      iv.showFieldNotice(scopeEl, {
        insertBefore: anchorEl,
        message: msg,
        tone: "success",
      });
      return true;
    }
    if (typeof window.caAlert === "function") {
      void window.caAlert(msg);
      return true;
    }
    return false;
  };

  window.mpCaWizardUrl = function (suffix) {
    var s = String(suffix || "").replace(/^\/+/, "");
    var id =
      document.body && document.body.dataset && document.body.dataset.editarAtividadeId
        ? String(document.body.dataset.editarAtividadeId).trim()
        : "";
    if (id && /^\d+$/.test(id)) {
      return "/dash/criacao-atividade/editar/" + encodeURIComponent(id) + "/" + s;
    }
    return "/dash/criacao-atividade/" + s;
  };

  /**
   * Após «Salvar» ou «Cancelar» em modo edição: volta aos detalhes (/dash/atividades/detalhes/{disc}/{id}).
   * Usa sessionStorage quando já hidratado; senão data-editar-atividade-id e data-editar-disciplina-id no body.
   */
  window.mpCaGoToDetalhesAtividadeAfterSave = function () {
    var aid = 0;
    try {
      if (typeof window.mpCaGetRascunhoAtividadeId === "function") {
        var x = window.mpCaGetRascunhoAtividadeId();
        aid = parseInt(String(x != null ? x : 0), 10);
      }
    } catch (_) {}
    if (!aid || aid <= 0) {
      try {
        var bodyId =
          document.body && document.body.dataset && document.body.dataset.editarAtividadeId
            ? String(document.body.dataset.editarAtividadeId).trim()
            : "";
        if (bodyId && /^\d+$/.test(bodyId)) {
          aid = parseInt(bodyId, 10);
        }
      } catch (_) {}
    }
    var discId = 0;
    try {
      var bas = JSON.parse(sessionStorage.getItem("mp_ca_basico_payload") || "null");
      if (bas && typeof bas === "object") {
        discId = parseInt(String(bas.disciplina_id != null ? bas.disciplina_id : 0), 10);
        if (!discId && Array.isArray(bas.disciplina_ids)) {
          for (var i = 0; i < bas.disciplina_ids.length; i++) {
            var d = parseInt(String(bas.disciplina_ids[i]), 10);
            if (d > 0) {
              discId = d;
              break;
            }
          }
        }
      }
    } catch (_) {}
    if (!discId || discId <= 0) {
      try {
        var bodyDisc =
          document.body && document.body.dataset && document.body.dataset.editarDisciplinaId
            ? String(document.body.dataset.editarDisciplinaId).trim()
            : "";
        if (bodyDisc && /^\d+$/.test(bodyDisc)) {
          discId = parseInt(bodyDisc, 10);
        }
      } catch (_) {}
    }
    if (aid > 0 && discId > 0) {
      window.location.href =
        "/dash/atividades/detalhes/" +
        encodeURIComponent(String(discId)) +
        "/" +
        encodeURIComponent(String(aid));
      return;
    }
    if (aid > 0) {
      window.location.href = "/dash/minhas-atividades";
      return;
    }
    window.location.href = "/dash/minhas-atividades";
  };

  /**
   * Sai do assistente. Pede confirmação e volta para os detalhes da atividade quando possível.
   */
  window.mpCaWizardCancelar = async function mpCaWizardCancelar() {
    var ok = true;
    if (typeof window.mpCaDialog !== "undefined" && typeof window.mpCaDialog.confirm === "function") {
      ok = await window.mpCaDialog.confirm(
        "Deseja sair deste assistente? Alterações não guardadas com «Salvar» podem ser perdidas.",
        {
          title: "Sair do assistente?",
          confirmText: "Sair",
          cancelText: "Continuar a editar",
        }
      );
    } else {
      ok = window.confirm(
        "Deseja sair deste assistente? Alterações não guardadas podem ser perdidas."
      );
    }
    if (!ok) return;
    if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
      window.mpCaGoToDetalhesAtividadeAfterSave();
      return;
    }
    window.location.href = "/dash/minhas-atividades";
  };

  /**
   * Delegação em `document`: o listener por-botão corria antes do DOM estar estável em alguns
   * fluxos (ex.: passo Básico com hidratação assíncrona), e o clique em «Cancelar» não disparava.
   */
  function bindWizardCancelDelegated() {
    if (window.__mpCaWizardCancelDelegationInstalled) {
      return;
    }
    window.__mpCaWizardCancelDelegationInstalled = true;
    document.addEventListener(
      "click",
      function (e) {
        var btn = e.target && e.target.closest && e.target.closest("[data-mp-ca-cancel]");
        if (!btn) {
          return;
        }
        e.preventDefault();
        if (typeof window.mpCaWizardCancelar !== "function") {
          return;
        }
        var p = window.mpCaWizardCancelar();
        if (p && typeof p.catch === "function") {
          p.catch(function (err) {
            if (typeof console !== "undefined" && console.error) {
              console.error("mpCaWizardCancelar", err);
            }
          });
        }
      },
      false
    );
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", bindWizardCancelDelegated);
  } else {
    bindWizardCancelDelegated();
  }
})();
