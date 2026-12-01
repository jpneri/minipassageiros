(() => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const KEY = "mp_ca_modo_praticar_config";
  const KEY_BASICO = "mp_ca_basico_payload";
  const KEY_CONTEUDO = "mp_ca_conteudo_payload";
  const KEY_EXS = "mp_ca_modo_aprender_exercicios_json";
  const KEY_PRACTICE_CONFIG = "mp_ca_modo_praticar_config";
  const KEY_MODO_APRENDER = "mp_ca_modo_aprender";
  const KEY_MODO_PRATICAR = "mp_ca_modo_praticar";

  function safeParse(json) {
    try {
      return JSON.parse(json);
    } catch (_) {
      return null;
    }
  }

  function loadState() {
    try {
      return safeParse(sessionStorage.getItem(KEY) || "") || null;
    } catch (_) {
      return null;
    }
  }

  function saveState(state) {
    try {
      sessionStorage.setItem(KEY, JSON.stringify(state));
    } catch (_) {}
  }

  function getDefaultState() {
    return {
      time_minutes: 10,
      custom_time: false,
      boosters: { freeze: 0, remove_wrong: 0, skip: 0 },
    };
  }

  /** Normaliza o que veio do sessionStorage / API (editar-resume). */
  function normalizeLoadedState(raw) {
    const defaults = getDefaultState();
    if (!raw || typeof raw !== "object") return { ...defaults, boosters: { ...defaults.boosters } };
    const boosters = {
      ...defaults.boosters,
      ...(raw.boosters && typeof raw.boosters === "object" ? raw.boosters : {}),
    };
    let time_minutes = Number(raw.time_minutes);
    if (!Number.isFinite(time_minutes)) time_minutes = defaults.time_minutes;
    let custom_time = !!raw.custom_time;
    if (!custom_time && time_minutes > 0 && !PRESET_TIMES.includes(time_minutes)) {
      custom_time = true;
    }
    return { time_minutes, custom_time, boosters };
  }

  const CUSTOM_MIN = 1;
  const CUSTOM_MAX = 480;
  const PRESET_TIMES = [5, 10, 15, 0];

  let state = getDefaultState();
  const mprMainEl = document.querySelector(".mp-ca__main--mpr");
  const btnFinish = document.getElementById("btn_ca_mp_finish");
  const LISTAR_ATIVIDADES_URL = "/dash/minhas-atividades";

  function publishButtonLabel() {
    return typeof window.mpCaPublishButtonLabel === "function"
      ? window.mpCaPublishButtonLabel()
      : "Publicar";
  }

  function applyPublishButtonLabel() {
    if (!btnFinish) return;
    const label = publishButtonLabel();
    const icon = btnFinish.querySelector(".mp-ca-btn__icon");
    const iconHtml = icon ? icon.outerHTML : "";
    btnFinish.innerHTML = `${label}${iconHtml ? ` ${iconHtml}` : ""}`;
    btnFinish.setAttribute("aria-label", label);
  }

  function beginPublishRequestUi() {
    if (!btnFinish) return;
    btnFinish.setAttribute("aria-busy", "true");
    if (!btnFinish.dataset.mpHtmlBak) btnFinish.dataset.mpHtmlBak = btnFinish.innerHTML;
    const busy = window.mpCaIsEditarAtividade && window.mpCaIsEditarAtividade()
      ? "A publicar alterações…"
      : "A publicar…";
    btnFinish.innerHTML = `${busy}<span class="visually-hidden"> aguarde, por favor</span>`;
  }

  function endPublishRequestUi() {
    if (!btnFinish) return;
    btnFinish.disabled = false;
    btnFinish.removeAttribute("aria-busy");
    if (btnFinish.dataset.mpHtmlBak) {
      btnFinish.innerHTML = btnFinish.dataset.mpHtmlBak;
      delete btnFinish.dataset.mpHtmlBak;
    }
  }

  function goToListarAtividadesAposPublicar() {
    if (window.mpNavigate) window.mpNavigate(LISTAR_ATIVIDADES_URL);
    else window.location.href = LISTAR_ATIVIDADES_URL;
  }

  function readModoPraticarFlag() {
    try {
      const v = sessionStorage.getItem(KEY_MODO_PRATICAR);
      if (v === "0") return 0;
      if (v === "1") return 1;
    } catch (_) {}
    return 1;
  }

  function updateMprSettingsDisabled() {
    const wrap = $("#mpr_settings_wrap");
    const on = readModoPraticarFlag() === 1;
    if (wrap) wrap.classList.toggle("is-disabled", !on);
  }

  function refreshTimeCards() {
    $$('input[name="mpr_time"]').forEach((inp) => {
      const card = inp.closest(".mp-ca-mpr-time-card");
      if (card) card.classList.toggle("is-selected", inp.checked);
    });
  }

  function syncBoostersFromDom() {
    state.boosters = state.boosters || {};
    $$(".mp-ca-mpr-booster").forEach((row) => {
      const key = row.getAttribute("data-booster");
      const val = row.querySelector(".mp-ca-mpr-stepper__val");
      if (!key || !val) return;
      state.boosters[key] = clampInt(val.value, 0, 99);
      val.value = String(state.boosters[key]);
    });
  }

  /** Persiste no estado o que está no DOM (tempo personalizado vs presets + boosters). */
  function syncPracticeFromDom() {
    const toggle = $("#mpr_custom_toggle");
    const customOn = !!(toggle && toggle.checked);
    const timeGrid = $(".mp-ca-mpr-time");
    const customInp = $("#mpr_custom_minutes");

    state.custom_time = customOn;
    if (customOn) {
      const fb =
        Number.isFinite(state.time_minutes) && state.time_minutes > 0
          ? state.time_minutes
          : 10;
      const raw = customInp ? String(customInp.value).trim() : "";
      let n;
      if (raw === "") {
        n = clampInt(fb, CUSTOM_MIN, CUSTOM_MAX);
      } else {
        const parsed = Number(raw);
        n = Number.isFinite(parsed)
          ? clampInt(parsed, CUSTOM_MIN, CUSTOM_MAX)
          : clampInt(fb, CUSTOM_MIN, CUSTOM_MAX);
      }
      state.time_minutes = n;
      if (customInp) customInp.value = String(state.time_minutes);
      $$('input[name="mpr_time"]').forEach((r) => {
        r.checked = false;
      });
      if (timeGrid) timeGrid.classList.add("is-presets-disabled");
    } else {
      const sel = $('input[name="mpr_time"]:checked');
      let v = sel ? Number(sel.value) : state.time_minutes;
      if (!Number.isFinite(v)) v = 10;
      state.time_minutes = v;
      $$('input[name="mpr_time"]').forEach((inp) => {
        inp.checked = String(inp.value) === String(state.time_minutes);
      });
      if (timeGrid) timeGrid.classList.remove("is-presets-disabled");
    }
    syncBoostersFromDom();
    refreshTimeCards();
    saveState(state);
  }

  function setTime(v) {
    state.custom_time = false;
    const tgl = $("#mpr_custom_toggle");
    if (tgl) tgl.checked = false;
    const panel = $("#mpr_custom_panel");
    if (panel) panel.hidden = true;
    const timeGrid = $(".mp-ca-mpr-time");
    if (timeGrid) timeGrid.classList.remove("is-presets-disabled");

    const n = Number(v);
    state.time_minutes = Number.isFinite(n) ? n : 10;
    $$('input[name="mpr_time"]').forEach((inp) => {
      inp.checked = String(inp.value) === String(state.time_minutes);
    });
    refreshTimeCards();
    saveState(state);
  }

  function enableCustomMode() {
    state.custom_time = true;
    const panel = $("#mpr_custom_panel");
    if (panel) panel.hidden = false;
    const tgl = $("#mpr_custom_toggle");
    if (tgl) tgl.checked = true;
    const timeGrid = $(".mp-ca-mpr-time");
    if (timeGrid) timeGrid.classList.add("is-presets-disabled");

    let seed = state.time_minutes;
    const sel = $('input[name="mpr_time"]:checked');
    if (sel) seed = Number(sel.value);
    if (seed === 0 || !Number.isFinite(seed)) seed = 10;
    seed = clampInt(seed, CUSTOM_MIN, CUSTOM_MAX);

    const cin = $("#mpr_custom_minutes");
    if (cin) cin.value = String(seed);
    state.time_minutes = seed;

    $$('input[name="mpr_time"]').forEach((r) => {
      r.checked = false;
    });
    refreshTimeCards();
    saveState(state);
  }

  function disableCustomMode() {
    state.custom_time = false;
    const panel = $("#mpr_custom_panel");
    if (panel) panel.hidden = true;
    const tgl = $("#mpr_custom_toggle");
    if (tgl) tgl.checked = false;
    const timeGrid = $(".mp-ca-mpr-time");
    if (timeGrid) timeGrid.classList.remove("is-presets-disabled");

    let tv = state.time_minutes;
    if (!PRESET_TIMES.includes(tv)) tv = 10;
    state.time_minutes = tv;
    $$('input[name="mpr_time"]').forEach((inp) => {
      inp.checked = String(inp.value) === String(tv);
    });
    refreshTimeCards();
    saveState(state);
  }

  function clampInt(x, min, max) {
    const n = Math.floor(Number(x));
    if (!Number.isFinite(n)) return min;
    return Math.max(min, Math.min(max, n));
  }

  function setBoosterQty(key, qty) {
    state.boosters = state.boosters || {};
    state.boosters[key] = clampInt(qty, 0, 99);
    const row = document.querySelector(`.mp-ca-mpr-booster[data-booster="${key}"]`);
    const input = row && row.querySelector(".mp-ca-mpr-stepper__val");
    if (input) input.value = String(state.boosters[key]);
    saveState(state);
  }

  function bootUi() {
    const custom = $("#mpr_custom_toggle");
    const panel = $("#mpr_custom_panel");
    const cin = $("#mpr_custom_minutes");
    const timeGrid = $(".mp-ca-mpr-time");

    if (state.custom_time) {
      if (custom) custom.checked = true;
      if (panel) panel.hidden = false;
      if (timeGrid) timeGrid.classList.add("is-presets-disabled");
      let vm = state.time_minutes;
      if (vm === 0 || !Number.isFinite(vm)) vm = 10;
      vm = clampInt(vm, CUSTOM_MIN, CUSTOM_MAX);
      state.time_minutes = vm;
      if (cin) cin.value = String(vm);
      $$('input[name="mpr_time"]').forEach((r) => {
        r.checked = false;
      });
    } else {
      const tm = state.time_minutes;
      if (tm > 0 && !PRESET_TIMES.includes(tm)) {
        state.custom_time = true;
        if (custom) custom.checked = true;
        if (panel) panel.hidden = false;
        if (timeGrid) timeGrid.classList.add("is-presets-disabled");
        const vm = clampInt(tm, CUSTOM_MIN, CUSTOM_MAX);
        state.time_minutes = vm;
        if (cin) cin.value = String(vm);
        $$('input[name="mpr_time"]').forEach((r) => {
          r.checked = false;
        });
      } else {
        if (custom) custom.checked = false;
        if (panel) panel.hidden = true;
        if (timeGrid) timeGrid.classList.remove("is-presets-disabled");
        const presetVal = PRESET_TIMES.includes(tm) ? tm : 10;
        state.time_minutes = presetVal;
        $$('input[name="mpr_time"]').forEach((inp) => {
          inp.checked = String(inp.value) === String(presetVal);
        });
      }
    }
    refreshTimeCards();

    custom?.addEventListener("change", () => {
      if (custom.checked) enableCustomMode();
      else disableCustomMode();
    });

    cin?.addEventListener("input", () => {
      if (!custom || !custom.checked) return;
      const raw = String(cin.value).trim();
      if (raw === "") {
        saveState(state);
        return;
      }
      const parsed = Number(raw);
      if (!Number.isFinite(parsed)) return;
      const v = clampInt(parsed, CUSTOM_MIN, CUSTOM_MAX);
      state.time_minutes = v;
      if (String(v) !== raw) cin.value = String(v);
      saveState(state);
    });

    cin?.addEventListener("blur", () => {
      if (!custom || !custom.checked) return;
      const raw = String(cin.value).trim();
      const fb = Number.isFinite(state.time_minutes) && state.time_minutes > 0 ? state.time_minutes : 10;
      const v = raw === "" ? fb : clampInt(raw, CUSTOM_MIN, CUSTOM_MAX);
      state.time_minutes = v;
      cin.value = String(v);
      saveState(state);
    });

    $$(".mp-ca-mpr-time-card").forEach((card) => {
      card.addEventListener("click", () => {
        const inp = $('input[name="mpr_time"]', card);
        if (inp) setTime(inp.value);
      });
    });

    $$(".mp-ca-mpr-booster").forEach((row) => {
      const key = row.getAttribute("data-booster");
      if (!key) return;
      const val = row.querySelector(".mp-ca-mpr-stepper__val");
      const inc = row.querySelector('[data-act="inc"]');
      const dec = row.querySelector('[data-act="dec"]');
      const initial = state.boosters && typeof state.boosters[key] !== "undefined" ? state.boosters[key] : 0;
      if (val) val.value = String(clampInt(initial, 0, 99));

      const readVal = () => clampInt(val && val.value, 0, 99);
      inc?.addEventListener("click", () => setBoosterQty(key, readVal() + 1));
      dec?.addEventListener("click", () => setBoosterQty(key, readVal() - 1));
      val?.addEventListener("input", () => setBoosterQty(key, readVal()));
    });
  }

  async function initMprPage() {
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    state = normalizeLoadedState(loadState());
    bootUi();
    saveState(state);
    updateMprSettingsDisabled();
    applyPublishButtonLabel();
  }
  void initMprPage();

  function readJson(key, fallback) {
    try {
      const raw = sessionStorage.getItem(key);
      if (!raw) return fallback;
      const v = JSON.parse(raw);
      return v ?? fallback;
    } catch (_) {
      return fallback;
    }
  }

  function readModoAprenderFlag() {
    try {
      const v = sessionStorage.getItem(KEY_MODO_APRENDER);
      if (v === "0") return 0;
      if (v === "1") return 1;
    } catch (_) {}
    return 1;
  }

  function buildPayloadForCrmComplete() {
    if (typeof window.mpCaSyncConteudoFromDom === "function") {
      try {
        window.mpCaSyncConteudoFromDom();
      } catch (_) {}
    }
    syncPracticeFromDom();
    const basico = readJson(KEY_BASICO, {});
    const conteudo = readJson(KEY_CONTEUDO, {});
    const exerciciosRaw = readJson(KEY_EXS, []);
    const praticar = readJson(KEY_PRACTICE_CONFIG, null) || state || getDefaultState();

    const time = Number(praticar?.time_minutes);
    const modoPraticar = readModoPraticarFlag();
    const hasTimer = modoPraticar === 1 && Number.isFinite(time) && time > 0;

    // Único array de exercícios (como CRM): filtra conforme toggles
    const modoAprender = readModoAprenderFlag();
    const exercicios = (Array.isArray(exerciciosRaw) ? exerciciosRaw : []).filter((ex) => {
      const m = String(ex?.modo_exercicio || "").toLowerCase();
      if (m === "aprender") return modoAprender === 1;
      if (m === "praticar") return modoPraticar === 1;
      return true;
    });

    const b = praticar?.boosters || {};
    const cfg = {
      congelar_tempo: Math.max(0, Math.floor(Number(b.freeze || 0))),
      eliminar_alternativa: Math.max(0, Math.floor(Number(b.remove_wrong || 0))),
      eliminar_pergunta: Math.max(0, Math.floor(Number(b.skip || 0))),
    };
    const booster_config =
      modoPraticar !== 1
        ? null
        : cfg.congelar_tempo > 0 || cfg.eliminar_alternativa > 0 || cfg.eliminar_pergunta > 0
          ? cfg
          : null;

    const out = {
      titulo: String(basico?.titulo || "").trim(),
      disciplina_id: basico?.disciplina_id || null,
      disciplina_ids: Array.isArray(basico?.disciplina_ids) ? basico.disciplina_ids : [],
      ano_letivo_id: basico?.ano_letivo_id ?? null,
      ano_letivo_ids: Array.isArray(basico?.ano_letivo_ids) ? basico.ano_letivo_ids : [],
      subtitulo: basico?.subtitulo ?? null,
      descricao: basico?.descricao ?? null,
      tema: basico?.tema ?? null,
      conteudo_html: conteudo?.conteudo_html ?? null,
      miniatura_atividade: basico?.miniatura_atividade ?? null,
      imagem_conteudo: basico?.imagem_conteudo ?? null,
      exibir_destaque_imagem_conteudo: basico?.exibir_destaque_imagem_conteudo ?? 0,
      // Links complementares (para a rota /dash/crm/atividades-completas)
      links: Array.isArray(basico?.links) ? basico.links : [],
      anexos_ids: Array.isArray(basico?.anexos_ids) ? basico.anexos_ids : [],
      anexo_principal_repo_id: basico?.anexo_principal_repo_id ?? null,
      anexos_urls: Array.isArray(basico?.anexos_urls) ? basico.anexos_urls : [],
      professor_id: basico?.professor_id ?? null,
      modo_aprender: modoAprender,
      modo_praticar: modoPraticar,
      usar_tempo_limite: modoPraticar === 0 ? 0 : hasTimer ? 1 : 0,
      tempo_limite_minutos: modoPraticar === 0 ? null : hasTimer ? time : null,
      exercicios: Array.isArray(exercicios) ? exercicios : [],
      booster_config,
    };
    if (Array.isArray(conteudo?.conteudo_json)) {
      out.conteudo_json = conteudo.conteudo_json;
    }
    return out;
  }

  window.mpCaSyncPracticeFromDom = syncPracticeFromDom;
  window.mpCaBuildPayloadAtividadeCompleta = buildPayloadForCrmComplete;

  $("#btn_ca_mp_save")?.addEventListener("click", () => {
    syncPracticeFromDom();
    void (async () => {
      if (typeof window.mpCaSalvarRascunhoNaConta !== "function") {
        return;
      }
      const out = await window.mpCaSalvarRascunhoNaConta(buildPayloadForCrmComplete);
      if (!out.ok) {
        const msg =
          out?.message ||
          out.json?.message ||
          (out.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
          `Erro HTTP ${out.res?.status || ""}`;
        const full = `Não foi possível guardar na conta.\n\n${msg}`;
        const iv = window.mpCaInlineValidation;
        const card = mprMainEl?.querySelector(".mp-ca-card--mpr");
        const anchor = card?.querySelector("#mpr_settings_wrap") || card?.firstElementChild;
        if (iv && mprMainEl && anchor && card) {
          iv.clear(mprMainEl);
          iv.showValidation(mprMainEl, {
            insertBefore: anchor,
            message: full,
            highlight: card,
          });
        } else {
          await window.caAlert(full);
        }
        return;
      }
      if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
        window.mpCaGoToDetalhesAtividadeAfterSave();
      }
    })();
  });

  $("#btn_ca_mp_finish")?.addEventListener("click", () => {
    if (!btnFinish || btnFinish.disabled) return;
    btnFinish.disabled = true;
    void (async () => {
      syncPracticeFromDom();
      const payload = buildPayloadForCrmComplete();
      if (typeof window.mpCaValidateWizardPublish === "function") {
        const vp = window.mpCaValidateWizardPublish(payload);
        if (!vp.ok) {
          const iv = window.mpCaInlineValidation;
          const card = mprMainEl?.querySelector(".mp-ca-card--mpr");
          const anchor = card?.querySelector("#mpr_settings_wrap") || card?.firstElementChild;
          const msg =
            (vp.msg || "Complete todos os passos antes de publicar.") +
            " Corrija nos passos indicados e volte a este ecrã para publicar.";
          if (iv && mprMainEl && anchor) {
            iv.clear(mprMainEl);
            iv.showValidation(mprMainEl, {
              insertBefore: anchor,
              message: msg,
              highlight: card || mprMainEl,
            });
          } else {
            await window.caAlert(
              (vp.msg || "Complete todos os passos antes de publicar.") +
                "\n\nCorrija nos passos indicados e volte a este ecrã para publicar."
            );
          }
          btnFinish.disabled = false;
          return;
        }
      }
      const ivPub = window.mpCaInlineValidation;
      const cardPub = mprMainEl?.querySelector(".mp-ca-card--mpr");
      const anchorPub = cardPub?.querySelector("#mpr_settings_wrap") || cardPub?.firstElementChild;
      if (!payload.titulo) {
        const msg = "Falta o título da atividade (Passo 1). Preencha e avance novamente para salvar.";
        if (ivPub && mprMainEl && anchorPub) {
          ivPub.clear(mprMainEl);
          ivPub.showValidation(mprMainEl, {
            insertBefore: anchorPub,
            message: msg,
            highlight: cardPub || mprMainEl,
          });
        } else {
          await window.caAlert(msg);
        }
        btnFinish.disabled = false;
        return;
      }
      if (!payload.disciplina_id) {
        const msg =
          "Não consegui resolver a disciplina (ID) a partir das tags do Passo 1. Selecione pelo menos uma disciplina (chip) no Passo 1.";
        if (ivPub && mprMainEl && anchorPub) {
          ivPub.clear(mprMainEl);
          ivPub.showValidation(mprMainEl, {
            insertBefore: anchorPub,
            message: msg,
            highlight: cardPub || mprMainEl,
          });
        } else {
          await window.caAlert(
            "Não consegui resolver a disciplina (ID) a partir das tags do Passo 1.\n\n" +
              "Dica: selecione ao menos 1 disciplina no Passo 1 (ela deve aparecer como chip)."
          );
        }
        btnFinish.disabled = false;
        return;
      }
      try {
        if (typeof window.mpCaPublicarAtividadeNaConta !== "function") {
          await window.caAlert("Erro interno: publicação indisponível.");
          btnFinish.disabled = false;
          return;
        }
        if (typeof window.mpCaMaqSyncExerciciosToSession === "function") {
          window.mpCaMaqSyncExerciciosToSession();
        }
        beginPublishRequestUi();
        const out = await window.mpCaPublicarAtividadeNaConta(buildPayloadForCrmComplete);
        if (!out.ok) {
          endPublishRequestUi();
          const msg =
            out.json?.message ||
            (out.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
            `Erro HTTP ${out.res?.status || ""}`;
          const full = `Falha ao publicar.\n\n${msg}`;
          const iv = window.mpCaInlineValidation;
          const card = mprMainEl?.querySelector(".mp-ca-card--mpr");
          const anchor = card?.querySelector("#mpr_settings_wrap") || card?.firstElementChild;
          if (iv && mprMainEl && anchor && card) {
            iv.clear(mprMainEl);
            iv.showValidation(mprMainEl, {
              insertBefore: anchor,
              message: full,
              highlight: card,
            });
          } else {
            await window.caAlert(full);
          }
          return;
        }
        endPublishRequestUi();
        const footer = mprMainEl?.querySelector(".mp-ca__footer--triple");
        const publishAnchor = footer || mprMainEl?.querySelector(".mp-ca-card--mpr");
        if (
          typeof window.mpCaOnPublishSuccess === "function" &&
          window.mpCaOnPublishSuccess(mprMainEl, publishAnchor)
        ) {
          return;
        }
        window.mpCaInlineValidation?.clear(mprMainEl);
        goToListarAtividadesAposPublicar();
      } catch (e) {
        endPublishRequestUi();
        const full = `Erro de rede: ${e && e.message ? e.message : String(e)}`;
        const iv = window.mpCaInlineValidation;
        const card = mprMainEl?.querySelector(".mp-ca-card--mpr");
        const anchor = card?.querySelector("#mpr_settings_wrap") || card?.firstElementChild;
        if (iv && mprMainEl && anchor && card) {
          iv.clear(mprMainEl);
          iv.showValidation(mprMainEl, {
            insertBefore: anchor,
            message: full,
            highlight: card,
          });
        } else {
          await window.caAlert(full);
        }
      }
    })();
  });

  if (mprMainEl) {
    mprMainEl.addEventListener("input", () => window.mpCaInlineValidation?.clear(mprMainEl), true);
    mprMainEl.addEventListener("change", () => window.mpCaInlineValidation?.clear(mprMainEl), true);
  }
})();
