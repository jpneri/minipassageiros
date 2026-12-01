<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use MiniPassageiros\Api\Helpers\CsrfHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

/**
 * Renderiza a tela "Quem vai embarcar hoje?" (seleção de perfil-criança) e
 * coordena a activação de um perfil — ponte entre o JS da página e a API
 * (`POST /api/v1/perfis-crianca/{id}/ativar`).
 *
 * Modelo "Tutor + perfis-criança" — Fase 2:
 *
 *  - `ativar()` faz cURL ao endpoint API com o token do tutor; recebe um novo
 *    JWT *do aluno-real* (linha em `usuarios` com `tipo_usuario='aluno'` e
 *    `tutor_id` apontando ao tutor). Depois faz **backup** do token original
 *    em `$_SESSION['tutor_token']` e refaz um pedido a `/api/v1/auth/me`
 *    com o NOVO token para popular `$_SESSION['user']` com os dados reais
 *    do aluno. A partir daqui, todos os controllers/Twig vêem um aluno
 *    "normal" — não precisam de saber que ele é gerido por um tutor.
 *
 *  - `index()` restaura o tutor **apenas** com `?restaurar=1` (ex.: "Sair do
 *    perfil" na sidebar). O botão Voltar do browser não deve disparar restore.
 *
 * Diferença vs Fase 1: já não construímos manualmente o "user efectivo" —
 * basta confiar no que o API devolve em `/auth/me`. Isto elimina a duplicação
 * de regras de mapeamento de campos entre o PHP e a API.
 */
