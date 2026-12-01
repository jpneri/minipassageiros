document.addEventListener('DOMContentLoaded', function () {
  function setInputError(el, on) {
    if (!el) return;
    if (on) el.classList.add('error');
    else el.classList.remove('error');
  }

  function setTermsError(on) {
    var wrapper = document.querySelector('.terms-wrapper');
    if (!wrapper) return;
    if (on) wrapper.classList.add('error');
    else wrapper.classList.remove('error');
  }

  function clearErrors() {
    setInputError(document.getElementById('fullname'), false);
    setInputError(document.getElementById('email'), false);
    setInputError(document.getElementById('password'), false);
    setInputError(document.getElementById('confirm-password'), false);
    setTermsError(false);
  }

  function focusFirstError() {
    var first = form.querySelector('.form-input.error, .terms-wrapper.error .terms-checkbox');
    if (first && typeof first.focus === 'function') {
      first.focus();
    }
  }

  function normalizeRole(roleRaw) {
    const r = String(roleRaw || '').toLowerCase().trim();
    if (r === 'professor') return 'professor';
    if (r === 'tutor') return 'tutor';
    // Compatibilidade com pages/links antigas que ainda passem 'estudante'
    if (r === 'estudante' || r === 'aluno') return 'aluno';
    return 'tutor';
  }

  function makeCodigoUnico(tipoUsuario) {
    let prefix = 'ALU';
    if (tipoUsuario === 'professor') prefix = 'PROF';
    else if (tipoUsuario === 'tutor') prefix = 'TUT';
    const rand = Math.floor(1000 + Math.random() * 9000);
    return prefix + rand;
  }

  async function postRegister(payload) {
    const res = await fetch('/api/v1/auth/register', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    let data = null;
    try { data = await res.json(); } catch (_) {}
    return { ok: res.ok, status: res.status, data };
  }

  async function tryRegisterWithRetries(basePayload, maxTries) {
    let last = null;
    for (let i = 0; i < maxTries; i++) {
      const codigo = makeCodigoUnico(basePayload.tipo_usuario);
      const attemptPayload = Object.assign({}, basePayload, { codigo_unico: codigo });
      // eslint-disable-next-line no-await-in-loop
      last = await postRegister(attemptPayload);

      if (last.ok && last.data && last.data.success) {
        return last;
      }

      const msg = String((last.data && (last.data.message || last.data.error)) || '');
      // Se falhar por código único já existir, tenta outro
      if (/c[oó]digo\s+u[nú]nico/i.test(msg) && /(uso|existe|j[aá]\s+est[aá]\s+em\s+uso)/i.test(msg)) {
        continue;
      }

      return last;
    }
    return last;
  }

  const form = document.getElementById('signupForm');
  if (!form) return;

  const fullnameEl = document.getElementById('fullname');
  const emailEl = document.getElementById('email');
  const passEl = document.getElementById('password');
  const confirmEl = document.getElementById('confirm-password');
  const termsEl = document.getElementById('terms');

  if (fullnameEl) fullnameEl.addEventListener('input', clearErrors);
  if (emailEl) emailEl.addEventListener('input', clearErrors);
  if (passEl) passEl.addEventListener('input', clearErrors);
  if (confirmEl) confirmEl.addEventListener('input', clearErrors);
  if (termsEl) termsEl.addEventListener('change', clearErrors);

  form.addEventListener('submit', async function (e) {
    e.preventDefault();
    clearErrors();

    const nome = String(fullnameEl && fullnameEl.value ? fullnameEl.value : '').trim();
    const email = String(emailEl && emailEl.value ? emailEl.value : '').trim();
    const senha = String(passEl && passEl.value ? passEl.value : '');
    const confirmar = String(confirmEl && confirmEl.value ? confirmEl.value : '');
    const termosOk = !!(termsEl && termsEl.checked);
    const tipoUsuario = normalizeRole(form.dataset.role);

    let hasError = false;
    if (!nome) { setInputError(fullnameEl, true); hasError = true; }
    if (!email) { setInputError(emailEl, true); hasError = true; }
    if (!senha) { setInputError(passEl, true); hasError = true; }
    else if (typeof MpSenhaStrength !== 'undefined' && !MpSenhaStrength.isSenhaValida(senha)) {
      setInputError(passEl, true);
      setInputError(confirmEl, true);
      hasError = true;
    }
    if (!confirmar || confirmar !== senha) { setInputError(confirmEl, true); hasError = true; }
    if (!termosOk) { setTermsError(true); hasError = true; }

    if (hasError) {
      focusFirstError();
      return;
    }

    const submitButton = form.querySelector('button[type="submit"]');
    const originalButtonHtml = submitButton ? submitButton.innerHTML : '';
    if (submitButton) {
      submitButton.disabled = true;
      submitButton.innerHTML = '<span>Criando...</span>';
    }

    try {
      const payloadBase = {
        nome_completo: nome,
        email: email,
        senha: senha,
        tipo_usuario: tipoUsuario
      };

      const result = await tryRegisterWithRetries(payloadBase, 5);
      const ok = !!(result && result.ok && result.data && result.data.success);

      if (!ok) {
        setInputError(emailEl, true);
        if (emailEl && typeof emailEl.focus === 'function') emailEl.focus();
        return;
      }

      // Se a API devolver token, guarda (mantém padrão do login.js)
      const token = (result.data && result.data.data && result.data.data.token) ? result.data.data.token : null;
      if (token) {
        localStorage.setItem('mini_passageiros_api_key', token);
        localStorage.setItem('token', token);
      }

      // Fase 2 — destino pós-cadastro depende do papel:
      //   - tutor: vai a `/login` (a API de register não devolve token
      //     auto-loga); ao logar, o backend redirecciona para /perfis,
      //     que mostra estado vazio e convida a criar o 1º perfil.
      //   - outros: comportamento legado.
      var redirectUrl;
      if (tipoUsuario === 'tutor') {
        redirectUrl = '/login?role=tutor&cadastro_tutor_ok=1';
      } else {
        redirectUrl = (result.data && result.data.data && result.data.data.redirect_url)
          ? result.data.data.redirect_url
          : '/dash/home';
      }
      if (window.mpNavigate) window.mpNavigate(redirectUrl);
      else window.location.href = redirectUrl;
    } catch (err) {
      // Falha de rede / JS
      console.error('Erro ao criar conta:', err);
      await window.mpCaDialog.alert('Erro ao criar conta. Verifique sua conexão e tente novamente.');
    } finally {
      if (submitButton) {
        submitButton.disabled = false;
        submitButton.innerHTML = originalButtonHtml;
      }
    }
  });
});

