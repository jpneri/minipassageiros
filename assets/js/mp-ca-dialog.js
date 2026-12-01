/**
 * Diálogos MP — substitui alert/confirm nativos (mesmo fluxo que criacao-atividade).
 * Estilo: /assets/css/mp-ca-dialog.css
 */
(() => {
  function escapeHtml(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  let rootEl = null;
  let resolvePromise = null;
  /** Fecho animado: corresponde à duração em mp-ca-dialog.css (~260ms + margem) */
  let closeAnimTimer = null;
  /** `resolve` da Promise do diálogo que só deve correr após `unlockBodyScroll` (evita corpo preso em overflow:hidden). */
  let pendingDialogResolve = null;
  const CLOSE_ANIM_MS = 300;

  /** Evita “salto” quando o scroll desaparece: compensa a largura da barra (layout não “teleporta”). */
  function scrollbarWidth() {
    return Math.max(0, window.innerWidth - document.documentElement.clientWidth);
  }

  function lockBodyScroll() {
    const w = scrollbarWidth();
    document.body.style.overflow = "hidden";
    if (w > 0) document.body.style.paddingRight = `${w}px`;
  }

  function unlockBodyScroll() {
    document.body.style.overflow = "";
    document.body.style.paddingRight = "";
  }

  function ensureRoot() {
    if (rootEl) return rootEl;
    rootEl = document.createElement("div");
    rootEl.id = "mp_ca_dialog_root";
    rootEl.className = "mp-ca-dialog-overlay";
    rootEl.setAttribute("hidden", "");
    rootEl.setAttribute("role", "presentation");
    rootEl.innerHTML = `
      <div class="mp-ca-dialog" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="mp_ca_dialog_title">
        <div class="mp-ca-dialog__bee" aria-hidden="true">
          <img
            class="mp-ca-dialog__bee-img"
            src="/assets/img/criacao-atividade/abelha-alerta.png"
            width="96"
            height="96"
            alt=""
            decoding="async"
          />
        </div>
        <div class="mp-ca-dialog__bubble">
          <strong class="mp-ca-dialog__title" id="mp_ca_dialog_title">Atenção!</strong>
          <p class="mp-ca-dialog__body" id="mp_ca_dialog_body"></p>
        </div>
        <div class="mp-ca-dialog__actions" id="mp_ca_dialog_actions">
          <button type="button" class="mp-ca-dialog__btn mp-ca-dialog__btn--ghost" id="mp_ca_dialog_cancel">Cancelar</button>
          <button type="button" class="mp-ca-dialog__btn mp-ca-dialog__btn--primary" id="mp_ca_dialog_confirm">
            Confirmar <span class="mp-ca-dialog__arrow" aria-hidden="true"><img class="mp-ca-dialog__arrow-img" src="/assets/img/cont.at/SVG.svg" alt="" width="11" height="12" decoding="async" /></span>
          </button>
        </div>
      </div>`;
    document.body.appendChild(rootEl);

    const overlay = rootEl;
    const btnCancel = rootEl.querySelector("#mp_ca_dialog_cancel");
    const btnConfirm = rootEl.querySelector("#mp_ca_dialog_confirm");

    function finish(value) {
      const fn = resolvePromise;
      if (overlay.hasAttribute("hidden")) {
        resolvePromise = null;
        pendingDialogResolve = null;
        if (fn) fn(value);
        return;
      }
      if (overlay.classList.contains("mp-ca-dialog-overlay--closing")) return;

      resolvePromise = null;
      pendingDialogResolve = fn;
      overlay.classList.add("mp-ca-dialog-overlay--closing");

      if (closeAnimTimer != null) {
        window.clearTimeout(closeAnimTimer);
        closeAnimTimer = null;
      }

      closeAnimTimer = window.setTimeout(() => {
        closeAnimTimer = null;
        overlay.classList.remove("mp-ca-dialog-overlay--closing");
        overlay.setAttribute("hidden", "");
        unlockBodyScroll();
        const cb = pendingDialogResolve;
        pendingDialogResolve = null;
        if (cb) cb(value);
      }, CLOSE_ANIM_MS);
    }

    btnCancel.addEventListener("click", () => finish(false));
    btnConfirm.addEventListener("click", () => finish(true));
    overlay.addEventListener("click", (e) => {
      if (e.target === overlay) {
        const single = btnCancel.style.display === "none";
        finish(single ? true : false);
      }
    });

    document.addEventListener(
      "keydown",
      (e) => {
        if (overlay.hasAttribute("hidden")) return;
        if (e.key === "Escape") {
          e.preventDefault();
          const single = btnCancel.style.display === "none";
          finish(single ? true : false);
        }
      },
      true
    );

    return rootEl;
  }

  /**
   * @param {{ title?: string, message: string, confirmText?: string, cancelText?: string, showCancel?: boolean }} opts
   * @returns {Promise<boolean>}
   */
  function show(opts) {
    const {
      title = "Atenção!",
      message = "",
      confirmText = "Confirmar",
      cancelText = "Cancelar",
      showCancel = false,
    } = opts || {};

    ensureRoot();
    const overlay = rootEl;
    const titleEl = overlay.querySelector("#mp_ca_dialog_title");
    const bodyEl = overlay.querySelector("#mp_ca_dialog_body");
    const btnCancel = overlay.querySelector("#mp_ca_dialog_cancel");
    const btnConfirm = overlay.querySelector("#mp_ca_dialog_confirm");
    const actions = overlay.querySelector("#mp_ca_dialog_actions");

    titleEl.textContent = title;
    bodyEl.innerHTML = escapeHtml(message).replace(/\n/g, "<br>");

    btnCancel.textContent = cancelText;
    btnCancel.style.display = showCancel ? "" : "none";

    const confirmBtnLabel = showCancel ? confirmText : confirmText || "Entendi";
    btnConfirm.innerHTML =
      escapeHtml(confirmBtnLabel) +
      ` <span class="mp-ca-dialog__arrow" aria-hidden="true"><img class="mp-ca-dialog__arrow-img" src="/assets/img/cont.at/SVG.svg" alt="" width="11" height="12" decoding="async" /></span>`;

    actions.classList.toggle("mp-ca-dialog__actions--single", !showCancel);

    return new Promise((resolve) => {
      if (closeAnimTimer != null) {
        window.clearTimeout(closeAnimTimer);
        closeAnimTimer = null;
        if (pendingDialogResolve) {
          const pr = pendingDialogResolve;
          pendingDialogResolve = null;
          try {
            pr(false);
          } catch (_) {}
        }
        overlay.classList.remove("mp-ca-dialog-overlay--closing");
        overlay.setAttribute("hidden", "");
        unlockBodyScroll();
      }
      if (resolvePromise) {
        const abandoned = resolvePromise;
        resolvePromise = null;
        try {
          abandoned(false);
        } catch (_) {}
      }
      resolvePromise = resolve;
      overlay.classList.remove("mp-ca-dialog-overlay--closing");
      overlay.removeAttribute("hidden");
      lockBodyScroll();
      requestAnimationFrame(() => {
        btnConfirm.focus({ preventScroll: true });
      });
    });
  }

  function alert(message, opts) {
    return show({
      message: String(message),
      title: (opts && opts.title) || "Atenção!",
      confirmText: (opts && opts.confirmText) || "Entendi",
      showCancel: false,
    }).then(() => undefined);
  }

  function confirm(message, opts) {
    return show({
      message: String(message),
      title: (opts && opts.title) || "Atenção!",
      confirmText: (opts && opts.confirmText) || "Confirmar",
      cancelText: (opts && opts.cancelText) || "Cancelar",
      showCancel: true,
    });
  }

  window.mpCaDialog = { show, alert, confirm };

  /**
   * @param {string} msg
   * @param {string | { title?: string, redirectTo?: string }} [titleOrOpts]
   * @param {{ redirectTo?: string }} [third] só quando o 2.º argumento é o título (string)
   */
  window.caAlert = (msg, titleOrOpts, third) => {
    let title = "Atenção!";
    let redirectTo = "";
    if (typeof titleOrOpts === "string") {
      title = titleOrOpts || "Atenção!";
      if (third && typeof third === "object" && third.redirectTo) {
        redirectTo = String(third.redirectTo).trim();
      }
    } else if (titleOrOpts && typeof titleOrOpts === "object") {
      title = titleOrOpts.title || "Atenção!";
      if (titleOrOpts.redirectTo) redirectTo = String(titleOrOpts.redirectTo).trim();
    }
    return window.mpCaDialog.alert(String(msg), { title }).then(() => {
      if (redirectTo) window.location.assign(redirectTo);
    });
  };
})();
