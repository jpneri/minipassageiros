void (async () => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  /** Bloqueia fecho por scroll “fantasma” logo após abrir lista (reflow / scroll anchoring). */
  let mpCaPickerShieldUntil = 0;
  function armMpCaPickerShield(ms = 550) {
    mpCaPickerShieldUntil = Date.now() + ms;
  }
  function mpCaPickerShieldActive() {
    return Date.now() < mpCaPickerShieldUntil;
  }

  const token = () => {
    const body = document.body;
    if (body && body.dataset && body.dataset.sessionApiToken) {
      const s = String(body.dataset.sessionApiToken).trim();
      if (s) return s;
    }
    return (
      localStorage.getItem("mini_passageiros_api_key") ||
      sessionStorage.getItem("mini_passageiros_api_key") ||
      localStorage.getItem("token") ||
      sessionStorage.getItem("token") ||
      ""
    );
  };

  /** Mesma base que o CRM (getApiUrl); definido em mp-ca-api-url.js quando disponível. */
  const mpCaApiUrl =
    typeof window.mpCaApiUrl === "function"
      ? window.mpCaApiUrl.bind(window)
      : (path) => {
          const p = path.startsWith("/") ? path : `/${path}`;
          return `${window.location.origin}/api/v1${p}`;
        };

  /** Evita `Promise.all` do perfil pendente indefinidamente (bloqueia «Próximo passo»). */
  function mpCaFetchSignal() {
    try {
      if (typeof AbortSignal !== "undefined" && typeof AbortSignal.timeout === "function") {
        return AbortSignal.timeout(25000);
      }
    } catch (_) {}
    return undefined;
  }

  /** Igual ao CRM: postApiFormData / postApiJson em mp-ca-api-url.js */
  const postForm =
    typeof window.mpCaPostApiFormData === "function"
      ? (path, formData) => window.mpCaPostApiFormData(path, formData)
      : async (path, formData) => {
          const headers = {};
          const t = token();
          if (t) headers.Authorization = `Bearer ${t}`;
          const res = await fetch(mpCaApiUrl(path), { method: "POST", headers, body: formData });
          const data = await res.json().catch(() => ({}));
          return { ok: res.ok && data && data.success === true, status: res.status, data };
        };
  const postJson =
    typeof window.mpCaPostApiJson === "function"
      ? (path, payload) => window.mpCaPostApiJson(path, payload)
      : async (path, payload) => {
          const headers = { "Content-Type": "application/json" };
          const t = token();
          if (t) headers.Authorization = `Bearer ${t}`;
          const res = await fetch(mpCaApiUrl(path), { method: "POST", headers, body: JSON.stringify(payload) });
          const data = await res.json().catch(() => ({}));
          return { ok: res.ok && data && data.success === true, status: res.status, data };
        };

  const editarId =
    document.body && document.body.dataset && document.body.dataset.editarAtividadeId
      ? String(document.body.dataset.editarAtividadeId).trim()
      : "";

  /** Nova atividade (?nova=1): limpar sessionStorage antes de qualquer hidratação (evita rascunho fantasma). */
  let mpCaSkipHydrateFromSession = false;
  try {
    const uNova = new URL(window.location.href);
    const hasResume = !!uNova.searchParams.get("resume");
    const isNova =
      !editarId &&
      !hasResume &&
      (uNova.searchParams.get("nova") === "1" || uNova.searchParams.get("nova") === "true");
    if (isNova) {
      if (typeof window.mpCaResetCriacaoAtividadeWizardStorage === "function") {
        window.mpCaResetCriacaoAtividadeWizardStorage();
      }
      mpCaSkipHydrateFromSession = true;
    }
  } catch (_) {}

  if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
    try {
      await window.mpCaHydrateEdicaoIfNeeded();
    } catch (_) {}
  }

  if (typeof window.mpCaResumeRascunhoIfNeeded === "function") {
    try {
      const resumeRedirecting = await window.mpCaResumeRascunhoIfNeeded();
      if (resumeRedirecting) return;
    } catch (_) {}
  }

  try {
    const u = new URL(window.location.href);
    if (!u.searchParams.get("resume") && !editarId) {
      const nova = u.searchParams.get("nova");
      if (nova === "1" || nova === "true") {
        u.searchParams.delete("nova");
        const qs = u.searchParams.toString();
        window.history.replaceState({}, "", u.pathname + (qs ? "?" + qs : ""));
      }
    }
  } catch (_) {}

  const desc = $("#ca_desc");
  const counter = $("#ca_desc_counter");
  if (desc && counter) {
    const update = () => {
      const n = (desc.value || "").length;
      counter.textContent = `${n}/150 characters`;
    };
    desc.addEventListener("input", update);
    update();
    desc.addEventListener("input", scheduleBasicoRealtimeSync, { passive: true });
  }

  const tituloInp = $("#ca_nome");
  tituloInp?.addEventListener("input", scheduleBasicoRealtimeSync, { passive: true });

  const temaSel = $("#ca_tema");
  temaSel?.addEventListener("change", scheduleBasicoRealtimeSync, { passive: true });

  const temaWrap = $("#ca_tema_wrap");
  const temaTrigger = $("#ca_tema_trigger");
  const temaDisplay = $("#ca_tema_display");
  const temaMenu = $("#ca_tema_menu");
  if (temaSel && temaWrap && temaTrigger && temaDisplay && temaMenu) {
    const syncTemaDisplay = () => {
      const v = String(temaSel.value || "").trim();
      const opt = Array.from(temaSel.options || []).find((o) => String(o.value) === v && !o.disabled);
      if (!v || !opt) {
        temaDisplay.textContent = "Selecione…";
        temaDisplay.classList.add("mp-ca-select__value--placeholder");
      } else {
        temaDisplay.textContent = (opt.textContent || "").trim() || v;
        temaDisplay.classList.remove("mp-ca-select__value--placeholder");
      }
    };
    const closeTemaMenu = () => {
      temaTrigger.setAttribute("aria-expanded", "false");
      temaWrap.classList.remove("is-open");
    };
    const openTemaMenu = () => {
      armMpCaPickerShield();
      temaTrigger.setAttribute("aria-expanded", "true");
      temaWrap.classList.add("is-open");
    };
    temaTrigger.addEventListener("click", (e) => {
      e.stopPropagation();
      if (temaWrap.classList.contains("is-open")) closeTemaMenu();
      else openTemaMenu();
    });
    temaWrap.addEventListener("click", (e) => e.stopPropagation());
    document.addEventListener(
      "click",
      (e) => {
        const el = e.target;
        if (!el || el.nodeType !== 1) return;
        if (temaWrap.contains(el)) return;
        closeTemaMenu();
      },
      { passive: true }
    );
    temaMenu.querySelectorAll(".mp-ca-suggest__item").forEach((btn) => {
      btn.addEventListener("mousedown", (e) => {
        if (e.pointerType !== "touch") e.preventDefault();
      });
      btn.addEventListener("click", () => {
        const val = String(btn.getAttribute("data-value") || "").trim();
        temaSel.value = val;
        temaSel.dispatchEvent(new Event("change", { bubbles: true }));
        syncTemaDisplay();
        closeTemaMenu();
        clearBasicoFieldErrorForTarget(temaTrigger);
      });
    });
    temaTrigger.addEventListener("keydown", (e) => {
      if (e.key === "Escape") closeTemaMenu();
    });
    syncTemaDisplay();
    window.mpCaSyncTemaDisplay = syncTemaDisplay;
  }

  // Remove tags (chips)
  document.addEventListener("click", (e) => {
    const btn = e.target && e.target.closest && e.target.closest(".mp-ca-tag__x");
    if (!btn) return;
    const tag = btn.closest(".mp-ca-tag");
    if (tag) tag.remove();
    const container = btn.closest(".mp-ca-tags__items");
    if (container) syncTagsPlaceholder(container);
    if (container && container.id === "ca_disc_items" && discInp) clearBasicoFieldErrorForTarget(discInp);
    if (container && container.id === "ca_ano_items" && anoInp) clearBasicoFieldErrorForTarget(anoInp);
    scheduleBasicoRealtimeSync();
  });

  // --- Recomendação via API (professor): disciplinas + anos letivos ---
  const discItems = $("#ca_disc_items");
  const anoItems = $("#ca_ano_items");
  const discInp = $("#ca_disc_inp");
  const anoInp = $("#ca_ano_inp");
  const discWrap = discInp ? discInp.closest(".mp-ca-tags") : null;
  const anoWrap = anoInp ? anoInp.closest(".mp-ca-tags") : null;

  // Como o input está invisível, clicar no “pillbox” deve focar e abrir sugestões.
  if (discWrap && discInp) {
    discWrap.addEventListener("click", (e) => {
      if (e.target && e.target.closest && e.target.closest(".mp-ca-tag__x")) return;
      discInp.focus({ preventScroll: true });
      discInp.dispatchEvent(new Event("input"));
    });
  }
  if (anoWrap && anoInp) {
    anoWrap.addEventListener("click", (e) => {
      if (e.target && e.target.closest && e.target.closest(".mp-ca-tag__x")) return;
      anoInp.focus({ preventScroll: true });
      anoInp.dispatchEvent(new Event("input"));
    });
  }

  function clearTags(container) {
    if (!container) return;
    container.innerHTML = "";
  }

  function syncTagsPlaceholder(container) {
    if (!container) return;
    const wrap = container.closest ? container.closest(".mp-ca-tags") : null;
    if (!wrap) return;
    const ph = wrap.querySelector(".mp-ca-tags__placeholder");
    if (!ph) return;
    const hasAny = $$(":scope > .mp-ca-tag", container).length > 0;
    wrap.classList.toggle("has-chips", hasAny);
    ph.style.display = "";
  }

  function addTag(container, label, id) {
    if (!container) return false;
    const key = id != null ? String(id) : "";
    if (key) {
      const exists = $$(":scope > .mp-ca-tag", container).some(
        (t) => String(t.getAttribute("data-id") || "") === key
      );
      if (exists) return false;
    }
    const span = document.createElement("span");
    span.className = "mp-ca-tag";
    if (id != null) span.setAttribute("data-id", String(id));
    span.innerHTML = `${label} <button type="button" class="mp-ca-tag__x" aria-label="Remover">×</button>`;
    container.appendChild(span);
    syncTagsPlaceholder(container);
    scheduleBasicoRealtimeSync();
    if (container.id === "ca_disc_items" && discInp) clearBasicoFieldErrorForTarget(discInp);
    if (container.id === "ca_ano_items" && anoInp) clearBasicoFieldErrorForTarget(anoInp);
    return true;
  }

  function scheduleBasicoRealtimeSync() {
    if (scheduleBasicoRealtimeSync._t) cancelAnimationFrame(scheduleBasicoRealtimeSync._t);
    scheduleBasicoRealtimeSync._t = requestAnimationFrame(() => {
      scheduleBasicoRealtimeSync._t = 0;
      try {
        const payload = buildBasicoPayloadCompat();
        sessionStorage.setItem("mp_ca_basico_payload", JSON.stringify(payload));
      } catch (_) {}
      try {
        document.dispatchEvent(new CustomEvent("mp-ca:basic-changed"));
      } catch (_) {}
    });
  }

  function buildBasicoPayloadCompat() {
    const titulo = ($("#ca_nome")?.value || "").trim();
    const tema = ($("#ca_tema")?.value || "").trim() || null;
    const descricao = ($("#ca_desc")?.value || "").trim() || null;

    const discIds = selectedIdsFromTags("#ca_disc_items");
    const anoIds = selectedIdsFromTags("#ca_ano_items");

    const disciplinas = getTagTexts("#ca_disc_items");
    const anos = getTagTexts("#ca_ano_items");

    const guiaoUrl = ($("#ca_guiao_url")?.value || "").trim();
    const guiaoRepoId =
      mpCaGuiaoUploadRef.id > 0
        ? mpCaGuiaoUploadRef.id
        : (() => {
            const m = guiaoUrl.match(/(?:crm\/)?anexos\/arquivo\/(\d+)/i);
            if (!m || !m[1]) return 0;
            const n = parseInt(m[1], 10);
            return Number.isInteger(n) && n > 0 ? n : 0;
          })();

    const links = (() => {
      const out = [];
      const rows = document.getElementById("ca_links_rows");
      if (!rows) return out;
      $$(".mp-ca-link-row", rows).forEach((row, idx) => {
        const nome = ($('input[name="anexo_nome[]"]', row)?.value || "").trim();
        const url = ($('input[name="anexo_url[]"]', row)?.value || "").trim();
        if (!nome && !url) return;
        out.push({ titulo: nome || null, url, ordem: idx });
      });
      // filtra urls vazias
      return out.filter((x) => String(x.url || "").trim() !== "");
    })();

    return {
      // compat CRM / criacaoAtividadeApiCriarAtividade
      titulo,
      subtitulo: null,
      descricao,
      tema,
      disciplina_id: discIds[0] || null,
      ano_letivo_id: anoIds[0] || null,
      professor_id: usuarioIdBody() || null,
      // imagem de destaque (mesma semântica do CRM)
      miniatura_atividade: mpCaMiniaturaUploadRef.url || null,
      imagem_conteudo: null,
      // Por padrão, NÃO exibir o hero de imagem do conteúdo (evita o placeholder "IMAGEM CONTEÚDO").
      exibir_destaque_imagem_conteudo: 0,
      // links (novo): gravados na tabela atividades_links via proxy CRM
      links,
      // anexos (mesma semântica do CRM): guia/ PDF principal quando vier do repositório
      anexos_ids: guiaoRepoId > 0 ? [guiaoRepoId] : [],
      anexo_principal_repo_id: guiaoRepoId > 0 ? guiaoRepoId : null,
      anexos_urls: guiaoUrl ? [guiaoUrl] : [],
      // extensões (multi)
      disciplina_ids: discIds,
      ano_letivo_ids: anoIds,
      _ui: {
        disciplinas,
        anos,
        disciplina_nome: disciplinas[0] || null,
        guiao_url: guiaoUrl || null,
        guiao_nome_ficheiro: mpCaGuiaoUploadRef.nomeArquivo || null,
      },
    };
  }

  async function fetchMe() {
    const t = token();
    if (!t) return null;
    let res;
    try {
      res = await fetch(mpCaApiUrl("/auth/me"), {
        headers: { Accept: "application/json", Authorization: `Bearer ${t}` },
        signal: mpCaFetchSignal(),
      });
    } catch (_) {
      return null;
    }
    const body = await res.json().catch(() => ({}));
    if (!res.ok || !body.success) return null;
    return body.data || null;
  }

  async function fetchAnosLetivos() {
    const t = token();
    const headers = { Accept: "application/json" };
    if (t) headers.Authorization = `Bearer ${t}`;
    let res;
    try {
      res = await fetch(mpCaApiUrl("/anos-letivos"), { headers, signal: mpCaFetchSignal() });
    } catch (_) {
      return [];
    }
    const body = await res.json().catch(() => ({}));
    const list = body?.data?.anos_letivos;
    return Array.isArray(list) ? list : [];
  }

  function mapById(list) {
    const m = new Map();
    (Array.isArray(list) ? list : []).forEach((x) => {
      const id = x?.id != null ? parseInt(String(x.id), 10) : 0;
      if (!Number.isFinite(id) || id <= 0) return;
      m.set(id, x);
    });
    return m;
  }

  /** Pares (disciplina, ano) a partir de perfis_professores em /auth/me */
  function parseVinculoPairs(rows) {
    const pairs = [];
    const seen = new Set();
    let work = rows;
    // tolera `vinculos` vindo como string JSON
    if (typeof work === "string") {
      try {
        work = JSON.parse(work);
      } catch (_) {
        work = null;
      }
    }
    // tolera `vinculos` vindo como objeto com chaves numéricas
    if (work && !Array.isArray(work) && typeof work === "object") {
      work = Object.values(work);
    }
    if (!Array.isArray(work)) return pairs;
    for (const r of work) {
      const discRaw =
        r?.disciplinas_ensinadas ??
        r?.disciplina_id ??
        r?.id_materia ??
        r?.materia_id ??
        r?.disciplina ??
        null;
      const anoRaw =
        r?.ano_letivo ??
        r?.ano_letivo_id ??
        r?.ano ??
        r?.ano_id ??
        null;
      const discId = discRaw != null ? parseInt(String(discRaw), 10) : 0;
      const anoId = anoRaw != null ? parseInt(String(anoRaw), 10) : 0;
      if (!Number.isFinite(discId) || discId <= 0 || !Number.isFinite(anoId) || anoId <= 0) continue;
      const key = `${discId}-${anoId}`;
      if (seen.has(key)) continue;
      seen.add(key);
      pairs.push({ discId, anoId });
    }
    return pairs;
  }

  function intersectSets(sets) {
    if (!sets.length) return new Set();
    const [first, ...rest] = sets;
    const out = new Set();
    for (const x of first) {
      if (rest.every((s) => s.has(x))) out.add(x);
    }
    return out;
  }

  function formatAnoLetivoLabel(raw) {
    const s = String(raw || "")
      .trim()
      .replace(/\u00a0/g, " ");
    // «2a», «2 a», «2ª», «2º» (sem a palavra ano)
    const mShort = s.match(/^(\d{1,2})\s*[ªºaA]?\s*$/);
    const mAnoWord = s.match(/^(\d{1,2})\s*º?\s*ano$/i);
    const n = mShort ? parseInt(mShort[1], 10) : mAnoWord ? parseInt(mAnoWord[1], 10) : 0;
    if (Number.isFinite(n) && n > 0) return `${n}º ano`;
    return s || "Ano";
  }

  function selectedIdsFromTags(containerSel) {
    const el = $(containerSel);
    if (!el) return [];
    return $$(":scope > .mp-ca-tag", el)
      .map((t) => parseInt(String(t.getAttribute("data-id") || ""), 10))
      .filter((n) => Number.isFinite(n) && n > 0);
  }

  function ensureSuggestBox(afterEl, anchorEl) {
    if (!afterEl) return null;
    const id = `${afterEl.id || "inp"}_suggest`;
    let box = document.getElementById(id);
    if (box) {
      try {
        afterEl._mpSuggestBox = box;
        afterEl._mpSuggestAnchor = anchorEl || afterEl.closest(".mp-ca-tags");
      } catch (_) {}
      return box;
    }
    box = document.createElement("div");
    box.id = id;
    box.className = "mp-ca-suggest";
    afterEl.insertAdjacentElement("afterend", box);
    try {
      afterEl._mpSuggestBox = box;
      afterEl._mpSuggestAnchor = anchorEl || afterEl.closest(".mp-ca-tags");
    } catch (_) {}
    return box;
  }

  function positionMpCaSuggestPortal(box, anchor) {
    if (!box || !anchor) return;
    const rect = anchor.getBoundingClientRect();
    box.style.position = "fixed";
    box.style.left = Math.round(rect.left) + "px";
    box.style.top = Math.round(rect.bottom + 6) + "px";
    box.style.width = Math.round(rect.width) + "px";
    box.style.minWidth = Math.round(rect.width) + "px";
    box.style.right = "auto";
    box.style.zIndex = "2147483000";
  }

  function mountMpCaSuggestPortal(box, anchor) {
    if (!box || !anchor) return;
    if (box.parentElement !== document.body) {
      document.body.appendChild(box);
    }
    box.classList.add("mp-ca-suggest--portaled");
    positionMpCaSuggestPortal(box, anchor);
  }

  function repositionOpenMpCaSuggests() {
    [discInp, anoInp].forEach((inp) => {
      if (!inp) return;
      const box = inp._mpSuggestBox;
      if (!box || box.style.display === "none") return;
      const anchor = inp._mpSuggestAnchor;
      if (anchor) positionMpCaSuggestPortal(box, anchor);
    });
  }

  function hideSuggestForInput(inp) {
    if (!inp) return;
    const box = inp._mpSuggestBox || document.getElementById(`${inp.id || "inp"}_suggest`);
    if (box) {
      box.style.display = "none";
      box.classList.remove("mp-ca-suggest--portaled");
      box.style.position = "";
      box.style.left = "";
      box.style.top = "";
      box.style.width = "";
      box.style.minWidth = "";
      box.style.zIndex = "";
    }
  }

  function renderSuggest(box, items, onPick, anchor) {
    if (!box) return;
    box.innerHTML = "";
    if (!items.length) {
      const empty = document.createElement("button");
      empty.type = "button";
      empty.className = "mp-ca-suggest__item mp-ca-suggest__item--empty";
      empty.textContent = "Nenhuma opção disponível para a seleção atual.";
      empty.disabled = true;
      box.appendChild(empty);
      box.style.display = "block";
      if (anchor) mountMpCaSuggestPortal(box, anchor);
      armMpCaPickerShield();
      return;
    }
    items.slice(0, 8).forEach((it) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "mp-ca-suggest__item";
      btn.textContent = it.label;
      btn.tabIndex = -1;
      const pick = () => {
        onPick(it);
      };
      // Desktop: mousedown preventDefault evita blur no input antes do click.
      // Tablet/toque: NÃO bloquear touch — senão o click não dispara (Safari/Chrome).
      btn.addEventListener("mousedown", (e) => {
        if (e.button !== 0) return;
        if (e.pointerType === "touch") return;
        e.preventDefault();
      });
      btn.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();
        pick();
      });
      box.appendChild(btn);
    });
    box.style.display = "block";
    if (anchor) mountMpCaSuggestPortal(box, anchor);
    armMpCaPickerShield();
  }

  function wireAutocomplete(inp, getList, onPick, anchorEl) {
    const anchor = anchorEl || (inp && inp.closest ? inp.closest(".mp-ca-tags") : null);
    const box = ensureSuggestBox(inp, anchor);
    const close = () => {
      if (box) box.style.display = "none";
    };
    let blurCloseTimer = 0;
    const cancelBlurClose = () => {
      if (blurCloseTimer) {
        window.clearTimeout(blurCloseTimer);
        blurCloseTimer = 0;
      }
    };
    const scheduleCloseFromBlur = () => {
      cancelBlurClose();
      blurCloseTimer = window.setTimeout(() => {
        blurCloseTimer = 0;
        // Clicar outra vez na «pillbox» (Disciplina/Ano) faz blur no mousedown e foco no click;
        // sem este teste o timer fechava a lista mesmo com o input novamente focado.
        const ae = document.activeElement;
        if (ae === inp || (box && ae && typeof ae.closest === "function" && box.contains(ae))) return;
        close();
      }, 320);
    };
    inp?.addEventListener("focusin", () => {
      cancelBlurClose();
    });
    inp?.addEventListener("input", () => {
      const q = String(inp.value || "").trim().toLowerCase();
      const list = getList();
      const filtered = q
        ? list.filter((x) => x.label.toLowerCase().includes(q))
        : list;
      renderSuggest(box, filtered, (it) => {
        cancelBlurClose();
        onPick(it);
        inp.value = "";
        close();
        requestAnimationFrame(() => inp.focus({ preventScroll: true }));
      }, anchor);
    });
    // Mostra sugestões apenas quando o utilizador clica no campo (evita aparecer “do nada”)
    inp?.addEventListener("click", () => inp.dispatchEvent(new Event("input")));
    inp?.addEventListener("focusout", (e) => {
      const rt = e.relatedTarget;
      if (rt && box && typeof rt.closest === "function" && (box.contains(rt) || rt.closest(".mp-ca-suggest"))) {
        return;
      }
      scheduleCloseFromBlur();
    });
    inp?.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        e.preventDefault();
        const q = String(inp.value || "").trim().toLowerCase();
        const list = getList();
        const first = list.find((x) => x.label.toLowerCase() === q) || list.find((x) => x.label.toLowerCase().includes(q));
        if (first) {
          cancelBlurClose();
          onPick(first);
          inp.value = "";
          close();
          requestAnimationFrame(() => inp.focus({ preventScroll: true }));
        }
      }
    });
  }

  /** Fecha listas ao scroll no painel (tablet/desktop); não fecha ao scroll dentro da própria lista. */
  function closeMpCaBasicoPickersOnScroll(ev) {
    if (mpCaPickerShieldActive()) return;
    const t = ev.target;
    if (t && t.nodeType === 1 && typeof t.closest === "function") {
      if (t.closest(".mp-ca-suggest")) return;
      if (t.closest(".mp-ca-select")) return;
      if (t.closest(".mp-ca-tags")) {
        repositionOpenMpCaSuggests();
        return;
      }
    }
    hideSuggestForInput(document.getElementById("ca_disc_inp"));
    hideSuggestForInput(document.getElementById("ca_ano_inp"));
    const tw = document.getElementById("ca_tema_wrap");
    const tr = document.getElementById("ca_tema_trigger");
    if (tw?.classList.contains("is-open")) {
      tw.classList.remove("is-open");
      tr?.setAttribute("aria-expanded", "false");
    }
  }
  document.addEventListener("scroll", closeMpCaBasicoPickersOnScroll, true);
  window.addEventListener("resize", repositionOpenMpCaSuggests);

  // Mesma lógica do CRM: referência do upload para repositório (anexos_repositorio)
  const mpCaMiniaturaUploadRef = { id: 0, url: "" };
  const mpCaGuiaoUploadRef = { id: 0, url: "", nomeArquivo: "" };

  /** Pares permitidos pelo perfil (`perfis_professores`); vazio ⇒ sem validação/filtro por vínculo */
  let mpCaVinculoKeys = new Set();
  let mpCaPerfilBasicLoaded = false;
  let mpCaUserType = "";
  let mpCaVinculoPairs = [];

  (async () => {
    try {
      if (!discItems || !anoItems) return;

      // limpa exemplos hardcoded do template
      clearTags(discItems);
      clearTags(anoItems);
      syncTagsPlaceholder(discItems);
      syncTagsPlaceholder(anoItems);

      const [me, disciplinas, anos] = await Promise.all([fetchMe(), fetchDisciplinas(), fetchAnosLetivos()]);
      mpCaUserType = String(me?.user?.tipo_usuario || "").toLowerCase();
    const discById = mapById(disciplinas);
    const anoById = mapById(anos);

      mpCaVinculoPairs = parseVinculoPairs(me?.profile?.vinculos);
      const vPairs = mpCaVinculoPairs;
      mpCaVinculoKeys = new Set(mpCaVinculoPairs.map((p) => `${p.discId}-${p.anoId}`));
    const hasVinculoRules = mpCaVinculoKeys.size > 0;

    try {
      const byDisc = {};
      for (const p of vPairs) {
        const dNome = discById.get(p.discId)?.nome || `#${p.discId}`;
        const aNome = anoById.get(p.anoId)?.nome || `#${p.anoId}`;
        (byDisc[dNome] = byDisc[dNome] || []).push(aNome);
      }
      console.groupCollapsed("[mp-ca] Congruência do professor (vínculos)");
      console.log("user_type:", mpCaUserType || "(desconhecido)");
      console.log("user_id:", me?.user?.id);
      console.log("hasVinculoRules:", hasVinculoRules, "pares:", vPairs.length);
      console.log("perfis_professores → disciplina → anos:", byDisc);
      console.log("RAW me.profile:", me?.profile);
      console.log("RAW me.profile.vinculos:", me?.profile?.vinculos);
      if (mpCaUserType === "professor" && !hasVinculoRules) {
        console.warn(
          "[mp-ca] Professor sem vínculos válidos em /auth/me → não dá para garantir congruência. Verifique perfis_professores."
        );
      }
      console.groupEnd();
    } catch (_) {}

    // Sem pré-seleção: disciplina e ano ficam vazios até o utilizador escolher (vínculos só filtram sugestões).

    const discList = Array.from(discById.values()).map((d) => ({
      id: d.id,
      label: String(d.nome || ""),
    }));
    const anoList = Array.from(anoById.values()).map((a) => ({
      id: a.id,
      label: formatAnoLetivoLabel(a.nome || ""),
    }));

    function anoIdsAllowedForSelectedDiscs() {
      if (!hasVinculoRules) return null;
      const discSel = selectedIdsFromTags("#ca_disc_items");
      const allAnos = [...new Set(vPairs.map((p) => p.anoId))];
      if (!discSel.length) return new Set(allAnos);
      const sets = discSel.map((d) => {
        const s = new Set();
        vPairs.forEach((p) => {
          if (p.discId === d) s.add(p.anoId);
        });
        return s;
      });
      return intersectSets(sets);
    }

    function discIdsAllowedForSelectedAnos() {
      if (!hasVinculoRules) return null;
      const anoSel = selectedIdsFromTags("#ca_ano_items");
      const allDiscs = [...new Set(vPairs.map((p) => p.discId))];
      if (!anoSel.length) return new Set(allDiscs);
      const ok = new Set();
      for (const d of allDiscs) {
        let pass = true;
        for (const a of anoSel) {
          if (!mpCaVinculoKeys.has(`${d}-${a}`)) {
            pass = false;
            break;
          }
        }
        if (pass) ok.add(d);
      }
      return ok;
    }

    function pruneTags(containerEl, allowedSet) {
      if (!containerEl || !allowedSet) return;
      const tags = $$(":scope > .mp-ca-tag", containerEl);
      tags.forEach((t) => {
        const id = parseInt(String(t.getAttribute("data-id") || ""), 10);
        if (!Number.isFinite(id) || id <= 0) return;
        if (!allowedSet.has(id)) t.remove();
      });
    }

    function pruneByCurrentSelection() {
      if (!hasVinculoRules) return;
      const allowedAnos = anoIdsAllowedForSelectedDiscs();
      const allowedDiscs = discIdsAllowedForSelectedAnos();
      // Se já existe seleção do outro lado, remove incompatíveis imediatamente.
      if (selectedIdsFromTags("#ca_disc_items").length) pruneTags(anoItems, allowedAnos);
      if (selectedIdsFromTags("#ca_ano_items").length) pruneTags(discItems, allowedDiscs);
    }

    wireAutocomplete(
      discInp,
      () => {
        const allowed = discIdsAllowedForSelectedAnos();
        return allowed ? discList.filter((x) => allowed.has(x.id)) : discList;
      },
      (it) => {
        addTag(discItems, it.label, it.id);
        pruneByCurrentSelection();
        hideSuggestForInput(anoInp);
      },
      discWrap
    );
    wireAutocomplete(
      anoInp,
      () => {
        const allowed = anoIdsAllowedForSelectedDiscs();
        return allowed ? anoList.filter((x) => allowed.has(x.id)) : anoList;
      },
      (it) => {
        addTag(anoItems, it.label, it.id);
        pruneByCurrentSelection();
        hideSuggestForInput(discInp);
      },
      anoWrap
    );
    } catch (loadErr) {
      console.error("[mp-ca] Erro ao carregar disciplinas/anos:", loadErr);
      wireAutocomplete(
        discInp,
        () => [],
        (it) => {
          addTag(discItems, it.label, it.id);
        },
        discWrap
      );
      wireAutocomplete(
        anoInp,
        () => [],
        (it) => {
          addTag(anoItems, it.label, it.id);
        },
        anoWrap
      );
    } finally {
      mpCaPerfilBasicLoaded = true;
      try {
        if (mpCaSkipHydrateFromSession) {
          mpCaClearBasicoFormDom();
        } else {
          mpCaTryHydrateBasicoFromSession();
        }
      } catch (_) {}
      scheduleBasicoRealtimeSync();
    }
  })();

  // Add link rows
  const rows = $("#ca_links_rows");
  const btnAdd = $("#ca_add_link");
  const makeRow = () => {
    const wrap = document.createElement("div");
    wrap.className = "mp-ca-link-row";
    wrap.innerHTML = `
      <input class="mp-ca-input mp-ca-link-input mp-ca-link-input--nome" placeholder="Ex. Linhas de autocarro" name="anexo_nome[]">
      <input class="mp-ca-input mp-ca-link-input mp-ca-link-input--url" placeholder="https://" name="anexo_url[]">
      <button type="button" class="mp-ca-trash" title="Remover" aria-label="Remover link">
        <i class="fa-regular fa-trash-can"></i>
      </button>
    `;
    return wrap;
  };

  function mpCaClearBasicoFormDom() {
    const nomeEl = $("#ca_nome");
    const descEl = $("#ca_desc");
    const temaEl = $("#ca_tema");
    if (nomeEl) nomeEl.value = "";
    if (descEl) descEl.value = "";
    const ctr = $("#ca_desc_counter");
    if (ctr && descEl) ctr.textContent = "0/150 characters";
    if (temaEl) {
      temaEl.value = "";
      if (typeof window.mpCaSyncTemaDisplay === "function") window.mpCaSyncTemaDisplay();
    }
    clearTags(discItems);
    clearTags(anoItems);
    syncTagsPlaceholder(discItems);
    syncTagsPlaceholder(anoItems);
    const linkRowsEl = $("#ca_links_rows");
    if (linkRowsEl) {
      $$(".mp-ca-link-row", linkRowsEl).forEach((r) => r.remove());
      linkRowsEl.appendChild(makeRow());
    }
    const gh = $("#ca_guiao_url");
    const gd = $("#ca_guiao_display");
    if (gh) gh.value = "";
    if (gd) gd.value = "";
    const fileImg = $("#ca_img");
    if (fileImg) fileImg.value = "";
    const previewImg = $("#ca_img_preview_img");
    const previewWrap = $("#ca_img_preview_wrap");
    const previewEmpty = $("#ca_img_preview_empty");
    const previewActions = $("#ca_img_preview_actions");
    if (previewImg) {
      previewImg.removeAttribute("src");
      previewImg.style.display = "none";
    }
    if (previewEmpty) previewEmpty.style.display = "";
    if (previewActions) previewActions.hidden = true;
    if (previewWrap) previewWrap.classList.remove("is-visible");
    mpCaMiniaturaUploadRef.id = 0;
    mpCaMiniaturaUploadRef.url = "";
    mpCaGuiaoUploadRef.id = 0;
    mpCaGuiaoUploadRef.url = "";
    mpCaGuiaoUploadRef.nomeArquivo = "";
  }

  /** Restaura o formulário do Passo 1 a partir de `mp_ca_basico_payload` (rascunho / mega seed). */
  function mpCaTryHydrateBasicoFromSession() {
    if (mpCaSkipHydrateFromSession) return;
    if (!document.getElementById("form-ca-basico")) return;
    let stored = null;
    try {
      stored = JSON.parse(sessionStorage.getItem("mp_ca_basico_payload") || "null");
    } catch (_) {
      stored = null;
    }
    if (!stored || typeof stored !== "object") return;

    const titulo = String(stored.titulo || "").trim();
    const descStr = stored.descricao != null ? String(stored.descricao).trim() : "";
    const temaStr = stored.tema != null ? String(stored.tema).trim() : "";
    const hasDisc = Array.isArray(stored.disciplina_ids) && stored.disciplina_ids.length > 0;
    const hasAnos = Array.isArray(stored.ano_letivo_ids) && stored.ano_letivo_ids.length > 0;
    const hasLinks = Array.isArray(stored.links) && stored.links.length > 0;
    const hasGuiao =
      String(stored._ui?.guiao_url || "").trim() !== "" ||
      (Array.isArray(stored.anexos_urls) && String(stored.anexos_urls[0] || "").trim() !== "");
    if (!titulo && !descStr && !temaStr && !hasDisc && !hasAnos && !hasLinks && !hasGuiao) return;

    const nomeEl = $("#ca_nome");
    if (nomeEl && titulo) nomeEl.value = titulo;

    const descEl = $("#ca_desc");
    if (descEl && stored.descricao != null) descEl.value = descStr;
    const ctr = $("#ca_desc_counter");
    if (ctr && descEl) ctr.textContent = `${(descEl.value || "").length}/150 characters`;

    const temaEl = $("#ca_tema");
    if (temaEl && temaStr) {
      temaEl.value = temaStr;
      if (typeof window.mpCaSyncTemaDisplay === "function") window.mpCaSyncTemaDisplay();
      else temaEl.dispatchEvent(new Event("change", { bubbles: true }));
    }

    if (discItems) {
      clearTags(discItems);
      const ids = Array.isArray(stored.disciplina_ids) ? stored.disciplina_ids : [];
      const labs = Array.isArray(stored._ui?.disciplinas) ? stored._ui.disciplinas : [];
      ids.forEach((id, i) => {
        const nid = id != null ? parseInt(String(id), 10) : 0;
        if (!Number.isFinite(nid) || nid <= 0) return;
        const label = labs[i] != null && String(labs[i]).trim() ? String(labs[i]).trim() : `Disciplina ${nid}`;
        addTag(discItems, label, nid);
      });
      syncTagsPlaceholder(discItems);
    }

    if (anoItems) {
      clearTags(anoItems);
      const ids = Array.isArray(stored.ano_letivo_ids) ? stored.ano_letivo_ids : [];
      const labs = Array.isArray(stored._ui?.anos) ? stored._ui.anos : [];
      ids.forEach((id, i) => {
        const nid = id != null ? parseInt(String(id), 10) : 0;
        if (!Number.isFinite(nid) || nid <= 0) return;
        const rawLab =
          labs[i] != null && String(labs[i]).trim() ? String(labs[i]).trim() : "";
        const label = rawLab ? formatAnoLetivoLabel(rawLab) : formatAnoLetivoLabel(`Ano ${nid}`);
        addTag(anoItems, label, nid);
      });
      syncTagsPlaceholder(anoItems);
    }

    const linkRows = $("#ca_links_rows");
    if (linkRows && Array.isArray(stored.links)) {
      $$(".mp-ca-link-row", linkRows).forEach((r) => r.remove());
      if (!stored.links.length) {
        linkRows.appendChild(makeRow());
      } else {
        stored.links.forEach((lnk) => {
          linkRows.appendChild(makeRow());
          const row = linkRows.lastElementChild;
          const ins = $$("input", row);
          if (ins[0]) ins[0].value = lnk.titulo != null ? String(lnk.titulo) : "";
          if (ins[1]) ins[1].value = lnk.url != null ? String(lnk.url) : "";
        });
      }
    }

    const gh = $("#ca_guiao_url");
    const gd = $("#ca_guiao_display");
    const gUrl = String(stored._ui?.guiao_url || (Array.isArray(stored.anexos_urls) ? stored.anexos_urls[0] : "") || "").trim();
    if (gh && gUrl) {
      gh.value = gUrl;
      const nomeGuiao = String(stored._ui?.guiao_nome_ficheiro || "").trim();
      if (gd) {
        if (nomeGuiao) gd.value = nomeGuiao;
        else {
          try {
            gd.value = `Link · ${new URL(gUrl).hostname}`;
          } catch (_) {
            gd.value = "Link do guião";
          }
        }
      }
    }

    nomeEl?.dispatchEvent(new Event("input", { bubbles: true }));
    descEl?.dispatchEvent(new Event("input", { bubbles: true }));
    scheduleBasicoRealtimeSync();
  }

  try {
    window.mpCaTryHydrateBasicoFromSession = mpCaTryHydrateBasicoFromSession;
  } catch (_) {}

  if (editarId) {
    try {
      mpCaTryHydrateBasicoFromSession();
    } catch (_) {}
  }

  if (btnAdd && rows) {
    btnAdd.addEventListener("click", () => {
      rows.appendChild(makeRow());
      scheduleBasicoRealtimeSync();
    });
  }

  // Remove link rows
  document.addEventListener("click", (e) => {
    const trash = e.target && e.target.closest && e.target.closest(".mp-ca-trash");
    if (!trash) return;
    const row = trash.closest(".mp-ca-link-row");
    if (!row) return;

    const allRows = rows ? $$(".mp-ca-link-row", rows) : [];
    if (allRows.length <= 1) {
      // se for a última, só limpa
      $$("input", row).forEach((inp) => (inp.value = ""));
      scheduleBasicoRealtimeSync();
      return;
    }
    row.remove();
    scheduleBasicoRealtimeSync();
  });

  rows?.addEventListener(
    "input",
    (e) => {
      const t = e && e.target;
      if (!t) return;
      if (t.matches && (t.matches('input[name="anexo_nome[]"]') || t.matches('input[name="anexo_url[]"]'))) {
        scheduleBasicoRealtimeSync();
      }
    },
    { passive: true }
  );

  // Também atualiza ao vivo no teclado (alguns browsers podem falhar no input em certas IMEs)
  rows?.addEventListener(
    "keyup",
    (e) => {
      const t = e && e.target;
      if (!t) return;
      if (t.matches && (t.matches('input[name="anexo_nome[]"]') || t.matches('input[name="anexo_url[]"]'))) {
        scheduleBasicoRealtimeSync();
      }
    },
    { passive: true }
  );

  // Alguns browsers só disparam `change` (auto-preenchimento / mobile)
  rows?.addEventListener(
    "change",
    (e) => {
      const t = e && e.target;
      if (!t) return;
      if (t.matches && (t.matches('input[name="anexo_nome[]"]') || t.matches('input[name="anexo_url[]"]'))) {
        scheduleBasicoRealtimeSync();
      }
    },
    { passive: true }
  );

  // Upload feedback (nome do arquivo)
  const file = $("#ca_img");
  const upload = $(".mp-ca-upload");
  if (file && upload) {
    const title = $(".mp-ca-upload__title", upload);
    const previewWrap = $("#ca_img_preview_wrap");
    const previewImg = $("#ca_img_preview_img");
    const previewEmpty = $("#ca_img_preview_empty");
    const previewActions = $("#ca_img_preview_actions");
    const removeBtn = $("#ca_img_remove");
    const setStatus = (text) => {
      if (title) title.textContent = text;
    };
    const setPreviewUrl = (url) => {
      if (!previewImg || !previewEmpty) return;
      const u = String(url || "").trim();
      if (!u) {
        previewImg.removeAttribute("src");
        previewImg.style.display = "none";
        previewEmpty.style.display = "";
        if (previewActions) previewActions.hidden = true;
        if (previewWrap) previewWrap.classList.remove("is-visible");
        return;
      }
      previewImg.src = u;
      previewImg.style.display = "block";
      previewEmpty.style.display = "none";
      if (previewActions) previewActions.hidden = false;
      if (previewWrap) previewWrap.classList.add("is-visible");
      previewImg.onerror = () => {
        previewImg.style.display = "none";
        previewEmpty.style.display = "";
        if (previewActions) previewActions.hidden = true;
        if (previewWrap) previewWrap.classList.remove("is-visible");
      };
    };
    const hasToken = () => !!String(token() || "").trim();
    const syncRefFromUrl = (urlStr) => {
      const u = String(urlStr || "").trim();
      mpCaMiniaturaUploadRef.url = u;
      mpCaMiniaturaUploadRef.id = 0;
      const m = u.match(/(?:crm\/)?anexos\/arquivo\/(\d+)/i);
      if (m && m[1]) {
        const n = parseInt(m[1], 10);
        if (Number.isInteger(n) && n > 0) mpCaMiniaturaUploadRef.id = n;
      }
    };
    const maybeRemoveOld = async () => {
      syncRefFromUrl(mpCaMiniaturaUploadRef.url);
      const id = Number(mpCaMiniaturaUploadRef.id || 0);
      const url = String(mpCaMiniaturaUploadRef.url || "").trim();
      if (!id && !/anexos\/arquivo\/\d+/i.test(url)) return;
      try {
        await postJson("/crm/anexos/remover", { id: id > 0 ? id : null, url_arquivo: url || null });
      } catch (_) {}
      mpCaMiniaturaUploadRef.id = 0;
      mpCaMiniaturaUploadRef.url = "";
      setPreviewUrl("");
    };

    /** Remove imagem de destaque (API + estado local + pré-visualização). */
    const clearFeaturedImage = async () => {
      const f = file.files && file.files[0];
      if (f && f.__localPreviewUrl) {
        try {
          URL.revokeObjectURL(f.__localPreviewUrl);
        } catch (_) {}
        try {
          delete f.__localPreviewUrl;
        } catch (_) {}
      }
      file.value = "";
      syncRefFromUrl(mpCaMiniaturaUploadRef.url);
      const id = Number(mpCaMiniaturaUploadRef.id || 0);
      const url = String(mpCaMiniaturaUploadRef.url || "").trim();
      if (id > 0 || /anexos\/arquivo\/\d+/i.test(url)) {
        try {
          await postJson("/crm/anexos/remover", { id: id > 0 ? id : null, url_arquivo: url || null });
        } catch (_) {}
      }
      mpCaMiniaturaUploadRef.id = 0;
      mpCaMiniaturaUploadRef.url = "";
      setPreviewUrl("");
      setStatus("Clique para carregar uma imagem");
      scheduleBasicoRealtimeSync();
    };
    removeBtn?.addEventListener("click", () => {
      void clearFeaturedImage();
    });

    // Criação nova: não re-hidratar miniatura do sessionStorage (evita “fantasmas” de sessões antigas).
    // Edição de atividade existente: mostrar a miniatura já guardada na conta.
    try {
      const stored = JSON.parse(sessionStorage.getItem("mp_ca_basico_payload") || "null");
      if (stored && typeof stored === "object") {
        if (editarId) {
          const mu = String(stored.miniatura_atividade || "").trim();
          if (mu) {
            syncRefFromUrl(mu);
            setPreviewUrl(mu);
          }
        } else {
          if (stored.miniatura_atividade) stored.miniatura_atividade = null;
          mpCaMiniaturaUploadRef.id = 0;
          mpCaMiniaturaUploadRef.url = "";
          setPreviewUrl("");
          sessionStorage.setItem("mp_ca_basico_payload", JSON.stringify(stored));
          try {
            document.dispatchEvent(new CustomEvent("mp-ca:basic-changed"));
          } catch (_) {}
        }
      }
    } catch (_) {}

    file.addEventListener("change", () => {
      void (async () => {
        const f = file.files && file.files[0];
        if (!f) {
          await maybeRemoveOld();
          setStatus("Clique para carregar uma imagem");
          scheduleBasicoRealtimeSync();
          return;
        }
        if (!hasToken()) {
          setStatus("Sessão expirada. Inicie sessão novamente para enviar.");
          return;
        }
        setStatus("Enviando imagem…");
        try {
          // mesma funcionalidade do CRM: upload imediato para anexos_repositorio e preenchimento por URL
          await maybeRemoveOld();
          // preview local imediato
          try {
            if (!f.__localPreviewUrl) f.__localPreviewUrl = URL.createObjectURL(f);
            setPreviewUrl(f.__localPreviewUrl);
          } catch (_) {}
          const fd = new FormData();
          fd.append("arquivo", f);
          const r = await postForm("/crm/anexos/upload", fd);
          if (!r.ok) {
            const msg = r.data?.message || `Falha no upload (HTTP ${r.status})`;
            setStatus(msg);
            return;
          }
          const urlArquivo = String(r.data?.data?.url_arquivo || r.data?.data?.caminho_arquivo || "").trim();
          const idArquivo = Number(r.data?.data?.id || 0);
          if (!urlArquivo) {
            setStatus("API não retornou URL da imagem.");
            return;
          }
          mpCaMiniaturaUploadRef.url = urlArquivo;
          mpCaMiniaturaUploadRef.id = Number.isFinite(idArquivo) && idArquivo > 0 ? idArquivo : 0;
          setStatus(`Selecionado: ${f.name}`);
          setPreviewUrl(urlArquivo);
          scheduleBasicoRealtimeSync();
        } catch (e) {
          setStatus(`Erro ao enviar: ${e && e.message ? e.message : String(e)}`);
        }
      })();
    });
  }

  // Guião: link OU upload (mesma funcionalidade do CRM: /crm/anexos/upload)
  const guiaoUrlHidden = $("#ca_guiao_url");
  const guiaoDisplayInp = $("#ca_guiao_display");
  const guiaoFileInp = $("#ca_guiao_file");
  const guiaoUploadLbl = $("#ca_guiao_upload_lbl");
  const guiaoRemoveBtn = $("#ca_guiao_remove");
  const guiaoUploadDefaultText = guiaoUploadLbl && guiaoUploadLbl.textContent ? guiaoUploadLbl.textContent.trim() : "Upload";
  if (guiaoUrlHidden && guiaoDisplayInp && guiaoFileInp) {
    const syncRefFromUrl = (urlStr) => {
      const u = String(urlStr || "").trim();
      mpCaGuiaoUploadRef.url = u;
      mpCaGuiaoUploadRef.id = 0;
      const m = u.match(/(?:crm\/)?anexos\/arquivo\/(\d+)/i);
      if (m && m[1]) {
        const n = parseInt(m[1], 10);
        if (Number.isInteger(n) && n > 0) mpCaGuiaoUploadRef.id = n;
      }
    };

    const isRepoAnexoUrl = (urlStr) =>
      /\/crm\/anexos\/arquivo\/\d+/i.test(urlStr) || /\/api\/v1\/crm\/anexos\/arquivo/i.test(urlStr);

    /** Campo visível: nome do ficheiro ou etiqueta — nunca o URL interno longo. */
    const syncGuiaoDisplay = () => {
      if (!guiaoDisplayInp) return;
      const url = String(guiaoUrlHidden.value || "").trim();
      if (!url) {
        guiaoDisplayInp.value = "";
        return;
      }
      const nome = String(mpCaGuiaoUploadRef.nomeArquivo || "").trim();
      if (nome) {
        guiaoDisplayInp.value = nome;
        return;
      }
      if (isRepoAnexoUrl(url)) {
        guiaoDisplayInp.value = "Guião guardado no Balanzzy";
        return;
      }
      try {
        const u = new URL(url);
        guiaoDisplayInp.value = `Link · ${u.hostname}`;
      } catch (_) {
        guiaoDisplayInp.value = "Link do guião";
      }
    };

    const maybeRemoveOld = async () => {
      syncRefFromUrl(mpCaGuiaoUploadRef.url);
      const id = Number(mpCaGuiaoUploadRef.id || 0);
      const url = String(mpCaGuiaoUploadRef.url || "").trim();
      if (!id && !/anexos\/arquivo\/\d+/i.test(url)) return;
      try {
        await postJson("/crm/anexos/remover", { id: id > 0 ? id : null, url_arquivo: url || null });
      } catch (_) {}
      mpCaGuiaoUploadRef.id = 0;
      mpCaGuiaoUploadRef.url = "";
      mpCaGuiaoUploadRef.nomeArquivo = "";
    };

    const guiaoFeedback = $("#ca_guiao_feedback");
    const guiaoFeedbackKicker = $("#ca_guiao_feedback_kicker");
    const guiaoFeedbackName = $("#ca_guiao_feedback_name");
    const guiaoFeedbackHint = guiaoFeedback?.querySelector(".mp-ca-guiao-feedback__hint");

    const updateGuiaoRemoveBtn = () => {
      const has = String(guiaoUrlHidden.value || "").trim().length > 0;
      if (guiaoRemoveBtn) guiaoRemoveBtn.hidden = !has;
    };

    const renderGuiaoFeedback = () => {
      if (!guiaoFeedback) return;
      const url = String(guiaoUrlHidden.value || "").trim();
      const nome = String(mpCaGuiaoUploadRef.nomeArquivo || "").trim();
      if (!url) {
        guiaoFeedback.hidden = true;
        updateGuiaoRemoveBtn();
        return;
      }
      guiaoFeedback.hidden = false;
      if (nome) {
        guiaoFeedback.classList.remove("mp-ca-guiao-feedback--link");
        if (guiaoFeedbackKicker) guiaoFeedbackKicker.textContent = "Guião importado com sucesso";
        if (guiaoFeedbackName) guiaoFeedbackName.textContent = nome;
        if (guiaoFeedbackHint) guiaoFeedbackHint.hidden = false;
      } else {
        guiaoFeedback.classList.add("mp-ca-guiao-feedback--link");
        if (guiaoFeedbackKicker) guiaoFeedbackKicker.textContent = "Link do guião definido";
        if (guiaoFeedbackName) {
          if (isRepoAnexoUrl(url)) {
            guiaoFeedbackName.textContent = "Ficheiro associado à sua conta Balanzzy.";
          } else {
            try {
              guiaoFeedbackName.textContent = new URL(url).hostname;
            } catch (_) {
              guiaoFeedbackName.textContent = "Endereço externo.";
            }
          }
        }
        if (guiaoFeedbackHint) guiaoFeedbackHint.hidden = true;
      }
      updateGuiaoRemoveBtn();
    };

    let guiaoRemoveEmCurso = false;
    /** Só limpa o guião no ecrã depois de POST /crm/anexos/remover quando há anexo no repositório (BD). */
    const clearGuiaoCompleto = async () => {
      if (guiaoRemoveEmCurso) return;
      guiaoRemoveEmCurso = true;
      if (guiaoRemoveBtn) {
        guiaoRemoveBtn.disabled = true;
        guiaoRemoveBtn.setAttribute("aria-busy", "true");
      }
      try {
        const hiddenUrl = String(guiaoUrlHidden.value || "").trim();
        syncRefFromUrl(hiddenUrl);
        const id = Number(mpCaGuiaoUploadRef.id || 0);
        const url = String(mpCaGuiaoUploadRef.url || "").trim();
        const temAnexoRepositorio = id > 0 || /anexos\/arquivo\/\d+/i.test(url);

        if (temAnexoRepositorio) {
          try {
            const r = await postJson("/crm/anexos/remover", {
              id: id > 0 ? id : null,
              url_arquivo: url || null,
            });
            const aceitarLimpeza = r.ok || r.status === 404;
            if (!aceitarLimpeza) {
              await window.caAlert(
                r.data?.message ||
                  "Não foi possível remover o guião do repositório. Verifique a sessão e tente novamente."
              );
              return;
            }
          } catch (e) {
            await window.caAlert(
              `Erro ao contactar o servidor: ${e && e.message ? e.message : String(e)}`
            );
            return;
          }
        }

        mpCaGuiaoUploadRef.id = 0;
        mpCaGuiaoUploadRef.url = "";
        mpCaGuiaoUploadRef.nomeArquivo = "";
        guiaoUrlHidden.value = "";
        guiaoDisplayInp.value = "";
        guiaoFileInp.value = "";
        syncRefFromUrl("");
        syncGuiaoDisplay();
        renderGuiaoFeedback();
        scheduleBasicoRealtimeSync();
      } finally {
        guiaoRemoveEmCurso = false;
        if (guiaoRemoveBtn) {
          guiaoRemoveBtn.disabled = false;
          guiaoRemoveBtn.removeAttribute("aria-busy");
        }
      }
    };

    guiaoRemoveBtn?.addEventListener("click", () => {
      void clearGuiaoCompleto();
    });

    try {
      const stored = JSON.parse(sessionStorage.getItem("mp_ca_basico_payload") || "null");
      if (stored && typeof stored === "object") {
        const u = String(stored._ui?.guiao_url || "").trim();
        const nomeStored = String(stored._ui?.guiao_nome_ficheiro || "").trim();
        if (u && !String(guiaoUrlHidden.value || "").trim()) {
          guiaoUrlHidden.value = u;
          syncRefFromUrl(u);
          if (nomeStored) mpCaGuiaoUploadRef.nomeArquivo = nomeStored;
          syncGuiaoDisplay();
          renderGuiaoFeedback();
        }
      }
    } catch (_) {}

    updateGuiaoRemoveBtn();

    /** Aceita `https://…`, `www.…` ou `dominio.tld/…` para guião por link. */
    function normalizeGuiaoHttpUrl(raw) {
      const t = String(raw || "").trim();
      if (!t) return "";
      if (/^https?:\/\//i.test(t)) return t;
      if (/^www\./i.test(t)) return `https://${t}`;
      if (/^[a-z0-9][a-z0-9-]*\.[a-z]{2,}(\/|$)/i.test(t)) return `https://${t}`;
      return "";
    }

    function applyGuiaoLinkUrl(fullUrl) {
      const u = String(fullUrl || "").trim();
      if (!u || !/^https?:\/\//i.test(u)) return false;
      guiaoUrlHidden.value = u;
      mpCaGuiaoUploadRef.nomeArquivo = "";
      syncRefFromUrl(u);
      syncGuiaoDisplay();
      renderGuiaoFeedback();
      scheduleBasicoRealtimeSync();
      return true;
    }

    guiaoDisplayInp.addEventListener("input", () => {
      const raw = String(guiaoDisplayInp.value || "").trim();
      if (!raw) {
        guiaoUrlHidden.value = "";
        mpCaGuiaoUploadRef.nomeArquivo = "";
        syncRefFromUrl("");
        syncGuiaoDisplay();
        renderGuiaoFeedback();
        scheduleBasicoRealtimeSync();
        return;
      }
      if (/^https?:\/\//i.test(raw)) {
        applyGuiaoLinkUrl(raw);
        return;
      }
      const guess = normalizeGuiaoHttpUrl(raw);
      if (guess) applyGuiaoLinkUrl(guess);
    });

    guiaoDisplayInp.addEventListener("blur", () => {
      const raw = String(guiaoDisplayInp.value || "").trim();
      if (!raw) {
        guiaoUrlHidden.value = "";
        mpCaGuiaoUploadRef.nomeArquivo = "";
        syncRefFromUrl("");
        syncGuiaoDisplay();
        renderGuiaoFeedback();
        scheduleBasicoRealtimeSync();
        return;
      }
      const direct = /^https?:\/\//i.test(raw) ? raw : normalizeGuiaoHttpUrl(raw);
      if (direct && /^https?:\/\//i.test(direct)) {
        guiaoUrlHidden.value = direct;
        mpCaGuiaoUploadRef.nomeArquivo = "";
        syncRefFromUrl(direct);
        syncGuiaoDisplay();
        renderGuiaoFeedback();
        scheduleBasicoRealtimeSync();
        return;
      }
      syncGuiaoDisplay();
    });

    guiaoFileInp.addEventListener("change", () => {
      void (async () => {
        const f = guiaoFileInp.files && guiaoFileInp.files[0];
        if (!f) {
          await maybeRemoveOld();
          scheduleBasicoRealtimeSync();
          return;
        }
        const nameLower = String(f.name || "").toLowerCase();
        const looksPdf = f.type === "application/pdf" || nameLower.endsWith(".pdf");
        if (!looksPdf) {
          await window.caAlert("Só é permitido enviar ficheiros PDF no guião. Escolha um ficheiro .pdf.");
          guiaoFileInp.value = "";
          return;
        }
        if (!String(token() || "").trim()) {
          await window.caAlert("Sessão expirada. Inicie sessão novamente para enviar o guião.");
          guiaoFileInp.value = "";
          return;
        }
        const setGuiaoUploadBusy = (busy) => {
          if (!guiaoUploadLbl) return;
          if (busy) {
            guiaoUploadLbl.classList.add("is-uploading");
            guiaoUploadLbl.textContent = "Enviando…";
            guiaoUploadLbl.setAttribute("aria-busy", "true");
          } else {
            guiaoUploadLbl.classList.remove("is-uploading");
            guiaoUploadLbl.textContent = guiaoUploadDefaultText;
            guiaoUploadLbl.removeAttribute("aria-busy");
          }
        };
        setGuiaoUploadBusy(true);
        try {
          await maybeRemoveOld();
          const fd = new FormData();
          fd.append("arquivo", f);
          const r = await postForm("/crm/anexos/upload", fd);
          if (!r.ok) {
            const msg = r.data?.message || `Falha no upload (HTTP ${r.status})`;
            await window.caAlert(msg);
            return;
          }
          const urlArquivo = String(r.data?.data?.url_arquivo || r.data?.data?.caminho_arquivo || "").trim();
          const idArquivo = Number(r.data?.data?.id || 0);
          const nomeApi = String(r.data?.data?.nome_arquivo || "").trim();
          if (!urlArquivo) {
            await window.caAlert("API não retornou URL do guião.");
            return;
          }
          const nomeMostrar = nomeApi || String(f.name || "").trim() || "Ficheiro enviado";
          mpCaGuiaoUploadRef.nomeArquivo = nomeMostrar;
          mpCaGuiaoUploadRef.url = urlArquivo;
          mpCaGuiaoUploadRef.id = Number.isFinite(idArquivo) && idArquivo > 0 ? idArquivo : 0;
          guiaoUrlHidden.value = urlArquivo;
          syncGuiaoDisplay();
          renderGuiaoFeedback();
          scheduleBasicoRealtimeSync();
        } catch (e) {
          await window.caAlert(`Erro ao enviar guião: ${e && e.message ? e.message : String(e)}`);
        } finally {
          setGuiaoUploadBusy(false);
        }
      })();
    });
  }

  // --- Validação inline (Próximo passo): destaca campo + mensagem em vez de só modal ---
  const MP_CA_BASICO_FIELD_KEYS = new Set(["titulo", "tema", "descricao", "disciplina", "ano"]);

  function clearBasicoInlineValidation() {
    const form = $("#form-ca-basico");
    if (!form) return;
    $$(".mp-ca-field--invalid", form).forEach((el) => el.classList.remove("mp-ca-field--invalid"));
    $$(".mp-ca-tags--invalid", form).forEach((el) => el.classList.remove("mp-ca-tags--invalid"));
    $$(".mp-ca-select--invalid", form).forEach((el) => el.classList.remove("mp-ca-select--invalid"));
    $$(".mp-ca-link-row--invalid", form).forEach((el) => el.classList.remove("mp-ca-link-row--invalid"));
    $$(".mp-ca-link-input--invalid", form).forEach((el) => el.classList.remove("mp-ca-link-input--invalid"));
    $$("input[aria-invalid], textarea[aria-invalid], button[aria-invalid]", form).forEach((el) => {
      el.removeAttribute("aria-invalid");
      el.removeAttribute("aria-describedby");
    });
    $$(".mp-ca-field__error", form).forEach((el) => {
      el.textContent = "";
      el.hidden = true;
      el.removeAttribute("role");
    });
    $$(".mp-ca-link-row__error", form).forEach((el) => {
      el.textContent = "";
      el.hidden = true;
    });
  }

  function clearBasicoFieldErrorForTarget(t) {
    if (!t || !t.closest) return;
    const row = t.closest(".mp-ca-link-row");
    if (row) {
      row.classList.remove("mp-ca-link-row--invalid");
      $$(".mp-ca-link-input", row).forEach((inp) => {
        inp.classList.remove("mp-ca-link-input--invalid");
        inp.removeAttribute("aria-invalid");
        inp.removeAttribute("aria-describedby");
      });
      const err = row.querySelector(".mp-ca-link-row__error");
      if (err) {
        err.textContent = "";
        err.hidden = true;
      }
      return;
    }
    const field = t.closest(".mp-ca-field");
    if (!field) return;
    field.classList.remove("mp-ca-field--invalid");
    $$(".mp-ca-tags--invalid", field).forEach((el) => el.classList.remove("mp-ca-tags--invalid"));
    $$(".mp-ca-select--invalid", field).forEach((el) => el.classList.remove("mp-ca-select--invalid"));
    $$("input, textarea, button", field).forEach((el) => {
      el.removeAttribute("aria-invalid");
      el.removeAttribute("aria-describedby");
    });
    const err = field.querySelector(".mp-ca-field__error");
    if (err) {
      err.textContent = "";
      err.hidden = true;
      err.removeAttribute("role");
    }
  }

  function getOrCreateBasicoFieldError(fieldEl) {
    let err = fieldEl ? $(".mp-ca-field__error", fieldEl) : null;
    if (!err && fieldEl) {
      err = document.createElement("p");
      err.className = "mp-ca-field__error";
      err.hidden = true;
      fieldEl.appendChild(err);
    }
    return err;
  }

  function basicoFieldRootForKey(key) {
    if (key === "titulo") return $("#ca_nome")?.closest(".mp-ca-field") || null;
    if (key === "tema") return $("#ca_tema_wrap")?.closest(".mp-ca-field") || null;
    if (key === "descricao") return $("#ca_desc")?.closest(".mp-ca-field") || null;
    if (key === "disciplina") return $("#ca_disc_inp")?.closest(".mp-ca-field") || null;
    if (key === "ano") return $("#ca_ano_inp")?.closest(".mp-ca-field") || null;
    return null;
  }

  function focusControlForBasicoFieldKey(key) {
    if (key === "titulo") return $("#ca_nome");
    if (key === "tema") return $("#ca_tema_trigger");
    if (key === "descricao") return $("#ca_desc");
    if (key === "disciplina") return $("#ca_disc_inp");
    if (key === "ano") return $("#ca_ano_inp");
    return null;
  }

  function showBasicoFieldError(fieldKey, message) {
    const msg = String(message || "").trim();
    if (!MP_CA_BASICO_FIELD_KEYS.has(fieldKey) || !msg) {
      void window.caAlert(msg || "Preencha os campos obrigatórios do passo 1.");
      return;
    }
    const root = basicoFieldRootForKey(fieldKey);
    if (!root) {
      void window.caAlert(msg);
      return;
    }
    const errEl = getOrCreateBasicoFieldError(root);
    if (!errEl) return;
    errEl.textContent = msg;
    errEl.hidden = false;
    errEl.setAttribute("role", "alert");
    const errId = errEl.id || `mp_ca_basico_err_${fieldKey}`;
    errEl.id = errId;
    root.classList.add("mp-ca-field--invalid");
    const focusEl = focusControlForBasicoFieldKey(fieldKey);
    if (focusEl) {
      focusEl.setAttribute("aria-invalid", "true");
      focusEl.setAttribute("aria-describedby", errId);
    }
    if (fieldKey === "tema") {
      $("#ca_tema_wrap")?.classList.add("mp-ca-select--invalid");
    }
    if (fieldKey === "disciplina") {
      $("#ca_disc_inp")?.closest(".mp-ca-tags")?.classList.add("mp-ca-tags--invalid");
    }
    if (fieldKey === "ano") {
      $("#ca_ano_inp")?.closest(".mp-ca-tags")?.classList.add("mp-ca-tags--invalid");
    }
    try {
      root.scrollIntoView({ block: "center", behavior: "smooth" });
    } catch (_) {}
    requestAnimationFrame(() => {
      try {
        focusEl?.focus({ preventScroll: true });
      } catch (_) {}
    });
  }

  function showBasicoVinculosComboError(message) {
    const msg = String(message || "").trim();
    const dRoot = basicoFieldRootForKey("disciplina");
    const aRoot = basicoFieldRootForKey("ano");
    if (!dRoot || !aRoot) {
      void window.caAlert(msg);
      return;
    }
    dRoot.classList.add("mp-ca-field--invalid");
    aRoot.classList.add("mp-ca-field--invalid");
    $("#ca_disc_inp")?.closest(".mp-ca-tags")?.classList.add("mp-ca-tags--invalid");
    $("#ca_ano_inp")?.closest(".mp-ca-tags")?.classList.add("mp-ca-tags--invalid");
    const errD = getOrCreateBasicoFieldError(dRoot);
    const errA = getOrCreateBasicoFieldError(aRoot);
    if (errD) {
      errD.textContent = msg;
      errD.hidden = false;
      errD.setAttribute("role", "alert");
      errD.id = errD.id || "mp_ca_basico_err_vinculos_disc";
      $("#ca_disc_inp")?.setAttribute("aria-invalid", "true");
      $("#ca_disc_inp")?.setAttribute("aria-describedby", errD.id);
    }
    if (errA) {
      errA.textContent = "Ajuste os anos ou as disciplinas para combinações permitidas no seu perfil.";
      errA.hidden = false;
      errA.setAttribute("role", "alert");
      errA.id = errA.id || "mp_ca_basico_err_vinculos_ano";
      $("#ca_ano_inp")?.setAttribute("aria-invalid", "true");
      $("#ca_ano_inp")?.setAttribute("aria-describedby", errA.id);
    }
    try {
      dRoot.scrollIntoView({ block: "center", behavior: "smooth" });
    } catch (_) {}
    requestAnimationFrame(() => {
      try {
        $("#ca_disc_inp")?.focus({ preventScroll: true });
      } catch (_) {}
    });
  }

  function showBasicoLinkRowError(rowIndex, message) {
    const msg = String(message || "").trim();
    const rows = $$("#ca_links_rows .mp-ca-link-row");
    const row = rows[rowIndex];
    if (!row || !msg) {
      void window.caAlert(msg || "Corrija os links complementares.");
      return;
    }
    row.classList.add("mp-ca-link-row--invalid");
    const urlInp = $(".mp-ca-link-input--url", row);
    urlInp?.classList.add("mp-ca-link-input--invalid");
    let err = row.querySelector(".mp-ca-link-row__error");
    if (!err) {
      err = document.createElement("p");
      err.className = "mp-ca-link-row__error";
      row.appendChild(err);
    }
    err.textContent = msg;
    err.hidden = false;
    const errId = err.id || `mp_ca_basico_err_link_${rowIndex}`;
    err.id = errId;
    if (urlInp) {
      urlInp.setAttribute("aria-invalid", "true");
      urlInp.setAttribute("aria-describedby", errId);
    }
    try {
      row.scrollIntoView({ block: "center", behavior: "smooth" });
    } catch (_) {}
    requestAnimationFrame(() => {
      try {
        urlInp?.focus({ preventScroll: true });
      } catch (_) {}
    });
  }

  // Próximo passo / Salvar — handlers definidos após `persistBasic`; ver `invokePersistBasic` mais abaixo.
  const btnNext = $("#btn_ca_next");
  const btnSave = $("#btn_ca_save");

  function validateBasicoLinksPartialDom() {
    const rows = $$("#ca_links_rows .mp-ca-link-row");
    for (let idx = 0; idx < rows.length; idx++) {
      const row = rows[idx];
      const nome = ($('.mp-ca-link-input--nome', row)?.value || "").trim();
      const url = ($('.mp-ca-link-input--url', row)?.value || "").trim();
      if (nome && !url) {
        return {
          ok: false,
          msg: `Nos links complementares (linha ${idx + 1}), indicou um nome mas falta o URL.`,
          linkRowIndex: idx,
        };
      }
    }
    return { ok: true };
  }

  function validateVinculosCombinacao() {
    if (token() && !mpCaPerfilBasicLoaded) {
      return {
        ok: false,
        msg: "Ainda a carregar o seu perfil e as listas. Aguarde um momento e tente novamente.",
      };
    }
    // Se for professor, vínculos disciplina↔ano são obrigatórios (congruência).
    if (mpCaUserType === "professor" && mpCaPerfilBasicLoaded && !mpCaVinculoKeys.size) {
      return {
        ok: false,
        msg:
          "Não foi possível validar a congruência (perfil de professor sem vínculos disciplina↔ano). Atualize o seu perfil para incluir as turmas (disciplina + ano letivo).",
      };
    }
    if (!mpCaVinculoKeys.size) return { ok: true };
    const discIds = selectedIdsFromTags("#ca_disc_items");
    const anoIds = selectedIdsFromTags("#ca_ano_items");
    if (!discIds.length || !anoIds.length) return { ok: true };
    for (const d of discIds) {
      for (const a of anoIds) {
        if (!mpCaVinculoKeys.has(`${d}-${a}`)) {
          return {
            ok: false,
            basicoInlineVinculos: true,
            msg:
              "Esta combinação de disciplinas e anos letivos não corresponde ao seu perfil: cada disciplina escolhida tem de estar registada para cada ano letivo escolhido. Remova chips que não façam parte das suas turmas ou atualize o seu perfil de professor.",
          };
        }
      }
    }
    return { ok: true };
  }

  const elBasicoSaveFeedback = $("#mp_ca_basico_save_feedback");
  let mpCaBasicoSaveRedirectTimer = null;

  function showMpCaBasicoSaveFeedback(kind, text) {
    if (!elBasicoSaveFeedback) return;
    if (mpCaBasicoSaveRedirectTimer) {
      clearTimeout(mpCaBasicoSaveRedirectTimer);
      mpCaBasicoSaveRedirectTimer = null;
    }
    const t = String(text || "").trim();
    elBasicoSaveFeedback.textContent =
      t || (kind === "success" ? "Operação concluída com sucesso." : "Não foi possível concluir a operação.");
    elBasicoSaveFeedback.classList.remove("mp-ca-save-feedback--success", "mp-ca-save-feedback--error");
    elBasicoSaveFeedback.classList.add(
      kind === "success" ? "mp-ca-save-feedback--success" : "mp-ca-save-feedback--error"
    );
    elBasicoSaveFeedback.setAttribute("role", kind === "success" ? "status" : "alert");
    elBasicoSaveFeedback.removeAttribute("aria-hidden");
    elBasicoSaveFeedback.hidden = false;
    try {
      elBasicoSaveFeedback.scrollIntoView({ block: "nearest", behavior: "smooth" });
    } catch (_) {}
  }

  function scheduleMpCaBasicoSaveRedirect() {
    if (mpCaBasicoSaveRedirectTimer) {
      clearTimeout(mpCaBasicoSaveRedirectTimer);
    }
    mpCaBasicoSaveRedirectTimer = setTimeout(() => {
      mpCaBasicoSaveRedirectTimer = null;
      if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
        window.mpCaGoToDetalhesAtividadeAfterSave();
      }
    }, 1300);
  }

  function hideMpCaBasicoSaveFeedback() {
    if (!elBasicoSaveFeedback) return;
    elBasicoSaveFeedback.hidden = true;
    elBasicoSaveFeedback.textContent = "";
    elBasicoSaveFeedback.classList.remove("mp-ca-save-feedback--success", "mp-ca-save-feedback--error");
    elBasicoSaveFeedback.removeAttribute("role");
    elBasicoSaveFeedback.setAttribute("aria-hidden", "true");
  }

  async function persistBasic({ goNext }) {
    if (goNext) clearBasicoInlineValidation();
    const check = validateVinculosCombinacao();
    if (!check.ok) {
      if (goNext && check.basicoInlineVinculos) {
        showBasicoVinculosComboError(check.msg);
        return;
      }
      await window.caAlert(check.msg);
      return;
    }
    const basic = await exportBasicPayload();

    if (goNext) {
      if (mpCaBasicoSaveRedirectTimer) {
        clearTimeout(mpCaBasicoSaveRedirectTimer);
        mpCaBasicoSaveRedirectTimer = null;
      }
      hideMpCaBasicoSaveFeedback();
      if (typeof window.mpCaValidateBasicoPayload === "function") {
        const vb = window.mpCaValidateBasicoPayload(basic);
        if (!vb.ok) {
          if (vb.field) {
            showBasicoFieldError(String(vb.field), vb.msg || "Preencha os campos obrigatórios do passo 1.");
          } else {
            await window.caAlert(vb.msg || "Preencha os campos obrigatórios do passo 1.");
          }
          return;
        }
      }
      const vl = validateBasicoLinksPartialDom();
      if (!vl.ok) {
        if (typeof vl.linkRowIndex === "number") {
          showBasicoLinkRowError(vl.linkRowIndex, vl.msg);
        } else {
          await window.caAlert(vl.msg);
        }
        return;
      }
    }

    try {
      sessionStorage.setItem("mp_ca_basico_payload", JSON.stringify(basic));
    } catch (_) {}

    if (goNext) {
      if (typeof window.mpCaSalvarRascunhoAoAvancarPasso === "function") {
        await window.mpCaSalvarRascunhoAoAvancarPasso(function basicoRascunhoAoAvancar() {
          const ma = sessionStorage.getItem("mp_ca_modo_aprender");
          const mp = sessionStorage.getItem("mp_ca_modo_praticar");
          const modoAprender = ma === "0" ? 0 : 1;
          const modoPraticar = mp === "0" ? 0 : 1;
          return {
            titulo: String(basic?.titulo || "").trim(),
            disciplina_id: basic?.disciplina_id || null,
            disciplina_ids: Array.isArray(basic?.disciplina_ids) ? basic.disciplina_ids : [],
            ano_letivo_id: basic?.ano_letivo_id ?? null,
            ano_letivo_ids: Array.isArray(basic?.ano_letivo_ids) ? basic.ano_letivo_ids : [],
            subtitulo: basic?.subtitulo ?? null,
            descricao: basic?.descricao ?? null,
            tema: basic?.tema ?? null,
            miniatura_atividade: basic?.miniatura_atividade ?? null,
            imagem_conteudo: basic?.imagem_conteudo ?? null,
            exibir_destaque_imagem_conteudo: basic?.exibir_destaque_imagem_conteudo ?? 0,
            links: Array.isArray(basic?.links) ? basic.links : [],
            anexos_ids: Array.isArray(basic?.anexos_ids) ? basic.anexos_ids : [],
            anexo_principal_repo_id: basic?.anexo_principal_repo_id ?? null,
            anexos_urls: Array.isArray(basic?.anexos_urls) ? basic.anexos_urls : [],
            professor_id: basic?.professor_id ?? null,
            modo_aprender: modoAprender,
            modo_praticar: modoPraticar,
            usar_tempo_limite: 0,
            tempo_limite_minutos: null,
            exercicios: [],
          };
        });
      }
      const url =
        typeof window.mpCaWizardUrl === "function" ? window.mpCaWizardUrl("conteudo") : "/dash/criacao-atividade/conteudo";
      if (window.mpNavigate) window.mpNavigate(url);
      else window.location.href = url;
      return;
    }

    if (mpCaBasicoSaveRedirectTimer) {
      clearTimeout(mpCaBasicoSaveRedirectTimer);
      mpCaBasicoSaveRedirectTimer = null;
    }
    hideMpCaBasicoSaveFeedback();

    if (typeof window.mpCaSalvarRascunhoNaConta === "function") {
      let salvarOk = false;
      if (btnSave) {
        btnSave.disabled = true;
        btnSave.setAttribute("aria-busy", "true");
      }
      try {
        const out = await window.mpCaSalvarRascunhoNaConta(function basicoRascunhoBuilder() {
          const ma = sessionStorage.getItem("mp_ca_modo_aprender");
          const mp = sessionStorage.getItem("mp_ca_modo_praticar");
          const modoAprender = ma === "0" ? 0 : 1;
          const modoPraticar = mp === "0" ? 0 : 1;
          return {
            titulo: String(basic?.titulo || "").trim(),
            disciplina_id: basic?.disciplina_id || null,
            disciplina_ids: Array.isArray(basic?.disciplina_ids) ? basic.disciplina_ids : [],
            ano_letivo_id: basic?.ano_letivo_id ?? null,
            ano_letivo_ids: Array.isArray(basic?.ano_letivo_ids) ? basic.ano_letivo_ids : [],
            subtitulo: basic?.subtitulo ?? null,
            descricao: basic?.descricao ?? null,
            tema: basic?.tema ?? null,
            miniatura_atividade: basic?.miniatura_atividade ?? null,
            imagem_conteudo: basic?.imagem_conteudo ?? null,
            exibir_destaque_imagem_conteudo: basic?.exibir_destaque_imagem_conteudo ?? 0,
            links: Array.isArray(basic?.links) ? basic.links : [],
            anexos_ids: Array.isArray(basic?.anexos_ids) ? basic.anexos_ids : [],
            anexo_principal_repo_id: basic?.anexo_principal_repo_id ?? null,
            anexos_urls: Array.isArray(basic?.anexos_urls) ? basic.anexos_urls : [],
            professor_id: basic?.professor_id ?? null,
            modo_aprender: modoAprender,
            modo_praticar: modoPraticar,
            usar_tempo_limite: 0,
            tempo_limite_minutos: null,
            exercicios: [],
          };
        });
        if (out && out.ok) {
          salvarOk = true;
          showMpCaBasicoSaveFeedback("success", "Alterações guardadas com sucesso na sua conta.");
          scheduleMpCaBasicoSaveRedirect();
          return;
        }
        const apiMsg =
          out?.json?.message ||
          (out?.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join(" ") : "") ||
          "";
        const direct = String(out?.message || "").trim();
        let fullErr;
        if (direct && out?.reason === "sem_disciplina") {
          fullErr = direct;
        } else if (apiMsg) {
          fullErr = "Os dados continuam guardados neste navegador. Não foi possível gravar na conta: " + apiMsg;
        } else if (direct) {
          fullErr = "Os dados continuam guardados neste navegador. " + direct;
        } else {
          fullErr =
            "Os dados continuam guardados neste navegador. Não foi possível gravar na conta. Verifique a sessão e os dados do passo 1.";
        }
        showMpCaBasicoSaveFeedback("error", fullErr);
      } finally {
        if (btnSave && !salvarOk) {
          btnSave.disabled = false;
          btnSave.removeAttribute("aria-busy");
        }
      }
      return;
    }

    showMpCaBasicoSaveFeedback("success", "Dados guardados neste navegador (só nesta sessão).");
  }

  function invokePersistBasic(opts) {
    void (async () => {
      try {
        await persistBasic(opts);
      } catch (err) {
        console.error("[mp-ca basico] persistBasic", err);
        document.body.style.overflow = "";
        document.body.style.paddingRight = "";
        const root = document.getElementById("mp_ca_dialog_root");
        if (root) {
          try {
            root.setAttribute("hidden", "");
            root.classList.remove("mp-ca-dialog-overlay--closing");
          } catch (_) {}
        }
        const msg = err && err.message ? String(err.message) : String(err);
        try {
          if (typeof window.caAlert === "function") {
            await window.caAlert(
              "Não foi possível concluir a ação. Recarregue a página se o ecrã continuar preso.\n\n" + msg
            );
          } else {
            window.alert(msg);
          }
        } catch (_) {
          window.alert(msg);
        }
      }
    })();
  }

  if (btnNext) {
    btnNext.addEventListener("click", () => invokePersistBasic({ goNext: true }));
  }
  if (btnSave) {
    btnSave.addEventListener("click", () => invokePersistBasic({ goNext: false }));
  }

  const formBasicoEl = $("#form-ca-basico");
  if (formBasicoEl) {
    formBasicoEl.addEventListener("input", (e) => clearBasicoFieldErrorForTarget(e.target), true);
    formBasicoEl.addEventListener("change", (e) => clearBasicoFieldErrorForTarget(e.target), true);
  }

  function getTagTexts(containerSel) {
    const el = $(containerSel);
    if (!el) return [];
    return $$(":scope > .mp-ca-tag", el)
      .map((t) => (t.textContent || "").replace("×", "").trim())
      .filter(Boolean);
  }

  function pickFirstNonEmpty(...vals) {
    for (const v of vals) {
      const s = String(v || "").trim();
      if (s) return s;
    }
    return "";
  }

  async function fetchDisciplinas() {
    const t = token();
    if (!t) return [];
    let res;
    try {
      res = await fetch(mpCaApiUrl("/disciplinas"), {
        headers: { Accept: "application/json", Authorization: `Bearer ${t}` },
        signal: mpCaFetchSignal(),
      });
    } catch (_) {
      return [];
    }
    const body = await res.json().catch(() => ({}));
    const list =
      body?.data?.disciplinas ||
      body?.data?.data?.disciplinas ||
      (Array.isArray(body?.disciplinas) ? body.disciplinas : null);
    return Array.isArray(list) ? list : [];
  }

  function normNome(s) {
    return String(s || "")
      .trim()
      .toLowerCase()
      .normalize("NFD")
      .replace(/\p{M}/gu, "")
      .replace(/\s+/g, " ");
  }

  async function mapDisciplinaNomeParaId(nome) {
    const want = normNome(nome);
    if (!want) return 0;
    let cache = null;
    try {
      cache = JSON.parse(sessionStorage.getItem("mp_ca_disciplinas_cache") || "null");
    } catch (_) {
      cache = null;
    }
    let list = Array.isArray(cache) ? cache : null;
    if (!list) {
      list = await fetchDisciplinas();
      try {
        sessionStorage.setItem("mp_ca_disciplinas_cache", JSON.stringify(list));
      } catch (_) {}
    }
    const found =
      list.find((d) => normNome(d?.nome) === want) ||
      list.find((d) => normNome(d?.nome).includes(want)) ||
      list.find((d) => want.includes(normNome(d?.nome))) ||
      null;
    const id = found?.id != null ? parseInt(String(found.id), 10) : 0;
    return Number.isFinite(id) && id > 0 ? id : 0;
  }

  async function exportBasicPayload() {
    // Base “compat” já inclui links, anexos, miniatura etc.
    const compat = buildBasicoPayloadCompat();

    const disciplinas = getTagTexts("#ca_disc_items");
    const anos = getTagTexts("#ca_ano_items");
    const discIds = Array.isArray(compat?.disciplina_ids) ? compat.disciplina_ids : [];
    const anoIds = Array.isArray(compat?.ano_letivo_ids) ? compat.ano_letivo_ids : [];

    // mantém compat: se ainda não tiver data-id, tenta resolver pelo nome do 1º chip
    const discNome = pickFirstNonEmpty(disciplinas[0], $("#ca_disc_inp")?.value);
    const disciplina_id =
      (discIds[0] || 0) > 0 ? discIds[0] : await mapDisciplinaNomeParaId(discNome);

    const professor_id = usuarioIdBody() || null;

    return {
      ...compat,
      disciplina_id: disciplina_id || null,
      disciplina_ids: discIds.length ? discIds : disciplina_id ? [disciplina_id] : [],
      ano_letivo_id: anoIds.length ? anoIds[0] : null,
      ano_letivo_ids: anoIds,
      _ui: {
        disciplinas,
        anos,
        disciplina_nome: discNome || null,
        guiao_url: compat?._ui?.guiao_url || null,
        guiao_nome_ficheiro: compat?._ui?.guiao_nome_ficheiro || null,
      },
      professor_id,
    };
  }

  function usuarioIdBody() {
    const body = document.body;
    const raw = body?.dataset?.usuarioId;
    const n = raw != null ? parseInt(String(raw), 10) : 0;
    return Number.isFinite(n) && n > 0 ? n : 0;
  }

})();

