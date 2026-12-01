(() => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  /** Instruções ao aluno: gravadas como descricao na API/BD. */
  function readExInstrucoesAluno(ex) {
    const raw = ex?.instrucoes_aluno ?? ex?.descricao ?? ex?.descricao_exercicio ?? "";
    return String(raw).trim();
  }

  function exportInstrucoesFields(row, selector) {
    const inst = ($(selector, row)?.value || "").trim();
    return {
      descricao: inst || null,
      instrucoes_aluno: inst || null,
    };
  }

  const PAGE_MODE =
    String(document.body?.dataset?.mpExMode || "aprender").toLowerCase() === "praticar"
      ? "praticar"
      : "aprender";
  const MODO_EXERCICIO = PAGE_MODE;
  // Mantém idêntico ao CRM: um único array `exercicios` (com modo_exercicio por item)
  const KEY_EXS_STORE = "mp_ca_modo_aprender_exercicios_json";
  const NEXT_URL = String(document.body?.dataset?.mpExNext || "/dash/criacao-atividade/modo-praticar");
  const BACK_URL = String(document.body?.dataset?.mpExBack || "");
  const ALLOW_INTRO_VIDEO = PAGE_MODE !== "praticar";

  /** Metadados dos tipos na paleta (rótulo curto + dica para o professor). */
  const TYPE_META = {
    introducao: {
      label: "Parágrafo (Explicação)",
      hint: "Parágrafo para leitura.",
      icon: "fa-align-left",
      color: "#0d9488",
    },
    video: {
      label: "Vídeo (YouTube)",
      hint: "Cole o link do vídeo.",
      icon: "fa-brands fa-youtube",
      color: "#dc2626",
    },
    multiple_choice: {
      label: "Múltipla Escolha",
      hint: "Escolha a resposta correta.",
      icon: "/assets/img/tipos_exe/tabler-icon-layout-list.svg",
      color: "#a855f7",
    },
    multiple_selection: {
      label: "Seleção Múltipla",
      hint: "Várias respostas corretas — texto ou imagem.",
      icon: "/assets/img/tipos_exe/tabler-icon-layout-list.svg",
      color: "#9333ea",
    },
    column_matching: {
      label: "Correlacionar Colunas",
      hint: "Texto ou imagem em cada opção.",
      icon: "/assets/img/tipos_exe/tabler-icon-columns.svg",
      color: "#3b82f6",
    },
    text_input: {
      label: "Complete a frase (Escrever)",
      hint: "O aluno digita a resposta.",
      icon: "/assets/img/tipos_exe/tabler-icon-space.svg",
      color: "#22c55e",
    },
    fill_blanks: {
      label: "Complete a frase (Selecionar)",
      hint: "O aluno escolhe entre as opções.",
      icon: "/assets/img/tipos_exe/tabler-icon-select.svg",
      color: "#f97316",
    },
    image_multi_points: {
      label: "Mapeamento Visual",
      hint: "Clicar na área da imagem.",
      icon: "/assets/img/tipos_exe/tabler-icon-layout-collage.svg",
      color: "#ec4899",
    },
    true_false: {
      label: "Verdadeiro ou Falso",
      hint: "Pergunta de escolha binária.",
      icon: "/assets/img/tipos_exe/tabler-icon-square-rounded-check.svg",
      color: "#ef4444",
    },
    drag_order: {
      label: "Ordene",
      hint: "Colocar na sequência correta.",
      icon: "/assets/img/tipos_exe/tabler-icon-menu-order.svg",
      color: "#eab308",
    },
  };

  function isMcLikeTipo(tipo) {
    return tipo === "multiple_choice" || tipo === "multiple_selection";
  }

  function rowKindLabel(tipo) {
    if (tipo === "introducao") return "Parágrafo";
    if (tipo === "video") return "Vídeo";
    return "Pergunta";
  }

  const paletteEl = $("#maq_palette");
  const listEl = $("#maq_list");
  const emptyEl = $("#maq_empty");
  const dropZone = $("#maq_drop_zone");
  const countEl = $("#maq_count");
  const btnSave = $("#btn_maq_save");
  const btnNext = $("#btn_maq_next");
  const maqMain = listEl?.closest(".mp-ca__main") || btnNext?.closest(".mp-ca__main") || null;

  const mpCaApiToken = () => {
    const body = document.body;
    if (body?.dataset?.sessionApiToken) {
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

  const mpCaApiUrl =
    typeof window.mpCaApiUrl === "function"
      ? window.mpCaApiUrl.bind(window)
      : (path) => {
          const p = path.startsWith("/") ? path : `/${path}`;
          return `${window.location.origin}/api/v1${p}`;
        };

  const mpCaPostForm =
    typeof window.mpCaPostApiFormData === "function"
      ? (path, formData) => window.mpCaPostApiFormData(path, formData)
      : async (path, formData) => {
          const headers = {};
          const t = mpCaApiToken();
          if (t) headers.Authorization = `Bearer ${t}`;
          const res = await fetch(mpCaApiUrl(path), { method: "POST", headers, body: formData });
          const data = await res.json().catch(() => ({}));
          return { ok: res.ok && data && data.success === true, status: res.status, data };
        };

  const mpCaPostJson =
    typeof window.mpCaPostApiJson === "function"
      ? (path, payload) => window.mpCaPostApiJson(path, payload)
      : async (path, payload) => {
          const headers = { "Content-Type": "application/json" };
          const t = mpCaApiToken();
          if (t) headers.Authorization = `Bearer ${t}`;
          const res = await fetch(mpCaApiUrl(path), {
            method: "POST",
            headers,
            body: JSON.stringify(payload),
          });
          const data = await res.json().catch(() => ({}));
          return { ok: res.ok && data && data.success === true, status: res.status, data };
        };

  const MAQ_IMG_MAX_BYTES = 5 * 1024 * 1024;

  function maqImgShouldLog() {
    try {
      if (sessionStorage.getItem("mp_ca_maq_img_log") === "0") return false;
    } catch (_) {}
    return true;
  }

  function maqImgLog(evento, detalhe) {
    if (!maqImgShouldLog()) return;
    const label = `[mp-ca-maq-img] ${evento}`;
    if (detalhe !== undefined) console.log(label, detalhe);
    else console.log(label);
  }

  /** Consola: `mpCaMaqImgLog(true)` liga logs · `mpCaMaqImgLog(false)` desliga */
  window.mpCaMaqImgLog = function (on) {
    try {
      sessionStorage.setItem("mp_ca_maq_img_log", on === false ? "0" : "1");
    } catch (_) {}
    console.log(on === false ? "[mp-ca-maq-img] Logs desligados." : "[mp-ca-maq-img] Logs ligados.");
  };

  function maqImgHostLabel(el) {
    if (!el) return "?";
    if (el.classList?.contains("mp-ca-maq-mc-opt")) {
      return `múltipla escolha · opção ${el.getAttribute("data-letra") || "?"}`;
    }
    if (el.classList?.contains("mp-ca-maq-cm-cell")) {
      return `correlacionar colunas · coluna ${el.getAttribute("data-side") || "?"}`;
    }
    return el.className || "?";
  }

  let maqImgUploadsPending = 0;

  function maqImgUploadStart() {
    maqImgUploadsPending += 1;
    document.body?.classList.toggle("mp-ca-maq-img-uploading", maqImgUploadsPending > 0);
  }

  function maqImgUploadDone() {
    maqImgUploadsPending = Math.max(0, maqImgUploadsPending - 1);
    document.body?.classList.toggle("mp-ca-maq-img-uploading", maqImgUploadsPending > 0);
  }

  async function ensureMaqImgUploadsDone() {
    if (maqImgUploadsPending <= 0) return true;
    await window.caAlert?.(
      "Aguarde: ainda está a enviar uma imagem. Espere aparecer a pré-visualização antes de continuar."
    );
    return false;
  }

  function validateMcDomImageMode() {
    for (const opt of $$(".mp-ca-maq-mc-opt", listEl)) {
      if (opt.dataset.mcMode !== "imagem") continue;
      const url = ($(".mp-ca-maq-mc-opt__img-data", opt)?.value || "").trim();
      if (!url) {
        const L = opt.getAttribute("data-letra") || "?";
        return {
          ok: false,
          msg: `Opção ${L}: escolheu «Imagem» mas ainda não carregou o ficheiro (ou o envio não terminou). Clique em «Imagem», carregue o ficheiro e aguarde a pré-visualização.`,
        };
      }
    }
    return { ok: true };
  }

  function parseAnexoRepoRef(urlStr, fallbackId) {
    const url = String(urlStr || "").trim();
    let id = parseInt(String(fallbackId || "0"), 10) || 0;
    const m = url.match(/(?:crm\/)?anexos\/arquivo\/(\d+)/i);
    if (m && m[1]) {
      const n = parseInt(m[1], 10);
      if (Number.isInteger(n) && n > 0) id = n;
    }
    return { url, id: id > 0 ? id : 0 };
  }

  async function removeAnexoRepo(ref, meta) {
    const id = Number(ref?.id || 0);
    const url = String(ref?.url || "").trim();
    if (!id && !/anexos\/arquivo\/\d+/i.test(url)) {
      maqImgLog("remover ignorado (sem id/url de repositório)", meta || ref);
      return { ok: false, skipped: true };
    }
    const body = { id: id > 0 ? id : null, url_arquivo: url || null };
    maqImgLog("→ POST /crm/anexos/remover", { ...meta, body });
    try {
      const r = await mpCaPostJson("/crm/anexos/remover", body);
      maqImgLog(r.ok ? "✓ anexo removido no BD" : "✗ falha ao remover anexo", {
        ...meta,
        status: r.status,
        resposta: r.data,
      });
      return r;
    } catch (e) {
      maqImgLog("✗ erro de rede ao remover anexo", { ...meta, erro: e?.message || String(e) });
      return { ok: false, error: e };
    }
  }

  async function uploadAnexoImage(file, meta) {
    maqImgLog("→ POST /crm/anexos/upload", {
      ...meta,
      ficheiro: file?.name,
      bytes: file?.size,
    });
    const fd = new FormData();
    fd.append("arquivo", file);
    const r = await mpCaPostForm("/crm/anexos/upload", fd);
    if (!r.ok) {
      maqImgLog("✗ falha no upload", { ...meta, status: r.status, resposta: r.data });
      throw new Error(r.data?.message || `Falha no upload (HTTP ${r.status})`);
    }
    const urlArquivo = String(r.data?.data?.url_arquivo || r.data?.data?.caminho_arquivo || "").trim();
    const idArquivo = Number(r.data?.data?.id || 0);
    if (!urlArquivo) {
      maqImgLog("✗ API sem URL da imagem", { ...meta, resposta: r.data });
      throw new Error("API não retornou URL da imagem.");
    }
    const out = {
      url: urlArquivo,
      id: Number.isFinite(idArquivo) && idArquivo > 0 ? idArquivo : 0,
    };
    maqImgLog("✓ imagem guardada no BD (anexos_repositorio)", { ...meta, ...out });
    return out;
  }

  function syncImgRepoDataset(el, ref) {
    if (!el) return;
    const id = Number(ref?.id || 0);
    if (id > 0) el.dataset.imgRepoId = String(id);
    else delete el.dataset.imgRepoId;
  }

  function readImgRepoFromEl(el, hiddenInput) {
    const url = hiddenInput ? String(hiddenInput.value || "").trim() : "";
    return parseAnexoRepoRef(url, el?.dataset?.imgRepoId);
  }

  function buildMaqImgPreviewHtml(src) {
    return `
      <div class="mp-ca-maq-img-preview__inner">
        <img src="${esc(src)}" alt="Pré-visualização da opção" decoding="async" />
        <div class="mp-ca-maq-img-preview__actions">
          <button type="button" class="mp-ca-maq-img-preview__remove">
            <i class="fa-solid fa-trash-can" aria-hidden="true"></i>
            Remover imagem
          </button>
        </div>
      </div>`;
  }

  function bindMaqImgPreviewRemove(preview, hostEl, onRemove) {
    const btn = $(".mp-ca-maq-img-preview__remove", preview);
    if (!btn || btn.dataset.mpBoundRemove === "1") return;
    btn.dataset.mpBoundRemove = "1";
    btn.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      void onRemove(hostEl);
    });
  }

  function preloadImageUrl(url) {
    const u = String(url || "").trim();
    if (!u) return Promise.resolve();
    return new Promise((resolve) => {
      const img = new Image();
      img.onload = () => resolve();
      img.onerror = () => resolve();
      img.src = u;
    });
  }

  /** Atualiza só o src quando o painel já existe — evita piscar ao gravar no BD. */
  function renderMaqImgPreview(preview, hostEl, src, onRemove) {
    if (!preview) return;
    const url = String(src || "").trim();
    if (!url) {
      preview.innerHTML = "";
      preview.classList.remove("has-image");
      return;
    }
    preview.classList.add("has-image");
    const existingImg = preview.querySelector(".mp-ca-maq-img-preview__inner img");
    if (existingImg) {
      if (existingImg.getAttribute("src") !== url) existingImg.src = url;
      bindMaqImgPreviewRemove(preview, hostEl, onRemove);
      return;
    }
    preview.innerHTML = buildMaqImgPreviewHtml(url);
    bindMaqImgPreviewRemove(preview, hostEl, onRemove);
  }

  try {
    if (PAGE_MODE === "praticar") sessionStorage.setItem("mp_ca_modo_praticar", "1");
    else sessionStorage.setItem("mp_ca_modo_aprender", "1");
  } catch (_) {}

  function readAllExerciciosFromStore() {
    try {
      const raw = sessionStorage.getItem(KEY_EXS_STORE) || "";
      const arr = safeParseJson(raw);
      return Array.isArray(arr) ? arr.filter((x) => x && typeof x === "object") : [];
    } catch (_) {
      return [];
    }
  }

  function writeAllExerciciosToStore(arr) {
    try {
      sessionStorage.setItem(KEY_EXS_STORE, JSON.stringify(Array.isArray(arr) ? arr : []));
    } catch (_) {}
  }

  let dragRow = null;
  let pdState = null;
  let pdPlaceholder = null;
  let pdAutoScrollRaf = 0;
  let pdAutoScrollDy = 0;
  function pdAutoScrollTick() {
    pdAutoScrollRaf = 0;
    if (!pdAutoScrollDy) return;
    window.scrollBy(0, pdAutoScrollDy);
    pdAutoScrollRaf = requestAnimationFrame(pdAutoScrollTick);
  }
  function pdSetAutoScroll(dy) {
    pdAutoScrollDy = dy;
    if (dy && !pdAutoScrollRaf) pdAutoScrollRaf = requestAnimationFrame(pdAutoScrollTick);
  }
  function pdMaybeAutoScroll(clientY) {
    const margin = 70;
    const speedMax = 18;
    const h = window.innerHeight || document.documentElement.clientHeight;
    if (clientY < margin) {
      const k = (margin - clientY) / margin;
      pdSetAutoScroll(-Math.ceil(k * speedMax));
    } else if (clientY > h - margin) {
      const k = (clientY - (h - margin)) / margin;
      pdSetAutoScroll(Math.ceil(k * speedMax));
    } else {
      pdSetAutoScroll(0);
    }
  }
  function pdEnsurePlaceholder(accent, tipo) {
    if (!pdPlaceholder) {
      pdPlaceholder = document.createElement("div");
      pdPlaceholder.className = "mp-ca-maq-row__placeholder";
    }
    if (accent) pdPlaceholder.style.setProperty("--maq-drop-ac", accent);
    const meta = tipo && TYPE_META[tipo];
    if (meta && pdPlaceholder.dataset.tipo !== tipo) {
      pdPlaceholder.dataset.tipo = tipo;
      pdPlaceholder.innerHTML =
        '<span class="mp-ca-maq-row__placeholder-ico" aria-hidden="true">' +
        renderTipoIcon(meta.icon) +
        '</span>' +
        '<span class="mp-ca-maq-row__placeholder-text">' +
        '<span class="mp-ca-maq-row__placeholder-title">Largar aqui</span>' +
        '<span class="mp-ca-maq-row__placeholder-sub">' +
        esc(meta.label) +
        '</span>' +
        '</span>';
    }
    return pdPlaceholder;
  }
  function pdClearPlaceholder() {
    if (pdPlaceholder && pdPlaceholder.parentNode) pdPlaceholder.parentNode.removeChild(pdPlaceholder);
  }

  function navigate(url) {
    if (window.mpNavigate) window.mpNavigate(url);
    else window.location.href = url;
  }

  function uid() {
    return `q_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 8)}`;
  }

  function esc(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/"/g, "&quot;");
  }

  function renderTipoIcon(icon) {
    const v = String(icon || "");
    if (/\.svg(\?|$)/i.test(v) || v.startsWith("/")) {
      return `<img src="${esc(v)}" alt="" class="mp-ca-maq-svgico" decoding="async" />`;
    }
    return `<i class="fa-solid ${esc(v)}" aria-hidden="true"></i>`;
  }

  function mpCaExtrairYouTubeId(rawUrl) {
    const raw = String(rawUrl || "").trim();
    if (!raw) return null;
    try {
      const u = new URL(raw, window.location.origin);
      const host = (u.hostname || "").toLowerCase();
      const path = u.pathname || "";
      if (host.includes("youtu.be")) {
        const id = path.replace(/^\/+/, "").split(/[/?#]/)[0];
        return id || null;
      }
      if (host.includes("youtube.com") || host.includes("youtube-nocookie.com")) {
        const v = u.searchParams.get("v");
        if (v) return v;
        const m = path.match(/\/(embed|shorts|live)\/([A-Za-z0-9_-]{6,})/);
        if (m && m[2]) return m[2];
      }
    } catch (_) {
      const m = raw.match(/(?:youtu\.be\/|youtube\.com\/(?:watch\?v=|embed\/|shorts\/|live\/))([A-Za-z0-9_-]{6,})/i);
      if (m && m[1]) return m[1];
    }
    return null;
  }

  /** URL de iframe (youtube-nocookie) para gravar no campo `video` — igual ao fluxo em `aprender.js`. */
  function mpCaNormalizarUrlYoutubeEmbed(rawUrl) {
    const raw = String(rawUrl || "").trim();
    if (!raw) return "";
    if (/youtube-nocookie\.com\/embed\//i.test(raw)) return raw.split(/[?#]/)[0];
    const id = mpCaExtrairYouTubeId(raw);
    if (!id) return "";
    return `https://www.youtube-nocookie.com/embed/${id}`;
  }

  function updateEmpty() {
    const n = $$(".mp-ca-maq-row", listEl).length;
    if (emptyEl) emptyEl.style.display = n ? "none" : "";
    if (countEl) countEl.textContent = String(n);
  }

  /** URL da imagem de apoio (enunciado) — alinhado a `imagem_url` no CRM. */
  function syncMaqSupportPreview(row) {
    const hid = $(".mp-ca-maq-support-url", row);
    if (!hid) return;
    const u = (hid.value || "").trim();
    const wrap = $(".mp-ca-maq-apoio-preview", row);
    const img = $(".mp-ca-maq-apoio-preview__img", row);
    if (!img) return;
    if (u) {
      img.src = u;
      if (wrap) wrap.removeAttribute("hidden");
    } else {
      img.removeAttribute("src");
      if (wrap) wrap.setAttribute("hidden", "");
    }
  }

  function wireSupportFileToHidden(row, fileSelector) {
    const file = $(fileSelector, row);
    const hid = $(".mp-ca-maq-support-url", row);
    if (!file || !hid) return;
    file.addEventListener("change", () => {
      const f = file.files && file.files[0];
      if (!f) {
        hid.value = "";
        syncMaqSupportPreview(row);
        return;
      }
      const reader = new FileReader();
      reader.onload = () => {
        hid.value = reader.result || "";
        syncMaqSupportPreview(row);
      };
      reader.readAsDataURL(f);
    });
  }

  function bindSupportUrlInteractions(row) {
    const tipo = row.getAttribute("data-tipo");
    const map = {
      text_input: ".mp-ca-maq-ti__file",
      fill_blanks: ".mp-ca-maq-fb__file",
    };
    if (tipo && map[tipo]) wireSupportFileToHidden(row, map[tipo]);
    syncMaqSupportPreview(row);
  }

  function multipleChoiceDetail(enunciado, instrucoes, fileId) {
    const ins = instrucoes || "Selecione todas as alternativas corretas";
    const letters = ["A", "B", "C", "D"];
    const opts = letters
      .map((L) => {
        const optId = `${fileId}_opt_${L.toLowerCase()}`;
        return `
      <div class="mp-ca-maq-mc-opt" data-letra="${L}">
        <input type="checkbox" class="mp-ca-maq-mc-opt__correct" aria-label="Marcar opção ${L} como correta" />
        <span class="mp-ca-maq-mc-opt__badge">${L}</span>
        <div class="mp-ca-maq-mc-opt__body">
          <div class="mp-ca-maq-mc-opt__mode" role="group" aria-label="Tipo da opção ${L}">
            <button type="button" class="mp-ca-maq-mc-opt__mode-btn is-active" data-mode="texto">Texto</button>
            <button type="button" class="mp-ca-maq-mc-opt__mode-btn" data-mode="imagem">Imagem</button>
          </div>
          <div class="mp-ca-maq-mc-opt__panel mp-ca-maq-mc-opt__panel--texto">
            <input type="text" class="mp-ca-input mp-ca-maq-mc-opt__text" placeholder="Texto da opção ${L} (como o aluno vê)" />
          </div>
          <div class="mp-ca-maq-mc-opt__panel mp-ca-maq-mc-opt__panel--imagem" hidden>
            <input type="hidden" class="mp-ca-maq-mc-opt__img-data" value="" autocomplete="off" />
            <label class="mp-ca-upload mp-ca-maq-mc-opt-upload" for="${optId}_file">
              <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
              <span class="mp-ca-upload__text">
                <span class="mp-ca-upload__title mp-ca-maq-mc-opt-upload__title">Carregar imagem da opção ${L}</span>
                <span class="mp-ca-upload__hint">PNG, JPG ou GIF (máx. 5 MB)</span>
              </span>
            </label>
            <input type="file" id="${optId}_file" class="visually-hidden mp-ca-maq-mc-opt__file" accept="image/png,image/jpeg,image/gif,image/webp" />
            <div class="mp-ca-maq-mc-opt__img-preview" aria-live="polite"></div>
            <input type="text" class="mp-ca-input mp-ca-maq-mc-opt__img-alt" placeholder="Descrição da imagem (opcional, acessibilidade)" />
          </div>
        </div>
      </div>`;
      })
      .join("");

    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-mc">
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-mc__enunciado" rows="4" placeholder="Ex.: Pergunta ou frase a completar — o enunciado principal que o aluno lê em destaque.">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <input id="${fileId}_inst" type="text" class="mp-ca-input mp-ca-maq-mc__instrucoes" value="${esc(ins)}" placeholder="Ex.: Marca todas as respostas corretas." />
        </div>
        <div class="mp-ca-maq-mc-options-head">
          <span class="mp-ca-maq-label mp-ca-maq-mc-options-head__title">Opções de Resposta</span>
          <span class="mp-ca-maq-mc-options-hint">Texto ou imagem em cada opção — marque as corretas</span>
        </div>
        <div class="mp-ca-maq-mc-options">${opts}</div>
        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function cmColCellHtml(colLabel, fileId, side, par) {
    const uid = `${fileId}_${side}${par}`;
    return `
          <div class="mp-ca-maq-cm-pair__col">
            <label class="mp-ca-maq-label">${colLabel}</label>
            <div class="mp-ca-maq-cm-cell" data-side="${side}">
              <div class="mp-ca-maq-cm-cell__mode" role="group" aria-label="Tipo da opção ${colLabel}">
                <button type="button" class="mp-ca-maq-cm-cell__mode-btn is-active" data-mode="texto">Texto</button>
                <button type="button" class="mp-ca-maq-cm-cell__mode-btn" data-mode="imagem">Imagem</button>
              </div>
              <div class="mp-ca-maq-cm-cell__panel mp-ca-maq-cm-cell__panel--texto">
                <input
                  type="text"
                  id="${uid}"
                  class="mp-ca-input mp-ca-maq-cm-cell__text"
                  placeholder="${side === "a" ? "Termo ou frase (coluna A) — ex.: Ônibus" : "Correspondência (coluna B) — ex.: Transporte público"}"
                />
              </div>
              <div class="mp-ca-maq-cm-cell__panel mp-ca-maq-cm-cell__panel--imagem" hidden>
                <input type="hidden" class="mp-ca-maq-cm-cell__img-data" value="" autocomplete="off" />
                <label class="mp-ca-upload mp-ca-maq-cm-cell-upload" for="${uid}_file">
                  <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
                  <span class="mp-ca-upload__text">
                    <span class="mp-ca-upload__title mp-ca-maq-cm-cell-upload__title">Carregar imagem</span>
                    <span class="mp-ca-upload__hint">PNG, JPG ou GIF (máx. 5 MB)</span>
                  </span>
                </label>
                <input type="file" id="${uid}_file" class="visually-hidden mp-ca-maq-cm-cell__file" accept="image/png,image/jpeg,image/gif,image/webp" />
                <div class="mp-ca-maq-cm-cell__img-preview" aria-live="polite"></div>
                <input type="text" class="mp-ca-input mp-ca-maq-cm-cell__img-alt" placeholder="Descrição da imagem (opcional, acessibilidade)" />
              </div>
            </div>
          </div>`;
  }

  /** Atalho consola mp-ca-exercicios-only: 3 pares; fluxo normal mantém 5. */
  function readCmPairCount() {
    try {
      if (sessionStorage.getItem("mp_ca_exercicios_only") === "1") {
        const n = parseInt(String(sessionStorage.getItem("mp_ca_exercicios_only_cm_pairs") || "3"), 10);
        if (Number.isFinite(n) && n >= CM_MIN_PAIRS && n <= CM_MAX_PAIRS) return n;
        return 3;
      }
    } catch (_) {}
    return 5;
  }

  function cmPairOuterHtml(fileId, par) {
    const p = Number(par) || 1;
    return `
        <div class="mp-ca-maq-cm-pair" data-par="${p}">
          <button type="button" class="mp-ca-maq-cm-pair__del" data-act="cm-remove-pair" aria-label="Excluir Par ${p}" title="Excluir Par">
            <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
            <span>Excluir Par</span>
          </button>
          ${cmColCellHtml(`Coluna A - Par ${p}`, fileId, "a", p)}
          ${cmColCellHtml(`Coluna B - Par ${p}`, fileId, "b", p)}
        </div>`;
  }

  function getCmFileIdFromRow(row) {
    const enun = $(".mp-ca-maq-cm__enunciado", row);
    if (!enun?.id) return "";
    return enun.id.endsWith("_enun") ? enun.id.slice(0, -"_enun".length) : enun.id;
  }

  function cmRenumberPairs(row) {
    const fileId = getCmFileIdFromRow(row);
    $$(".mp-ca-maq-cm-pair", row).forEach((pair, i) => {
      const p = i + 1;
      pair.setAttribute("data-par", String(p));
      const cols = $$(".mp-ca-maq-cm-pair__col", pair);
      if (cols[0]) {
        const labA = $(".mp-ca-maq-label", cols[0]);
        if (labA) labA.textContent = `Coluna A - Par ${p}`;
      }
      if (cols[1]) {
        const labB = $(".mp-ca-maq-label", cols[1]);
        if (labB) labB.textContent = `Coluna B - Par ${p}`;
      }
      const del = $(".mp-ca-maq-cm-pair__del", pair);
      if (del) {
        del.setAttribute("aria-label", `Excluir Par ${p}`);
        del.setAttribute("title", "Excluir Par");
      }
      ["a", "b"].forEach((side) => {
        const cell = $(`.mp-ca-maq-cm-cell[data-side="${side}"]`, pair);
        if (!cell || !fileId) return;
        const uid = `${fileId}_${side}${p}`;
        const txt = $(".mp-ca-maq-cm-cell__text", cell);
        if (txt) txt.id = uid;
        const file = $(".mp-ca-maq-cm-cell__file", cell);
        const lab = $(".mp-ca-maq-cm-cell-upload", cell);
        if (file) file.id = `${uid}_file`;
        if (lab) lab.setAttribute("for", `${uid}_file`);
      });
    });
    cmSyncPairActions(row);
  }

  function cmSyncPairActions(row) {
    const n = $$(".mp-ca-maq-cm-pair", row).length;
    const addBtn = row.querySelector('[data-act="cm-add-pair"]');
    if (addBtn) addBtn.hidden = n >= CM_MAX_PAIRS;
    $$(".mp-ca-maq-cm-pair__del", row).forEach((btn) => {
      btn.hidden = n <= CM_MIN_PAIRS;
    });
  }

  function cmAddPair(row) {
    const pairsWrap = $(".mp-ca-maq-cm-pairs", row);
    if (!pairsWrap) return false;
    const n = $$(".mp-ca-maq-cm-pair", row).length;
    if (n >= CM_MAX_PAIRS) return false;
    const fileId = getCmFileIdFromRow(row);
    if (!fileId) return false;
    const wrap = document.createElement("div");
    wrap.innerHTML = cmPairOuterHtml(fileId, n + 1).trim();
    const pair = wrap.firstElementChild;
    pairsWrap.appendChild(pair);
    $$(".mp-ca-maq-cm-cell", pair).forEach(bindCmCell);
    cmRenumberPairs(row);
    return true;
  }

  function cmRemovePair(row, pairEl) {
    if (!pairEl || !row.contains(pairEl)) return false;
    if ($$(".mp-ca-maq-cm-pair", row).length <= CM_MIN_PAIRS) return false;
    pairEl.remove();
    cmRenumberPairs(row);
    return true;
  }

  function cmEnsurePairCount(row, targetCount) {
    const want = Math.max(CM_MIN_PAIRS, Math.min(CM_MAX_PAIRS, Number(targetCount) || CM_MIN_PAIRS));
    let guard = 0;
    while ($$(".mp-ca-maq-cm-pair", row).length < want && guard++ < 40) {
      if (!cmAddPair(row)) break;
    }
    guard = 0;
    while ($$(".mp-ca-maq-cm-pair", row).length > want && guard++ < 40) {
      const pairs = $$(".mp-ca-maq-cm-pair", row);
      if (!pairs.length || !cmRemovePair(row, pairs[pairs.length - 1])) break;
    }
    cmRenumberPairs(row);
  }

  function columnMatchingDetail(enunciado, instrucoes, fileId) {
    const ins =
      instrucoes || "Conecte as palavras da coluna A com suas definições na coluna B";
    const nPares = readCmPairCount();
    const rows = Array.from({ length: nPares }, (_, i) => cmPairOuterHtml(fileId, i + 1)).join("");

    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-cm">
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-cm__enunciado" rows="4" placeholder="Ex.: Liga cada elemento da coluna A ao que lhe corresponde na coluna B.">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <input id="${fileId}_inst" type="text" class="mp-ca-input mp-ca-maq-cm__instrucoes" value="${esc(ins)}" placeholder="Ex.: Arrasta ou clica para formar os pares corretos." />
        </div>
        <div class="mp-ca-maq-cm-section">
          <h3 class="mp-ca-maq-cm-section__title">Pares de Correspondência</h3>
          <p class="mp-ca-maq-cm-section__desc">
            Em cada coluna, use texto ou imagem. Os alunos verão as opções numa ordem aleatória e terão de as ligar.
          </p>
          <div class="mp-ca-maq-cm-pairs">${rows}</div>
          <div class="mp-ca-maq-cm-pair-actions">
            <button type="button" class="mp-ca-maq-cm__add-pair" data-act="cm-add-pair" aria-label="Adicionar par">
              <span class="mp-ca-maq-cm__add-pair-plus" aria-hidden="true"><span class="mp-ca-maq-cm__add-pair-plus-char">+</span></span>
              <span class="mp-ca-maq-cm__add-pair-label">Adicionar par</span>
            </button>
          </div>
        </div>
        <div class="mp-ca-maq-cm-info" role="status">
          <span class="mp-ca-maq-cm-info__icon" aria-hidden="true"><i class="fa-solid fa-circle-info"></i></span>
          <p class="mp-ca-maq-cm-info__text">
            Os alunos verão as opções numa ordem aleatória e terão de as conectar corretamente.
          </p>
        </div>
        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  /** Lacunas marcadas por palavra — «Escrever» (text_input). Alunos veem várias lacunas na mesma frase. */
  const TI_MAX_GAPS = 12;
  /** Lacunas no modo «Selecionar» (fill_blanks) — mesmo teto que «Escrever». */
  const FB_MAX_GAPS = 12;
  /** Palavras incorretas extra para o banco (além das corretas vindas das lacunas). */
  const FB_MAX_DISTRACTORS = 12;
  /** Variações extra por lacuna (além da palavra original na frase). */
  const TI_SYN_FIELDS = 2;
  const IMP_MAX_AREAS = 2;
  const DO_INITIAL_LINES = 5;
  const DO_MAX_LINES = 15;
  const CM_MIN_PAIRS = 2;
  const CM_MAX_PAIRS = 10;

  function tiParseTokens(full) {
    const tokens = [];
    const re = /\S+/g;
    let m;
    while ((m = re.exec(full)) !== null) {
      tokens.push({
        start: m.index,
        end: m.index + m[0].length,
        text: m[0],
        idx: tokens.length,
      });
    }
    return tokens;
  }

  function tiGetGaps(row) {
    const el = $(".mp-ca-maq-ti__gaps", row);
    if (!el || !el.value) return [];
    try {
      const a = JSON.parse(el.value);
      return Array.isArray(a) ? a.map(Number).filter((n) => Number.isFinite(n)) : [];
    } catch (_) {
      return [];
    }
  }

  function tiSetGaps(row, indices) {
    const el = $(".mp-ca-maq-ti__gaps", row);
    if (el) el.value = JSON.stringify(indices.slice().sort((a, b) => a - b));
  }

  function tiCollectSynonymValues(row) {
    const perGap = [];
    $$(".mp-ca-maq-ti__syn-block", row).forEach((block) => {
      const vals = $$(".mp-ca-maq-ti__syn", block).map((inp) => (inp.value || "").trim());
      perGap.push(vals);
    });
    return perGap;
  }

  function tiSynonymsHtml(fileId, gapSlot, wordLabel, values) {
    const v = Array.isArray(values) ? values : [];
    const w = esc(wordLabel || "…");
    const inputs = Array.from({ length: TI_SYN_FIELDS }, (_, i) => {
      const val = esc(v[i] || "");
      const ph = i === 0 ? "Outra forma aceite (sinónimo, sem acento, etc.)" : "Segunda variação opcional";
      return `<input type="text" id="${fileId}_syn_${gapSlot}_${i}" class="mp-ca-input mp-ca-maq-ti__syn" data-syn-i="${i}" value="${val}" placeholder="${ph}" />`;
    }).join("");
    return `
      <div class="mp-ca-maq-ti__syn-block" data-gap-slot="${gapSlot}">
        <div class="mp-ca-maq-ti__stephead mp-ca-maq-ti__stephead--sub">
          <span class="mp-ca-maq-ti__stepn">3</span>
          <span class="mp-ca-maq-ti__steplab">Respostas aceites para «${w}» (até ${TI_SYN_FIELDS} variações; a palavra original da frase já conta)</span>
        </div>
        <div class="mp-ca-maq-ti__syn-inputs">${inputs}</div>
      </div>`;
  }

  function tiRefresh(row, fileId) {
    const fraseEl = $(".mp-ca-maq-ti__frase", row);
    const full = (fraseEl && fraseEl.value) || "";
    const tokens = tiParseTokens(full);
    let gaps = tiGetGaps(row)
      .filter((i) => i >= 0 && i < tokens.length)
      .slice(0, TI_MAX_GAPS);
    const uniq = [];
    gaps.forEach((i) => {
      if (!uniq.includes(i)) uniq.push(i);
    });
    gaps = uniq.slice(0, TI_MAX_GAPS);
    tiSetGaps(row, gaps);

    const tokenWrap = $(".mp-ca-maq-ti__tokens", row);
    const badge = $(".mp-ca-maq-ti__badge", row);
    if (badge) badge.textContent = `${gaps.length}/${TI_MAX_GAPS} selecionadas`;

    if (tokenWrap) {
      if (!tokens.length) {
        tokenWrap.innerHTML =
          '<span class="mp-ca-maq-ti__tokens-empty">Começa por escrever a frase completa no passo 1; depois as palavras aparecem aqui para escolheres as lacunas.</span>';
      } else {
        tokenWrap.innerHTML = tokens
          .map((t) => {
            const sel = gaps.includes(t.idx);
            return `<button type="button" class="mp-ca-maq-ti__tok${sel ? " is-selected" : ""}" data-widx="${t.idx}">${esc(t.text)}</button>`;
          })
          .join("");
      }
    }

    const prevVals = tiCollectSynonymValues(row);
    const synWrap = $(".mp-ca-maq-ti__syn-wrap", row);
    if (synWrap) {
      if (gaps.length === 0) {
        synWrap.innerHTML = "";
      } else {
        const sorted = gaps.slice().sort((a, b) => a - b);
        synWrap.innerHTML = sorted
          .map((gi, slot) => {
            const word = tokens[gi] ? tokens[gi].text : "";
            const saved = prevVals[slot] || [];
            return tiSynonymsHtml(fileId, slot, word, saved);
          })
          .join("");
      }
    }
  }

  function textInputDetail(enunciado, instrucoes, fileId) {
    const ins =
      instrucoes ||
      "Leia a frase com atenção e escreva a palavra que melhor a completa";
    const example = "";
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-ti">
        <input type="hidden" class="mp-ca-maq-ti__gaps" value="[]" autocomplete="off" />
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-ti__enunciado" rows="4" placeholder="Contexto ou pergunta antes da frase com lacunas — opcional se o foco for só a frase abaixo.">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <textarea id="${fileId}_inst" class="mp-ca-input mp-ca-maq-ti__instrucoes" rows="3" placeholder="Ex.: Lê a frase e escreve a palavra em falta em cada espaço.">${esc(ins)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <span class="mp-ca-maq-label">Imagem de apoio <span class="mp-ca-maq-label-opt">(opcional)</span></span>
          <label class="mp-ca-upload mp-ca-maq-ti-upload" for="${fileId}_file">
            <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
            <span class="mp-ca-upload__text">
              <span class="mp-ca-upload__title mp-ca-maq-ti-upload__title">Clique para carregar uma imagem</span>
              <span class="mp-ca-upload__hint">PNG, JPG ou GIF (max. 5MB)</span>
            </span>
          </label>
          <input type="file" id="${fileId}_file" class="visually-hidden mp-ca-maq-ti__file" accept="image/png,image/jpeg,image/gif" />
          <input type="hidden" class="mp-ca-maq-support-url" value="" autocomplete="off" />
          <div class="mp-ca-maq-apoio-preview" hidden>
            <img class="mp-ca-maq-apoio-preview__img" alt="" loading="lazy" decoding="async" />
          </div>
        </div>

        <div class="mp-ca-maq-ti__section-title">Estrutura da frase</div>

        <div class="mp-ca-maq-ti__block">
          <div class="mp-ca-maq-ti__stephead">
            <span class="mp-ca-maq-ti__stepn">1</span>
            <span class="mp-ca-maq-ti__steplab">Escreva a frase completa</span>
          </div>
          <textarea id="${fileId}_frase" class="mp-ca-input mp-ca-maq-ti__frase" rows="3" placeholder="Frase completa com todas as palavras; depois marcas no passo 2 quais viram lacunas. Ex.: A capital de Portugal é Lisboa.">${esc(example)}</textarea>
        </div>

        <div class="mp-ca-maq-ti__tip">
          <span class="mp-ca-maq-ti__tip-icon" aria-hidden="true"><i class="fa-solid fa-lightbulb"></i></span>
          <p class="mp-ca-maq-ti__tip-text">Clique nas palavras da frase abaixo para as marcar como lacunas (até ${TI_MAX_GAPS} palavras)</p>
        </div>

        <div class="mp-ca-maq-ti__block">
          <div class="mp-ca-maq-ti__steprow">
            <div class="mp-ca-maq-ti__stephead">
              <span class="mp-ca-maq-ti__stepn">2</span>
              <span class="mp-ca-maq-ti__steplab">Clique nas palavras para as ocultar (máx. ${TI_MAX_GAPS})</span>
            </div>
            <span class="mp-ca-maq-ti__badge">0/${TI_MAX_GAPS} selecionadas</span>
          </div>
          <div class="mp-ca-maq-ti__tokens-wrap">
            <div class="mp-ca-maq-ti__tokens"></div>
          </div>
        </div>

        <div class="mp-ca-maq-ti__syn-wrap"></div>

        <div class="mp-ca-maq-ti__footnote" role="status">
          <span class="mp-ca-maq-ti__footnote-icon" aria-hidden="true"><i class="fa-solid fa-circle-info"></i></span>
          <p class="mp-ca-maq-ti__footnote-text">Os alunos são avaliados lacuna a lacuna; em cada uma vale qualquer resposta da lista (palavra original da frase + variações que indicar em baixo)</p>
        </div>

        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function impNormRectToPolygon(nx1, ny1, nx2, ny2) {
    const a = (x) => Math.max(0, Math.min(1, x));
    const x1 = a(Math.min(nx1, nx2));
    const x2 = a(Math.max(nx1, nx2));
    const y1 = a(Math.min(ny1, ny2));
    const y2 = a(Math.max(ny1, ny2));
    return {
      polygon: [
        { x: x1, y: y1 },
        { x: x2, y: y1 },
        { x: x2, y: y2 },
        { x: x1, y: y2 },
      ],
    };
  }

  function impGetAreas(row) {
    const el = $(".mp-ca-maq-imp__areas-json", row);
    if (!el || !el.value) return [];
    try {
      const a = JSON.parse(el.value);
      return Array.isArray(a) ? a : [];
    } catch (_) {
      return [];
    }
  }

  function impSetAreas(row, areas) {
    const el = $(".mp-ca-maq-imp__areas-json", row);
    if (el) el.value = JSON.stringify(areas.slice(0, IMP_MAX_AREAS));
  }

  function impRefreshImpUi(row) {
    const areas = impGetAreas(row);
    const wrap = $(".mp-ca-maq-imp__regions", row);
    const list = $(".mp-ca-maq-imp__list", row);
    const status = $(".mp-ca-maq-imp__status", row);
    const img = $(".mp-ca-maq-imp__img", row);
    const addBtn = $(".mp-ca-maq-imp__btn-add", row);

    if (status) status.textContent = `${areas.length} de ${IMP_MAX_AREAS} áreas criadas`;
    if (addBtn) addBtn.disabled = areas.length >= IMP_MAX_AREAS;

    if (wrap) {
      wrap.innerHTML = areas
        .map((item, i) => {
          const poly = item && item.polygon ? item.polygon : [];
          if (poly.length < 3) return "";
          const xs = poly.map((p) => p.x);
          const ys = poly.map((p) => p.y);
          const minx = Math.min(...xs);
          const maxx = Math.max(...xs);
          const miny = Math.min(...ys);
          const maxy = Math.max(...ys);
          return `<div class="mp-ca-maq-imp__region" style="left:${minx * 100}%;top:${miny * 100}%;width:${(maxx - minx) * 100}%;height:${(maxy - miny) * 100}%"><span class="mp-ca-maq-imp__region-tag">${i + 1}</span></div>`;
        })
        .join("");
    }

    if (list) {
      list.innerHTML = areas
        .map((item, i) => {
          const poly = item && item.polygon ? item.polygon : [];
          let wPx = 0;
          let hPx = 0;
          if (poly.length >= 3 && img && img.naturalWidth) {
            const xs = poly.map((p) => p.x);
            const ys = poly.map((p) => p.y);
            wPx = Math.round((Math.max(...xs) - Math.min(...xs)) * img.naturalWidth);
            hPx = Math.round((Math.max(...ys) - Math.min(...ys)) * img.naturalHeight);
          }
          const dim = wPx && hPx ? ` (${wPx}×${hPx}px)` : "";
          return `<li class="mp-ca-maq-imp__list-item">
            <span class="mp-ca-maq-imp__list-text">${i + 1} Área ${i + 1}${dim}</span>
            <button type="button" class="mp-ca-maq-imp__list-del" data-act="imp-del-area" data-area-index="${i}" aria-label="Remover área ${i + 1}"><i class="fa-regular fa-trash-can" aria-hidden="true"></i></button>
          </li>`;
        })
        .join("");
    }
  }

  function fbGetGaps(row) {
    const el = $(".mp-ca-maq-fb__gaps", row);
    if (!el || !el.value) return [];
    try {
      const a = JSON.parse(el.value);
      return Array.isArray(a) ? a.map(Number).filter((n) => Number.isFinite(n)) : [];
    } catch (_) {
      return [];
    }
  }

  function fbSetGaps(row, indices) {
    const el = $(".mp-ca-maq-fb__gaps", row);
    if (el) el.value = JSON.stringify(indices.slice().sort((a, b) => a - b));
  }

  function fbPreviewSentenceHtml(full, sortedGapIdx, tokens) {
    if (!sortedGapIdx.length) {
      return '<span class="mp-ca-maq-fb__preview-muted">Marca lacunas no passo 2 para pré-visualizar como o aluno vê a frase.</span>';
    }
    let html = "";
    let prevEnd = 0;
    sortedGapIdx.forEach((gi) => {
      const w = tokens[gi];
      if (!w) return;
      html += esc(full.slice(prevEnd, w.start));
      html += '<span class="mp-ca-maq-fb__blank" aria-hidden="true"></span>';
      prevEnd = w.end;
    });
    html += esc(full.slice(prevEnd));
    return html;
  }

  function fbBankHtml(distractors, correctWords) {
    const wrong = distractors
      .filter(Boolean)
      .map((d) => `<span class="mp-ca-maq-fb__pill mp-ca-maq-fb__pill--wrong">${esc(d)}</span>`)
      .join("");
    const ok = correctWords
      .filter(Boolean)
      .map(
        (c) =>
          `<span class="mp-ca-maq-fb__pill mp-ca-maq-fb__pill--ok"><i class="fa-solid fa-check" aria-hidden="true"></i> ${esc(c)}</span>`
      )
      .join("");
    const body = wrong + ok;
    return body || '<span class="mp-ca-maq-fb__preview-muted">—</span>';
  }

  function fbRefresh(row, fileId) {
    const fraseEl = $(".mp-ca-maq-fb__frase", row);
    const full = (fraseEl && fraseEl.value) || "";
    const tokens = tiParseTokens(full);
    let gaps = fbGetGaps(row)
      .filter((i) => i >= 0 && i < tokens.length)
      .slice(0, FB_MAX_GAPS);
    const uniq = [];
    gaps.forEach((i) => {
      if (!uniq.includes(i)) uniq.push(i);
    });
    gaps = uniq.slice(0, FB_MAX_GAPS);
    fbSetGaps(row, gaps);

    const badge = $(".mp-ca-maq-fb__badge", row);
    if (badge) badge.textContent = `${gaps.length}/${FB_MAX_GAPS} selecionadas`;

    const tokenWrap = $(".mp-ca-maq-fb__tokens", row);
    if (tokenWrap) {
      if (!tokens.length) {
        tokenWrap.innerHTML =
          '<span class="mp-ca-maq-fb__tokens-empty">Escreve primeiro a frase no passo 1; as palavras surgem aqui para marcares quais são lacunas.</span>';
      } else {
        tokenWrap.innerHTML = tokens
          .map((t) => {
            const sel = gaps.includes(t.idx);
            return `<button type="button" class="mp-ca-maq-fb__tok${sel ? " is-selected" : ""}" data-widx="${t.idx}">${esc(t.text)}</button>`;
          })
          .join("");
      }
    }

    const sorted = gaps.slice().sort((a, b) => a - b);
    const previewInner = $(".mp-ca-maq-fb__preview-inner", row);
    if (previewInner) previewInner.innerHTML = fbPreviewSentenceHtml(full, sorted, tokens);

    const distVals = $$(".mp-ca-maq-fb__dist", row).map((inp) => (inp.value || "").trim());
    const correctWords = sorted.map((gi) => (tokens[gi] ? tokens[gi].text : "")).filter(Boolean);
    const bankInner = $(".mp-ca-maq-fb__bank-inner", row);
    if (bankInner) bankInner.innerHTML = fbBankHtml(distVals, correctWords);

    const addBtn = $(".mp-ca-maq-fb__add-dist", row);
    const wrap = $(".mp-ca-maq-fb__distractors", row);
    if (addBtn && wrap) {
      const n = $$(".mp-ca-maq-fb__dist", wrap).length;
      addBtn.style.display = n >= FB_MAX_DISTRACTORS ? "none" : "";
    }
  }

  function fillBlanksDetail(enunciado, instrucoes, fileId) {
    const ins =
      instrucoes ||
      "Leia a frase com atenção e selecione a palavra que melhor a completa entre as opções abaixo";
    const example = "";
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-fb">
        <input type="hidden" class="mp-ca-maq-fb__gaps" value="[]" autocomplete="off" />
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-fb__enunciado" rows="4" placeholder="Contexto ou pergunta — o aluno vê isto antes da frase com lacunas e banco de palavras.">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <textarea id="${fileId}_inst" class="mp-ca-input mp-ca-maq-fb__instrucoes" rows="3" placeholder="Ex.: Escolhe a palavra certa em cada lacuna a partir do banco de opções.">${esc(ins)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <span class="mp-ca-maq-label">Imagem de apoio <span class="mp-ca-maq-label-opt">(opcional)</span></span>
          <label class="mp-ca-upload mp-ca-maq-fb-upload" for="${fileId}_file">
            <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
            <span class="mp-ca-upload__text">
              <span class="mp-ca-upload__title mp-ca-maq-fb-upload__title">Clique para carregar uma imagem</span>
              <span class="mp-ca-upload__hint">PNG, JPG ou GIF (max. 5MB)</span>
            </span>
          </label>
          <input type="file" id="${fileId}_file" class="visually-hidden mp-ca-maq-fb__file" accept="image/png,image/jpeg,image/gif" />
          <input type="hidden" class="mp-ca-maq-support-url" value="" autocomplete="off" />
          <div class="mp-ca-maq-apoio-preview" hidden>
            <img class="mp-ca-maq-apoio-preview__img" alt="" loading="lazy" decoding="async" />
          </div>
        </div>

        <div class="mp-ca-maq-fb__section-title">Estrutura da frase</div>

        <div class="mp-ca-maq-fb__block">
          <div class="mp-ca-maq-fb__stephead">
            <span class="mp-ca-maq-fb__stepn">1</span>
            <span class="mp-ca-maq-fb__steplab">Escreva a frase completa</span>
          </div>
          <textarea id="${fileId}_frase" class="mp-ca-input mp-ca-maq-fb__frase" rows="3" placeholder="Frase completa; no passo 2 indicas que palavras são lacunas. Ex.: Os golfinhos são mamíferos marinhos.">${esc(example)}</textarea>
        </div>

        <div class="mp-ca-maq-fb__tip">
          <span class="mp-ca-maq-fb__tip-icon" aria-hidden="true"><i class="fa-solid fa-circle-info"></i></span>
          <p class="mp-ca-maq-fb__tip-text">Clique nas palavras da frase abaixo para as marcar como lacunas (até ${FB_MAX_GAPS} palavras)</p>
        </div>

        <div class="mp-ca-maq-fb__block">
          <div class="mp-ca-maq-fb__steprow">
            <div class="mp-ca-maq-fb__stephead">
              <span class="mp-ca-maq-fb__stepn">2</span>
              <span class="mp-ca-maq-fb__steplab">Clique nas palavras para as ocultar (máx. ${FB_MAX_GAPS})</span>
            </div>
            <span class="mp-ca-maq-fb__badge">0/${FB_MAX_GAPS} selecionadas</span>
          </div>
          <div class="mp-ca-maq-fb__tokens-wrap">
            <div class="mp-ca-maq-fb__tokens"></div>
          </div>
        </div>

        <div class="mp-ca-maq-fb__preview-block">
          <span class="mp-ca-maq-fb__preview-label">Pré-visualização (Perspetiva do aluno):</span>
          <div class="mp-ca-maq-fb__preview-box">
            <p class="mp-ca-maq-fb__preview-inner"></p>
          </div>
        </div>

        <div class="mp-ca-maq-fb__block">
          <div class="mp-ca-maq-fb__stephead">
            <span class="mp-ca-maq-fb__stepn">3</span>
            <span class="mp-ca-maq-fb__steplab">Adicione palavras incorretas ao banco de escolha (as corretas vêm das lacunas; aqui só entram distractores)</span>
          </div>
          <div class="mp-ca-maq-fb__distractors">
            <input type="text" id="${fileId}_d0" class="mp-ca-input mp-ca-maq-fb__dist" placeholder="1.ª opção incorreta para o banco (distrator)" />
            <input type="text" id="${fileId}_d1" class="mp-ca-input mp-ca-maq-fb__dist" placeholder="2.ª opção incorreta para o banco" />
            <input type="text" id="${fileId}_d2" class="mp-ca-input mp-ca-maq-fb__dist" placeholder="3.ª opção incorreta para o banco" />
          </div>
          <button type="button" class="mp-ca-maq-fb__add-dist" data-act="fb-add-dist">
            <i class="fa-solid fa-plus" aria-hidden="true"></i> Adicionar outra opção errada (máx. ${FB_MAX_DISTRACTORS})
          </button>
        </div>

        <div class="mp-ca-maq-fb__preview-block mp-ca-maq-fb__preview-block--bank">
          <span class="mp-ca-maq-fb__preview-label">Banco de opções (como o aluno vê):</span>
          <div class="mp-ca-maq-fb__bank-box">
            <div class="mp-ca-maq-fb__bank-inner"></div>
          </div>
        </div>

        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function imageMultiPointsDetail(enunciado, instrucoes, fileId) {
    const ins =
      instrucoes ||
      "Clique na área da imagem que representa a resposta da pergunta acima";
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-imp">
        <input type="hidden" class="mp-ca-maq-imp__areas-json" value="[]" autocomplete="off" />
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-imp__enunciado" rows="4" placeholder="Ex.: Onde está…? / Clica na zona que mostra…">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <textarea id="${fileId}_inst" class="mp-ca-input mp-ca-maq-imp__instrucoes" rows="3" placeholder="Ex.: Observa a imagem e clica na área correta (podes definir até 2 zonas).">${esc(ins)}</textarea>
        </div>

        <div class="mp-ca-maq-imp__upload-head"><span class="mp-ca-maq-imp__upload-num">1</span> Upload da Imagem</div>
        <div class="mp-ca-maq-field mp-ca-maq-imp__upload-field">
          <span class="mp-ca-maq-label">Imagem</span>
          <label class="mp-ca-upload mp-ca-maq-imp-upload" for="${fileId}_file">
            <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
            <span class="mp-ca-upload__text">
              <span class="mp-ca-upload__title mp-ca-maq-imp-upload__title">Carregar imagem para mapear</span>
              <span class="mp-ca-upload__hint">PNG, JPG ou GIF (max. 5MB)</span>
            </span>
          </label>
          <input type="file" id="${fileId}_file" class="visually-hidden mp-ca-maq-imp__file" accept="image/png,image/jpeg,image/gif" />
        </div>

        <div class="mp-ca-maq-imp__stage-wrap">
          <div class="mp-ca-maq-imp__placeholder">Carrega uma imagem acima para desenhar as zonas onde o aluno deve clicar.</div>
          <div class="mp-ca-maq-imp__stage">
            <img id="${fileId}_img" class="mp-ca-maq-imp__img" alt="" referrerpolicy="no-referrer" />
            <div class="mp-ca-maq-imp__regions" aria-hidden="true"></div>
            <div class="mp-ca-maq-imp__draft" aria-hidden="true"></div>
            <div class="mp-ca-maq-imp__hit" tabindex="0" role="presentation" aria-label="Área para desenhar retângulos de resposta"></div>
          </div>
        </div>

        <div class="mp-ca-maq-imp__banner">
          <span class="mp-ca-maq-imp__banner-icon" aria-hidden="true"><i class="fa-solid fa-circle-info"></i></span>
          <p class="mp-ca-maq-imp__banner-text">
            Clique e arraste na imagem para criar áreas clicáveis onde os alunos devem clicar. Pode criar até 2 áreas.
          </p>
        </div>

        <div class="mp-ca-maq-imp__toolbar">
          <button type="button" class="mp-ca-maq-imp__btn mp-ca-maq-imp__btn-add" data-act="imp-add-hint">
            <i class="fa-solid fa-plus" aria-hidden="true"></i> Adicionar Área
          </button>
          <button type="button" class="mp-ca-maq-imp__btn mp-ca-maq-imp__btn-clear" data-act="imp-clear-areas">
            <i class="fa-regular fa-trash-can" aria-hidden="true"></i> Limpar Áreas
          </button>
          <span class="mp-ca-maq-imp__status">0 de 2 áreas criadas</span>
        </div>

        <ul class="mp-ca-maq-imp__list"></ul>

        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function trueFalseDetail(afirmacaoInicial, fileId) {
    const af = String(afirmacaoInicial || "");
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-tf">
        <input type="hidden" class="mp-ca-maq-tf__img-data" value="" autocomplete="off" />
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_af">Afirmação ou pergunta</label>
          <textarea
            id="${fileId}_af"
            class="mp-ca-input mp-ca-maq-tf__afirmacao"
            rows="5"
            placeholder="Ex.: «A água ferve a 100 °C ao nível do mar.» ou uma pergunta de escolha Verdadeiro/Falso."
          >${esc(af)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <span class="mp-ca-maq-label">Resposta correta</span>
          <div class="mp-ca-maq-tf__choices" role="radiogroup" aria-label="Resposta correta">
            <label class="mp-ca-maq-tf__choice mp-ca-maq-tf__choice--true is-selected">
              <input type="radio" name="${fileId}_bool" value="true" class="mp-ca-maq-tf__radio visually-hidden" checked />
              <span class="mp-ca-maq-tf__fake-radio" aria-hidden="true"></span>
              <span class="mp-ca-maq-tf__ico mp-ca-maq-tf__ico--true" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
              <span class="mp-ca-maq-tf__choice-text">
                <span class="mp-ca-maq-tf__choice-title">Verdadeiro</span>
                <span class="mp-ca-maq-tf__choice-sub">A afirmação está correta.</span>
              </span>
            </label>
            <label class="mp-ca-maq-tf__choice mp-ca-maq-tf__choice--false">
              <input type="radio" name="${fileId}_bool" value="false" class="mp-ca-maq-tf__radio visually-hidden" />
              <span class="mp-ca-maq-tf__fake-radio" aria-hidden="true"></span>
              <span class="mp-ca-maq-tf__ico mp-ca-maq-tf__ico--false" aria-hidden="true"><i class="fa-solid fa-xmark"></i></span>
              <span class="mp-ca-maq-tf__choice-text">
                <span class="mp-ca-maq-tf__choice-title">Falso</span>
                <span class="mp-ca-maq-tf__choice-sub">A afirmação está incorreta.</span>
              </span>
            </label>
          </div>
        </div>
        <div class="mp-ca-maq-field">
          <span class="mp-ca-maq-label">Imagem de apoio <span class="mp-ca-maq-label-opt">(opcional)</span></span>
          <label class="mp-ca-upload mp-ca-maq-tf-upload" for="${fileId}_file">
            <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
            <span class="mp-ca-upload__text">
              <span class="mp-ca-upload__title mp-ca-maq-tf-upload__title">Clique para carregar uma imagem</span>
              <span class="mp-ca-upload__hint">PNG, JPG ou GIF (max. 5MB)</span>
            </span>
          </label>
          <input type="file" id="${fileId}_file" class="visually-hidden mp-ca-maq-tf__file" accept="image/png,image/jpeg,image/gif" />
        </div>
        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function dragOrderDetail(enunciado, instrDefault, fileId) {
    const ins = instrDefault || "Ordene as seguintes frases na ordem correta";
    const lines = Array.from({ length: DO_INITIAL_LINES }, (_, i) => {
      const k = i + 1;
      return `
        <div class="mp-ca-maq-do__line" data-line-index="${i}">
          <span class="mp-ca-maq-do__num">${k}</span>
          <input type="text" id="${fileId}_ln_${i}" class="mp-ca-input mp-ca-maq-do__text" placeholder="Texto do ${k}.º passo na ordem certa (ex.: frase ou etapa)" />
        </div>`;
    }).join("");
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-do" data-do-file-id="${fileId}">
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_enun">Enunciado</label>
          <textarea id="${fileId}_enun" class="mp-ca-input mp-ca-maq-do__enunciado" rows="4" placeholder="Ex.: Coloca os passos pela ordem em que acontecem na realidade.">${esc(enunciado)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_inst">Instruções</label>
          <input id="${fileId}_inst" type="text" class="mp-ca-input mp-ca-maq-do__instrucoes" value="${esc(ins)}" placeholder="Ex.: Arrasta as frases até ficarem na sequência correta." />
        </div>

        <div class="mp-ca-maq-do__section-head">
          <span class="mp-ca-maq-do__section-title">Sentenças na ordem Correta</span>
          <button type="button" class="mp-ca-maq-do__add-line" data-act="do-add-line">+ Adicionar sentença</button>
        </div>
        <div class="mp-ca-maq-do__lines">${lines}</div>

        <div class="mp-ca-maq-do__note" role="status">
          <span class="mp-ca-maq-do__dot" aria-hidden="true"></span>
          <span class="mp-ca-maq-do__note-text">Os alunos verão estas frases numa ordem aleatória e terão de as ordenar corretamente.</span>
        </div>

        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function introducaoDetail(texto, fileId) {
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-int">
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_txt">Texto</label>
          <textarea id="${fileId}_txt" class="mp-ca-input mp-ca-maq-int__texto" rows="8" placeholder="Texto de leitura ou explicação para o aluno (parágrafo introdutório, contexto da lição, etc.).">${esc(texto)}</textarea>
        </div>
        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function videoDetail(textoDescricao, urlCampo, fileId) {
    return `
      <div class="mp-ca-maq-row__expand mp-ca-maq-vid">
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_vtxt">Texto</label>
          <textarea id="${fileId}_vtxt" class="mp-ca-input mp-ca-maq-vid__texto" rows="5" placeholder="Opcional: contexto ou pergunta antes do vídeo (ex.: o que observar no vídeo).">${esc(textoDescricao)}</textarea>
        </div>
        <div class="mp-ca-maq-field">
          <label class="mp-ca-maq-label" for="${fileId}_url">Link do YouTube</label>
          <input type="url" id="${fileId}_url" class="mp-ca-input mp-ca-maq-vid__url" placeholder="https://www.youtube.com/watch?v=… ou https://youtu.be/…" value="${esc(urlCampo)}" autocomplete="off" />
        </div>
        <div class="mp-ca-maq-detail-footer">
          <button type="button" class="mp-ca-btn mp-ca-btn--mc-close" data-act="close-detail">
            <i class="fa-solid fa-chevron-up" aria-hidden="true"></i> Fechar
          </button>
        </div>
      </div>`;
  }

  function genericDetail(statement) {
    return `
      <div class="mp-ca-maq-row__expand">
        <textarea class="mp-ca-input mp-ca-maq-row__stmt" rows="3" placeholder="Conteúdo deste bloco…">${esc(statement)}</textarea>
      </div>`;
  }

  function rowHtml(tipo, statement) {
    const m = TYPE_META[tipo] || TYPE_META.multiple_choice;
    const id = uid();
    const fileIdMc = `mc_${id}`;
    const fileIdCm = `cm_${id}`;
    const fileIdTi = `ti_${id}`;
    const fileIdFb = `fb_${id}`;
    const fileIdImp = `imp_${id}`;
    const fileIdTf = `tf_${id}`;
    const fileIdDo = `do_${id}`;
    const fileIdInt = `int_${id}`;
    const fileIdVid = `vid_${id}`;
    let detail = genericDetail(statement);
    if (tipo === "introducao") {
      detail = introducaoDetail(statement, fileIdInt);
    } else if (tipo === "video") {
      detail = videoDetail("", statement, fileIdVid);
    } else if (isMcLikeTipo(tipo)) {
      detail = multipleChoiceDetail(
        statement,
        tipo === "multiple_selection"
          ? "Assinala todas as opções corretas"
          : "Selecione a alternativa correta",
        fileIdMc
      );
    } else if (tipo === "column_matching") {
      detail = columnMatchingDetail(
        statement,
        "Conecte as palavras da coluna A com suas definições na coluna B",
        fileIdCm
      );
    } else if (tipo === "text_input") {
      detail = textInputDetail(
        statement,
        "Leia a frase com atenção e escreva a palavra que melhor a completa",
        fileIdTi
      );
    } else if (tipo === "fill_blanks") {
      detail = fillBlanksDetail(
        statement,
        "Leia a frase com atenção e selecione a palavra que melhor a completa entre as opções abaixo",
        fileIdFb
      );
    } else if (tipo === "image_multi_points") {
      detail = imageMultiPointsDetail(
        statement,
        "Clique na área da imagem que representa a resposta da pergunta acima",
        fileIdImp
      );
    } else if (tipo === "true_false") {
      detail = trueFalseDetail(statement, fileIdTf);
    } else if (tipo === "drag_order") {
      detail = dragOrderDetail(statement, "Ordene as seguintes frases na ordem correta", fileIdDo);
    }

    const previewText = String(statement || "").trim();
    const previewClass = previewText ? "mp-ca-maq-row__preview has-text" : "mp-ca-maq-row__preview";
    const previewLabel = previewText;

    return `
      <div class="mp-ca-maq-row mp-ca-maq-row--stack" data-row-id="${id}" data-tipo="${tipo}">
        <div class="mp-ca-maq-row__headrow">
          <div class="mp-ca-maq-row__head-left">
            <button type="button" class="mp-ca-maq-row__grip" aria-label="Arrastar para reordenar" title="Arrastar">
              <img src="/assets/img/tipos_exe/tabler-icon-grip-vertical.svg" alt="" class="mp-ca-maq-row__grip-img" width="16" height="16" decoding="async" />
            </button>
            <span class="mp-ca-maq-row__type-dot" aria-hidden="true">${renderTipoIcon(m.icon)}</span>
            <div class="mp-ca-maq-row__head-main">
              <div class="mp-ca-maq-row__top">
                <span class="mp-ca-maq-row__n"><span class="mp-ca-maq-row__kind">${esc(rowKindLabel(tipo))}</span> <span class="mp-ca-maq-row__idx">1</span></span>
                <span class="mp-ca-pill">${esc(m.label)}</span>
              </div>
              <p class="${previewClass}" data-role="preview">${esc(previewLabel)}</p>
            </div>
          </div>
          <div class="mp-ca-maq-row__actions">
            <button type="button" class="mp-ca-maq-iconbtn" data-act="dup" aria-label="Duplicar"><img src="/assets/img/tipos_exe/tabler-icon-copy.svg" alt="" class="mp-ca-maq-iconbtn__ico" width="20" height="20" decoding="async" /></button>
            <button type="button" class="mp-ca-maq-iconbtn" data-act="del" aria-label="Eliminar"><img src="/assets/img/tipos_exe/tabler-icon-trash.svg" alt="" class="mp-ca-maq-iconbtn__ico" width="20" height="20" decoding="async" /></button>
            <button type="button" class="mp-ca-maq-iconbtn mp-ca-maq-iconbtn--tog" data-act="tog" aria-expanded="true" aria-label="Recolher ou expandir">
              <img src="/assets/img/tipos_exe/Frame.svg" alt="" class="mp-ca-maq-iconbtn__ico mp-ca-maq-chevron" width="16" height="10" decoding="async" />
            </button>
          </div>
        </div>
        ${detail}
      </div>`;
  }

  function syncRowPreview(row) {
    if (!row) return;
    const tipo = row.getAttribute("data-tipo");
    const map = {
      multiple_choice: ".mp-ca-maq-mc__enunciado",
      column_matching: ".mp-ca-maq-cm__enunciado",
      text_input: ".mp-ca-maq-ti__enunciado",
      fill_blanks: ".mp-ca-maq-fb__enunciado",
      image_multi_points: ".mp-ca-maq-imp__enunciado",
      true_false: ".mp-ca-maq-tf__afirmacao",
      drag_order: ".mp-ca-maq-do__enunciado",
      introducao: ".mp-ca-maq-int__texto",
      video: ".mp-ca-maq-vid__texto",
    };
    const sel = map[tipo] || ".mp-ca-maq-row__stmt";
    const src = $(sel, row);
    let txt = "";
    if (src && "value" in src) txt = String(src.value || "").trim();
    if (!txt) {
      const fallback = $(".mp-ca-maq-row__stmt", row);
      if (fallback) txt = String(fallback.value || "").trim();
    }
    const prev = $('[data-role="preview"]', row);
    if (!prev) return;
    if (txt) {
      prev.textContent = txt;
      prev.classList.add("has-text");
    } else {
      prev.textContent = "";
      prev.classList.remove("has-text");
    }
  }

  function bindTiUpload(row) {
    const file = $(".mp-ca-maq-ti__file", row);
    const lab = $(".mp-ca-maq-ti-upload", row);
    if (!file || !lab) return;
    const title = $(".mp-ca-maq-ti-upload__title", lab);
    file.addEventListener("change", () => {
      const f = file.files && file.files[0];
      if (title) title.textContent = f ? `Selecionado: ${f.name}` : "Clique para carregar uma imagem";
    });
  }

  function bindFbUpload(row) {
    const file = $(".mp-ca-maq-fb__file", row);
    const lab = $(".mp-ca-maq-fb-upload", row);
    if (!file || !lab) return;
    const title = $(".mp-ca-maq-fb-upload__title", lab);
    file.addEventListener("change", () => {
      const f = file.files && file.files[0];
      if (title) title.textContent = f ? `Selecionado: ${f.name}` : "Clique para carregar uma imagem";
    });
  }

  function syncTfChoiceUi(row) {
    const wrap = $(".mp-ca-maq-tf__choices", row);
    if (!wrap) return;
    $$(".mp-ca-maq-tf__choice", wrap).forEach((lab) => {
      const inp = $("input.mp-ca-maq-tf__radio", lab);
      lab.classList.toggle("is-selected", !!(inp && inp.checked));
    });
  }

  function bindTfUpload(row) {
    const file = $(".mp-ca-maq-tf__file", row);
    const lab = $(".mp-ca-maq-tf-upload", row);
    const hidden = $(".mp-ca-maq-tf__img-data", row);
    if (!file || !lab) return;
    const title = $(".mp-ca-maq-tf-upload__title", lab);
    file.addEventListener("change", () => {
      const f = file.files && file.files[0];
      if (title) title.textContent = f ? `Selecionado: ${f.name}` : "Clique para carregar uma imagem";
      if (!hidden) return;
      if (!f) {
        hidden.value = "";
        return;
      }
      const reader = new FileReader();
      reader.onload = () => {
        hidden.value = reader.result || "";
      };
      reader.readAsDataURL(f);
    });
  }

  async function clearMcOptImage(opt, { callApi = true, motivo = "remover" } = {}) {
    if (!opt) return;
    const meta = { contexto: maqImgHostLabel(opt), motivo };
    const hidden = $(".mp-ca-maq-mc-opt__img-data", opt);
    const file = $(".mp-ca-maq-mc-opt__file", opt);
    const lab = $(".mp-ca-maq-mc-opt-upload", opt);
    const title = lab ? $(".mp-ca-maq-mc-opt-upload__title", lab) : null;
    const ref = readImgRepoFromEl(opt, hidden);
    maqImgLog("limpar imagem (UI)", { ...meta, ref });
    if (file) file.value = "";
    if (callApi) await removeAnexoRepo(ref, meta);
    if (hidden) hidden.value = "";
    syncImgRepoDataset(opt, { id: 0, url: "" });
    syncMcOptImgPreview(opt);
    if (title) title.textContent = title.dataset.defaultTitle || "Carregar imagem";
  }

  function setMcOptImageRef(opt, ref) {
    const hidden = $(".mp-ca-maq-mc-opt__img-data", opt);
    if (hidden) hidden.value = String(ref?.url || "").trim();
    syncImgRepoDataset(opt, ref);
    syncMcOptMode(opt, "imagem");
    syncMcOptImgPreview(opt);
    hidden?.dispatchEvent(new Event("input", { bubbles: true }));
    listEl?.dispatchEvent(new Event("input", { bubbles: true }));
    exportDraft();
  }

  function syncMcOptMode(opt, mode) {
    if (!opt) return;
    const prev = opt.dataset.mcMode === "imagem" ? "imagem" : "texto";
    const m = mode === "imagem" ? "imagem" : "texto";
    if (prev === "imagem" && m === "texto") {
      const hidden = $(".mp-ca-maq-mc-opt__img-data", opt);
      if (hidden && String(hidden.value || "").trim()) {
        const ref = readImgRepoFromEl(opt, hidden);
        const file = $(".mp-ca-maq-mc-opt__file", opt);
        hidden.value = "";
        if (file) file.value = "";
        syncImgRepoDataset(opt, { id: 0, url: "" });
        syncMcOptImgPreview(opt);
        void removeAnexoRepo(ref, { contexto: maqImgHostLabel(opt), motivo: "mudar para texto" });
      }
    }
    opt.dataset.mcMode = m;
    $$(".mp-ca-maq-mc-opt__mode-btn", opt).forEach((btn) => {
      btn.classList.toggle("is-active", btn.getAttribute("data-mode") === m);
    });
    const panelText = $(".mp-ca-maq-mc-opt__panel--texto", opt);
    const panelImg = $(".mp-ca-maq-mc-opt__panel--imagem", opt);
    if (panelText) panelText.hidden = m !== "texto";
    if (panelImg) panelImg.hidden = m !== "imagem";
  }

  function syncMcOptImgPreview(opt) {
    const hidden = $(".mp-ca-maq-mc-opt__img-data", opt);
    const preview = $(".mp-ca-maq-mc-opt__img-preview", opt);
    if (!preview) return;
    const src = hidden ? String(hidden.value || "").trim() : "";
    syncImgRepoDataset(opt, readImgRepoFromEl(opt, hidden));
    renderMaqImgPreview(preview, opt, src, clearMcOptImage);
  }

  function bindMcOptUpload(opt) {
    const file = $(".mp-ca-maq-mc-opt__file", opt);
    const lab = $(".mp-ca-maq-mc-opt-upload", opt);
    const hidden = $(".mp-ca-maq-mc-opt__img-data", opt);
    if (!file || !lab || !hidden) return;
    const title = $(".mp-ca-maq-mc-opt-upload__title", lab);
    file.addEventListener("change", () => {
      void (async () => {
        const f = file.files && file.files[0];
        if (!f) return;
        syncMcOptMode(opt, "imagem");
        if (f.size > MAQ_IMG_MAX_BYTES) {
          file.value = "";
          if (title) title.textContent = "Imagem demasiado grande (máx. 5 MB)";
          await window.caAlert?.("A imagem deve ter no máximo 5 MB.");
          return;
        }
        if (!String(mpCaApiToken() || "").trim()) {
          file.value = "";
          await window.caAlert?.("Sessão expirada. Inicie sessão novamente para enviar a imagem.");
          return;
        }
        if (title) title.textContent = "A enviar imagem…";
        const meta = { contexto: maqImgHostLabel(opt) };
        maqImgUploadStart();
        try {
          const oldRef = readImgRepoFromEl(opt, hidden);
          if (oldRef.url || oldRef.id) {
            maqImgLog("substituir: remover imagem antiga", { ...meta, antiga: oldRef });
            await removeAnexoRepo(oldRef, { ...meta, motivo: "substituir" });
          } else {
            maqImgLog("adicionar imagem", meta);
          }
          const uploaded = await uploadAnexoImage(f, meta);
          await preloadImageUrl(uploaded.url);
          setMcOptImageRef(opt, uploaded);
          if (title) title.textContent = `Selecionado: ${f.name}`;
        } catch (e) {
          file.value = "";
          const msg = e && e.message ? e.message : String(e);
          if (title) title.textContent = title.dataset.defaultTitle || "Carregar imagem";
          await window.caAlert?.(`Erro ao enviar imagem: ${msg}`);
          await clearMcOptImage(opt, { callApi: false });
        } finally {
          maqImgUploadDone();
        }
      })();
    });
    if (title && !title.dataset.defaultTitle) {
      title.dataset.defaultTitle = title.textContent;
    }
  }

  function bindMcOpt(opt) {
    if (!opt || opt.dataset.mcBound === "1") return;
    opt.dataset.mcBound = "1";
    const modeWrap = $(".mp-ca-maq-mc-opt__mode", opt);
    modeWrap?.addEventListener("click", (e) => {
      const btn = e.target.closest(".mp-ca-maq-mc-opt__mode-btn");
      if (!btn) return;
      syncMcOptMode(opt, btn.getAttribute("data-mode"));
    });
    bindMcOptUpload(opt);
    syncMcOptMode(opt, opt.dataset.mcMode || "texto");
    syncMcOptImgPreview(opt);
  }

  function bindMultipleChoice(row) {
    if (!$(".mp-ca-maq-mc", row)) return;
    $$(".mp-ca-maq-mc-opt", row).forEach(bindMcOpt);
  }

  async function clearCmCellImage(cell, { callApi = true, motivo = "remover" } = {}) {
    if (!cell) return;
    const meta = { contexto: maqImgHostLabel(cell), motivo };
    const hidden = $(".mp-ca-maq-cm-cell__img-data", cell);
    const file = $(".mp-ca-maq-cm-cell__file", cell);
    const lab = $(".mp-ca-maq-cm-cell-upload", cell);
    const title = lab ? $(".mp-ca-maq-cm-cell-upload__title", lab) : null;
    const ref = readImgRepoFromEl(cell, hidden);
    maqImgLog("limpar imagem (UI)", { ...meta, ref });
    if (file) file.value = "";
    if (callApi) await removeAnexoRepo(ref, meta);
    if (hidden) hidden.value = "";
    syncImgRepoDataset(cell, { id: 0, url: "" });
    syncCmCellImgPreview(cell);
    if (title) title.textContent = title.dataset.defaultTitle || "Carregar imagem";
  }

  function setCmCellImageRef(cell, ref) {
    const hidden = $(".mp-ca-maq-cm-cell__img-data", cell);
    if (hidden) hidden.value = String(ref?.url || "").trim();
    syncImgRepoDataset(cell, ref);
    syncCmCellMode(cell, "imagem");
    syncCmCellImgPreview(cell);
    hidden?.dispatchEvent(new Event("input", { bubbles: true }));
    listEl?.dispatchEvent(new Event("input", { bubbles: true }));
    exportDraft();
  }

  function syncCmCellMode(cell, mode) {
    if (!cell) return;
    const prev = cell.dataset.cmMode === "imagem" ? "imagem" : "texto";
    const m = mode === "imagem" ? "imagem" : "texto";
    if (prev === "imagem" && m === "texto") {
      const hidden = $(".mp-ca-maq-cm-cell__img-data", cell);
      if (hidden && String(hidden.value || "").trim()) void clearCmCellImage(cell, { motivo: "mudar para texto" });
    }
    cell.dataset.cmMode = m;
    $$(".mp-ca-maq-cm-cell__mode-btn", cell).forEach((btn) => {
      btn.classList.toggle("is-active", btn.getAttribute("data-mode") === m);
    });
    const panelText = $(".mp-ca-maq-cm-cell__panel--texto", cell);
    const panelImg = $(".mp-ca-maq-cm-cell__panel--imagem", cell);
    if (panelText) panelText.hidden = m !== "texto";
    if (panelImg) panelImg.hidden = m !== "imagem";
  }

  function syncCmCellImgPreview(cell) {
    const hidden = $(".mp-ca-maq-cm-cell__img-data", cell);
    const preview = $(".mp-ca-maq-cm-cell__img-preview", cell);
    if (!preview) return;
    const src = hidden ? String(hidden.value || "").trim() : "";
    syncImgRepoDataset(cell, readImgRepoFromEl(cell, hidden));
    renderMaqImgPreview(preview, cell, src, clearCmCellImage);
  }

  function bindCmCellUpload(cell) {
    const file = $(".mp-ca-maq-cm-cell__file", cell);
    const lab = $(".mp-ca-maq-cm-cell-upload", cell);
    const hidden = $(".mp-ca-maq-cm-cell__img-data", cell);
    if (!file || !lab || !hidden) return;
    const title = $(".mp-ca-maq-cm-cell-upload__title", lab);
    file.addEventListener("change", () => {
      void (async () => {
        const f = file.files && file.files[0];
        if (!f) return;
        if (f.size > MAQ_IMG_MAX_BYTES) {
          file.value = "";
          if (title) title.textContent = "Imagem demasiado grande (máx. 5 MB)";
          await window.caAlert?.("A imagem deve ter no máximo 5 MB.");
          return;
        }
        if (!String(mpCaApiToken() || "").trim()) {
          file.value = "";
          await window.caAlert?.("Sessão expirada. Inicie sessão novamente para enviar a imagem.");
          return;
        }
        if (title) title.textContent = "A enviar imagem…";
        const meta = { contexto: maqImgHostLabel(cell) };
        maqImgUploadStart();
        try {
          const oldRef = readImgRepoFromEl(cell, hidden);
          if (oldRef.url || oldRef.id) {
            maqImgLog("substituir: remover imagem antiga", { ...meta, antiga: oldRef });
            await removeAnexoRepo(oldRef, { ...meta, motivo: "substituir" });
          } else {
            maqImgLog("adicionar imagem", meta);
          }
          const uploaded = await uploadAnexoImage(f, meta);
          await preloadImageUrl(uploaded.url);
          setCmCellImageRef(cell, uploaded);
          if (title) title.textContent = `Selecionado: ${f.name}`;
        } catch (e) {
          file.value = "";
          const msg = e && e.message ? e.message : String(e);
          if (title) title.textContent = title.dataset.defaultTitle || "Carregar imagem";
          await window.caAlert?.(`Erro ao enviar imagem: ${msg}`);
          await clearCmCellImage(cell, { callApi: false });
        } finally {
          maqImgUploadDone();
        }
      })();
    });
    if (title && !title.dataset.defaultTitle) {
      title.dataset.defaultTitle = title.textContent;
    }
  }

  function bindCmCell(cell) {
    if (!cell || cell.dataset.cmBound === "1") return;
    cell.dataset.cmBound = "1";
    const modeWrap = $(".mp-ca-maq-cm-cell__mode", cell);
    modeWrap?.addEventListener("click", (e) => {
      const btn = e.target.closest(".mp-ca-maq-cm-cell__mode-btn");
      if (!btn) return;
      syncCmCellMode(cell, btn.getAttribute("data-mode"));
    });
    bindCmCellUpload(cell);
    syncCmCellMode(cell, cell.dataset.cmMode || "texto");
    syncCmCellImgPreview(cell);
  }

  function bindColumnMatching(row) {
    if (!$(".mp-ca-maq-cm", row)) return;
    $$(".mp-ca-maq-cm-cell", row).forEach(bindCmCell);
    cmSyncPairActions(row);
    if (row.dataset.cmPairsBound === "1") return;
    row.dataset.cmPairsBound = "1";
    row.addEventListener("click", (e) => {
      const addBtn = e.target?.closest?.('[data-act="cm-add-pair"]');
      const remBtn = e.target?.closest?.('[data-act="cm-remove-pair"]');
      if (addBtn && row.contains(addBtn)) {
        cmAddPair(row);
        return;
      }
      if (remBtn && row.contains(remBtn)) {
        const pair = remBtn.closest(".mp-ca-maq-cm-pair");
        cmRemovePair(row, pair);
      }
    });
  }

  function readCmCellExport(cell) {
    const imgHidden = ($(".mp-ca-maq-cm-cell__img-data", cell)?.value || "").trim();
    const mode = imgHidden || cell?.dataset?.cmMode === "imagem" ? "imagem" : "texto";
    if (mode === "imagem") {
      const texto = ($(".mp-ca-maq-cm-cell__img-alt", cell)?.value || "").trim();
      return { tipo_opcao: "imagem", texto, imagem_url: imgHidden };
    }
    const texto = ($(".mp-ca-maq-cm-cell__text", cell)?.value || "").trim();
    return { tipo_opcao: "texto", texto, imagem_url: null };
  }

  function cmCellExportFilled(data) {
    if (!data) return false;
    if (data.tipo_opcao === "imagem") return String(data.imagem_url || "").trim() !== "";
    return String(data.texto || "").trim() !== "";
  }

  function pushCmColItem(arr, id, data) {
    if (!cmCellExportFilled(data)) return;
    const item = { id, tipo_opcao: data.tipo_opcao };
    if (data.tipo_opcao === "imagem") {
      item.texto = data.texto;
      item.imagem_url = data.imagem_url;
    } else {
      item.texto = data.texto;
    }
    arr.push(item);
  }

  function applyCmCellImport(cell, op) {
    if (!cell || !op) return;
    const tipoOpc =
      String(op.tipo_opcao || "").toLowerCase() === "imagem" || String(op.imagem_url || "").trim()
        ? "imagem"
        : "texto";
    syncCmCellMode(cell, tipoOpc);
    if (tipoOpc === "imagem") {
      const hid = $(".mp-ca-maq-cm-cell__img-data", cell);
      const alt = $(".mp-ca-maq-cm-cell__img-alt", cell);
      if (hid) hid.value = String(op.imagem_url || "").trim();
      if (alt) alt.value = String(op.texto || "").trim();
      syncCmCellImgPreview(cell);
    } else {
      const txt = $(".mp-ca-maq-cm-cell__text", cell);
      if (txt) txt.value = op.texto || "";
    }
  }

  function readMcOptExport(opt) {
    const L = opt.getAttribute("data-letra") || "";
    const ok = $(".mp-ca-maq-mc-opt__correct", opt)?.checked;
    const imgHidden = ($(".mp-ca-maq-mc-opt__img-data", opt)?.value || "").trim();
    const textoCampo = ($(".mp-ca-maq-mc-opt__text", opt)?.value || "").trim();
    const altCampo = ($(".mp-ca-maq-mc-opt__img-alt", opt)?.value || "").trim();
    const mcMode = opt?.dataset?.mcMode === "imagem" ? "imagem" : "texto";

    // Modo «Texto» tem prioridade — permite misturar opções texto + imagem no mesmo exercício
    if (mcMode === "texto") {
      return { letra: L, tipo_opcao: "texto", texto: textoCampo, imagem_url: null, _correct: ok };
    }
    if (imgHidden) {
      return { letra: L, tipo_opcao: "imagem", texto: altCampo, imagem_url: imgHidden, _correct: ok };
    }
    if (textoCampo) {
      return { letra: L, tipo_opcao: "texto", texto: textoCampo, imagem_url: null, _correct: ok };
    }
    return { letra: L, tipo_opcao: "imagem", texto: altCampo, imagem_url: "", _correct: ok };
  }

  function mcOptExportFilled(item) {
    if (!item) return false;
    if (String(item.imagem_url || "").trim() !== "") return true;
    return String(item.texto || "").trim() !== "";
  }

  function pushMcOptItem(opcoes, item) {
    if (!mcOptExportFilled(item)) return;
    const L = item.letra;
    const imgUrl = String(item.imagem_url || "").trim();
    if (imgUrl) {
      opcoes.push({ letra: L, tipo_opcao: "imagem", texto: item.texto || "", imagem_url: imgUrl });
      return;
    }
    const texto = String(item.texto || "").trim();
    if (texto) {
      opcoes.push({ letra: L, tipo_opcao: "texto", texto });
    }
  }

  function bindTrueFalse(row) {
    if (!$(".mp-ca-maq-tf", row)) return;
    const wrap = $(".mp-ca-maq-tf__choices", row);
    wrap?.addEventListener("change", () => syncTfChoiceUi(row));
    syncTfChoiceUi(row);
  }

  function doRenumberLines(row) {
    $$(".mp-ca-maq-do__line", row).forEach((line, i) => {
      const num = $(".mp-ca-maq-do__num", line);
      const inp = $(".mp-ca-maq-do__text", line);
      const k = i + 1;
      if (num) num.textContent = String(k);
      if (inp) inp.placeholder = `Texto do ${k}.º passo na ordem certa (ex.: frase ou etapa)`;
    });
  }

  function getDoIdBase(row) {
    const root = $(".mp-ca-maq-do", row);
    const enun = $(".mp-ca-maq-do__enunciado", row);
    let base = root?.getAttribute("data-do-file-id") || "";
    if (!base && enun?.id) {
      base = enun.id.endsWith("_enun") ? enun.id.slice(0, -"_enun".length) : enun.id;
    }
    return base;
  }

  /** Após `remapCloneIds`, ids passam a ser aleatórios; alinha `data-do-file-id` e ids das linhas. */
  function syncDoFileIdFromDom(row) {
    const root = $(".mp-ca-maq-do", row);
    const enun = $(".mp-ca-maq-do__enunciado", row);
    if (!root || !enun?.id) return;
    let base = enun.id.endsWith("_enun") ? enun.id.slice(0, -"_enun".length) : enun.id;
    root.setAttribute("data-do-file-id", base);
    $$(".mp-ca-maq-do__text", row).forEach((inp, i) => {
      inp.id = `${base}_ln_${i}`;
    });
  }

  function bindDragOrder(row) {
    if (!$(".mp-ca-maq-do", row)) return;
    const linesWrap = $(".mp-ca-maq-do__lines", row);

    row.addEventListener("click", (e) => {
      const btn = e.target && e.target.closest && e.target.closest('[data-act="do-add-line"]');
      if (!btn || !row.contains(btn) || !linesWrap) return;
      const n = $$(".mp-ca-maq-do__line", row).length;
      if (n >= DO_MAX_LINES) return;
      const idx = n;
      const base = getDoIdBase(row);
      const div = document.createElement("div");
      div.className = "mp-ca-maq-do__line";
      div.setAttribute("data-line-index", String(idx));
      const k = idx + 1;
      div.innerHTML = `
        <span class="mp-ca-maq-do__num"></span>
        <input type="text" id="${base}_ln_${idx}" class="mp-ca-input mp-ca-maq-do__text" placeholder="Texto do ${k}.º passo na ordem certa (ex.: frase ou etapa)" />`;
      linesWrap.appendChild(div);
      doRenumberLines(row);
    });
  }

  function fbFileIdFromRow(row) {
    const fr = $(".mp-ca-maq-fb__frase", row);
    if (!fr || !fr.id) return "";
    return fr.id.replace(/_frase$/, "");
  }

  function bindFillBlanks(row) {
    if (!$(".mp-ca-maq-fb", row)) return;
    const fileId = fbFileIdFromRow(row);
    const frase = $(".mp-ca-maq-fb__frase", row);
    const tokenWrap = $(".mp-ca-maq-fb__tokens", row);
    if (frase) {
      frase.addEventListener("input", () => fbRefresh(row, fileId));
    }
    if (tokenWrap) {
      tokenWrap.addEventListener("click", (e) => {
        const btn = e.target && e.target.closest && e.target.closest(".mp-ca-maq-fb__tok");
        if (!btn) return;
        const widx = parseInt(btn.getAttribute("data-widx"), 10);
        if (!Number.isFinite(widx)) return;
        let gaps = fbGetGaps(row);
        const pos = gaps.indexOf(widx);
        if (pos >= 0) {
          gaps.splice(pos, 1);
        } else {
          if (gaps.length >= FB_MAX_GAPS) gaps.shift();
          gaps.push(widx);
        }
        fbSetGaps(row, gaps);
        fbRefresh(row, fileId);
      });
    }
    row.addEventListener("input", (e) => {
      if (e.target && e.target.classList && e.target.classList.contains("mp-ca-maq-fb__dist")) {
        fbRefresh(row, fileId);
      }
    });
    row.addEventListener("click", (e) => {
      const addBtn = e.target && e.target.closest && e.target.closest('[data-act="fb-add-dist"]');
      if (!addBtn || !row.contains(addBtn)) return;
      const wrap = $(".mp-ca-maq-fb__distractors", row);
      if (!wrap) return;
      const n = $$(".mp-ca-maq-fb__dist", wrap).length;
      if (n >= FB_MAX_DISTRACTORS) return;
      const inp = document.createElement("input");
      inp.type = "text";
      inp.className = "mp-ca-input mp-ca-maq-fb__dist";
      inp.id = `${fileId}_d${n}`;
      inp.placeholder = `${n + 1}.ª opção incorreta para o banco (distrator)`;
      wrap.appendChild(inp);
      fbRefresh(row, fileId);
    });
    fbRefresh(row, fileId);
  }

  function bindImageMultiPoints(row) {
    if (!$(".mp-ca-maq-imp", row)) return;

    const fileInput = $(".mp-ca-maq-imp__file", row);
    const lab = $(".mp-ca-maq-imp-upload", row);
    const titleEl = lab ? $(".mp-ca-maq-imp-upload__title", lab) : null;
    const stageWrap = $(".mp-ca-maq-imp__stage-wrap", row);
    const img = $(".mp-ca-maq-imp__img", row);
    const hit = $(".mp-ca-maq-imp__hit", row);
    const draft = $(".mp-ca-maq-imp__draft", row);
    function setHasImage(on) {
      if (stageWrap) stageWrap.classList.toggle("has-image", !!on);
    }

    function normFromEvent(ev, hitEl) {
      const rect = hitEl.getBoundingClientRect();
      const x = (ev.clientX - rect.left) / Math.max(rect.width, 1);
      const y = (ev.clientY - rect.top) / Math.max(rect.height, 1);
      return { x: Math.max(0, Math.min(1, x)), y: Math.max(0, Math.min(1, y)) };
    }

    if (fileInput) {
      fileInput.addEventListener("change", () => {
        const f = fileInput.files && fileInput.files[0];
        if (titleEl) titleEl.textContent = f ? `Selecionado: ${f.name}` : "Carregar imagem para mapear";
        if (!f || !img) {
          return;
        }
        const reader = new FileReader();
        reader.onload = () => {
          impSetAreas(row, []);
          img.onload = () => {
            setHasImage(true);
            impRefreshImpUi(row);
          };
          img.src = reader.result;
        };
        reader.readAsDataURL(f);
      });
    }

    if (hit && draft) {
      hit.addEventListener("mousedown", (e) => {
        if (e.button !== 0) return;
        const areas = impGetAreas(row);
        if (areas.length >= IMP_MAX_AREAS) return;
        e.preventDefault();
        const start = normFromEvent(e, hit);

        function onMove(ev) {
          const cur = normFromEvent(ev, hit);
          const nx1 = start.x;
          const ny1 = start.y;
          const nx2 = cur.x;
          const ny2 = cur.y;
          const minx = Math.min(nx1, nx2);
          const maxx = Math.max(nx1, nx2);
          const miny = Math.min(ny1, ny2);
          const maxy = Math.max(ny1, ny2);
          draft.style.display = "block";
          draft.style.left = `${minx * 100}%`;
          draft.style.top = `${miny * 100}%`;
          draft.style.width = `${(maxx - minx) * 100}%`;
          draft.style.height = `${(maxy - miny) * 100}%`;
        }

        function onUp(ev) {
          document.removeEventListener("mousemove", onMove);
          document.removeEventListener("mouseup", onUp);
          draft.style.display = "none";
          const cur = normFromEvent(ev, hit);
          const nx1 = start.x;
          const ny1 = start.y;
          const nx2 = cur.x;
          const ny2 = cur.y;
          const minSize = 0.012;
          if (Math.abs(nx2 - nx1) < minSize || Math.abs(ny2 - ny1) < minSize) return;
          let next = impGetAreas(row);
          if (next.length >= IMP_MAX_AREAS) return;
          next.push(impNormRectToPolygon(nx1, ny1, nx2, ny2));
          impSetAreas(row, next);
          impRefreshImpUi(row);
        }

        document.addEventListener("mousemove", onMove);
        document.addEventListener("mouseup", onUp);
      });
    }

    row.addEventListener("click", (e) => {
      const delBtn = e.target && e.target.closest && e.target.closest('[data-act="imp-del-area"]');
      if (delBtn && row.contains(delBtn)) {
        const idx = parseInt(delBtn.getAttribute("data-area-index"), 10);
        if (!Number.isFinite(idx)) return;
        const areas = impGetAreas(row);
        areas.splice(idx, 1);
        impSetAreas(row, areas);
        impRefreshImpUi(row);
        return;
      }
      const clr = e.target && e.target.closest && e.target.closest('[data-act="imp-clear-areas"]');
      if (clr && row.contains(clr)) {
        impSetAreas(row, []);
        impRefreshImpUi(row);
        return;
      }
      const hint = e.target && e.target.closest && e.target.closest('[data-act="imp-add-hint"]');
      if (hint && row.contains(hint) && stageWrap) {
        stageWrap.scrollIntoView({ behavior: "smooth", block: "nearest" });
      }
    });

    if (img && img.complete && img.src) {
      setHasImage(true);
    }
    impRefreshImpUi(row);
  }

  function tiFileIdFromRow(row) {
    const fr = $(".mp-ca-maq-ti__frase", row);
    if (!fr || !fr.id) return "";
    return fr.id.replace(/_frase$/, "");
  }

  function bindTextInput(row) {
    if (!$(".mp-ca-maq-ti", row)) return;
    const fileId = tiFileIdFromRow(row);
    const frase = $(".mp-ca-maq-ti__frase", row);
    const tokenWrap = $(".mp-ca-maq-ti__tokens", row);
    if (frase) {
      frase.addEventListener("input", () => tiRefresh(row, fileId));
    }
    if (tokenWrap) {
      tokenWrap.addEventListener("click", (e) => {
        const btn = e.target && e.target.closest && e.target.closest(".mp-ca-maq-ti__tok");
        if (!btn) return;
        const widx = parseInt(btn.getAttribute("data-widx"), 10);
        if (!Number.isFinite(widx)) return;
        let gaps = tiGetGaps(row);
        const pos = gaps.indexOf(widx);
        if (pos >= 0) {
          gaps.splice(pos, 1);
        } else {
          if (gaps.length >= TI_MAX_GAPS) gaps.shift();
          gaps.push(widx);
        }
        tiSetGaps(row, gaps);
        tiRefresh(row, fileId);
      });
    }
    tiRefresh(row, fileId);
  }

  function buildTiLacunas(full, gapIndicesSorted, synonymsPerGap) {
    const tokens = tiParseTokens(full);
    const gaps = gapIndicesSorted.slice().sort((a, b) => a - b).slice(0, TI_MAX_GAPS);
    if (gaps.length === 0) {
      return { frase_completa: full.trim(), lacunas: [] };
    }
    const lacunas = [];
    let prevEnd = 0;
    gaps.forEach((gi, li) => {
      const w = tokens[gi];
      if (!w) return;
      const syns = (synonymsPerGap[li] || []).map((s) => s.trim()).filter(Boolean);
      const orig = w.text;
      const merged = syns.length ? [...new Set([...syns, orig])] : [orig];
      const respostas_aceites = merged.map((x) => x.toLowerCase());
      const resposta_correta = merged[0];
      lacunas.push({
        posicao: li,
        texto_antes: full.slice(prevEnd, w.start),
        texto_depois: li === gaps.length - 1 ? full.slice(w.end) : null,
        placeholder: "Escreve a palavra em falta…",
        resposta_correta,
        respostas_aceites,
      });
      prevEnd = w.end;
    });
    let frase_completa = "";
    prevEnd = 0;
    gaps.forEach((gi) => {
      const w = tokens[gi];
      if (!w) return;
      frase_completa += full.slice(prevEnd, w.start) + "______";
      prevEnd = w.end;
    });
    frase_completa += full.slice(prevEnd);
    return { frase_completa, lacunas };
  }

  function setCollapsed(row, collapsed) {
    row.classList.toggle("is-collapsed", collapsed);
    const btn = row.querySelector('[data-act="tog"]');
    const ch = row.querySelector(".mp-ca-maq-chevron");
    if (btn) btn.setAttribute("aria-expanded", collapsed ? "false" : "true");
    if (ch) {
      ch.classList.toggle("mp-ca-maq-chevron--collapsed", collapsed);
    }
  }

  /** Ao arrastar um tipo da paleta, fecha os detalhes de todas as perguntas que estiverem abertos. */
  function collapseAllExpandedRows() {
    if (!listEl) return;
    $$(".mp-ca-maq-row", listEl).forEach((row) => {
      if (!row.classList.contains("is-collapsed")) setCollapsed(row, true);
    });
  }

  function addRow(tipo, statement) {
    if (!listEl) return;
    if (!ALLOW_INTRO_VIDEO && (tipo === "introducao" || tipo === "video")) return;
    const wrap = document.createElement("div");
    wrap.innerHTML = rowHtml(tipo, statement).trim();
    const row = wrap.firstElementChild;
    listEl.appendChild(row);
    bindRow(row);
    bindTiUpload(row);
    bindTextInput(row);
    bindFbUpload(row);
    bindFillBlanks(row);
    bindImageMultiPoints(row);
    bindTfUpload(row);
    bindTrueFalse(row);
    bindMultipleChoice(row);
    bindColumnMatching(row);
    bindDragOrder(row);
    syncRowPreview(row);
    renumber();
    updateEmpty();
  }

  /** Novos ids no clone para não duplicar `id`/`for` no DOM. */
  function remapCloneIds(clone) {
    clone.setAttribute("data-row-id", uid());
    clone.querySelectorAll("[id]").forEach((el) => {
      el.setAttribute("data-mp-was-id", el.id);
    });
    clone.querySelectorAll("[id]").forEach((el) => {
      el.id = `mp_${uid()}`;
    });
    clone.querySelectorAll("label[for]").forEach((lab) => {
      const was = lab.getAttribute("for");
      if (!was) return;
      const mate = Array.from(clone.querySelectorAll("[data-mp-was-id]")).find(
        (el) => el.getAttribute("data-mp-was-id") === was
      );
      if (mate) {
        lab.setAttribute("for", mate.id);
        mate.removeAttribute("data-mp-was-id");
      }
    });
    clone.querySelectorAll("[data-mp-was-id]").forEach((el) => el.removeAttribute("data-mp-was-id"));
  }

  function bindRow(row) {
    const grip = row.querySelector(".mp-ca-maq-row__grip");
    if (grip) {
      grip.removeAttribute("draggable");
      attachRowGripDrag(grip, row);
    }

    row.querySelector('[data-act="dup"]')?.addEventListener("click", () => {
      const clone = row.cloneNode(true);
      remapCloneIds(clone);
      syncDoFileIdFromDom(clone);
      $$(".mp-ca-maq-mc-opt", clone).forEach((opt) => {
        delete opt.dataset.mcBound;
      });
      $$(".mp-ca-maq-cm-cell", clone).forEach((cell) => {
        delete cell.dataset.cmBound;
      });
      delete clone.dataset.cmPairsBound;
      row.insertAdjacentElement("afterend", clone);
      bindRow(clone);
      bindTiUpload(clone);
      bindTextInput(clone);
      bindFbUpload(clone);
      bindFillBlanks(clone);
      bindImageMultiPoints(clone);
      bindTfUpload(clone);
      bindTrueFalse(clone);
      bindMultipleChoice(clone);
      bindColumnMatching(clone);
      bindDragOrder(clone);
      syncRowPreview(clone);
      renumber();
      updateEmpty();
    });

    row.querySelector('[data-act="del"]')?.addEventListener("click", () => {
      row.remove();
      renumber();
      updateEmpty();
    });

    const toggleCollapse = () => {
      const collapsed = !row.classList.contains("is-collapsed");
      setCollapsed(row, collapsed);
    };

    row.querySelector('[data-act="tog"]')?.addEventListener("click", (e) => {
      e.stopPropagation();
      toggleCollapse();
    });

    row.querySelector('[data-act="close-detail"]')?.addEventListener("click", () => {
      exportDraft();
      setCollapsed(row, true);
    });

    bindSupportUrlInteractions(row);

    row.addEventListener("input", (e) => {
      const t = e.target;
      if (!t || !t.matches) return;
      if (
        t.matches(".mp-ca-maq-mc__enunciado, .mp-ca-maq-cm__enunciado, .mp-ca-maq-ti__enunciado, .mp-ca-maq-fb__enunciado, .mp-ca-maq-imp__enunciado, .mp-ca-maq-tf__afirmacao, .mp-ca-maq-do__enunciado, .mp-ca-maq-int__texto, .mp-ca-maq-vid__texto, .mp-ca-maq-row__stmt")
      ) {
        syncRowPreview(row);
      }
    });
  }

  function renumber() {
    $$(".mp-ca-maq-row", listEl).forEach((row, i) => {
      const el = row.querySelector(".mp-ca-maq-row__idx");
      if (el) el.textContent = String(i + 1);
      const kind = row.querySelector(".mp-ca-maq-row__kind");
      const tipo = row.getAttribute("data-tipo");
      if (kind && tipo) kind.textContent = rowKindLabel(tipo);
    });
  }

  function buildPalette() {
    if (!paletteEl) return;
    paletteEl.innerHTML = "";
    Object.keys(TYPE_META).forEach((tipo) => {
      if (!ALLOW_INTRO_VIDEO && (tipo === "introducao" || tipo === "video")) return;
      if (tipo === "multiple_selection") return;
      const m = TYPE_META[tipo];
      const b = document.createElement("button");
      b.type = "button";
      b.className = "mp-ca-maq-type";
      b.dataset.tipo = tipo;
      b.innerHTML = `
        <span class="mp-ca-maq-type__ico">${renderTipoIcon(m.icon)}</span>
        <span class="mp-ca-maq-type__text">
          <span class="mp-ca-maq-type__title">${m.label}</span>
          <span class="mp-ca-maq-type__hint">${m.hint}</span>
        </span>`;
      b.addEventListener("click", () => {
        if (b.dataset.dragSuppressClick === "1") {
          b.dataset.dragSuppressClick = "";
          return;
        }
        addRow(tipo, "");
      });
      attachPaletteDrag(b, tipo);
      paletteEl.appendChild(b);
    });
  }

  function attachPaletteDrag(btn, tipo) {
    btn.addEventListener("pointerdown", (e) => {
      if (e.pointerType === "mouse" && e.button !== 0) return;
      if (pdState) return;
      const rect = btn.getBoundingClientRect();
      const accent = window.getComputedStyle(btn).getPropertyValue("--maq-ac").trim() || "#3b82f6";
      pdState = {
        kind: "palette",
        tipo,
        srcEl: btn,
        accent,
        pointerId: e.pointerId,
        startX: e.clientX,
        startY: e.clientY,
        offsetX: e.clientX - rect.left,
        offsetY: e.clientY - rect.top,
        width: rect.width,
        moved: false,
        ghost: null,
      };
      try { btn.setPointerCapture(e.pointerId); } catch (_) {}
    });
    btn.addEventListener("pointermove", onPaletteMove);
    btn.addEventListener("pointerup", onPaletteEnd);
    btn.addEventListener("pointercancel", onPaletteEnd);
  }

  function pdInsertPlaceholderAt(clientY) {
    if (!listEl) return;
    const rows = $$(".mp-ca-maq-row", listEl);
    if (!rows.length) {
      pdClearPlaceholder();
      return;
    }
    const ph = pdEnsurePlaceholder(pdState.accent, pdState.tipo);
    let placed = false;
    for (let i = 0; i < rows.length; i++) {
      const r = rows[i];
      const rect = r.getBoundingClientRect();
      if (clientY < rect.top + rect.height / 2) {
        if (r.previousSibling !== ph) listEl.insertBefore(ph, r);
        placed = true;
        break;
      }
    }
    if (!placed) {
      const last = rows[rows.length - 1];
      if (last.nextSibling !== ph) listEl.insertBefore(ph, last.nextSibling);
    }
  }

  function onPaletteMove(e) {
    if (!pdState || pdState.kind !== "palette" || pdState.pointerId !== e.pointerId) return;
    const dx = e.clientX - pdState.startX;
    const dy = e.clientY - pdState.startY;
    if (!pdState.moved) {
      if (Math.abs(dx) < 5 && Math.abs(dy) < 5) return;
      pdState.moved = true;
      const ghost = pdState.srcEl.cloneNode(true);
      ghost.classList.add("mp-ca-maq-type--ghost");
      ghost.style.position = "fixed";
      ghost.style.width = pdState.width + "px";
      ghost.style.left = (e.clientX - pdState.offsetX) + "px";
      ghost.style.top = (e.clientY - pdState.offsetY) + "px";
      ghost.style.pointerEvents = "none";
      ghost.style.zIndex = "9999";
      document.body.appendChild(ghost);
      pdState.ghost = ghost;
      pdState.srcEl.classList.add("is-dragging-source");
      document.body.classList.add("mp-maq-dragging");
      document.body.classList.add("mp-maq-drag-palette");
      if (dropZone) dropZone.style.setProperty("--maq-drop-ac", pdState.accent);
      collapseAllExpandedRows();
    }
    if (pdState.ghost) {
      pdState.ghost.style.left = (e.clientX - pdState.offsetX) + "px";
      pdState.ghost.style.top = (e.clientY - pdState.offsetY) + "px";
    }
    if (dropZone) {
      const r = dropZone.getBoundingClientRect();
      const over = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
      dropZone.classList.toggle("is-drop-active", over);
      if (over) pdInsertPlaceholderAt(e.clientY);
      else pdClearPlaceholder();
    }
    pdMaybeAutoScroll(e.clientY);
    e.preventDefault();
  }

  function onPaletteEnd(e) {
    if (!pdState || pdState.kind !== "palette" || pdState.pointerId !== e.pointerId) return;
    const wasMoved = pdState.moved;
    let dropped = null;
    let insertBeforeEl = null;
    if (wasMoved && dropZone) {
      const r = dropZone.getBoundingClientRect();
      const over = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
      if (over) {
        dropped = pdState.tipo;
        if (pdPlaceholder && pdPlaceholder.parentNode === listEl) {
          insertBeforeEl = pdPlaceholder.nextSibling;
        }
      }
    }
    try { pdState.srcEl.releasePointerCapture(pdState.pointerId); } catch (_) {}
    if (pdState.ghost && pdState.ghost.parentNode) pdState.ghost.parentNode.removeChild(pdState.ghost);
    pdState.srcEl.classList.remove("is-dragging-source");
    if (dropZone) dropZone.classList.remove("is-drop-active");
    pdClearPlaceholder();
    document.body.classList.remove("mp-maq-dragging");
    document.body.classList.remove("mp-maq-drag-palette");
    pdSetAutoScroll(0);
    if (wasMoved) pdState.srcEl.dataset.dragSuppressClick = "1";
    pdState = null;
    if (dropped && TYPE_META[dropped]) {
      const before = insertBeforeEl;
      addRow(dropped, "");
      if (before && listEl) {
        const newRow = listEl.lastElementChild;
        if (newRow && newRow !== before) listEl.insertBefore(newRow, before);
        renumber();
      }
      scheduleMaqPersist();
    }
  }

  function attachRowGripDrag(grip, row) {
    grip.addEventListener("pointerdown", (e) => {
      if (e.pointerType === "mouse" && e.button !== 0) return;
      if (pdState) return;
      pdState = {
        kind: "row",
        row,
        grip,
        pointerId: e.pointerId,
        startX: e.clientX,
        startY: e.clientY,
        moved: false,
      };
      try { grip.setPointerCapture(e.pointerId); } catch (_) {}
    });
    grip.addEventListener("pointermove", onRowGripMove);
    grip.addEventListener("pointerup", onRowGripEnd);
    grip.addEventListener("pointercancel", onRowGripEnd);
  }

  function onRowGripMove(e) {
    if (!pdState || pdState.kind !== "row" || pdState.pointerId !== e.pointerId) return;
    const dx = e.clientX - pdState.startX;
    const dy = e.clientY - pdState.startY;
    if (!pdState.moved) {
      if (Math.abs(dx) < 5 && Math.abs(dy) < 5) return;
      pdState.moved = true;
      pdState.row.classList.add("is-dragging");
      document.body.classList.add("mp-maq-dragging");
      dragRow = pdState.row;
    }
    if (!listEl) return;
    const els = document.elementsFromPoint(e.clientX, e.clientY) || [];
    const overRow = els.find((el) => el && el.classList && el.classList.contains("mp-ca-maq-row") && el !== pdState.row);
    if (overRow && listEl.contains(overRow)) {
      const rect = overRow.getBoundingClientRect();
      const before = e.clientY < rect.top + rect.height / 2;
      if (before) listEl.insertBefore(pdState.row, overRow);
      else listEl.insertBefore(pdState.row, overRow.nextSibling);
      renumber();
    }
    pdMaybeAutoScroll(e.clientY);
    e.preventDefault();
  }

  function onRowGripEnd(e) {
    if (!pdState || pdState.kind !== "row" || pdState.pointerId !== e.pointerId) return;
    try { pdState.grip.releasePointerCapture(pdState.pointerId); } catch (_) {}
    if (pdState.moved) {
      pdState.row.classList.remove("is-dragging");
      scheduleMaqPersist();
    }
    document.body.classList.remove("mp-maq-dragging");
    pdSetAutoScroll(0);
    dragRow = null;
    pdState = null;
  }

  function setupDropZone() {
    // O drag-and-drop é tratado por Pointer Events em attachPaletteDrag/attachRowGripDrag.
    // Nada a fazer aqui — manter para compat com chamada existente.
  }

  function exportImpRow(row) {
    const titulo = ($(".mp-ca-maq-imp__enunciado", row)?.value || "").trim();
    const coordenada_correta = impGetAreas(row);
    const img = $(".mp-ca-maq-imp__img", row);
    const src = (img && img.getAttribute("src")) || "";
    const imagem_url = src.trim();
    return {
      tipo_exercicio: "image_multi_points",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: titulo,
      texto: imagem_url || titulo,
      ...exportInstrucoesFields(row, ".mp-ca-maq-imp__instrucoes"),
      imagem_url: imagem_url || null,
      imagem_legenda: null,
      imagem_fonte: null,
      coordenada_correta,
    };
  }

  function exportFbRow(row) {
    const fraseEl = $(".mp-ca-maq-fb__frase", row);
    const full = (fraseEl && fraseEl.value) || "";
    const tokens = tiParseTokens(full);
    let gaps = fbGetGaps(row)
      .filter((i) => i >= 0 && i < tokens.length)
      .slice(0, FB_MAX_GAPS);
    const uniq = [];
    gaps.forEach((i) => {
      if (!uniq.includes(i)) uniq.push(i);
    });
    gaps = uniq.slice(0, FB_MAX_GAPS);
    const sortedIdx = gaps.slice().sort((a, b) => a - b);
    const lacunas = sortedIdx
      .map((gi, li) => ({
        posicao: li,
        palavra: tokens[gi] ? tokens[gi].text : "",
      }))
      .filter((l) => (l.palavra || "").trim() !== "");
    let frase_completa = "";
    let prevEnd = 0;
    sortedIdx.forEach((gi) => {
      const w = tokens[gi];
      if (!w) return;
      frase_completa += full.slice(prevEnd, w.start) + "______";
      prevEnd = w.end;
    });
    frase_completa += full.slice(prevEnd);
    const correctBank = sortedIdx
      .map((gi) => (tokens[gi] ? String(tokens[gi].text).trim() : ""))
      .filter(Boolean);
    const seenBank = new Set();
    const mergedBank = [];
    correctBank.forEach((w) => {
      const k = w.toLowerCase();
      if (!k || seenBank.has(k)) return;
      seenBank.add(k);
      mergedBank.push(w);
    });
    $$(".mp-ca-maq-fb__dist", row)
      .map((inp) => (inp.value || "").trim())
      .filter(Boolean)
      .forEach((w) => {
        const k = w.toLowerCase();
        if (!k || seenBank.has(k)) return;
        seenBank.add(k);
        mergedBank.push(w);
      });
    const palavras_opcoes = shuffleArray(mergedBank);
    const imgU = ($(".mp-ca-maq-support-url", row)?.value || "").trim();
    return {
      tipo_exercicio: "fill_blanks",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: ($(".mp-ca-maq-fb__enunciado", row)?.value || "").trim(),
      ...exportInstrucoesFields(row, ".mp-ca-maq-fb__instrucoes"),
      frase_completa,
      lacunas,
      palavras_opcoes,
      imagem_url: imgU || null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportTiRow(row) {
    const fraseEl = $(".mp-ca-maq-ti__frase", row);
    const full = (fraseEl && fraseEl.value) || "";
    const tokens = tiParseTokens(full);
    let gaps = tiGetGaps(row)
      .filter((i) => i >= 0 && i < tokens.length)
      .slice(0, TI_MAX_GAPS);
    const uniq = [];
    gaps.forEach((i) => {
      if (!uniq.includes(i)) uniq.push(i);
    });
    gaps = uniq.slice(0, TI_MAX_GAPS);
    const synonymsPerGap = tiCollectSynonymValues(row);
    while (synonymsPerGap.length < gaps.length) synonymsPerGap.push([]);
    const sortedIdx = gaps.slice().sort((a, b) => a - b);
    const synOrdered = sortedIdx.map((_, slot) => synonymsPerGap[slot] || []);
    const built = buildTiLacunas(full, sortedIdx, synOrdered);
    const imgU = ($(".mp-ca-maq-support-url", row)?.value || "").trim();
    return {
      tipo_exercicio: "text_input",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: ($(".mp-ca-maq-ti__enunciado", row)?.value || "").trim(),
      ...exportInstrucoesFields(row, ".mp-ca-maq-ti__instrucoes"),
      frase_completa: built.frase_completa,
      lacunas: built.lacunas,
      imagem_url: imgU || null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportCmRow(row) {
    const coluna_esquerda = [];
    const coluna_direita = [];
    const relacionamentos = [];
    $$(".mp-ca-maq-cm-pair", row).forEach((pair, i) => {
      const id = String(i + 1);
      const leData = readCmCellExport($('.mp-ca-maq-cm-cell[data-side="a"]', pair));
      const ldData = readCmCellExport($('.mp-ca-maq-cm-cell[data-side="b"]', pair));
      if (!cmCellExportFilled(leData) && !cmCellExportFilled(ldData)) return;
      pushCmColItem(coluna_esquerda, id, leData);
      pushCmColItem(coluna_direita, id, ldData);
      relacionamentos.push({ esquerda: id, direita: id });
    });
    return {
      tipo_exercicio: "column_matching",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: ($(".mp-ca-maq-cm__enunciado", row)?.value || "").trim(),
      ...exportInstrucoesFields(row, ".mp-ca-maq-cm__instrucoes"),
      coluna_esquerda,
      coluna_direita,
      relacionamentos,
      imagem_url: null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportDoRow(row) {
    const texts = $$(".mp-ca-maq-do__text", row)
      .map((inp) => (inp.value || "").trim())
      .filter(Boolean);
    const opcoes = texts.map((txt, i) => ({ id: String(i + 1), texto: txt }));
    const resposta_correta = opcoes.map((o) => o.id);
    return {
      tipo_exercicio: "drag_order",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: ($(".mp-ca-maq-do__enunciado", row)?.value || "").trim(),
      ...exportInstrucoesFields(row, ".mp-ca-maq-do__instrucoes"),
      imagem_url: null,
      opcoes,
      resposta_correta,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportTfRow(row) {
    const afirmacao = ($(".mp-ca-maq-tf__afirmacao", row)?.value || "").trim();
    const sel = $(".mp-ca-maq-tf__radio:checked", row);
    const resposta_booleana = sel ? sel.value === "true" : true;
    const imgData = ($(".mp-ca-maq-tf__img-data", row)?.value || "").trim();
    return {
      tipo_exercicio: "true_false",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: afirmacao,
      descricao: null,
      instrucoes_aluno: null,
      resposta_booleana,
      imagem_url: imgData || null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportMcRow(row) {
    const opcoes = [];
    const resposta_correta = [];
    $$(".mp-ca-maq-mc-opt", row).forEach((opt) => {
      const item = readMcOptExport(opt);
      pushMcOptItem(opcoes, item);
      if (item._correct) resposta_correta.push(item.letra);
    });
    const rowTipo = row.getAttribute("data-tipo") || "";
    const inferredTipo = resposta_correta.length > 1 ? "multiple_selection" : "multiple_choice";
    return {
      tipo_exercicio: isMcLikeTipo(rowTipo) ? rowTipo : inferredTipo,
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: ($(".mp-ca-maq-mc__enunciado", row)?.value || "").trim(),
      ...exportInstrucoesFields(row, ".mp-ca-maq-mc__instrucoes"),
      opcoes,
      resposta_correta,
      ...(resposta_correta.length > 1 ? { respostas_corretas: resposta_correta } : {}),
      imagem_url: null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportIntroRow(row) {
    const txt = ($(".mp-ca-maq-int__texto", row)?.value || "").trim();
    return {
      tipo_exercicio: "introducao",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: null,
      descricao: null,
      texto: txt,
      imagem_url: null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function exportVideoRow(row) {
    const txt = ($(".mp-ca-maq-vid__texto", row)?.value || "").trim();
    const raw = ($(".mp-ca-maq-vid__url", row)?.value || "").trim();
    const embed = mpCaNormalizarUrlYoutubeEmbed(raw);
    return {
      tipo_exercicio: "video",
      modo_exercicio: MODO_EXERCICIO,
      tipo: "exercicio",
      titulo_exercicio: null,
      descricao: txt || null,
      video: embed || null,
      imagem_url: null,
      imagem_legenda: null,
      imagem_fonte: null,
    };
  }

  function safeParseJson(raw) {
    try {
      return JSON.parse(raw);
    } catch (_) {
      return null;
    }
  }

  function fraseComLacunasParaTextoCompleto(ex) {
    let s = ex.frase_completa || "";
    const lac = (ex.lacunas || []).slice().sort((a, b) => (a.posicao || 0) - (b.posicao || 0));
    lac.forEach((L) => {
      const w = String(L.palavra || L.resposta_correta || "").trim();
      s = s.replace("______", w || "______");
    });
    return s;
  }

  function indicesTokensParaPalavras(tokens, palavras) {
    const idx = [];
    palavras.forEach((pw) => {
      const w = String(pw || "").trim().toLowerCase();
      if (!w) return;
      const t = tokens.find((tok) => tok.text.toLowerCase() === w);
      if (t) idx.push(t.idx);
    });
    return idx;
  }

  function emitModoAprenderPayload() {
    try {
      document.dispatchEvent(new CustomEvent("mp-ca:modo-aprender-changed"));
    } catch (_) {}
  }

  function applyImportedExercise(row, ex) {
    const tipo = ex.tipo_exercicio;
    if (tipo === "introducao") {
      const t1 = $(".mp-ca-maq-int__texto", row);
      let body = ex.texto != null ? String(ex.texto) : "";
      if (!String(body).trim() && ex.titulo_exercicio) body = String(ex.titulo_exercicio);
      if (t1) t1.value = body;
      return;
    }
    if (tipo === "video") {
      const tv = $(".mp-ca-maq-vid__texto", row);
      let body = ex.descricao != null ? String(ex.descricao) : "";
      if (!String(body).trim() && ex.descricao_exercicio) body = String(ex.descricao_exercicio);
      if (!String(body).trim() && ex.titulo_exercicio) body = String(ex.titulo_exercicio);
      if (tv) tv.value = body;
      const raw = String(ex.video || ex.video_url || "").trim();
      const inp = $(".mp-ca-maq-vid__url", row);
      if (inp) inp.value = raw;
      return;
    }
    if (isMcLikeTipo(tipo)) {
      const en = $(".mp-ca-maq-mc__enunciado", row);
      const ins = $(".mp-ca-maq-mc__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const letters = ["A", "B", "C", "D"];
      const correctRaw = ex.respostas_corretas ?? ex.resposta_correta ?? [];
      const correctArr = Array.isArray(correctRaw)
        ? correctRaw
        : correctRaw != null && String(correctRaw).trim() !== ""
          ? [correctRaw]
          : [];
      $$(".mp-ca-maq-mc-opt", row).forEach((opt, i) => {
        const L = letters[i];
        const op = (ex.opcoes || []).find(
          (o) => String(o?.letra || "").trim().toUpperCase() === L
        );
        const ck = $(".mp-ca-maq-mc-opt__correct", opt);
        if (!op) return;
        const imgUrl = String(op.imagem_url || "").trim();
        const tipoOpc = imgUrl ? "imagem" : "texto";
        syncMcOptMode(opt, tipoOpc);
        if (tipoOpc === "imagem") {
          const hid = $(".mp-ca-maq-mc-opt__img-data", opt);
          const alt = $(".mp-ca-maq-mc-opt__img-alt", opt);
          if (hid) hid.value = String(op.imagem_url || "").trim();
          if (alt) alt.value = String(op.texto || "").trim();
          syncMcOptImgPreview(opt);
        } else {
          const txt = $(".mp-ca-maq-mc-opt__text", opt);
          if (txt) txt.value = op.texto || "";
        }
        if (ck) ck.checked = correctArr.map((v) => String(v).toUpperCase()).includes(L);
      });
      return;
    }
    if (tipo === "true_false") {
      const af = $(".mp-ca-maq-tf__afirmacao", row);
      if (af) {
        let body = String(ex.titulo_exercicio || ex.titulo || "").trim();
        if (!body && ex.instrucoes_aluno) body = String(ex.instrucoes_aluno).trim();
        af.value = body;
      }
      const want = ex.resposta_booleana !== false ? "true" : "false";
      const rad = $(`input.mp-ca-maq-tf__radio[value="${want}"]`, row);
      if (rad) rad.checked = true;
      syncTfChoiceUi(row);
      const hid = $(".mp-ca-maq-tf__img-data", row);
      if (hid && ex.imagem_url) hid.value = ex.imagem_url;
      return;
    }
    if (tipo === "column_matching") {
      const en = $(".mp-ca-maq-cm__enunciado", row);
      const ins = $(".mp-ca-maq-cm__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const L = Array.isArray(ex.coluna_esquerda) ? ex.coluna_esquerda : [];
      const R = Array.isArray(ex.coluna_direita) ? ex.coluna_direita : [];
      cmEnsurePairCount(row, Math.max(L.length, R.length, CM_MIN_PAIRS));
      $$(".mp-ca-maq-cm-pair", row).forEach((pair, i) => {
        const id = String(i + 1);
        const le = (ex.coluna_esquerda || []).find((x) => String(x.id) === id);
        const ld = (ex.coluna_direita || []).find((x) => String(x.id) === id);
        const cellA = $('.mp-ca-maq-cm-cell[data-side="a"]', pair);
        const cellB = $('.mp-ca-maq-cm-cell[data-side="b"]', pair);
        if (le) applyCmCellImport(cellA, le);
        if (ld) applyCmCellImport(cellB, ld);
      });
      return;
    }
    if (tipo === "drag_order") {
      const en = $(".mp-ca-maq-do__enunciado", row);
      const ins = $(".mp-ca-maq-do__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const texts = (ex.opcoes || [])
        .slice()
        .sort((a, b) => Number(a.id) - Number(b.id))
        .map((o) => o.texto || "");
      let inputs = $$(".mp-ca-maq-do__text", row);
      let guard = 0;
      while (texts.length > inputs.length && inputs.length < DO_MAX_LINES && guard++ < 30) {
        row.querySelector('[data-act="do-add-line"]')?.dispatchEvent(new MouseEvent("click", { bubbles: true }));
        inputs = $$(".mp-ca-maq-do__text", row);
      }
      texts.forEach((t, i) => {
        if (inputs[i]) inputs[i].value = t;
      });
      return;
    }
    if (tipo === "image_multi_points") {
      const en = $(".mp-ca-maq-imp__enunciado", row);
      const ins = $(".mp-ca-maq-imp__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || ex.titulo || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const img = $(".mp-ca-maq-imp__img", row);
      const stageWrap = $(".mp-ca-maq-imp__stage-wrap", row);
      const ph = $(".mp-ca-maq-imp__placeholder", row);
      const impSrc = String(ex.imagem_url || ex.texto || "").trim();
      if (impSrc && img) {
        img.onload = () => {
          if (stageWrap) stageWrap.classList.add("has-image");
          if (ph) ph.style.display = "none";
          impRefreshImpUi(row);
        };
        img.src = impSrc;
      }
      impSetAreas(row, Array.isArray(ex.coordenada_correta) ? ex.coordenada_correta : []);
      impRefreshImpUi(row);
      return;
    }
    if (tipo === "fill_blanks") {
      const en = $(".mp-ca-maq-fb__enunciado", row);
      const ins = $(".mp-ca-maq-fb__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const full = fraseComLacunasParaTextoCompleto(ex);
      const fr = $(".mp-ca-maq-fb__frase", row);
      if (fr) fr.value = full;
      const fileId = fbFileIdFromRow(row);
      const tokens = tiParseTokens(full);
      const lacSorted = (ex.lacunas || []).slice().sort((a, b) => (a.posicao || 0) - (b.posicao || 0));
      const pals = lacSorted.map((L) => L.palavra || "").filter(Boolean);
      fbSetGaps(row, indicesTokensParaPalavras(tokens, pals));
      const distWrap = $(".mp-ca-maq-fb__distractors", row);
      const correctLc = new Set(pals.map((p) => String(p).trim().toLowerCase()).filter(Boolean));
      const dists = (ex.palavras_opcoes || [])
        .map((x) => String(x || "").trim())
        .filter(Boolean)
        .filter((w) => !correctLc.has(w.toLowerCase()));
      if (distWrap) {
        let guard = 0;
        while ($$(".mp-ca-maq-fb__dist", distWrap).length < dists.length && guard++ < 40) {
          row.querySelector('[data-act="fb-add-dist"]')?.dispatchEvent(new MouseEvent("click", { bubbles: true }));
        }
        $$(".mp-ca-maq-fb__dist", distWrap).forEach((inp, i) => {
          inp.value = dists[i] || "";
        });
      }
      fbRefresh(row, fileId);
      const suFb = $(".mp-ca-maq-support-url", row);
      if (suFb && ex.imagem_url) suFb.value = ex.imagem_url;
      syncMaqSupportPreview(row);
      return;
    }
    if (tipo === "text_input") {
      const en = $(".mp-ca-maq-ti__enunciado", row);
      const ins = $(".mp-ca-maq-ti__instrucoes", row);
      if (en) en.value = ex.titulo_exercicio || "";
      if (ins) ins.value = readExInstrucoesAluno(ex);
      const full = fraseComLacunasParaTextoCompleto(ex);
      const fr = $(".mp-ca-maq-ti__frase", row);
      if (fr) fr.value = full;
      const fileId = tiFileIdFromRow(row);
      const tokens = tiParseTokens(full);
      const lacSorted = (ex.lacunas || []).slice().sort((a, b) => (a.posicao || 0) - (b.posicao || 0));
      const pals = lacSorted.map((L) => (L.resposta_correta || "").trim()).filter(Boolean);
      tiSetGaps(row, indicesTokensParaPalavras(tokens, pals));
      tiRefresh(row, fileId);
      const suTi = $(".mp-ca-maq-support-url", row);
      if (suTi && ex.imagem_url) suTi.value = ex.imagem_url;
      syncMaqSupportPreview(row);
      $$(".mp-ca-maq-ti__syn-block", row).forEach((block, slot) => {
        const lac = lacSorted[slot];
        if (!lac) return;
        const main = String(lac.resposta_correta || "").trim().toLowerCase();
        const extras = (lac.respostas_aceites || [])
          .map((s) => String(s || "").trim())
          .filter((s) => s && s.toLowerCase() !== main)
          .slice(0, TI_SYN_FIELDS);
        $$(".mp-ca-maq-ti__syn", block).forEach((inp, j) => {
          inp.value = extras[j] || "";
        });
      });
      return;
    }
    const stmt = $(".mp-ca-maq-row__stmt", row);
    if (stmt) stmt.value = ex.titulo_exercicio || "";
  }

  function hydrateFromSession() {
    if (!listEl) return;
    const arr = readAllExerciciosFromStore();
    if (!Array.isArray(arr) || arr.length === 0) return;
    arr
      .filter((ex) => String(ex?.modo_exercicio || "").toLowerCase() === MODO_EXERCICIO)
      .forEach((ex) => {
      const tipo = ex && ex.tipo_exercicio;
      if (!ALLOW_INTRO_VIDEO && (tipo === "introducao" || tipo === "video")) return;
      if (!tipo || !TYPE_META[tipo]) return;
      const stmt = String(ex.titulo_exercicio || "").trim();
      const seed = tipo === "introducao" || tipo === "video" ? "" : stmt;
      addRow(tipo, seed);
      const row = listEl.lastElementChild;
      if (row)
        try {
          applyImportedExercise(row, ex);
          syncRowPreview(row);
        } catch (_) {}
    });
  }

  function collectExercicios() {
    const out = [];
    $$(".mp-ca-maq-row", listEl).forEach((row) => {
      const tipo = row.getAttribute("data-tipo");
      if (!ALLOW_INTRO_VIDEO && (tipo === "introducao" || tipo === "video")) return;
      if (tipo === "introducao") {
        out.push(exportIntroRow(row));
        return;
      }
      if (tipo === "video") {
        out.push(exportVideoRow(row));
        return;
      }
      if (isMcLikeTipo(tipo)) {
        out.push(exportMcRow(row));
        return;
      }
      if (tipo === "column_matching") {
        out.push(exportCmRow(row));
        return;
      }
      if (tipo === "text_input") {
        out.push(exportTiRow(row));
        return;
      }
      if (tipo === "fill_blanks") {
        out.push(exportFbRow(row));
        return;
      }
      if (tipo === "image_multi_points") {
        out.push(exportImpRow(row));
        return;
      }
      if (tipo === "true_false") {
        out.push(exportTfRow(row));
        return;
      }
      if (tipo === "drag_order") {
        out.push(exportDoRow(row));
        return;
      }
      out.push({
        tipo_exercicio: tipo,
        modo_exercicio: MODO_EXERCICIO,
        tipo: "exercicio",
        titulo_exercicio: ($(".mp-ca-maq-row__stmt", row)?.value || "").trim(),
      });
    });
    return out;
  }

  function exportDraft() {
    const out = collectExercicios();
    const prev = readAllExerciciosFromStore();
    const keepOtherModes = prev.filter(
      (ex) => String(ex?.modo_exercicio || "").toLowerCase() !== MODO_EXERCICIO
    );
    const prevThisMode = prev.filter(
      (ex) => String(ex?.modo_exercicio || "").toLowerCase() === MODO_EXERCICIO
    );
    const domRows = listEl ? $$(".mp-ca-maq-row", listEl).length : 0;
    // Evita apagar exercícios do modo atual quando o DOM ainda não foi hidratado.
    if (out.length === 0 && prevThisMode.length > 0 && domRows === 0) {
      writeAllExerciciosToStore([...keepOtherModes, ...prevThisMode]);
      emitModoAprenderPayload();
      return prevThisMode;
    }
    writeAllExerciciosToStore([...keepOtherModes, ...out]);
    emitModoAprenderPayload();
    return out;
  }

  if (btnSave) {
    btnSave.addEventListener("click", () => {
      exportDraft();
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
        const msg =
          out?.message ||
          out.json?.message ||
          (out.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
          "";
        const full = msg
          ? `Alterações guardadas neste navegador.\n\nConta: ${msg}`
          : "Alterações guardadas neste navegador. Verifique sessão e disciplina no Passo 1 para gravar na conta.";
        const iv = window.mpCaInlineValidation;
        const drop = document.getElementById("maq_drop_zone");
        if (iv && maqMain && drop) {
          iv.clear(maqMain);
          iv.showValidation(maqMain, {
            insertBefore: drop,
            messagePlacement: "afterend",
            message: full,
            highlight: drop,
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
        if (!(await ensureMaqImgUploadsDone())) return;
        const domImg = validateMcDomImageMode();
        if (!domImg.ok) {
          await window.caAlert?.(domImg.msg);
          return;
        }
        exportDraft();
        const exs = collectExercicios();
        if (typeof window.mpCaValidateMaqLista === "function") {
          const vm = window.mpCaValidateMaqLista(exs, PAGE_MODE);
          if (!vm.ok) {
            const iv = window.mpCaInlineValidation;
            const drop = document.getElementById("maq_drop_zone");
            const emptyBox = document.getElementById("maq_empty");
            const paletteFirst = paletteEl?.querySelector("button.mp-ca-maq-type") || null;
            if (iv && maqMain && drop) {
              iv.clear(maqMain);
              const emptyList = Boolean(vm.emptyList);
              const msgUi = emptyList
                ? PAGE_MODE === "praticar"
                  ? "Arraste um tipo da paleta para adicionar a primeira pergunta."
                  : "Arraste um tipo da paleta para adicionar o primeiro bloco ao questionário."
                : vm.msg || "Complete o questionário antes de avançar.";
              const highlightEl = emptyList && emptyBox ? emptyBox : drop;
              iv.showValidation(maqMain, {
                insertBefore: drop,
                messagePlacement: "afterend",
                message: msgUi,
                highlight: highlightEl,
                focusEl: emptyList ? paletteFirst : null,
              });
            } else {
              await window.caAlert(vm.msg || "Complete o questionário antes de avançar.");
            }
            return;
          }
        }
        if (typeof window.mpCaSalvarRascunhoAoAvancarPasso === "function") {
          await window.mpCaSalvarRascunhoAoAvancarPasso(function () {
            if (typeof window.mpCaBuildPayloadAtividadeCompletaFromSession === "function") {
              return window.mpCaBuildPayloadAtividadeCompletaFromSession();
            }
            return { titulo: "", disciplina_id: null, exercicios: [] };
          });
        }
        navigate(NEXT_URL);
      })();
    });
  }

  /** Pacote de demonstração (só UI admin): um exemplo completo por tipo, ordem aleatória. */
  function mpCaDemoNormRect(nx1, ny1, nx2, ny2) {
    const a = (x) => Math.max(0, Math.min(1, x));
    const x1 = a(Math.min(nx1, nx2));
    const x2 = a(Math.max(nx1, nx2));
    const y1 = a(Math.min(ny1, ny2));
    const y2 = a(Math.max(ny1, ny2));
    return {
      polygon: [
        { x: x1, y: y1 },
        { x: x2, y: y1 },
        { x: x2, y: y2 },
        { x: x1, y: y2 },
      ],
    };
  }

  function shuffleArray(arr) {
    const a = arr.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [a[i], a[j]] = [a[j], a[i]];
    }
    return a;
  }

  function buildAdminDemoExercises() {
    const base = { modo_exercicio: MODO_EXERCICIO, tipo: "exercicio" };
    const ytDemo = "https://www.youtube.com/watch?v=jNQXAC9IVRw";
    const apoio = (id) => `https://picsum.photos/id/${id}/720/400`;
    const imgDemo = apoio(1062);

    return [
      {
        ...base,
        tipo_exercicio: "introducao",
        texto:
          "Neste bloco encontram uma mistura de textos, vídeo e perguntas só para testar o fluxo. Podem usar notas à parte para registar dúvidas antes de passarem ao modo prática.",
      },
      {
        ...base,
        tipo_exercicio: "video",
        descricao: "Antes de veres o vídeo, lê esta sugestão curta (texto opcional na bolha da abelha).",
        video: ytDemo,
      },
      {
        ...base,
        tipo_exercicio: "multiple_choice",
        titulo_exercicio: "Geografia: capitais europeias",
        instrucoes_aluno: "Selecione todas as opções corretas.",
        opcoes: [
          { letra: "A", texto: "Lisboa" },
          { letra: "B", texto: "Berlim" },
          { letra: "C", texto: "Toronto" },
          { letra: "D", texto: "Madri" },
        ],
        resposta_correta: ["A", "B", "D"],
      },
      {
        ...base,
        tipo_exercicio: "column_matching",
        titulo_exercicio: "Associe o conceito ao exemplo",
        instrucoes_aluno: "Ligue cada termo da coluna A à ideia correspondente na coluna B.",
        coluna_esquerda: [
          { id: "1", texto: "Nomes próprios" },
          { id: "2", texto: "Substantivo comum" },
          { id: "3", texto: "Verbo" },
          { id: "4", texto: "Adjetivo" },
        ],
        coluna_direita: [
          { id: "1", texto: "João, Aveiro, Tejo" },
          { id: "2", texto: "cidade, rio, animal" },
          { id: "3", texto: "correr, estudar, brincar" },
          { id: "4", texto: "alto, tranquilo, azul" },
        ],
        relacionamentos: [
          { esquerda: "1", direita: "1" },
          { esquerda: "2", direita: "2" },
          { esquerda: "3", direita: "3" },
          { esquerda: "4", direita: "4" },
        ],
      },
      {
        ...base,
        tipo_exercicio: "text_input",
        titulo_exercicio: "Complete com uma palavra",
        instrucoes_aluno: "Escreva a palavra em falta em cada lacuna.",
        frase_completa: "A capital de Portugal é ______",
        lacunas: [
          {
            posicao: 0,
            texto_antes: "",
            texto_depois: null,
            placeholder: "Escreve a palavra em falta…",
            resposta_correta: "Lisboa",
            respostas_aceites: ["lisboa", "lisboa", "lisboa"],
          },
        ],
        imagem_url: apoio(68),
      },
      {
        ...base,
        tipo_exercicio: "fill_blanks",
        titulo_exercicio: "Escolha a palavra certa",
        instrucoes_aluno: "Complete a frase escolhendo entre as opções do banco.",
        frase_completa: "Os golfinhos são mamíferos ______",
        lacunas: [{ posicao: 0, palavra: "marinhos" }],
        palavras_opcoes: ["marinhos", "de água doce", "terrestres", "noturnos"],
        imagem_url: apoio(69),
      },
      {
        ...base,
        tipo_exercicio: "image_multi_points",
        titulo_exercicio: "Clique na zona correta da imagem",
        instrucoes_aluno: "Selecione na imagem as áreas indicadas no enunciado (áreas de teste pré-definidas).",
        imagem_url: imgDemo,
        coordenada_correta: [mpCaDemoNormRect(0.12, 0.18, 0.42, 0.52), mpCaDemoNormRect(0.52, 0.22, 0.9, 0.72)],
      },
      {
        ...base,
        tipo_exercicio: "true_false",
        titulo_exercicio: "Mercúrio é o maior planeta do sistema solar.",
        resposta_booleana: false,
        imagem_url: apoio(71),
      },
      {
        ...base,
        tipo_exercicio: "drag_order",
        titulo_exercicio: "Ordene a rotina da manhã",
        instrucoes_aluno: "Arraste as frases para ficarem na ordem correta.",
        opcoes: [
          { id: "1", texto: "Acordar e esticar" },
          { id: "2", texto: "Lavar a cara e os dentes" },
          { id: "3", texto: "Tomar pequeno-almoço" },
          { id: "4", texto: "Preparar a mochila" },
          { id: "5", texto: "Sair de casa para a escola" },
        ],
        resposta_correta: ["1", "2", "3", "4", "5"],
      },
    ];
  }

  function clearMaqList() {
    if (!listEl) return;
    $$(".mp-ca-maq-row", listEl).forEach((r) => r.remove());
    updateEmpty();
  }

  function getAprenderExercisesFromStore() {
    return readAllExerciciosFromStore().filter((ex) => {
      if (String(ex?.modo_exercicio || "").toLowerCase() !== "aprender") return false;
      const t = String(ex?.tipo_exercicio || "");
      if (t === "introducao" || t === "video") return false;
      return !!t;
    });
  }

  function cloneExerciseForPraticar(ex) {
    const clone = JSON.parse(JSON.stringify(ex));
    clone.modo_exercicio = "praticar";
    delete clone.id;
    delete clone.exercicio_id;
    return clone;
  }

  async function maqConfirmReplace(message) {
    if (typeof window.mpCaDialog?.confirm === "function") {
      return window.mpCaDialog.confirm(message, {
        confirmText: "Substituir",
        cancelText: "Cancelar",
      });
    }
    return window.confirm(message);
  }

  function loadExercisesIntoMaqList(exercises, opts) {
    const collapse = !(opts && opts.expandRows);
    clearMaqList();
    (Array.isArray(exercises) ? exercises : []).forEach((ex) => {
      const tipo = ex?.tipo_exercicio;
      if (!tipo || !TYPE_META[tipo]) return;
      if (!ALLOW_INTRO_VIDEO && (tipo === "introducao" || tipo === "video")) return;
      const stmt =
        tipo === "introducao" || tipo === "video"
          ? ""
          : String(ex.titulo_exercicio || "").trim().slice(0, 200);
      addRow(tipo, stmt);
      const row = listEl.lastElementChild;
      if (row) {
        try {
          applyImportedExercise(row, ex);
          syncRowPreview(row);
        } catch (_) {}
        if (collapse) setCollapsed(row, true);
      }
    });
    renumber();
  }

  function updateCopyFromAprenderBtn() {
    const btn = document.getElementById("btn_maq_copy_aprender");
    if (!btn || PAGE_MODE !== "praticar") return;
    const n = getAprenderExercisesFromStore().length;
    btn.disabled = n === 0;
    btn.setAttribute("aria-disabled", n === 0 ? "true" : "false");
  }

  /**
   * Copia exercícios do Modo Aprender para o Praticar (substitui a lista atual do Praticar).
   * @param {{ skipConfirm?: boolean, silent?: boolean }} [opts]
   */
  async function runCopyAprenderToPraticar(opts) {
    if (PAGE_MODE !== "praticar") return false;
    const skipConfirm = !!(opts && opts.skipConfirm);
    const silent = !!(opts && opts.silent);
    const aprenderExs = getAprenderExercisesFromStore();
    if (aprenderExs.length === 0) {
      if (!silent) {
        void window.caAlert?.(
          "Não há perguntas no Modo Aprender para copiar. Complete o passo 4 (Modo Aprender) primeiro."
        );
      }
      updateCopyFromAprenderBtn();
      return false;
    }

    const currentN = $$(".mp-ca-maq-row", listEl).length;
    if (currentN > 0 && !skipConfirm) {
      const ok = await maqConfirmReplace(
        "Substituir todas as perguntas atuais do Modo Praticar por cópias das perguntas do Modo Aprender?"
      );
      if (!ok) return false;
    }

    const clones = aprenderExs.map(cloneExerciseForPraticar);
    const prev = readAllExerciciosFromStore();
    const aprenderOnly = prev.filter(
      (ex) => String(ex?.modo_exercicio || "").toLowerCase() === "aprender"
    );
    writeAllExerciciosToStore([...aprenderOnly, ...clones]);
    loadExercisesIntoMaqList(clones, { expandRows: false });
    exportDraft();
    emitModoAprenderPayload();
    updateCopyFromAprenderBtn();

    if (!silent) {
      void window.caAlert?.(
        clones.length === 1
          ? "1 pergunta copiada do Modo Aprender para o Modo Praticar."
          : clones.length + " perguntas copiadas do Modo Aprender para o Modo Praticar."
      );
    }
    return true;
  }

  window.mpCaCopyAprenderToPraticar = runCopyAprenderToPraticar;

  /**
   * Demonstração completa (todos os tipos, ordem aleatória).
   * @param {{ skipConfirm?: boolean, silent?: boolean }} [opts]
   * - skipConfirm: não mostrar diálogo ao substituir lista existente
   * - silent: não abrir o alerta final (útil no console)
   *
   * Consola: mpCaMaqLoadDemo({ skipConfirm: true })
   * ou: mpCaMaqLoadDemo({ skipConfirm: true, silent: true })
   */
  function runMaqAdminDemo(opts) {
    const skipConfirm = !!(opts && opts.skipConfirm);
    const silent = !!(opts && opts.silent);
    const n = $$(".mp-ca-maq-row", listEl).length;
    if (n > 0 && !skipConfirm && !window.confirm("Substituir os exercícios atuais pela demonstração completa?")) {
      return;
    }
    clearMaqList();
    const pack = shuffleArray(buildAdminDemoExercises()).filter((ex) => {
      const t = String(ex?.tipo_exercicio || "");
      if (!ALLOW_INTRO_VIDEO && (t === "introducao" || t === "video")) return false;
      return true;
    });
    pack.forEach((ex) => {
      const tipo = ex.tipo_exercicio;
      const stmt =
        tipo === "introducao" || tipo === "video"
          ? ""
          : String(ex.titulo_exercicio || "").trim().slice(0, 200);
      addRow(tipo, stmt);
      const row = listEl.lastElementChild;
      if (row) {
        try {
          applyImportedExercise(row, ex);
          syncRowPreview(row);
        } catch (_) {}
        setCollapsed(row, true);
      }
    });
    renumber();
    exportDraft();
    if (!silent) {
      void window.caAlert(
        "Demonstração carregada: um exemplo de cada tipo (ordem aleatória). Recorra ao ícone para expandir cada bloco."
      );
    }
  }

  window.mpCaMaqLoadDemo = runMaqAdminDemo;

  /** Sincroniza o DOM → sessionStorage e devolve todos os exercícios (Aprender + Praticar). */
  window.mpCaMaqSyncExerciciosToSession = function mpCaMaqSyncExerciciosToSession() {
    exportDraft();
    return readAllExerciciosFromStore();
  };

  const btnAdminDemo = document.getElementById("btn_maq_admin_demo");
  if (btnAdminDemo) {
    btnAdminDemo.addEventListener("click", () => runMaqAdminDemo({}));
  }

  const btnCopyAprender = document.getElementById("btn_maq_copy_aprender");
  if (btnCopyAprender) {
    btnCopyAprender.addEventListener("click", () => {
      void runCopyAprenderToPraticar({});
    });
  }

  let debMaq = 0;
  function scheduleMaqPersist() {
    if (debMaq) clearTimeout(debMaq);
    debMaq = window.setTimeout(() => exportDraft(), 400);
  }

  void (async () => {
    maqImgLog(
      "logs ativos — adicionar/substituir/remover imagem aparece aqui. Desligar: mpCaMaqImgLog(false)"
    );
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    buildPalette();
    setupDropZone();
    hydrateFromSession();
    updateEmpty();
    exportDraft();
    updateCopyFromAprenderBtn();

    if (listEl) {
      listEl.addEventListener("input", scheduleMaqPersist, true);
      listEl.addEventListener("change", scheduleMaqPersist, true);
      ["input", "change"].forEach((ev) => {
        listEl.addEventListener(ev, () => window.mpCaInlineValidation?.clear(maqMain), true);
      });
    }
  })();
})();
