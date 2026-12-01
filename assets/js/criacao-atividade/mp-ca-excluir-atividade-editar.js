/**
 * Modo edição do assistente: excluir atividade (DELETE /api/v1/atividades/:id).
 * Requer: mp-ca-api-url.js, mp-ca-dialog.js, body data-editar-atividade-id.
 */
(() => {
  function getEditarAtividadeId() {
    const b = document.body;
    if (!b || !b.dataset || !b.dataset.editarAtividadeId) return 0;
    const n = parseInt(String(b.dataset.editarAtividadeId).trim(), 10);
    return Number.isFinite(n) && n > 0 ? n : 0;
  }

  async function excluirAtividadeWizard() {
    const id = getEditarAtividadeId();
    const btn = document.getElementById("btn_ca_excluir_atividade_wizard");
    if (!id || !btn) return;

    if (typeof window.mpCaGetApiUrl !== "function" || typeof window.mpCaCrmBearerToken !== "function") {
      if (typeof window.caAlert === "function") await window.caAlert("Não foi possível preparar o pedido à API.");
      return;
    }
    if (typeof window.mpCaDialog?.confirm !== "function") {
      if (typeof window.caAlert === "function") await window.caAlert("Confirmação indisponível nesta página.");
      return;
    }

    const okDel = await window.mpCaDialog.confirm(
      "Esta ação elimina a atividade de forma permanente e não pode ser anulada.\n\nSe existirem atribuições a alunos ou grupos, serão removidas automaticamente e, em seguida, a atividade será eliminada.\n\nPretende continuar?",
      {
        title: "Eliminar atividade?",
        confirmText: "Eliminar",
        cancelText: "Cancelar",
      }
    );
    if (!okDel) return;

    btn.disabled = true;
    btn.setAttribute("aria-busy", "true");
    try {
      const token = window.mpCaCrmBearerToken();
      const headers = { Accept: "application/json" };
      if (token) headers.Authorization = "Bearer " + token;
      const baseUrl = window.mpCaGetApiUrl("/atividades/" + encodeURIComponent(String(id)));
      const sep = baseUrl.indexOf("?") >= 0 ? "&" : "?";
      const res = await fetch(baseUrl + sep + "remover_atribuicoes=1", {
        method: "DELETE",
        headers,
      });
      const data = await res.json().catch(() => ({}));
      const ok = res.ok && data && data.success === true && !data.error;
      if (!ok) {
        const msg =
          (data && data.message) ||
          (data && data.error && typeof data.error === "object" && data.error.message) ||
          (data && data.error && typeof data.error === "string" && data.error) ||
          "Não foi possível eliminar a atividade.";
        if (typeof window.mpCaDialog?.alert === "function") await window.mpCaDialog.alert(String(msg));
        else if (typeof window.caAlert === "function") await window.caAlert(String(msg));
        return;
      }

      if (typeof window.mpCaResetCriacaoAtividadeWizardStorage === "function") {
        try {
          window.mpCaResetCriacaoAtividadeWizardStorage();
        } catch (_) {}
      }

      const dest = "/dash/minhas-atividades";
      if (typeof window.mpNavigate === "function") window.mpNavigate(dest);
      else window.location.href = dest;
    } catch (e) {
      const m = e && e.message ? e.message : String(e);
      if (typeof window.mpCaDialog?.alert === "function") await window.mpCaDialog.alert("Erro: " + m);
      else if (typeof window.caAlert === "function") await window.caAlert("Erro: " + m);
    } finally {
      btn.disabled = false;
      btn.removeAttribute("aria-busy");
    }
  }

  function bind() {
    const btn = document.getElementById("btn_ca_excluir_atividade_wizard");
    if (!btn || !getEditarAtividadeId()) return;
    btn.addEventListener("click", () => void excluirAtividadeWizard());
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", bind);
  else bind();
})();
