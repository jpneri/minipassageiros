/**
 * Páginas «editar atividade»: hidrata sessionStorage a partir de GET …/api/editar-resume/{id}.
 */
(function () {
  var inflight = {};

  /** Atividades antigas só com `conteudo_html`: gera um bloco de texto para o editor em blocos. */
  function normalizeConteudoParaWizard(obj) {
    var base = { conteudo_html: "", conteudo_json: [] };
    if (!obj || typeof obj !== "object") return base;
    var out = Object.assign({}, base, obj);
    if (!Array.isArray(out.conteudo_json)) out.conteudo_json = [];
    if (out.conteudo_json.length) return out;
    var raw = String(out.conteudo_html || "").trim();
    if (!raw) return out;
    var plain = "";
    try {
      var doc = new DOMParser().parseFromString(raw, "text/html");
      plain =
        doc.body && doc.body.innerText ? String(doc.body.innerText).replace(/\s+/g, " ").trim() : "";
    } catch (_) {}
    if (!plain) plain = raw.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
    if (!plain) return out;
    if (plain.length > 12000) plain = plain.slice(0, 12000) + "\u2026";
    out.conteudo_json = [{ type: "p", text: plain }];
    return out;
  }

  window.mpCaHydrateEdicaoIfNeeded = async function () {
    try {
      var id =
        document.body && document.body.dataset && document.body.dataset.editarAtividadeId
          ? String(document.body.dataset.editarAtividadeId).trim()
          : "";
      if (!id || !/^\d+$/.test(id)) {
        return false;
      }
      if (!inflight[id]) {
        inflight[id] = (async function () {
          var res = await fetch(
            "/dash/criacao-atividade/api/editar-resume/" + encodeURIComponent(id),
            { credentials: "same-origin", headers: { Accept: "application/json" } }
          );
          var json = await res.json().catch(function () {
            return {};
          });
          if (!res.ok || !json || json.success !== true) {
            var msg = json && json.message ? String(json.message) : "Não foi possível carregar a atividade.";
            if (typeof window.caAlert === "function") await window.caAlert(msg);
            throw new Error(msg);
          }
          try {
            sessionStorage.setItem("mp_ca_basico_payload", JSON.stringify(json.basico || {}));
          } catch (_) {}
          try {
            var curDirty = sessionStorage.getItem("mp_ca_conteudo_dirty");
            if (curDirty !== "1") {
              sessionStorage.setItem(
                "mp_ca_conteudo_payload",
                JSON.stringify(normalizeConteudoParaWizard(json.conteudo || {}))
              );
            }
          } catch (_) {}
          try {
            sessionStorage.setItem(
              "mp_ca_modo_aprender_exercicios_json",
              JSON.stringify(Array.isArray(json.exercicios) ? json.exercicios : [])
            );
          } catch (_) {}
          try {
            var curMa = sessionStorage.getItem("mp_ca_modo_aprender");
            if (curMa !== "0" && curMa !== "1") {
              sessionStorage.setItem("mp_ca_modo_aprender", String(json.modo_aprender === 0 ? 0 : 1));
            }
          } catch (_) {}
          try {
            var curMp = sessionStorage.getItem("mp_ca_modo_praticar");
            if (curMp !== "0" && curMp !== "1") {
              sessionStorage.setItem("mp_ca_modo_praticar", String(json.modo_praticar === 0 ? 0 : 1));
            }
          } catch (_) {}
          try {
            if (json.practice_config && typeof json.practice_config === "object") {
              sessionStorage.setItem(
                "mp_ca_modo_praticar_config",
                JSON.stringify(json.practice_config)
              );
            }
          } catch (_) {}
          try {
            var aid = json.atividade_id || parseInt(id, 10);
            if (typeof window.mpCaInitWizardRascunhoContext === "function") {
              window.mpCaInitWizardRascunhoContext({ skipNova: true, skipResumeUrl: true });
            }
            if (typeof window.mpCaSetRascunhoAtividadeId === "function") {
              window.mpCaSetRascunhoAtividadeId(aid);
            } else {
              sessionStorage.setItem("mp_ca_rascunho_atividade_id", String(aid));
            }
          } catch (_) {}
          var ehRascunho = parseInt(String(json.eh_rascunho != null ? json.eh_rascunho : "0"), 10) === 1;
          try {
            sessionStorage.setItem("mp_ca_editar_forca_publicado", ehRascunho ? "0" : "1");
          } catch (_) {}
          if (!ehRascunho) {
            try {
              sessionStorage.setItem("mp_ca_revisao_confirm", "1");
            } catch (_) {}
          }
          try {
            document.dispatchEvent(
              new CustomEvent("mp-ca:edicao-hydrated", {
                detail: { atividade_id: aid, eh_rascunho: ehRascunho },
              })
            );
          } catch (_) {}
        })();
      }
      await inflight[id];
      return true;
    } catch (_) {
      return false;
    }
  };
})();
