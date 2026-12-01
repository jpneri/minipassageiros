(() => {
  const $ = (sel, root = document) => root.querySelector(sel);

  const btnSave = $("#btn_ca_revisao_save");
  const btnNext = $("#btn_ca_revisao_next");
  const confirm = $("#ca_revisao_confirm");
  const previewRoot = $("#ca_revisao_preview");
  const metaWrap = $("#ca_revisao_meta");
  const metaTitulo = $("#ca_revisao_meta_titulo");
  const revisaoMain = btnNext?.closest(".mp-ca__main") || document.querySelector("main.mp-ca__main");

  const KEY_BASICO = "mp_ca_basico_payload";
  const KEY_CONTEUDO = "mp_ca_conteudo_payload";
  const KEY_REVISAO_CONFIRM = "mp_ca_revisao_confirm";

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

  function escapeHtml(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function scheduleRevisaoSync() {
    try {
      sessionStorage.setItem(KEY_REVISAO_CONFIRM, confirm && confirm.checked ? "1" : "0");
    } catch (_) {}
    document.dispatchEvent(new CustomEvent("mp-ca:revisao-changed"));
  }

  function blocksFromConteudoPayload(conteudo) {
    const c = conteudo && typeof conteudo === "object" ? conteudo : {};
    let blocks = Array.isArray(c.conteudo_json) && c.conteudo_json.length ? [...c.conteudo_json] : [];
    if (!blocks.length) {
      const raw = String(c.conteudo_html || "").trim();
      if (!raw) return [];
      try {
        const doc = new DOMParser().parseFromString(raw, "text/html");
        const t =
          doc.body && doc.body.innerText ? String(doc.body.innerText).replace(/\s+/g, " ").trim() : "";
        if (t) return [{ type: "p", text: t.length > 12000 ? `${t.slice(0, 12000)}…` : t }];
      } catch (_) {}
      const stripped = raw.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim();
      if (stripped) return [{ type: "p", text: stripped.length > 12000 ? `${stripped.slice(0, 12000)}…` : stripped }];
    }
    return blocks;
  }

  function renderPreviewFromBlocks(blocks) {
    if (!previewRoot) return;
    const list = Array.isArray(blocks) ? blocks : [];
    if (!list.length) {
      previewRoot.innerHTML = `
        <div class="mp-ca-revisao-preview__sheet mp-ca-revisao-preview__sheet--empty">
          <div class="mp-ca-revisao-preview__empty">
            <p>Ainda não há blocos de conteúdo. Volte ao passo <strong>Conteúdo</strong> para criar títulos, parágrafos, imagens ou vídeos.</p>
          </div>
        </div>`;
      return;
    }

    const parts = [];
    list.forEach((b) => {
      const t = String(b?.type || "p").toLowerCase();
      if (t === "h1") {
        parts.push(`<h3 class="mp-ca-revisao-preview__h1">${escapeHtml(b.text)}</h3>`);
      } else if (t === "h2") {
        parts.push(`<h4 class="mp-ca-revisao-preview__h2">${escapeHtml(b.text)}</h4>`);
      } else if (t === "p") {
        parts.push(`<p class="mp-ca-revisao-preview__p">${escapeHtml(b.text)}</p>`);
      } else if (t === "quote") {
        const author = b.author ? `<cite class="mp-ca-revisao-preview__quote-author">${escapeHtml(b.author)}</cite>` : "";
        parts.push(`
          <blockquote class="mp-ca-revisao-preview__quote">
            <p class="mp-ca-revisao-preview__quote-text">${escapeHtml(b.text)}</p>
            ${author}
          </blockquote>`);
      } else if (t === "image") {
        const url = String(b.url || "").trim();
        const cap = b.caption ? `<figcaption class="mp-ca-revisao-preview__caption">${escapeHtml(b.caption)}</figcaption>` : "";
        const inner = url
          ? `<div class="mp-ca-revisao-preview__img-wrap"><img class="mp-ca-revisao-preview__img" src="${escapeHtml(url)}" alt="" loading="lazy" decoding="async" /></div>`
          : `<div class="mp-ca-revisao-preview__img-wrap mp-ca-revisao-preview__img-wrap--placeholder" role="img" aria-label="Sem imagem"></div>`;
        parts.push(`<figure class="mp-ca-revisao-preview__figure">${inner}${cap}</figure>`);
      } else if (t === "video") {
        const url = String(b.url || "").trim();
        const title = b.title ? `<div class="mp-ca-revisao-preview__video-title">${escapeHtml(b.title)}</div>` : "";
        const link = url
          ? `<a class="mp-ca-revisao-preview__video-link" href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer">${escapeHtml(url)}</a>`
          : `<span class="mp-ca-revisao-preview__video-empty">Sem URL de vídeo</span>`;
        parts.push(`<div class="mp-ca-revisao-preview__video">${title}${link}</div>`);
      }
    });
    previewRoot.innerHTML = `<div class="mp-ca-revisao-preview__sheet">${parts.join("\n")}</div>`;
  }

  function hydratePreview() {
    const basico = readJson(KEY_BASICO, {});
    const conteudo = readJson(KEY_CONTEUDO, {});
    const titulo = String(basico?.titulo || "").trim();
    if (metaWrap && metaTitulo) {
      if (titulo) {
        metaTitulo.textContent = titulo;
        metaWrap.hidden = false;
      } else {
        metaTitulo.textContent = "";
        metaWrap.hidden = true;
      }
    }
    const blocks = blocksFromConteudoPayload(conteudo);
    renderPreviewFromBlocks(blocks);
  }

  function hydrateConfirmCheckbox() {
    if (!confirm) return;
    try {
      const editId =
        document.body?.dataset?.editarAtividadeId &&
        /^\d+$/.test(String(document.body.dataset.editarAtividadeId).trim());
      const editPub = sessionStorage.getItem("mp_ca_editar_forca_publicado") === "1";
      const v = sessionStorage.getItem(KEY_REVISAO_CONFIRM);
      if (editPub || v === "1" || editId) confirm.checked = true;
      else if (v === "0") confirm.checked = false;
    } catch (_) {}
  }

  if (confirm) {
    confirm.addEventListener("change", () => {
      scheduleRevisaoSync();
      window.mpCaInlineValidation?.clear(revisaoMain);
    });
  }

  if (btnSave) {
    btnSave.addEventListener("click", () => {
      void persist({ goNext: false });
    });
  }

  if (btnNext) {
    btnNext.addEventListener("click", () => {
      void persist({ goNext: true });
    });
  }

  async function persist({ goNext }) {
    scheduleRevisaoSync();
    const iv = window.mpCaInlineValidation;
    if (goNext && iv && revisaoMain) iv.clear(revisaoMain);
    if (goNext) {
      const basico = readJson(KEY_BASICO, {});
      if (typeof window.mpCaValidateBasicoPayload === "function") {
        const vb = window.mpCaValidateBasicoPayload(basico);
        if (!vb.ok) {
          const msg =
            (vb.msg || "Complete o passo Informações básicas.") + " Use «Voltar» até ao passo 1 ou 2 para corrigir.";
          if (iv && revisaoMain && previewRoot) {
            iv.showValidation(revisaoMain, {
              insertBefore: previewRoot,
              message: msg,
              highlight: previewRoot,
            });
          } else {
            await window.caAlert(
              (vb.msg || "Complete o passo Informações básicas.") +
                "\n\nUse «Voltar» até ao passo 1 ou 2 para corrigir."
            );
          }
          return;
        }
      }
      const conteudo = readJson(KEY_CONTEUDO, {});
      const blocks = blocksFromConteudoPayload(conteudo);
      if (typeof window.mpCaValidateConteudoBlocks === "function") {
        const vc = window.mpCaValidateConteudoBlocks(blocks);
        if (!vc.ok) {
          const msg = (vc.msg || "Complete o passo Conteúdo.") + " Volte ao passo 2 para corrigir.";
          if (iv && revisaoMain && previewRoot) {
            iv.showValidation(revisaoMain, {
              insertBefore: previewRoot,
              message: msg,
              highlight: previewRoot,
            });
          } else {
            await window.caAlert((vc.msg || "Complete o passo Conteúdo.") + "\n\nVolte ao passo 2 para corrigir.");
          }
          return;
        }
      }
      if (!confirm || !confirm.checked) {
        const msgCurto = "Marque a caixa para continuar.";
        const msgAlerta =
          "Marque a confirmação para avançar: confirma que reviu o conteúdo e que é adequado para crianças dos 4 aos 14 anos.";
        const wrap = confirm?.closest(".mp-ca-revisao-confirm");
        if (iv && revisaoMain && wrap && confirm) {
          if (typeof iv.showFieldNotice === "function") {
            iv.showFieldNotice(revisaoMain, {
              insertBefore: wrap,
              message: msgCurto,
              tone: "error",
              highlight: wrap,
              focusEl: confirm,
            });
          } else {
            iv.showValidation(revisaoMain, {
              insertBefore: wrap,
              messagePlacement: "afterend",
              message: msgCurto,
              highlight: wrap,
              focusEl: confirm,
            });
          }
        } else {
          await window.caAlert(msgAlerta);
        }
        return;
      }
      if (typeof window.mpCaSalvarRascunhoAoAvancarPasso === "function") {
        await window.mpCaSalvarRascunhoAoAvancarPasso();
      }
      const url =
        typeof window.mpCaWizardUrl === "function"
          ? window.mpCaWizardUrl("modo-aprender")
          : "/dash/criacao-atividade/modo-aprender";
      if (window.mpNavigate) window.mpNavigate(url);
      else window.location.href = url;
      return;
    }
    if (typeof window.mpCaSalvarRascunhoNaConta === "function") {
      const out = await window.mpCaSalvarRascunhoNaConta(function () {
        if (typeof window.mpCaBuildPayloadAtividadeCompletaFromSession === "function") {
          return window.mpCaBuildPayloadAtividadeCompletaFromSession();
        }
        return { titulo: "", disciplina_id: null, exercicios: [] };
      });
      if (out && out.ok) {
        if (typeof window.mpCaGoToDetalhesAtividadeAfterSave === "function") {
          window.mpCaGoToDetalhesAtividadeAfterSave();
        }
        return;
      }
      const detail =
        out?.message ||
        out?.json?.message ||
        (out?.json?.errors && Array.isArray(out.json.errors) ? out.json.errors.join("\n") : "") ||
        "";
      const full = detail
        ? `Confirmação guardada neste navegador.\n\nNão foi possível sincronizar com a conta: ${detail}`
        : "Confirmação guardada neste navegador. (Não foi possível sincronizar com a conta — verifique sessão e disciplina no Passo 1.)";
      const iv = window.mpCaInlineValidation;
      if (iv && revisaoMain && previewRoot) {
        iv.clear(revisaoMain);
        iv.showValidation(revisaoMain, {
          insertBefore: previewRoot,
          message: full,
          highlight: previewRoot,
        });
      } else {
        await window.caAlert(full);
      }
      return;
    }
  }

  void (async () => {
    if (typeof window.mpCaHydrateEdicaoIfNeeded === "function") {
      try {
        await window.mpCaHydrateEdicaoIfNeeded();
      } catch (_) {}
    }
    hydrateConfirmCheckbox();
    hydratePreview();
    scheduleRevisaoSync();
  })();

  document.addEventListener("mp-ca:conteudo-changed", () => {
    hydratePreview();
    scheduleRevisaoSync();
  });

  document.addEventListener("mp-ca:edicao-hydrated", () => {
    hydrateConfirmCheckbox();
    hydratePreview();
    scheduleRevisaoSync();
  });
})();
