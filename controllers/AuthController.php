<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use MiniPassageiros\Api\Helpers\CsrfHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class AuthController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function index(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $html = $this->twig->render('auth/index.html.twig');
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function login(Request $request, Response $response): Response
    {
        // Verifica se o usuário já está autenticado
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (isset($_SESSION['token']) && isset($_SESSION['user'])) {
            $tipo = strtolower((string) ($_SESSION['user']['tipo_usuario'] ?? ''));
            $destino = ($tipo === 'tutor') ? '/perfis' : '/dash/home';

            return $response
                ->withStatus(302)
                ->withHeader('Location', $destino);
        }
        
        $query = $request->getQueryParams();
        $expectedRole = $this->normalizeExpectedLoginRole($query['role'] ?? null);
        $cadastroTutorOk = isset($query['cadastro_tutor_ok']) && $query['cadastro_tutor_ok'] === '1';

        if ($cadastroTutorOk && $expectedRole === null) {
            $expectedRole = 'tutor';
        }

        if ($expectedRole === null) {
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/');
        }

        $_SESSION['login_expected_role'] = $expectedRole;

        $html = $this->twig->render('auth/login.html.twig', [
            'expected_role' => $expectedRole,
            'cadastro_tutor_ok' => $cadastroTutorOk,
            'csrf_token' => CsrfHelper::getToken(),
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function cadastro(Request $request, Response $response): Response
    {
        // Verifica se o usuário já está autenticado
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (isset($_SESSION['token']) && isset($_SESSION['user'])) {
            $tipo = strtolower((string) ($_SESSION['user']['tipo_usuario'] ?? ''));
            $destino = ($tipo === 'tutor') ? '/perfis' : '/dash/home';

            return $response
                ->withStatus(302)
                ->withHeader('Location', $destino);
        }
        
        $html = $this->twig->render('auth/cadastro.html.twig');
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function recuperarPalavraPasse(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (isset($_SESSION['token']) && isset($_SESSION['user'])) {
            $tipo = strtolower((string) ($_SESSION['user']['tipo_usuario'] ?? ''));
            $destino = ($tipo === 'tutor') ? '/perfis' : '/dash/home';

            return $response->withStatus(302)->withHeader('Location', $destino);
        }

        $query = $request->getQueryParams();
        $role = $this->normalizeExpectedLoginRole($query['role'] ?? null);
        if ($role === null && isset($_SESSION['login_expected_role'])) {
            $role = $this->normalizeExpectedLoginRole($_SESSION['login_expected_role']);
        }
        if ($role === null) {
            $role = 'tutor';
        }

        $html = $this->twig->render('auth/recuperar-palavra-passe.html.twig', [
            'login_url' => '/login?role=' . rawurlencode($role),
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function processRecuperarPalavraPasse(Request $request, Response $response): Response
    {
        try {
            $data = $this->getRequestJsonData($request);

            $email = trim((string) ($data['email'] ?? ''));
            if ($email === '') {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Indica o teu e-mail.',
                ], 400);
            }

            $apiResult = $this->proxyApiJsonPost($request, '/api/v1/auth/forgot-password', [
                'email' => $email,
            ]);

            return $this->jsonResponse($response, $apiResult['body'], $apiResult['status']);
        } catch (\Exception $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Não foi possível processar o pedido. Tenta novamente.',
            ], 500);
        }
    }

    public function redefinirPalavraPasse(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (isset($_SESSION['token']) && isset($_SESSION['user'])) {
            $tipo = strtolower((string) ($_SESSION['user']['tipo_usuario'] ?? ''));
            $destino = ($tipo === 'tutor') ? '/perfis' : '/dash/home';

            return $response->withStatus(302)->withHeader('Location', $destino);
        }

        $query = $request->getQueryParams();
        $token = trim((string) ($query['token'] ?? ''));

        $tokenValid = false;
        if ($token !== '') {
            try {
                $apiResult = $this->proxyApiJsonGet($request, '/api/v1/auth/reset-password/validate', [
                    'token' => $token,
                ]);
                $tokenValid = !empty($apiResult['body']['valid']);
            } catch (\Throwable $e) {
                $tokenValid = false;
            }
        }

        $html = $this->twig->render('auth/redefinir-palavra-passe.html.twig', [
            'token' => $tokenValid ? $token : '',
            'token_missing' => $token === '',
            'token_invalid' => $token !== '' && !$tokenValid,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function processRedefinirPalavraPasse(Request $request, Response $response): Response
    {
        try {
            $data = $this->getRequestJsonData($request);

            $token = trim((string) ($data['token'] ?? ''));
            $senha = (string) ($data['senha'] ?? '');
            $confirmar = (string) ($data['confirmar_senha'] ?? '');

            if ($token === '' || $senha === '' || $confirmar === '') {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Preenche todos os campos.',
                ], 400);
            }

            $apiResult = $this->proxyApiJsonPost($request, '/api/v1/auth/reset-password', [
                'token' => $token,
                'senha' => $senha,
                'confirmar_senha' => $confirmar,
            ]);

            $body = $apiResult['body'];
            if (!empty($body['success'])) {
                $body['redirect_url'] = '/';
            }

            return $this->jsonResponse($response, $body, $apiResult['status']);
        } catch (\Exception $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Não foi possível atualizar a palavra-passe. Tenta novamente.',
            ], 500);
        }
    }

    public function processLogin(Request $request, Response $response): Response
    {
        try {
            // Inicia a sessão se ainda não estiver iniciada
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }

            // Obtém os dados do corpo da requisição
            $data = $request->getParsedBody();

            if (!CsrfHelper::validate(is_array($data) ? ($data['_csrf'] ?? null) : null)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Pedido inválido. Recarregue a página e tente novamente.',
                ], 403);
            }
            
            if (empty($data['email']) || empty($data['senha'])) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Email e senha são obrigatórios'
                ], 400);
            }

            $expectedRole = $this->normalizeExpectedLoginRole($data['expected_role'] ?? null);
            if ($expectedRole === null) {
                $expectedRole = $this->normalizeExpectedLoginRole($_SESSION['login_expected_role'] ?? null);
            }

            if ($expectedRole === null) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'code' => 'role_required',
                    'message' => 'Selecione Tutor ou Professor antes de entrar.',
                ], 400);
            }

            // Prepara os dados para a API externa
            $postData = json_encode([
                'email' => $data['email'],
                'senha' => $data['senha']
            ]);

            // Faz a requisição para a API da própria aplicação (mesmo domínio)
            $curl = curl_init();

            $uri = $request->getUri();
            $baseUrl = $uri->getScheme() . '://' . $uri->getHost();
            $port = $uri->getPort();
            if ($port !== null && $port !== 80 && $port !== 443) {
                $baseUrl .= ':' . $port;
            }

            curl_setopt_array($curl, array(
                CURLOPT_URL => $baseUrl . '/api/v1/auth/login',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_ENCODING => '',
                CURLOPT_MAXREDIRS => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => $postData,
                CURLOPT_HTTPHEADER => array(
                    'Content-Type: application/json'
                ),
            ));

            $apiResponse = curl_exec($curl);
            $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            
            curl_close($curl);

            // Verifica se houve erro na requisição cURL
            if ($curlError) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Erro ao conectar com o servidor: ' . $curlError
                ], 500);
            }

            // Decodifica a resposta da API
            $apiData = json_decode($apiResponse, true);

            // Verifica se a API retornou sucesso
            if ($httpCode !== 200 || !isset($apiData['success']) || !$apiData['success']) {
                $message = $apiData['message'] ?? 'Erro ao fazer login';
                $payload = [
                    'success' => false,
                    'message' => $message,
                ];

                if (!empty($apiData['code']) && is_string($apiData['code'])) {
                    $payload['code'] = $apiData['code'];
                }
                if (!empty($apiData['data']) && is_array($apiData['data'])) {
                    $payload['data'] = $apiData['data'];
                }

                $statusCode = $httpCode !== 200 ? $httpCode : 401;
                if (($payload['code'] ?? '') === 'role_mismatch') {
                    $statusCode = 409;
                }

                return $this->jsonResponse($response, $payload, $statusCode);
            }

            $userPayload = $apiData['data']['user'] ?? [];
            $tipoUsuario = strtolower((string) ($userPayload['tipo_usuario'] ?? ''));

            $mismatch = $this->getLoginRoleMismatch($expectedRole, $tipoUsuario);
            if ($mismatch !== null) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'code' => 'role_mismatch',
                    'message' => $mismatch['message'],
                    'data' => $mismatch['data'],
                ], 409);
            }

            unset($_SESSION['login_expected_role']);

            // Armazena o token e dados do usuário na sessão
            if (isset($apiData['data']['token'])) {
                $_SESSION['token'] = $apiData['data']['token'];
            }
            
            if (isset($apiData['data']['user'])) {
                $_SESSION['user'] = $apiData['data']['user'];
            }

            $_SESSION['login_at'] = time();

            // Decisão de redirecionamento:
            //  - tutor → /perfis (escolher qual criança vai "embarcar")
            //  - outros → URL salva (sessão expirada anteriormente) ou /dash/home
            if ($tipoUsuario === 'tutor') {
                $redirectUrl = '/perfis';
                // Limpa eventual redirect anterior — o tutor passa sempre por /perfis
                if (!empty($_SESSION['redirect_after_login'])) {
                    unset($_SESSION['redirect_after_login']);
                }
            } elseif (isset($_SESSION['redirect_after_login']) && !empty($_SESSION['redirect_after_login'])) {
                $redirectUrl = $_SESSION['redirect_after_login'];
                unset($_SESSION['redirect_after_login']);
            } else {
                $redirectUrl = '/dash/home';
            }

            // Retorna sucesso (incluir token para o frontend guardar no localStorage e usar nas chamadas à API)
            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Login realizado com sucesso!',
                'data' => [
                    'user' => $apiData['data']['user'] ?? null,
                    'token' => $apiData['data']['token'] ?? null,
                    'redirect_url' => $redirectUrl
                ]
            ], 200);

        } catch (\Exception $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Erro interno: ' . $e->getMessage()
            ], 500);
        }
    }

    public function logout(Request $request, Response $response): Response
    {
        // Inicia a sessão se ainda não estiver iniciada
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $returnAfterLogin = $this->sanitizeLogoutReturnUrl(
            $request->getQueryParams()['return'] ?? null
        );

        // Destrói a sessão (inclui tutor_token e backup de perfil-criança)
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        session_destroy();

        // Nova sessão: repõe destino pós-login (ex.: vindo de 401 no fetch + ?return=/dash/...)
        if ($returnAfterLogin !== null) {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $_SESSION['redirect_after_login'] = $returnAfterLogin;
        }

        // Renderiza página que limpa localStorage (token) e redireciona para a landing.
        // Isto evita que, após novo login, as chamadas à API usem o token antigo/expirado.
        $html = $this->twig->render('auth/logout.html.twig');
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Aceita apenas caminhos relativos seguros (mesma origem, sem open redirect).
     *
     * Política:
     *  - tem de ser um path relativo a começar por "/" e não "//" (evita "//evil.com/...");
     *  - sem ".." nem esquema "://" nem caracteres de controlo (\0, CR, LF);
     *  - blacklist de rotas que não fazem sentido como destino pós-login
     *    (próprio /login e /logout para evitar ciclos, e /api/* que não é navegável).
     */
    private function sanitizeLogoutReturnUrl(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        $path = rawurldecode($raw);
        if (str_contains($path, "\0") || str_contains($path, "\r") || str_contains($path, "\n")) {
            return null;
        }
        if (str_contains($path, '..') || str_contains($path, '://')) {
            return null;
        }
        if (! str_starts_with($path, '/')) {
            return null;
        }
        if (str_starts_with($path, '//')) {
            return null;
        }

        // Apenas a parte do path (sem query) para a blacklist
        $pathOnly = strtok($path, '?');
        if ($pathOnly === false) {
            $pathOnly = $path;
        }

        if ($pathOnly === '/login' || str_starts_with($pathOnly, '/login/')) {
            return null;
        }
        if ($pathOnly === '/logout' || str_starts_with($pathOnly, '/logout/')) {
            return null;
        }
        if ($pathOnly === '/api' || str_starts_with($pathOnly, '/api/')) {
            return null;
        }

        return $path;
    }

    /** @return 'tutor'|'professor'|null */
    private function normalizeExpectedLoginRole(mixed $raw): ?string
    {
        $role = strtolower(trim((string) $raw));
        if ($role === 'tutor' || $role === 'professor') {
            return $role;
        }

        return null;
    }

    private function loginRoleLabel(string $role): string
    {
        return match ($role) {
            'tutor' => 'Tutor',
            'professor' => 'Professor',
            'aluno' => 'Estudante',
            default => ucfirst($role),
        };
    }

    /**
     * @return array{message: string, data: array<string, string>}|null
     */
    private function getLoginRoleMismatch(string $expectedRole, string $actualTipo): ?array
    {
        if ($actualTipo === '') {
            return [
                'message' => 'Não foi possível identificar o tipo desta conta.',
                'data' => [
                    'actual_role' => '',
                    'expected_role' => $expectedRole,
                ],
            ];
        }

        if ($expectedRole === $actualTipo) {
            return null;
        }

        $expectedLabel = $this->loginRoleLabel($expectedRole);
        $actualLabel = $this->loginRoleLabel($actualTipo);

        if ($actualTipo === 'aluno') {
            return [
                'message' => 'Esta conta é de Estudante. Estudantes entram pelo perfil escolhido pelo tutor.',
                'data' => [
                    'actual_role' => 'aluno',
                    'expected_role' => $expectedRole,
                ],
            ];
        }

        return [
            'message' => 'Esta conta é de ' . $actualLabel . ', mas estás a entrar como ' . $expectedLabel . '. Muda em cima para ' . $actualLabel . ', ou usa o e-mail de uma conta de ' . $expectedLabel . '.',
            'data' => [
                'actual_role' => $actualTipo,
                'expected_role' => $expectedRole,
            ],
        ];
    }

    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($statusCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function getRequestJsonData(Request $request): array
    {
        $data = $request->getParsedBody();
        if (is_array($data) && $data !== []) {
            return $data;
        }

        $raw = (string) $request->getBody();
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    private function proxyApiJsonPost(Request $request, string $apiPath, array $payload): array
    {
        $uri = $request->getUri();
        $baseUrl = $uri->getScheme() . '://' . $uri->getHost();
        $port = $uri->getPort();
        if ($port !== null && $port !== 80 && $port !== 443) {
            $baseUrl .= ':' . $port;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $baseUrl . $apiPath,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);

        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError) {
            throw new \RuntimeException('Erro ao conectar com o servidor: ' . $curlError);
        }

        $body = json_decode((string) $apiResponse, true);
        if (!is_array($body)) {
            $body = ['success' => false, 'message' => 'Resposta inválida do servidor.'];
            $httpCode = 500;
        }

        return ['status' => $httpCode > 0 ? $httpCode : 500, 'body' => $body];
    }

    /**
     * @param array<string, scalar|null> $query
     * @return array{status: int, body: array<string, mixed>}
     */
    private function proxyApiJsonGet(Request $request, string $apiPath, array $query = []): array
    {
        $uri = $request->getUri();
        $baseUrl = $uri->getScheme() . '://' . $uri->getHost();
        $port = $uri->getPort();
        if ($port !== null && $port !== 80 && $port !== 443) {
            $baseUrl .= ':' . $port;
        }

        $url = $baseUrl . $apiPath;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPGET => true,
        ]);

        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError) {
            throw new \RuntimeException('Erro ao conectar com o servidor: ' . $curlError);
        }

        $body = json_decode((string) $apiResponse, true);
        if (!is_array($body)) {
            $body = ['valid' => false];
            $httpCode = 500;
        }

        return ['status' => $httpCode > 0 ? $httpCode : 500, 'body' => $body];
    }
}