class PerfisCriancaController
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

        $params = $request->getQueryParams();
        $deveRestaurarTutor = isset($params['restaurar']) && $params['restaurar'] === '1';

        if ($deveRestaurarTutor) {
            $resultado = $this->restaurarTutorSeNecessario($request);

            if ($resultado === 'restored' || $resultado === 'already_tutor') {
                return $response
                    ->withStatus(302)
                    ->withHeader('Location', '/perfis');
            }

            return $response
                ->withStatus(302)
                ->withHeader('Location', '/logout');
        }

        // Sem sessão: vai para login
        if (empty($_SESSION['token']) || empty($_SESSION['user'])) {
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/');
        }

        $user = $_SESSION['user'];
        $tipo = strtolower((string) ($user['tipo_usuario'] ?? ''));

        // Apenas tutor (e admin para suporte) acessam esta página.
        // Professor/aluno legado vão direto para /dash/home.
        if ($tipo !== 'tutor' && $tipo !== 'admin') {
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/dash/home');
        }

        $params = $request->getQueryParams();
        $abrirModalCriar = !empty($params['abrir_modal']) && $params['abrir_modal'] === 'criar';

        $html = $this->twig->render('auth/perfis.html.twig', [
            'user' => $user,
            'token' => $_SESSION['token'] ?? '',
            'abrir_modal_criar' => $abrirModalCriar,
            'csrf_token' => CsrfHelper::getToken(),
        ]);

        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * POST /perfis/ativar/{id} — chamado pelo JS de /perfis ao clicar num cartão.
     *
     * 1. Valida que o utilizador autenticado é tutor.
     * 2. Faz cURL ao endpoint API `POST /api/v1/perfis-crianca/{id}/ativar`
     *    (usando o Bearer do tutor) — a API valida a posse do perfil e re-emite
     *    o JWT do **aluno-real** (com `gerido_por_tutor_id` = tutor actual).
     * 3. Faz backup do token do tutor em `$_SESSION['tutor_token']`.
     * 4. Re-fetch `/api/v1/auth/me` com o NOVO token para obter `$_SESSION['user']`
     *    no formato canónico (com `_tutor` + `_perfil` anexados pela API).
     * 5. Substitui `$_SESSION['token']` pelo novo JWT.
     * 6. Devolve JSON `{ token, perfil, preferencias }` para o front continuar
     *    o fluxo (guardar token em localStorage, aplicar tema, redirect).
     */
    public function ativar(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $perfilId = isset($args['id']) ? (int) $args['id'] : 0;
        if ($perfilId <= 0) {
            return $this->jsonError($response, 'ID de perfil inválido', 400);
        }

        $body = $request->getParsedBody();
        if (!CsrfHelper::validate(is_array($body) ? ($body['_csrf'] ?? null) : null)) {
            return $this->jsonError($response, 'Pedido inválido. Recarregue a página e tente novamente.', 403);
        }

        if (empty($_SESSION['token']) || empty($_SESSION['user'])) {
            return $this->jsonError($response, 'Sessão expirada', 401);
        }

        $userSessao = $_SESSION['user'];
        $tipoSessao = strtolower((string) ($userSessao['tipo_usuario'] ?? ''));
        if ($tipoSessao !== 'tutor' && $tipoSessao !== 'admin') {
            return $this->jsonError($response, 'Apenas tutores podem ativar perfis-criança', 403);
        }

        // Para o caso (raro) de já estarmos em modo perfil-criança e o tutor
        // querer trocar para outro filho sem voltar primeiro a /perfis: usar
        // o tutor_token ORIGINAL, não o token efémero do aluno-perfil corrente.
        $tutorToken = isset($_SESSION['tutor_token']) && is_string($_SESSION['tutor_token']) && $_SESSION['tutor_token'] !== ''
            ? $_SESSION['tutor_token']
            : (string) $_SESSION['token'];

        $apiBase = $this->resolverApiBaseUrl($request);

        // Passo 1: pedir o novo token (do aluno-real) à API.
        $apiUrl = rtrim($apiBase, '/') . '/api/v1/perfis-crianca/' . $perfilId . '/ativar';
        $apiResponse = $this->curlPost($apiUrl, $tutorToken);
        if ($apiResponse['error'] !== null) {
            return $this->jsonError($response, $apiResponse['error'], $apiResponse['httpCode'] ?: 502);
        }
        $data = $apiResponse['body'];
        if (!is_array($data) || empty($data['success'])) {
            $msg = is_array($data) && isset($data['message']) ? (string) $data['message'] : 'Falha ao ativar perfil';
            return $this->jsonError($response, $msg, $apiResponse['httpCode'] ?: 400);
        }

        $payload = is_array($data['data'] ?? null) ? $data['data'] : [];
        $newToken = (string) ($payload['token'] ?? '');
        $perfil = is_array($payload['perfil'] ?? null) ? $payload['perfil'] : [];
        $preferencias = is_array($payload['preferencias'] ?? null) ? $payload['preferencias'] : null;

        if ($newToken === '' || $perfil === []) {
            return $this->jsonError($response, 'Resposta inválida ao ativar perfil', 502);
        }

        // Passo 2: re-fetch /auth/me com o novo token para obter o aluno-real
        // no formato canónico (com `_tutor` e `_perfil` anexados pela API).
        // Mais robusto do que construir o $_SESSION['user'] manualmente: se a
        // forma do user do API mudar amanhã, a sessão acompanha sem mudanças
        // aqui.
        $meResp = $this->curlGet(rtrim($apiBase, '/') . '/api/v1/auth/me', $newToken);
        if ($meResp['error'] !== null || !is_array($meResp['body']) || empty($meResp['body']['success'])) {
            $msg = is_array($meResp['body']) && isset($meResp['body']['message'])
                ? (string) $meResp['body']['message']
                : 'Falha ao carregar dados do aluno após activação';
            return $this->jsonError($response, $msg, $meResp['httpCode'] ?: 502);
        }
        $userAluno = $meResp['body']['data']['user'] ?? null;
        if (!is_array($userAluno)) {
            return $this->jsonError($response, 'Resposta inesperada de /auth/me', 502);
        }

        // Passo 3: backup do token do tutor (só na primeira activação — em
        // trocas perfil→perfil mantém-se o backup original).
        if (!isset($_SESSION['tutor_token']) || !is_string($_SESSION['tutor_token']) || $_SESSION['tutor_token'] === '') {
            $_SESSION['tutor_token'] = $tutorToken;
        }

        // Passo 4: substitui sessão pelo aluno-real.
        $_SESSION['user'] = $userAluno;
        $_SESSION['token'] = $newToken;

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => [
                'token' => $newToken,
                'perfil' => $perfil,
                'preferencias' => $preferencias,
            ],
        ], JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /**
     * GET /perfis/abrir/{id}?destino=/dash/atividades/123
     *
     * "Link mágico" usado nos emails enviados ao tutor: clica no botão "Abrir
     * notificação" do email e cai aqui, com o ID do filho a quem o evento se
     * refere. Internamente:
     *   1. Garante que está autenticado como tutor — senão `/login?next=...`
     *      para o utilizador conseguir entrar e voltar para o link mágico.
     *   2. Chama `ativar()` (reutilizando o fluxo Fase 2) — mas em modo
     *      "redirect" em vez de JSON.
     *   3. Redirecciona para `?destino=` (sanitizado para caminhos internos
     *      apenas — nunca aceita URLs absolutas, evita open redirect).
     *
     * Se o tutor já está dentro de um perfil-criança diferente, "muda de
     * perfil" no caminho graças ao `tutor_token` guardado em sessão.
     */
    public function abrir(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $perfilId = isset($args['id']) ? (int) $args['id'] : 0;
        // 'id' aqui é o `usuarios.id` do aluno-criança (não o `perfis_crianca.id`
        // do registo legado) — vamos ler a coluna `perfis_crianca.usuario_id`
        // para descobrir qual perfil-criança activar.

        $params = $request->getQueryParams();
        $destino = $this->sanitizarDestino((string) ($params['destino'] ?? '/dash/notificacoes'));

        // 1. Auth: se não há sessão, manda para login com next=URL inteira
        if (empty($_SESSION['token']) || empty($_SESSION['user'])) {
            $next = $request->getUri()->getPath()
                . (($request->getUri()->getQuery() !== '') ? '?' . $request->getUri()->getQuery() : '');
            $_SESSION['redirect_after_login'] = $next;
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/login?role=tutor');
        }

        // Se está em perfil-criança, restaura o tutor antes de processar.
        $this->restaurarTutorSeNecessario($request);

        // Re-validar após restaurarTutorSeNecessario (que pode limpar sessão).
        if (empty($_SESSION['token']) || empty($_SESSION['user'])) {
            return $response->withStatus(302)->withHeader('Location', '/');
        }

        $userSessao = $_SESSION['user'];
        $tipoSessao = strtolower((string) ($userSessao['tipo_usuario'] ?? ''));
        if ($tipoSessao !== 'tutor' && $tipoSessao !== 'admin') {
            // Não-tutor: nada a abrir, vai para o dashboard normal.
            return $response->withStatus(302)->withHeader('Location', $destino);
        }

        if ($perfilId <= 0) {
            return $response->withStatus(302)->withHeader('Location', '/perfis');
        }

        // 2. Resolver o `perfis_crianca.id` a partir do `usuarios.id` (que é
        // o que o email usa, porque é estável e único).
        $apiBase = $this->resolverApiBaseUrl($request);
        $tutorToken = (string) $_SESSION['token'];

        $listaResp = $this->curlGet(rtrim($apiBase, '/') . '/api/v1/perfis-crianca', $tutorToken);
        if ($listaResp['error'] !== null || !is_array($listaResp['body']) || empty($listaResp['body']['success'])) {
            // Falha → manda para /perfis com mensagem genérica.
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=link_falhou');
        }
        $perfis = (array) ($listaResp['body']['data']['perfis'] ?? []);
        $perfilCriancaId = 0;
        foreach ($perfis as $p) {
            if ((int) ($p['usuario_id'] ?? 0) === $perfilId) {
                $perfilCriancaId = (int) ($p['id'] ?? 0);
                break;
            }
        }
        if ($perfilCriancaId <= 0) {
            // Pode acontecer se o tutor apagou o filho entretanto.
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=perfil_inexistente');
        }

        // 3. Activar o perfil reutilizando a mesma lógica de `ativar()`.
        $ativarUrl = rtrim($apiBase, '/') . '/api/v1/perfis-crianca/' . $perfilCriancaId . '/ativar';
        $apiResp = $this->curlPost($ativarUrl, $tutorToken);
        if ($apiResp['error'] !== null || !is_array($apiResp['body']) || empty($apiResp['body']['success'])) {
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=link_falhou');
        }
        $payload = (array) ($apiResp['body']['data'] ?? []);
        $newToken = (string) ($payload['token'] ?? '');
        if ($newToken === '') {
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=link_falhou');
        }

        // Re-fetch /auth/me para preencher $_SESSION['user'] correctamente.
        $meResp = $this->curlGet(rtrim($apiBase, '/') . '/api/v1/auth/me', $newToken);
        if ($meResp['error'] !== null || !is_array($meResp['body']) || empty($meResp['body']['success'])) {
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=link_falhou');
        }
        $userAluno = $meResp['body']['data']['user'] ?? null;
        if (!is_array($userAluno)) {
            return $response->withStatus(302)->withHeader('Location', '/perfis?erro=link_falhou');
        }

        // Backup do tutor_token (idêntico a `ativar()`).
        if (!isset($_SESSION['tutor_token']) || !is_string($_SESSION['tutor_token']) || $_SESSION['tutor_token'] === '') {
            $_SESSION['tutor_token'] = $tutorToken;
        }
        $_SESSION['user'] = $userAluno;
        $_SESSION['token'] = $newToken;

        // 4. Redirecionar para o destino final. O JS do dashboard vai precisar
        // do token no localStorage — esta página intermediária faz isso e
        // depois reencaminha. Em vez de uma página intermediária real,
        // usamos um pequeno HTML que escreve o token e segue.
        $html = $this->renderRedirectComToken($newToken, $destino);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Aceita apenas caminhos internos que comecem com '/' e não tenham um
     * segundo '/' que indicie protocolo (`//evil.com/...`). Devolve um
     * default seguro caso contrário. Impede open redirect.
     */
    private function sanitizarDestino(string $destino): string
    {
        $destino = trim($destino);
        if ($destino === '' || $destino[0] !== '/' || (isset($destino[1]) && $destino[1] === '/')) {
            return '/dash/notificacoes';
        }
        // Bloqueia esquemas como javascript: ou data: (paranoia).
        if (preg_match('#^/+(javascript|data|vbscript):#i', $destino)) {
            return '/dash/notificacoes';
        }
        return $destino;
    }

    /**
     * Devolve HTML pequeno que: grava o JWT em localStorage e faz redirect
     * client-side. Sem isto, o JS do painel (que lê o token do localStorage)
     * continuaria a usar o token antigo do tutor após o redirect.
     */
    private function renderRedirectComToken(string $token, string $destino): string
    {
        $tokenJs = json_encode($token, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
        $destinoJs = json_encode($destino, JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
        $destinoMeta = htmlspecialchars($destino, ENT_QUOTES, 'UTF-8');
        return <<<HTML
<!doctype html>
<html lang="pt"><head>
<meta charset="utf-8">
<meta http-equiv="refresh" content="1;url={$destinoMeta}">
<title>A abrir…</title>
<style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;color:#475569;background:#f8fafc}</style>
</head><body>
<p>A abrir o perfil… <a href="{$destinoMeta}">se não fores reencaminhado em segundos, clica aqui</a>.</p>
<script>
(function(){
  try { localStorage.setItem('mini_passageiros_api_key', {$tokenJs}); } catch(e){}
  try { localStorage.setItem('token', {$tokenJs}); } catch(e){}
  window.location.replace({$destinoJs});
})();
</script>
</body></html>
HTML;
    }

    /**
     * Se a sessão tem backup do `tutor_token` (=estávamos como perfil-criança),
     * refaz `/auth/me` com esse token para reidratar `$_SESSION['user']` como
     * o tutor original. Limpa o backup no final.
     *
     * Fail-safe: se o re-fetch a `/auth/me` falhar (ex.: API down, token
     * expirado), descartamos a sessão por completo — o utilizador volta ao
     * login. É preferível a deixar a UI num estado inconsistente.
     *
     * @return 'restored'|'already_tutor'|'no_backup'|'failed'
     */
    private function restaurarTutorSeNecessario(Request $request): string
    {
        if (!isset($_SESSION['tutor_token']) || !is_string($_SESSION['tutor_token']) || $_SESSION['tutor_token'] === '') {
            $tipo = strtolower((string) ($_SESSION['user']['tipo_usuario'] ?? ''));
            if ($tipo === 'tutor' || $tipo === 'admin') {
                return 'already_tutor';
            }

            return 'no_backup';
        }
        $tutorToken = (string) $_SESSION['tutor_token'];

        $apiBase = $this->resolverApiBaseUrl($request);
        $meResp = $this->curlGet(rtrim($apiBase, '/') . '/api/v1/auth/me', $tutorToken);

        unset($_SESSION['tutor_token']);

        if ($meResp['error'] !== null || !is_array($meResp['body']) || empty($meResp['body']['success'])) {
            unset($_SESSION['user'], $_SESSION['token']);

            return 'failed';
        }
        $userTutor = $meResp['body']['data']['user'] ?? null;
        if (!is_array($userTutor)) {
            unset($_SESSION['user'], $_SESSION['token']);

            return 'failed';
        }

        $_SESSION['user'] = $userTutor;
        $_SESSION['token'] = $tutorToken;

        return 'restored';
    }

    /**
     * cURL POST com Bearer. Devolve `['body' => array|null, 'httpCode' => int, 'error' => string|null]`.
     */
    private function curlPost(string $url, string $bearer): array
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer ' . $bearer,
            ],
        ]);
        $raw = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $err = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            return ['body' => null, 'httpCode' => $httpCode, 'error' => 'Erro de rede: ' . $err];
        }
        $decoded = json_decode((string) $raw, true);
        return ['body' => is_array($decoded) ? $decoded : null, 'httpCode' => $httpCode, 'error' => null];
    }

    /**
     * cURL GET com Bearer. Devolve `['body' => array|null, 'httpCode' => int, 'error' => string|null]`.
     */
    private function curlGet(string $url, string $bearer): array
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $bearer,
            ],
        ]);
        $raw = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $err = curl_error($curl);
        curl_close($curl);

        if ($raw === false) {
            return ['body' => null, 'httpCode' => $httpCode, 'error' => 'Erro de rede: ' . $err];
        }
        $decoded = json_decode((string) $raw, true);
        return ['body' => is_array($decoded) ? $decoded : null, 'httpCode' => $httpCode, 'error' => null];
    }

    private function resolverApiBaseUrl(Request $request): string
    {
        $apiBase = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        if ($apiBase !== '') {
            return rtrim($apiBase, '/');
        }
        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http');
        $authority = $uri->getAuthority();
        if ($authority === '') {
            $authority = $_SERVER['HTTP_HOST'] ?? '';
        }
        return rtrim($scheme . '://' . $authority, '/');
    }

    private function jsonError(Response $response, string $message, int $status): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE));
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
    }
}
