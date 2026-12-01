(() => {
  const $ = (sel, root = document) => root.querySelector(sel);
  const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

  const blocksEl = $("#ca_blocks");
  const toolbar = $("#ca_toolbar");
  const btnAdd = $("#btn_ca_add_block");
  const blockTypePopover = $("#ca_block_type_popover");
  const btnSave = $("#btn_ca_conteudo_save");
  const btnNext = $("#btn_ca_conteudo_next");
  const conteudoMain = blocksEl?.closest(".mp-ca__main") || null;

  let selectedType = "h1";
  let dragEl = null;
  let rafSync = 0;
  let blockPopoverCloseTimer = null;

  const KEY_CONTEUDO = "mp_ca_conteudo_payload";
  const KEY_CONTEUDO_DIRTY = "mp_ca_conteudo_dirty";

  function safeParse(raw) {
    try {
      return JSON.parse(raw);
    } catch (_) {
      return null;
    }
  }

  function readJson(key, fallback) {
    try {
      const raw = sessionStorage.getItem(key);
      if (!raw) return fallback;
      const v = safeParse(raw);
      return v == null ? fallback : v;
    } catch (_) {
      return fallback;
    }
  }

  const LABELS = {
    h1: "Título",
    h2: "Subtítulo",
    p: "Parágrafo",
    quote: "Citação",
    image: "Imagem",
    video: "Vídeo",
  };

  /** Tipos permitidos no editor (iguais à toolbar): só estes. */
  const CANONICAL_BLOCK_TYPES = new Set(["h1", "h2", "p", "quote", "image", "video"]);

  function uid() {
    return `b_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 9)}`;
  }

  const BLOCK_ACTIONS_HTML = `
          <div class="mp-ca-block__actions">
            <button type="button" class="mp-ca-block__dup" aria-label="Duplicar"><img src="/assets/img/cont.at/tabler-icon-copy.svg" alt="" class="mp-ca-block__action-img" width="17" height="17"></button>
            <button type="button" class="mp-ca-block__del" aria-label="Remover"><img src="/assets/img/cont.at/tabler-icon-trash.svg" alt="" class="mp-ca-block__action-img" width="17" height="17"></button>
          </div>`;

  const BLOCK_DRAG_HANDLE_HTML = `<span class="mp-ca-block__drag mp-ca-block__drag--grid" aria-hidden="true"><img src="/assets/img/cont.at/tabler-icon-grip-vertical.svg" alt="" class="mp-ca-block__drag-img" width="16" height="16"></span>`;

  const BLOCK_BAR_ICON_SRC = {
    h1: "/assets/img/cont.at/tabler-icon-h-1.svg",
    h2: "/assets/img/cont.at/tabler-icon-h-2.svg",
    p: "/assets/img/cont.at/tabler-icon-pilcrow.svg",
    quote: "/assets/img/cont.at/tabler-icon-quote.svg",
    image: "/assets/img/cont.at/tabler-icon-photo.svg",
    video: "/assets/img/cont.at/tabler-icon-video-plus.svg",
  };

  function blockBarIcon(type) {
    const src = BLOCK_BAR_ICON_SRC[type];
    if (!src) return "";
    return `<span class="mp-ca-block__ico" aria-hidden="true"><img src="${src}" alt="" class="mp-ca-block__ico-img" width="20" height="20"></span>`;
  }

  function barFor(type) {
    if (type === "h1") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--title">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("h1")}
            <span class="mp-ca-block__kind">${LABELS.h1}</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    if (type === "h2") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--subtitle">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("h2")}
            <span class="mp-ca-block__kind">Subtítulo</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    if (type === "p") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--paragraph">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("p")}
            <span class="mp-ca-block__kind">Parágrafo</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    if (type === "quote") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--quote">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("quote")}
            <span class="mp-ca-block__kind">Citação</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    if (type === "image") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--image">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("image")}
            <span class="mp-ca-block__kind">Imagem</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    if (type === "video") {
      return `<div class="mp-ca-block__bar mp-ca-block__bar--video">
          <div class="mp-ca-block__meta">
            ${blockBarIcon("video")}
            <span class="mp-ca-block__kind">Vídeo</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
    }
    return `<div class="mp-ca-block__bar">
          <div class="mp-ca-block__meta">
            <span class="mp-ca-block__kind">${LABELS[type] || type}</span>
          </div>
          ${BLOCK_ACTIONS_HTML}
        </div>`;
  }

  function blockShell(type, bodyHtml) {
    const id = uid();
    return `
      <div class="mp-ca-block" data-block-id="${id}" data-type="${type}" draggable="true">
        <div class="mp-ca-block__shell">
          <div class="mp-ca-block__drag-rail" aria-hidden="true">${BLOCK_DRAG_HANDLE_HTML}</div>
          ${barFor(type)}
          <div class="mp-ca-block__body">${bodyHtml}</div>
        </div>
      </div>`;
  }

  function bodyFor(type) {
    switch (type) {
      case "h1":
        return `<div class="mp-ca-block__field mp-ca-block__field--title">
            <input class="mp-ca-input mp-ca-input--title" type="text" placeholder="Exemplo: História dos Transportes Públicos" />
          </div>`;
      case "h2":
        return `<div class="mp-ca-block__field mp-ca-block__field--subtitle">
            <input class="mp-ca-input mp-ca-input--subtitle" type="text" placeholder="Exemplo: Como se deslocavam as pessoas antigamente?" />
          </div>`;
      case "p":
        return `<div class="mp-ca-block__field mp-ca-block__field--paragraph">
            <textarea class="mp-ca-input mp-ca-textarea mp-ca-textarea--block mp-ca-textarea--paragraph" placeholder="Exemplo: Antigamente, as pessoas andavam a pé ou usavam animais para viajar de um lado para o outro"></textarea>
          </div>`;
      case "quote":
        return `
          <div class="mp-ca-quote">
            <div class="mp-ca-quote__panel">
              <textarea class="mp-ca-input mp-ca-textarea mp-ca-textarea--block mp-ca-textarea--quote" placeholder="Exemplo: Os transportes públicos mudaram o mundo"></textarea>
              <input class="mp-ca-input mp-ca-quote__author" type="text" placeholder="Autor (opcional)" />
            </div>
          </div>`;
      case "image":
        return `
          <div class="mp-ca-block-image">
            <label class="mp-ca-upload">
              <span class="mp-ca-upload__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-up"></i></span>
              <span class="mp-ca-upload__text">
                <span class="mp-ca-upload__title">Clique para carregar uma imagem</span>
                <span class="mp-ca-upload__hint">PNG, JPG or GIF (max. 5MB)</span>
              </span>
              <input type="file" accept="image/png,image/jpeg,image/gif" hidden class="mp-ca-block-image__file" />
            </label>
            <input class="mp-ca-input mp-ca-input--image-url" type="url" placeholder="Ou cole aqui o URL da imagem..." />
            <input class="mp-ca-input mp-ca-input--image-caption" type="text" placeholder="Legenda da imagem (opcional)" />
            <div class="mp-ca-upload-preview mp-ca-upload-preview--image-editor" hidden>
              <div class="mp-ca-upload-preview__headline">
                <i class="fa-regular fa-image" aria-hidden="true"></i>
                <span>Pré-visualização da imagem</span>
              </div>
              <div class="mp-ca-upload-preview__canvas">
                <p class="mp-ca-upload-preview__empty">A sua imagem aparecerá aqui.</p>
                <img class="mp-ca-upload-preview__img" alt="" decoding="async" hidden />
              </div>
              <div class="mp-ca-upload-preview__actions" hidden>
                <button type="button" class="mp-ca-upload-preview__remove mp-ca-block-image__remove">
                  <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
                  Remover imagem
                </button>
              </div>
            </div>
          </div>`;
      case "video":
        return `
          <div class="mp-ca-block-video">
            <div class="mp-ca-video-url-row">
              <span class="mp-ca-video-url-row__yt" aria-hidden="true"><img src="/assets/img/cont.at/tabler-icon-brand-youtube.svg" alt="" class="mp-ca-video-url-row__yt-img" width="24" height="24"></span>
              <input class="mp-ca-input mp-ca-input--video-url" type="url" placeholder="YouTube URL" />
            </div>
            <input class="mp-ca-input mp-ca-input--video-title" type="text" placeholder="Título do vídeo (opcional)" />
          </div>`;
      default:
        return `<input class="mp-ca-input" type="text" />`;
    }
  }

  /** Altura mínima visual (px); o campo cresce/encolhe com o texto */
  const TEXTAREA_AUTO_MIN_PX = 70;

  function autoGrowParagraphOrQuoteTextarea(ta) {
    if (!ta || ta.tagName !== "TEXTAREA") return;
    if (!ta.classList.contains("mp-ca-textarea--quote") && !ta.classList.contains("mp-ca-textarea--paragraph")) return;
    ta.style.height = "auto";
    ta.style.height = `${Math.max(TEXTAREA_AUTO_MIN_PX, ta.scrollHeight)}px`;
  }

  function bindGrowTextareasIn(container) {
    if (!container) return;
    $$("textarea.mp-ca-textarea--quote, textarea.mp-ca-textarea--paragraph", container).forEach(autoGrowParagraphOrQuoteTextarea);
  }

  function appendBlock(type) {
    if (!blocksEl) return;
    const wrap = document.createElement("div");
    wrap.innerHTML = blockShell(type, bodyFor(type)).trim();
    const node = wrap.firstElementChild;
    blocksEl.appendChild(node);
    bindImageUpload(node);
    bindGrowTextareasIn(node);
    scheduleConteudoRealtimeSync();
    const firstInput = $("input, textarea", node);
    if (firstInput) requestAnimationFrame(() => firstInput.focus({ preventScroll: true }));
  }

  function token() {
    try {
      const fromSess = (sessionStorage.getItem("token") || "").trim();
      if (fromSess) return fromSess;
    } catch (_) {}
    const body = document.body;
    return (body && body.getAttribute("data-session-api-token")) ? String(body.getAttribute("data-session-api-token") || "").trim() : "";
  }

  const mpCaApiUrl =
    typeof window.mpCaApiUrl === "function"
      ? window.mpCaApiUrl.bind(window)
      : (path) => {
          const p = path.startsWith("/") ? path : `/${path}`;
          return `${window.location.origin}/api/v1${p}`;
        };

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

  function bindImageUpload(blockEl) {
    const file = $(".mp-ca-block-image__file", blockEl);
    const upload = $(".mp-ca-upload", blockEl);
    if (!file || !upload) return;
    const title = $(".mp-ca-upload__title", upload);
    const urlInp = $$("input", blockEl).find((i) => i.type === "url") || $('input[type="url"]', blockEl);
    const captionInp = $(".mp-ca-input--image-caption", blockEl);
    const prevWrap = $(".mp-ca-upload-preview", blockEl);
    const prevEmpty = $(".mp-ca-upload-preview__empty", blockEl);
    const prevImg = $(".mp-ca-upload-preview__img", blockEl);
    const prevActions = $(".mp-ca-upload-preview__actions", blockEl);
    const removeBtn = $(".mp-ca-block-image__remove", blockEl);

    const setPreview = (url) => {
      if (!prevWrap || !prevImg || !prevEmpty) return;
      const u = String(url || "").trim();
      prevImg.onload = null;
      prevImg.onerror = null;

      const placeholder = "A sua imagem aparecerá aqui.";
      const hidePreviewSection = () => {
        prevWrap.setAttribute("hidden", "");
        if (prevActions) prevActions.setAttribute("hidden", "");
      };
      const showPreviewSection = () => {
        prevWrap.removeAttribute("hidden");
      };

      const showPlaceholder = (msg) => {
        prevImg.removeAttribute("src");
        prevImg.setAttribute("hidden", "");
        prevEmpty.hidden = false;
        prevEmpty.textContent = msg || placeholder;
        showPreviewSection();
        if (prevActions) prevActions.removeAttribute("hidden");
      };
      const showPhoto = () => {
        prevImg.removeAttribute("hidden");
        prevEmpty.hidden = true;
        showPreviewSection();
        if (prevActions) prevActions.removeAttribute("hidden");
      };

      if (!u) {
        hidePreviewSection();
        prevImg.removeAttribute("src");
        prevEmpty.hidden = false;
        prevEmpty.textContent = placeholder;
        return;
      }

      hidePreviewSection();

      prevImg.onload = () => showPhoto();
      prevImg.onerror = () =>
        showPlaceholder("Não foi possível carregar esta imagem. Verifique o URL.");

      prevImg.src = u;
      if (prevImg.complete && prevImg.naturalWidth > 0) {
        showPhoto();
      }
    };

    const removeImage = () => {
      if (urlInp) urlInp.value = "";
      if (file) file.value = "";
      if (captionInp) captionInp.value = "";
      if (title) title.textContent = "Clique para carregar uma imagem";
      setPreview("");
      scheduleConteudoRealtimeSync();
    };

    removeBtn?.addEventListener("click", (e) => {
      e.preventDefault();
      e.stopPropagation();
      removeImage();
    });

    file.addEventListener("change", () => {
      void (async () => {
        const f = file.files && file.files[0];
        if (title) title.textContent = f ? `Selecionado: ${f.name}` : "Clique para carregar uma imagem";
        if (!f) return;
        const maxBytes = 5 * 1024 * 1024;
        if (f.size > maxBytes) {
          await window.caAlert("O ficheiro deve ter no máximo 5 MB.");
          file.value = "";
          if (title) title.textContent = "Clique para carregar uma imagem";
          return;
        }
        if (!String(token() || "").trim()) {
          await window.caAlert("Sessão expirada. Inicie sessão novamente para enviar a imagem.");
          return;
        }
        try {
          const fd = new FormData();
          fd.append("arquivo", f);
          const r = await postForm("/crm/anexos/upload", fd);
          if (!r.ok) {
            const msg = r.data?.message || `Falha no upload (HTTP ${r.status})`;
            await window.caAlert(msg);
            return;
          }
          const urlArquivo = String(r.data?.data?.url_arquivo || r.data?.data?.caminho_arquivo || "").trim();
          if (!urlArquivo) {
            await window.caAlert("API não retornou URL da imagem.");
            return;
          }
          if (urlInp) urlInp.value = urlArquivo;
          setPreview(urlArquivo);
          scheduleConteudoRealtimeSync();
        } catch (e) {
          await window.caAlert(`Erro ao enviar imagem: ${e && e.message ? e.message : String(e)}`);
        }
      })();
    });

    urlInp?.addEventListener(
      "input",
      () => {
        setPreview(urlInp.value);
        scheduleConteudoRealtimeSync();
      },
      { passive: true }
    );
  }

  function duplicateBlock(blockEl) {
    const type = blockEl.getAttribute("data-type") || "p";
    const wrap = document.createElement("div");
    wrap.innerHTML = blockShell(type, bodyFor(type)).trim();
    const node = wrap.firstElementChild;
    blockEl.insertAdjacentElement("afterend", node);
    const origInputs = $$("input, textarea", blockEl);
    const destInputs = $$("input, textarea", node);
    origInputs.forEach((el, i) => {
      if (destInputs[i]) destInputs[i].value = el.value;
    });
    bindImageUpload(node);
    if (type === "image") {
      const urlInpImg = $$("input", node).find((i) => i.type === "url");
      if (urlInpImg && String(urlInpImg.value || "").trim()) {
        urlInpImg.dispatchEvent(new Event("input", { bubbles: true }));
      }
    }
    bindGrowTextareasIn(node);
    scheduleConteudoRealtimeSync();
  }

  function setToolbarSelectedType(type) {
    selectedType = type || "h1";
    if (!toolbar) return;
    $$(".mp-ca-toolbar__btn", toolbar).forEach((b) => {
      const on = (b.getAttribute("data-block-type") || "") === selectedType;
      b.classList.toggle("is-active", on);
      b.setAttribute("aria-pressed", on ? "true" : "false");
    });
  }

  function cancelBlockPopoverCloseAnimation() {
    if (blockPopoverCloseTimer != null) {
      window.clearTimeout(blockPopoverCloseTimer);
      blockPopoverCloseTimer = null;
    }
  }

  function openBlockTypePopover() {
    if (!blockTypePopover) return;
    cancelBlockPopoverCloseAnimation();
    blockTypePopover.removeAttribute("hidden");
    blockTypePopover.setAttribute("aria-hidden", "false");
    if (btnAdd) btnAdd.setAttribute("aria-expanded", "true");
    requestAnimationFrame(() => blockTypePopover.classList.add("is-open"));
    const firstOpt = $(".mp-ca-block-popover__opt", blockTypePopover);
    if (firstOpt && typeof firstOpt.focus === "function") firstOpt.focus({ preventScroll: true });
  }

  function closeBlockTypePopover() {
    if (!blockTypePopover || blockTypePopover.hasAttribute("hidden")) return;

    if (!blockTypePopover.classList.contains("is-open")) {
      if (blockPopoverCloseTimer != null) return;
      blockTypePopover.setAttribute("hidden", "");
      blockTypePopover.setAttribute("aria-hidden", "true");
      if (btnAdd) btnAdd.setAttribute("aria-expanded", "false");
      return;
    }

    blockTypePopover.classList.remove("is-open");
    if (btnAdd) btnAdd.setAttribute("aria-expanded", "false");

    cancelBlockPopoverCloseAnimation();
    blockPopoverCloseTimer = window.setTimeout(() => {
      blockPopoverCloseTimer = null;
      blockTypePopover.setAttribute("hidden", "");
      blockTypePopover.setAttribute("aria-hidden", "true");
    }, 200);
  }

  function initToolbar() {
    if (!toolbar) return;
    toolbar.addEventListener("click", (e) => {
      const btn = e.target && e.target.closest && e.target.closest(".mp-ca-toolbar__btn[data-block-type]");
      if (!btn) return;
      setToolbarSelectedType(btn.getAttribute("data-block-type") || "h1");
    });
  }

  function initBlocksInteractions() {
    if (!blocksEl) return;

    blocksEl.addEventListener("click", (e) => {
      const dup = e.target && e.target.closest && e.target.closest(".mp-ca-block__dup");
      const del = e.target && e.target.closest && e.target.closest(".mp-ca-block__del");
      const block = e.target && e.target.closest && e.target.closest(".mp-ca-block");
      if (dup && block) duplicateBlock(block);
      if (del && block) {
        const all = $$(".mp-ca-block", blocksEl);
        if (all.length <= 1) {
          $$("input, textarea", block).forEach((el) => {
            el.value = "";
          });
          bindGrowTextareasIn(block);
          scheduleConteudoRealtimeSync();
          return;
        }
        block.remove();
        scheduleConteudoRealtimeSync();
      }
    });

    blocksEl.addEventListener("dragstart", (e) => {
      const block = e.target && e.target.closest && e.target.closest(".mp-ca-block");
      if (!block) return;
      dragEl = block;
      e.dataTransfer.effectAllowed = "move";
      try {
        e.dataTransfer.setData("text/plain", block.getAttribute("data-block-id") || "");
      } catch (_) {}
      block.classList.add("is-dragging");
    });

    blocksEl.addEventListener("dragend", (e) => {
      const block = e.target && e.target.closest && e.target.closest(".mp-ca-block");
      if (block) block.classList.remove("is-dragging");
      dragEl = null;
      scheduleConteudoRealtimeSync();
    });

    blocksEl.addEventListener("dragover", (e) => {
      e.preventDefault();
      const over = e.target && e.target.closest && e.target.closest(".mp-ca-block");
      if (!over || !dragEl || over === dragEl) return;
      const rect = over.getBoundingClientRect();
      const before = e.clientY < rect.top + rect.height / 2;
      if (before) blocksEl.insertBefore(dragEl, over);
      else blocksEl.insertBefore(dragEl, over.nextSibling);
    });

    // sync em tempo real para inputs/textarea dentro dos blocos
    blocksEl.addEventListener("input", scheduleConteudoRealtimeSync, { passive: true });
    blocksEl.addEventListener("change", scheduleConteudoRealtimeSync, { passive: true });
    blocksEl.addEventListener(
      "input",
      (e) => {
        const t = e.target;
        if (t && t.matches && (t.matches("textarea.mp-ca-textarea--quote") || t.matches("textarea.mp-ca-textarea--paragraph"))) {
          autoGrowParagraphOrQuoteTextarea(t);
        }
      },
      { passive: true }
    );
    window.addEventListener(
      "resize",
      () => {
        bindGrowTextareasIn(blocksEl);
      },
      { passive: true }
    );
  }

  /** Monta blocos visuais a partir do array `conteudo_json` (storage, import HTML, etc.) */
  function renderBlocksArray(blocks) {
    if (!blocksEl) return;
    blocksEl.innerHTML = "";
    const list = normalizeImportedBlocks(Array.isArray(blocks) ? blocks : []);
    if (!list.length) {
      appendBlock("h1");
      return;
    }
    list.forEach((b) => {
      const type = String(b?.type || "p").toLowerCase();
      const wrap = document.createElement("div");
      wrap.innerHTML = blockShell(type, bodyFor(type)).trim();
      const node = wrap.firstElementChild;
      blocksEl.appendChild(node);

      const inputs = $$("input, textarea", node);
      if (type === "h1" || type === "h2") {
        if (inputs[0]) inputs[0].value = String(b?.text || "");
      } else if (type === "p") {
        if (inputs[0]) inputs[0].value = String(b?.text || "");
      } else if (type === "quote") {
        if (inputs[0]) inputs[0].value = String(b?.text || "");
        if (inputs[1]) inputs[1].value = String(b?.author || "");
      } else if (type === "image") {
        if (inputs[1]) inputs[1].value = String(b?.url || "");
        if (inputs[2]) inputs[2].value = String(b?.caption || "");
      } else if (type === "video") {
        if (inputs[0]) inputs[0].value = String(b?.url || "");
        if (inputs[1]) inputs[1].value = String(b?.title || "");
      }
      bindImageUpload(node);
      if (type === "image") {
        const urlInpImg = $$("input", node).find((i) => i.type === "url") || $('input[type="url"]', node);
        if (urlInpImg && String(urlInpImg.value || "").trim()) {
          urlInpImg.dispatchEvent(new Event("input", { bubbles: true }));
        }
      }
      bindGrowTextareasIn(node);
    });
    bindGrowTextareasIn(blocksEl);
    scheduleConteudoRealtimeSync();
  }

  /**
   * Garante que o JSON de blocos só usa os 6 tipos da toolbar (nada de tipos “extras”).
   */
  function normalizeImportedBlocks(items) {
    const list = Array.isArray(items) ? items : [];
    const out = [];
    for (const raw of list) {
      if (!raw || typeof raw !== "object") continue;
      let t = String(raw.type || "p").toLowerCase();
      if (!CANONICAL_BLOCK_TYPES.has(t)) {
        const fallbackText =
          raw.text != null
            ? String(raw.text)
            : [raw.url, raw.caption, raw.title, raw.author]
                .filter((x) => x != null && String(x).trim() !== "")
                .map((x) => String(x))
                .join(" — ") || "";
        out.push({ type: "p", text: fallbackText });
        continue;
      }
      if (t === "h1" || t === "h2" || t === "p") {
        out.push({ type: t, text: String(raw.text != null ? raw.text : "") });
      } else if (t === "quote") {
        out.push({
          type: "quote",
          text: String(raw.text != null ? raw.text : ""),
          author: raw.author != null && String(raw.author).trim() !== "" ? String(raw.author) : null,
        });
      } else if (t === "image") {
        out.push({
          type: "image",
          url: String(raw.url != null ? raw.url : "").trim(),
          caption: raw.caption != null && String(raw.caption).trim() !== "" ? String(raw.caption) : null,
        });
      } else if (t === "video") {
        out.push({
          type: "video",
          url: String(raw.url != null ? raw.url : "").trim(),
          title: raw.title != null && String(raw.title).trim() !== "" ? String(raw.title) : null,
        });
      }
    }
    return out;
  }

  function htmlToPlainFallbackParagraph(html) {
    const raw = String(html || "").trim();
    if (!raw) return "";
    try {
      const doc = new DOMParser().parseFromString(raw, "text/html");
      const t =
        doc.body && doc.body.innerText ? String(doc.body.innerText).replace(/\s+/g, " ").trim() : "";
      if (t) return t.length > 12000 ? `${t.slice(0, 12000)}…` : t;
    } catch (_) {}
    const stripped = raw.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
    return stripped.length > 12000 ? `${stripped.slice(0, 12000)}…` : stripped;
  }

  function hydrateFromStorage() {
    if (!blocksEl) return false;
    const prev = readJson(KEY_CONTEUDO, null);
    if (!prev || typeof prev !== "object") return false;
    let blocks = Array.isArray(prev.conteudo_json) && prev.conteudo_json.length ? prev.conteudo_json : null;
    if (!blocks || !blocks.length) {
      const plain = htmlToPlainFallbackParagraph(prev.conteudo_html);
      if (!plain) return false;
      blocks = [{ type: "p", text: plain }];
    }
    renderBlocksArray(blocks);
    return true;
  }

  if (btnAdd) {
    btnAdd.addEventListener("click", (e) => {
      e.stopPropagation();
      const n = $$(".mp-ca-block", blocksEl).length;
      if (n <= 5) {
        appendBlock(selectedType);
        return;
      }
      if (blockTypePopover?.classList.contains("is-open")) {
        closeBlockTypePopover();
        return;
      }
      openBlockTypePopover();
    });
  }

  if (blockTypePopover) {
    blockTypePopover.addEventListener("click", (e) => {
      e.stopPropagation();
      const opt = e.target && e.target.closest && e.target.closest(".mp-ca-block-popover__opt[data-block-type]");
      if (!opt) return;
      const type = opt.getAttribute("data-block-type") || "p";
      if (!CANONICAL_BLOCK_TYPES.has(type)) return;
      setToolbarSelectedType(type);
      appendBlock(type);
      closeBlockTypePopover();
    });

    // Usar `click`, não `mousedown`: scroll pela barra lateral dispara mousedown fora do âncora e fechava o painel.
    document.addEventListener("click", (e) => {
      if (!blockTypePopover.classList.contains("is-open")) return;
      const anchor = $(".mp-ca-add-block-anchor");
      if (anchor && anchor.contains(e.target)) return;
      closeBlockTypePopover();
    });

    document.addEventListener(
      "keydown",
      (e) => {
        if (e.key !== "Escape") return;
        if (!blockTypePopover.classList.contains("is-open")) return;
        e.preventDefault();
        closeBlockTypePopover();
      },
      true
    );
  }

  if (btnSave) {
    btnSave.addEventListener("click", () => {
      void persistConteudo({ goNext: false });
    });
  }

  if (btnNext) {
    btnNext.addEventListener("click", () => {
      void persistConteudo({ goNext: true });
    });
  }

  void (async () => {
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    initToolbar();
    initBlocksInteractions();
    if (!hydrateFromStorage()) {
      appendBlock("h1");
    }
    scheduleConteudoRealtimeSync();
  })();

  function escapeHtml(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function exportBlocks() {
    const blocks = [];
    const htmlParts = [];
    $$(".mp-ca-block", blocksEl || document).forEach((b) => {
      const type = (b.getAttribute("data-type") || "p").toLowerCase();
      const inputs = $$("input, textarea", b);
      const get = (i) => (inputs[i] ? String(inputs[i].value || "").trim() : "");
      if (type === "h1") {
        const text = get(0);
        blocks.push({ type: "h1", text });
        htmlParts.push(`<h1>${escapeHtml(text)}</h1>`);
      } else if (type === "h2") {
        const text = get(0);
        blocks.push({ type: "h2", text });
        htmlParts.push(`<h2>${escapeHtml(text)}</h2>`);
      } else if (type === "p") {
        const text = get(0);
        blocks.push({ type: "p", text });
        htmlParts.push(`<p>${escapeHtml(text)}</p>`);
      } else if (type === "quote") {
        const text = get(0);
        const author = get(1) || null;
        blocks.push({ type: "quote", text, author });
        htmlParts.push(
          `<blockquote><p>${escapeHtml(text)}</p>${author ? `<cite>${escapeHtml(author)}</cite>` : ""}</blockquote>`
        );
      } else if (type === "image") {
        // estrutura: [file] hidden, url, legenda
        const url = get(1);
        const caption = get(2) || null;
        blocks.push({ type: "image", url, caption });
        htmlParts.push(
          `<figure>${url ? `<img src="${escapeHtml(url)}" alt="" />` : ""}${caption ? `<figcaption>${escapeHtml(caption)}</figcaption>` : ""}</figure>`
        );
      } else if (type === "video") {
        // estrutura: url (youtube), titulo opcional
        const url = get(0);
        const title = get(1) || null;
        blocks.push({ type: "video", url, title });
        htmlParts.push(
          `<div data-type="video">${title ? `<strong>${escapeHtml(title)}</strong>` : ""}${url ? `<a href="${escapeHtml(url)}">${escapeHtml(url)}</a>` : ""}</div>`
        );
      } else {
        const text = get(0);
        blocks.push({ type, text });
        htmlParts.push(`<div>${escapeHtml(text)}</div>`);
      }
    });
    return { blocks, conteudo_html: htmlParts.join("\n") };
  }

  function persistConteudoPayloadFromDom() {
    const out = exportBlocks();
    const payload = { conteudo_html: out.conteudo_html, conteudo_json: out.blocks };
    try {
      sessionStorage.setItem(KEY_CONTEUDO, JSON.stringify(payload));
      sessionStorage.setItem(KEY_CONTEUDO_DIRTY, "1");
    } catch (_) {}
    document.dispatchEvent(new CustomEvent("mp-ca:conteudo-changed", { detail: payload }));
    return payload;
  }

  function scheduleConteudoRealtimeSync() {
    if (rafSync) cancelAnimationFrame(rafSync);
    rafSync = requestAnimationFrame(() => {
      rafSync = 0;
      persistConteudoPayloadFromDom();
    });
  }

  window.mpCaSyncConteudoFromDom = function () {
    if (!blocksEl) return null;
    if (rafSync) {
      cancelAnimationFrame(rafSync);
      rafSync = 0;
    }
    return persistConteudoPayloadFromDom();
  };

  const CONTEUDO_VAL_ERR_ID = "mp_ca_conteudo_val_err";

  function clearConteudoStepValidation() {
    if (!conteudoMain) return;
    conteudoMain.querySelectorAll(".mp-ca-conteudo-inline-error").forEach((n) => n.remove());
    conteudoMain.querySelectorAll(".mp-ca-conteudo-field-wrap--invalid").forEach((el) => {
      el.classList.remove("mp-ca-conteudo-field-wrap--invalid");
    });
    conteudoMain.querySelectorAll(".mp-ca-conteudo-input--invalid").forEach((el) => {
      el.classList.remove("mp-ca-conteudo-input--invalid");
    });
    conteudoMain.querySelectorAll("[aria-describedby='mp_ca_conteudo_val_err']").forEach((el) => {
      el.removeAttribute("aria-invalid");
      el.removeAttribute("aria-describedby");
    });
    window.mpCaInlineValidation?.clear(conteudoMain);
  }

  /** Primeira zona visual em volta do controlo (ex.: caixa cinza do título). */
  function conteudoInvalidHighlightWrap(fieldEl) {
    if (!fieldEl) return null;
    return (
      fieldEl.closest(".mp-ca-block__field") ||
      fieldEl.closest(".mp-ca-video-url-row") ||
      fieldEl.closest(".mp-ca-quote__panel") ||
      fieldEl.closest(".mp-ca-block-image") ||
      fieldEl.closest(".mp-ca-block-video") ||
      fieldEl.closest(".mp-ca-add-block-anchor") ||
      null
    );
  }

  /** Mensagem de validação abaixo da caixa envolvente; foco mantém-se no input. */
  function showConteudoInputError(fieldEl, msg) {
    const text = String(msg || "").trim();
    if (!fieldEl || !text) return;
    clearConteudoStepValidation();
    const wrap = conteudoInvalidHighlightWrap(fieldEl) || fieldEl;
    wrap.classList.add("mp-ca-conteudo-field-wrap--invalid");
    const p = document.createElement("p");
    p.className = "mp-ca-conteudo-inline-error";
    p.id = CONTEUDO_VAL_ERR_ID;
    p.setAttribute("role", "alert");
    p.textContent = text;
    wrap.insertAdjacentElement("afterend", p);
    fieldEl.setAttribute("aria-invalid", "true");
    fieldEl.setAttribute("aria-describedby", CONTEUDO_VAL_ERR_ID);
    try {
      wrap.scrollIntoView({ block: "center", behavior: "smooth" });
    } catch (_) {}
    requestAnimationFrame(() => {
      try {
        fieldEl.focus({ preventScroll: true });
      } catch (_) {}
    });
  }

  async function persistConteudo({ goNext }) {
    const out = exportBlocks();
    if (goNext) clearConteudoStepValidation();
    if (goNext && typeof window.mpCaValidateConteudoBlocks === "function") {
      const vc = window.mpCaValidateConteudoBlocks(out.blocks);
      if (!vc.ok) {
        const msg = vc.msg || "Complete o conteúdo educacional antes de avançar.";
        const firstEditableInBlock = (blockEl) => {
          if (!blockEl) return null;
          const body = $(".mp-ca-block__body", blockEl) || blockEl;
          return (
            $("textarea", body) ||
            $('input[type="text"]', body) ||
            $('input[type="url"]', body) ||
            $("input:not([type='hidden']):not([type='file'])", body) ||
            null
          );
        };
        let fieldEl = null;
        if (typeof vc.blockIndex === "number" && vc.blockIndex >= 0 && blocksEl) {
          const rows = $$(".mp-ca-block", blocksEl);
          const target = rows[vc.blockIndex];
          if (target) {
            fieldEl =
              $('input[type="url"]', target) ||
              $('input[type="text"]', target) ||
              $("textarea", target) ||
              $("input:not([type='hidden']):not([type='file'])", target) ||
              null;
          }
        }
        if (!fieldEl && blocksEl) {
          const rows = $$(".mp-ca-block", blocksEl);
          for (let r = 0; r < rows.length; r++) {
            fieldEl = firstEditableInBlock(rows[r]);
            if (fieldEl) break;
          }
        }
        if (!fieldEl && conteudoMain) {
          const addAnch = $(".mp-ca-add-block-anchor", conteudoMain);
          fieldEl = addAnch?.querySelector("button, .mp-ca-btn") || null;
        }
        if (fieldEl) {
          showConteudoInputError(fieldEl, msg);
        } else {
          await window.caAlert(msg);
        }
        return;
      }
    }
    const payload = {
      conteudo_html: out.conteudo_html,
      conteudo_json: out.blocks,
    };
    try {
      sessionStorage.setItem(KEY_CONTEUDO, JSON.stringify(payload));
      sessionStorage.setItem(KEY_CONTEUDO_DIRTY, "1");
    } catch (_) {}

    if (goNext) {
      if (typeof window.mpCaSalvarRascunhoAoAvancarPasso === "function") {
        await window.mpCaSalvarRascunhoAoAvancarPasso();
      }
      const url =
        typeof window.mpCaWizardUrl === "function" ? window.mpCaWizardUrl("revisao") : "/dash/criacao-atividade/revisao";
      if (window.mpNavigate) window.mpNavigate(url);
      else window.location.href = url;
      return;
    }
    if (typeof window.mpCaSalvarRascunhoNaConta === "function") {
      const out = await window.mpCaSalvarRascunhoNaConta(function conteudoRascunhoBuilder() {
        if (typeof window.mpCaBuildPayloadAtividadeCompletaFromSession === "function") {
          return window.mpCaBuildPayloadAtividadeCompletaFromSession();
        }
        return {
          titulo: "",
          disciplina_id: null,
          exercicios: [],
        };
      });
      if (out && out.ok) {
        if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
          window.mpCaGoToDetalhesAtividadeAfterSave();
        }
        return;
      }
      const msg =
        out?.message ||
        out?.json?.message ||
        (out?.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
        "";
      const full = msg
        ? `Conteúdo guardado neste navegador.\n\nConta: ${msg}`
        : "Conteúdo guardado neste navegador. (Confirme sessão e disciplina no Passo 1 para gravar na conta.)";
      if (window.mpCaInlineValidation && conteudoMain && blocksEl) {
        clearConteudoStepValidation();
        window.mpCaInlineValidation.showValidation(conteudoMain, {
          insertBefore: blocksEl,
          message: full,
          highlight: null,
          focusEl: null,
        });
      } else {
        await window.caAlert(full);
      }
      return;
    }
  }

  if (conteudoMain) {
    const clearVal = () => clearConteudoStepValidation();
    conteudoMain.addEventListener("input", clearVal, true);
    conteudoMain.addEventListener("change", clearVal, true);
  }
})();
