/**
 * Comportamento do botão "Sair" da sidebar.
 *
 * Modelo "Tutor + perfis-criança":
 *
 *  - Modo perfil-criança (sessão PHP com `_tutor`, não só JWT stale):
 *      diálogo com "Sair do perfil" ou "Terminar sessão".
 *  - Tutor / professor / admin: logout completo em `/logout`.
 */
(function () {
  var LS_TOKEN_KEYS = ['mini_passageiros_api_key', 'token'];

  function getToken() {
    try {
      for (var i = 0; i < LS_TOKEN_KEYS.length; i++) {
        var t = localStorage.getItem(LS_TOKEN_KEYS[i]);
        if (t && typeof t === 'string') { return t; }
      }
    } catch (e) {}
    return '';
  }

  function decodeJwtPayload(token) {
    if (!token) { return null; }
    var parts = String(token).split('.');
    if (parts.length !== 3) { return null; }
    try {
      var b64 = parts[1].replace(/-/g, '+').replace(/_/g, '/');
      while (b64.length % 4 !== 0) { b64 += '='; }
      var json = atob(b64);
      try {
        json = decodeURIComponent(json.split('').map(function (c) {
          return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2);
        }).join(''));
      } catch (e) {}
      return JSON.parse(json);
    } catch (e) { return null; }
  }

  function readSessionContext() {
    var el = document.getElementById('mp-session-context');
    if (!el) { return null; }
    return {
      modoPerfilCrianca: el.getAttribute('data-modo-perfil-crianca') === '1',
      tipoUsuario: String(el.getAttribute('data-tipo-usuario') || '').toLowerCase()
    };
  }

  function isPerfilCriancaAtivoFromJwt() {
    var payload = decodeJwtPayload(getToken());
    if (!payload) { return false; }
    var data = (payload.data && typeof payload.data === 'object') ? payload.data : payload;
    var tutorId = parseInt(data.gerido_por_tutor_id || 0, 10);
    if (tutorId > 0) { return true; }
    var pid = parseInt(data.perfil_ativo_id || 0, 10);
    return pid > 0;
  }

  /** Preferir sessão PHP (data attributes); JWT só como fallback sem contexto. */
  function isModoPerfilCrianca() {
    var ctx = readSessionContext();
    if (ctx) {
      return ctx.modoPerfilCrianca === true;
    }
    return isPerfilCriancaAtivoFromJwt();
  }

  function goLogoutCompleto() {
    window.location.assign('/logout');
  }

  function goVoltarParaPerfis() {
    window.location.assign('/perfis?restaurar=1');
  }

  function confirmDialog(message, opts) {
    var dlg = window.mpCaDialog;
    if (dlg && typeof dlg.confirm === 'function') {
      return dlg.confirm(message, opts || {});
    }
    return Promise.resolve(window.confirm(message));
  }

  function askLogoutCompleto() {
    return confirmDialog('Tens a certeza que queres terminar a sessão?', {
      title: 'Terminar sessão',
      confirmText: 'Terminar sessão',
      cancelText: 'Cancelar'
    }).then(function (ok) {
      if (ok) { goLogoutCompleto(); }
    });
  }

  function askModoPerfilCrianca() {
    return confirmDialog(
      'Queres sair do perfil da criança e voltar à selecção?',
      {
        title: 'Sair do perfil',
        confirmText: 'Sair do perfil',
        cancelText: 'Terminar sessão'
      }
    ).then(function (sairDoPerfil) {
      if (sairDoPerfil) {
        goVoltarParaPerfis();
        return;
      }
      return askLogoutCompleto();
    });
  }

  function ask() {
    if (isModoPerfilCrianca()) {
      askModoPerfilCrianca();
      return;
    }
    askLogoutCompleto();
  }

  function bind() {
    var btn = document.getElementById('sidebar-btn-logout');
    if (!btn || btn.dataset.bound === '1') { return; }
    btn.dataset.bound = '1';
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      if (typeof e.stopImmediatePropagation === 'function') {
        e.stopImmediatePropagation();
      }
      var li = btn.closest('.nav-item');
      if (li) { li.classList.remove('active'); }
      ask();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
})();
