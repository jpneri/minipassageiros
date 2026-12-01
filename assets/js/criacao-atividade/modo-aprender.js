(() => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const KEY_MODO_APRENDER = "mp_ca_modo_aprender";
  const KEY_EXS = "mp_ca_modo_aprender_exercicios_json";

  const btnSave = $("#btn_ca_modo_aprender_save");
  const btnNext = $("#btn_ca_modo_aprender_next");
  const modoAprenderMain = btnNext?.closest(".mp-ca__main") || null;

  function navigate(url) {
    if (window.mpNavigate) window.mpNavigate(url);
    else window.location.href = url;
  }

  function emitModoAprenderChanged() {
    try {
      document.dispatchEvent(new CustomEvent("mp-ca:modo-aprender-changed"));
    } catch (_) {}
  }

  function persistChoice(val) {
    const on = val !== "nao";
    try {
      sessionStorage.setItem(KEY_MODO_APRENDER, on ? "1" : "0");
      if (!on) {
        sessionStorage.setItem(KEY_EXS, "[]");
      }
    } catch (_) {}
    emitModoAprenderChanged();
  }

  function restoreChoiceFromStorage() {
    let raw = "";
    try {
      raw = sessionStorage.getItem(KEY_MODO_APRENDER) || "";
    } catch (_) {}
    if (raw !== "0" && raw !== "1") return;
    const val = raw === "0" ? "nao" : "sim";
    const inp = $(`input[name="ca_perguntas_modo_aprender"][value="${val}"]`);
    if (inp) {
      inp.checked = true;
      refreshChoiceCards();
    }
  }

  function refreshChoiceCards() {
    $$('input[name="ca_perguntas_modo_aprender"]').forEach((inp) => {
      const card = inp.closest(".mp-ca-choice-card");
      if (card) card.classList.toggle("is-selected", inp.checked);
    });
  }

  document.addEventListener("change", (e) => {
    const t = e.target;
    if (t && t.matches && t.matches('input[name="ca_perguntas_modo_aprender"]')) {
      refreshChoiceCards();
      persistChoice(t.value);
      window.mpCaInlineValidation?.clear(modoAprenderMain);
    }
  });

  $$(".mp-ca-choice-card").forEach((card) => {
    card.addEventListener("click", () => {
      const inp = $('input[type="radio"]', card);
      if (inp && !inp.checked) {
        inp.checked = true;
        inp.dispatchEvent(new Event("change", { bubbles: true }));
      }
    });
  });

  void (async () => {
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    refreshChoiceCards();
    restoreChoiceFromStorage();
  })();

  if (btnSave) {
    btnSave.addEventListener("click", () => {
      const sel = $('input[name="ca_perguntas_modo_aprender"]:checked');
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
          "Escolha guardada neste navegador. (Sincronização com a conta falhou — verifique sessão e disciplina no Passo 1.)";
        const iv = window.mpCaInlineValidation;
        const choices = $(".mp-ca-modo-aprender-choices");
        if (iv && modoAprenderMain && choices) {
          iv.clear(modoAprenderMain);
          iv.showValidation(modoAprenderMain, {
            insertBefore: choices,
            message: full,
            highlight: choices,
          });
        } else {
          await window.caAlert(full);
        }
      })();
    });
  }

  if (btnNext) {
    btnNext.addEventListener("click", () => {
      void (async () => {
        const sel = $('input[name="ca_perguntas_modo_aprender"]:checked');
        const v = sel ? sel.value : "";
        if (!v) {
          const iv = window.mpCaInlineValidation;
          const choices = $(".mp-ca-modo-aprender-choices");
          if (iv && modoAprenderMain && choices) {
            iv.clear(modoAprenderMain);
            iv.showValidation(modoAprenderMain, {
              insertBefore: choices,
              message: "Selecione se pretende perguntas no modo Aprender (Sim ou Não) antes de continuar.",
              highlight: choices,
              focusEl: $('input[name="ca_perguntas_modo_aprender"]', choices) || null,
            });
          } else {
            await window.caAlert(
              "Selecione se pretende perguntas no modo Aprender (Sim ou Não) antes de continuar."
            );
          }
          return;
        }
        persistChoice(v);
        if (v === "sim") {
          navigate(
            typeof window.mpCaWizardUrl === "function"
              ? window.mpCaWizardUrl("modo-aprender/questionario")
              : "/dash/criacao-atividade/modo-aprender/questionario"
          );
          return;
        }
        navigate(
          typeof window.mpCaWizardUrl === "function" ? window.mpCaWizardUrl("modo-praticar") : "/dash/criacao-atividade/modo-praticar"
        );
      })();
    });
  }
})();
