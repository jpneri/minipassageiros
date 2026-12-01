/**
 * Validação inline partilhada nos passos do assistente (faixa + destaque, sem modal).
 * Estilos: shell.css (.mp-ca-inline-alert, .mp-ca-inline-field-msg, .mp-ca-inline-target--invalid)
 */
(() => {
  const BANNER_ID = "mp_ca_inline_val_banner";
  const INVALID = "mp-ca-inline-target--invalid";
  const FIELD_MSG_CLASS = "mp-ca-inline-field-msg";
  const FIELD_NOTICE_CLASS = "mp-ca-inline-field-msg--notice";

  function normalizeHighlight(highlight) {
    if (!highlight) return [];
    return Array.isArray(highlight) ? highlight.filter(Boolean) : [highlight];
  }

  function clear(scopeEl) {
    const scope = scopeEl && scopeEl.querySelectorAll ? scopeEl : document;
    if (!scope || !scope.querySelectorAll) return;
    scope.querySelectorAll(".mp-ca-inline-alert").forEach((n) => n.remove());
    scope.querySelectorAll(`.${FIELD_MSG_CLASS}`).forEach((n) => n.remove());
    Array.from(scope.getElementsByClassName(INVALID)).forEach((el) => el.classList.remove(INVALID));
    scope.querySelectorAll("[data-mp-ca-inline-invalid]").forEach((el) => {
      el.removeAttribute("aria-invalid");
      el.removeAttribute("aria-describedby");
      el.removeAttribute("data-mp-ca-inline-invalid");
    });
  }

  function scrollToEl(el) {
    if (!el) return;
    try {
      el.scrollIntoView({ block: "center", behavior: "smooth" });
    } catch (_) {}
  }

  function focusEl(el) {
    if (!el) return;
    requestAnimationFrame(() => {
      try {
        el.focus({ preventScroll: true });
      } catch (_) {}
    });
  }

  /**
   * @param {ParentNode | Document | null} scopeEl
   * @param {{
   *   insertBefore: Element | null,
   *   message: string,
   *   messagePlacement?: "before" | "afterend",
   *   highlight?: Element | Element[] | null,
   *   focusEl?: Element | null
   * }} opts
   * - messagePlacement "before" (default): faixa acima de insertBefore (precisa de parentNode).
   * - "afterend": parágrafo discreto logo abaixo de insertBefore (âncora).
   */
  function showValidation(scopeEl, opts) {
    const o = opts || {};
    const msg = String(o.message || "").trim();
    const insertBefore = o.insertBefore;
    const placement = o.messagePlacement === "afterend" ? "afterend" : "before";
    const parent = insertBefore && insertBefore.parentNode;
    if (!msg || !insertBefore) {
      if (msg && typeof window.caAlert === "function") void window.caAlert(msg);
      return;
    }
    if (placement === "before" && !parent) {
      if (typeof window.caAlert === "function") void window.caAlert(msg);
      return;
    }
    const scope =
      scopeEl && scopeEl !== document && typeof scopeEl.querySelectorAll === "function"
        ? scopeEl
        : insertBefore.closest(".mp-ca__main") || insertBefore.closest(".mp-ca") || document;
    clear(scope);

    const msgEl =
      placement === "afterend" ? document.createElement("p") : document.createElement("div");
    msgEl.id = BANNER_ID;
    msgEl.className =
      placement === "afterend" ? FIELD_MSG_CLASS : "mp-ca-inline-alert mp-ca-inline-alert--error";
    msgEl.setAttribute("role", "alert");
    msgEl.textContent = msg;
    if (placement === "afterend") {
      insertBefore.insertAdjacentElement("afterend", msgEl);
    } else {
      parent.insertBefore(msgEl, insertBefore);
    }

    const highlights = normalizeHighlight(o.highlight);
    highlights.forEach((el) => el.classList.add(INVALID));

    const fe = o.focusEl || highlights[0] || null;
    if (fe) {
      fe.setAttribute("aria-invalid", "true");
      fe.setAttribute("aria-describedby", BANNER_ID);
      fe.setAttribute("data-mp-ca-inline-invalid", "1");
    }

    scrollToEl(highlights[0] || msgEl);
    focusEl(fe || msgEl);
  }

  /**
   * Mensagem por baixo de um bloco (ex.: confirmação na revisão, sucesso ao publicar).
   * @param {ParentNode | Document | null} scopeEl
   * @param {{
   *   insertBefore: Element | null,
   *   message: string,
   *   tone?: "success" | "error" | "info",
   *   highlight?: Element | Element[] | null,
   *   focusEl?: Element | null
   * }} opts
   */
  function showFieldNotice(scopeEl, opts) {
    const o = opts || {};
    const msg = String(o.message || "").trim();
    const insertBefore = o.insertBefore;
    const tone = o.tone === "success" || o.tone === "error" ? o.tone : "info";
    if (!msg || !insertBefore) {
      if (msg && typeof window.caAlert === "function") void window.caAlert(msg);
      return;
    }
    const scope =
      scopeEl && scopeEl !== document && typeof scopeEl.querySelectorAll === "function"
        ? scopeEl
        : insertBefore.closest(".mp-ca__main") || insertBefore.closest(".mp-ca") || document;
    clear(scope);

    const msgEl = document.createElement("p");
    msgEl.id = BANNER_ID;
    msgEl.className = `${FIELD_MSG_CLASS} ${FIELD_NOTICE_CLASS} mp-ca-inline-field-msg--${tone}`;
    msgEl.setAttribute("role", "status");
    msgEl.textContent = msg;
    insertBefore.insertAdjacentElement("afterend", msgEl);

    if (tone === "error") {
      const highlights = normalizeHighlight(o.highlight);
      highlights.forEach((el) => el.classList.add(INVALID));
      const fe = o.focusEl || highlights[0] || null;
      if (fe) {
        fe.setAttribute("aria-invalid", "true");
        fe.setAttribute("aria-describedby", BANNER_ID);
        fe.setAttribute("data-mp-ca-inline-invalid", "1");
      }
      scrollToEl(highlights[0] || msgEl);
      focusEl(fe || msgEl);
      return;
    }

    scrollToEl(msgEl);
  }

  window.mpCaInlineValidation = {
    INVALID,
    clear,
    showValidation,
    showFieldNotice,
    scrollToEl,
    focusEl,
  };
})();
