document.addEventListener('DOMContentLoaded', function () {
    var ROLE_COPY = {
        tutor: {
            title: 'Entrar como Tutor',
            subtitle: 'Escolhe depois qual criança vai embarcar hoje.',
            submit: 'Entrar como Tutor'
        },
        professor: {
            title: 'Entrar como Professor',
            subtitle: 'Gere turmas, atividades e percursos.',
            submit: 'Entrar como Professor'
        }
    };

    var loginCard = document.getElementById('loginCard');
    var loginForm = document.getElementById('loginForm');
    var titleEl = document.getElementById('loginWelcomeTitle');
    var subtitleEl = document.getElementById('loginWelcomeSubtitle');
    var submitLabelEl = document.getElementById('loginSubmitLabel');
    var roleAlert = document.getElementById('loginRoleAlert');
    var roleAlertText = document.getElementById('loginRoleAlertText');
    var successAlert = document.getElementById('loginSuccessAlert');
    var createAccountBtn = document.getElementById('createAccountBtn');
    var btnTutor = document.getElementById('loginRoleTutor');
    var btnProfessor = document.getElementById('loginRoleProfessor');

    var currentExpectedRole = null;

    function normalizeRole(raw) {
        var r = String(raw || '').toLowerCase().trim();
        if (r === 'tutor' || r === 'professor') return r;
        return null;
    }

    function readInitialRole() {
        if (loginCard && loginCard.dataset.expectedRole) {
            return normalizeRole(loginCard.dataset.expectedRole);
        }
        try {
            var params = new URLSearchParams(window.location.search);
            return normalizeRole(params.get('role'));
        } catch (e) {
            return null;
        }
    }

    function hideRoleAlert() {
        if (!roleAlert) return;
        roleAlert.hidden = true;
        if (roleAlertText) roleAlertText.textContent = '';
    }

    function showRoleAlert(message) {
        if (!roleAlert || !roleAlertText) return;
        roleAlertText.textContent = message;
        roleAlert.hidden = false;
    }

    function showRoleMismatch(data) {
        var message = (data && data.message)
            ? data.message
            : 'Esta conta não corresponde ao perfil selecionado.';
        showRoleAlert(message);
    }

    function handleLoginFailure(data, email, submitButton, originalButtonText) {
        var code = data && data.code;
        var message = (data && data.message)
            ? data.message
            : 'E-mail ou palavra-passe incorrectos.';

        if (code === 'role_mismatch' || code === 'role_required') {
            showRoleMismatch(data);
        } else {
            showRoleAlert(message);
            if (email) document.getElementById('email').classList.add('error');
            document.getElementById('password').classList.add('error');
        }

        submitButton.disabled = false;
        submitButton.innerHTML = originalButtonText;
    }

    function updateLoginRoleUI(role) {
        var copy = ROLE_COPY[role];
        if (!copy) return;

        if (titleEl) titleEl.textContent = copy.title;
        if (subtitleEl) subtitleEl.textContent = copy.subtitle;
        if (submitLabelEl) submitLabelEl.textContent = copy.submit;

        if (btnTutor) {
            var tutorActive = role === 'tutor';
            btnTutor.classList.toggle('active', tutorActive);
            btnTutor.setAttribute('aria-selected', tutorActive ? 'true' : 'false');
        }
        if (btnProfessor) {
            var profActive = role === 'professor';
            btnProfessor.classList.toggle('active', profActive);
            btnProfessor.setAttribute('aria-selected', profActive ? 'true' : 'false');
        }

        if (createAccountBtn) {
            createAccountBtn.dataset.href = '/cadastro';
        }
    }

    function persistAuthRole(role) {
        if (!role) return;
        try {
            sessionStorage.setItem('mp_auth_role', role);
        } catch (e) {}
    }

    function selectLoginRole(role) {
        role = normalizeRole(role);
        if (!role || role === currentExpectedRole) return;

        currentExpectedRole = role;
        updateLoginRoleUI(role);
        persistAuthRole(role);
        hideRoleAlert();

        try {
            var url = new URL(window.location.href);
            url.searchParams.set('role', role);
            window.history.replaceState({}, '', url.pathname + url.search);
        } catch (e) {}
    }

    function bindRoleSwitch() {
        if (btnTutor) {
            btnTutor.addEventListener('click', function () {
                selectLoginRole('tutor');
            });
        }
        if (btnProfessor) {
            btnProfessor.addEventListener('click', function () {
                selectLoginRole('professor');
            });
        }
    }

    function initRoleSwitch() {
        currentExpectedRole = readInitialRole();

        if (loginCard && loginCard.dataset.cadastroTutorOk === '1') {
            currentExpectedRole = 'tutor';
            if (successAlert) successAlert.hidden = false;
        }

        if (!currentExpectedRole) {
            if (window.mpNavigate) window.mpNavigate('/');
            else window.location.href = '/';
            return;
        }

        updateLoginRoleUI(currentExpectedRole);
        persistAuthRole(currentExpectedRole);
        bindRoleSwitch();
    }

    function clearErrors() {
        var emailInput = document.getElementById('email');
        var passwordInput = document.getElementById('password');
        if (emailInput) emailInput.classList.remove('error');
        if (passwordInput) passwordInput.classList.remove('error');
        hideRoleAlert();
    }

    initRoleSwitch();

    // Easter egg dev: 5 cliques no canto superior direito (só com role=professor na URL)
    (function initTopRightLoginEasterEgg() {
        if (currentExpectedRole !== 'professor') return;

        var REQUIRED_CLICKS = 5;
        var CORNER_SIZE_PX = 70;
        var WINDOW_MS = 2500;
        var clicks = 0;
        var firstClickAt = 0;

        function isTopRightCornerClick(ev) {
            var x = ev.clientX;
            var y = ev.clientY;
            var w = window.innerWidth || document.documentElement.clientWidth || 0;
            return x >= (w - CORNER_SIZE_PX) && y <= CORNER_SIZE_PX;
        }

        function reset() {
            clicks = 0;
            firstClickAt = 0;
        }

        document.addEventListener('click', function (ev) {
            if (!isTopRightCornerClick(ev)) return;

            var now = Date.now();
            if (!firstClickAt || (now - firstClickAt) > WINDOW_MS) {
                clicks = 0;
                firstClickAt = now;
            }

            clicks += 1;
            if (clicks < REQUIRED_CLICKS) return;

            reset();

            var emailEl = document.getElementById('email');
            var passEl = document.getElementById('password');
            if (!loginForm || !emailEl || !passEl) return;

            clearErrors();
            emailEl.value = 'usuarioprof@teste.com';
            passEl.value = '123456';

            if (typeof loginForm.requestSubmit === 'function') {
                loginForm.requestSubmit();
            } else {
                loginForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            }
        }, { passive: true });
    })();

    var togglePasswordBtn = document.querySelector('#loginForm .eye-icon');
    var passwordInput = document.getElementById('password');

    if (togglePasswordBtn && passwordInput) {
        togglePasswordBtn.addEventListener('click', function () {
            var type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
            passwordInput.setAttribute('type', type);
        });
    }

    var emailInput = document.getElementById('email');
    if (emailInput) {
        emailInput.addEventListener('input', clearErrors);
    }
    if (passwordInput) {
        passwordInput.addEventListener('input', clearErrors);
    }

    if (loginForm) {
        loginForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            clearErrors();

            if (!currentExpectedRole) {
                showRoleAlert('Selecione Tutor ou Professor na página inicial antes de entrar.');
                return;
            }

            var email = document.getElementById('email').value.trim();
            var password = document.getElementById('password').value;
            var submitButton = loginForm.querySelector('button[type="submit"]');
            var originalButtonText = submitButton.innerHTML;

            var hasError = false;
            if (!email) {
                document.getElementById('email').classList.add('error');
                hasError = true;
            }
            if (!password) {
                document.getElementById('password').classList.add('error');
                hasError = true;
            }
            if (hasError) return;

            submitButton.disabled = true;
            submitButton.innerHTML = '<span>A entrar…</span>';

            try {
                var csrfToken = (loginForm && loginForm.dataset.csrf) ? loginForm.dataset.csrf : '';
                var response = await fetch('/login', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        email: email,
                        senha: password,
                        expected_role: currentExpectedRole,
                        _csrf: csrfToken
                    })
                });

                var data = await response.json();

                if (data.success) {
                    var token = (data.data && data.data.token) ? data.data.token : null;
                    if (token) {
                        localStorage.setItem('mini_passageiros_api_key', token);
                        localStorage.setItem('token', token);
                    }

                    var redirectUrl = (data.data && data.data.redirect_url) ? data.data.redirect_url : '/dash/home';
                    try {
                        var raw = sessionStorage.getItem('mp_post_login_return');
                        if (raw && redirectUrl === '/dash/home') {
                            var saved = JSON.parse(raw);
                            var ttlMs = 5 * 60 * 1000;
                            if (saved && typeof saved.url === 'string'
                                && typeof saved.ts === 'number'
                                && (Date.now() - saved.ts) < ttlMs
                                && saved.url.charAt(0) === '/'
                                && saved.url.charAt(1) !== '/'
                                && saved.url.indexOf('://') === -1) {
                                redirectUrl = saved.url;
                            }
                        }
                    } catch (err) {}
                    try { sessionStorage.removeItem('mp_post_login_return'); } catch (err) {}

                    if (window.mpNavigate) {
                        window.mpNavigate(redirectUrl);
                    } else {
                        window.location.replace(redirectUrl);
                    }
                    return;
                }

                handleLoginFailure(data, email, submitButton, originalButtonText);
            } catch (error) {
                console.error('Erro ao fazer login:', error);
                handleLoginFailure(
                    { message: 'Não foi possível entrar. Tenta novamente.' },
                    email,
                    submitButton,
                    originalButtonText
                );
            }
        });
    }

    if (createAccountBtn) {
        createAccountBtn.addEventListener('click', function () {
            if (currentExpectedRole) persistAuthRole(currentExpectedRole);
            var url = '/cadastro';
            if (window.mpNavigate) window.mpNavigate(url);
            else window.location.href = url;
        });
    }
});
