/**
 * ?resume=ID na criação de atividade: carrega o rascunho da conta (sessionStorage)
 * e redireciona para o passo sugerido.
 */
(function () {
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

  window.mpCaResumeRascunhoIfNeeded = async function () {
    try {
      var u = new URL(window.location.href);
      var rid = u.searchParams.get("resume");
      if (!rid) return false;
      var id = parseInt(String(rid), 10);
      if (!(id > 0)) return false;

      var res = await fetch("/dash/criacao-atividade/api/rascunho-resume/" + encodeURIComponent(String(id)), {
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      });
      var json = await res.json().catch(function () {
        return {};
      });
      if (!res.ok || !json || json.success !== true) {
        var msg = json && json.message ? String(json.message) : "Não foi possível carregar o rascunho.";
        if (typeof window.caAlert === "function") await window.caAlert(msg);
        else if (typeof window.mpCaDialog?.alert === "function") await window.mpCaDialog.alert(msg);
        else window.alert(msg);
        u.searchParams.delete("resume");
        window.history.replaceState({}, "", u.pathname + (u.search ? u.search : ""));
        return false;
      }

      try {
        sessionStorage.setItem("mp_ca_basico_payload", JSON.stringify(json.basico || {}));
      } catch (_) {}
      try {
        sessionStorage.setItem(
          "mp_ca_conteudo_payload",
          JSON.stringify(normalizeConteudoParaWizard(json.conteudo || {}))
        );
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
          sessionStorage.setItem("mp_ca_modo_praticar_config", JSON.stringify(json.practice_config));
        }
      } catch (_) {}
      try {
        var aid = json.atividade_id || id;
        if (typeof window.mpCaBindRascunhoRetomado === "function") {
          window.mpCaBindRascunhoRetomado(aid);
        } else if (typeof window.mpCaSetRascunhoAtividadeId === "function") {
          window.mpCaSetRascunhoAtividadeId(aid);
        } else {
          sessionStorage.setItem("mp_ca_rascunho_atividade_id", String(aid));
        }
      } catch (_) {}

      var dest = (json.redirect_path && String(json.redirect_path).trim()) || "/dash/criacao-atividade/basico";
      window.location.replace(dest);
      return true;
    } catch (_) {
      try {
        if (typeof window.caAlert === "function") {
          await window.caAlert("Erro ao retomar o rascunho.");
        }
      } catch (__) {}
      return false;
    }
  };
})();
