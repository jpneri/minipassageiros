(() => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const KEY_MODO_APRENDER = "mp_ca_modo_aprender";
  const KEY_MODO_PRATICAR = "mp_ca_modo_praticar";
  const mprMain = $("#btn_ca_mpr_choice_next")?.closest(".mp-ca__main") || null;

  function emitModoPraticarChanged() {
    try {
      document.dispatchEvent(new CustomEvent("mp-ca:modo-praticar-changed"));
    } catch (_) {}
  }

  function refreshChoiceCards() {
    $$('input[name="ca_modo_praticar_ativo"]').forEach((inp) => {
      const card = inp.closest(".mp-ca-choice-card");
      if (card) card.classList.toggle("is-selected", inp.checked);
    });
    syncChoiceNextButtonLabel();
  }

  function syncChoiceNextButtonLabel() {
    const btn = $("#btn_ca_mpr_choice_next");
    if (!btn) return;
    const labelEl =
      $("#btn_ca_mpr_choice_next_label", btn) || btn.querySelector(".mp-ca-mpr-choice-next__label");
    const sel = $('input[name="ca_modo_praticar_ativo"]:checked');
    const isPublish = sel?.value === "nao";
    const publishText =
      (typeof window.mpCaPublishButtonLabel === "function"
        ? window.mpCaPublishButtonLabel()
        : null) ||
      btn.getAttribute("data-label-publish") ||
      "Publicar";
    const continueText = btn.getAttribute("data-label-continue") || "Continuar";
    const text = isPublish ? publishText : continueText;
    if (labelEl) {
      labelEl.textContent = text;
    } else {
      const icon = btn.querySelector(".mp-ca-btn__icon");
      const iconHtml = icon ? icon.outerHTML : "";
      btn.innerHTML = `${text}${iconHtml ? ` ${iconHtml}` : ""}`;
    }
    btn.setAttribute("aria-label", isPublish ? publishText : continueText);
  }

  function persistChoice(val) {
    try {
      sessionStorage.setItem(KEY_MODO_PRATICAR, val === "nao" ? "0" : "1");
    } catch (_) {}
    emitModoPraticarChanged();
    syncChoiceNextButtonLabel();
  }

  function restoreChoiceFromStorage() {
    let raw = "";
    try {
      raw = sessionStorage.getItem(KEY_MODO_PRATICAR) || "";
    } catch (_) {}
    if (raw !== "0" && raw !== "1") return;
    const keyVal = raw === "0" ? "nao" : "sim";
    const inp = $(`input[name="ca_modo_praticar_ativo"][value="${keyVal}"]`);
    if (inp) inp.checked = true;
    syncChoiceNextButtonLabel();
  }

  const LISTAR_ATIVIDADES_URL = "/dash/minhas-atividades";

  function buildPublishPayload() {
    if (typeof window.mpCaSyncConteudoFromDom === "function") {
      try {
        window.mpCaSyncConteudoFromDom();
      } catch (_) {}
    }
    if (typeof window.mpCaMaqSyncExerciciosToSession === "function") {
      window.mpCaMaqSyncExerciciosToSession();
    }
    if (typeof window.mpCaBuildPayloadAtividadeCompletaFromSession === "function") {
      return window.mpCaBuildPayloadAtividadeCompletaFromSession();
    }
    return { titulo: "", disciplina_id: null, exercicios: [], modo_praticar: 0 };
  }

  function showChoiceValidation(message, focusEl) {
    const iv = window.mpCaInlineValidation;
    const choices = $(".mp-ca-modo-aprender-choices");
    if (iv && mprMain && choices) {
      iv.clear(mprMain);
      iv.showValidation(mprMain, {
        insertBefore: choices,
        message,
        highlight: choices,
        focusEl: focusEl || null,
      });
      return;
    }
    void window.caAlert?.(message);
  }

  async function publishAtividadeSemModoPraticar(btn) {
    const payload = buildPublishPayload();
    if (typeof window.mpCaValidateWizardPublish === "function") {
      const vp = window.mpCaValidateWizardPublish(payload);
      if (!vp.ok) {
        showChoiceValidation(
          (vp.msg || "Complete os passos anteriores antes de publicar.") +
            " Corrija nos passos indicados e volte a este ecrã para publicar."
        );
        return;
      }
    }
    if (!String(payload?.titulo || "").trim()) {
      showChoiceValidation("Falta o título da atividade (Passo 1). Preencha e avance novamente.");
      return;
    }
    if (!payload?.disciplina_id) {
      showChoiceValidation(
        "Selecione pelo menos uma disciplina no Passo 1 (Informações básicas) antes de publicar."
      );
      return;
    }
    if (typeof window.mpCaPublicarAtividadeNaConta !== "function") {
      await window.caAlert?.("Erro interno: publicação indisponível.");
      return;
    }

    const labelEl =
      btn && ($("#btn_ca_mpr_choice_next_label", btn) || btn.querySelector(".mp-ca-mpr-choice-next__label"));
    const prevLabel = labelEl ? labelEl.textContent : btn?.innerHTML;
    if (btn) {
      btn.disabled = true;
      btn.setAttribute("aria-busy", "true");
      const busy =
        typeof window.mpCaIsEditarAtividade === "function" && window.mpCaIsEditarAtividade()
          ? "A publicar alterações…"
          : "A publicar…";
      if (labelEl) {
        labelEl.textContent = busy;
      } else {
        btn.innerHTML = `${busy}<span class="visually-hidden"> aguarde</span>`;
      }
    }

    try {
      const out = await window.mpCaPublicarAtividadeNaConta(buildPublishPayload);
      if (out?.ok) {
        const choices = $(".mp-ca-modo-aprender-choices");
        if (
          typeof window.mpCaOnPublishSuccess === "function" &&
          window.mpCaOnPublishSuccess(mprMain, choices)
        ) {
          return;
        }
        window.mpCaInlineValidation?.clear(mprMain);
        if (window.mpNavigate) window.mpNavigate(LISTAR_ATIVIDADES_URL);
        else window.location.href = LISTAR_ATIVIDADES_URL;
        return;
      }
      const msg =
        out?.json?.message ||
        (out?.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
        `Erro HTTP ${out?.res?.status || ""}`;
      showChoiceValidation(`Falha ao publicar.\n\n${msg}`);
    } catch (e) {
      showChoiceValidation(`Erro de rede: ${e && e.message ? e.message : String(e)}`);
    } finally {
      if (btn) {
        btn.disabled = false;
        btn.removeAttribute("aria-busy");
        if (labelEl) {
          syncChoiceNextButtonLabel();
        } else if (prevLabel) {
          btn.innerHTML = prevLabel;
        }
      }
    }
  }

  function setBackLinkHref() {
    const a = $("#btn_ca_mpr_back");
    if (!a) return;
    try {
      const ma = sessionStorage.getItem(KEY_MODO_APRENDER);
      const q =
        typeof window.mpCaWizardUrl === "function"
          ? window.mpCaWizardUrl("modo-aprender/questionario")
          : "/dash/criacao-atividade/modo-aprender/questionario";
      const base =
        typeof window.mpCaWizardUrl === "function"
          ? window.mpCaWizardUrl("modo-aprender")
          : "/dash/criacao-atividade/modo-aprender";
      a.setAttribute("href", ma === "1" ? q : base);
    } catch (_) {}
  }

  function wireToggle() {
    document.addEventListener("change", (e) => {
      const t = e.target;
      if (t && t.matches && t.matches('input[name="ca_modo_praticar_ativo"]')) {
        refreshChoiceCards();
        persistChoice(t.value);
        window.mpCaInlineValidation?.clear(mprMain);
      }
    });
    $$(".mp-ca-modo-aprender-body .mp-ca-choice-card").forEach((card) => {
      card.addEventListener("click", () => {
        const inp = $("input[type=radio]", card);
        if (!inp) return;
        if (!inp.checked) {
          inp.checked = true;
          inp.dispatchEvent(new Event("change", { bubbles: true }));
          return;
        }
        refreshChoiceCards();
      });
    });
  }

  void (async () => {
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    restoreChoiceFromStorage();
    refreshChoiceCards();
    wireToggle();
    setBackLinkHref();
  })();

  // Botões do rodapé
  $("#btn_ca_mpr_choice_save")?.addEventListener("click", () => {
    const sel = $('input[name="ca_modo_praticar_ativo"]:checked');
    if (sel) persistChoice(sel.value);
    void (async () => {
      if (typeof window.mpCaSalvarRascunhoNaConta !== "function") {
        return;
      }
      const out = await window.mpCaSalvarRascunhoNaConta(function () {
        if (typeof window.mpCaBuildPayloadAtividadeCompletaFromSession === "function") {
          return window.mpCaBuildPayloadAtividadeCompletaFromSession();
        }
        return { titulo: "", disciplina_id: null, exercicios: [] };
      });
      if (out.ok) {
        if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
          window.mpCaGoToDetalhesAtividadeAfterSave();
        }
        return;
      }
      const detail = out?.message || out?.json?.message || "";
      const full =
        detail ||
        "Preferência guardada neste navegador. Verifique sessão e disciplina no Passo 1 para gravar na conta.";
      const iv = window.mpCaInlineValidation;
      const choices = $(".mp-ca-modo-aprender-choices");
      if (iv && mprMain && choices) {
        iv.clear(mprMain);
        iv.showValidation(mprMain, {
          insertBefore: choices,
          message: full,
          highlight: choices,
        });
      } else {
        await window.caAlert(full);
      }
    })();
  });

  $("#btn_ca_mpr_choice_next")?.addEventListener("click", (e) => {
    void (async () => {
      const btn = e.currentTarget;
      const sel = $('input[name="ca_modo_praticar_ativo"]:checked');
      if (!sel) {
        showChoiceValidation(
          "Indique se quer o modo Praticar ativo (Sim ou Não) antes de continuar.",
          $('input[name="ca_modo_praticar_ativo"]', $(".mp-ca-modo-aprender-choices")) || null
        );
        return;
      }
      persistChoice(sel.value);
      window.mpCaInlineValidation?.clear(mprMain);

      if (sel.value === "nao") {
        await publishAtividadeSemModoPraticar(btn);
        return;
      }

      window.location.href =
        typeof window.mpCaWizardUrl === "function"
          ? window.mpCaWizardUrl("modo-praticar/questionario")
          : "/dash/criacao-atividade/modo-praticar/questionario";
    })();
  });
})();

