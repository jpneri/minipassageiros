/**
 * Rascunho da criação de atividade na conta do professor (POST /dash/crm/atividades-completas).
 * Mantém mp_ca_rascunho_atividade_id em sessionStorage para upsert (sem duplicar linhas na BD).
 */
(function () {
  const KEY_ID = "mp_ca_rascunho_atividade_id";
  /** Liga o ID gravado à sessão do assistente (nova / resume / editar) para não sobrescrever outro rascunho. */
  const KEY_WIZARD_TOKEN = "mp_ca_wizard_token";
  const KEY_BASICO = "mp_ca_basico_payload";
  const KEY_CONTEUDO = "mp_ca_conteudo_payload";
  const KEY_EXS = "mp_ca_modo_aprender_exercicios_json";
  const KEY_PRACTICE_CONFIG = "mp_ca_modo_praticar_config";
  const KEY_MODO_APRENDER = "mp_ca_modo_aprender";
  const KEY_MODO_PRATICAR = "mp_ca_modo_praticar";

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

  function readModoPraticarFlag() {
    try {
      const v = sessionStorage.getItem(KEY_MODO_PRATICAR);
      if (v === "0") return 0;
      if (v === "1") return 1;
    } catch (_) {}
    return 1;
  }

  function defaultPracticeCfg() {
    return {
      time_minutes: 10,
      custom_time: false,
      boosters: { freeze: 0, remove_wrong: 0, skip: 0 },
    };
  }

  /** Mesma estrutura que modo-praticar.js — usa mpCaSyncPracticeFromDom se existir (página config). */
  function buildPayloadAtividadeCompletaFromSession() {
    if (typeof window.mpCaSyncConteudoFromDom === "function") {
      try {
        window.mpCaSyncConteudoFromDom();
      } catch (_) {}
    }
    if (typeof window.mpCaSyncPracticeFromDom === "function") {
      try {
        window.mpCaSyncPracticeFromDom();
      } catch (_) {}
    }
    const basico = readJson(KEY_BASICO, {});
    const conteudo = readJson(KEY_CONTEUDO, {});
    const exerciciosRaw = readJson(KEY_EXS, []);
    const praticar = readJson(KEY_PRACTICE_CONFIG, null) || defaultPracticeCfg();

    // Fallback do guião: em alguns cenários `anexos_ids/anexos_urls` podem não chegar ao
    // sessionStorage a tempo, mas `_ui.guiao_url` chega. Reconstrói os campos esperados.
    const parseRepoIdFromGuiaoUrl = (u) => {
      try {
        const raw = String(u || "").trim();
        const m = raw.match(/(?:crm\/)?anexos\/arquivo\/(\d+)/i);
        if (!m || !m[1]) return 0;
        const n = parseInt(String(m[1]), 10);
        return Number.isFinite(n) && n > 0 ? n : 0;
      } catch (_) {
        return 0;
      }
    };

    const uiGuiaoUrl = basico?._ui?.guiao_url ? String(basico._ui.guiao_url) : "";
    const uiGuiaoRepoId = parseRepoIdFromGuiaoUrl(uiGuiaoUrl);
    const hasAnexosIds = Array.isArray(basico?.anexos_ids) && basico.anexos_ids.length > 0;
    const hasAnexosUrls = Array.isArray(basico?.anexos_urls) && basico.anexos_urls.length > 0;
    const shouldInjectGuiao =
      uiGuiaoRepoId > 0 && (!hasAnexosIds || !hasAnexosUrls);

    const anexosIdsFinal = shouldInjectGuiao ? [uiGuiaoRepoId] : basico?.anexos_ids;
    const anexosUrlsFinal = shouldInjectGuiao
      ? uiGuiaoUrl
        ? [uiGuiaoUrl]
        : []
      : basico?.anexos_urls;
    const anexoPrincipalRepoIdFinal = shouldInjectGuiao
      ? uiGuiaoRepoId
      : basico?.anexo_principal_repo_id;

    const time = Number(praticar?.time_minutes);
    const modoPraticar = readModoPraticarFlag();
    const hasTimer = modoPraticar === 1 && Number.isFinite(time) && time > 0;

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
      links: Array.isArray(basico?.links) ? basico.links : [],
      anexos_ids: Array.isArray(anexosIdsFinal) ? anexosIdsFinal : [],
      anexo_principal_repo_id: anexoPrincipalRepoIdFinal ?? null,
      anexos_urls: Array.isArray(anexosUrlsFinal) ? anexosUrlsFinal : [],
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

  function resolveBuilder(buildPayload) {
    if (typeof buildPayload === "function") return buildPayload;
    if (typeof window.mpCaBuildPayloadAtividadeCompleta === "function") {
      return window.mpCaBuildPayloadAtividadeCompleta;
    }
    return buildPayloadAtividadeCompletaFromSession;
  }

  async function postCompleta(body) {
    const res = await fetch("/dash/crm/atividades-completas", {
      method: "POST",
      credentials: "same-origin",
      headers: { Accept: "application/json", "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    const txt = await res.text();
    let json = {};
    try {
      json = txt ? JSON.parse(txt) : {};
    } catch (_) {
      json = { raw: txt };
    }
    return { res, json };
  }

  function getEditarIdFromDom() {
    try {
      const v =
        document.body && document.body.dataset && document.body.dataset.editarAtividadeId
          ? String(document.body.dataset.editarAtividadeId).trim()
          : "";
      const n = parseInt(v, 10);
      return Number.isFinite(n) && n > 0 ? n : null;
    } catch (_) {
      return null;
    }
  }

  function getWizardToken() {
    try {
      return String(sessionStorage.getItem(KEY_WIZARD_TOKEN) || "").trim();
    } catch (_) {
      return "";
    }
  }

  function setWizardToken(token) {
    try {
      const t = String(token || "").trim();
      if (t) sessionStorage.setItem(KEY_WIZARD_TOKEN, t);
      else sessionStorage.removeItem(KEY_WIZARD_TOKEN);
    } catch (_) {}
  }

  function newWizardToken() {
    return "w_" + Date.now().toString(36) + "_" + Math.random().toString(36).slice(2, 11);
  }

  function readStoredRascunhoAtividadeIdRaw() {
    try {
      const v = sessionStorage.getItem(KEY_ID);
      const n = parseInt(String(v || ""), 10);
      return Number.isFinite(n) && n > 0 ? n : null;
    } catch (_) {
      return null;
    }
  }

  /**
   * ID da atividade que este fluxo do assistente pode atualizar (upsert).
   * Nunca devolve o ID de outro rascunho / outra sessão de criação.
   */
  function resolveAtividadeIdParaGravar() {
    const editId = getEditarIdFromDom();
    if (editId) return editId;

    const token = getWizardToken();
    const storedId = readStoredRascunhoAtividadeIdRaw();

    if (token.startsWith("resume-")) {
      const rid = parseInt(token.slice(7), 10);
      if (rid > 0 && (!storedId || storedId === rid)) return rid;
      return null;
    }
    if (token.startsWith("editar-")) {
      const eid = parseInt(token.slice(7), 10);
      if (eid > 0 && (!storedId || storedId === eid)) return eid;
      return null;
    }
    if (token.startsWith("w_")) {
      return storedId;
    }
    return null;
  }

  window.mpCaGetRascunhoAtividadeId = function () {
    return resolveAtividadeIdParaGravar();
  };

  window.mpCaSetRascunhoAtividadeId = function (id) {
    try {
      if (id != null && Number(id) > 0) sessionStorage.setItem(KEY_ID, String(id));
    } catch (_) {}
  };

  window.mpCaClearRascunhoAtividadeId = function () {
    try {
      sessionStorage.removeItem(KEY_ID);
    } catch (_) {}
  };

  /**
   * Inicializa o contexto do assistente (nova criação, retomar rascunho ou editar).
   * Chamar no arranque de cada passo; em basico.html também após hydrate/resume.
   */
  window.mpCaInitWizardRascunhoContext = function (options) {
    options = options || {};
    const editId = getEditarIdFromDom();
    if (editId) {
      setWizardToken("editar-" + editId);
      window.mpCaSetRascunhoAtividadeId(editId);
      return { mode: "editar", atividadeId: editId };
    }

    try {
      const u = new URL(window.location.href);
      const resumeRaw = u.searchParams.get("resume");
      const resumeId = resumeRaw ? parseInt(String(resumeRaw), 10) : 0;
      const nova = u.searchParams.get("nova");

      if (resumeId > 0 && !options.skipResumeUrl) {
        setWizardToken("resume-" + resumeId);
        return { mode: "resume_url", atividadeId: resumeId };
      }

      if (!options.skipNova && (nova === "1" || nova === "true") && !(resumeId > 0)) {
        window.mpCaResetCriacaoAtividadeWizardStorage();
        return { mode: "nova" };
      }
    } catch (_) {}

    const token = getWizardToken();
    const storedId = readStoredRascunhoAtividadeIdRaw();

    if (storedId && !token) {
      window.mpCaClearRascunhoAtividadeId();
    }
    if (token && storedId) {
      if (token.startsWith("resume-")) {
        const rid = parseInt(token.slice(7), 10);
        if (rid > 0 && storedId !== rid) window.mpCaClearRascunhoAtividadeId();
      } else if (token.startsWith("editar-")) {
        const eid = parseInt(token.slice(7), 10);
        if (eid > 0 && storedId !== eid) window.mpCaClearRascunhoAtividadeId();
      }
    }
    if (!token || (!token.startsWith("w_") && !token.startsWith("resume-") && !token.startsWith("editar-"))) {
      if (storedId && !token.startsWith("resume-")) {
        window.mpCaClearRascunhoAtividadeId();
      }
      setWizardToken(newWizardToken());
    }
    return { mode: "continuar" };
  };

  window.mpCaBindRascunhoRetomado = function (atividadeId) {
    const aid = parseInt(String(atividadeId || ""), 10);
    if (!(aid > 0)) return;
    setWizardToken("resume-" + aid);
    window.mpCaSetRascunhoAtividadeId(aid);
  };

  /** Apaga todo o estado local do assistente (nova criação). Mantém só caches auxiliares (ex.: disciplinas). */
  function readEditarForcaPublicado() {
    try {
      return sessionStorage.getItem("mp_ca_editar_forca_publicado") === "1";
    } catch (_) {
      return false;
    }
  }

  window.mpCaResetCriacaoAtividadeWizardStorage = function () {
    const keys = [
      KEY_ID,
      KEY_WIZARD_TOKEN,
      KEY_BASICO,
      KEY_CONTEUDO,
      "mp_ca_conteudo_dirty",
      KEY_EXS,
      KEY_PRACTICE_CONFIG,
      KEY_MODO_APRENDER,
      KEY_MODO_PRATICAR,
      "mp_ca_revisao_confirm",
      "mp_ca_editar_forca_publicado",
      "mp_ca_exercicios_only",
      "mp_ca_exercicios_only_phase",
      "mp_ca_exercicios_only_cm_pairs",
    ];
    try {
      keys.forEach((k) => sessionStorage.removeItem(k));
    } catch (_) {}
    setWizardToken(newWizardToken());
  };

  window.mpCaBuildPayloadAtividadeCompletaFromSession = buildPayloadAtividadeCompletaFromSession;

  /**
   * Grava na conta ao avançar de passo (não bloqueia navegação nem redireciona).
   * Em edição publicada grava com eh_rascunho=false (atualiza a atividade, não volta a rascunho).
   */
  window.mpCaSalvarRascunhoAoAvancarPasso = async function (buildPayload) {
    if (typeof window.mpCaSalvarRascunhoNaConta !== "function") {
      return { ok: false, skipped: "sem_funcao" };
    }
    try {
      const out = await window.mpCaSalvarRascunhoNaConta(buildPayload);
      if (!out?.ok && out?.reason !== "sem_disciplina") {
        console.warn("[mp-ca] Rascunho automático ao avançar não gravou na conta.", out);
      }
      return out;
    } catch (err) {
      console.warn("[mp-ca] Rascunho automático ao avançar:", err);
      return { ok: false, error: err };
    }
  };

  window.mpCaSalvarRascunhoNaConta = async function (buildPayload) {
    const builder = resolveBuilder(buildPayload);
    const payload = builder();
    const id = resolveAtividadeIdParaGravar();
    const body = { ...payload, eh_rascunho: readEditarForcaPublicado() ? false : true };
    if (id) body.atividade_id = id;

    const disciplinaId = body.disciplina_id != null ? parseInt(String(body.disciplina_id), 10) : 0;
    if (!disciplinaId || disciplinaId <= 0) {
      return {
        ok: false,
        reason: "sem_disciplina",
        message: "Para guardar na conta, escolha pelo menos uma disciplina no Passo 1 (dados básicos).",
      };
    }

    const { res, json } = await postCompleta(body);
    const ok = res.ok && json && json.success !== false;
    const aid =
      json?.data?.atividade_id ??
      json?.data?.id ??
      null;
    if (ok && aid) {
      window.mpCaSetRascunhoAtividadeId(aid);
      if (!getWizardToken()) {
        setWizardToken(newWizardToken());
      }
      try {
        sessionStorage.removeItem("mp_ca_conteudo_dirty");
      } catch (_) {}
    }
    return { ok, json, res, atividade_id: aid };
  };

  window.mpCaPublicarAtividadeNaConta = async function (buildPayload) {
    const builder = resolveBuilder(buildPayload);
    const payload = builder();
    const id = resolveAtividadeIdParaGravar();
    const body = { ...payload, eh_rascunho: false };
    if (id) body.atividade_id = id;

    const disciplinaId = body.disciplina_id != null ? parseInt(String(body.disciplina_id), 10) : 0;
    if (!disciplinaId || disciplinaId <= 0) {
      if (typeof window.caAlert === "function") {
        await window.caAlert(
          "Não consegui resolver a disciplina (Passo 1). Selecione pelo menos uma disciplina antes de publicar."
        );
      }
      return { ok: false, reason: "sem_disciplina" };
    }

    const { res, json } = await postCompleta(body);
    const ok = res.ok && json && json.success !== false;
    if (ok) {
      window.mpCaClearRascunhoAtividadeId();
      setWizardToken(newWizardToken());
      try {
        sessionStorage.removeItem("mp_ca_conteudo_dirty");
      } catch (_) {}
    }
    return { ok, json, res };
  };

  if (typeof document !== "undefined") {
    const runInit = function () {
      if (typeof window.mpCaInitWizardRascunhoContext === "function") {
        window.mpCaInitWizardRascunhoContext();
      }
    };
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", runInit);
    } else {
      runInit();
    }
  }
})();
