<?php

declare(strict_types=1);

ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/storage/logs/php-errors.log');

use Doctrine\DBAL\ParameterType;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

use MiniPassageiros\Api\Helpers\NotificacaoHelper;

try {
    require_once __DIR__ . '/vendor/autoload.php';
    
    // Carrega configurações
    \MiniPassageiros\Api\Config\App::loadEnvironment();
    \MiniPassageiros\Api\Config\App::setTimezone();
    \MiniPassageiros\Api\Config\App::setErrorHandling();

    if (!defined('MP_APP_URL')) {
        define('MP_APP_URL', rtrim((string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')), '/'));
    }

} catch (Exception $e) {
    echo "<h2>ERRO AO INICIALIZAR:</h2>";
    echo "<pre>" . $e->getMessage() . "</pre>";
    exit(1);
}

// Cria a aplicação Slim
$app = AppFactory::create();

// Configura o Twig
// 1) api/templates (docs API), 2) ../templates (templates partilhados do portal, incluindo e-mails)
$loader = new FilesystemLoader([
    __DIR__ . '/templates',
    dirname(__DIR__) . '/templates',
]);
$twig = new Environment($loader, [
    'cache' => false, // Desabilita cache para desenvolvimento
    'debug' => true
]);

// Obter conexão com banco de dados
$db = \MiniPassageiros\Api\Config\Database::getConnection();

/** IDs de anexos_repositorio referenciados em src de imagens (URLs /crm/anexos/arquivo/{id}). */
if (!function_exists('mp_extract_anexo_repositorio_ids_from_html')) {
    function mp_extract_anexo_repositorio_ids_from_html(?string $html): array
    {
        if ($html === null || trim($html) === '') {
            return [];
        }
        $found = [];
        if (preg_match_all('#crm/anexos/arquivo/(\d+)#i', $html, $m)) {
            foreach ($m[1] as $id) {
                $i = (int) $id;
                if ($i > 0) {
                    $found[$i] = true;
                }
            }
        }

        return array_keys($found);
    }
}

/** Base pública da API (ex.: /api/v1). Usa só scheme+host+port de API_BASE_URL — ignora path (evita …/dash/…/api/v1). */
if (!function_exists('mp_api_public_base_v1')) {
    function mp_api_public_base_v1(): string
    {
        $raw = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        $raw = rtrim($raw, '/');
        if ($raw === '') {
            return MP_APP_URL . '/api/v1';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $raw)) {
            $raw = 'https://' . $raw;
        }
        $p = parse_url($raw);
        if (is_array($p) && !empty($p['host'])) {
            $scheme = isset($p['scheme']) && $p['scheme'] !== '' ? $p['scheme'] : 'https';
            $host = $p['host'];
            $port = isset($p['port']) ? ':' . (int) $p['port'] : '';

            return $scheme . '://' . $host . $port . '/api/v1';
        }
        if (preg_match('#/api/v1$#i', $raw)) {
            return $raw;
        }

        return $raw . '/api/v1';
    }
}

/** URL absoluta do anexo com assinatura HMAC (exp + sig) para uso em HTML/img. */
if (!function_exists('mp_crm_anexo_repositorio_public_url')) {
    function mp_crm_anexo_repositorio_public_url(int $repoId, ?int $ttlSeconds = null): string
    {
        return \MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper::buildUrl($repoId, $ttlSeconds);
    }
}

/**
 * Liga anexos do repositório (IDs/URLs + PDF principal) à atividade em `atividades_anexos`.
 * Remove anexos anteriores desta atividade e recria a lista (PUT com guião / rascunho).
 *
 * @param mixed $db Doctrine DBAL Connection
 */
if (!function_exists('mp_crm_sync_anexos_repositorio_to_atividade')) {
    function mp_crm_sync_anexos_repositorio_to_atividade($db, int $atividadeId, int $disciplinaIdPrimary, array $data): void
    {
        if ($atividadeId <= 0 || $disciplinaIdPrimary <= 0) {
            return;
        }

        try {
            $db->executeStatement('DELETE FROM atividades_anexos WHERE atividade_id = ?', [$atividadeId]);
        } catch (\Throwable $e) {
            return;
        }

        $anexosIdsInput = [];
        if (isset($data['anexos_ids']) && is_array($data['anexos_ids'])) {
            $anexosIdsInput = $data['anexos_ids'];
        } elseif (isset($data['anexos_ids']) && is_string($data['anexos_ids'])) {
            $decIdsAnx = json_decode((string) $data['anexos_ids'], true);
            if (is_array($decIdsAnx)) {
                $anexosIdsInput = $decIdsAnx;
            }
        }
        $anexosIdsInput = array_values(array_unique(array_filter(array_map('intval', $anexosIdsInput), function ($v) {
            return $v > 0;
        })));

        $anexoPrincipalRepoId = isset($data['anexo_principal_repo_id']) && is_numeric($data['anexo_principal_repo_id'])
            ? (int) $data['anexo_principal_repo_id']
            : 0;

        $anexosUrls = [];
        if (isset($data['anexos_urls']) && is_array($data['anexos_urls'])) {
            $anexosUrls = $data['anexos_urls'];
        } elseif (isset($data['anexos_urls']) && is_string($data['anexos_urls'])) {
            $decAnx = json_decode((string) $data['anexos_urls'], true);
            if (is_array($decAnx)) {
                $anexosUrls = $decAnx;
            }
        }
        $anexosUrls = array_values(array_unique(array_filter(array_map(function ($v) {
            return trim((string) $v);
        }, $anexosUrls), function ($v) {
            return $v !== '';
        })));

        $isImageAttachment = function (array $repo): bool {
            $mime = strtolower(trim((string) ($repo['tipo_arquivo'] ?? '')));
            if (str_starts_with($mime, 'image/')) {
                return true;
            }
            $path = strtolower(trim((string) ($repo['caminho_arquivo'] ?? '')));

            return (bool) preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/', $path);
        };
        $isPdfAttachment = function (array $repo): bool {
            $mime = strtolower(trim((string) ($repo['tipo_arquivo'] ?? '')));
            if ($mime === 'application/pdf') {
                return true;
            }
            $path = strtolower(trim((string) ($repo['caminho_arquivo'] ?? '')));

            return (bool) preg_match('/\.pdf$/', $path);
        };

        $repositoriosSelecionados = [];
        if (!empty($anexosIdsInput)) {
            foreach ($anexosIdsInput as $repoIdInput) {
                try {
                    $repo = $db->fetchAssociative(
                        "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, url_arquivo FROM anexos_repositorio WHERE id = ? AND status = 'ativo' LIMIT 1",
                        [$repoIdInput]
                    );
                    if ($repo) {
                        $repositoriosSelecionados[] = $repo;
                    }
                } catch (\Throwable $e) {
                }
            }
        } elseif (!empty($anexosUrls)) {
            foreach ($anexosUrls as $urlAnexo) {
                try {
                    $repo = $db->fetchAssociative(
                        "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, url_arquivo FROM anexos_repositorio WHERE url_arquivo = ? AND status = 'ativo' LIMIT 1",
                        [$urlAnexo]
                    );
                    if ($repo) {
                        $repositoriosSelecionados[] = $repo;
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        $repositoriosSelecionados = array_values($repositoriosSelecionados);
        $hasImageAttachment = false;
        $hasPrincipalPdf = false;
        foreach ($repositoriosSelecionados as $repo) {
            if ($isImageAttachment($repo)) {
                $hasImageAttachment = true;
            }
            $repoIdAtual = (int) ($repo['id'] ?? 0);
            if ($repoIdAtual > 0 && $repoIdAtual === $anexoPrincipalRepoId && $isPdfAttachment($repo)) {
                $hasPrincipalPdf = true;
            }
        }
        if ($hasImageAttachment && !$hasPrincipalPdf) {
            return;
        }

        $hasPdfPrincipalColumn = false;
        try {
            $hasPdfPrincipalColumn = (bool) $db->fetchOne(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_anexos' AND COLUMN_NAME = 'pdf_principal' LIMIT 1"
            );
        } catch (\Throwable $e) {
            $hasPdfPrincipalColumn = false;
        }

        $anexosAtividadeIds = [];
        if (!empty($repositoriosSelecionados)) {
            foreach (array_values($repositoriosSelecionados) as $ord => $repo) {
                try {
                    $nomeArquivo = trim((string) ($repo['nome_arquivo'] ?? ''));
                    if ($nomeArquivo === '') {
                        $nomeArquivo = 'anexo';
                    }
                    $caminhoArquivo = trim((string) ($repo['caminho_arquivo'] ?? ''));
                    if ($caminhoArquivo === '') {
                        continue;
                    }
                    $insertAnexoAtividade = [
                        'atividade_id' => $atividadeId,
                        'disciplina_id' => $disciplinaIdPrimary,
                        'nome_arquivo' => $nomeArquivo,
                        'caminho_arquivo' => $caminhoArquivo,
                        'tipo_arquivo' => $repo && isset($repo['tipo_arquivo']) ? ((string) $repo['tipo_arquivo'] !== '' ? (string) $repo['tipo_arquivo'] : null) : null,
                        'tamanho' => $repo && isset($repo['tamanho']) ? ((int) $repo['tamanho'] > 0 ? (int) $repo['tamanho'] : null) : null,
                        'ordem' => (int) $ord,
                    ];
                    if ($hasPdfPrincipalColumn) {
                        $repoIdAtual = (int) ($repo['id'] ?? 0);
                        $insertAnexoAtividade['pdf_principal'] = ($repoIdAtual > 0 && $repoIdAtual === $anexoPrincipalRepoId && $isPdfAttachment($repo)) ? 1 : 0;
                    }
                    $db->insert('atividades_anexos', $insertAnexoAtividade);
                    $anxAtvId = (int) $db->lastInsertId();
                    if ($anxAtvId > 0) {
                        $anexosAtividadeIds[] = $anxAtvId;
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        try {
            $hasAnexosColumn = (bool) $db->fetchOne(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'anexos' LIMIT 1"
            );
        } catch (\Throwable $e) {
            $hasAnexosColumn = false;
        }
        if ($hasAnexosColumn) {
            try {
                $db->update('atividades', [
                    'anexos' => !empty($anexosAtividadeIds)
                        ? json_encode(array_values(array_unique($anexosAtividadeIds)), JSON_UNESCAPED_UNICODE)
                        : null,
                ], ['id' => $atividadeId]);
            } catch (\Throwable $e) {
            }
        }
    }
}

/** Remove «Figura n –» manual do interior de <figcaption> (a numeração vem só do CSS counter). */
if (!function_exists('mp_figcaption_inner_strip_manual_figura_prefix')) {
    function mp_figcaption_inner_strip_manual_figura_prefix(string $inner): string
    {
        $s = $inner;
        for ($i = 0; $i < 6; $i++) {
            $prev = $s;
            $s = preg_replace('/^\s*Figura\s+\d+\s*\p{Pd}+\s*/iu', '', $s, 1);
            $s = preg_replace('/^(<p\b[^>]*>)\s*Figura\s+\d+\s*\p{Pd}+\s*/iu', '$1', $s, 1);
            $s = preg_replace('/^(<span\b[^>]*>)\s*Figura\s+\d+\s*\p{Pd}+\s*/iu', '$1', $s, 1);
            if (!is_string($s) || $s === $prev) {
                break;
            }
        }

        return is_string($s) ? $s : $inner;
    }
}

/** Texto só placeholder do TinyMCE («Caption») ou vazio → legenda sem descrição (só «Figura n» via CSS). */
if (!function_exists('mp_figcaption_inner_clear_placeholder')) {
    function mp_figcaption_inner_clear_placeholder(string $inner): string
    {
        $plain = strip_tags($inner);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = preg_replace("/\x{00a0}|\xc2\xa0/u", ' ', $plain);
        $plain = trim((string) $plain);
        if ($plain === '' || strcasecmp($plain, 'Caption') === 0) {
            return '';
        }

        return $inner;
    }
}

if (!function_exists('mp_strip_figcaption_manual_figura_prefix_from_html')) {
    function mp_strip_figcaption_manual_figura_prefix_from_html(?string $html): ?string
    {
        if ($html === null || $html === '') {
            return $html;
        }
        $out = preg_replace_callback('#(<figcaption\b[^>]*>)([\s\S]*?)(</figcaption>)#iu', static function (array $m): string {
            $clean = mp_figcaption_inner_strip_manual_figura_prefix($m[2]);

            return $m[1] . mp_figcaption_inner_clear_placeholder($clean) . $m[3];
        }, $html);

        return is_string($out) ? $out : $html;
    }
}

/** Miniatura / imagem de conteúdo: vazio → NULL (coluna realmente limpa; evita fallback a conteudo_json). */
if (!function_exists('mp_normalize_atividade_imagem_campo')) {
    function mp_normalize_atividade_imagem_campo($valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $t = trim(is_string($valor) ? $valor : (string) $valor);

        return $t === '' ? null : $t;
    }
}

/** Remove width/height em <img> — o tamanho na app vem só do CSS (#tab-conteudo). */
if (!function_exists('mp_normalize_conteudo_html_img_attrs')) {
    function mp_normalize_conteudo_html_img_attrs(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        // TinyMCE (iframe) grava caminhos relativos como ../api/v1/crm/anexos/arquivo/N — corrigir antes do parse por <img>.
        $work = preg_replace_callback('#(?:\.\./)+api/v1/crm/anexos/arquivo/(\d+)\b#iu', static function (array $m): string {
            return mp_crm_anexo_repositorio_public_url((int) $m[1]);
        }, $html);
        $work = preg_replace_callback('#\./api/v1/crm/anexos/arquivo/(\d+)\b#iu', static function (array $m): string {
            return mp_crm_anexo_repositorio_public_url((int) $m[1]);
        }, is_string($work) ? $work : $html);
        $out = preg_replace_callback('/<img\b[^>]*\/?>/iu', function (array $m): string {
            $t = $m[0];
            $t = preg_replace('/\s+width\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', '', $t);
            $t = preg_replace('/\s+height\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/iu', '', $t);
            if (preg_match('#\bsrc\s*=\s*("|\')([^"\']*)\1#iu', $t, $sm)) {
                $src = $sm[2];
                if (preg_match('#crm/anexos/arquivo/(\d+)#i', $src, $idm)) {
                    $rid = (int) $idm[1];
                    if ($rid > 0) {
                        $newUrl = mp_crm_anexo_repositorio_public_url($rid);
                        $q = $sm[1];
                        $t = preg_replace('#\bsrc\s*=\s*("|\')[^"\']*\1#iu', 'src=' . $q . $newUrl . $q, $t, 1);
                    }
                }
            }

            return $t;
        }, $work);

        $out = is_string($out) ? $out : $work;

        return mp_strip_figcaption_manual_figura_prefix_from_html($out);
    }
}

/** Sanitiza XSS, normaliza imagens e assina URLs de anexo antes de gravar. */
if (!function_exists('mp_prepare_conteudo_html_for_storage')) {
    function mp_prepare_conteudo_html_for_storage(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }
        $html = \MiniPassageiros\Api\Helpers\HtmlSanitizer::sanitize($html);

        return mp_normalize_conteudo_html_img_attrs($html);
    }
}

if (!function_exists('mp_crm_atividades_senha')) {
    function mp_crm_atividades_senha(): string
    {
        $cfg = \MiniPassageiros\Api\Config\App::getConfig();
        $fromCfg = trim((string) ($cfg['crm']['atividades_senha'] ?? ''));
        if ($fromCfg !== '') {
            return $fromCfg;
        }

        return trim((string) (getenv('CRM_ATIVIDADES_SENHA') ?: ($_ENV['CRM_ATIVIDADES_SENHA'] ?? '')));
    }
}

if (!function_exists('mp_assert_crm_professor_or_admin')) {
    /**
     * @return \Psr\Http\Message\ResponseInterface|null Resposta 403 ou null se autorizado
     */
    function mp_assert_crm_professor_or_admin($request): ?\Psr\Http\Message\ResponseInterface
    {
        $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
        if (in_array($userType, ['professor', 'admin'], true)) {
            return null;
        }
        $response = new \Slim\Psr7\Response(403);
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => true,
            'message' => 'Acesso negado: apenas professores ou administradores podem usar o CRM.',
            'code' => 403,
        ], JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', 'application/json');
    }
}

if (!function_exists('mp_anexo_request_allows_access')) {
    function mp_anexo_request_allows_access($request, int $anexoId): bool
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if ($authHeader !== '' && str_starts_with($authHeader, 'Bearer ')) {
            return true;
        }
        $params = $request->getQueryParams();
        $exp = (string) ($params['exp'] ?? '');
        $sig = (string) ($params['sig'] ?? '');

        return \MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper::verify($anexoId, $exp, $sig);
    }
}

if (!function_exists('mp_mark_anexos_repositorio_removidos')) {
    function mp_mark_anexos_repositorio_removidos(\Doctrine\DBAL\Connection $db, array $ids): void
    {
        foreach ($ids as $rid) {
            $rid = (int) $rid;
            if ($rid <= 0) {
                continue;
            }
            try {
                $db->executeStatement(
                    'UPDATE anexos_repositorio SET status = ? WHERE id = ? AND status = ?',
                    ['removido', $rid, 'ativo']
                );
            } catch (\Throwable $e) {
                // corrida / já removido
            }
        }
    }
}

if (!function_exists('mp_normalize_mc_resposta_correta')) {
    /** @return list<string> */
    function mp_normalize_mc_resposta_correta(array $ex): array
    {
        $resp = $ex['resposta_correta'] ?? ($ex['respostas_corretas'] ?? []);
        $respArray = is_array($resp) ? array_values($resp) : [$resp];

        return array_values(array_filter(array_map(static function ($v) {
            return strtoupper(trim((string) $v));
        }, $respArray)));
    }
}

if (!function_exists('mp_encode_mc_resposta_correta_db')) {
    function mp_encode_mc_resposta_correta_db(array $ex): ?string
    {
        $unique = array_values(array_unique(mp_normalize_mc_resposta_correta($ex)));

        return $unique !== [] ? json_encode($unique, JSON_UNESCAPED_UNICODE) : null;
    }
}

if (!function_exists('mp_resolve_exercicio_descricao')) {
    function mp_resolve_exercicio_descricao(array $data): ?string
    {
        foreach (['descricao', 'instrucoes_aluno', 'descricao_exercicio'] as $key) {
            if (!isset($data[$key])) {
                continue;
            }
            $texto = trim((string) $data[$key]);
            if ($texto !== '') {
                return $texto;
            }
        }

        return null;
    }
}

if (!function_exists('mp_is_mc_like_exercicio_tipo')) {
    function mp_is_mc_like_exercicio_tipo(string $tipo): bool
    {
        $t = strtolower(trim($tipo));

        return $t === 'multiple_choice' || $t === 'multiple_selection';
    }
}

if (!function_exists('mp_exercicios_opcoes_has_image_columns')) {
    function mp_exercicios_opcoes_has_image_columns(\Doctrine\DBAL\Connection $db): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $cached = (bool) $db->fetchOne(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'exercicios_opcoes'
                   AND COLUMN_NAME = 'tipo_opcao'
                 LIMIT 1"
            );
        } catch (\Throwable $e) {
            $cached = false;
        }

        return $cached;
    }
}

if (!function_exists('mp_persist_exercicio_opcoes')) {
    /**
     * Grava opções em exercicios_opcoes (MC, drag_order, column_matching).
     */
    function mp_persist_exercicio_opcoes(\Doctrine\DBAL\Connection $db, int $exercicioId, string $tipoExercicio, array $ex): void
    {
        $hasImageColumns = mp_exercicios_opcoes_has_image_columns($db);
        $tipoExercicio = strtolower(trim($tipoExercicio));

        if ($tipoExercicio === 'multiple_choice' || $tipoExercicio === 'multiple_selection') {
            $opcoes = $ex['opcoes'] ?? [];
            if (!is_array($opcoes)) {
                return;
            }
            foreach (array_values($opcoes) as $ord => $op) {
                if (!is_array($op)) {
                    continue;
                }
                $rowOp = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::mergeInsertRowCompat([
                    'exercicio_id' => $exercicioId,
                    'letra' => isset($op['letra']) ? strtoupper(trim((string) $op['letra'])) : null,
                    'id_opcao' => null,
                    'coluna' => null,
                    'ordem' => (int) $ord,
                ], $op, $hasImageColumns);
                if ($rowOp === null) {
                    continue;
                }
                $db->insert('exercicios_opcoes', $rowOp);
            }

            return;
        }

        if ($tipoExercicio === 'drag_order') {
            $opcoes = $ex['opcoes'] ?? [];
            if (!is_array($opcoes)) {
                return;
            }
            foreach (array_values($opcoes) as $ord => $op) {
                if (!is_array($op)) {
                    continue;
                }
                $texto = trim((string) ($op['texto'] ?? ''));
                if ($texto === '') {
                    continue;
                }
                $db->insert('exercicios_opcoes', [
                    'exercicio_id' => $exercicioId,
                    'letra' => null,
                    'id_opcao' => isset($op['id']) ? (string) $op['id'] : (string) ($ord + 1),
                    'texto' => $texto,
                    'coluna' => null,
                    'ordem' => (int) $ord,
                ]);
            }

            return;
        }

        if ($tipoExercicio === 'column_matching') {
            $left = $ex['coluna_esquerda'] ?? [];
            $right = $ex['coluna_direita'] ?? [];
            $ord = 0;
            if (is_array($left)) {
                foreach (array_values($left) as $op) {
                    if (!is_array($op)) {
                        continue;
                    }
                    $rowOp = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::mergeInsertRowCompat([
                        'exercicio_id' => $exercicioId,
                        'letra' => null,
                        'id_opcao' => isset($op['id']) ? (string) $op['id'] : null,
                        'coluna' => 'left',
                        'ordem' => (int) $ord++,
                    ], $op, $hasImageColumns);
                    if ($rowOp === null) {
                        continue;
                    }
                    $db->insert('exercicios_opcoes', $rowOp);
                }
            }
            if (is_array($right)) {
                foreach (array_values($right) as $op) {
                    if (!is_array($op)) {
                        continue;
                    }
                    $rowOp = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::mergeInsertRowCompat([
                        'exercicio_id' => $exercicioId,
                        'letra' => null,
                        'id_opcao' => isset($op['id']) ? (string) $op['id'] : null,
                        'coluna' => 'right',
                        'ordem' => (int) $ord++,
                    ], $op, $hasImageColumns);
                    if ($rowOp === null) {
                        continue;
                    }
                    $db->insert('exercicios_opcoes', $rowOp);
                }
            }
        }
    }
}

// Adiciona middleware de CORS
$app->add(new \MiniPassageiros\Api\Middleware\CorsMiddleware());

// Adiciona middleware de parsing JSON
$app->addBodyParsingMiddleware();

// Middleware de autenticação para rotas protegidas
$authMiddleware = function ($request, $handler) use ($db) {
    $path = $request->getUri()->getPath();
    
    // Rotas públicas que não precisam de autenticação
    // Inclui rotas base e rotas de apoio para preenchimento do CRM
    $publicRoutes = [
        '/api/',                    // Página inicial da documentação (exatamente /api/)
        '/health',                  // Health check
        '/api/v1/auth/register',    // Registro de usuário
        '/api/v1/auth/login',       // Login de usuário
        '/api/v1/auth/forgot-password', // Pedido de recuperação de palavra-passe
        '/api/v1/auth/reset-password',  // Redefinir palavra-passe com token
        '/api/v1/auth/reset-password/validate', // Validar token de reset (GET)
        '/api/v1/disciplinas',      // Listagem de disciplinas (uso em selects/filtros)
    ];
    
    // Verificar se a rota é exatamente uma rota pública
    $isPublicRoute = false;
    
    // Verificação exata para /api/ (apenas a documentação)
    if ($path === '/api/' || $path === '/api') {
        $isPublicRoute = true;
    }
    // Verificação exata para outras rotas públicas
    elseif (in_array($path, $publicRoutes)) {
        $isPublicRoute = true;
    }
    // Rotas dinâmicas públicas de disciplinas (detalhe e atividades por disciplina)
    elseif (preg_match('#^/api/v1/disciplinas/\d+$#', $path) || preg_match('#^/api/v1/disciplinas/\d+/atividades$#', $path)) {
        $isPublicRoute = true;
    }
    // Anexos: URL assinada (exp+sig) ou Bearer JWT (validado abaixo)
    elseif (preg_match('#^/api/v1/crm/anexos/arquivo/(\d+)$#', $path, $anexoPublicMatch)) {
        $anexoIdPublic = (int) ($anexoPublicMatch[1] ?? 0);
        $paramsAnexo = $request->getQueryParams();
        $expAnexo = (string) ($paramsAnexo['exp'] ?? '');
        $sigAnexo = (string) ($paramsAnexo['sig'] ?? '');
        if ($anexoIdPublic > 0 && \MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper::verify($anexoIdPublic, $expAnexo, $sigAnexo)) {
            $isPublicRoute = true;
        }
    }
    
    // Todas as outras rotas exigem autenticação
    if (!$isPublicRoute) {
        $authHeader = $request->getHeaderLine('Authorization');
        
        if (empty($authHeader) || !str_starts_with($authHeader, 'Bearer ')) {
            $response = new \Slim\Psr7\Response();
            $response->getBody()->write(json_encode([
                'error' => true,
                'message' => 'Token de autorização requerido',
                'code' => 401,
                'details' => 'Adicione o header: Authorization: Bearer SEU_TOKEN'
            ]));
            
            return $response->withStatus(401)
                          ->withHeader('Content-Type', 'application/json');
        }
        
        // Validar JWT token
        $token = substr($authHeader, 7);
        try {
            $jwtService = new \MiniPassageiros\Api\Auth\JWTService();
            $payload = $jwtService->validateToken($token);
            
            // Adicionar dados do usuário ao request para uso nas rotas
            $userData = [];
            if (isset($payload['data'])) {
                $userData = is_object($payload['data']) ? (array) $payload['data'] : (array) $payload['data'];
            }
            
            $request = $request->withAttribute('user_id', $userData['user_id'] ?? null);
            $request = $request->withAttribute('user_type', $userData['tipo_usuario'] ?? null);
            $request = $request->withAttribute('user_email', $userData['email'] ?? null);
            // Perfil-criança ativo (modelo Tutor/Netflix Fase 1 — LEGADO).
            // Mantido durante transição; null para tipos não-tutor.
            $request = $request->withAttribute('perfil_ativo_id', $userData['perfil_ativo_id'] ?? null);
            // Fase 2: tutor-pai do aluno-criança em sessão. Null para todos os
            // tipos que não sejam alunos-criança gerados via /perfis. Usado
            // por GET /auth/me para anexar `user._tutor`/`user._perfil` à
            // resposta, e por handlers que precisem de mostrar "Conta gerida
            // por <Tutor>" na UI.
            $request = $request->withAttribute('gerido_por_tutor_id', $userData['gerido_por_tutor_id'] ?? null);

            $userIdCheck = (int) ($userData['user_id'] ?? 0);
            if ($userIdCheck > 0) {
                try {
                    $ativo = $db->fetchOne('SELECT ativo FROM usuarios WHERE id = ? LIMIT 1', [$userIdCheck]);
                    if ($ativo === false || !(bool) $ativo) {
                        throw new \Exception('Utilizador inativo', 401);
                    }
                } catch (\Exception $inactiveEx) {
                    if ((int) $inactiveEx->getCode() === 401) {
                        throw $inactiveEx;
                    }
                }
            }
            
        } catch (Exception $e) {
            $response = new \Slim\Psr7\Response();
            $response->getBody()->write(json_encode([
                'error' => true,
                'message' => 'Token de autorização inválido',
                'code' => 401,
                'details' => $e->getMessage()
            ]));
            
            return $response->withStatus(401)
                          ->withHeader('Content-Type', 'application/json');
        }
    }
    
    return $handler->handle($request);
};

// Adiciona middleware de autenticação
$app->add($authMiddleware);

// Adiciona middleware para lidar com requisições OPTIONS
$app->options('/{routes:.+}', function ($request, $response, $args) {
    return $response->withHeader('Access-Control-Allow-Origin', '*')
                   ->withHeader('Access-Control-Allow-Headers', 'X-Requested-With, Content-Type, Accept, Origin, Authorization')
                   ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, PATCH, OPTIONS');
});

// Rota inicial - Documentação da API
$app->get('/api/', function ($request, $response) use ($twig) {
    $html = $twig->render('documentation.html.twig', [
        'title' => 'Mini Passageiros API - Documentação Interactiva'
    ]);
    
    $response->getBody()->write($html);
    return $response->withHeader('Content-Type', 'text/html');
});

// Rota de health check
$app->get('/health', function ($request, $response) use ($db) {
    try {
        // Testa conexão com banco
        $db->executeQuery('SELECT 1');
        
        $response->getBody()->write(json_encode([
            'status' => 'ok',
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0.0',
            'database' => 'connected',
            'message' => 'API funcionando!'
        ]));
    } catch (Exception $e) {
        $response->getBody()->write(json_encode([
            'status' => 'error',
            'timestamp' => date('Y-m-d H:i:s'),
            'version' => '1.0.0',
            'database' => 'disconnected',
            'error' => $e->getMessage()
        ]));
    }
    
    return $response->withHeader('Content-Type', 'application/json');
});

// Grupo de rotas da API v1
$app->group('/api/v1', function (RouteCollectorProxy $group) use ($db, $twig) {
    
    // ============================================
    // 2.1. AUTENTICAÇÃO E PERFIS (/auth)
    // ============================================
    
    $group->group('/auth', function (RouteCollectorProxy $group) use ($db, $twig) {
        
        // POST /auth/register - Cadastra um novo professor ou aluno
        $group->post('/register', function ($request, $response) use ($db) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                
                // Validações básicas
                if (empty($data['nome_completo']) || empty($data['email']) || empty($data['senha'])) {
                    throw new Exception('Dados obrigatórios: nome_completo, email, senha');
                }

                if (!in_array($data['tipo_usuario'], ['professor', 'aluno', 'tutor'])) {
                    throw new Exception('tipo_usuario deve ser "tutor", "professor" ou "aluno"');
                }
                
                // Verificar se email já existe
                $existingUser = $db->fetchAssociative(
                    'SELECT id FROM usuarios WHERE email = ?',
                    [$data['email']]
                );
                
                if ($existingUser) {
                    throw new Exception('Email já registado');
                }

                if (!\MiniPassageiros\Api\Helpers\PasswordPolicyHelper::isValid((string) $data['senha'])) {
                    throw new Exception(\MiniPassageiros\Api\Helpers\PasswordPolicyHelper::validationMessage());
                }

                // Hash da senha
                $senhaHash = \MiniPassageiros\Api\Helpers\PasswordPolicyHelper::hashPassword((string) $data['senha']);

                $tipoReg = $data['tipo_usuario'];
                $anoLetivoStr = trim((string) ($data['ano_letivo'] ?? ''));
                $anoLetivoIdIns = null;
                if ($tipoReg === 'aluno') {
                    $aidIns = isset($data['ano_letivo_id']) ? (int) $data['ano_letivo_id'] : 0;
                    if ($aidIns > 0) {
                        $alIns = $db->fetchAssociative('SELECT id, nome FROM anos_letivos WHERE id = ?', [$aidIns]);
                        if ($alIns) {
                            $anoLetivoIdIns = (int) $alIns['id'];
                            $anoLetivoStr = (string) $alIns['nome'];
                        }
                    }
                }
                if ($anoLetivoStr === '') {
                    if ($tipoReg === 'aluno') {
                        $anoLetivoStr = 'Aluno';
                    } elseif ($tipoReg === 'tutor') {
                        $anoLetivoStr = 'Tutor';
                    } else {
                        $anoLetivoStr = 'Professor';
                    }
                }

                $anoLetivoIdProfessor = null;
                if ($tipoReg === 'professor') {
                    $aidProf = isset($data['ano_letivo_id']) ? (int) $data['ano_letivo_id'] : 0;
                    if ($aidProf > 0) {
                        $alProf = $db->fetchAssociative('SELECT id, nome FROM anos_letivos WHERE id = ?', [$aidProf]);
                        if ($alProf) {
                            $anoLetivoIdProfessor = (int) $alProf['id'];
                        }
                    }
                    if ($anoLetivoIdProfessor === null) {
                        $last = $db->fetchOne('SELECT id FROM anos_letivos ORDER BY id DESC LIMIT 1');
                        if ($last) {
                            $anoLetivoIdProfessor = (int) $last;
                        } else {
                            throw new Exception('Nenhum ano letivo registado. Preencha a tabela anos_letivos antes de registar professores.');
                        }
                    }
                }

                // codigo_unico é NOT NULL no schema. Para tutor, geramos automaticamente
                // (o sistema "Tutor/Aprendiz" legado é só para professor<->aluno).
                $codigoUnico = $data['codigo_unico'] ?? null;
                if ($tipoReg === 'tutor' && empty($codigoUnico)) {
                    do {
                        $candidate = 'TUT-' . strtoupper(substr(uniqid('', true), -8));
                        $exists = $db->fetchOne('SELECT 1 FROM usuarios WHERE codigo_unico = ?', [$candidate]);
                    } while ($exists);
                    $codigoUnico = $candidate;
                }

                $rowUsuario = [
                    'nome_completo' => $data['nome_completo'],
                    'email' => $data['email'],
                    'senha_hash' => $senhaHash,
                    'tipo_usuario' => $tipoReg,
                    'codigo_unico' => $codigoUnico,
                    'escola_id' => $data['escola_id'] ?? null,
                    'ciclo_escolar' => $data['ciclo_escolar'] ?? null,
                    'ativo' => true,
                    'ano_letivo' => $anoLetivoStr,
                ];
                if ($anoLetivoIdIns !== null) {
                    $rowUsuario['ano_letivo_id'] = $anoLetivoIdIns;
                }

                // Inserir usuário
                $db->insert('usuarios', $rowUsuario);
                
                $userId = $db->lastInsertId();
                
                // Inserir perfil específico (tutor não tem tabela específica;
                // os perfis das suas crianças vivem em `perfis_crianca`).
                if ($tipoReg === 'professor') {
                    $db->insert('perfis_professores', [
                        'usuario_id' => $userId,
                        'ano_letivo' => $anoLetivoIdProfessor,
                        'disciplinas_ensinadas' => $data['disciplinas_ensinadas'] ?? null
                    ]);
                } elseif ($tipoReg === 'aluno') {
                    // Marcar o ciclo letivo corrente como já confirmado: alunos
                    // recém-registados não devem ver o modal de progressão logo
                    // no próximo 1-set após o registo.
                    $db->insert('perfis_alunos', [
                        'usuario_id' => $userId,
                        'data_nascimento' => $data['data_nascimento'] ?? null,
                        'ano_letivo_ciclo' => \MiniPassageiros\Api\Helpers\ProgressaoAnoHelper::cicloAtual(),
                        'ano_letivo_confirmado_em' => date('Y-m-d H:i:s'),
                    ]);
                }
                // tutor: sem tabela auxiliar (os perfis das crianças são criados depois via /perfis-crianca).
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Utilizador registado com sucesso!',
                    'data' => [
                        'id' => $userId,
                        'nome_completo' => $data['nome_completo'],
                        'email' => $data['email'],
                        'tipo_usuario' => $data['tipo_usuario']
                    ]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /auth/login - Autentica um usuário e retorna um token JWT
        $group->post('/login', function ($request, $response) use ($db) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['email']) || empty($data['senha'])) {
                    throw new Exception('Email e senha são obrigatórios');
                }

                $serverParams = $request->getServerParams();
                $clientIp = (string) ($serverParams['REMOTE_ADDR'] ?? '');
                $loginLimiter = new \MiniPassageiros\Api\Services\LoginRateLimitService($db);
                if ($loginLimiter->isLimited((string) $data['email'], $clientIp)) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => 'Demasiadas tentativas. Tente novamente mais tarde.',
                    ], JSON_UNESCAPED_UNICODE));

                    return $response->withStatus(429)->withHeader('Content-Type', 'application/json');
                }
                
                // Buscar usuário (inclui ano_letivo/ano_letivo_id para alimentar a sessão e
                // filtros pré-definidos como o filtro de Ano na Pesquisa para alunos;
                // ciclo_escolar para o filtro pré-definido de Ano para professores).
                $user = $db->fetchAssociative(
                    'SELECT id, nome_completo, email, senha_hash, tipo_usuario, ativo, ano_letivo, ano_letivo_id, ciclo_escolar FROM usuarios WHERE email = ?',
                    [$data['email']]
                );
                
                if (!$user || !password_verify((string) $data['senha'], (string) ($user['senha_hash'] ?? ''))) {
                    $loginLimiter->recordAttempt((string) $data['email'], $clientIp, false);
                    if ($user && strtolower((string) ($user['tipo_usuario'] ?? '')) === 'aluno') {
                        $response->getBody()->write(json_encode([
                            'success' => false,
                            'code' => 'role_mismatch',
                            'message' => 'Esta conta é de Estudante. Estudantes entram pelo perfil escolhido pelo tutor.',
                            'data' => ['actual_role' => 'aluno'],
                        ]));

                        return $response
                            ->withStatus(403)
                            ->withHeader('Content-Type', 'application/json');
                    }

                    throw new Exception('Credenciais inválidas');
                }
                
                if (!$user['ativo']) {
                    $loginLimiter->recordAttempt((string) $data['email'], $clientIp, false);
                    throw new Exception('Utilizador inativo');
                }

                $loginLimiter->recordAttempt((string) $data['email'], $clientIp, true);
                
                // Gerar token JWT
                $jwtService = new \MiniPassageiros\Api\Auth\JWTService();
                $token = $jwtService->generateToken([
                    'id' => $user['id'],
                    'email' => $user['email'],
                    'tipo_usuario' => $user['tipo_usuario'],
                    'nome_completo' => $user['nome_completo'],
                    'codigo_unico' => 'USER_' . $user['id'], // Gerar código único simples
                    'escola_id' => null, // Será preenchido quando tivermos dados da escola
                    'ativo' => $user['ativo']
                ]);
                
                $anoLetivoNome = isset($user['ano_letivo']) ? trim((string) $user['ano_letivo']) : '';
                $anoLetivoId = isset($user['ano_letivo_id']) && $user['ano_letivo_id'] !== null && $user['ano_letivo_id'] !== ''
                    ? (int) $user['ano_letivo_id']
                    : null;
                $cicloEscolar = isset($user['ciclo_escolar']) && $user['ciclo_escolar'] !== null
                    ? trim((string) $user['ciclo_escolar'])
                    : '';

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Login realizado com sucesso!',
                    'data' => [
                        'token' => $token,
                        'user' => [
                            'id' => $user['id'],
                            'nome_completo' => $user['nome_completo'],
                            'email' => $user['email'],
                            'tipo_usuario' => $user['tipo_usuario'],
                            'ano_letivo' => $anoLetivoNome,
                            'ano_letivo_id' => $anoLetivoId,
                            'ciclo_escolar' => $cicloEscolar,
                        ]
                    ]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(401);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /auth/me - Retorna os dados do usuário autenticado
        $group->get('/me', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                
                // Buscar dados básicos do usuário
                $user = $db->fetchAssociative(
                    'SELECT u.*, e.nome as escola_nome FROM usuarios u 
                     LEFT JOIN escolas e ON u.escola_id = e.id 
                     WHERE u.id = ?',
                    [$userId]
                );
                
                if (!$user) {
                    throw new Exception('Utilizador não encontrado');
                }
                
                // Buscar perfil específico
                $profile = [];
                if ($userType === 'professor') {
                    // Perfil do professor pode ter múltiplas linhas em perfis_professores (vínculos disciplina↔ano).
                    // Para manter compatibilidade, retorna:
                    // - profile: 1ª linha (ou vazio)
                    // - profile.vinculos: TODAS as linhas (para montar pares disciplina↔ano no frontend)
                    // - profile.disciplinas_ensinadas_ids / profile.anos_letivos_ids: agregados (fallback)
                    $rows = [];
                    try {
                        $rows = $db->fetchAllAssociative(
                            'SELECT * FROM perfis_professores WHERE usuario_id = ? ORDER BY id ASC',
                            [$userId]
                        );
                    } catch (\Throwable $e) {
                        $rows = [];
                    }
                    $profile = !empty($rows) ? (array) $rows[0] : [];
                    $profile['vinculos'] = $rows;

                    $discIds = [];
                    $anoIds = [];
                    $pushIntsFromMixed = function ($raw, array &$out): void {
                        if ($raw === null) return;
                        if (is_int($raw)) {
                            if ($raw >= 0) $out[] = $raw;
                            return;
                        }
                        if (is_numeric($raw)) {
                            $n = (int) $raw;
                            if ($n >= 0) $out[] = $n;
                            return;
                        }
                        $s = trim((string) $raw);
                        if ($s === '') return;
                        $dec = null;
                        if ((str_starts_with($s, '[') && str_ends_with($s, ']')) || (str_starts_with($s, '{') && str_ends_with($s, '}'))) {
                            $dec = json_decode($s, true);
                        }
                        if (is_array($dec)) {
                            array_walk_recursive($dec, function ($v) use (&$out) {
                                if (is_numeric($v)) {
                                    $n = (int) $v;
                                    if ($n >= 0) $out[] = $n;
                                }
                            });
                            return;
                        }
                        // CSV / texto livre
                        foreach (array_map('trim', explode(',', $s)) as $p) {
                            if ($p === '') continue;
                            if (is_numeric($p)) {
                                $n = (int) $p;
                                if ($n >= 0) $out[] = $n;
                            }
                        }
                    };

                    foreach ($rows as $r) {
                        if (!is_array($r)) continue;
                        $pushIntsFromMixed($r['disciplinas_ensinadas'] ?? ($r['disciplina_id'] ?? null), $discIds);
                        $pushIntsFromMixed($r['ano_letivo'] ?? ($r['ano_letivo_id'] ?? null), $anoIds);
                    }
                    $profile['disciplinas_ensinadas_ids'] = array_values(array_unique(array_filter(array_map('intval', $discIds), function ($v) {
                        return $v >= 0;
                    })));
                    $profile['anos_letivos_ids'] = array_values(array_unique(array_filter(array_map('intval', $anoIds), function ($v) {
                        return $v > 0;
                    })));
                } else if ($userType === 'aluno') {
                    $profile = $db->fetchAssociative(
                        'SELECT * FROM perfis_alunos WHERE usuario_id = ?',
                        [$userId]
                    );
                }
                
                // Remover senha_hash da resposta
                unset($user['senha_hash']);
                
                $prefsRaw = $user['preferencias_json'] ?? null;
                unset($user['preferencias_json']);
                // Fase 2 — S3.T3: se este utilizador é um aluno-criança,
                // o canal email das notificações vem da linha do TUTOR
                // (cada criança tem o seu in-app, mas o email é global).
                // `vistaConsolidadaAlunoTutor` resolve isto automaticamente
                // — para tutores diretos e alunos legados devolve apenas as
                // próprias preferências (= comportamento antigo).
                $preferencias = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::vistaConsolidadaAlunoTutor(
                    $db, (int) $userId
                );

                // Fase 2 — quando este aluno foi gerado a partir de um perfil-criança
                // (i.e., o JWT contém gerido_por_tutor_id), anexamos:
                //   user._tutor  → ficha do tutor-pai (id, nome, email) para a UI
                //                  poder mostrar "Conta gerida por X" e o logout
                //                  inteligente ("voltar para /perfis" vs "sair").
                //   user._perfil → linha de perfis_crianca correspondente (avatar,
                //                  ciclo, ano_letivo) — útil para o painel-aluno
                //                  mostrar os dados específicos do perfil-criança
                //                  em vez dos da tabela usuarios (que são
                //                  sincronizados, mas o perfil tem mais campos
                //                  contextuais como avatar/transporte).
                //   user._perfis_irmaos → S2.T2: lista mínima dos OUTROS perfis
                //                         do mesmo tutor, para o switcher na
                //                         sidebar (id, nome, avatar, not_naolidas).
                $geridoPorTutorId = (int) ($request->getAttribute('gerido_por_tutor_id') ?? 0);
                if ($geridoPorTutorId > 0) {
                    try {
                        $tutorRow = $db->fetchAssociative(
                            'SELECT id, nome_completo, email, codigo_unico
                             FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1',
                            [$geridoPorTutorId]
                        );
                        if ($tutorRow !== false) {
                            $user['_tutor'] = $tutorRow;
                        }
                    } catch (\Throwable $e) {
                        // Sem _tutor → UI cai no path "aluno legado" silenciosamente.
                    }
                    try {
                        $perfilRow = $db->fetchAssociative(
                            'SELECT pc.*, m.nome AS municipio_nome, e.nome AS escola_nome
                             FROM perfis_crianca pc
                             LEFT JOIN municipios m ON m.id = pc.municipio_id
                             LEFT JOIN escolas    e ON e.id = pc.escola_id
                             WHERE pc.usuario_id = ? AND pc.ativo = 1 LIMIT 1',
                            [(int) $userId]
                        );
                        if ($perfilRow !== false) {
                            $user['_perfil'] = $perfilRow;
                        }
                    } catch (\Throwable $e) {
                    }

                    // S2.T2 — perfis-irmãos para o switcher de perfis na sidebar.
                    // Inclui o perfil corrente também (a UI pode marcar como
                    // "actual" sem precisar de comparar contra _perfil). Inclui
                    // contagem de não-lidas de cada um para badges.
                    try {
                        $irmaos = $db->fetchAllAssociative(
                            'SELECT pc.id AS perfil_id, pc.nome, pc.avatar, pc.ciclo_escolar,
                                    pc.usuario_id AS aluno_id
                             FROM perfis_crianca pc
                             WHERE pc.tutor_id = ? AND pc.ativo = 1
                             ORDER BY pc.criado_em ASC',
                            [$geridoPorTutorId]
                        );
                        if (!empty($irmaos)) {
                            // Conta notificações não-lidas em batch.
                            $alunoIdsIr = [];
                            foreach ($irmaos as $ir) {
                                $aid = (int) ($ir['aluno_id'] ?? 0);
                                if ($aid > 0) {
                                    $alunoIdsIr[] = $aid;
                                }
                            }
                            $countsMap = [];
                            if ($alunoIdsIr !== []) {
                                $phIr = implode(',', array_fill(0, count($alunoIdsIr), '?'));
                                $countsRaw = $db->fetchAllAssociative(
                                    'SELECT destinatario_id AS aid, COUNT(*) AS qtd
                                     FROM notificacoes
                                     WHERE destinatario_id IN (' . $phIr . ') AND lida = 0
                                     GROUP BY destinatario_id',
                                    $alunoIdsIr
                                );
                                foreach ($countsRaw as $c) {
                                    $countsMap[(int) $c['aid']] = (int) $c['qtd'];
                                }
                            }
                            $user['_perfis_irmaos'] = array_map(function (array $ir) use ($countsMap, $userId) {
                                $aid = (int) ($ir['aluno_id'] ?? 0);
                                return [
                                    'perfil_id' => (int) ($ir['perfil_id'] ?? 0),
                                    'aluno_id' => $aid,
                                    'nome' => (string) ($ir['nome'] ?? ''),
                                    'avatar' => (string) ($ir['avatar'] ?? ''),
                                    'ciclo_escolar' => (string) ($ir['ciclo_escolar'] ?? ''),
                                    'notificacoes_nao_lidas' => $countsMap[$aid] ?? 0,
                                    'eh_atual' => $aid === (int) $userId,
                                ];
                            }, $irmaos);
                        }
                    } catch (\Throwable $e) {
                    }
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Dados do utilizador obtidos com sucesso!',
                    'data' => [
                        'user' => $user,
                        'profile' => $profile,
                        'preferencias' => $preferencias,
                    ]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // PATCH /auth/me/preferencias — Grava preferências (notificações, acessibilidade)
        //
        // Fase 2 — S3.T3: separação de canais para alunos-criança.
        //
        // Quando o utilizador autenticado é um aluno-criança (linha de
        // `usuarios` com `tutor_id` preenchido), o modelo dita que:
        //
        //   - "Acessibilidade" (tema, tamanho de texto) e o canal **in-app**
        //     das notificações são **do aluno** — afetam apenas este perfil,
        //     não os outros filhos do tutor. Cada criança pode ter o seu
        //     tema escuro/claro, o seu tamanho de texto, e silenciar a sino
        //     individualmente.
        //
        //   - O canal **email** das notificações é **do tutor**, porque os
        //     emails saem todos para a caixa real do tutor. Tornar isto
        //     "por filho" criaria comportamento contra-intuitivo: o tutor
        //     receberia/deixaria de receber emails consoante o filho que
        //     activasse no momento da configuração. Em vez disso, ligar
        //     "Email das atividades" enquanto se está no perfil do filho A
        //     significa "ligar email das atividades de TODOS os filhos".
        //
        // Implementação: o helper `dividirPatchAlunoTutor` parte a sanitizada
        // em dois sub-patches (um para o aluno, um para o tutor). Para o
        // tutor mergeamos sobre as preferências dele actuais. Para alunos
        // legados (sem tutor_id) ou tutores diretos, mantém-se o caminho
        // antigo (gravar tudo num só lado).
        $group->patch('/me/preferencias', function ($request, $response) use ($db) {
            try {
                $userId = (int) $request->getAttribute('user_id');
                $parsed = $request->getParsedBody();
                if (!is_array($parsed)) {
                    throw new Exception('Corpo JSON inválido');
                }
                $incoming = $parsed['preferencias'] ?? $parsed;
                if (!is_array($incoming)) {
                    throw new Exception('Objeto preferencias em falta');
                }

                $row = $db->fetchAssociative(
                    'SELECT id, tutor_id, tipo_usuario, preferencias_json FROM usuarios WHERE id = ?',
                    [$userId]
                );
                if (!$row) {
                    throw new Exception('Utilizador não encontrado');
                }
                $tutorIdPref = (int) ($row['tutor_id'] ?? 0);
                $tipoUsuario = (string) ($row['tipo_usuario'] ?? 'aluno');

                $currentStored = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::decodificar(
                    isset($row['preferencias_json']) && is_string($row['preferencias_json'])
                        ? $row['preferencias_json']
                        : null
                );
                $currentMerged = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::mergeArmazenadoComPadrao($currentStored, $tipoUsuario);
                $patch = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::sanitizarPatch($incoming, $tipoUsuario);

                if ($tutorIdPref > 0) {
                    // Aluno-criança → separa canais.
                    $split = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::dividirPatchAlunoTutor($patch);
                    $patchAluno = $split['aluno'];
                    $patchTutor = $split['tutor'];

                    // 1. Grava parte do aluno (in-app + acessibilidade).
                    $novoAluno = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::aplicarPatch($currentMerged, $patchAluno, $tipoUsuario);

                    // 2. Grava parte do tutor (email-only).
                    if (!empty($patchTutor['notificacoes'])) {
                        $tutorRow = $db->fetchAssociative(
                            'SELECT tipo_usuario, preferencias_json FROM usuarios WHERE id = ?',
                            [$tutorIdPref]
                        );
                        $tipoTutor = is_array($tutorRow)
                            ? (string) ($tutorRow['tipo_usuario'] ?? 'tutor')
                            : 'tutor';
                        $tutorStored = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::decodificar(
                            $tutorRow && is_string($tutorRow['preferencias_json'] ?? null)
                                ? (string) $tutorRow['preferencias_json']
                                : null
                        );
                        $tutorMerged = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::mergeArmazenadoComPadrao($tutorStored, $tipoTutor);
                        $tutorNovo = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::aplicarPatch($tutorMerged, $patchTutor, $tipoTutor);
                        $jsonTutor = json_encode($tutorNovo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                        $db->update('usuarios', [
                            'preferencias_json' => $jsonTutor,
                            'atualizado_em' => date('Y-m-d H:i:s'),
                        ], ['id' => $tutorIdPref]);
                    }

                    // 3. Para a resposta, devolve uma vista "consolidada" do
                    // ponto de vista do aluno actualmente activo: in-app+a11y
                    // do aluno, email do tutor. É isto que a UI vai re-mostrar
                    // sem precisar de uma segunda chamada.
                    $jsonOut = json_encode($novoAluno, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $db->update('usuarios', [
                        'preferencias_json' => $jsonOut,
                        'atualizado_em' => date('Y-m-d H:i:s'),
                    ], ['id' => $userId]);

                    $novo = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::vistaConsolidadaAlunoTutor($db, $userId);
                } else {
                    // Tutor directo / aluno legado: comportamento antigo.
                    $novo = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::aplicarPatch($currentMerged, $patch, $tipoUsuario);
                    try {
                        $jsonOut = json_encode($novo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        throw new Exception('Erro ao serializar preferências');
                    }

                    $db->update('usuarios', [
                        'preferencias_json' => $jsonOut,
                        'atualizado_em' => date('Y-m-d H:i:s'),
                    ], ['id' => $userId]);
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Preferências atualizadas',
                    'data' => [
                        'preferencias' => $novo,
                    ],
                ]));
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ]));
                
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // PUT /auth/me - Atualiza os dados do perfil do usuário autenticado
        $group->put('/me', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $data = json_decode($request->getBody()->getContents(), true);

                // Atualizar dados básicos do usuário
                $updateData = [];
                if (isset($data['nome_completo'])) $updateData['nome_completo'] = $data['nome_completo'];
                if (isset($data['codigo_unico'])) $updateData['codigo_unico'] = $data['codigo_unico'];
                if (isset($data['escola_id'])) $updateData['escola_id'] = $data['escola_id'];
                if (isset($data['ciclo_escolar'])) $updateData['ciclo_escolar'] = $data['ciclo_escolar'];

                // IMPORTANTE: mudança de ano_letivo_id para alunos é delegada ao
                // ProgressaoAnoService — único writer autorizado, com lock + histórico
                // + idempotência. Aqui apenas tratamos do caso legado em que vem só
                // o texto `ano_letivo` (sem id).
                if ($userType === 'aluno' && isset($data['ano_letivo']) && !isset($data['ano_letivo_id'])) {
                    $updateData['ano_letivo'] = trim((string) $data['ano_letivo']);
                }

                if (!empty($updateData)) {
                    $updateData['atualizado_em'] = date('Y-m-d H:i:s');
                    $db->update('usuarios', $updateData, ['id' => $userId]);
                }

                $progressao = null;
                if ($userType === 'aluno' && isset($data['ano_letivo_id'])) {
                    $aidMe = (int) $data['ano_letivo_id'];
                    if ($aidMe > 0) {
                        $service = new \MiniPassageiros\Api\Services\ProgressaoAnoService($db);
                        $serverParams = $request->getServerParams();
                        $ip = (string) ($serverParams['REMOTE_ADDR'] ?? '');
                        try {
                            $progressao = $service->confirmar(
                                (int) $userId,
                                $aidMe,
                                // Cliente não envia ciclo neste fluxo de Definições —
                                // service aceita string vazia e usa o ciclo corrente.
                                '',
                                [
                                    'origem' => 'aluno',
                                    'motivo' => 'self_service',
                                    'ip' => $ip !== '' ? $ip : null,
                                    'user_agent' => $request->getHeaderLine('User-Agent') ?: null,
                                    'curriculo_adaptado' => array_key_exists('curriculo_adaptado', $data)
                                        ? (bool) $data['curriculo_adaptado']
                                        : null,
                                ]
                            );
                        } catch (\DomainException $eProg) {
                            $response->getBody()->write(json_encode([
                                'error' => true,
                                'code' => $eProg->getMessage(),
                                'message' => 'Não foi possível alterar o ano letivo: ' . $eProg->getMessage(),
                            ], JSON_UNESCAPED_UNICODE));
                            $code = $eProg->getCode();
                            return $response
                                ->withStatus($code >= 400 && $code <= 599 ? $code : 422)
                                ->withHeader('Content-Type', 'application/json');
                        }
                    } elseif ($aidMe === 0 && array_key_exists('curriculo_adaptado', $data)) {
                        // Permite alterar só o toggle de currículo adaptado sem mudar ano.
                        $db->update(
                            'perfis_alunos',
                            ['curriculo_adaptado' => $data['curriculo_adaptado'] ? 1 : 0],
                            ['usuario_id' => $userId]
                        );
                    }
                }

                // Atualizar senha se fornecida
                if (!empty($data['senha'])) {
                    if (!\MiniPassageiros\Api\Helpers\PasswordPolicyHelper::isValid((string) $data['senha'])) {
                        throw new Exception(\MiniPassageiros\Api\Helpers\PasswordPolicyHelper::validationMessage());
                    }
                    $senhaHash = \MiniPassageiros\Api\Helpers\PasswordPolicyHelper::hashPassword((string) $data['senha']);
                    $db->update('usuarios', [
                        'senha_hash' => $senhaHash,
                        'atualizado_em' => date('Y-m-d H:i:s')
                    ], ['id' => $userId]);
                }

                // Atualizar perfil específico
                if ($userType === 'professor' && isset($data['disciplinas_ensinadas'])) {
                    $db->update('perfis_professores',
                        ['disciplinas_ensinadas' => $data['disciplinas_ensinadas']],
                        ['usuario_id' => $userId]
                    );
                } else if ($userType === 'aluno' && isset($data['data_nascimento'])) {
                    $db->update('perfis_alunos',
                        ['data_nascimento' => $data['data_nascimento']],
                        ['usuario_id' => $userId]
                    );
                }

                $payloadOut = [
                    'success' => true,
                    'message' => 'Perfil atualizado com sucesso!',
                ];
                if ($progressao !== null) {
                    $payloadOut['data'] = ['progressao' => $progressao];
                }
                $response->getBody()->write(json_encode($payloadOut, JSON_UNESCAPED_UNICODE));

            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /auth/me/verify-password — Confirma a palavra-passe atual (ex.: antes de mostrar passo seguinte no cliente)
        $group->post('/me/verify-password', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                if (!$userId) {
                    throw new Exception('Utilizador não autenticado');
                }

                $raw = (string) $request->getBody();
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    throw new Exception('Envia a palavra-passe em JSON (Content-Type: application/json).');
                }

                $password = trim((string) ($data['password'] ?? ''));
                if ($password === '') {
                    throw new Exception('Indica a tua palavra-passe.');
                }

                $row = $db->fetchAssociative(
                    'SELECT id, senha_hash FROM usuarios WHERE id = ?',
                    [(int) $userId]
                );
                if (!$row) {
                    throw new Exception('Conta não encontrada.');
                }
                $hash = (string) ($row['senha_hash'] ?? '');
                if ($hash === '' || !password_verify($password, $hash)) {
                    throw new Exception('Palavra-passe incorreta.');
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Palavra-passe confirmada.',
                ]));
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ]));
                return $response->withStatus(400);
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // DELETE /auth/me - Desativa a conta (exige palavra-passe + frase exata no JSON)
        $group->delete('/me', function ($request, $response) use ($db) {
            $fraseEsperada = 'DESATIVAR A MINHA CONTA';
            try {
                $userId = $request->getAttribute('user_id');
                if (!$userId) {
                    throw new Exception('Utilizador não autenticado');
                }

                $raw = (string) $request->getBody();
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    throw new Exception('Envia palavra-passe e confirmação em JSON (Content-Type: application/json).');
                }

                $password = trim((string) ($data['password'] ?? ''));
                $confirmacao = strtoupper(trim((string) ($data['confirmacao'] ?? '')));

                if ($password === '') {
                    throw new Exception('Indica a tua palavra-passe.');
                }
                if ($confirmacao !== $fraseEsperada) {
                    throw new Exception('O texto de confirmação não coincide.');
                }

                $row = $db->fetchAssociative(
                    'SELECT id, senha_hash FROM usuarios WHERE id = ?',
                    [(int) $userId]
                );
                if (!$row) {
                    throw new Exception('Conta não encontrada.');
                }
                $hash = (string) ($row['senha_hash'] ?? '');
                if ($hash === '' || !password_verify($password, $hash)) {
                    throw new Exception('Palavra-passe incorreta.');
                }

                $updated = $db->update('usuarios', [
                    'ativo' => 0,
                    'atualizado_em' => date('Y-m-d H:i:s'),
                ], ['id' => $userId]);

                if ((int) $updated < 1) {
                    throw new Exception('Não foi possível desativar a conta.');
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Conta desativada com sucesso.',
                ]));
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ]));
                return $response->withStatus(400);
            }

            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /auth/forgot-password — Pedido de link para redefinir palavra-passe
        $group->post('/forgot-password', function ($request, $response) use ($db, $twig) {
            $genericMessage = 'Se existir uma conta com este e-mail, enviámos instruções para redefinir a palavra-passe.';
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                if (!is_array($data)) {
                    $data = [];
                }

                $email = trim((string) ($data['email'] ?? ''));
                $serverParams = $request->getServerParams();
                $requestIp = (string) ($serverParams['REMOTE_ADDR'] ?? '');

                $service = new \MiniPassageiros\Api\Services\PasswordResetService($db, $twig);
                $service->requestReset($email, $requestIp !== '' ? $requestIp : null);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => $genericMessage,
                ], JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $e) {
                error_log('[password-reset] endpoint_error: ' . $e->getMessage());
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => $genericMessage,
                ], JSON_UNESCAPED_UNICODE));
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // GET /auth/reset-password/validate?token=... — Valida token antes de mostrar o formulário
        $group->get('/reset-password/validate', function ($request, $response) use ($db, $twig) {
            $query = $request->getQueryParams();
            $token = trim((string) ($query['token'] ?? ''));

            $service = new \MiniPassageiros\Api\Services\PasswordResetService($db, $twig);
            $valid = $service->validateResetToken($token);

            $response->getBody()->write(json_encode([
                'valid' => $valid,
            ], JSON_UNESCAPED_UNICODE));

            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /auth/reset-password — Nova palavra-passe com token do e-mail
        $group->post('/reset-password', function ($request, $response) use ($db, $twig) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                if (!is_array($data)) {
                    throw new Exception('Dados inválidos.');
                }

                $token = trim((string) ($data['token'] ?? ''));
                $senha = (string) ($data['senha'] ?? '');
                $confirmar = (string) ($data['confirmar_senha'] ?? $data['confirmarSenha'] ?? '');

                $service = new \MiniPassageiros\Api\Services\PasswordResetService($db, $twig);
                $service->resetPassword($token, $senha, $confirmar);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Palavra-passe atualizada com sucesso.',
                ], JSON_UNESCAPED_UNICODE));
            } catch (Exception $e) {
                $code = (int) $e->getCode();
                if ($code < 400 || $code > 599) {
                    $code = 400;
                }
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));

                return $response->withStatus($code)->withHeader('Content-Type', 'application/json');
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /auth/logout - Faz logout do usuário (invalida o token)
        $group->post('/logout', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                
                // Em uma implementação completa, poderia:
                // 1. Adicionar o token a uma blacklist
                // 2. Atualizar um campo last_logout no banco
                // 3. Registrar o evento de logout
                
                // Por enquanto, apenas retornamos sucesso
                // O cliente deve descartar o token localmente
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Logout realizado com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        })->add(new \MiniPassageiros\Api\Middleware\AuthMiddleware($db));
    });

    // ============================================
    // 2.1b. SUPORTE — reportes de utilizadores
    // ============================================
    $group->group('/support', function (RouteCollectorProxy $group) use ($db, $twig) {
        $group->post('/report', function ($request, $response) use ($db, $twig) {
            try {
                $data = json_decode($request->getBody()->getContents(), true);
                if (!is_array($data)) {
                    throw new Exception('Dados inválidos.', 400);
                }

                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $geridoPorTutorId = $request->getAttribute('gerido_por_tutor_id');
                $geridoPorTutorId = $geridoPorTutorId !== null ? (int) $geridoPorTutorId : null;

                $serverParams = $request->getServerParams();
                $requestIp = (string) ($serverParams['REMOTE_ADDR'] ?? '');

                $service = new \MiniPassageiros\Api\Services\SupportReportService($db, $twig);
                $result = $service->submit($userId, $geridoPorTutorId, $requestIp, $data);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'referencia' => $result['referencia'],
                    'tipo' => $result['tipo'],
                    'message' => 'Reporte enviado com sucesso.',
                ], JSON_UNESCAPED_UNICODE));
            } catch (Exception $e) {
                $code = (int) $e->getCode();
                if ($code < 400 || $code > 599) {
                    $code = 400;
                }
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));

                return $response->withStatus($code)->withHeader('Content-Type', 'application/json');
            }

            return $response->withHeader('Content-Type', 'application/json');
        });
    });

    // ============================================
    // 2.1c. TUTOR — PERFIS DE CRIANÇA (modelo Netflix)
    //
    // Todos os endpoints aqui exigem JWT. O middleware global de
    // autenticação (definido no início deste ficheiro) já valida o token
    // e expõe `user_id` e `user_type` no request. Para mutações, exigimos
    // que o utilizador seja `tutor` e que o perfil pertença a ele.
    // ============================================

    $group->group('/perfis-crianca', function (RouteCollectorProxy $group) use ($db) {

        // GET /api/v1/perfis-crianca — lista os perfis-criança do tutor logado
        $group->get('', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                if ($userId <= 0) {
                    throw new Exception('Utilizador não autenticado');
                }
                if ($userType !== 'tutor' && $userType !== 'admin') {
                    throw new Exception('Apenas tutores podem listar perfis-criança');
                }

                $rows = $db->fetchAllAssociative(
                    'SELECT pc.id, pc.tutor_id, pc.nome, pc.data_nascimento, pc.ciclo_escolar,
                            pc.avatar, pc.municipio_id, pc.escola_id, pc.meio_transporte,
                            pc.ano_letivo_id, pc.ultimo_login_em, pc.ativo,
                            pc.usuario_id,
                            m.nome AS municipio_nome, e.nome AS escola_nome
                       FROM perfis_crianca pc
                       LEFT JOIN municipios m ON m.id = pc.municipio_id
                       LEFT JOIN escolas    e ON e.id = pc.escola_id
                      WHERE pc.tutor_id = ? AND pc.ativo = 1
                      ORDER BY pc.criado_em ASC',
                    [$userId]
                );

                // Calcula idade a partir de data_nascimento
                foreach ($rows as &$r) {
                    $r['idade'] = null;
                    if (!empty($r['data_nascimento'])) {
                        try {
                            $birth = new DateTime((string) $r['data_nascimento']);
                            $today = new DateTime('today');
                            $r['idade'] = $today->diff($birth)->y;
                        } catch (\Throwable $t) {
                            $r['idade'] = null;
                        }
                    }
                }
                unset($r);

                // Fase 2 — S2.T1: badge de notificações não-lidas por perfil.
                // Permite ao tutor ver à entrada qual filho precisa de atenção
                // sem ter de activar cada perfil para descobrir.
                // Calcula em batch (1 query agregada) para evitar N+1.
                $alunoIds = [];
                foreach ($rows as $r) {
                    $uId = (int) ($r['usuario_id'] ?? 0);
                    if ($uId > 0) {
                        $alunoIds[] = $uId;
                    }
                }
                if ($alunoIds !== []) {
                    $ph = implode(',', array_fill(0, count($alunoIds), '?'));
                    $countsRaw = $db->fetchAllAssociative(
                        'SELECT destinatario_id AS aid, COUNT(*) AS qtd
                         FROM notificacoes
                         WHERE destinatario_id IN (' . $ph . ') AND lida = 0
                         GROUP BY destinatario_id',
                        $alunoIds
                    );
                    $countsMap = [];
                    foreach ($countsRaw as $c) {
                        $countsMap[(int) $c['aid']] = (int) $c['qtd'];
                    }
                    foreach ($rows as &$r2) {
                        $uId2 = (int) ($r2['usuario_id'] ?? 0);
                        $r2['notificacoes_nao_lidas'] = $uId2 > 0 ? ($countsMap[$uId2] ?? 0) : 0;
                    }
                    unset($r2);
                } else {
                    foreach ($rows as &$r3) {
                        $r3['notificacoes_nao_lidas'] = 0;
                    }
                    unset($r3);
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => ['perfis' => $rows],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // POST /api/v1/perfis-crianca — cria um perfil-criança para o tutor logado
        $group->post('', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                if ($userId <= 0) {
                    throw new Exception('Utilizador não autenticado');
                }
                if ($userType !== 'tutor' && $userType !== 'admin') {
                    throw new Exception('Apenas tutores podem criar perfis-criança');
                }

                $data = json_decode((string) $request->getBody(), true);
                if (!is_array($data)) {
                    throw new Exception('Body JSON inválido');
                }

                $nome = trim((string) ($data['nome'] ?? ''));
                $dataNasc = trim((string) ($data['data_nascimento'] ?? ''));
                $ciclo = (string) ($data['ciclo_escolar'] ?? '');
                $avatar = (string) ($data['avatar'] ?? '');

                if ($nome === '' || $dataNasc === '' || $ciclo === '' || $avatar === '') {
                    throw new Exception('Campos obrigatórios: nome, data_nascimento, ciclo_escolar, avatar');
                }
                if (!in_array($ciclo, ['1_ciclo', '2_ciclo', 'ambos'], true)) {
                    throw new Exception('Ciclo escolar inválido');
                }
                if (!in_array($avatar, ['boy_1', 'boy_2', 'girl_1', 'girl_2'], true)) {
                    throw new Exception('Avatar inválido');
                }

                // Data de nascimento: tem de ser uma data válida (formato YYYY-MM-DD)
                // e a criança tem de ter pelo menos 1 ano de idade (sem teto máximo).
                $birth = DateTime::createFromFormat('Y-m-d', $dataNasc);
                if (!$birth || $birth->format('Y-m-d') !== $dataNasc) {
                    throw new Exception('Data de nascimento inválida');
                }
                $limiteIdade = (new DateTime('today'))->modify('-1 year');
                if ($birth > $limiteIdade) {
                    throw new Exception('A criança deve ter pelo menos 1 ano de idade');
                }

                $municipioId = isset($data['municipio_id']) && $data['municipio_id'] !== '' ? (int) $data['municipio_id'] : null;
                $escolaId = isset($data['escola_id']) && $data['escola_id'] !== '' ? (int) $data['escola_id'] : null;
                $meioTransporte = isset($data['meio_transporte']) && $data['meio_transporte'] !== '' ? (string) $data['meio_transporte'] : null;
                if ($meioTransporte !== null && !in_array($meioTransporte, ['autocarro','metro','bicicleta','a_pe','comboio','particular'], true)) {
                    throw new Exception('Meio de transporte inválido');
                }
                $anoLetivoId = isset($data['ano_letivo_id']) && $data['ano_letivo_id'] !== '' ? (int) $data['ano_letivo_id'] : null;

                // Fase 2 — criação em transacção:
                //   1. Insere `perfis_crianca` (o perfil em si).
                //   2. Insere `usuarios` (tipo_usuario=aluno, tutor_id, email
                //      sintético `aluno-<6hex>@minipassageiros.local`,
                //      codigo_unico via CodigoUnicoHelper).
                //   3. Linka ambos (perfis_crianca.usuario_id, usuarios.perfil_crianca_origem_id).
                //
                // Resultado: a partir daqui o perfil-criança comporta-se como
                // "aluno-real" — professores podem atribuir-lhe atividades,
                // ele tem notificações próprias, preferências in-app próprias,
                // etc. O tutor entra através dele via `/perfis/abrir/<id>`.
                $sintetico = 'aluno-' . bin2hex(random_bytes(3)) . '@minipassageiros.local';
                $codigoAluno = \MiniPassageiros\Api\Helpers\CodigoUnicoHelper::gerarParaAlunoCrianca($db);

                $db->beginTransaction();
                try {
                    // 1. perfis_crianca
                    $row = [
                        'tutor_id' => $userId,
                        'nome' => $nome,
                        'data_nascimento' => $dataNasc,
                        'ciclo_escolar' => $ciclo,
                        'avatar' => $avatar,
                        'municipio_id' => $municipioId,
                        'escola_id' => $escolaId,
                        'meio_transporte' => $meioTransporte,
                        'ano_letivo_id' => $anoLetivoId,
                        'ativo' => 1,
                    ];
                    $db->insert('perfis_crianca', $row);
                    $newPerfilId = (int) $db->lastInsertId();

                    // 2. usuarios (aluno-real). Sem senha — login é só via tutor.
                    $alunoRow = [
                        'nome_completo' => $nome,
                        'email' => $sintetico,
                        'senha_hash' => '!', // marker — nunca aceitável para login
                        'tipo_usuario' => 'aluno',
                        'codigo_unico' => $codigoAluno,
                        'ano_letivo' => 'Aluno',
                        'escola_id' => $escolaId,
                        'ciclo_escolar' => $ciclo,
                        'ativo' => 1,
                        'tutor_id' => $userId,
                        'perfil_crianca_origem_id' => $newPerfilId,
                    ];
                    if ($anoLetivoId !== null) {
                        $alunoRow['ano_letivo_id'] = $anoLetivoId;
                    }
                    $db->insert('usuarios', $alunoRow);
                    $newAlunoId = (int) $db->lastInsertId();

                    // 3. linkar
                    $db->update('perfis_crianca', ['usuario_id' => $newAlunoId], ['id' => $newPerfilId]);

                    $db->commit();
                } catch (\Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                $perfil = $db->fetchAssociative('SELECT * FROM perfis_crianca WHERE id = ?', [$newPerfilId]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Perfil criado com sucesso',
                    'data' => ['perfil' => $perfil],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(201)->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // PUT /api/v1/perfis-crianca/{id} — edita perfil (apenas dono)
        $group->put('/{id:[0-9]+}', function ($request, $response, $args) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $perfilId = (int) ($args['id'] ?? 0);
                if ($userId <= 0 || $perfilId <= 0) {
                    throw new Exception('Parâmetros inválidos');
                }

                $perfil = $db->fetchAssociative(
                    'SELECT id, tutor_id FROM perfis_crianca WHERE id = ? AND ativo = 1',
                    [$perfilId]
                );
                if (!$perfil) {
                    throw new Exception('Perfil não encontrado');
                }
                if ((int) $perfil['tutor_id'] !== $userId) {
                    throw new Exception('Sem permissão para editar este perfil');
                }

                $data = json_decode((string) $request->getBody(), true);
                if (!is_array($data)) {
                    throw new Exception('Body JSON inválido');
                }

                $update = [];
                if (isset($data['nome']) && trim((string) $data['nome']) !== '') {
                    $update['nome'] = trim((string) $data['nome']);
                }
                if (isset($data['data_nascimento']) && trim((string) $data['data_nascimento']) !== '') {
                    $dn = trim((string) $data['data_nascimento']);
                    $birth = DateTime::createFromFormat('Y-m-d', $dn);
                    if (!$birth || $birth->format('Y-m-d') !== $dn) {
                        throw new Exception('Data de nascimento inválida');
                    }
                    $limiteIdade = (new DateTime('today'))->modify('-1 year');
                    if ($birth > $limiteIdade) {
                        throw new Exception('A criança deve ter pelo menos 1 ano de idade');
                    }
                    $update['data_nascimento'] = $dn;
                }
                // `ciclo_escolar` é IMUTÁVEL depois da criação. Mudá-lo invalida
                // atividades já atribuídas (cada professor leciona apenas um
                // ciclo) e progresso histórico, criando inconsistências graves.
                // Mesmo que um cliente envie o campo no PUT, ignoramos
                // silenciosamente — a UI já desabilita o select em modo
                // edição, isto é só defesa em profundidade.
                if (isset($data['avatar'])) {
                    $a = (string) $data['avatar'];
                    if (!in_array($a, ['boy_1', 'boy_2', 'girl_1', 'girl_2'], true)) {
                        throw new Exception('Avatar inválido');
                    }
                    $update['avatar'] = $a;
                }
                // Tratamento defensivo das 3 FKs nullable. O frontend envia `null`
                // (não `''`) quando o campo é deixado vazio — e `array_key_exists`
                // devolve true para null (ao contrário de `isset`). O `!== ''`
                // sozinho falhava em filtrar isso e caía em `(int) null = 0`,
                // que rebenta a FK (id 0 não existe em municipios/escolas/anos).
                // Tratamos null, '' e int<=0 todos como "limpar para NULL".
                if (array_key_exists('municipio_id', $data)) {
                    $mid = $data['municipio_id'];
                    $update['municipio_id'] = ($mid === null || $mid === '' || (int) $mid <= 0) ? null : (int) $mid;
                }
                if (array_key_exists('escola_id', $data)) {
                    $eid = $data['escola_id'];
                    $update['escola_id'] = ($eid === null || $eid === '' || (int) $eid <= 0) ? null : (int) $eid;
                }
                if (array_key_exists('meio_transporte', $data)) {
                    $mt = $data['meio_transporte'];
                    if ($mt !== null && $mt !== '' && !in_array($mt, ['autocarro','metro','bicicleta','a_pe','comboio','particular'], true)) {
                        throw new Exception('Meio de transporte inválido');
                    }
                    $update['meio_transporte'] = ($mt === '' || $mt === null) ? null : (string) $mt;
                }
                if (array_key_exists('ano_letivo_id', $data)) {
                    $aid = $data['ano_letivo_id'];
                    $update['ano_letivo_id'] = ($aid === null || $aid === '' || (int) $aid <= 0) ? null : (int) $aid;
                }

                if (empty($update)) {
                    throw new Exception('Nenhum campo válido para atualizar');
                }

                // Fase 2 — sincronizar campos partilhados com `usuarios`. Campos
                // como nome/escola/ciclo/ano_letivo influenciam as listagens
                // que professores vêem, logo têm de bater certo entre as
                // duas tabelas. Avatar/transporte/municipio ficam só em
                // perfis_crianca (não fazem sentido em usuarios).
                $perfilOriginal = $db->fetchAssociative(
                    'SELECT usuario_id FROM perfis_crianca WHERE id = ?',
                    [$perfilId]
                );
                $alunoIdSync = (int) ($perfilOriginal['usuario_id'] ?? 0);

                $db->beginTransaction();
                try {
                    $db->update('perfis_crianca', $update, ['id' => $perfilId]);

                    if ($alunoIdSync > 0) {
                        // Sync `usuarios` apenas dos campos editáveis (`ciclo_escolar`
                        // é imutável → ficou de fora; só viaja no INSERT da criação).
                        $sync = [];
                        if (isset($update['nome']))      $sync['nome_completo'] = $update['nome'];
                        if (isset($update['escola_id'])) $sync['escola_id']     = $update['escola_id'];
                        if (array_key_exists('ano_letivo_id', $update)) $sync['ano_letivo_id'] = $update['ano_letivo_id'];
                        if (!empty($sync)) {
                            $db->update('usuarios', $sync, ['id' => $alunoIdSync]);
                        }
                    }

                    $db->commit();
                } catch (\Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                $perfilAtualizado = $db->fetchAssociative('SELECT * FROM perfis_crianca WHERE id = ?', [$perfilId]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Perfil atualizado',
                    'data' => ['perfil' => $perfilAtualizado],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // DELETE /api/v1/perfis-crianca/{id} — soft-delete (ativo=0)
        $group->delete('/{id:[0-9]+}', function ($request, $response, $args) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $perfilId = (int) ($args['id'] ?? 0);
                if ($userId <= 0 || $perfilId <= 0) {
                    throw new Exception('Parâmetros inválidos');
                }

                $perfil = $db->fetchAssociative(
                    'SELECT id, tutor_id, usuario_id FROM perfis_crianca WHERE id = ?',
                    [$perfilId]
                );
                if (!$perfil) {
                    throw new Exception('Perfil não encontrado');
                }
                if ((int) $perfil['tutor_id'] !== $userId) {
                    throw new Exception('Sem permissão para remover este perfil');
                }

                // Fase 2 — soft-delete espelhado em ambas as tabelas. O aluno-real
                // (`usuarios`) também fica `ativo=0` para deixar de aparecer em
                // listagens de professores, deixar de ser destino de notificações
                // e o token deste aluno deixar de ser aceitável (middleware
                // valida `ativo`). Mantemos a linha (hard-delete partiria
                // FKs históricas de respostas/atividades_atribuidas).
                $alunoIdDel = (int) ($perfil['usuario_id'] ?? 0);

                $db->beginTransaction();
                try {
                    $db->update('perfis_crianca', ['ativo' => 0], ['id' => $perfilId]);
                    if ($alunoIdDel > 0) {
                        $db->update('usuarios', ['ativo' => 0], ['id' => $alunoIdDel]);
                    }
                    $db->commit();
                } catch (\Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Perfil removido',
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // POST /api/v1/perfis-crianca/{id}/ativar
        // Define este perfil como o "perfil ativo" do tutor: re-emite o JWT com
        // perfil_ativo_id setado e atualiza ultimo_login_em do perfil.
        $group->post('/{id:[0-9]+}/ativar', function ($request, $response, $args) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userEmail = (string) ($request->getAttribute('user_email') ?? '');
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                $perfilId = (int) ($args['id'] ?? 0);
                if ($userId <= 0 || $perfilId <= 0) {
                    throw new Exception('Parâmetros inválidos');
                }
                if ($userType !== 'tutor' && $userType !== 'admin') {
                    throw new Exception('Apenas tutores podem ativar perfis-criança');
                }

                $perfil = $db->fetchAssociative(
                    'SELECT id, tutor_id, ativo, usuario_id FROM perfis_crianca WHERE id = ?',
                    [$perfilId]
                );
                if (!$perfil || (int) $perfil['ativo'] !== 1) {
                    throw new Exception('Perfil não encontrado');
                }
                if ((int) $perfil['tutor_id'] !== $userId) {
                    throw new Exception('Sem permissão para ativar este perfil');
                }

                $db->update('perfis_crianca', ['ultimo_login_em' => date('Y-m-d H:i:s')], ['id' => $perfilId]);

                // Fase 2 — o JWT emitido representa o **aluno-real** (linha
                // em `usuarios` apontada por perfis_crianca.usuario_id), com:
                //   - `user_id` = ID do aluno (= o que vai a destinatario_id
                //     de notificações, queries de respostas/atribuições)
                //   - `gerido_por_tutor_id` = ID do tutor que activou (para
                //     o `/auth/me` conseguir anexar `user._tutor`)
                //   - `perfil_ativo_id` = ID do perfis_crianca (mantido por
                //     compatibilidade com Fase 1; pode ser removido depois)
                //
                // Se o perfil ainda não tem `usuario_id` (= legado pre-Fase 2),
                // dá erro pedindo importação — não há mais fallback Fase 1.
                $alunoId = (int) ($perfil['usuario_id'] ?? 0);
                if ($alunoId <= 0) {
                    throw new Exception(
                        'Este perfil foi criado antes da migração para a Fase 2 e '
                      . 'precisa de ser importado primeiro. Usa POST /api/v1/perfis-crianca/'
                      . $perfilId . '/importar.'
                    );
                }

                $aluno = $db->fetchAssociative(
                    'SELECT id, nome_completo, email, tipo_usuario, codigo_unico, escola_id, ativo
                     FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1',
                    [$alunoId]
                );
                if (!$aluno) {
                    throw new Exception('Aluno-real associado ao perfil não foi encontrado ou está inactivo');
                }

                $jwt = new \MiniPassageiros\Api\Auth\JWTService();
                $newToken = $jwt->generateToken(array_merge((array) $aluno, [
                    'gerido_por_tutor_id' => $userId,
                    'perfil_ativo_id' => $perfilId,
                ]));

                $perfilFull = $db->fetchAssociative('SELECT * FROM perfis_crianca WHERE id = ?', [$perfilId]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Perfil ativo atualizado',
                    'data' => [
                        'token' => $newToken,
                        'perfil' => $perfilFull,
                    ],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // ====================================================================
        // S3.T2 — IMPORTAÇÃO DE VÍNCULOS ÓRFÃOS
        // --------------------------------------------------------------------
        // Perfis-criança criados na Fase 1 (antes da migração da Fase 2) não
        // têm `usuario_id` preenchido — ou seja, não existe a respectiva linha
        // em `usuarios` que os torna "alunos-reais". Esses perfis estão
        // funcionalmente quebrados no novo modelo: não podem ser activados,
        // não recebem atividades de professores, não têm notificações.
        //
        // Em vez de migrar tudo em batch num script, optámos por **importação
        // on-demand**: a UI de /perfis detecta órfãos e mostra um aviso com
        // botão "Importar". Cada clique chama `POST .../{id}/importar`, que
        // cria o `usuarios` e linka — exactamente como faz o POST normal de
        // criação, mas a partir de uma linha já existente em `perfis_crianca`.
        // ====================================================================

        // GET /api/v1/perfis-crianca/orfaos
        // Devolve a lista de perfis-criança do tutor que ainda NÃO têm
        // `usuario_id`. Usada pelo banner da página /perfis.
        $group->get('/orfaos', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                if ($userId <= 0) {
                    throw new Exception('Utilizador não autenticado');
                }
                if ($userType !== 'tutor' && $userType !== 'admin') {
                    throw new Exception('Apenas tutores podem importar perfis-criança');
                }

                $rows = $db->fetchAllAssociative(
                    'SELECT id, nome, avatar, ciclo_escolar, data_nascimento
                       FROM perfis_crianca
                      WHERE tutor_id = ? AND ativo = 1
                        AND (usuario_id IS NULL OR usuario_id = 0)
                      ORDER BY criado_em ASC',
                    [$userId]
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => [
                        'perfis' => $rows,
                        'total' => count($rows),
                    ],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // POST /api/v1/perfis-crianca/{id}/importar
        // Cria a linha em `usuarios` correspondente ao perfil-criança legado
        // e linka-a. Idempotente: se o perfil já tem `usuario_id`, devolve 200
        // sem fazer nada (para a UI poder simplesmente retry-tear).
        $group->post('/{id:[0-9]+}/importar', function ($request, $response, array $args) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                $perfilId = (int) ($args['id'] ?? 0);
                if ($userId <= 0) {
                    throw new Exception('Utilizador não autenticado');
                }
                if ($userType !== 'tutor' && $userType !== 'admin') {
                    throw new Exception('Apenas tutores podem importar perfis-criança');
                }
                if ($perfilId <= 0) {
                    throw new Exception('ID inválido');
                }

                $perfil = $db->fetchAssociative(
                    'SELECT * FROM perfis_crianca WHERE id = ? LIMIT 1',
                    [$perfilId]
                );
                if (!$perfil) {
                    throw new Exception('Perfil não encontrado');
                }
                if ((int) $perfil['tutor_id'] !== $userId && $userType !== 'admin') {
                    throw new Exception('Sem permissão para importar este perfil');
                }

                // Idempotência — já importado → ok.
                $existeAlunoId = (int) ($perfil['usuario_id'] ?? 0);
                if ($existeAlunoId > 0) {
                    $response->getBody()->write(json_encode([
                        'success' => true,
                        'message' => 'Perfil já estava importado',
                        'data' => [
                            'perfil_id' => $perfilId,
                            'usuario_id' => $existeAlunoId,
                            'ja_importado' => true,
                        ],
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withHeader('Content-Type', 'application/json');
                }

                // Tutor-pai (precisamos do id real, mesmo quando o admin importa
                // em nome de outro tutor — tutor_id do perfil é a verdade).
                $tutorIdReal = (int) $perfil['tutor_id'];

                $sintetico = 'aluno-' . bin2hex(random_bytes(3)) . '@minipassageiros.local';
                $codigoAluno = \MiniPassageiros\Api\Helpers\CodigoUnicoHelper::gerarParaAlunoCrianca($db);

                $db->beginTransaction();
                try {
                    $alunoRow = [
                        'nome_completo' => (string) $perfil['nome'],
                        'email' => $sintetico,
                        'senha_hash' => '!',
                        'tipo_usuario' => 'aluno',
                        'codigo_unico' => $codigoAluno,
                        'ano_letivo' => 'Aluno',
                        'escola_id' => $perfil['escola_id'] ?? null,
                        'ciclo_escolar' => $perfil['ciclo_escolar'] ?? null,
                        'ativo' => 1,
                        'tutor_id' => $tutorIdReal,
                        'perfil_crianca_origem_id' => $perfilId,
                    ];
                    if (!empty($perfil['ano_letivo_id'])) {
                        $alunoRow['ano_letivo_id'] = $perfil['ano_letivo_id'];
                    }
                    $db->insert('usuarios', $alunoRow);
                    $newAlunoId = (int) $db->lastInsertId();

                    $db->update('perfis_crianca', ['usuario_id' => $newAlunoId], ['id' => $perfilId]);

                    $db->commit();
                } catch (\Throwable $e) {
                    $db->rollBack();
                    throw $e;
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Perfil importado com sucesso',
                    'data' => [
                        'perfil_id' => $perfilId,
                        'usuario_id' => $newAlunoId,
                        'ja_importado' => false,
                    ],
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(201)->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });
    });

    // ============================================
    // 2.1d. APOIO AO MODAL DE CRIAR PERFIL — municípios e escolas
    // ============================================

    // GET /api/v1/municipios — lista municípios (apoio ao dropdown do modal)
    $group->get('/municipios', function ($request, $response) use ($db) {
        try {
            $rows = $db->fetchAllAssociative('SELECT id, nome, uf FROM municipios ORDER BY nome ASC');
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => ['municipios' => $rows],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            $response->getBody()->write(json_encode([
                'error' => true,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
    });

    // GET /api/v1/escolas?municipio_id=N — lista escolas filtradas por município
    $group->get('/escolas', function ($request, $response) use ($db) {
        try {
            $params = $request->getQueryParams();
            $munId = isset($params['municipio_id']) ? (int) $params['municipio_id'] : 0;

            if ($munId > 0) {
                $rows = $db->fetchAllAssociative(
                    'SELECT id, nome, municipio_id, codigo_escola FROM escolas WHERE municipio_id = ? ORDER BY nome ASC',
                    [$munId]
                );
            } else {
                $rows = $db->fetchAllAssociative(
                    'SELECT id, nome, municipio_id, codigo_escola FROM escolas ORDER BY nome ASC LIMIT 200'
                );
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => ['escolas' => $rows],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            $response->getBody()->write(json_encode([
                'error' => true,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }
    });

    // ============================================
    // 2.1b. PROGRESSÃO AUTOMÁTICA DE ANO LETIVO (/aluno/progressao)
    //
    // GET  /aluno/progressao/estado     → fotografia para o modal anual
    // POST /aluno/progressao/confirmar  → aplica a progressão (idempotente)
    //
    // Toda a escrita passa pelo ProgressaoAnoService — único writer de
    // usuarios.ano_letivo/ano_letivo_id neste fluxo. Ver §6 do plano para
    // as 8 camadas de defesa (ciclo cliente vs servidor, janela, lock,
    // FOR UPDATE, short-circuit, UNIQUE(usuario_id, ciclo), idempotência).
    // ============================================

    $group->group('/aluno/progressao', function (RouteCollectorProxy $group) use ($db) {

        // GET /aluno/progressao/estado
        $group->get('/estado', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));

                if ($userType !== 'aluno') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Apenas alunos podem consultar a progressão.',
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }

                $estado = \MiniPassageiros\Api\Helpers\ProgressaoAnoHelper::precisaConfirmar($db, $userId);
                $anos = \MiniPassageiros\Api\Helpers\ProgressaoAnoHelper::listarAnosLetivosAtivos($db);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => array_merge($estado, [
                        'anos_letivos' => $anos,
                    ]),
                ], JSON_UNESCAPED_UNICODE));
            } catch (\Throwable $e) {
                error_log('[GET /aluno/progressao/estado] ' . $e->getMessage());
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Falha ao obter estado da progressão.',
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /aluno/progressao/confirmar
        $group->post('/confirmar', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));

                if ($userType !== 'aluno') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Apenas alunos podem confirmar a progressão.',
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }

                $body = json_decode((string) $request->getBody(), true);
                if (!is_array($body)) {
                    $body = [];
                }

                $anoLetivoId = isset($body['ano_letivo_id']) ? (int) $body['ano_letivo_id'] : 0;
                $cicloCliente = isset($body['ciclo']) ? trim((string) $body['ciclo']) : '';
                $requestId = isset($body['request_id']) ? substr((string) $body['request_id'], 0, 36) : null;
                $curriculoAdaptado = null;
                if (array_key_exists('curriculo_adaptado', $body) && $body['curriculo_adaptado'] !== null) {
                    $curriculoAdaptado = (bool) $body['curriculo_adaptado'];
                }

                $serverParams = $request->getServerParams();
                $ip = (string) ($serverParams['REMOTE_ADDR'] ?? '');
                $userAgent = $request->getHeaderLine('User-Agent');

                $service = new \MiniPassageiros\Api\Services\ProgressaoAnoService($db);
                $resultado = $service->confirmar($userId, $anoLetivoId, $cicloCliente, [
                    'origem' => 'aluno',
                    'motivo' => 'progressao_automatica',
                    'ip' => $ip !== '' ? $ip : null,
                    'user_agent' => $userAgent !== '' ? $userAgent : null,
                    'request_id' => $requestId,
                    'curriculo_adaptado' => $curriculoAdaptado,
                ]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => $resultado,
                ], JSON_UNESCAPED_UNICODE));
            } catch (\DomainException $e) {
                $code = $e->getCode();
                if ($code < 400 || $code > 599) {
                    $code = 422;
                }
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'code' => $e->getMessage(),
                    'message' => 'Não foi possível confirmar a progressão: ' . $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus($code)->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $e) {
                error_log('[POST /aluno/progressao/confirmar] ' . $e->getMessage());
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno ao confirmar a progressão.',
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            return $response->withHeader('Content-Type', 'application/json');
        });
    });

    // ============================================
    // 2.2. VÍNCULOS TUTOR/APRENDIZ (/vinculos)
    // ============================================
    
    $group->group('/vinculos', function (RouteCollectorProxy $group) use ($db, $twig) {
        
        // GET /vinculos/professores - Lista os professores vinculados a um aluno
        $group->get('/professores', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'aluno') {
                    throw new Exception('Acesso negado: apenas alunos podem listar professores vinculados');
                }
                
                $vinculos = $db->fetchAllAssociative(
                    'SELECT v.*, u.nome_completo, u.email, u.codigo_unico 
                     FROM vinculos_tutor_aprendiz v
                     JOIN usuarios u ON v.professor_id = u.id
                     WHERE v.aluno_id = ? AND v.status = "ativo"
                     ORDER BY v.created_at DESC',
                    [$userId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Professores vinculados obtidos com sucesso!',
                    'data' => $vinculos
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /vinculos/meus-professores - Lista os professores com todas as informações detalhadas
        $group->get('/meus-professores', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if (!$userId) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Utilizador não autenticado'
                    ]));
                    return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
                }
                
                // Normalizar o tipo de usuário para lowercase para comparação
                $userTypeNormalized = strtolower(trim((string)$userType));
                
                if ($userTypeNormalized !== 'aluno') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Acesso negado: apenas alunos podem acessar esta rota',
                        'debug' => [
                            'user_type_recebido' => $userType,
                            'user_type_normalizado' => $userTypeNormalized,
                            'user_id' => $userId
                        ]
                    ]));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }
                
                $professores = $db->fetchAllAssociative(
                    'SELECT
                        d.id AS materia_id,
                        u_prof.nome_completo AS nome_professor,
                        e.nome AS nome_escola,
                        COALESCE(pa.status, \'add\') AS status,
                        d.cor AS cor_nome_materia,
                        d.cor AS cor_nome_professor,
                        d.cor AS cor_fundo_icone,
                        d.cor AS cor_texto_botoes_convite,
                        d.cor_background AS cor_background_texto_botoes_convite,
                        d.cor_borda AS cor_borda,
                        d.cor_background AS cor_ao_redor_foto,
                        d.cor_background AS cor_ao_redor_nome,
                        u_prof.foto_perfil AS foto
                    FROM disciplinas d
                    LEFT JOIN professor_aluno pa 
                        ON pa.id_materia = d.id 
                       AND pa.id_aluno = ?
                    LEFT JOIN usuarios u_prof 
                        ON pa.id_professor = u_prof.id
                    LEFT JOIN escolas e 
                        ON u_prof.escola_id = e.id
                    ORDER BY d.id',
                    [$userId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Meus professores obtidos com sucesso!',
                    'data' => $professores
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                    'code' => 500
                ]));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno do servidor: ' . $e->getMessage(),
                    'code' => 500
                ]));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /vinculos/vincular-professor - Envia convite (pendente) para professor por disciplina
        $group->post('/vincular-professor', function ($request, $response) use ($db, $twig) {
            try {
                // Garantir que a resposta sempre será JSON
                $response = $response->withHeader('Content-Type', 'application/json');
                
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                $bodyContent = $request->getBody()->getContents();
                $data = json_decode($bodyContent, true);
                
                // Validar se o JSON foi decodificado corretamente
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'JSON inválido: ' . json_last_error_msg()
                    ]));
                    return $response->withStatus(400);
                }
                
                if (!$userId) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Utilizador não autenticado'
                    ]));
                    return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
                }
                
                // Normalizar o tipo de usuário para lowercase para comparação
                $userTypeNormalized = strtolower(trim((string)$userType));
                
                if ($userTypeNormalized !== 'aluno') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Acesso negado: apenas alunos podem vincular professores'
                    ]));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }
                
                // Validar campos obrigatórios
                if (empty($data['codigo_unico'])) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Código único do professor é obrigatório'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                if (!isset($data['materia_id']) || $data['materia_id'] === null || $data['materia_id'] === '') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'ID da matéria/disciplina é obrigatório'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Converter para inteiro para garantir tipo correto (aceita 0 como valor válido)
                $materiaId = (int)$data['materia_id'];
                
                // Buscar professor pelo código único
                $professor = $db->fetchAssociative(
                    'SELECT id, nome_completo, email, tipo_usuario, ativo FROM usuarios WHERE codigo_unico = ?',
                    [$data['codigo_unico']]
                );
                
                if (!$professor) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Professor não encontrado com este código único'
                    ]));
                    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
                }
                
                // Validar se é realmente um professor
                if ($professor['tipo_usuario'] !== 'professor') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'O código informado não pertence a um professor'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Validar se o professor está ativo
                if (!$professor['ativo']) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Professor inativo'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Validar se a disciplina existe
                $disciplina = $db->fetchAssociative(
                    'SELECT id, nome FROM disciplinas WHERE id = ?',
                    [$materiaId]
                );
                
                if (!$disciplina) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Disciplina não encontrada'
                    ]));
                    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
                }
                
                // Verificar se o professor ensina esta disciplina
                // Primeiro, verifica se já existe algum vínculo deste professor com esta disciplina
                // (isso indica que o professor já foi vinculado a esta disciplina antes)
                $vinculoAnterior = $db->fetchAssociative(
                    'SELECT id_interacao FROM professor_aluno 
                     WHERE id_professor = ? AND id_materia = ? 
                     LIMIT 1',
                    [$professor['id'], $materiaId]
                );
                
                $professorEnsinaDisciplina = false;
                
                if ($vinculoAnterior) {
                    // Se já existe vínculo anterior, assume que o professor ensina
                    $professorEnsinaDisciplina = true;
                } else {
                    // Verifica disciplinas no perfil: pode haver VÁRIAS linhas em perfis_professores
                    // (uma disciplina por linha + ano letivo). fetchAssociative só lia uma linha e falhava nas outras matérias.
                    $perfisProfessor = $db->fetchAllAssociative(
                        'SELECT disciplinas_ensinadas FROM perfis_professores WHERE usuario_id = ?',
                        [$professor['id']]
                    );
                    foreach ($perfisProfessor as $perfilProfessor) {
                        if (!isset($perfilProfessor['disciplinas_ensinadas']) || $perfilProfessor['disciplinas_ensinadas'] === null) {
                            continue;
                        }
                        // IMPORTANTE: não usar empty() — empty("0") é true, mas 0 é disciplina válida.
                        $disciplinasEnsinadasStr = trim((string) $perfilProfessor['disciplinas_ensinadas']);
                        if ($disciplinasEnsinadasStr === '') {
                            continue;
                        }
                        $disciplinasEnsinadas = explode(',', $disciplinasEnsinadasStr);
                        foreach ($disciplinasEnsinadas as $disciplinaEnsinada) {
                            $disciplinaEnsinada = trim((string) $disciplinaEnsinada);
                            if ($disciplinaEnsinada === '') {
                                continue;
                            }
                            if (is_numeric($disciplinaEnsinada) && (int) $disciplinaEnsinada === $materiaId) {
                                $professorEnsinaDisciplina = true;
                                break 2;
                            }
                            if (strcasecmp($disciplinaEnsinada, $disciplina['nome']) === 0) {
                                $professorEnsinaDisciplina = true;
                                break 2;
                            }
                        }
                    }
                }
                
                if (!$professorEnsinaDisciplina) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Este professor não ensina a disciplina "' . $disciplina['nome'] . '" (ID: ' . $materiaId . '). Verifique se o professor está correto ou se ele já foi vinculado a esta disciplina anteriormente.'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Verificar se o aluno já está conectado a esta disciplina (com qualquer professor)
                $vinculoDisciplinaExistente = $db->fetchAssociative(
                    'SELECT id_interacao, status, id_professor FROM professor_aluno 
                     WHERE id_materia = ? AND id_aluno = ? AND status = ?',
                    [$materiaId, $userId, 'connected']
                );
                
                if ($vinculoDisciplinaExistente) {
                    // Buscar nome do professor atual para a mensagem
                    $professorAtual = $db->fetchAssociative(
                        'SELECT nome_completo FROM usuarios WHERE id = ?',
                        [$vinculoDisciplinaExistente['id_professor']]
                    );
                    
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Já está associado a esta disciplina com o professor ' . ($professorAtual['nome_completo'] ?? 'outro professor')
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Verificar se já existe vínculo com este professor específico para esta disciplina
                $vinculoProfessorExistente = $db->fetchAssociative(
                    'SELECT id_interacao, status FROM professor_aluno 
                     WHERE id_professor = ? AND id_materia = ? AND id_aluno = ?',
                    [$professor['id'], $materiaId, $userId]
                );
                
                if ($vinculoProfessorExistente) {
                    if ($vinculoProfessorExistente['status'] === 'connected') {
                        $response->getBody()->write(json_encode([
                            'error' => true,
                            'message' => 'Já existe um vínculo conectado com este professor para esta disciplina'
                        ]));
                        return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                    } else {
                        // Atualizar status para pendente (convite enviado pelo aluno → professor precisa aceitar)
                        $db->update(
                            'professor_aluno',
                            ['status' => 'pending_enviado'],
                            ['id_interacao' => $vinculoProfessorExistente['id_interacao']]
                        );
                        
                        $idInteracao = (int) $vinculoProfessorExistente['id_interacao'];
                    }
                } else {
                    // Criar novo vínculo pendente
                    $db->insert('professor_aluno', [
                        'id_professor' => $professor['id'],
                        'id_materia' => $materiaId,
                        'id_aluno' => $userId,
                        'status' => 'pending_enviado'
                    ]);
                    $idInteracao = (int) $db->lastInsertId();
                }

                // Invalidar convites anteriores desta tríade (aluno↔professor↔disciplina) para evitar e-mails antigos válidos.
                // Arquiva notificações pendentes antigas.
                try {
                    $db->executeStatement(
                        "UPDATE notificacoes
                         SET arquivada_em = NOW()
                         WHERE destinatario_id = ?
                           AND remetente_id = ?
                           AND tipo_notificacao = 'convite_professor_aluno'
                           AND entidade_tipo = 'professor_aluno'
                           AND entidade_id = ?
                           AND arquivada_em IS NULL",
                        [(int) $professor['id'], (int) $userId, (int) $idInteracao]
                    );
                } catch (\Throwable $e) {
                }

                // Criar notificação (in-app + e-mail conforme preferências do professor)
                $tokenConvite = bin2hex(random_bytes(16));
                $expiresAt = (new \DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
                $dadosExtra = [
                    'token' => $tokenConvite,
                    'expires_at' => $expiresAt,
                    'professor_id' => (int) $professor['id'],
                    'aluno_id' => (int) $userId,
                    'materia_id' => (int) $materiaId,
                    'id_interacao' => (int) $idInteracao,
                ];

                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                // Para professores (sem `tutor_id`) lê as próprias preferências — comportamento idêntico.
                $tipoConvite = 'convite_professor_aluno';
                $plat = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $professor['id'], $tipoConvite);
                $mail = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $professor['id'], $tipoConvite);

                $linkAceitar = '/api/v1/vinculos/convite-professor/aceitar?token=' . urlencode($tokenConvite);
                $msg = 'Novo convite de vínculo: ' . $disciplina['nome'];

                if ($plat) {
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                        'destinatario_id' => (int) $professor['id'],
                        'remetente_id' => (int) $userId,
                        'tipo_notificacao' => $tipoConvite,
                        'mensagem' => $msg,
                        'link_relacionado' => $linkAceitar,
                        'entidade_tipo' => 'professor_aluno',
                        'entidade_id' => (int) $idInteracao,
                        'dados_extra' => json_encode($dadosExtra, JSON_UNESCAPED_UNICODE),
                    ]);
                } elseif ($mail) {
                    // E-mail sintético com link tokenizado; se o aluno cancelar, a notificação será arquivada e o token rejeitado.
                    (new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig))->enviarEmailComLinhaSintetica((int) $professor['id'], [
                        'tipo_notificacao' => $tipoConvite,
                        'mensagem' => $msg,
                        'link_relacionado' => $linkAceitar,
                        'remetente_id' => (int) $userId,
                        'dados_extra' => $dadosExtra,
                    ]);
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite enviado. Aguardando aceitação do professor.',
                    'data' => [
                        'professor' => $professor['nome_completo'],
                        'disciplina' => $disciplina['nome']
                    ]
                ]));
                return $response;
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine()
                ]));
                return $response->withStatus(500);
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno do servidor: ' . $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'code' => 500
                ]));
                return $response->withStatus(500);
            }
        });
        
        // DELETE /vinculos/desconectar-professor - Desconecta um professor de uma disciplina
        $group->delete('/desconectar-professor', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (!$userId) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Utilizador não autenticado'
                    ]));
                    return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
                }
                
                // Normalizar o tipo de usuário para lowercase para comparação
                $userTypeNormalized = strtolower(trim((string)$userType));
                
                if ($userTypeNormalized !== 'aluno') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Acesso negado: apenas alunos podem desconectar professores'
                    ]));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }
                
                // Validar campo obrigatório (aceita 0 como valor válido)
                if (!isset($data['materia_id']) || $data['materia_id'] === null || $data['materia_id'] === '') {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'ID da matéria/disciplina é obrigatório'
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }
                
                // Converter para inteiro para garantir tipo correto
                $materiaId = (int)$data['materia_id'];
                
                // Validar se a disciplina existe
                $disciplina = $db->fetchAssociative(
                    'SELECT id, nome FROM disciplinas WHERE id = ?',
                    [$materiaId]
                );
                
                if (!$disciplina) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Disciplina não encontrada'
                    ]));
                    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
                }
                
                // Verificar se existe vínculo conectado para esta disciplina
                $vinculo = $db->fetchAssociative(
                    'SELECT id_interacao, id_professor, status FROM professor_aluno 
                     WHERE id_materia = ? AND id_aluno = ? AND status = ?',
                    [$materiaId, $userId, 'connected']
                );
                
                if (!$vinculo) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Não existe vínculo conectado com esta disciplina'
                    ]));
                    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
                }
                
                // Buscar nome do professor para a mensagem
                $professor = $db->fetchAssociative(
                    'SELECT nome_completo FROM usuarios WHERE id = ?',
                    [$vinculo['id_professor']]
                );
                
                // Remover o vínculo (deletar o registro)
                $db->delete('professor_aluno', [
                    'id_interacao' => $vinculo['id_interacao']
                ]);
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Professor desconectado com sucesso!',
                    'data' => [
                        'professor' => $professor['nome_completo'] ?? 'Professor',
                        'disciplina' => $disciplina['nome']
                    ]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno do servidor: ' . $e->getMessage(),
                    'code' => 500
                ]));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /vinculos/alunos - Lista os alunos vinculados a um professor (+ escola, ano letivo, disciplinas em comum via professor_aluno)
        // Jun 2026: se o vínculo aponta a um tutor, expande para os filhos (usuarios aluno com tutor_id).
        $group->get('/alunos', function ($request, $response) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = (string) ($request->getAttribute('user_type') ?? '');

                if ($userType !== 'professor' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas professores podem listar alunos vinculados');
                }

                $vincRows = $db->fetchAllAssociative(
                    'SELECT v.id,
                            v.professor_id,
                            v.aluno_id,
                            v.status,
                            v.created_at,
                            v.updated_at,
                            LOWER(TRIM(u.tipo_usuario)) AS tipo_usuario
                     FROM vinculos_tutor_aprendiz v
                     INNER JOIN usuarios u ON v.aluno_id = u.id
                     WHERE v.professor_id = ? AND v.status = \'ativo\'',
                    [$userId]
                );

                /** @var array<int, array<string, mixed>> $alunoMeta aluno_id => metadados do vínculo */
                $alunoMeta = [];
                foreach ($vincRows as $vr) {
                    $tipo = (string) ($vr['tipo_usuario'] ?? '');
                    $linkedId = (int) ($vr['aluno_id'] ?? 0);
                    if ($linkedId <= 0) {
                        continue;
                    }
                    $meta = [
                        'id' => (int) ($vr['id'] ?? 0),
                        'professor_id' => (int) ($vr['professor_id'] ?? 0),
                        'status' => (string) ($vr['status'] ?? 'ativo'),
                        'created_at' => $vr['created_at'] ?? null,
                        'updated_at' => $vr['updated_at'] ?? null,
                    ];

                    if ($tipo === 'aluno') {
                        if (!isset($alunoMeta[$linkedId])) {
                            $alunoMeta[$linkedId] = $meta;
                        }
                        continue;
                    }

                    if ($tipo === 'tutor') {
                        try {
                            $filhos = $db->fetchFirstColumn(
                                'SELECT id FROM usuarios
                                 WHERE tutor_id = ? AND tipo_usuario = \'aluno\' AND ativo = 1
                                 ORDER BY nome_completo ASC',
                                [$linkedId]
                            );
                        } catch (\Throwable $e) {
                            $filhos = [];
                        }
                        foreach ($filhos as $fid) {
                            $aid = (int) $fid;
                            if ($aid > 0 && !isset($alunoMeta[$aid])) {
                                $alunoMeta[$aid] = $meta;
                            }
                        }
                    }
                }

                $vinculos = [];
                if ($alunoMeta !== []) {
                    $alunoIds = array_keys($alunoMeta);
                    $placeholders = implode(',', array_fill(0, count($alunoIds), '?'));
                    $params = array_merge([$userId], $alunoIds);

                    $rows = $db->fetchAllAssociative(
                        'SELECT u.id AS aluno_id,
                                u.nome_completo,
                                u.email,
                                u.codigo_unico,
                                u.ano_letivo AS ano_letivo_texto,
                                e.nome AS escola_nome,
                                GROUP_CONCAT(
                                    DISTINCT CONCAT(ds.nome, CHAR(9), IFNULL(ds.cor, \'#94a3b8\'))
                                    ORDER BY ds.nome SEPARATOR \'||\'
                                ) AS disciplinas_raw
                         FROM usuarios u
                         LEFT JOIN escolas e ON u.escola_id = e.id
                         LEFT JOIN (
                            SELECT pa.id_professor AS professor_id, pa.id_aluno AS aluno_id, d.nome, d.cor
                            FROM professor_aluno pa
                            INNER JOIN disciplinas d ON d.id = pa.id_materia
                            WHERE pa.status = \'connected\'
                         ) ds ON ds.professor_id = ? AND ds.aluno_id = u.id
                         WHERE u.id IN (' . $placeholders . ')
                           AND u.tipo_usuario = \'aluno\'
                         GROUP BY u.id,
                                  u.nome_completo,
                                  u.email,
                                  u.codigo_unico,
                                  u.ano_letivo,
                                  e.nome
                         ORDER BY u.nome_completo ASC',
                        $params
                    );

                    foreach ($rows as $row) {
                        $aid = (int) ($row['aluno_id'] ?? 0);
                        if ($aid <= 0 || !isset($alunoMeta[$aid])) {
                            continue;
                        }
                        $disciplinas = [];
                        $raw = $row['disciplinas_raw'] ?? '';
                        if ($raw !== null && $raw !== '') {
                            foreach (explode('||', (string) $raw) as $chunk) {
                                if ($chunk === '') {
                                    continue;
                                }
                                $parts = explode("\t", $chunk, 2);
                                $disciplinas[] = [
                                    'nome' => $parts[0] ?? '',
                                    'cor' => $parts[1] ?? '#64748b',
                                ];
                            }
                        }
                        unset($row['disciplinas_raw']);
                        $meta = $alunoMeta[$aid];
                        $vinculos[] = array_merge($meta, [
                            'aluno_id' => $aid,
                            'nome_completo' => (string) ($row['nome_completo'] ?? ''),
                            'email' => (string) ($row['email'] ?? ''),
                            'codigo_unico' => (string) ($row['codigo_unico'] ?? ''),
                            'ano_letivo_texto' => (string) ($row['ano_letivo_texto'] ?? ''),
                            'escola_nome' => (string) ($row['escola_nome'] ?? ''),
                            'disciplinas' => $disciplinas,
                        ]);
                    }
                }

                /** Anos letivos do perfil do professor → anos em que leciona (catálogo). */
                $refinarAnos = [];
                try {
                    $refinarAnosRows = $db->fetchAllAssociative(
                        'SELECT DISTINCT al.id, al.nome
                         FROM perfis_professores pp
                         INNER JOIN anos_letivos al ON al.id = pp.ano_letivo
                         WHERE pp.usuario_id = ?
                         ORDER BY al.nome ASC',
                        [$userId]
                    );
                    foreach ($refinarAnosRows as $ra) {
                        $refinarAnos[] = [
                            'id' => (int) ($ra['id'] ?? 0),
                            'nome' => (string) ($ra['nome'] ?? ''),
                        ];
                    }
                } catch (\Throwable $e) {
                    $refinarAnos = [];
                }

                $refinarDisciplinas = \MiniPassageiros\Api\Helpers\ProfessorRefinarDisciplinasHelper::fetchRefinarDisciplinas(
                    $db,
                    (int) $userId
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Alunos vinculados obtidos com sucesso!',
                    'data' => $vinculos,
                    'refinar_anos' => $refinarAnos,
                    'refinar_disciplinas' => $refinarDisciplinas,
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /vinculos/solicitar - Envia um pedido de vínculo a outro usuário
        $group->post('/solicitar', function ($request, $response) use ($db, $twig) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['codigo_unico'])) {
                    throw new Exception('Código único do utilizador é obrigatório');
                }
                
                // Buscar usuário pelo código único
                $targetUser = $db->fetchAssociative(
                    'SELECT id, nome_completo, email, tipo_usuario, COALESCE(preferencias_json, "") AS preferencias_json FROM usuarios WHERE codigo_unico = ?',
                    [$data['codigo_unico']]
                );
                
                if (!$targetUser) {
                    throw new Exception('Utilizador não encontrado com este código');
                }
                
                // Validar tipo de usuário para vínculo
                if ($userType === 'professor' && $targetUser['tipo_usuario'] !== 'aluno') {
                    throw new Exception('Professores só podem solicitar vínculo com alunos');
                }
                
                if ($userType === 'aluno' && $targetUser['tipo_usuario'] !== 'professor') {
                    throw new Exception('Alunos só podem solicitar vínculo com professores');
                }
                
                // Verificar se já existe vínculo
                $existingVinculo = $db->fetchAssociative(
                    'SELECT id, status FROM vinculos_tutor_aprendiz 
                     WHERE professor_id = ? AND aluno_id = ?',
                    [$userType === 'professor' ? $userId : $targetUser['id'], 
                     $userType === 'aluno' ? $userId : $targetUser['id']]
                );
                
                if ($existingVinculo) {
                    if ($existingVinculo['status'] === 'pendente') {
                        throw new Exception('Já existe uma solicitação pendente');
                    } else if ($existingVinculo['status'] === 'ativo') {
                        throw new Exception('Vínculo já está ativo');
                    }
                }
                
                // Criar solicitação de vínculo
                $db->insert('vinculos_tutor_aprendiz', [
                    'professor_id' => $userType === 'professor' ? $userId : $targetUser['id'],
                    'aluno_id' => $userType === 'aluno' ? $userId : $targetUser['id'],
                    'status' => 'pendente'
                ]);
                
                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                $tipoPedidoVinculo = 'novo_pedido_vinculo';
                $platV = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $targetUser['id'], $tipoPedidoVinculo);
                $mailV = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $targetUser['id'], $tipoPedidoVinculo);
                if ($platV) {
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                        'destinatario_id' => $targetUser['id'],
                        'remetente_id' => $userId,
                        'tipo_notificacao' => $tipoPedidoVinculo,
                        'mensagem' => "Nova solicitação de vínculo de {$userType}",
                        'link_relacionado' => '/vinculos',
                    ]);
                } elseif ($mailV) {
                    (new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig))->enviarEmailComLinhaSintetica((int) $targetUser['id'], [
                        'tipo_notificacao' => $tipoPedidoVinculo,
                        'mensagem' => "Nova solicitação de vínculo de {$userType}",
                        'link_relacionado' => '/vinculos',
                        'remetente_id' => $userId,
                    ]);
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Solicitação de vínculo enviada com sucesso!',
                    'data' => [
                        'target_user' => $targetUser['nome_completo']
                    ]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /vinculos/:id/aceitar - Aceita um pedido de vínculo pendente
        $group->post('/{id}/aceitar', function ($request, $response, $args) use ($db, $twig) {
            try {
                $userId = $request->getAttribute('user_id');
                $vinculoId = $args['id'];
                
                // Buscar vínculo
                $vinculo = $db->fetchAssociative(
                    'SELECT * FROM vinculos_tutor_aprendiz WHERE id = ?',
                    [$vinculoId]
                );
                
                if (!$vinculo) {
                    throw new Exception('Vínculo não encontrado');
                }
                
                if ($vinculo['status'] !== 'pendente') {
                    throw new Exception('Vínculo não está pendente');
                }
                
                // Verificar se o usuário pode aceitar (deve ser o destinatário)
                if ($vinculo['aluno_id'] !== $userId && $vinculo['professor_id'] !== $userId) {
                    throw new Exception('Não pode aceitar este vínculo');
                }
                
                // Atualizar status do vínculo
                $db->update('vinculos_tutor_aprendiz', [
                    'status' => 'ativo',
                    'updated_at' => date('Y-m-d H:i:s')
                ], ['id' => $vinculoId]);
                
                // Notificação para o solicitante (remetente_id = quem aceitou)
                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                $solicitanteId = $vinculo['professor_id'] === $userId ? $vinculo['aluno_id'] : $vinculo['professor_id'];
                $tipoVincAceito = 'vinculo_aceito';
                $platA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $solicitanteId, $tipoVincAceito);
                $mailA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $solicitanteId, $tipoVincAceito);
                if ($platA) {
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                        'destinatario_id' => $solicitanteId,
                        'remetente_id' => $userId,
                        'tipo_notificacao' => $tipoVincAceito,
                        'mensagem' => 'Seu pedido de vínculo foi aceito!',
                        'link_relacionado' => '/vinculos',
                    ]);
                } elseif ($mailA) {
                    (new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig))->enviarEmailComLinhaSintetica((int) $solicitanteId, [
                        'tipo_notificacao' => $tipoVincAceito,
                        'mensagem' => 'Seu pedido de vínculo foi aceito!',
                        'link_relacionado' => '/vinculos',
                        'remetente_id' => $userId,
                    ]);
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Vínculo aceito com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // DELETE /vinculos/:id - Remove um vínculo existente
        $group->delete('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $vinculoId = $args['id'];
                
                // Buscar vínculo
                $vinculo = $db->fetchAssociative(
                    'SELECT * FROM vinculos_tutor_aprendiz WHERE id = ?',
                    [$vinculoId]
                );
                
                if (!$vinculo) {
                    throw new Exception('Vínculo não encontrado');
                }
                
                // Verificar se o usuário pode remover
                if ($vinculo['aluno_id'] !== $userId && $vinculo['professor_id'] !== $userId) {
                    throw new Exception('Não pode remover este vínculo');
                }

                $profId = (int) ($vinculo['professor_id'] ?? 0);
                $alunoId = (int) ($vinculo['aluno_id'] ?? 0);

                // Ao desvincular, também remover o aluno de TODOS os grupos do professor.
                // Caso contrário, o aluno permanece em grupo_alunos mesmo sem vínculo tutor↔aprendiz.
                try {
                    if ($profId > 0 && $alunoId > 0) {
                        $db->executeStatement(
                            'DELETE ga
                             FROM grupo_alunos ga
                             INNER JOIN grupos g ON g.id = ga.grupo_id
                             WHERE g.professor_criador_id = ? AND ga.aluno_id = ?',
                            [$profId, $alunoId]
                        );
                    }
                } catch (\Throwable $e) {
                    // Se falhar a limpeza de grupos, ainda assim removemos o vínculo.
                }

                // Remover todas as ligações por disciplina (painel do aluno / meus professores).
                try {
                    if ($profId > 0 && $alunoId > 0) {
                        $db->executeStatement(
                            'DELETE FROM professor_aluno WHERE id_professor = ? AND id_aluno = ?',
                            [$profId, $alunoId]
                        );
                    }
                } catch (\Throwable $e) {
                    // Se falhar, ainda removemos o vínculo tutor↔aprendiz.
                }

                // Atividades atribuídas diretamente ao aluno por este professor (painel «Atribuídas diretamente a ti»).
                try {
                    if ($profId > 0 && $alunoId > 0) {
                        $db->executeStatement(
                            'DELETE FROM atividades_atribuidas WHERE professor_id = ? AND aluno_id = ?',
                            [$profId, $alunoId]
                        );
                    }
                } catch (\Throwable $e) {
                    // Se falhar (ex.: FK noutra tabela), ainda removemos o vínculo tutor↔aprendiz.
                }

                // Remover vínculo
                $db->delete('vinculos_tutor_aprendiz', ['id' => $vinculoId]);
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Vínculo removido com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });

        // GET /vinculos/:id/impacto-desvinculo - Prévia do que será afetado ao remover vínculo (grupos + atividades pendentes)
        $group->get('/{id}/impacto-desvinculo', function ($request, $response, $args) use ($db) {
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = (string) ($request->getAttribute('user_type') ?? '');
                $vinculoId = (int) ($args['id'] ?? 0);

                if ($userType !== 'professor' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas professores podem consultar este impacto');
                }
                if ($vinculoId <= 0) {
                    throw new Exception('Vínculo inválido');
                }

                $vinculo = $db->fetchAssociative('SELECT id, professor_id, aluno_id, status FROM vinculos_tutor_aprendiz WHERE id = ? LIMIT 1', [$vinculoId]);
                if (!$vinculo) {
                    throw new Exception('Vínculo não encontrado');
                }
                if ((int) ($vinculo['professor_id'] ?? 0) !== $userId) {
                    throw new Exception('Não pode consultar este vínculo');
                }

                $profId = (int) ($vinculo['professor_id'] ?? 0);
                $alunoId = (int) ($vinculo['aluno_id'] ?? 0);

                // 1) Grupos do professor onde o aluno participa
                $gruposAfetados = 0;
                try {
                    $gruposAfetados = (int) ($db->fetchOne(
                        'SELECT COUNT(DISTINCT ga.grupo_id)
                         FROM grupo_alunos ga
                         INNER JOIN grupos g ON g.id = ga.grupo_id
                         WHERE g.professor_criador_id = ? AND ga.aluno_id = ?',
                        [$profId, $alunoId]
                    ) ?? 0);
                } catch (\Throwable $e) {
                    $gruposAfetados = 0;
                }

                // 2) Atividades pendentes individuais do professor para o aluno
                $pendentesIndividuais = 0;
                try {
                    $pendentesIndividuais = (int) ($db->fetchOne(
                        'SELECT COUNT(*)
                         FROM atividades_atribuidas aa
                         WHERE aa.professor_id = ? AND aa.aluno_id = ? AND aa.status_geral = ?',
                        [$profId, $alunoId, 'pendente']
                    ) ?? 0);
                } catch (\Throwable $e) {
                    $pendentesIndividuais = 0;
                }

                // 3) Atividades pendentes atribuídas a grupos do professor em que o aluno está (podem deixar de ser acessíveis)
                $pendentesGrupos = 0;
                try {
                    $pendentesGrupos = (int) ($db->fetchOne(
                        'SELECT COUNT(*)
                         FROM atividades_atribuidas aa
                         INNER JOIN grupo_alunos ga ON ga.grupo_id = aa.grupo_id AND ga.aluno_id = ?
                         INNER JOIN grupos g ON g.id = aa.grupo_id AND g.professor_criador_id = ?
                         WHERE aa.professor_id = ? AND aa.status_geral = ?',
                        [$alunoId, $profId, $profId, 'pendente']
                    ) ?? 0);
                } catch (\Throwable $e) {
                    $pendentesGrupos = 0;
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Impacto calculado com sucesso.',
                    'data' => [
                        'vinculo_id' => $vinculoId,
                        'aluno_id' => $alunoId,
                        'grupos_afetados' => $gruposAfetados,
                        'atividades_pendentes_individuais' => $pendentesIndividuais,
                        'atividades_pendentes_grupo' => $pendentesGrupos,
                        'atividades_pendentes_total' => ($pendentesIndividuais + $pendentesGrupos),
                    ],
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // POST /vinculos/convite-professor/cancelar - Aluno cancela convite pendente (remove professor_aluno + arquiva notificação)
        $group->post('/convite-professor/cancelar', function ($request, $response) use ($db) {
            try {
                $userId = (int) $request->getAttribute('user_id');
                $userType = strtolower(trim((string) ($request->getAttribute('user_type') ?? '')));
                if ($userType !== 'aluno') {
                    throw new Exception('Acesso negado: apenas alunos podem cancelar convites');
                }

                $data = json_decode($request->getBody()->getContents(), true);
                if (!is_array($data)) {
                    throw new Exception('JSON inválido');
                }
                if (!isset($data['materia_id'])) {
                    throw new Exception('materia_id é obrigatório');
                }
                $materiaId = (int) $data['materia_id'];

                // Buscar convite pendente do aluno para esta matéria
                $row = $db->fetchAssociative(
                    'SELECT id_interacao, id_professor FROM professor_aluno
                     WHERE id_aluno = ? AND id_materia = ? AND status IN (?, ?)
                     ORDER BY id_interacao DESC
                     LIMIT 1',
                    [$userId, $materiaId, 'pending_enviado', 'pending_recebido']
                );
                if (!$row) {
                    throw new Exception('Convite pendente não encontrado');
                }

                $idInteracao = (int) ($row['id_interacao'] ?? 0);
                $profId = (int) ($row['id_professor'] ?? 0);

                // Apagar vínculo pendente
                $db->delete('professor_aluno', ['id_interacao' => $idInteracao]);

                // Arquivar notificações pendentes relacionadas
                try {
                    $db->executeStatement(
                        "UPDATE notificacoes
                         SET arquivada_em = NOW()
                         WHERE destinatario_id = ?
                           AND remetente_id = ?
                           AND tipo_notificacao = 'convite_professor_aluno'
                           AND entidade_tipo = 'professor_aluno'
                           AND entidade_id = ?
                           AND arquivada_em IS NULL",
                        [$profId, $userId, $idInteracao]
                    );
                } catch (\Throwable $e) {
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite cancelado com sucesso.'
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // GET /vinculos/convite-professor/aceitar?token=... - Professor aceita convite pendente (token expira e links antigos são invalidados)
        $group->get('/convite-professor/aceitar', function ($request, $response) use ($db) {
            try {
                $userId = (int) $request->getAttribute('user_id');
                $userType = strtolower(trim((string) ($request->getAttribute('user_type') ?? '')));
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem aceitar convites');
                }

                $q = $request->getQueryParams();
                $token = isset($q['token']) ? trim((string) $q['token']) : '';
                if ($token === '') {
                    throw new Exception('Token ausente');
                }

                // Encontrar notificação ativa com este token
                $notif = $db->fetchAssociative(
                    "SELECT id, remetente_id, entidade_id, dados_extra
                     FROM notificacoes
                     WHERE destinatario_id = ?
                       AND tipo_notificacao = 'convite_professor_aluno'
                       AND arquivada_em IS NULL
                       AND JSON_UNQUOTE(JSON_EXTRACT(dados_extra, '$.token')) = ?
                     ORDER BY criado_em DESC
                     LIMIT 1",
                    [$userId, $token]
                );
                if (!$notif) {
                    throw new Exception('Convite inválido, expirado ou cancelado.');
                }

                $dados = json_decode((string) ($notif['dados_extra'] ?? ''), true);
                if (!is_array($dados)) {
                    throw new Exception('Convite inválido.');
                }
                $decRaw = strtolower(trim((string) ($dados['decisao'] ?? '')));
                if ($decRaw === 'aceito' || $decRaw === 'recusado') {
                    throw new Exception('Convite já foi decidido e não pode ser alterado.');
                }
                $exp = isset($dados['expires_at']) ? (string) $dados['expires_at'] : '';
                if ($exp !== '' && strtotime($exp) !== false && time() > strtotime($exp)) {
                    // Expirado: arquivar e negar
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite expirado.');
                }

                $idInteracao = (int) ($notif['entidade_id'] ?? 0);
                if ($idInteracao <= 0) {
                    throw new Exception('Convite inválido.');
                }

                // Validar que ainda existe professor_aluno pendente
                $pa = $db->fetchAssociative(
                    'SELECT id_interacao, id_professor, id_aluno, id_materia, status
                     FROM professor_aluno
                     WHERE id_interacao = ?
                     LIMIT 1',
                    [$idInteracao]
                );
                if (!$pa) {
                    // convite já não existe
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite cancelado.');
                }
                if ((int) ($pa['id_professor'] ?? 0) !== $userId) {
                    throw new Exception('Convite não pertence a este professor.');
                }
                $st = (string) ($pa['status'] ?? '');
                if ($st === 'connected') {
                    // já aceito: arquivar e seguir
                    $db->update('notificacoes', ['lida' => 1, 'arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    $response->getBody()->write(json_encode(['success' => true, 'message' => 'Convite já estava aceito.']));
                    return $response->withHeader('Content-Type', 'application/json');
                }
                if ($st !== 'pending_enviado' && $st !== 'pending_recebido') {
                    throw new Exception('Convite não está pendente.');
                }

                // Aceitar: connected
                $db->update(
                    'professor_aluno',
                    ['status' => 'connected'],
                    ['id_interacao' => $idInteracao]
                );

                // Também garantir o vínculo tutor↔aprendiz para aparecer em /vinculos/alunos (Meus Alunos).
                try {
                    $alunoId = (int) ($pa['id_aluno'] ?? 0);
                    if ($userId > 0 && $alunoId > 0) {
                        $vt = $db->fetchAssociative(
                            'SELECT id, status FROM vinculos_tutor_aprendiz WHERE professor_id = ? AND aluno_id = ? LIMIT 1',
                            [$userId, $alunoId]
                        );
                        if (!$vt) {
                            $db->insert('vinculos_tutor_aprendiz', [
                                'professor_id' => $userId,
                                'aluno_id' => $alunoId,
                                'status' => 'ativo',
                                'created_at' => date('Y-m-d H:i:s'),
                                'updated_at' => date('Y-m-d H:i:s'),
                            ]);
                        } else {
                            $stV = isset($vt['status']) ? (string) $vt['status'] : '';
                            if ($stV !== 'ativo') {
                                $db->update(
                                    'vinculos_tutor_aprendiz',
                                    ['status' => 'ativo', 'updated_at' => date('Y-m-d H:i:s')],
                                    ['id' => (int) ($vt['id'] ?? 0)]
                                );
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Não falhar o aceite se a sincronização do vínculo falhar.
                }
                // Gravar decisão no dados_extra para exibição no painel/e-mail.
                $dados['decisao'] = 'aceito';
                $dados['decidido_em'] = date('Y-m-d H:i:s');
                $db->update('notificacoes', [
                    'lida' => 1,
                    'arquivada_em' => date('Y-m-d H:i:s'),
                    'dados_extra' => json_encode($dados, JSON_UNESCAPED_UNICODE),
                ], ['id' => (int) $notif['id']]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite aceito com sucesso!'
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
            }
        });

        // GET /vinculos/convite-professor/recusar?token=... - Professor recusa convite pendente (remove professor_aluno + arquiva notificação)
        $group->get('/convite-professor/recusar', function ($request, $response) use ($db, $twig) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower(trim((string) ($request->getAttribute('user_type') ?? '')));
                if ($userType !== 'professor' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas professores podem recusar convites');
                }

                $q = $request->getQueryParams();
                $token = isset($q['token']) ? trim((string) $q['token']) : '';
                if ($token === '') {
                    throw new Exception('Token ausente');
                }

                $notif = $db->fetchAssociative(
                    "SELECT id, remetente_id, entidade_id, dados_extra
                     FROM notificacoes
                     WHERE destinatario_id = ?
                       AND tipo_notificacao = 'convite_professor_aluno'
                       AND arquivada_em IS NULL
                       AND JSON_UNQUOTE(JSON_EXTRACT(dados_extra, '$.token')) = ?
                     ORDER BY criado_em DESC
                     LIMIT 1",
                    [$userId, $token]
                );
                if (!$notif) {
                    throw new Exception('Convite inválido, expirado ou cancelado.');
                }

                $dados = json_decode((string) ($notif['dados_extra'] ?? ''), true);
                if (!is_array($dados)) {
                    throw new Exception('Convite inválido.');
                }
                $decRaw = strtolower(trim((string) ($dados['decisao'] ?? '')));
                if ($decRaw === 'aceito' || $decRaw === 'recusado') {
                    throw new Exception('Convite já foi decidido e não pode ser alterado.');
                }
                $exp = isset($dados['expires_at']) ? (string) $dados['expires_at'] : '';
                if ($exp !== '' && strtotime($exp) !== false && time() > strtotime($exp)) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite expirado.');
                }

                $idInteracao = (int) ($notif['entidade_id'] ?? 0);
                if ($idInteracao <= 0) {
                    throw new Exception('Convite inválido.');
                }

                $pa = $db->fetchAssociative(
                    'SELECT id_interacao, id_professor, status
                     FROM professor_aluno
                     WHERE id_interacao = ?
                     LIMIT 1',
                    [$idInteracao]
                );
                if (!$pa) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite cancelado.');
                }
                if ((int) ($pa['id_professor'] ?? 0) !== $userId) {
                    throw new Exception('Convite não pertence a este professor.');
                }

                // Remover vínculo pendente (se já estiver connected, só arquiva a notificação)
                $st = (string) ($pa['status'] ?? '');
                if ($st !== 'connected') {
                    $db->delete('professor_aluno', ['id_interacao' => $idInteracao]);
                }
                // Gravar decisão no dados_extra para exibição no painel/e-mail.
                $dados['decisao'] = 'recusado';
                $dados['decidido_em'] = date('Y-m-d H:i:s');
                $db->update('notificacoes', [
                    'lida' => 1,
                    'arquivada_em' => date('Y-m-d H:i:s'),
                    'dados_extra' => json_encode($dados, JSON_UNESCAPED_UNICODE),
                ], ['id' => (int) $notif['id']]);

                // Gatilho: avisar o aluno que o convite foi recusado.
                try {
                    $alunoId = (int) ($notif['remetente_id'] ?? 0);
                    if ($alunoId > 0) {
                        $nomeProf = '';
                        try {
                            $np = $db->fetchOne('SELECT nome_completo FROM usuarios WHERE id = ? LIMIT 1', [$userId]);
                            $nomeProf = is_string($np) ? trim($np) : '';
                        } catch (\Throwable $e) {
                            $nomeProf = '';
                        }
                        $materiaId = isset($dados['materia_id']) ? (int) $dados['materia_id'] : -1;
                        $discNome = '';
                        if ($materiaId >= 0) {
                            try {
                                $dn = $db->fetchOne('SELECT nome FROM disciplinas WHERE id = ? LIMIT 1', [$materiaId]);
                                $discNome = is_string($dn) ? trim($dn) : '';
                            } catch (\Throwable $e) {
                                $discNome = '';
                            }
                        }
                        $labelDisc = $discNome !== '' ? $discNome : 'essa disciplina';
                        $msgAluno = ($nomeProf !== '' ? ('O Prof. ' . $nomeProf) : 'O professor') . ' recusou o teu pedido de conexão em ' . $labelDisc . '.';

                        // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                        $tipoAluno = 'vinculo_recusado';
                        $platAluno = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $alunoId, $tipoAluno);
                        $mailAluno = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $alunoId, $tipoAluno);
                        $extraAluno = [
                            'professor_id' => (int) $userId,
                            'aluno_id' => (int) $alunoId,
                            'materia_id' => $materiaId,
                        ];

                        if ($platAluno) {
                            \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                                'destinatario_id' => $alunoId,
                                'remetente_id' => (int) $userId,
                                'tipo_notificacao' => $tipoAluno,
                                'mensagem' => $msgAluno,
                                'link_relacionado' => '/dash/professores',
                                'entidade_tipo' => 'professor_aluno',
                                'entidade_id' => (int) $idInteracao,
                                'dados_extra' => json_encode($extraAluno, JSON_UNESCAPED_UNICODE),
                            ]);
                        } elseif ($mailAluno) {
                            (new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig))->enviarEmailComLinhaSintetica($alunoId, [
                                'tipo_notificacao' => $tipoAluno,
                                'mensagem' => $msgAluno,
                                'link_relacionado' => '/dash/professores',
                                'remetente_id' => (int) $userId,
                                'dados_extra' => $extraAluno,
                            ]);
                        }
                    }
                } catch (\Throwable $e) {
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite recusado.'
                ]));
                return $response;
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
        });
    });
    
    // ============================================
    // 2.3. RECURSOS EDUCACIONAIS (/recursos)
    // ============================================
    
    $group->group('/recursos', function (RouteCollectorProxy $group) use ($db) {
        
        // GET /recursos - Lista todos os recursos educacionais disponíveis
        $group->get('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                // Buscar recursos baseado no ciclo escolar do usuário
                $user = $db->fetchAssociative(
                    'SELECT ciclo_escolar FROM usuarios WHERE id = ?',
                    [$userId]
                );
                
                $whereClause = 'WHERE r.disponivel = 1';
                $params = [];
                
                if ($user && $user['ciclo_escolar'] && $user['ciclo_escolar'] !== 'ambos') {
                    $whereClause .= ' AND (r.ciclo_escolar = ? OR r.ciclo_escolar = "ambos")';
                    $params[] = $user['ciclo_escolar'];
                }
                
                $recursos = $db->fetchAllAssociative(
                    "SELECT r.*, u.nome_completo as criador_nome 
                     FROM recursos_educacionais r
                     JOIN usuarios u ON r.criador_id = u.id
                     $whereClause
                     ORDER BY r.criado_em DESC",
                    $params
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Recursos educacionais obtidos com sucesso!',
                    'data' => $recursos
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /recursos/:id - Obtém os detalhes de um recurso específico
        $group->get('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $recursoId = $args['id'];
                
                $recurso = $db->fetchAssociative(
                    'SELECT r.*, u.nome_completo as criador_nome 
                     FROM recursos_educacionais r
                     JOIN usuarios u ON r.criador_id = u.id
                     WHERE r.id = ? AND r.disponivel = 1',
                    [$recursoId]
                );
                
                if (!$recurso) {
                    throw new Exception('Recurso não encontrado');
                }
                
                // Buscar disciplinas associadas
                $disciplinas = $db->fetchAllAssociative(
                    'SELECT d.* FROM disciplinas d
                     JOIN recurso_disciplinas rd ON d.id = rd.disciplina_id
                     WHERE rd.recurso_id = ?',
                    [$recursoId]
                );
                
                $recurso['disciplinas'] = $disciplinas;
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Recurso obtido com sucesso!',
                    'data' => $recurso
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(404);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /recursos - (Admin) Faz upload de um novo recurso
        $group->post('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem criar recursos');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['titulo']) || empty($data['tipo_midia']) || empty($data['url_recurso'])) {
                    throw new Exception('Dados obrigatórios: titulo, tipo_midia, url_recurso');
                }
                
                $db->insert('recursos_educacionais', [
                    'titulo' => $data['titulo'],
                    'descricao' => $data['descricao'] ?? null,
                    'tipo_midia' => $data['tipo_midia'],
                    'url_recurso' => $data['url_recurso'],
                    'ciclo_escolar' => $data['ciclo_escolar'] ?? 'ambos',
                    'criador_id' => $userId,
                    'disponivel' => true
                ]);
                
                $recursoId = $db->lastInsertId();
                
                // Associar disciplinas se fornecidas
                if (!empty($data['disciplinas']) && is_array($data['disciplinas'])) {
                    foreach ($data['disciplinas'] as $disciplinaId) {
                        $db->insert('recurso_disciplinas', [
                            'recurso_id' => $recursoId,
                            'disciplina_id' => $disciplinaId
                        ]);
                    }
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Recurso criado com sucesso!',
                    'data' => ['id' => $recursoId]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // PUT /recursos/:id - (Admin) Atualiza um recurso existente
        $group->put('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $recursoId = $args['id'];
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem atualizar recursos');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                // Verificar se recurso existe
                $recurso = $db->fetchAssociative(
                    'SELECT id FROM recursos_educacionais WHERE id = ?',
                    [$recursoId]
                );
                
                if (!$recurso) {
                    throw new Exception('Recurso não encontrado');
                }
                
                // Atualizar dados do recurso
                $updateData = [];
                if (isset($data['titulo'])) $updateData['titulo'] = $data['titulo'];
                if (isset($data['descricao'])) $updateData['descricao'] = $data['descricao'];
                if (isset($data['tipo_midia'])) $updateData['tipo_midia'] = $data['tipo_midia'];
                if (isset($data['url_recurso'])) $updateData['url_recurso'] = $data['url_recurso'];
                if (isset($data['ciclo_escolar'])) $updateData['ciclo_escolar'] = $data['ciclo_escolar'];
                if (isset($data['disponivel'])) $updateData['disponivel'] = $data['disponivel'];
                
                if (!empty($updateData)) {
                    $db->update('recursos_educacionais', $updateData, ['id' => $recursoId]);
                }
                
                // Atualizar disciplinas se fornecidas
                if (isset($data['disciplinas']) && is_array($data['disciplinas'])) {
                    // Remover associações existentes
                    $db->delete('recurso_disciplinas', ['recurso_id' => $recursoId]);
                    
                    // Adicionar novas associações
                    foreach ($data['disciplinas'] as $disciplinaId) {
                        $db->insert('recurso_disciplinas', [
                            'recurso_id' => $recursoId,
                            'disciplina_id' => $disciplinaId
                        ]);
                    }
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Recurso atualizado com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
    });
    
    // ============================================
    // 2.4. ATIVIDADES E TEMPLATES (/atividades)
    // ============================================
    
    $group->group('/atividades', function (RouteCollectorProxy $group) use ($db) {
        
        // GET /atividades/oficiais - Lista todas as atividades oficiais (templates prontos)
        $group->get('/oficiais', function ($request, $response) use ($db) {
            try {
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem ver atividades oficiais');
                }
                
                $atividades = $db->fetchAllAssociative(
                    'SELECT * FROM atividades 
                     WHERE eh_oficial = 1 
                     ORDER BY created_at DESC'
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividades oficiais obtidas com sucesso!',
                    'data' => $atividades
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /atividades/minhas - Lista as atividades criadas pelo professor
        $group->get('/minhas', function ($request, $response) use ($db) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');

                if ($userId === null || $userId === '') {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Utilizador não identificado. Inicie sessão novamente.'
                    ]));
                    return $response->withStatus(401);
                }

                if ($userType !== 'professor') {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Acesso negado: apenas professores podem ver as suas atividades.'
                    ]));
                    return $response->withStatus(403);
                }

                $queryParams = $request->getQueryParams();
                $page = max(1, (int) ($queryParams['page'] ?? 1));
                $limit = (int) ($queryParams['limit'] ?? 100);
                if ($limit <= 0) {
                    $limit = 100;
                }
                $limit = min($limit, 200);
                $offset = ($page - 1) * $limit;

                $professorId = (int) $userId;
                if ($professorId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Utilizador inválido. Inicie sessão novamente.',
                    ]));
                    return $response->withStatus(401);
                }

                // Só atividades criadas por este professor (não inclui modelos oficiais da plataforma).
                $sql = 'SELECT a.*, '
                    . '(SELECT COUNT(*) FROM atividades_atribuidas aa WHERE aa.atividade_id = a.id) AS total_atribuicoes, '
                    . '(SELECT COUNT(*) FROM atividades_atribuidas aa WHERE aa.atividade_id = a.id AND aa.status_geral = \'concluido\') AS concluidas '
                    . 'FROM atividades a '
                    . 'WHERE a.professor_id = ? AND COALESCE(a.eh_oficial, 0) = 0 '
                    . 'ORDER BY a.created_at DESC '
                    . 'LIMIT ? OFFSET ?';

                $atividades = $db->fetchAllAssociative(
                    $sql,
                    [$professorId, $limit, $offset],
                    [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER]
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Suas atividades obtidas com sucesso!',
                    'data' => $atividades
                ]));

                return $response;
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(500);
            }
        });
        
        // GET /atividades/:id - Obtém os detalhes de uma atividade
        $group->get('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $response = $response->withHeader('Content-Type', 'application/json');
                $atividadeId = (int)$args['id'];
                
                // Buscar atividade com JOINs para obter informações relacionadas
                // Primeiro, verificar quais campos existem na tabela
                $atividade = $db->fetchAssociative(
                    'SELECT 
                        a.id,
                        a.disciplina_id,
                        a.titulo,
                        a.subtitulo,
                        a.descricao,
                        a.tema,
                        a.created_at,
                        a.updated_at,
                        d.nome as disciplina_nome,
                        d.cor as disciplina_cor,
                        d.cor_borda as disciplina_cor_borda,
                        d.cor_background as disciplina_cor_background
                     FROM atividades a
                     LEFT JOIN disciplinas d ON a.disciplina_id = d.id
                     WHERE a.id = ?
                     LIMIT 1',
                    [$atividadeId]
                );
                
                if ($atividade) {
                    // Tentar buscar campos opcionais se existirem
                    try {
                        $camposExtras = $db->fetchAssociative(
                            'SELECT 
                                ano_letivo_id,
                                conteudo_json,
                                professor_id
                             FROM atividades
                             WHERE id = ?
                             LIMIT 1',
                            [$atividadeId]
                        );
                        
                        if ($camposExtras) {
                            $atividade['ano_letivo_id'] = $camposExtras['ano_letivo_id'] ?? null;
                            $atividade['conteudo_json'] = $camposExtras['conteudo_json'] ?? null;
                            $atividade['professor_id'] = $camposExtras['professor_id'] ?? null;
                            
                            // Buscar informações do professor se professor_id existir
                            if (!empty($atividade['professor_id'])) {
                                $professor = $db->fetchAssociative(
                                    'SELECT nome_completo, foto_perfil FROM usuarios WHERE id = ?',
                                    [$atividade['professor_id']]
                                );
                                if ($professor) {
                                    $atividade['professor_nome'] = $professor['nome_completo'];
                                    $atividade['professor_foto'] = $professor['foto_perfil'];
                                }
                            }
                            
                            // Buscar informações do ano letivo se ano_letivo_id existir
                            if (!empty($atividade['ano_letivo_id'])) {
                                $anoLetivo = $db->fetchAssociative(
                                    'SELECT nome FROM anos_letivos WHERE id = ?',
                                    [$atividade['ano_letivo_id']]
                                );
                                if ($anoLetivo) {
                                    $atividade['ano_letivo_nome'] = $anoLetivo['nome'];
                                }
                            }
                        }
                    } catch (\Exception $e) {
                        // Campos opcionais não existem, continuar sem eles
                        $atividade['ano_letivo_id'] = null;
                        $atividade['conteudo_json'] = null;
                        $atividade['professor_id'] = null;
                    }
                }
                
                if (!$atividade) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Atividade não encontrada'
                    ]));
                    return $response->withStatus(404);
                }
                
                // Decodificar conteudo_json se existir
                if (!empty($atividade['conteudo_json'])) {
                    $conteudoJson = json_decode($atividade['conteudo_json'], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $atividade['conteudo'] = $conteudoJson;
                    } else {
                        $atividade['conteudo'] = null;
                    }
                } else {
                    $atividade['conteudo'] = null;
                }

                /* Item 6 Fase 1: anexar lista canónica de disciplinas (multi-disciplina). */
                $atividade['disciplinas'] = \MiniPassageiros\Api\Helpers\DisciplinasHelper::obterDisciplinasDaAtividade(
                    $db,
                    $atividadeId
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade obtida com sucesso!',
                    'data' => $atividade
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine()
                ]));
                return $response->withStatus(500);
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno do servidor: ' . $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine()
                ]));
                return $response->withStatus(500);
            }
            
            return $response;
        });
        
        // POST /atividades - (Professor) Cria uma nova atividade a partir de um template
        $group->post('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem criar atividades');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['titulo']) || empty($data['tipo_template']) || empty($data['conteudo'])) {
                    throw new Exception('Dados obrigatórios: titulo, tipo_template, conteudo');
                }
                
                $db->insert('atividades', [
                    'titulo' => $data['titulo'],
                    'descricao' => $data['descricao'] ?? null,
                    'tipo_template' => $data['tipo_template'],
                    'nivel_complexidade' => $data['nivel_complexidade'] ?? 'media',
                    'conteudo' => json_encode($data['conteudo']),
                    'professor_id' => $userId,
                    'eh_oficial' => false
                ]);
                
                $atividadeId = $db->lastInsertId();
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade criada com sucesso!',
                    'data' => ['id' => $atividadeId]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // DELETE /atividades/:id - (Professor) Exclui uma atividade que ele criou (opcional: ?remover_atribuicoes=1)
        $group->delete('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $atividadeId = (int) $args['id'];

                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem excluir atividades');
                }

                $atividade = $db->fetchAssociative(
                    'SELECT id FROM atividades WHERE id = ? AND professor_id = ? AND eh_oficial = 0',
                    [$atividadeId, $userId]
                );

                if (!$atividade) {
                    throw new Exception('Atividade não encontrada ou sem permissão para a eliminar');
                }

                $params = $request->getQueryParams();
                $rawFlag = $params['remover_atribuicoes'] ?? null;
                $forcar = false;
                if ($rawFlag !== null && $rawFlag !== '') {
                    $s = strtolower(trim((string) $rawFlag));
                    $forcar = in_array($s, ['1', 'true', 'yes', 'on'], true);
                }

                $nAtrib = (int) ($db->fetchOne(
                    'SELECT COUNT(*) FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                    [$atividadeId, $userId]
                ) ?? 0);

                if ($nAtrib > 0 && !$forcar) {
                    throw new Exception(
                        'Existem atribuições a alunos ou grupos. Para eliminar, repita o pedido com remover_atribuicoes=1 (as atribuições serão removidas).',
                        409
                    );
                }

                if ($nAtrib > 0 && $forcar) {
                    $rows = $db->fetchAllAssociative(
                        'SELECT aluno_id, grupo_id, atividade_id FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                        [$atividadeId, $userId]
                    );
                    $db->beginTransaction();
                    try {
                        foreach ($rows as $row) {
                            $alunoId = (int) ($row['aluno_id'] ?? 0);
                            $grupoId = (int) ($row['grupo_id'] ?? 0);
                            $atvId = (int) ($row['atividade_id'] ?? 0);
                            if ($alunoId > 0 && $atvId > 0) {
                                NotificacaoHelper::removerAtividadePayloadNovaAtividade($db, $alunoId, $atvId, null);
                            } elseif ($grupoId > 0 && $atvId > 0) {
                                $alunosGrupo = $db->fetchFirstColumn(
                                    'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                                    [$grupoId]
                                );
                                foreach ($alunosGrupo as $alId) {
                                    $alId = (int) $alId;
                                    if ($alId <= 0) {
                                        continue;
                                    }
                                    NotificacaoHelper::removerAtividadePayloadNovaAtividade($db, $alId, $atvId, $grupoId);
                                }
                            }
                        }
                        $db->executeStatement(
                            'DELETE FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                            [$atividadeId, $userId]
                        );
                        $db->delete('atividades', ['id' => $atividadeId]);
                        $db->commit();
                    } catch (\Throwable $e) {
                        $db->rollBack();
                        throw $e;
                    }
                } else {
                    $db->delete('atividades', ['id' => $atividadeId]);
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade excluída com sucesso!',
                ]));
            } catch (Exception $e) {
                $code = (int) $e->getCode();
                if ($code < 400 || $code > 599) {
                    $code = 403;
                }
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'success' => false,
                    'message' => $e->getMessage(),
                ]));

                return $response->withStatus($code);
            }

            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /atividades/:id/denunciar - Denuncia uma atividade por conteúdo impróprio
        $group->post('/{id}/denunciar', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $atividadeId = $args['id'];
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['motivo'])) {
                    throw new Exception('Motivo da denúncia é obrigatório');
                }
                
                // Verificar se atividade existe
                $atividade = $db->fetchAssociative(
                    'SELECT id FROM atividades WHERE id = ?',
                    [$atividadeId]
                );
                
                if (!$atividade) {
                    throw new Exception('Atividade não encontrada');
                }
                
                // Verificar se já existe denúncia do mesmo usuário
                $existingDenuncia = $db->fetchAssociative(
                    'SELECT id FROM denuncias WHERE denunciante_id = ? AND atividade_id = ?',
                    [$userId, $atividadeId]
                );
                
                if ($existingDenuncia) {
                    throw new Exception('Já denunciou esta atividade');
                }
                
                $db->insert('denuncias', [
                    'denunciante_id' => $userId,
                    'atividade_id' => $atividadeId,
                    'motivo' => $data['motivo'],
                    'status' => 'aberta'
                ]);
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Denúncia enviada com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
    });
    
    // ============================================
    // 2.5. GRUPOS DE ALUNOS (/grupos)
    // ============================================
    
    $group->group('/grupos', function (RouteCollectorProxy $group) use ($db) {
        
        // GET /grupos/alunos-elegiveis - (Professor) Lista alunos elegíveis por ano/ciclo (mesmo sem vínculo direto)
        $group->get('/alunos-elegiveis', function ($request, $response) use ($db) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = (string) ($request->getAttribute('user_type') ?? '');
                if ($userType !== 'professor' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas professores podem listar alunos elegíveis');
                }

                // Anos que o professor leciona (IDs → nomes → número)
                $anoNums = [];
                try {
                    $rows = $db->fetchAllAssociative(
                        'SELECT DISTINCT al.nome
                         FROM perfis_professores pp
                         INNER JOIN anos_letivos al ON al.id = pp.ano_letivo
                         WHERE pp.usuario_id = ?',
                        [$userId]
                    );
                    foreach ($rows as $r) {
                        $nome = trim((string) ($r['nome'] ?? ''));
                        if ($nome === '') continue;
                        if (preg_match('/^(\d{1,2})/', $nome, $m)) {
                            $n = (int) $m[1];
                            if ($n >= 1 && $n <= 12) {
                                $anoNums[$n] = true;
                            }
                        }
                    }
                } catch (\Throwable $e) {
                }

                if ($anoNums === []) {
                    $response->getBody()->write(json_encode([
                        'success' => true,
                        'message' => 'Sem anos letivos no perfil do professor.',
                        'data' => [],
                        'refinar_anos' => [],
                        'refinar_disciplinas' => [],
                    ]));
                    return $response;
                }

                // Ciclo do professor (1_ciclo, 2_ciclo, ambos)
                $profCiclo = (string) ($db->fetchOne('SELECT ciclo_escolar FROM usuarios WHERE id = ?', [$userId]) ?? '');
                $profCiclo = trim($profCiclo);

                // Buscar alunos candidatos e filtrar em PHP (ano_letivo do aluno é texto no schema atual).
                $cands = $db->fetchAllAssociative(
                    'SELECT u.id AS aluno_id, u.nome_completo, u.email,
                            u.ano_letivo AS ano_letivo_texto,
                            u.ciclo_escolar AS ciclo_escolar,
                            e.nome AS escola_nome
                     FROM usuarios u
                     LEFT JOIN escolas e ON u.escola_id = e.id
                     WHERE u.tipo_usuario = "aluno"
                     ORDER BY u.nome_completo ASC'
                );

                $out = [];
                $refAno = [];
                foreach ($cands as $row) {
                    $anoTxt = trim((string) ($row['ano_letivo_texto'] ?? ''));
                    if ($anoTxt === '') continue;
                    if (!preg_match('/^(\d{1,2})/', $anoTxt, $m)) continue;
                    $anum = (int) $m[1];
                    if (!isset($anoNums[$anum])) continue;

                    // ciclo compatível
                    $alC = trim((string) ($row['ciclo_escolar'] ?? ''));
                    $okCiclo = true;
                    if ($profCiclo !== '' && $profCiclo !== 'ambos') {
                        $okCiclo = ($alC === '' || $alC === 'ambos' || $alC === $profCiclo);
                    }
                    if (!$okCiclo) continue;

                    $out[] = [
                        'id' => 0,
                        'aluno_id' => (int) ($row['aluno_id'] ?? 0),
                        'nome_completo' => (string) ($row['nome_completo'] ?? ''),
                        'email' => (string) ($row['email'] ?? ''),
                        'ano_letivo_texto' => (string) ($row['ano_letivo_texto'] ?? ''),
                        'escola_nome' => (string) ($row['escola_nome'] ?? ''),
                        'disciplinas' => [], // sem vínculo direto ainda; UI usa para filtro opcional
                    ];
                    $refAno[$anum] = true;
                }

                foreach (array_keys($refAno) as $n) {
                    $refAnoOut[] = ['id' => 0, 'nome' => $n . 'º ano'];
                }

                $refinarDisciplinas = \MiniPassageiros\Api\Helpers\ProfessorRefinarDisciplinasHelper::fetchRefinarDisciplinas(
                    $db,
                    (int) $userId
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Alunos elegíveis obtidos com sucesso!',
                    'data' => $out,
                    'refinar_anos' => $refAnoOut ?? [],
                    'refinar_disciplinas' => $refinarDisciplinas,
                ]));
                return $response;
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
        });

        // GET /grupos - (Professor) Lista todos os seus grupos
        $group->get('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem listar grupos');
                }
                
                /**
                 * Disciplina em destaque:
                 * 1) última disciplina de atribuição ao grupo (se existir),
                 * 2) fallback para disciplina configurada no grupo (g.disciplina_id).
                 */
                $sqlGruposComDisc = 'SELECT g.*, COUNT(ga.aluno_id) AS total_alunos,
                    COALESCE(
                        (
                            SELECT d.nome
                            FROM atividades_atribuidas aa
                            INNER JOIN atividades a ON a.id = aa.atividade_id
                            LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                            WHERE aa.grupo_id = g.id AND d.nome IS NOT NULL AND TRIM(d.nome) <> \'\'
                            ORDER BY aa.data_atribuicao DESC, aa.id DESC
                            LIMIT 1
                        ),
                        dsel.nome
                    ) AS disciplina_nome,
                    COALESCE(
                        (
                            SELECT IFNULL(NULLIF(TRIM(d.cor), \'\'), \'#64748b\')
                            FROM atividades_atribuidas aa
                            INNER JOIN atividades a ON a.id = aa.atividade_id
                            LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                            WHERE aa.grupo_id = g.id AND d.nome IS NOT NULL AND TRIM(d.nome) <> \'\'
                            ORDER BY aa.data_atribuicao DESC, aa.id DESC
                            LIMIT 1
                        ),
                        IFNULL(NULLIF(TRIM(dsel.cor), \'\'), \'#64748b\')
                    ) AS disciplina_cor
                    FROM grupos g
                    LEFT JOIN grupo_alunos ga ON g.id = ga.grupo_id
                    LEFT JOIN disciplinas dsel ON dsel.id = g.disciplina_id
                    WHERE g.professor_criador_id = ?
                    GROUP BY g.id
                    ORDER BY g.criado_em DESC';

                try {
                    $grupos = $db->fetchAllAssociative($sqlGruposComDisc, [$userId]);
                } catch (\Throwable $e) {
                    $grupos = $db->fetchAllAssociative(
                        'SELECT g.*, COUNT(ga.aluno_id) as total_alunos
                         FROM grupos g
                         LEFT JOIN grupo_alunos ga ON g.id = ga.grupo_id
                         WHERE g.professor_criador_id = ?
                         GROUP BY g.id
                         ORDER BY g.criado_em DESC',
                        [$userId]
                    );
                }

                /** Disciplinas em comum (professor_aluno) por aluno do grupo — para filtrar na UI. */
                $mapDiscRaw = [];
                try {
                    $membrosDisc = $db->fetchAllAssociative(
                        'SELECT g.id AS grupo_id,
                            GROUP_CONCAT(DISTINCT CONCAT(d.nome, CHAR(9), IFNULL(NULLIF(TRIM(d.cor), \'\'), \'#94a3b8\')) ORDER BY d.nome SEPARATOR \'||\') AS disciplinas_membros_raw
                         FROM grupos g
                         LEFT JOIN grupo_alunos ga ON ga.grupo_id = g.id
                         LEFT JOIN professor_aluno pa ON pa.id_professor = g.professor_criador_id AND pa.id_aluno = ga.aluno_id AND pa.status = \'connected\'
                         LEFT JOIN disciplinas d ON d.id = pa.id_materia AND d.nome IS NOT NULL AND TRIM(d.nome) <> \'\'
                         WHERE g.professor_criador_id = ?
                         GROUP BY g.id',
                        [$userId]
                    );
                    foreach ($membrosDisc as $mr) {
                        $gid = (int) ($mr['grupo_id'] ?? 0);
                        if ($gid > 0) {
                            $mapDiscRaw[$gid] = (string) ($mr['disciplinas_membros_raw'] ?? '');
                        }
                    }
                } catch (\Throwable $e) {
                    $mapDiscRaw = [];
                }

                $parseDisciplinasMembrosRaw = static function (?string $raw): array {
                    $out = [];
                    if ($raw === null || $raw === '') {
                        return $out;
                    }
                    foreach (explode('||', $raw) as $chunk) {
                        if ($chunk === '') {
                            continue;
                        }
                        $parts = explode("\t", $chunk, 2);
                        $nome = trim((string) ($parts[0] ?? ''));
                        if ($nome === '') {
                            continue;
                        }
                        $out[] = [
                            'nome' => $nome,
                            'cor' => (string) ($parts[1] ?? '#64748b'),
                        ];
                    }

                    return $out;
                };

                foreach ($grupos as &$grupoRow) {
                    $gid = (int) ($grupoRow['id'] ?? 0);
                    $grupoRow['disciplinas'] = $parseDisciplinasMembrosRaw($mapDiscRaw[$gid] ?? null);
                }
                unset($grupoRow);

                $refinarDisciplinas = \MiniPassageiros\Api\Helpers\ProfessorRefinarDisciplinasHelper::fetchRefinarDisciplinas(
                    $db,
                    (int) $userId
                );

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Grupos obtidos com sucesso!',
                    'data' => $grupos,
                    'refinar_disciplinas' => $refinarDisciplinas,
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /grupos - (Professor) Cria um novo grupo
        $group->post('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem criar grupos');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['nome'])) {
                    throw new Exception('Nome do grupo é obrigatório');
                }

                // Persistir disciplina no grupo (se enviada). Aceita 0 como ID válido.
                $disciplinaId = 0;
                if (is_array($data) && array_key_exists('disciplina_id', $data)) {
                    $disciplinaId = (int) ($data['disciplina_id'] ?? 0);
                    if ($disciplinaId < 0) {
                        $disciplinaId = 0;
                    }
                    try {
                        $hasDiscCol = (bool) $db->fetchOne(
                            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grupos' AND COLUMN_NAME = 'disciplina_id' LIMIT 1"
                        );
                        if (!$hasDiscCol) {
                            $db->executeStatement('ALTER TABLE grupos ADD COLUMN disciplina_id INT NULL');
                        }
                    } catch (\Throwable $e) {
                    }
                }
                
                $insertGrupo = [
                    'nome' => $data['nome'],
                    'professor_criador_id' => $userId
                ];
                if (is_array($data) && array_key_exists('disciplina_id', $data)) {
                    $insertGrupo['disciplina_id'] = $disciplinaId;
                }
                $db->insert('grupos', $insertGrupo);
                
                $grupoId = $db->lastInsertId();
                
                // Adicionar alunos ao grupo se fornecidos
                if (!empty($data['alunos']) && is_array($data['alunos'])) {
                    foreach ($data['alunos'] as $alunoId) {
                        $db->insert('grupo_alunos', [
                            'grupo_id' => $grupoId,
                            'aluno_id' => $alunoId
                        ]);
                    }
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Grupo criado com sucesso!',
                    'data' => ['id' => $grupoId]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /grupos/:id - (Professor) Detalhes de um grupo, membros, atribuições e estatísticas (dashboard)
        $group->get('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $grupoId = (int) ($args['id'] ?? 0);
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem ver detalhes de grupos');
                }
                if ($grupoId < 1) {
                    throw new Exception('Identificador de grupo inválido');
                }
                
                // Buscar dados do grupo
                $grupo = $db->fetchAssociative(
                    'SELECT * FROM grupos WHERE id = ? AND professor_criador_id = ?',
                    [$grupoId, $userId]
                );
                
                if (!$grupo) {
                    throw new Exception('Grupo não encontrado');
                }
                
                // Membros com escola / ano (perfil dashboard)
                $alunos = $db->fetchAllAssociative(
                    'SELECT u.id, u.nome_completo, u.email, u.codigo_unico,
                            u.ano_letivo AS ano_letivo_texto,
                            e.nome AS escola_nome
                     FROM usuarios u
                     INNER JOIN grupo_alunos ga ON u.id = ga.aluno_id
                     LEFT JOIN escolas e ON u.escola_id = e.id
                     WHERE ga.grupo_id = ?
                     ORDER BY u.nome_completo ASC',
                    [$grupoId]
                );
                
                $totalAlunos = count($alunos);
                
                // Progresso por aluno: respostas a atividades atribuídas a este grupo
                $atividadeIdsGrupo = $db->fetchFirstColumn(
                    'SELECT DISTINCT atividade_id FROM atividades_atribuidas WHERE grupo_id = ?',
                    [$grupoId]
                );
                $totalAtividadesGrupo = count($atividadeIdsGrupo);
                
                foreach ($alunos as $k => $row) {
                    $alunoId = (int) ($row['id'] ?? 0);
                    $pct = null;
                    if ($alunoId > 0 && $totalAtividadesGrupo > 0) {
                        $completas = (int) $db->fetchOne(
                            'SELECT COUNT(DISTINCT uar.atividade_id)
                             FROM usuarios_atividades_respostas uar
                             WHERE uar.usuario_id = ?
                               AND uar.atividade_id IN (
                                   SELECT atividade_id FROM atividades_atribuidas WHERE grupo_id = ?
                               )
                               AND uar.nota IS NOT NULL',
                            [$alunoId, $grupoId]
                        );
                        $pct = (int) round(min(100, max(0, ($completas / $totalAtividadesGrupo) * 100)));
                    }
                    $alunos[$k]['progresso_pct'] = $pct;
                }
                
                // Atribuições ao grupo (lista + fração respostas / alunos)
                $atribuicoes = [];
                try {
                    // Subquery do `ano_letivo_label` (mockup Jun 2026: chip "5º Ano"):
                    // retorna o primeiro `anos_letivos.nome` associado à atividade
                    // via `atividades_anos_letivos` (atividades podem ter múltiplos
                    // anos — o frontend só mostra o primeiro). Se a atividade não
                    // tem entradas em `atividades_anos_letivos`, faz fallback para
                    // `atividades.ano_letivo_id` (campo legado).
                    $atribuicoes = $db->fetchAllAssociative(
                        'SELECT aa.id, aa.atividade_id, aa.status_geral, aa.data_atribuicao,
                                a.titulo,
                                a.disciplina_id AS disciplina_id,
                                COALESCE(a.eh_rascunho, 0) AS atividade_eh_rascunho,
                                d.nome AS disciplina_nome,
                                IFNULL(NULLIF(TRIM(d.cor), \'\'), \'#64748b\') AS disciplina_cor,
                                IFNULL(NULLIF(TRIM(d.cor_background), \'\'), \'\') AS disciplina_cor_background,
                                (
                                    SELECT al.nome
                                    FROM atividades_anos_letivos aal
                                    INNER JOIN anos_letivos al ON al.id = aal.ano_letivo_id
                                    WHERE aal.atividade_id = a.id
                                    ORDER BY aal.ano_letivo_id ASC
                                    LIMIT 1
                                ) AS ano_letivo_label_assoc,
                                (
                                    SELECT al2.nome FROM anos_letivos al2 WHERE al2.id = a.ano_letivo_id
                                ) AS ano_letivo_label_legacy,
                                (SELECT COUNT(DISTINCT ga2.aluno_id) FROM grupo_alunos ga2 WHERE ga2.grupo_id = aa.grupo_id) AS alunos_grupo_total,
                                (SELECT COUNT(DISTINCT uar.usuario_id)
                                 FROM usuarios_atividades_respostas uar
                                 INNER JOIN grupo_alunos ga3 ON ga3.aluno_id = uar.usuario_id AND ga3.grupo_id = aa.grupo_id
                                 WHERE uar.atividade_id = aa.atividade_id) AS alunos_com_resposta
                         FROM atividades_atribuidas aa
                         INNER JOIN atividades a ON a.id = aa.atividade_id
                         LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                         WHERE aa.grupo_id = ?
                         ORDER BY aa.data_atribuicao DESC
                         LIMIT 80',
                        [$grupoId]
                    );
                } catch (\Throwable $e) {
                    $atribuicoes = [];
                }
                
                foreach ($atribuicoes as $k => $at) {
                    $tot = (int) ($at['alunos_grupo_total'] ?? 0);
                    $com = (int) ($at['alunos_com_resposta'] ?? 0);
                    $atribuicoes[$k]['fracao_label'] = $tot > 0 ? ($com . '/' . $tot) : '—';

                    // Consolida `ano_letivo_label` com fallback (assoc → legacy).
                    // Campos auxiliares são removidos para manter o payload limpo.
                    $assocLabel = trim((string) ($at['ano_letivo_label_assoc'] ?? ''));
                    $legacyLabel = trim((string) ($at['ano_letivo_label_legacy'] ?? ''));
                    $atribuicoes[$k]['ano_letivo_label'] = $assocLabel !== '' ? $assocLabel : $legacyLabel;
                    unset($atribuicoes[$k]['ano_letivo_label_assoc'], $atribuicoes[$k]['ano_letivo_label_legacy']);
                }
                
                // Estatísticas laterais
                $totalAtrib = count($atribuicoes);
                $conclAtrib = 0;
                $somaEng = 0.0;
                $engCount = 0;
                foreach ($atribuicoes as $at) {
                    $st = strtolower((string) ($at['status_geral'] ?? ''));
                    if (strpos($st, 'conclu') !== false) {
                        $conclAtrib++;
                    }
                    $tot = (int) ($at['alunos_grupo_total'] ?? 0);
                    $com = (int) ($at['alunos_com_resposta'] ?? 0);
                    if ($tot > 0) {
                        $somaEng += ($com / $tot) * 100;
                        $engCount++;
                    }
                }
                $engajamentoPct = $engCount > 0 ? (int) round($somaEng / $engCount) : 0;
                $completosPct = $totalAtrib > 0 ? (int) round(($conclAtrib / $totalAtrib) * 100) : 0;
                
                $aproveitamentoPct = null;
                try {
                    $mediaNotas = $db->fetchOne(
                        'SELECT AVG(uar.nota)
                         FROM usuarios_atividades_respostas uar
                         INNER JOIN grupo_alunos ga ON ga.aluno_id = uar.usuario_id AND ga.grupo_id = ?
                         INNER JOIN atividades_atribuidas aa ON aa.grupo_id = ga.grupo_id AND aa.atividade_id = uar.atividade_id
                         WHERE uar.nota IS NOT NULL',
                        [$grupoId]
                    );
                    if ($mediaNotas !== null && $mediaNotas !== '') {
                        // Nota já é armazenada na escala 0–100.
                        $aproveitamentoPct = (int) round(min(100, max(0, (float) $mediaNotas)));
                    }
                } catch (\Throwable $e) {
                    $aproveitamentoPct = null;
                }
                if ($aproveitamentoPct === null) {
                    $aproveitamentoPct = 0;
                }

                // Estatísticas por disciplina (para carrossel no UI)
                $estatisticasDisciplinas = [];
                try {
                    $byDisc = [];
                    foreach ($atribuicoes as $at) {
                        $discId = $at['disciplina_id'] !== null ? (int) $at['disciplina_id'] : 0;
                        $discNome = trim((string) ($at['disciplina_nome'] ?? ''));
                        $discCor = trim((string) ($at['disciplina_cor'] ?? '#64748b'));
                        $discBg = trim((string) ($at['disciplina_cor_background'] ?? ''));
                        if ($discNome === '') {
                            $discNome = $discId > 0 ? 'Disciplina' : 'Sem disciplina';
                        }
                        $key = (string) $discId . '|' . mb_strtolower($discNome);
                        if (!isset($byDisc[$key])) {
                            $byDisc[$key] = [
                                'disciplina_id' => $discId,
                                'disciplina_nome' => $discNome,
                                'disciplina_cor' => ($discCor !== '' ? $discCor : '#64748b'),
                                'disciplina_cor_background' => $discBg,
                                'total_atividades' => 0,
                                'concluidas' => 0,
                                'eng_soma' => 0.0,
                                'eng_count' => 0,
                            ];
                        }
                        $byDisc[$key]['total_atividades']++;
                        $st = strtolower((string) ($at['status_geral'] ?? ''));
                        if (strpos($st, 'conclu') !== false) {
                            $byDisc[$key]['concluidas']++;
                        }
                        $tot = (int) ($at['alunos_grupo_total'] ?? 0);
                        $com = (int) ($at['alunos_com_resposta'] ?? 0);
                        if ($tot > 0) {
                            $byDisc[$key]['eng_soma'] += ($com / $tot) * 100;
                            $byDisc[$key]['eng_count']++;
                        }
                    }

                    foreach ($byDisc as $key => $agg) {
                        $discId = (int) ($agg['disciplina_id'] ?? 0);
                        $totalAt = (int) ($agg['total_atividades'] ?? 0);
                        $concl = (int) ($agg['concluidas'] ?? 0);
                        $engCountD = (int) ($agg['eng_count'] ?? 0);
                        $engajD = $engCountD > 0 ? (int) round(((float) $agg['eng_soma']) / $engCountD) : 0;
                        $completosD = $totalAt > 0 ? (int) round(($concl / $totalAt) * 100) : 0;

                        $aprovD = 0;
                        try {
                            if ($discId > 0) {
                                $mediaDisc = $db->fetchOne(
                                    'SELECT AVG(uar.nota)
                                     FROM usuarios_atividades_respostas uar
                                     INNER JOIN grupo_alunos ga ON ga.aluno_id = uar.usuario_id AND ga.grupo_id = ?
                                     INNER JOIN atividades a ON a.id = uar.atividade_id
                                     INNER JOIN atividades_atribuidas aa ON aa.grupo_id = ga.grupo_id AND aa.atividade_id = uar.atividade_id
                                     WHERE uar.nota IS NOT NULL AND a.disciplina_id = ?',
                                    [$grupoId, $discId]
                                );
                            } else {
                                $mediaDisc = $db->fetchOne(
                                    'SELECT AVG(uar.nota)
                                     FROM usuarios_atividades_respostas uar
                                     INNER JOIN grupo_alunos ga ON ga.aluno_id = uar.usuario_id AND ga.grupo_id = ?
                                     INNER JOIN atividades a ON a.id = uar.atividade_id
                                     INNER JOIN atividades_atribuidas aa ON aa.grupo_id = ga.grupo_id AND aa.atividade_id = uar.atividade_id
                                     WHERE uar.nota IS NOT NULL AND (a.disciplina_id IS NULL OR a.disciplina_id = 0)',
                                    [$grupoId]
                                );
                            }
                            if ($mediaDisc !== null && $mediaDisc !== '') {
                                $aprovD = (int) round(min(100, max(0, (float) $mediaDisc)));
                            }
                        } catch (\Throwable $e) {
                            $aprovD = 0;
                        }

                        $estatisticasDisciplinas[] = [
                            'disciplina_id' => $discId,
                            'disciplina_nome' => (string) ($agg['disciplina_nome'] ?? 'Disciplina'),
                            'disciplina_cor' => (string) ($agg['disciplina_cor'] ?? '#64748b'),
                            'disciplina_cor_background' => (string) ($agg['disciplina_cor_background'] ?? ''),
                            'total_atividades' => $totalAt,
                            'total_alunos' => $totalAlunos,
                            'engajamento_pct' => $engajD,
                            'aproveitamento_pct' => $aprovD,
                            'completos_pct' => $completosD,
                        ];
                    }
                } catch (\Throwable $e) {
                    $estatisticasDisciplinas = [];
                }
                
                // Pill disciplina: grupo.disciplina_id → fallback última atribuição
                $disciplinaDestaque = null;
                $discGrupoId = isset($grupo['disciplina_id']) ? (int) $grupo['disciplina_id'] : 0;
                if ($discGrupoId > 0) {
                    try {
                        $dRow = $db->fetchAssociative(
                            'SELECT id, nome, cor, cor_background FROM disciplinas WHERE id = ?',
                            [$discGrupoId]
                        );
                        if ($dRow && trim((string) ($dRow['nome'] ?? '')) !== '') {
                            $disciplinaDestaque = [
                                'id' => (int) $dRow['id'],
                                'nome' => trim((string) $dRow['nome']),
                                'cor' => trim((string) ($dRow['cor'] ?? '')) ?: '#64748b',
                                'cor_background' => trim((string) ($dRow['cor_background'] ?? '')) ?: null,
                            ];
                        }
                    } catch (\Throwable $e) {
                        $disciplinaDestaque = null;
                    }
                }
                if (!$disciplinaDestaque) {
                    foreach ($atribuicoes as $at) {
                        $nom = trim((string) ($at['disciplina_nome'] ?? ''));
                        $cor = trim((string) ($at['disciplina_cor'] ?? ''));
                        $corBg = trim((string) ($at['disciplina_cor_background'] ?? ''));
                        if ($nom !== '') {
                            $disciplinaDestaque = [
                                'id' => $at['disciplina_id'] !== null ? (int) $at['disciplina_id'] : null,
                                'nome' => $nom,
                                'cor' => ($cor !== '' ? $cor : '#64748b'),
                                'cor_background' => ($corBg !== '' ? $corBg : null),
                            ];
                            break;
                        }
                    }
                }
                
                $criadoEm = $grupo['criado_em'] ?? null;
                $criadoFormatado = '';
                if ($criadoEm) {
                    try {
                        $dt = new \DateTime((string) $criadoEm);
                        $criadoFormatado = $dt->format('d \d\e F \d\e Y');
                        $criadoFormatado = str_replace(
                            ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
                            ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'],
                            $criadoFormatado
                        );
                    } catch (\Throwable $e) {
                        $criadoFormatado = (string) $criadoEm;
                    }
                }
                
                $grupo['alunos'] = $alunos;
                $grupo['atribuicoes'] = $atribuicoes;
                $grupo['disciplina_destaque'] = $disciplinaDestaque;
                $grupo['criado_em_formatado'] = $criadoFormatado;
                $grupo['estatisticas'] = [
                    'total_alunos' => $totalAlunos,
                    'engajamento_pct' => $engajamentoPct,
                    'aproveitamento_pct' => $aproveitamentoPct,
                    'completos_pct' => $completosPct,
                    'disciplinas' => $estatisticasDisciplinas,
                ];
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Grupo obtido com sucesso!',
                    'data' => $grupo
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(404);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // PUT /grupos/:id - (Professor) Atualiza um grupo
        $group->put('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $grupoId = $args['id'];
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem atualizar grupos');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                // Verificar se grupo existe e pertence ao professor
                $grupo = $db->fetchAssociative(
                    'SELECT id FROM grupos WHERE id = ? AND professor_criador_id = ?',
                    [$grupoId, $userId]
                );
                
                if (!$grupo) {
                    throw new Exception('Grupo não encontrado');
                }
                
                // Atualizar nome se fornecido
                if (isset($data['nome'])) {
                    $db->update('grupos', ['nome' => $data['nome']], ['id' => $grupoId]);
                }

                // Atualizar disciplina se fornecida
                if (array_key_exists('disciplina_id', $data)) {
                    $disciplinaId = $data['disciplina_id'];
                    $disciplinaId = ($disciplinaId === null || $disciplinaId === '') ? null : (int) $disciplinaId;
                    $db->update('grupos', ['disciplina_id' => $disciplinaId], ['id' => $grupoId]);
                }
                
                // Atualizar alunos se fornecidos
                if (isset($data['alunos']) && is_array($data['alunos'])) {
                    // Remover associações existentes
                    $db->delete('grupo_alunos', ['grupo_id' => $grupoId]);
                    
                    // Adicionar novas associações
                    foreach ($data['alunos'] as $alunoId) {
                        $db->insert('grupo_alunos', [
                            'grupo_id' => $grupoId,
                            'aluno_id' => $alunoId
                        ]);
                    }
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Grupo atualizado com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // DELETE /grupos/:id - (Professor) Exclui um grupo
        $group->delete('/{id}', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                $grupoId = $args['id'];
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem excluir grupos');
                }
                
                // Verificar se grupo existe e pertence ao professor
                $grupo = $db->fetchAssociative(
                    'SELECT id FROM grupos WHERE id = ? AND professor_criador_id = ?',
                    [$grupoId, $userId]
                );
                
                if (!$grupo) {
                    throw new Exception('Grupo não encontrado');
                }
                
                // Verificar se há atribuições ativas para este grupo
                $atribuicoes = $db->fetchAllAssociative(
                    'SELECT id FROM atividades_atribuidas WHERE grupo_id = ?',
                    [$grupoId]
                );
                
                if (!empty($atribuicoes)) {
                    throw new Exception('Não é possível excluir grupo que possui atribuições ativas');
                }
                
                $db->delete('grupos', ['id' => $grupoId]);
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Grupo eliminado com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
    });
    
    // ============================================
    // 2.6. ATRIBUIÇÕES E RESPOSTAS (/atribuicoes)
    // ============================================
    
    $group->group('/atribuicoes', function (RouteCollectorProxy $group) use ($db, $twig) {

        // GET /atribuicoes/convite-aluno/aceitar?token=... - Aluno aceita convite do professor (para disciplina específica)
        $group->get('/convite-aluno/aceitar', function ($request, $response) use ($db) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower(trim((string) ($request->getAttribute('user_type') ?? '')));
                if ($userType !== 'aluno' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas alunos podem aceitar convites');
                }

                $q = $request->getQueryParams();
                $token = isset($q['token']) ? trim((string) $q['token']) : '';
                if ($token === '') {
                    throw new Exception('Token ausente');
                }

                $notif = $db->fetchAssociative(
                    "SELECT id, remetente_id, entidade_id, dados_extra
                     FROM notificacoes
                     WHERE destinatario_id = ?
                       AND tipo_notificacao = 'convite_aluno_professor'
                       AND arquivada_em IS NULL
                       AND JSON_UNQUOTE(JSON_EXTRACT(dados_extra, '$.token')) = ?
                     ORDER BY criado_em DESC
                     LIMIT 1",
                    [$userId, $token]
                );
                if (!$notif) {
                    throw new Exception('Convite inválido, expirado ou cancelado.');
                }

                $dados = json_decode((string) ($notif['dados_extra'] ?? ''), true);
                if (!is_array($dados)) {
                    throw new Exception('Convite inválido.');
                }
                $decRaw = strtolower(trim((string) ($dados['decisao'] ?? '')));
                if ($decRaw === 'aceito' || $decRaw === 'recusado') {
                    throw new Exception('Convite já foi decidido e não pode ser alterado.');
                }
                $exp = isset($dados['expires_at']) ? (string) $dados['expires_at'] : '';
                if ($exp !== '' && strtotime($exp) !== false && time() > strtotime($exp)) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite expirado.');
                }

                $idInteracao = (int) ($notif['entidade_id'] ?? 0);
                if ($idInteracao <= 0) {
                    throw new Exception('Convite inválido.');
                }

                $pa = $db->fetchAssociative(
                    'SELECT id_interacao, id_professor, id_aluno, id_materia, status
                     FROM professor_aluno
                     WHERE id_interacao = ?
                     LIMIT 1',
                    [$idInteracao]
                );
                if (!$pa) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite cancelado.');
                }
                if ((int) ($pa['id_aluno'] ?? 0) !== $userId) {
                    throw new Exception('Convite não pertence a este aluno.');
                }

                $st = (string) ($pa['status'] ?? '');
                if ($st !== 'connected') {
                    $db->update('professor_aluno', ['status' => 'connected'], ['id_interacao' => $idInteracao]);
                }

                // Também garantir o vínculo tutor↔aprendiz para aparecer em /vinculos/alunos (Meus Alunos do professor).
                try {
                    $profId = (int) ($pa['id_professor'] ?? 0);
                    if ($profId > 0 && $userId > 0) {
                        $vt = $db->fetchAssociative(
                            'SELECT id, status FROM vinculos_tutor_aprendiz WHERE professor_id = ? AND aluno_id = ? LIMIT 1',
                            [$profId, $userId]
                        );
                        if (!$vt) {
                            $db->insert('vinculos_tutor_aprendiz', [
                                'professor_id' => $profId,
                                'aluno_id' => $userId,
                                'status' => 'ativo',
                                'created_at' => date('Y-m-d H:i:s'),
                                'updated_at' => date('Y-m-d H:i:s'),
                            ]);
                        } else {
                            $stV = isset($vt['status']) ? (string) $vt['status'] : '';
                            if ($stV !== 'ativo') {
                                $db->update(
                                    'vinculos_tutor_aprendiz',
                                    ['status' => 'ativo', 'updated_at' => date('Y-m-d H:i:s')],
                                    ['id' => (int) ($vt['id'] ?? 0)]
                                );
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Não falhar o aceite se a sincronização do vínculo falhar.
                }
                // Gravar decisão no dados_extra para exibição no painel/e-mail.
                $dados['decisao'] = 'aceito';
                $dados['decidido_em'] = date('Y-m-d H:i:s');
                $db->update('notificacoes', [
                    'lida' => 1,
                    'arquivada_em' => date('Y-m-d H:i:s'),
                    'dados_extra' => json_encode($dados, JSON_UNESCAPED_UNICODE),
                ], ['id' => (int) $notif['id']]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite aceito com sucesso!'
                ]));
                return $response;
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
        });

        // GET /atribuicoes/convite-aluno/recusar?token=... - Aluno recusa convite do professor (remove professor_aluno + arquiva notificação)
        $group->get('/convite-aluno/recusar', function ($request, $response) use ($db) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = strtolower(trim((string) ($request->getAttribute('user_type') ?? '')));
                if ($userType !== 'aluno' || $userId <= 0) {
                    throw new Exception('Acesso negado: apenas alunos podem recusar convites');
                }

                $q = $request->getQueryParams();
                $token = isset($q['token']) ? trim((string) $q['token']) : '';
                if ($token === '') {
                    throw new Exception('Token ausente');
                }

                $notif = $db->fetchAssociative(
                    "SELECT id, remetente_id, entidade_id, dados_extra
                     FROM notificacoes
                     WHERE destinatario_id = ?
                       AND tipo_notificacao = 'convite_aluno_professor'
                       AND arquivada_em IS NULL
                       AND JSON_UNQUOTE(JSON_EXTRACT(dados_extra, '$.token')) = ?
                     ORDER BY criado_em DESC
                     LIMIT 1",
                    [$userId, $token]
                );
                if (!$notif) {
                    throw new Exception('Convite inválido, expirado ou cancelado.');
                }

                $dados = json_decode((string) ($notif['dados_extra'] ?? ''), true);
                if (!is_array($dados)) {
                    throw new Exception('Convite inválido.');
                }
                $decRaw = strtolower(trim((string) ($dados['decisao'] ?? '')));
                if ($decRaw === 'aceito' || $decRaw === 'recusado') {
                    throw new Exception('Convite já foi decidido e não pode ser alterado.');
                }
                $exp = isset($dados['expires_at']) ? (string) $dados['expires_at'] : '';
                if ($exp !== '' && strtotime($exp) !== false && time() > strtotime($exp)) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite expirado.');
                }

                $idInteracao = (int) ($notif['entidade_id'] ?? 0);
                if ($idInteracao <= 0) {
                    throw new Exception('Convite inválido.');
                }

                $pa = $db->fetchAssociative(
                    'SELECT id_interacao, id_aluno, status
                     FROM professor_aluno
                     WHERE id_interacao = ?
                     LIMIT 1',
                    [$idInteracao]
                );
                if (!$pa) {
                    $db->update('notificacoes', ['arquivada_em' => date('Y-m-d H:i:s')], ['id' => (int) $notif['id']]);
                    throw new Exception('Convite cancelado.');
                }
                if ((int) ($pa['id_aluno'] ?? 0) !== $userId) {
                    throw new Exception('Convite não pertence a este aluno.');
                }

                $st = (string) ($pa['status'] ?? '');
                if ($st !== 'connected') {
                    $db->delete('professor_aluno', ['id_interacao' => $idInteracao]);
                }
                // Gravar decisão no dados_extra para exibição no painel/e-mail.
                $dados['decisao'] = 'recusado';
                $dados['decidido_em'] = date('Y-m-d H:i:s');
                $db->update('notificacoes', [
                    'lida' => 1,
                    'arquivada_em' => date('Y-m-d H:i:s'),
                    'dados_extra' => json_encode($dados, JSON_UNESCAPED_UNICODE),
                ], ['id' => (int) $notif['id']]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Convite recusado.'
                ]));
                return $response;
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
        });
        
        // POST /atribuicoes - (Professor) Atribui uma atividade a um aluno ou grupo
        $group->post('', function ($request, $response) use ($db, $twig) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem atribuir atividades');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['atividade_id'])) {
                    throw new Exception('ID da atividade é obrigatório');
                }
                
                if (empty($data['aluno_id']) && empty($data['grupo_id'])) {
                    throw new Exception('É necessário especificar um aluno ou grupo');
                }
                
                if (!empty($data['aluno_id']) && !empty($data['grupo_id'])) {
                    throw new Exception('Especifique apenas um aluno OU um grupo');
                }
                
                // Verificar se a atividade existe e pertence ao professor (título/descrição para notificação)
                $atividade = $db->fetchAssociative(
                    'SELECT id, disciplina_id, titulo, descricao FROM atividades WHERE id = ? AND professor_id = ?',
                    [$data['atividade_id'], $userId]
                );
                
                if (!$atividade) {
                    throw new Exception('Atividade não encontrada ou sem permissão para a atribuir');
                }
                
                // Verificar se já existe atribuição
                $existingAtribuicao = $db->fetchAssociative(
                    'SELECT id FROM atividades_atribuidas 
                     WHERE atividade_id = ? AND professor_id = ? AND (aluno_id = ? OR grupo_id = ?)',
                    [$data['atividade_id'], $userId, $data['aluno_id'] ?? null, $data['grupo_id'] ?? null]
                );
                
                if ($existingAtribuicao) {
                    throw new Exception('Esta atividade já foi atribuída para este aluno/grupo');
                }
                
                $db->insert('atividades_atribuidas', [
                    'atividade_id' => $data['atividade_id'],
                    'professor_id' => $userId,
                    'aluno_id' => $data['aluno_id'] ?? null,
                    'grupo_id' => $data['grupo_id'] ?? null,
                    'status_geral' => 'pendente'
                ]);
                
                $atribuicaoId = (int) $db->lastInsertId();

                $disciplinaNome = '';
                try {
                    $disciplinaNome = trim((string) ($db->fetchOne(
                        'SELECT d.nome FROM disciplinas d INNER JOIN atividades a ON a.disciplina_id = d.id WHERE a.id = ? LIMIT 1',
                        [(int) $data['atividade_id']]
                    ) ?? ''));
                } catch (\Throwable $e) {
                    $disciplinaNome = '';
                }

                $atividadePayload = [
                    'id' => (int) ($atividade['id'] ?? 0),
                    'titulo' => (string) ($atividade['titulo'] ?? 'Atividade'),
                    'disciplina' => $disciplinaNome,
                    'descricao' => (string) ($atividade['descricao'] ?? ''),
                ];
                $tituloAtividadeNotif = (string) ($atividade['titulo'] ?? 'Atividade');
                $linkAtribNotif = '/atribuicoes/' . $atribuicaoId;

                $grupoNomeNotif = '';
                if (!empty($data['grupo_id'])) {
                    try {
                        $grupoNomeNotif = trim((string) ($db->fetchOne(
                            'SELECT nome FROM grupos WHERE id = ? LIMIT 1',
                            [(int) $data['grupo_id']]
                        ) ?? ''));
                    } catch (\Throwable $e) {
                        $grupoNomeNotif = '';
                    }
                }

                // Notificações conforme preferências (plataforma / e-mail)
                $destinatarioId = $data['aluno_id'] ?? null;
                $emailSvcAtrib = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                $notificarNovaAtrib = static function (int $destId, string $tipoNotif) use (
                    $db,
                    $emailSvcAtrib,
                    $userId,
                    $linkAtribNotif,
                    $atividadePayload,
                    $tituloAtividadeNotif,
                    $grupoNomeNotif,
                    $data
                ): void {
                    // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                    $plat = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $destId, $tipoNotif);
                    $mail = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $destId, $tipoNotif);
                    if (!$plat && !$mail) {
                        return;
                    }

                    if ($tipoNotif === 'nova_atividade_grupo') {
                        $payloadExtra = [
                            'grupo_id' => (int) ($data['grupo_id'] ?? 0),
                            'grupo_nome' => $grupoNomeNotif,
                            'atividades' => [$atividadePayload],
                        ];
                        $mensagem = 'Nova atividade atribuída ao grupo: ' . $tituloAtividadeNotif;
                    } else {
                        $payloadExtra = [
                            'atividade_id' => (int) ($atividadePayload['id'] ?? 0),
                            'atividade_titulo' => $tituloAtividadeNotif,
                            'disciplina' => (string) ($atividadePayload['disciplina'] ?? ''),
                            'descricao' => (string) ($atividadePayload['descricao'] ?? ''),
                            'atividades' => [$atividadePayload],
                        ];
                        $mensagem = 'Nova atividade atribuída: ' . $tituloAtividadeNotif;
                    }
                    $dadosExtraJson = json_encode($payloadExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                    $rowInsert = [
                        'destinatario_id' => $destId,
                        'remetente_id' => $userId,
                        'tipo_notificacao' => $tipoNotif,
                        'mensagem' => $mensagem,
                        'link_relacionado' => $linkAtribNotif,
                        'dados_extra' => $dadosExtraJson !== false ? $dadosExtraJson : null,
                    ];
                    if ($rowInsert['dados_extra'] === null) {
                        unset($rowInsert['dados_extra']);
                    }

                    if ($plat) {
                        \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, $rowInsert);

                        return;
                    }
                    $emailRow = [
                        'tipo_notificacao' => $tipoNotif,
                        'mensagem' => $mensagem,
                        'link_relacionado' => $linkAtribNotif,
                        'remetente_id' => $userId,
                        'dados_extra' => $payloadExtra,
                    ];
                    $emailSvcAtrib->enviarEmailComLinhaSintetica($destId, $emailRow);
                };
                if ($data['grupo_id']) {
                    $alunosGrupo = $db->fetchAllAssociative(
                        'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                        [$data['grupo_id']]
                    );
                    foreach ($alunosGrupo as $aluno) {
                        // Se o professor ainda não tem conexão por disciplina com este aluno, criar convite professor→aluno.
                        $discId = (int) ($atividade['disciplina_id'] ?? 0);
                        if ($discId >= 0) {
                            try {
                                $pa = $db->fetchAssociative(
                                    'SELECT id_interacao, status FROM professor_aluno
                                     WHERE id_professor = ? AND id_aluno = ? AND id_materia = ?
                                     LIMIT 1',
                                    [$userId, (int) $aluno['aluno_id'], $discId]
                                );
                                $st = $pa ? (string) ($pa['status'] ?? '') : '';
                                if ($st !== 'connected') {
                                    if ($pa) {
                                        $db->update('professor_aluno', ['status' => 'pending_recebido'], ['id_interacao' => (int) $pa['id_interacao']]);
                                        $idInteracao = (int) $pa['id_interacao'];
                                    } else {
                                        $db->insert('professor_aluno', [
                                            'id_professor' => $userId,
                                            'id_materia' => $discId,
                                            'id_aluno' => (int) $aluno['aluno_id'],
                                            'status' => 'pending_recebido',
                                        ]);
                                        $idInteracao = (int) $db->lastInsertId();
                                    }

                                    $tokenConv = bin2hex(random_bytes(16));
                                    $expiresAt = (new \DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
                                    $dadosExtra = [
                                        'token' => $tokenConv,
                                        'expires_at' => $expiresAt,
                                        'professor_id' => (int) $userId,
                                        'aluno_id' => (int) $aluno['aluno_id'],
                                        'materia_id' => $discId,
                                        'id_interacao' => $idInteracao,
                                    ];
                                    // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                                    $tipoConv = 'convite_aluno_professor';
                                    $platA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $aluno['aluno_id'], $tipoConv);
                                    $mailA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $aluno['aluno_id'], $tipoConv);
                                    $link = '/api/v1/atribuicoes/convite-aluno/aceitar?token=' . urlencode($tokenConv);
                                    $msg = 'Convite do professor para vínculo em disciplina.';
                                    if ($platA) {
                                        \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                                            'destinatario_id' => (int) $aluno['aluno_id'],
                                            'remetente_id' => (int) $userId,
                                            'tipo_notificacao' => $tipoConv,
                                            'mensagem' => $msg,
                                            'link_relacionado' => $link,
                                            'entidade_tipo' => 'professor_aluno',
                                            'entidade_id' => $idInteracao,
                                            'dados_extra' => json_encode($dadosExtra, JSON_UNESCAPED_UNICODE),
                                        ]);
                                    } elseif ($mailA) {
                                        $emailSvcAtrib->enviarEmailComLinhaSintetica((int) $aluno['aluno_id'], [
                                            'tipo_notificacao' => $tipoConv,
                                            'mensagem' => $msg,
                                            'link_relacionado' => $link,
                                            'remetente_id' => (int) $userId,
                                            'dados_extra' => $dadosExtra,
                                        ]);
                                    }
                                }
                            } catch (\Throwable $e) {
                            }
                        }
                        $notificarNovaAtrib((int) $aluno['aluno_id'], 'nova_atividade_grupo');
                    }
                } else {
                    // Convite professor→aluno (atribuição individual) se não houver conexão por disciplina
                    $discId = (int) ($atividade['disciplina_id'] ?? 0);
                    if ($discId >= 0 && $destinatarioId) {
                        try {
                            $pa = $db->fetchAssociative(
                                'SELECT id_interacao, status FROM professor_aluno
                                 WHERE id_professor = ? AND id_aluno = ? AND id_materia = ?
                                 LIMIT 1',
                                [$userId, (int) $destinatarioId, $discId]
                            );
                            $st = $pa ? (string) ($pa['status'] ?? '') : '';
                            if ($st !== 'connected') {
                                if ($pa) {
                                    $db->update('professor_aluno', ['status' => 'pending_recebido'], ['id_interacao' => (int) $pa['id_interacao']]);
                                    $idInteracao = (int) $pa['id_interacao'];
                                } else {
                                    $db->insert('professor_aluno', [
                                        'id_professor' => $userId,
                                        'id_materia' => $discId,
                                        'id_aluno' => (int) $destinatarioId,
                                        'status' => 'pending_recebido',
                                    ]);
                                    $idInteracao = (int) $db->lastInsertId();
                                }

                                $tokenConv = bin2hex(random_bytes(16));
                                $expiresAt = (new \DateTimeImmutable('+7 days'))->format('Y-m-d H:i:s');
                                $dadosExtra = [
                                    'token' => $tokenConv,
                                    'expires_at' => $expiresAt,
                                    'professor_id' => (int) $userId,
                                    'aluno_id' => (int) $destinatarioId,
                                    'materia_id' => $discId,
                                    'id_interacao' => $idInteracao,
                                ];
                                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                                $tipoConv = 'convite_aluno_professor';
                                $platA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $destinatarioId, $tipoConv);
                                $mailA = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $destinatarioId, $tipoConv);
                                $link = '/api/v1/atribuicoes/convite-aluno/aceitar?token=' . urlencode($tokenConv);
                                $msg = 'Convite do professor para vínculo em disciplina.';
                                if ($platA) {
                                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                                        'destinatario_id' => (int) $destinatarioId,
                                        'remetente_id' => (int) $userId,
                                        'tipo_notificacao' => $tipoConv,
                                        'mensagem' => $msg,
                                        'link_relacionado' => $link,
                                        'entidade_tipo' => 'professor_aluno',
                                        'entidade_id' => $idInteracao,
                                        'dados_extra' => json_encode($dadosExtra, JSON_UNESCAPED_UNICODE),
                                    ]);
                                } elseif ($mailA) {
                                    $emailSvcAtrib->enviarEmailComLinhaSintetica((int) $destinatarioId, [
                                        'tipo_notificacao' => $tipoConv,
                                        'mensagem' => $msg,
                                        'link_relacionado' => $link,
                                        'remetente_id' => (int) $userId,
                                        'dados_extra' => $dadosExtra,
                                    ]);
                                }
                            }
                        } catch (\Throwable $e) {
                        }
                    }
                    $notificarNovaAtrib((int) $destinatarioId, 'nova_atividade_individual');
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade atribuída com sucesso!',
                    'data' => ['id' => $atribuicaoId]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });

        // DELETE /atribuicoes/:id - (Professor) Remove uma atribuição (desatribuir)
        $group->delete('/{id:[0-9]+}', function ($request, $response, $args) use ($db) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                if ($userType !== 'professor' || $userId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Acesso negado: apenas professores podem remover atribuições.',
                    ]));
                    return $response->withStatus(403);
                }

                $atribuicaoId = (int) ($args['id'] ?? 0);
                if ($atribuicaoId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Identificador de atribuição inválido.',
                    ]));
                    return $response->withStatus(400);
                }

                $row = $db->fetchAssociative(
                    'SELECT id, professor_id, aluno_id, grupo_id, atividade_id, status_geral
                     FROM atividades_atribuidas
                     WHERE id = ? AND professor_id = ?
                     LIMIT 1',
                    [$atribuicaoId, $userId]
                );
                if (!$row) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Atribuição não encontrada.',
                    ]));
                    return $response->withStatus(404);
                }

                $status = strtolower(trim((string) ($row['status_geral'] ?? '')));
                if ($status !== '' && $status !== 'pendente') {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Só é possível desatribuir atividades pendentes.',
                    ]));
                    return $response->withStatus(400);
                }

                $atividadeId = (int) ($row['atividade_id'] ?? 0);
                $alunoId = (int) ($row['aluno_id'] ?? 0);
                $grupoId = (int) ($row['grupo_id'] ?? 0);

                // Não permitir desatribuir se já houver resposta.
                if ($atividadeId > 0) {
                    if ($alunoId > 0) {
                        $jaRespondeu = (int) ($db->fetchOne(
                            'SELECT COUNT(*) FROM usuarios_atividades_respostas WHERE usuario_id = ? AND atividade_id = ?',
                            [$alunoId, $atividadeId]
                        ) ?? 0);
                        if ($jaRespondeu > 0) {
                            $response->getBody()->write(json_encode([
                                'success' => false,
                                'error' => true,
                                'message' => 'Não é possível desatribuir: já existem respostas para esta atividade.',
                            ]));
                            return $response->withStatus(400);
                        }
                    } elseif ($grupoId > 0) {
                        $jaRespondeuGrupo = (int) ($db->fetchOne(
                            'SELECT COUNT(*)
                             FROM grupo_alunos ga
                             INNER JOIN usuarios_atividades_respostas uar
                               ON uar.usuario_id = ga.aluno_id AND uar.atividade_id = ?
                             WHERE ga.grupo_id = ?',
                            [$atividadeId, $grupoId]
                        ) ?? 0);
                        if ($jaRespondeuGrupo > 0) {
                            $response->getBody()->write(json_encode([
                                'success' => false,
                                'error' => true,
                                'message' => 'Não é possível desatribuir: já existem respostas de alunos do grupo.',
                            ]));
                            return $response->withStatus(400);
                        }
                    }
                }

                $db->delete('atividades_atribuidas', ['id' => $atribuicaoId]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atribuição removida com sucesso.',
                ]));
                return $response->withStatus(200);
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => true,
                    'message' => 'Erro ao remover atribuição: ' . $e->getMessage(),
                ]));
                return $response->withStatus(500);
            }
        });

        // POST /atribuicoes/:id/lembrete - (Professor) Envia lembrete manual ao aluno para uma atribuição pendente
        $group->post('/{id:[0-9]+}/lembrete', function ($request, $response, $args) use ($db, $twig) {
            $response = $response->withHeader('Content-Type', 'application/json');
            try {
                $userId = (int) ($request->getAttribute('user_id') ?? 0);
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                if ($userType !== 'professor' || $userId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Acesso negado: apenas professores podem enviar lembretes.',
                    ]));
                    return $response->withStatus(403);
                }

                $atribuicaoId = (int) ($args['id'] ?? 0);
                if ($atribuicaoId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Identificador de atribuição inválido.',
                    ]));
                    return $response->withStatus(400);
                }

                $row = $db->fetchAssociative(
                    'SELECT aa.id, aa.professor_id, aa.aluno_id, aa.grupo_id, aa.status_geral,
                            a.titulo
                     FROM atividades_atribuidas aa
                     INNER JOIN atividades a ON a.id = aa.atividade_id
                     WHERE aa.id = ? AND aa.professor_id = ?
                     LIMIT 1',
                    [$atribuicaoId, $userId]
                );
                if (!$row) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Atribuição não encontrada.',
                    ]));
                    return $response->withStatus(404);
                }

                $alunoId = (int) ($row['aluno_id'] ?? 0);
                if ($alunoId <= 0) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Esta atribuição não é individual (aluno não definido).',
                    ]));
                    return $response->withStatus(400);
                }

                $status = strtolower(trim((string) ($row['status_geral'] ?? '')));
                if ($status !== 'pendente' && $status !== 'pendente_geral' && $status !== 'pending') {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'message' => 'Só é possível enviar lembrete para atribuições pendentes.',
                    ]));
                    return $response->withStatus(400);
                }

                // Rate limit: 1 lembrete por atribuição a cada 24h
                $recent = $db->fetchOne(
                    'SELECT id FROM notificacoes
                     WHERE tipo_notificacao = ?
                       AND entidade_tipo = ?
                       AND entidade_id = ?
                       AND destinatario_id = ?
                       AND criado_em >= (NOW() - INTERVAL 24 HOUR)
                     LIMIT 1',
                    ['lembrete_atividade', 'atribuicao', $atribuicaoId, $alunoId]
                );
                if ($recent !== false && $recent !== null) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'error' => true,
                        'code' => 429,
                        'message' => 'Já foi enviado um lembrete para esta atividade nas últimas 24 horas.',
                    ]));
                    return $response->withStatus(429);
                }

                $titulo = trim((string) ($row['titulo'] ?? 'Atividade'));
                $msg = $titulo !== '' ? ('Lembrete: tens uma atividade pendente — ' . $titulo) : 'Lembrete: tens uma atividade pendente.';

                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                $emailSvc = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                $plat = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $alunoId, 'lembrete_atividade');
                $mail = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $alunoId, 'lembrete_atividade');

                if ($plat) {
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                        'destinatario_id' => $alunoId,
                        'remetente_id' => $userId,
                        'tipo_notificacao' => 'lembrete_atividade',
                        'mensagem' => $msg,
                        'link_relacionado' => '/atribuicoes',
                        'entidade_tipo' => 'atribuicao',
                        'entidade_id' => $atribuicaoId,
                    ]);
                }
                if ($mail) {
                    $emailSvc->enviarEmailComLinhaSintetica($alunoId, [
                        'tipo_notificacao' => 'lembrete_atividade',
                        'mensagem' => $msg,
                        'link_relacionado' => '/atribuicoes',
                        'entidade_tipo' => 'atribuicao',
                        'entidade_id' => $atribuicaoId,
                        'remetente_id' => $userId,
                    ]);
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Lembrete enviado com sucesso!',
                    'data' => [
                        'atribuicao_id' => $atribuicaoId,
                        'aluno_id' => $alunoId,
                        'cooldown_hours' => 24,
                    ],
                ]));
                return $response;
            } catch (\Throwable $e) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => true,
                    'message' => $e->getMessage(),
                ]));
                return $response->withStatus(500);
            }
        });
        
        // GET /atribuicoes/recebidas - (Aluno) Lista todas as atividades atribuídas a ele
        $group->get('/recebidas', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                
                if ($userType !== 'aluno') {
                    throw new Exception('Acesso negado: apenas alunos podem ver atribuições recebidas');
                }
                
                $atribuicoes = $db->fetchAllAssociative(
                    'SELECT aa.*, a.titulo, a.descricao, a.tipo_template, a.disciplina_id AS disciplina_atividade_id,
                            u.nome_completo as professor_nome, g.nome as grupo_nome
                     FROM atividades_atribuidas aa
                     JOIN atividades a ON aa.atividade_id = a.id
                     JOIN usuarios u ON aa.professor_id = u.id
                     LEFT JOIN grupos g ON aa.grupo_id = g.id
                     WHERE (aa.aluno_id = ? OR aa.grupo_id IN (
                         SELECT grupo_id FROM grupo_alunos WHERE aluno_id = ?
                     ))
                     ORDER BY aa.data_atribuicao DESC',
                    [$userId, $userId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atribuições recebidas obtidas com sucesso!',
                    'data' => [
                        'atribuicoes' => $atribuicoes,
                    ],
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /atribuicoes/enviadas - (Professor) Lista as atividades que ele atribuiu
        $group->get('/enviadas', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem ver atribuições enviadas');
                }
                
                $atribuicoes = $db->fetchAllAssociative(
                    'SELECT aa.*, a.titulo, a.descricao, a.disciplina_id,
                            d.nome as disciplina_nome,
                            d.cor as disciplina_cor,
                            d.cor_background as disciplina_cor_background,
                            u.nome_completo as aluno_nome, g.nome as grupo_nome
                     FROM atividades_atribuidas aa
                     JOIN atividades a ON aa.atividade_id = a.id
                     LEFT JOIN disciplinas d ON a.disciplina_id = d.id
                     LEFT JOIN usuarios u ON aa.aluno_id = u.id
                     LEFT JOIN grupos g ON aa.grupo_id = g.id
                     WHERE aa.professor_id = ?
                     ORDER BY aa.data_atribuicao DESC',
                    [$userId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atribuições enviadas obtidas com sucesso!',
                    'data' => [
                        'atribuicoes' => $atribuicoes,
                    ],
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /atribuicoes/:id/responder - (Aluno) Envia a resposta para uma atividade atribuída
        $group->post('/{id}/responder', function ($request, $response, $args) use ($db, $twig) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                $atribuicaoId = $args['id'];
                
                if ($userType !== 'aluno') {
                    throw new Exception('Acesso negado: apenas alunos podem responder atividades');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['resposta'])) {
                    throw new Exception('Resposta é obrigatória');
                }
                
                // Verificar se atribuição existe e pertence ao aluno
                $atribuicao = $db->fetchAssociative(
                    'SELECT * FROM atividades_atribuidas WHERE id = ?',
                    [$atribuicaoId]
                );
                
                if (!$atribuicao) {
                    throw new Exception('Atribuição não encontrada');
                }
                
                // Verificar se aluno tem acesso à atribuição
                $hasAccess = false;
                if ($atribuicao['aluno_id'] === $userId) {
                    $hasAccess = true;
                } else if ($atribuicao['grupo_id']) {
                    $isInGroup = $db->fetchAssociative(
                        'SELECT id FROM grupo_alunos WHERE grupo_id = ? AND aluno_id = ?',
                        [$atribuicao['grupo_id'], $userId]
                    );
                    if ($isInGroup) {
                        $hasAccess = true;
                    }
                }
                
                if (!$hasAccess) {
                    throw new Exception('Não tem acesso a esta atribuição');
                }
                
                // Verificar se já existe resposta
                $existingResposta = $db->fetchAssociative(
                    'SELECT id FROM respostas_atividades WHERE atribuicao_id = ? AND aluno_id = ?',
                    [$atribuicaoId, $userId]
                );
                
                if ($existingResposta) {
                    throw new Exception('Já respondeu a esta atividade');
                }
                
                // Calcular pontuação (implementação básica)
                $pontuacao = $data['pontuacao'] ?? 0;
                
                $db->insert('respostas_atividades', [
                    'atribuicao_id' => $atribuicaoId,
                    'aluno_id' => $userId,
                    'resposta' => json_encode($data['resposta']),
                    'pontuacao_obtida' => $pontuacao,
                    'data_conclusao' => (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
                ]);
                
                // Atualizar status da atribuição
                $db->update('atividades_atribuidas', [
                    'status_geral' => 'concluido'
                ], ['id' => $atribuicaoId]);
                
                // Criar notificação para o professor
                \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                    'destinatario_id' => $atribuicao['professor_id'],
                    'tipo_notificacao' => 'atividade_respondida',
                    'mensagem' => 'Um aluno respondeu à sua atividade',
                    'link_relacionado' => '/atribuicoes'
                ]);

                // Notificação de resultado para o aluno (nome da atividade na mensagem)
                $tituloAtividade = 'Atividade';
                if (!empty($atribuicao['atividade_id'])) {
                    $atividadeRow = $db->fetchAssociative('SELECT titulo FROM atividades WHERE id = ?', [$atribuicao['atividade_id']]);
                    if ($atividadeRow && !empty($atividadeRow['titulo'])) {
                        $tituloAtividade = trim((string) $atividadeRow['titulo']);
                    }
                }
                $mensagemResultado = sprintf('Resultado da atividade «%s»: %d pontos', $tituloAtividade, (int) $pontuacao);
                $linkResultadoAluno = \MiniPassageiros\Api\Helpers\NotificacaoHelper::linkDashDetalhesAtividadeResultado($db, 'atribuicao', (int) $atribuicaoId);
                if ($linkResultadoAluno === null) {
                    $linkResultadoAluno = '/dash/atividades';
                }
                $pontuacaoInt = (int) $pontuacao;
                $dadosExtraResultado = json_encode([
                    'atividade_titulo' => $tituloAtividade,
                    'resultado' => [
                        'pontuacao' => $pontuacaoInt,
                        'total' => 100,
                        'percentagem' => min(100, max(0, $pontuacaoInt)),
                        'questoesCorretas' => 0,
                        'questoesTotal' => 1,
                        'tempoGasto' => '—',
                    ],
                ], JSON_UNESCAPED_UNICODE);
                // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                $tipoRes = 'resultado_atividade';
                $platRes = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $userId, $tipoRes);
                $mailRes = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $userId, $tipoRes);
                if ($platRes) {
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                        'destinatario_id' => $userId,
                        'tipo_notificacao' => $tipoRes,
                        'mensagem' => $mensagemResultado,
                        'link_relacionado' => $linkResultadoAluno,
                        'entidade_tipo' => 'atribuicao',
                        'entidade_id' => $atribuicaoId,
                        'dados_extra' => $dadosExtraResultado,
                    ]);
                } elseif ($mailRes) {
                    (new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig))->enviarEmailComLinhaSintetica((int) $userId, [
                        'tipo_notificacao' => $tipoRes,
                        'mensagem' => $mensagemResultado,
                        'link_relacionado' => $linkResultadoAluno,
                        'entidade_tipo' => 'atribuicao',
                        'entidade_id' => $atribuicaoId,
                        'dados_extra' => $dadosExtraResultado,
                    ]);
                }
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Resposta enviada com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /atribuicoes/:id/respostas - (Professor) Visualiza as respostas de uma atribuição
        $group->get('/{id}/respostas', function ($request, $response, $args) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type');
                $atribuicaoId = $args['id'];
                
                if ($userType !== 'professor') {
                    throw new Exception('Acesso negado: apenas professores podem ver respostas');
                }
                
                // Verificar se atribuição pertence ao professor
                $atribuicao = $db->fetchAssociative(
                    'SELECT * FROM atividades_atribuidas WHERE id = ? AND professor_id = ?',
                    [$atribuicaoId, $userId]
                );
                
                if (!$atribuicao) {
                    throw new Exception('Atribuição não encontrada');
                }
                
                $respostas = $db->fetchAllAssociative(
                    'SELECT r.*, u.nome_completo as aluno_nome, u.email as aluno_email
                     FROM respostas_atividades r
                     JOIN usuarios u ON r.aluno_id = u.id
                     WHERE r.atribuicao_id = ?
                     ORDER BY r.data_conclusao DESC',
                    [$atribuicaoId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Respostas obtidas com sucesso!',
                    'data' => $respostas
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
    });
    
    // ============================================
    // 2.7. NOTIFICAÇÕES (/notificacoes)
    // ============================================
    
    $group->group('/notificacoes', function (RouteCollectorProxy $group) use ($db, $twig) {
        
        // GET /notificacoes - Lista as notificações do usuário autenticado
        $group->get('', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                
                $notificacoes = $db->fetchAllAssociative(
                    'SELECT * FROM notificacoes 
                     WHERE destinatario_id = ?
                     ORDER BY lida ASC, criado_em DESC',
                    [$userId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Notificações obtidas com sucesso!',
                    'data' => $notificacoes
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /notificacoes/marcar-como-lidas - Marca todas as notificações como lidas
        $group->post('/marcar-como-lidas', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                
                $db->update('notificacoes', 
                    ['lida' => true], 
                    ['destinatario_id' => $userId, 'lida' => false]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Notificações marcadas como lidas!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });

        // GET /notificacoes/teste-email-crk - Dispara e-mail de teste (apenas admin)
        $group->get('/teste-email-crk', function ($request, $response) use ($db, $twig) {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'admin') {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Acesso negado.',
                ], JSON_UNESCAPED_UNICODE));

                return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
            }
            try {
                $emailDestino = 'crkautza@gmail.com';
                $usuario = $db->fetchAssociative(
                    'SELECT id, nome_completo, email FROM usuarios WHERE email = ? LIMIT 1',
                    [$emailDestino]
                );

                if ($usuario === false) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Utilizador de teste não encontrado para o e-mail indicado.',
                        'email' => $emailDestino
                    ]));
                    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
                }

                $agora = date('Y-m-d H:i:s');
                $okTesteEmailIns = \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                    'destinatario_id' => (int) $usuario['id'],
                    'tipo_notificacao' => 'teste_email',
                    'mensagem' => 'Teste de envio de e-mail executado em ' . $agora,
                    'link_relacionado' => '/dash/notificacoes',
                    'dados_extra' => json_encode([
                        'remetente_nome' => 'Sistema Mini Passageiros',
                        'tempo_relativo' => 'agora',
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'lida' => false,
                    'criado_em' => $agora,
                ]);
                if (!$okTesteEmailIns) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Falha ao criar notificação de teste (validação de público).',
                    ]));
                    return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
                }

                $notificacaoId = (int) $db->lastInsertId();
                $service = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                $resultado = $service->enviarNotificacaoParaUsuario($notificacaoId, (int) $usuario['id']);

                $response->getBody()->write(json_encode([
                    'success' => (bool) ($resultado['ok'] ?? false),
                    'message' => (string) ($resultado['mensagem'] ?? 'Teste executado.'),
                    'status' => (string) ($resultado['status'] ?? 'desconhecido'),
                    'email' => $emailDestino,
                    'usuario_id' => (int) $usuario['id'],
                    'notificacao_id' => $notificacaoId,
                ]));
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(400);
            }

            return $response->withHeader('Content-Type', 'application/json');
        });
    });
    
    // ============================================
    // 2.8. DISCIPLINAS E ATIVIDADES (/disciplinas, /atividades)
    // ============================================
    
    $disciplinasController = new \MiniPassageiros\Api\Controllers\DisciplinasController();
    $atividadesDetalhesController = new \MiniPassageiros\Api\Controllers\AtividadesDetalhesController();
    $respostasExerciciosController = new \MiniPassageiros\Api\Controllers\RespostasExerciciosController();
    $cursosController = new \MiniPassageiros\Api\Controllers\CursosController();
    $homeController = new \MiniPassageiros\Api\Controllers\HomeController();
    $professorHomeController = new \MiniPassageiros\Api\Controllers\ProfessorHomeController();
    $favoritosController = new \MiniPassageiros\Api\Controllers\FavoritosController();
    $destaquesController = new \MiniPassageiros\Api\Controllers\DestaquesController();
    $visualizacoesController = new \MiniPassageiros\Api\Controllers\VisualizacoesController();
    
    // GET /disciplinas - Lista todas as disciplinas com atividades
    $group->get('/disciplinas', [$disciplinasController, 'listar']);
    
    // GET /disciplinas/:id - Obtém uma disciplina específica
    $group->get('/disciplinas/{id}', [$disciplinasController, 'obter']);
    
    // GET /disciplinas/:id/atividades - Lista atividades da disciplina (tabela atividades)
    $group->get('/disciplinas/{id}/atividades', [$disciplinasController, 'listarAtividades']);

    // GET /anos-letivos - Lista anos letivos (id, nome) para selects/autocomplete
    $group->get('/anos-letivos', function ($request, $response) use ($db) {
        try {
            $rows = $db->fetchAllAssociative('SELECT id, nome FROM anos_letivos WHERE 1 ORDER BY id ASC');
            $anos = array_map(static function (array $r): array {
                return ['id' => (int) ($r['id'] ?? 0), 'nome' => (string) ($r['nome'] ?? '')];
            }, $rows);
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => ['anos_letivos' => $anos],
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });
    
    // POST /atividades/por-disciplina - Body: { disciplina_id, atividade_id } — retorna dados da atividade
    $group->post('/atividades/por-disciplina', 
        [$atividadesDetalhesController, 'obterPorDisciplinaEAtividadePost']);
    
    // GET /atividades/:disciplina_id/:atividade_id/detalhes - Detalhes da atividade
    $group->get('/atividades/{disciplina_id:[0-9]+}/{atividade_id:[0-9]+}/detalhes', 
        [$atividadesDetalhesController, 'obterDetalhes']);
    
    // GET /atividades/:disciplina_id/:atividade_id/exercicios - Exercícios da atividade
    $group->get('/atividades/{disciplina_id:[0-9]+}/{atividade_id:[0-9]+}/exercicios', 
        [$atividadesDetalhesController, 'obterExercicios']);
    
    // POST /exercicios/por-ordem - Body: { disciplina_id, atividade_id } — retorna exercícios ordenados conforme ordem_json
    $group->post('/exercicios/por-ordem', 
        [$atividadesDetalhesController, 'obterExerciciosPorOrdem']);
    
    // GET /respostas - Lista respostas (envios) do utilizador (usuarios_atividades_respostas + JOIN)
    $group->get('/respostas', [$respostasExerciciosController, 'listar']);

    // GET /professores/alunos/:aluno_id/respostas — Professor: respostas do aluno (vínculo tutor/aprendiz ativo)
    $group->get('/professores/alunos/{aluno_id:[0-9]+}/respostas', [$respostasExerciciosController, 'listarParaProfessor']);

    // GET /professores/atividades/:atividade_id/respostas-meus-alunos — Dono da atividade: respostas (vínculo ou atribuição deste professor)
    $group->get('/professores/atividades/{atividade_id:[0-9]+}/respostas-meus-alunos', [$respostasExerciciosController, 'listarRespostasMeusAlunosPorAtividadeDono']);

    // GET /exercicios/respostas/:disciplina_id/:atividade_id - Linhas em exercicios_respostas do utilizador (não é gabarito)
    $group->get('/exercicios/respostas/{disciplina_id:[0-9]+}/{atividade_id:[0-9]+}', [$respostasExerciciosController, 'listarPorAtividade']);

    // POST /exercicios/respostas - Body: { disciplina_id, atividade_id, respostas: [...] } — grava em exercicios_respostas e usuarios_atividades_respostas
    $group->post('/exercicios/respostas', [$respostasExerciciosController, 'salvar']);

    // POST /atividades/aprender/concluir — Body: { disciplina_id, atividade_id } — marca Aprender como concluído (modo só-leitura)
    $group->post('/atividades/aprender/concluir', [$respostasExerciciosController, 'marcarAprenderConcluido']);

    // PUT /atividades/{id}/status — toggle eh_rascunho da atividade (apenas para o professor dono).
    // Body: { "eh_rascunho": 0|1 } ou { "status": "publicado"|"rascunho" }. Resposta: { eh_rascunho, status }.
    // Usado pelo menu kebab da página de detalhes (Jun 2026). Jun 2026 — Fase Q3:
    // tambem precisamos do `$twig` para o `NotificationEmailService` enviar emails
    // do tipo `atividade_pausada` aos alunos que ja tinham comecado a atividade.
    $group->put('/atividades/{id:[0-9]+}/status', function ($request, $response, $args) use ($db, $twig) {
        $atividadeId = (int) $args['id'];
        $userId = (int) ($request->getAttribute('user_id') ?? 0);
        $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));

        if ($userId <= 0 || $userType !== 'professor') {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Apenas professores podem alterar o status da atividade.']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        try {
            $donoId = (int) $db->fetchOne('SELECT COALESCE(professor_id, 0) FROM atividades WHERE id = ? LIMIT 1', [$atividadeId]);
        } catch (\Throwable $e) {
            $donoId = 0;
        }
        if ($donoId <= 0) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Atividade não encontrada.']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }
        if ($donoId !== $userId) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Apenas o professor dono pode alterar o status.']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        $data = $request->getParsedBody();
        if (!is_array($data)) $data = [];
        $novoValor = null;
        if (array_key_exists('eh_rascunho', $data)) {
            $novoValor = ((int) $data['eh_rascunho']) === 1 ? 1 : 0;
        } elseif (array_key_exists('status', $data)) {
            $s = strtolower(trim((string) $data['status']));
            if ($s === 'publicado') $novoValor = 0;
            elseif ($s === 'rascunho') $novoValor = 1;
        }
        if ($novoValor === null) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Body deve conter `eh_rascunho` (0|1) ou `status` ("publicado"|"rascunho").']));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Le o valor antigo para conseguirmos saber se houve transicao publicado -> rascunho
        // (so disparamos notificacoes nesse sentido). Tolerante a BD legada — se a
        // coluna `eh_rascunho` nao existir, vale 0 por convencao e dispensamos a
        // notificacao.
        $valorAntigo = 0;
        try {
            $valorAntigo = (int) ($db->fetchOne('SELECT COALESCE(eh_rascunho, 0) FROM atividades WHERE id = ?', [$atividadeId]) ?? 0);
        } catch (\Throwable $e) {
            $valorAntigo = 0;
        }

        try {
            $db->executeStatement('UPDATE atividades SET eh_rascunho = ? WHERE id = ?', [$novoValor, $atividadeId]);
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Falha ao gravar status: ' . $e->getMessage()]));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        // Fase Q3 do plano "Rascunho real end-to-end" (Jun 2026):
        // ao transicionar publicado -> rascunho, notificamos APENAS os alunos
        // que ja tinham comecado a atividade (decisao Q3-C do utilizador: nao
        // spam, so quem foi afectado). A query identifica alunos com qualquer
        // progresso real (concluiram aprender, concluiram praticar, ou tem
        // resposta gravada). Tolerante a falhas: se a query rebentar, o toggle
        // ja foi gravado — a notificacao e um nice-to-have, nao um requisito
        // critico do fluxo.
        if ($valorAntigo === 0 && $novoValor === 1) {
            try {
                $alunosAfectados = $db->fetchFirstColumn(
                    'SELECT DISTINCT usuario_id FROM (
                        SELECT usuario_id FROM usuarios_atividades_progresso
                         WHERE atividade_id = ?
                           AND (aprender_concluido_em IS NOT NULL OR praticar_concluido_em IS NOT NULL)
                        UNION
                        SELECT usuario_id FROM usuarios_atividades_respostas
                         WHERE atividade_id = ?
                     ) AS t',
                    [$atividadeId, $atividadeId]
                );
                if (!empty($alunosAfectados)) {
                    $tituloAtv = (string) ($db->fetchOne('SELECT titulo FROM atividades WHERE id = ? LIMIT 1', [$atividadeId]) ?? 'Atividade');
                    $remetenteId = (int) ($_SESSION['user']['id'] ?? 0);
                    $emailSvc = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                    $msg = 'O professor pausou a atividade "' . trim($tituloAtv) . '" — fica disponível assim que for publicada de novo.';

                    foreach ($alunosAfectados as $alunoId) {
                        $alunoIdInt = (int) $alunoId;
                        if ($alunoIdInt <= 0) continue;

                        // Jun 2026: prefs de notificação (plataforma + email) seguem o tutor para alunos-criança.
                        $plat = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($db, (int) $alunoIdInt, 'atividade_pausada');
                        $mail = \MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($db, (int) $alunoIdInt, 'atividade_pausada');

                        if ($plat) {
                            \MiniPassageiros\Api\Helpers\NotificacaoHelper::inserirNotificacaoValidada($db, [
                                'destinatario_id' => $alunoIdInt,
                                'remetente_id' => $remetenteId > 0 ? $remetenteId : null,
                                'tipo_notificacao' => 'atividade_pausada',
                                'mensagem' => $msg,
                                'link_relacionado' => '/dash/atividades',
                                'entidade_tipo' => 'atividade',
                                'entidade_id' => $atividadeId,
                            ]);
                        }
                        if ($mail) {
                            try {
                                $emailSvc->enviarEmailComLinhaSintetica($alunoIdInt, [
                                    'tipo_notificacao' => 'atividade_pausada',
                                    'mensagem' => $msg,
                                    'link_relacionado' => '/dash/atividades',
                                    'entidade_tipo' => 'atividade',
                                    'entidade_id' => $atividadeId,
                                    'remetente_id' => $remetenteId > 0 ? $remetenteId : null,
                                ]);
                            } catch (\Throwable $eMail) {
                                // Falha no envio de email nunca deve interromper o toggle.
                            }
                        }
                    }
                }
            } catch (\Throwable $eNotif) {
                // Sem-op deliberado: a transicao de status nao pode falhar por causa de notificacoes.
            }
        }

        // Fase C.1 do plano "Rascunho real end-to-end" (Jun 2026): contadores
        // informativos para o frontend desenhar um toast rico ("3 atribuicoes e 2
        // percursos passaram a ocultar a atividade para os alunos"). Decisao Q3
        // foi "nao bloquear" — entao em vez do 409, devolvemos contadores que
        // ajudam o professor a perceber o impacto real do toggle. Tolerante a
        // falhas: se a query rebentar (BD legada, schema fora de sincronia), o
        // payload `info` simplesmente nao e enviado.
        $info = null;
        try {
            $atribuicoesActivas = (int) $db->fetchOne(
                "SELECT COUNT(*) FROM atividades_atribuidas WHERE atividade_id = ? AND status_geral NOT IN ('cancelada', 'concluida', 'concluido')",
                [$atividadeId]
            );
            $cursosAfectados = (int) $db->fetchOne(
                'SELECT COUNT(DISTINCT curso_id) FROM cursos_atividades WHERE atividade_id = ?',
                [$atividadeId]
            );
            // Alunos com progresso (visualizou/comecou/concluiu) — base para a
            // notificacao `atividade_pausada` da Fase Q3. Aqui so contamos para
            // o feedback do professor.
            $alunosComProgresso = (int) $db->fetchOne(
                "SELECT COUNT(DISTINCT uap.usuario_id)
                 FROM usuarios_atividades_progresso uap
                 WHERE uap.atividade_id = ?
                   AND (uap.aprender_concluido_em IS NOT NULL
                     OR uap.praticar_concluido_em IS NOT NULL)",
                [$atividadeId]
            );
            $info = [
                'atribuicoes_activas' => $atribuicoesActivas,
                'cursos_afectados' => $cursosAfectados,
                'alunos_com_progresso' => $alunosComProgresso,
            ];
        } catch (\Throwable $eInfo) {
            $info = null;
        }

        $payloadData = [
            'id' => $atividadeId,
            'eh_rascunho' => $novoValor,
            'status' => $novoValor === 1 ? 'rascunho' : 'publicado',
        ];
        if ($info !== null) {
            $payloadData['info'] = $info;
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $payloadData,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    });

    // GET /atividades/{id}/perguntas/export?format=csv — Descarrega CSV com perguntas/exercícios da atividade
    // (apenas para o professor dono). Estrutura: Nº, Tipo, Modo, Enunciado, Opções, Resposta correta.
    $group->get('/atividades/{id:[0-9]+}/perguntas/export', function ($request, $response, $args) use ($db) {
        $atividadeId = (int) $args['id'];
        $userId = (int) ($request->getAttribute('user_id') ?? 0);
        $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));

        if ($userId <= 0 || $userType !== 'professor') {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Apenas professores podem exportar.']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        try {
            $rowAtividade = $db->fetchAssociative('SELECT id, titulo, COALESCE(professor_id, 0) AS professor_id FROM atividades WHERE id = ? LIMIT 1', [$atividadeId]);
        } catch (\Throwable $e) {
            $rowAtividade = null;
        }
        if (!is_array($rowAtividade)) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Atividade não encontrada.']));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }
        if ((int) $rowAtividade['professor_id'] !== $userId) {
            $response->getBody()->write(json_encode(['error' => true, 'message' => 'Apenas o professor dono pode exportar.']));
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        try {
            $exercicios = $db->fetchAllAssociative(
                'SELECT id, tipo, modo_exercicio, titulo, descricao, texto, frase, resposta_correta, ordem
                 FROM atividades_exercicios WHERE atividade_id = ? ORDER BY ordem ASC, id ASC',
                [$atividadeId]
            );
        } catch (\Throwable $e) {
            $exercicios = [];
        }

        // Carrega todas as opções de uma vez (evita N+1)
        $opcoesPorEx = [];
        if (!empty($exercicios)) {
            $ids = array_map(static fn ($r) => (int) $r['id'], $exercicios);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $opcoesRows = $db->fetchAllAssociative(
                    'SELECT exercicio_id, letra, texto, ordem FROM exercicios_opcoes WHERE exercicio_id IN (' . $placeholders . ') ORDER BY exercicio_id, ordem ASC, id ASC',
                    $ids
                );
                foreach ($opcoesRows as $op) {
                    $opcoesPorEx[(int) $op['exercicio_id']][] = $op;
                }
            } catch (\Throwable $e) {
                // sem opções é OK (perguntas abertas)
            }
        }

        // Gera CSV em memória (BOM UTF-8 para Excel reconhecer acentos)
        $csv = "\xEF\xBB\xBF";
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, ['Nº', 'Tipo', 'Modo', 'Enunciado', 'Opções', 'Resposta correta']);
        $idx = 0;
        foreach ($exercicios as $ex) {
            $idx++;
            $enunciado = trim((string) ($ex['texto'] ?? $ex['descricao'] ?? $ex['titulo'] ?? $ex['frase'] ?? ''));
            $opcoes = $opcoesPorEx[(int) $ex['id']] ?? [];
            $opcoesStr = '';
            if (!empty($opcoes)) {
                $partes = [];
                foreach ($opcoes as $op) {
                    $letra = trim((string) ($op['letra'] ?? ''));
                    $txt = trim((string) ($op['texto'] ?? ''));
                    $partes[] = ($letra !== '' ? $letra . ') ' : '') . $txt;
                }
                $opcoesStr = implode(' | ', $partes);
            }
            fputcsv($fp, [
                $idx,
                (string) ($ex['tipo'] ?? ''),
                (string) ($ex['modo_exercicio'] ?? ''),
                $enunciado,
                $opcoesStr,
                (string) ($ex['resposta_correta'] ?? ''),
            ]);
        }
        rewind($fp);
        $csv .= stream_get_contents($fp);
        fclose($fp);

        $slug = preg_replace('/[^a-z0-9]+/i', '-', (string) ($rowAtividade['titulo'] ?? ('atividade-' . $atividadeId)));
        $slug = trim((string) $slug, '-');
        if ($slug === '') $slug = 'atividade-' . $atividadeId;
        $filename = 'perguntas-' . strtolower($slug) . '-' . $atividadeId . '.csv';

        $response->getBody()->write($csv);
        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store');
    });

    // GET /cursos - Lista todos os cursos
    $group->get('/cursos/anos-disponiveis', [$cursosController, 'anosDisponiveis']);

    $group->get('/cursos', [$cursosController, 'listar']);

    // POST /cursos/percursos/taxa-conclusao-por-disciplina — Taxa de conclusão (Geral vs. Meus alunos) por disciplina.
    // Calculada a partir de usuarios_atividades_progresso (uap) UNION visualizacoes_atividades (va),
    // aplicando a regra canónica de conclusão por modo (modo_aprender/modo_praticar).
    // Body JSON: { atividade_ids: [int, ...] }
    $group->post('/cursos/percursos/taxa-conclusao-por-disciplina', [$cursosController, 'taxaConclusaoPorDisciplina']);

    // GET /cursos/{cursoId}/taxa-conclusao — Taxa de conclusão (Geral vs. Meus alunos) agregada de UM percurso.
    // Reutiliza a mesma regra canónica; o universo é fixado por cursos_atividades.curso_id = ?.
    // Resposta: { data: { geral: { pct, total, concluidas }, meus: { pct, total, concluidas } } }
    $group->get('/cursos/{cursoId}/taxa-conclusao', [$cursosController, 'taxaConclusaoDoCurso']);

    // GET /cursos/:id - Obtém um curso específico
    $group->get('/cursos/{id}', [$cursosController, 'obter']);

    // POST /cursos — Professor: criar percurso (rascunho ou publicado)
    $group->post('/cursos', [$cursosController, 'criar']);

    // POST /cursos/:id/capa — Professor: upload da imagem de capa (multipart campo \"capa\")
    $group->post('/cursos/{id:[0-9]+}/capa', [$cursosController, 'uploadCapa']);

    // PUT /cursos/:id — Professor: atualizar percurso (metadados + atividades)
    $group->put('/cursos/{id:[0-9]+}', [$cursosController, 'atualizar']);

    // PATCH /cursos/:id/atividades/ordem — Professor: reordenar atividades (drag-and-drop, auto-save)
    $group->patch('/cursos/{id:[0-9]+}/atividades/ordem', [$cursosController, 'reordenarAtividades']);

    // DELETE /cursos/:id — Professor: eliminar percurso
    $group->delete('/cursos/{id:[0-9]+}', [$cursosController, 'eliminar']);
    
    // GET /home - Dados da página inicial
    $group->get('/home', [$homeController, 'obter']);

    // ============================================
    // 2.8.X. HOME DO PROFESSOR (/professor/home)
    // ============================================
    // GET /professor/home/recentes - últimas atividades publicadas pelo professor
    $group->get('/professor/home/recentes', [$professorHomeController, 'listarRecentes']);
    // GET /professor/home/mais-acedidos - ranking das minhas atividades por visualizações
    $group->get('/professor/home/mais-acedidos', [$professorHomeController, 'listarMaisAcedidos']);
    // GET /professor/home/mais-guardadas - ranking das minhas atividades por "Na minha lista"
    $group->get('/professor/home/mais-guardadas', [$professorHomeController, 'listarMaisGuardadas']);
    
    // ============================================
    // 2.8.1. FAVORITOS (/favoritos)
    // ============================================
    
    // POST /favoritos/atividades - Adiciona uma atividade aos favoritos
    $group->post('/favoritos/atividades', [$favoritosController, 'adicionarAtividade']);
    
    // DELETE /favoritos/atividades/{disciplina_id}/{atividade_id} - Remove uma atividade dos favoritos
    $group->delete('/favoritos/atividades/{disciplina_id:[0-9]+}/{atividade_id:[0-9]+}', [$favoritosController, 'removerAtividade']);
    
    // GET /favoritos/atividades - Lista todas as atividades favoritas do usuário
    $group->get('/favoritos/atividades', [$favoritosController, 'listarAtividades']);
    
    // POST /favoritos/cursos - Adiciona um curso aos favoritos
    $group->post('/favoritos/cursos', [$favoritosController, 'adicionarCurso']);
    
    // DELETE /favoritos/cursos/{curso_id} - Remove um curso dos favoritos
    $group->delete('/favoritos/cursos/{curso_id:[0-9]+}', [$favoritosController, 'removerCurso']);
    
    // GET /favoritos/cursos - Lista todos os cursos favoritos do usuário
    $group->get('/favoritos/cursos', [$favoritosController, 'listarCursos']);
    
    // ============================================
    // 2.8.2. DESTAQUES (/destaques)
    // ============================================
    
    // GET /destaques - Lista os itens mais favoritados (top 5)
    $group->get('/destaques', [$destaquesController, 'listar']);
    
    // GET /destaques/recomendacoes - Lista recomendações dos professores para o utilizador autenticado
    $group->get('/destaques/recomendacoes', [$destaquesController, 'listarRecomendacoes']);

    // POST /destaques/recomendacoes - (Professor) Recomenda uma atividade para um aluno vinculado
    $group->post('/destaques/recomendacoes', [$destaquesController, 'criarRecomendacao']);
    
    // ============================================
    // 2.8.3. VISUALIZAÇÕES (/visualizacoes) — Conteúdos populares (Mais Acedidos)
    // ============================================
    
    // POST /visualizacoes/cursos - Regista visualização de um curso (body: { curso_id })
    $group->post('/visualizacoes/cursos', [$visualizacoesController, 'registarCurso']);
    
    // POST /visualizacoes/atividades - Regista visualização de uma atividade (body: { atividade_id })
    $group->post('/visualizacoes/atividades', [$visualizacoesController, 'registarAtividade']);
    
    // GET /mais-acedidos - Lista os 5 itens mais acedidos (cursos e atividades) por popularidade
    $group->get('/mais-acedidos', [$visualizacoesController, 'listarMaisAcedidos']);
    
    // ============================================
    // 2.8.4. CRM - Gestão (atividades e outros)
    // ============================================
    
    // POST /crm/atividades - Cria uma nova atividade (aceita disciplina_ids[] e ano_letivo_ids[] para múltiplos)
    $group->post('/crm/atividades', function ($request, $response) use ($db, $twig) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (empty($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }
            $ehRascunhoCrm = !empty($data['eh_rascunho']);
            $tituloIn = trim((string) ($data['titulo'] ?? ''));
            if ($tituloIn === '') {
                if ($ehRascunhoCrm) {
                    $tituloIn = 'Rascunho sem título';
                } else {
                    $response->getBody()->write(json_encode(['success' => false, 'message' => 'O campo titulo é obrigatório.']));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            }
            // Múltiplas disciplinas: disciplina_ids[] ou disciplina_id (único)
            $disciplinaIds = isset($data['disciplina_ids']) && is_array($data['disciplina_ids'])
                ? array_values(array_map('intval', array_filter($data['disciplina_ids'])))
                : (isset($data['disciplina_id']) ? [(int) $data['disciplina_id']] : []);
            if (empty($disciplinaIds)) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Informe ao menos uma disciplina (disciplina_id ou disciplina_ids).']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $disciplinaIdPrimary = $disciplinaIds[0];
            // Múltiplos anos: ano_letivo_ids[] ou ano_letivo_id (único, opcional)
            $anoLetivoIds = isset($data['ano_letivo_ids']) && is_array($data['ano_letivo_ids'])
                ? array_values(array_map('intval', array_filter($data['ano_letivo_ids'])))
                : (isset($data['ano_letivo_id']) && $data['ano_letivo_id'] !== '' && $data['ano_letivo_id'] !== null ? [(int) $data['ano_letivo_id']] : []);
            $anoLetivoIds = array_values(array_unique(array_filter($anoLetivoIds, static fn (int $v): bool => $v > 0)));
            if (!empty($anoLetivoIds)) {
                $ph = implode(',', array_fill(0, count($anoLetivoIds), '?'));
                $existentes = $db->fetchFirstColumn("SELECT id FROM anos_letivos WHERE id IN ($ph)", $anoLetivoIds);
                $existentes = array_map('intval', $existentes);
                $invalidos = array_values(array_diff($anoLetivoIds, $existentes));
                if ($invalidos !== []) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => 'Um ou mais anos letivos não existem na base (ids: ' . implode(', ', $invalidos) . '). Use ids válidos de anos_letivos.',
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            }
            $anoLetivoIdPrimary = !empty($anoLetivoIds) ? $anoLetivoIds[0] : null;
            $modoPraticar = isset($data['modo_praticar']) ? (((int) $data['modo_praticar']) === 1 ? 1 : 0) : 1;
            $usarTempoLimite = $modoPraticar === 1 && isset($data['usar_tempo_limite']) ? (((int) $data['usar_tempo_limite']) === 1 ? 1 : 0) : 0;
            $tempoLimiteMinutos = ($modoPraticar === 1 && $usarTempoLimite === 1 && isset($data['tempo_limite_minutos']) && is_numeric($data['tempo_limite_minutos']) && (int) $data['tempo_limite_minutos'] > 0)
                ? (int) $data['tempo_limite_minutos']
                : null;

            $conteudoHtmlInsert = isset($data['conteudo_html']) ? trim((string) $data['conteudo_html']) : null;
            if ($conteudoHtmlInsert === '') {
                $conteudoHtmlInsert = null;
            }
            if ($conteudoHtmlInsert !== null) {
                $conteudoHtmlInsert = mp_prepare_conteudo_html_for_storage($conteudoHtmlInsert);
            }

            $insert = [
                'disciplina_id' => $disciplinaIdPrimary,
                'titulo' => $tituloIn,
                'subtitulo' => isset($data['subtitulo']) ? trim((string) $data['subtitulo']) : null,
                'descricao' => isset($data['descricao']) ? trim((string) $data['descricao']) : null,
                'ano_letivo_id' => $anoLetivoIdPrimary,
                'tema' => isset($data['tema']) ? trim((string) $data['tema']) : null,
                'conteudo_json' => isset($data['conteudo_json']) ? (is_string($data['conteudo_json']) ? $data['conteudo_json'] : json_encode($data['conteudo_json'])) : null,
                'conteudo_html' => $conteudoHtmlInsert,
                'miniatura_atividade' => array_key_exists('miniatura_atividade', $data)
                    ? mp_normalize_atividade_imagem_campo($data['miniatura_atividade'])
                    : null,
                'imagem_conteudo' => array_key_exists('imagem_conteudo', $data)
                    ? mp_normalize_atividade_imagem_campo($data['imagem_conteudo'])
                    : null,
                'exibir_destaque_imagem_conteudo' => isset($data['exibir_destaque_imagem_conteudo']) ? (((int) $data['exibir_destaque_imagem_conteudo']) === 1 ? 1 : 0) : 1,
                'professor_id' => isset($data['professor_id']) ? (int) $data['professor_id'] : null,
                'modo_aprender' => isset($data['modo_aprender']) ? (((int) $data['modo_aprender']) === 1 ? 1 : 0) : 1,
                'modo_praticar' => $modoPraticar,
                'usar_tempo_limite' => $usarTempoLimite,
                'tempo_limite_minutos' => $tempoLimiteMinutos,
            ];
            try {
                $hasEhCol = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'eh_rascunho' LIMIT 1"
                );
                if ($hasEhCol) {
                    $insert['eh_rascunho'] = $ehRascunhoCrm ? 1 : 0;
                }
            } catch (\Throwable $e) {
            }
            $db->insert('atividades', $insert);
            $id = (int) $db->lastInsertId();

            // Links complementares (compat CRM): grava em atividades_links (se existir/for permitido).
            // O dashboard "criação de atividade" envia `links: [{ titulo, url, ordem }]`.
            $linksRecebidos = 0;
            $linksGravados = 0;
            $linksErro = null;
            try {
                $linksIn = $data['links'] ?? [];
                if (is_array($linksIn) && !empty($linksIn)) {
                    $linksRecebidos = count($linksIn);
                    try {
                        $db->executeStatement(
                            'CREATE TABLE IF NOT EXISTS atividades_links (
                                id INT AUTO_INCREMENT PRIMARY KEY,
                                atividade_id INT NOT NULL,
                                titulo VARCHAR(255) NULL,
                                url TEXT NOT NULL,
                                ordem INT NOT NULL DEFAULT 0,
                                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                                INDEX idx_atividades_links_atividade_id (atividade_id)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                        );
                    } catch (\Throwable $eCreateLinks) {
                        // ignora criação: insert pode falhar e não deve impedir criação da atividade
                        $linksErro = 'Falha ao preparar tabela: ' . $eCreateLinks->getMessage();
                    }
                    $i = 0;
                    foreach ($linksIn as $l) {
                        if (!is_array($l)) continue;
                        $url = trim((string) ($l['url'] ?? ($l['href'] ?? '')));
                        if ($url === '') continue;
                        $titulo = isset($l['titulo']) ? trim((string) $l['titulo']) : null;
                        $ordem = isset($l['ordem']) && is_numeric($l['ordem']) ? (int) $l['ordem'] : $i;
                        try {
                            $db->insert('atividades_links', [
                                'atividade_id' => $id,
                                'titulo' => ($titulo !== null && trim((string) $titulo) !== '') ? $titulo : null,
                                'url' => $url,
                                'ordem' => $ordem,
                            ]);
                            $linksGravados += 1;
                        } catch (\Throwable $eInsLink) {
                            $linksErro = 'Falha ao gravar link: ' . $eInsLink->getMessage();
                        }
                        $i++;
                    }
                }
            } catch (\Throwable $eLinksOuter) {
                // nunca bloquear a criação por links
                $linksErro = 'Falha inesperada em links: ' . $eLinksOuter->getMessage();
            }

            // Popular tabelas de junção (múltiplas disciplinas e anos)
            try {
                foreach ($disciplinaIds as $did) {
                    $db->insert('atividades_disciplinas', ['atividade_id' => $id, 'disciplina_id' => $did]);
                }
            } catch (\Throwable $e) {
                // Tabela pode não existir se migração não foi aplicada
            }
            try {
                foreach ($anoLetivoIds as $aid) {
                    $db->insert('atividades_anos_letivos', ['atividade_id' => $id, 'ano_letivo_id' => $aid]);
                }
            } catch (\Throwable $e) {
                // Tabela pode não existir se migração não foi aplicada
            }

            try {
                $triggerService = new \MiniPassageiros\Api\Services\NotificationEmailTriggerService($db, $twig);
                foreach ($anoLetivoIds as $aid) {
                    $eventosEnvio = [];
                    \MiniPassageiros\Api\Helpers\NotificacaoHelper::notificarNovaAtividadeAnoLetivo($db, $id, $aid, $eventosEnvio);
                    $emailSvcAno = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                    foreach ($eventosEnvio as $evento) {
                        $tipoEvento = isset($evento['evento']) ? (string) $evento['evento'] : 'criada';
                        if ($tipoEvento === 'email_sintetico') {
                            $destSynth = isset($evento['destinatario_id']) ? (int) $evento['destinatario_id'] : 0;
                            $rowSynth = isset($evento['row']) && is_array($evento['row']) ? $evento['row'] : [];
                            if ($destSynth > 0 && $rowSynth !== []) {
                                $emailSvcAno->enviarEmailComLinhaSintetica($destSynth, $rowSynth);
                            }
                            continue;
                        }
                        $notificacaoId = isset($evento['notificacao_id']) ? (int) $evento['notificacao_id'] : 0;
                        $destinatarioId = isset($evento['destinatario_id']) ? (int) $evento['destinatario_id'] : 0;
                        if ($notificacaoId <= 0 || $destinatarioId <= 0) {
                            continue;
                        }
                        if ($tipoEvento === 'atualizada') {
                            $triggerService->onUpdated($notificacaoId, $destinatarioId);
                        } else {
                            $triggerService->onCreated($notificacaoId, $destinatarioId);
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log('[api POST /crm/atividades notificações] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            }

            // Anexos vindos do upload prévio no repositório (preferência por IDs)
            $anexosIdsInput = [];
            if (isset($data['anexos_ids']) && is_array($data['anexos_ids'])) {
                $anexosIdsInput = $data['anexos_ids'];
            } elseif (isset($data['anexos_ids']) && is_string($data['anexos_ids'])) {
                $decIdsAnx = json_decode((string) $data['anexos_ids'], true);
                if (is_array($decIdsAnx)) {
                    $anexosIdsInput = $decIdsAnx;
                }
            }
            $anexosIdsInput = array_values(array_unique(array_filter(array_map('intval', $anexosIdsInput), function ($v) {
                return $v > 0;
            })));
            $anexoPrincipalRepoId = isset($data['anexo_principal_repo_id']) && is_numeric($data['anexo_principal_repo_id'])
                ? (int) $data['anexo_principal_repo_id']
                : 0;

            $anexosUrls = [];
            if (isset($data['anexos_urls']) && is_array($data['anexos_urls'])) {
                $anexosUrls = $data['anexos_urls'];
            } elseif (isset($data['anexos_urls']) && is_string($data['anexos_urls'])) {
                $decAnx = json_decode((string) $data['anexos_urls'], true);
                if (is_array($decAnx)) {
                    $anexosUrls = $decAnx;
                }
            }
            $anexosUrls = array_values(array_unique(array_filter(array_map(function ($v) {
                return trim((string) $v);
            }, $anexosUrls), function ($v) {
                return $v !== '';
            })));

            $isImageAttachment = function (array $repo): bool {
                $mime = strtolower(trim((string) ($repo['tipo_arquivo'] ?? '')));
                if (str_starts_with($mime, 'image/')) {
                    return true;
                }
                $path = strtolower(trim((string) ($repo['caminho_arquivo'] ?? '')));
                return (bool) preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/', $path);
            };
            $isPdfAttachment = function (array $repo): bool {
                $mime = strtolower(trim((string) ($repo['tipo_arquivo'] ?? '')));
                if ($mime === 'application/pdf') {
                    return true;
                }
                $path = strtolower(trim((string) ($repo['caminho_arquivo'] ?? '')));
                return (bool) preg_match('/\.pdf$/', $path);
            };
            $anexosAtividadeIds = [];
            $repositoriosSelecionados = [];
            if (!empty($anexosIdsInput)) {
                foreach ($anexosIdsInput as $repoIdInput) {
                    try {
                        $repo = $db->fetchAssociative(
                            "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, url_arquivo FROM anexos_repositorio WHERE id = ? AND status = 'ativo' LIMIT 1",
                            [$repoIdInput]
                        );
                        if ($repo) {
                            $repositoriosSelecionados[] = $repo;
                        }
                    } catch (\Throwable $e) {
                        // ignora item inválido
                    }
                }
            } elseif (!empty($anexosUrls)) {
                foreach ($anexosUrls as $urlAnexo) {
                    try {
                        $repo = null;
                        try {
                            $repo = $db->fetchAssociative(
                                "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho FROM anexos_repositorio WHERE url_arquivo = ? AND status = 'ativo' LIMIT 1",
                                [$urlAnexo]
                            );
                        } catch (\Throwable $e) {
                            $repo = null;
                        }
                        if ($repo) {
                            $repositoriosSelecionados[] = $repo;
                        }
                    } catch (\Throwable $e) {
                        // ignora item inválido
                    }
                }
            }
            $repositoriosSelecionados = array_values($repositoriosSelecionados);
            $hasImageAttachment = false;
            $hasPrincipalPdf = false;
            foreach ($repositoriosSelecionados as $repo) {
                if ($isImageAttachment($repo)) {
                    $hasImageAttachment = true;
                }
                $repoIdAtual = (int) ($repo['id'] ?? 0);
                if ($repoIdAtual > 0 && $repoIdAtual === $anexoPrincipalRepoId && $isPdfAttachment($repo)) {
                    $hasPrincipalPdf = true;
                }
            }
            if ($hasImageAttachment && !$hasPrincipalPdf) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Se houver imagens anexadas, é obrigatório selecionar um PDF principal.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $hasPdfPrincipalColumn = false;
            try {
                $hasPdfPrincipalColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_anexos' AND COLUMN_NAME = 'pdf_principal' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasPdfPrincipalColumn = false;
            }
            if (!empty($repositoriosSelecionados)) {
                foreach (array_values($repositoriosSelecionados) as $ord => $repo) {
                    try {
                        $nomeArquivo = trim((string) ($repo['nome_arquivo'] ?? ''));
                        if ($nomeArquivo === '') {
                            $nomeArquivo = 'anexo';
                        }
                        $caminhoArquivo = trim((string) ($repo['caminho_arquivo'] ?? ''));
                        if ($caminhoArquivo === '') {
                            continue;
                        }
                        $insertAnexoAtividade = [
                            'atividade_id' => $id,
                            'disciplina_id' => $disciplinaIdPrimary,
                            'nome_arquivo' => $nomeArquivo,
                            'caminho_arquivo' => $caminhoArquivo,
                            'tipo_arquivo' => $repo && isset($repo['tipo_arquivo']) ? ((string) $repo['tipo_arquivo'] !== '' ? (string) $repo['tipo_arquivo'] : null) : null,
                            'tamanho' => $repo && isset($repo['tamanho']) ? ((int) $repo['tamanho'] > 0 ? (int) $repo['tamanho'] : null) : null,
                            'ordem' => (int) $ord,
                        ];
                        if ($hasPdfPrincipalColumn) {
                            $repoIdAtual = (int) ($repo['id'] ?? 0);
                            $insertAnexoAtividade['pdf_principal'] = ($repoIdAtual > 0 && $repoIdAtual === $anexoPrincipalRepoId && $isPdfAttachment($repo)) ? 1 : 0;
                        }
                        $db->insert('atividades_anexos', $insertAnexoAtividade);
                        $anxAtvId = (int) $db->lastInsertId();
                        if ($anxAtvId > 0) {
                            $anexosAtividadeIds[] = $anxAtvId;
                        }
                    } catch (\Throwable $e) {
                        // Mantém criação da atividade mesmo se um anexo falhar no vínculo.
                    }
                }
            }

            if (!empty($anexosAtividadeIds)) {
                $hasAnexosColumn = false;
                try {
                    $hasAnexosColumn = (bool) $db->fetchOne(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'anexos' LIMIT 1"
                    );
                } catch (\Throwable $e) {
                    $hasAnexosColumn = false;
                }
                if ($hasAnexosColumn) {
                    $db->update('atividades', [
                        'anexos' => json_encode(array_values(array_unique($anexosAtividadeIds)), JSON_UNESCAPED_UNICODE)
                    ], ['id' => $id]);
                }
            }

            // Persistir configuração de boosters da atividade (definida pelo professor)
            $boosterConfigRaw = $data['booster_config'] ?? ($data['boosters'] ?? null);
            if (is_string($boosterConfigRaw)) {
                $decodedBoosters = json_decode($boosterConfigRaw, true);
                if (is_array($decodedBoosters)) {
                    $boosterConfigRaw = $decodedBoosters;
                } else {
                    $boosterConfigRaw = null;
                }
            }
            $boosterConfig = is_array($boosterConfigRaw) ? $boosterConfigRaw : [];
            $boosterMap = [
                'congelar_tempo' => max(0, (int) ($boosterConfig['congelar_tempo'] ?? 0)),
                'eliminar_alternativa' => max(0, (int) ($boosterConfig['eliminar_alternativa'] ?? 0)),
                'eliminar_pergunta' => max(0, (int) ($boosterConfig['eliminar_pergunta'] ?? 0)),
            ];
            if ($modoPraticar !== 1) {
                $boosterMap = [
                    'congelar_tempo' => 0,
                    'eliminar_alternativa' => 0,
                    'eliminar_pergunta' => 0,
                ];
            }
            $boostersGravados = false;
            try {
                $db->executeStatement('DELETE FROM atividade_boosters WHERE atividade_id = ?', [$id]);
                $tipos = $db->fetchAllAssociative(
                    "SELECT id, codigo FROM booster_tipos WHERE codigo IN ('congelar_tempo','eliminar_alternativa','eliminar_pergunta') AND ativo = 1"
                );
                $tiposMap = [];
                foreach ($tipos as $tp) {
                    $codigo = trim((string) ($tp['codigo'] ?? ''));
                    $tpId = (int) ($tp['id'] ?? 0);
                    if ($codigo !== '' && $tpId > 0) {
                        $tiposMap[$codigo] = $tpId;
                    }
                }
                foreach ($boosterMap as $codigo => $qtd) {
                    if (!isset($tiposMap[$codigo])) continue;
                    $db->insert('atividade_boosters', [
                        'atividade_id' => $id,
                        'booster_tipo_id' => (int) $tiposMap[$codigo],
                        'quantidade' => (int) $qtd,
                        'ativo' => ((int) $qtd > 0) ? 1 : 0
                    ]);
                    $boostersGravados = true;
                }
            } catch (\Throwable $e) {
                $boostersGravados = false;
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Atividade criada com sucesso.',
                'data' => [
                    'id' => $id,
                    'disciplina_ids' => $disciplinaIds,
                    'ano_letivo_ids' => $anoLetivoIds,
                    'anexos_ids_recebidos' => $anexosIdsInput,
                    'anexo_principal_repo_id' => $anexoPrincipalRepoId > 0 ? $anexoPrincipalRepoId : null,
                    'anexos_urls' => $anexosUrls,
                    'anexos_ids' => $anexosAtividadeIds,
                    'booster_config' => $boosterMap,
                    'boosters_gravados' => $boostersGravados,
                    'links_recebidos' => $linksRecebidos,
                    'links_gravados' => $linksGravados,
                    'links_erro' => $linksErro
                ]
            ]));
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao criar atividade: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    // POST /crm/anexos/upload - Faz upload imediato para repositório e retorna URL
    $group->post('/crm/anexos/upload', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $data = [];
            }

            $uploadedFiles = $request->getUploadedFiles();
            $arquivo = $uploadedFiles['arquivo'] ?? null;
            if (is_array($arquivo)) {
                $arquivo = $arquivo[0] ?? null;
            }
            if (!$arquivo) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Ficheiro não enviado. Utilize o campo de formulário «arquivo».'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            if ($arquivo->getError() !== UPLOAD_ERR_OK) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Falha no envio do ficheiro. Código: ' . $arquivo->getError()
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $nomeOriginal = trim((string) ($arquivo->getClientFilename() ?? ''));
            if ($nomeOriginal === '') {
                $nomeOriginal = 'anexo';
            }
            $nomeSeguro = preg_replace('/[^a-zA-Z0-9._-]/', '_', $nomeOriginal);
            if (!is_string($nomeSeguro) || trim($nomeSeguro) === '') {
                $nomeSeguro = 'anexo';
            }

            $ext = strtolower((string) pathinfo($nomeSeguro, PATHINFO_EXTENSION));
            $extPermitidas = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'zip', 'rar', 'mp4', 'webm'];
            if ($ext !== '' && !in_array($ext, $extPermitidas, true)) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Extensão de ficheiro não permitida.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $uploadDir = __DIR__ . '/../public/uploads/atividades_anexos';
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0775, true);
            }
            if (!is_dir($uploadDir)) {
                throw new Exception('Diretório de upload indisponível: ' . $uploadDir);
            }

            $nomeFinal = date('YmdHis') . '_' . bin2hex(random_bytes(6)) . ($ext !== '' ? '.' . $ext : '');
            $destino = $uploadDir . DIRECTORY_SEPARATOR . $nomeFinal;
            $arquivo->moveTo($destino);

            $caminhoRelativo = '/uploads/atividades_anexos/' . $nomeFinal;
            $tipoArquivo = trim((string) ($arquivo->getClientMediaType() ?? ''));
            $tamanho = (int) ($arquivo->getSize() ?? 0);

            $db->insert('anexos_repositorio', [
                'nome_arquivo' => $nomeOriginal,
                'caminho_arquivo' => $caminhoRelativo,
                'url_arquivo' => '',
                'tipo_arquivo' => $tipoArquivo !== '' ? $tipoArquivo : null,
                'tamanho' => $tamanho > 0 ? $tamanho : null,
                'status' => 'ativo',
            ]);
            $repoId = (int) $db->lastInsertId();
            $urlArquivo = mp_crm_anexo_repositorio_public_url($repoId, \MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper::TTL_PREVIEW);
            $db->update('anexos_repositorio', ['url_arquivo' => $urlArquivo], ['id' => $repoId]);

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Anexo enviado com sucesso.',
                'data' => [
                    'id' => $repoId,
                    'url_arquivo' => $urlArquivo,
                    'caminho_arquivo' => $caminhoRelativo,
                    'nome_arquivo' => $nomeOriginal
                ]
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao enviar anexo: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // GET /crm/anexos/arquivo/{id} - Serve arquivo do repositório de anexos
    $group->get('/crm/anexos/arquivo/{id:[0-9]+}', function ($request, $response, $args) use ($db) {
        try {
            $id = (int) ($args['id'] ?? 0);
            if ($id <= 0) {
                return $response->withStatus(400);
            }

            if (!mp_anexo_request_allows_access($request, $id)) {
                return $response->withStatus(401);
            }

            $row = $db->fetchAssociative(
                "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, status FROM anexos_repositorio WHERE id = ? LIMIT 1",
                [$id]
            );

            // Existe linha no repositório mas já foi removida logicamente: não servir ficheiro
            // nem fazer fallback para atividades_anexos com o mesmo ID numérico (colisão).
            if ($row && (string) ($row['status'] ?? '') !== 'ativo') {
                return $response->withStatus(404);
            }

            // Compatibilidade: URL com ID de atividades_anexos antigo (sem linha em anexos_repositorio
            // com esse ID, ou caminho apontando para outro repo_id).
            if (!$row) {
                $rowAtividade = $db->fetchAssociative(
                    "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo FROM atividades_anexos WHERE id = ? LIMIT 1",
                    [$id]
                );
                if ($rowAtividade) {
                    $caminhoAtividade = trim((string) ($rowAtividade['caminho_arquivo'] ?? ''));
                    if ($caminhoAtividade !== '' && preg_match('#/api/v1/crm/anexos/arquivo/(\d+)#i', $caminhoAtividade, $mRepo) && !empty($mRepo[1])) {
                        $repoId = (int) $mRepo[1];
                        if ($repoId > 0 && $repoId !== $id) {
                            $repoRow = $db->fetchAssociative(
                                "SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, status FROM anexos_repositorio WHERE id = ? LIMIT 1",
                                [$repoId]
                            );
                            if ($repoRow && (string) ($repoRow['status'] ?? '') === 'ativo') {
                                $row = $repoRow;
                            } else {
                                $row = null;
                            }
                        } else {
                            $row = null;
                        }
                    } else {
                        // Se o caminho já for local (ex.: /uploads/...), serve direto.
                        $row = [
                            'id' => (int) ($rowAtividade['id'] ?? $id),
                            'nome_arquivo' => (string) ($rowAtividade['nome_arquivo'] ?? 'anexo'),
                            'caminho_arquivo' => (string) ($rowAtividade['caminho_arquivo'] ?? ''),
                            'tipo_arquivo' => (string) ($rowAtividade['tipo_arquivo'] ?? ''),
                            'status' => 'ativo',
                        ];
                    }
                }
            }
            if (!$row || (string) ($row['status'] ?? '') !== 'ativo') {
                return $response->withStatus(404);
            }

            $caminho = trim((string) ($row['caminho_arquivo'] ?? ''));
            if ($caminho === '') {
                return $response->withStatus(404);
            }

            $pathNormalizado = str_replace(['..', '\\'], ['', '/'], $caminho);
            if (!str_starts_with($pathNormalizado, '/')) {
                $pathNormalizado = '/' . $pathNormalizado;
            }
            $arquivoAbs = __DIR__ . '/../public' . $pathNormalizado;
            if (!is_file($arquivoAbs) || !is_readable($arquivoAbs)) {
                return $response->withStatus(404);
            }

            $mime = trim((string) ($row['tipo_arquivo'] ?? ''));
            if ($mime === '') {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeDetectado = $finfo ? finfo_file($finfo, $arquivoAbs) : false;
                if ($finfo) {
                    finfo_close($finfo);
                }
                $mime = is_string($mimeDetectado) && $mimeDetectado !== '' ? $mimeDetectado : 'application/octet-stream';
            }

            $nomeArquivo = trim((string) ($row['nome_arquivo'] ?? 'anexo'));
            $conteudo = file_get_contents($arquivoAbs);
            if ($conteudo === false) {
                return $response->withStatus(500);
            }

            $response->getBody()->write($conteudo);
            return $response
                ->withHeader('Content-Type', $mime)
                ->withHeader('Content-Length', (string) filesize($arquivoAbs))
                ->withHeader('Content-Disposition', 'inline; filename="' . addslashes($nomeArquivo) . '"');
        } catch (\Throwable $e) {
            return $response->withStatus(500);
        }
    });

    // POST /crm/anexos/remover - Remove lógico do anexo no repositório
    $group->post('/crm/anexos/remover', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $data = [];
            }
            if ($data === [] && str_contains(strtolower($request->getHeaderLine('Content-Type')), 'json')) {
                $raw = (string) $request->getBody();
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
            $id = isset($data['id']) ? (int) $data['id'] : 0;
            $urlArquivo = isset($data['url_arquivo']) ? trim((string) $data['url_arquivo']) : '';
            if ($id <= 0 && $urlArquivo === '') {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'id ou url_arquivo do anexo é obrigatório.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $row = null;
            if ($id > 0) {
                $row = $db->fetchAssociative('SELECT id, url_arquivo, status FROM anexos_repositorio WHERE id = ? LIMIT 1', [$id]);
            } elseif ($urlArquivo !== '') {
                $row = $db->fetchAssociative('SELECT id, url_arquivo, status FROM anexos_repositorio WHERE url_arquivo = ? LIMIT 1', [$urlArquivo]);
            }
            if (!$row) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Anexo não encontrado no repositório.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            $id = (int) ($row['id'] ?? 0);

            if (isset($row['status']) && (string) $row['status'] === 'removido') {
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Anexo já estava removido.',
                    'data' => [
                        'id' => (int) $row['id'],
                        'url_arquivo' => (string) ($row['url_arquivo'] ?? ''),
                        'status' => 'removido'
                    ]
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            }

            $db->update('anexos_repositorio', ['status' => 'removido'], ['id' => $id]);
            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Anexo removido com sucesso.',
                'data' => [
                    'id' => (int) $row['id'],
                    'url_arquivo' => (string) ($row['url_arquivo'] ?? ''),
                    'status' => 'removido'
                ]
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao remover anexo: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // POST /boosters/sessao/iniciar - abre ou reutiliza sessão em andamento da atividade para o aluno
    $group->post('/boosters/sessao/iniciar', function ($request, $response) use ($db) {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Utilizador não autenticado.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
            }
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }
            $atividadeId = isset($data['atividade_id']) ? (int) $data['atividade_id'] : 0;
            if ($atividadeId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id é obrigatório.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $sessao = $db->fetchAssociative(
                "SELECT id, numero_tentativa, status, started_at, updated_at FROM atividade_sessoes WHERE atividade_id = ? AND aluno_id = ? AND status = 'em_andamento' ORDER BY id DESC LIMIT 1",
                [$atividadeId, $userId]
            );
            if (!$sessao) {
                $proxTentativa = (int) $db->fetchOne(
                    'SELECT COALESCE(MAX(numero_tentativa), 0) + 1 FROM atividade_sessoes WHERE atividade_id = ? AND aluno_id = ?',
                    [$atividadeId, $userId]
                );
                $db->insert('atividade_sessoes', [
                    'atividade_id' => $atividadeId,
                    'aluno_id' => $userId,
                    'numero_tentativa' => max(1, $proxTentativa),
                    'status' => 'em_andamento'
                ]);
                $sessaoId = (int) $db->lastInsertId();
                $sessao = $db->fetchAssociative(
                    'SELECT id, numero_tentativa, status, started_at, updated_at FROM atividade_sessoes WHERE id = ?',
                    [$sessaoId]
                );
            }
            $sessaoId = (int) ($sessao['id'] ?? 0);

            $configs = $db->fetchAllAssociative(
                "SELECT ab.booster_tipo_id, bt.codigo, bt.nome, ab.quantidade, ab.ativo
                 FROM atividade_boosters ab
                 INNER JOIN booster_tipos bt ON bt.id = ab.booster_tipo_id
                 WHERE ab.atividade_id = ? AND bt.ativo = 1",
                [$atividadeId]
            );
            foreach ($configs as $cfg) {
                $tipoId = (int) ($cfg['booster_tipo_id'] ?? 0);
                if ($tipoId <= 0) continue;
                $existsConsumo = (int) $db->fetchOne(
                    'SELECT COUNT(*) FROM atividade_boosters_sessao WHERE sessao_id = ? AND booster_tipo_id = ?',
                    [$sessaoId, $tipoId]
                );
                if ($existsConsumo === 0) {
                    $db->insert('atividade_boosters_sessao', [
                        'sessao_id' => $sessaoId,
                        'booster_tipo_id' => $tipoId,
                        'usados' => 0
                    ]);
                }
            }

            $boosters = $db->fetchAllAssociative(
                "SELECT bt.codigo, bt.nome, ab.quantidade AS limite,
                        COALESCE(abs.usados, 0) AS usados,
                        GREATEST(ab.quantidade - COALESCE(abs.usados, 0), 0) AS restante
                 FROM atividade_boosters ab
                 INNER JOIN booster_tipos bt ON bt.id = ab.booster_tipo_id
                 LEFT JOIN atividade_boosters_sessao abs
                    ON abs.sessao_id = ? AND abs.booster_tipo_id = ab.booster_tipo_id
                 WHERE ab.atividade_id = ? AND ab.ativo = 1 AND ab.quantidade > 0 AND bt.ativo = 1
                 ORDER BY bt.id ASC",
                [$sessaoId, $atividadeId]
            );

            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => [
                    'sessao' => [
                        'id' => (int) ($sessao['id'] ?? 0),
                        'atividade_id' => $atividadeId,
                        'aluno_id' => $userId,
                        'numero_tentativa' => (int) ($sessao['numero_tentativa'] ?? 1),
                        'status' => (string) ($sessao['status'] ?? 'em_andamento')
                    ],
                    'boosters' => $boosters
                ]
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Erro ao iniciar sessão de boosters: ' . $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // GET /boosters/sessao/{atividade_id} - consulta saldo atual de boosters na sessão em andamento
    $group->get('/boosters/sessao/{atividade_id:[0-9]+}', function ($request, $response, $args) use ($db) {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Utilizador não autenticado.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
            }
            $atividadeId = (int) ($args['atividade_id'] ?? 0);
            if ($atividadeId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id inválido.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $sessao = $db->fetchAssociative(
                "SELECT id, numero_tentativa, status FROM atividade_sessoes WHERE atividade_id = ? AND aluno_id = ? AND status = 'em_andamento' ORDER BY id DESC LIMIT 1",
                [$atividadeId, $userId]
            );
            if (!$sessao) {
                $response->getBody()->write(json_encode(['success' => true, 'data' => ['sessao' => null, 'boosters' => []]]));
                return $response->withHeader('Content-Type', 'application/json');
            }
            $sessaoId = (int) ($sessao['id'] ?? 0);
            $boosters = $db->fetchAllAssociative(
                "SELECT bt.codigo, bt.nome, ab.quantidade AS limite,
                        COALESCE(abs.usados, 0) AS usados,
                        GREATEST(ab.quantidade - COALESCE(abs.usados, 0), 0) AS restante
                 FROM atividade_boosters ab
                 INNER JOIN booster_tipos bt ON bt.id = ab.booster_tipo_id
                 LEFT JOIN atividade_boosters_sessao abs
                    ON abs.sessao_id = ? AND abs.booster_tipo_id = ab.booster_tipo_id
                 WHERE ab.atividade_id = ? AND ab.ativo = 1 AND ab.quantidade > 0 AND bt.ativo = 1
                 ORDER BY bt.id ASC",
                [$sessaoId, $atividadeId]
            );
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => [
                    'sessao' => [
                        'id' => $sessaoId,
                        'atividade_id' => $atividadeId,
                        'aluno_id' => $userId,
                        'numero_tentativa' => (int) ($sessao['numero_tentativa'] ?? 1),
                        'status' => (string) ($sessao['status'] ?? 'em_andamento')
                    ],
                    'boosters' => $boosters
                ]
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Erro ao consultar sessão de boosters: ' . $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // POST /boosters/usar - consome 1 booster da sessão em andamento
    $group->post('/boosters/usar', function ($request, $response) use ($db) {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Utilizador não autenticado.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
            }
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }
            $atividadeId = isset($data['atividade_id']) ? (int) $data['atividade_id'] : 0;
            $boosterCodigo = strtolower(trim((string) ($data['booster_codigo'] ?? '')));
            $exercicioId = isset($data['exercicio_id']) && is_numeric($data['exercicio_id']) ? (int) $data['exercicio_id'] : null;
            $dadosJson = isset($data['dados_json']) ? (is_string($data['dados_json']) ? $data['dados_json'] : json_encode($data['dados_json'], JSON_UNESCAPED_UNICODE)) : null;
            if ($atividadeId <= 0 || $boosterCodigo === '') {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id e booster_codigo são obrigatórios.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $db->beginTransaction();
            try {
                $sessao = $db->fetchAssociative(
                    "SELECT id, numero_tentativa FROM atividade_sessoes
                     WHERE atividade_id = ? AND aluno_id = ? AND status = 'em_andamento'
                     ORDER BY id DESC LIMIT 1 FOR UPDATE",
                    [$atividadeId, $userId]
                );
                if (!$sessao) {
                    $proxTentativa = (int) $db->fetchOne(
                        'SELECT COALESCE(MAX(numero_tentativa), 0) + 1 FROM atividade_sessoes WHERE atividade_id = ? AND aluno_id = ?',
                        [$atividadeId, $userId]
                    );
                    $db->insert('atividade_sessoes', [
                        'atividade_id' => $atividadeId,
                        'aluno_id' => $userId,
                        'numero_tentativa' => max(1, $proxTentativa),
                        'status' => 'em_andamento'
                    ]);
                    $sessaoId = (int) $db->lastInsertId();
                } else {
                    $sessaoId = (int) ($sessao['id'] ?? 0);
                }

                $tipo = $db->fetchAssociative(
                    "SELECT id, codigo FROM booster_tipos WHERE codigo = ? AND ativo = 1 LIMIT 1",
                    [$boosterCodigo]
                );
                if (!$tipo) {
                    throw new Exception('Booster inválido ou inativo.');
                }
                $boosterTipoId = (int) ($tipo['id'] ?? 0);

                $config = $db->fetchAssociative(
                    "SELECT quantidade, ativo FROM atividade_boosters WHERE atividade_id = ? AND booster_tipo_id = ? LIMIT 1",
                    [$atividadeId, $boosterTipoId]
                );
                $limite = $config ? (int) ($config['quantidade'] ?? 0) : 0;
                $ativoCfg = $config ? ((int) ($config['ativo'] ?? 0) === 1) : false;
                if (!$ativoCfg || $limite <= 0) {
                    throw new Exception('Booster não permitido para esta atividade.');
                }

                if ($boosterCodigo === 'eliminar_alternativa') {
                    if ($exercicioId === null || $exercicioId <= 0) {
                        throw new Exception('exercicio_id é obrigatório para eliminar_alternativa.');
                    }
                    $tipoExercicio = $db->fetchOne('SELECT tipo FROM atividades_exercicios WHERE id = ? AND atividade_id = ? LIMIT 1', [$exercicioId, $atividadeId]);
                    $tipoExercicio = strtolower(trim((string) $tipoExercicio));
                    if (!in_array($tipoExercicio, ['multiple_choice', 'fill_blanks'], true)) {
                        throw new Exception('Booster eliminar_alternativa só funciona em multiple_choice e fill_blanks.');
                    }
                }

                $consumo = $db->fetchAssociative(
                    'SELECT id, usados FROM atividade_boosters_sessao WHERE sessao_id = ? AND booster_tipo_id = ? LIMIT 1 FOR UPDATE',
                    [$sessaoId, $boosterTipoId]
                );
                $consumoId = $consumo ? (int) ($consumo['id'] ?? 0) : 0;
                $usados = $consumo ? (int) ($consumo['usados'] ?? 0) : 0;
                if ($consumoId <= 0) {
                    $db->insert('atividade_boosters_sessao', [
                        'sessao_id' => $sessaoId,
                        'booster_tipo_id' => $boosterTipoId,
                        'usados' => 0
                    ]);
                    $consumoId = (int) $db->lastInsertId();
                    $usados = 0;
                }
                if ($usados >= $limite) {
                    throw new Exception('Sem saldo para este booster.');
                }
                $usadosNovo = $usados + 1;
                $db->update('atividade_boosters_sessao', ['usados' => $usadosNovo], ['id' => $consumoId]);

                $db->insert('atividade_boosters_uso', [
                    'sessao_id' => $sessaoId,
                    'atividade_id' => $atividadeId,
                    'aluno_id' => $userId,
                    'booster_tipo_id' => $boosterTipoId,
                    'exercicio_id' => $exercicioId,
                    'dados_json' => $dadosJson
                ]);

                $restante = max(0, $limite - $usadosNovo);
                $db->commit();

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => [
                        'atividade_id' => $atividadeId,
                        'sessao_id' => $sessaoId,
                        'booster_codigo' => $boosterCodigo,
                        'limite' => $limite,
                        'usados' => $usadosNovo,
                        'restante' => $restante
                    ]
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $txErr) {
                $db->rollBack();
                throw $txErr;
            }
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Erro ao consumir booster: ' . $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
    });

    // POST /crm/exercicios - Cria um exercício unitário ligado a uma atividade já criada
    // IMPORTANTE: grava na tabela atividades_exercicios (legado compatível com fluxo /atividades/{disciplina}/{atividade}/exercicios)
    $group->post('/crm/exercicios', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (empty($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }

            $atividadeId = isset($data['atividade_id']) ? (int) $data['atividade_id'] : 0;
            $tipoExercicio = strtolower(trim((string) ($data['tipo_exercicio'] ?? '')));
            $modoExercicioRaw = strtolower(trim((string) ($data['modo_exercicio'] ?? '')));
            $tiposValidos = [
                'introducao', 'video', 'multiple_choice', 'multiple_selection', 'true_false',
                'drag_order', 'map_drag', 'image_multi_points', 'column_matching', 'text_input', 'fill_blanks'
            ];

            if ($atividadeId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id é obrigatório e deve ser > 0.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            if (!in_array($tipoExercicio, $tiposValidos, true)) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'tipo_exercicio inválido.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $atividadeRow = $db->fetchAssociative('SELECT id, disciplina_id, titulo FROM atividades WHERE id = ?', [$atividadeId]);
            if (!$atividadeRow) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id não encontrado.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            $disciplinaId = isset($atividadeRow['disciplina_id']) ? (int) $atividadeRow['disciplina_id'] : -1;
            if ($disciplinaId < 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade sem disciplina válida para vincular exercício.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $tituloAtividade = isset($data['titulo_atividade']) ? trim((string) $data['titulo_atividade']) : '';
            if ($tituloAtividade === '') {
                $tituloAtividade = trim((string) ($atividadeRow['titulo'] ?? ''));
            }

            $page = isset($data['page']) && is_numeric($data['page']) ? (int) $data['page'] : null;
            $ordem = isset($data['ordem']) && is_numeric($data['ordem']) ? (int) $data['ordem'] : null;
            if ($page === null || $page <= 0) {
                $page = ($ordem !== null && $ordem >= 0) ? ($ordem + 1) : 1;
            }
            if ($ordem === null || $ordem < 0) {
                $ordem = $page - 1;
            }
            $modoExercicio = in_array($modoExercicioRaw, ['aprender', 'praticar'], true)
                ? $modoExercicioRaw
                : (in_array($tipoExercicio, ['introducao', 'video'], true) ? 'aprender' : 'praticar');
            if ($modoExercicio === 'praticar' && in_array($tipoExercicio, ['introducao', 'video'], true)) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'tipos introducao e video só são permitidos no modo aprender.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $hasModoExercicioColumn = false;
            try {
                $hasModoExercicioColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'modo_exercicio' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasModoExercicioColumn = false;
            }
            $hasImagemUrlColumn = false;
            try {
                $hasImagemUrlColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_url' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasImagemUrlColumn = false;
            }
            $hasImagemFonteColumn = false;
            try {
                $hasImagemFonteColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_fonte' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasImagemFonteColumn = false;
            }
            $hasImagemLegendaColumn = false;
            try {
                $hasImagemLegendaColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_legenda' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasImagemLegendaColumn = false;
            }

            $row = [
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId,
                'page' => $page,
                'tipo' => $tipoExercicio,
                'titulo' => isset($data['titulo_exercicio']) ? trim((string) $data['titulo_exercicio']) : null,
                'descricao' => mp_resolve_exercicio_descricao($data),
                'texto' => null,
                'imagem_url' => null,
                'imagem_legenda' => null,
                'imagem_fonte' => null,
                'video_url' => null,
                'resposta_correta' => null,
                'frase' => null,
                'palavras_opcoes' => null,
                'ordem_correta' => null,
                'coordenada_correta' => null,
                'relacionamentos_corretos' => null,
                'ordem' => $ordem,
            ];
            if ($hasModoExercicioColumn) {
                $row['modo_exercicio'] = $modoExercicio;
            }
            if (!$hasImagemUrlColumn) {
                unset($row['imagem_url']);
            } else {
                $img = isset($data['imagem_url']) ? trim((string) $data['imagem_url']) : '';
                $row['imagem_url'] = ($img !== '') ? $img : null;
            }
            if (!$hasImagemLegendaColumn) {
                unset($row['imagem_legenda']);
            } else {
                $leg = isset($data['imagem_legenda']) ? trim((string) $data['imagem_legenda']) : '';
                $row['imagem_legenda'] = ($leg !== '') ? $leg : null;
            }
            if (!$hasImagemFonteColumn) {
                unset($row['imagem_fonte']);
            } else {
                $fonte = isset($data['imagem_fonte']) ? trim((string) $data['imagem_fonte']) : '';
                $row['imagem_fonte'] = ($fonte !== '') ? $fonte : null;
            }

            switch ($tipoExercicio) {
                case 'introducao':
                    $row['texto'] = isset($data['texto']) ? trim((string) $data['texto']) : '';
                    break;
                case 'video':
                    $video = isset($data['video']) ? trim((string) $data['video']) : '';
                    if ($video === '' && isset($data['video_url'])) {
                        $video = trim((string) $data['video_url']);
                    }
                    $row['video_url'] = $video !== '' ? $video : null;
                    break;
                case 'multiple_choice':
                case 'multiple_selection':
                    $row['resposta_correta'] = mp_encode_mc_resposta_correta_db($data);
                    break;
                case 'true_false':
                    $row['resposta_correta'] = !empty($data['resposta_booleana']) ? '1' : '0';
                    break;
                case 'drag_order':
                    $ordemCorreta = $data['resposta_correta'] ?? [];
                    if (!is_array($ordemCorreta)) {
                        $ordemCorreta = [];
                    }
                    $ordemCorreta = array_values(array_map(function ($v) { return (string) $v; }, $ordemCorreta));
                    $row['ordem_correta'] = implode(',', $ordemCorreta);
                    $row['resposta_correta'] = 'ordered';
                    break;
                case 'map_drag':
                    $x = isset($data['coordenada_x']) ? (int) $data['coordenada_x'] : null;
                    $y = isset($data['coordenada_y']) ? (int) $data['coordenada_y'] : null;
                    $row['coordenada_correta'] = ($x !== null && $y !== null) ? json_encode(['x' => $x, 'y' => $y], JSON_UNESCAPED_UNICODE) : null;
                    $row['resposta_correta'] = 'answered';
                    break;
                case 'image_multi_points':
                    $row['texto'] = isset($data['texto']) ? trim((string) $data['texto']) : null;
                    $coords = $data['coordenada_correta'] ?? [];
                    if (!is_array($coords)) {
                        $coords = [];
                    }
                    $stored = \MiniPassageiros\Api\Service\ImageMultiRegions::sanitizeForStorage(array_values($coords));
                    $row['coordenada_correta'] = \MiniPassageiros\Api\Service\ImageMultiRegions::jsonEncodeCoordenadaForDb($stored);
                    if (count($stored) > 0 && $row['coordenada_correta'] === null) {
                        $response->getBody()->write(json_encode([
                            'success' => false,
                            'message' => 'Não foi possível serializar coordenada_correta (JSON).',
                        ]));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                    $row['resposta_correta'] = 'answered';
                    break;
                case 'column_matching':
                    $rels = $data['relacionamentos'] ?? [];
                    if (!is_array($rels)) {
                        $rels = [];
                    }
                    $relsJson = json_encode(array_values($rels), JSON_UNESCAPED_UNICODE);
                    $row['relacionamentos_corretos'] = $relsJson;
                    $row['resposta_correta'] = $relsJson;
                    break;
                case 'text_input':
                    $row['frase'] = isset($data['frase_completa']) ? trim((string) $data['frase_completa']) : null;
                    $lacunasTi = $data['lacunas'] ?? [];
                    if (!is_array($lacunasTi)) {
                        $lacunasTi = [];
                    }
                    $row['lacunas_json'] = json_encode(array_values($lacunasTi), JSON_UNESCAPED_UNICODE);
                    $row['resposta_correta'] = 'answered';
                    break;
                case 'fill_blanks':
                    $row['frase'] = isset($data['frase_completa']) ? trim((string) $data['frase_completa']) : null;
                    $palavras = $data['palavras_opcoes'] ?? [];
                    if (is_array($palavras)) {
                        $row['palavras_opcoes'] = implode(',', array_values(array_map(function ($v) {
                            return trim((string) $v);
                        }, $palavras)));
                    } elseif (is_string($palavras)) {
                        $row['palavras_opcoes'] = $palavras;
                    }
                    $lacunas = $data['lacunas'] ?? [];
                    if (!is_array($lacunas)) {
                        $lacunas = [];
                    }
                    $pares = [];
                    foreach ($lacunas as $lac) {
                        if (is_array($lac) && array_key_exists('posicao', $lac) && array_key_exists('palavra', $lac)) {
                            $pares[] = ((string) $lac['posicao']) . ':' . ((string) $lac['palavra']);
                        }
                    }
                    $row['resposta_correta'] = implode(',', $pares);
                    break;
            }

            $coordErr = \MiniPassageiros\Api\Service\ImageMultiRegions::validateCoordenadaCorretaForDb($row['coordenada_correta'] ?? null);
            if ($coordErr !== null) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => $coordErr,
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $db->insert('atividades_exercicios', $row);
            $id = (int) $db->lastInsertId();

            // Persistir opções em exercicios_opcoes (quando aplicável e tabela existir)
            try {
                mp_persist_exercicio_opcoes($db, $id, $tipoExercicio, $data);
            } catch (\Throwable $e) {
                error_log('[exercicios_opcoes] Falha ao gravar opções (POST /crm/exercicios): ' . $e->getMessage());
                throw $e;
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Exercício criado com sucesso.',
                'data' => [
                    'id' => $id,
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'tabela' => 'atividades_exercicios'
                ]
            ]));
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao criar exercício: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    // POST /crm/ordem-exercicios - Reordena exercícios diretamente na tabela atividades_exercicios
    $group->post('/crm/ordem-exercicios', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (empty($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }

            $atividadeId = isset($data['atividade_id']) ? (int) $data['atividade_id'] : 0;
            $ordem = $data['ordem_exercicios'] ?? [];
            if ($atividadeId <= 0) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id é obrigatório e deve ser > 0.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            if (!is_array($ordem) || empty($ordem)) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'ordem_exercicios deve ser array não vazio.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $ordem = array_values(array_map('intval', $ordem));
            $atividadeRow = $db->fetchAssociative('SELECT id, disciplina_id FROM atividades WHERE id = ?', [$atividadeId]);
            if (!$atividadeRow) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'atividade_id não encontrado.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            $disciplinaId = isset($atividadeRow['disciplina_id']) ? (int) $atividadeRow['disciplina_id'] : null;

            $db->beginTransaction();
            try {
                foreach ($ordem as $idx => $exId) {
                    $db->executeStatement(
                        'UPDATE atividades_exercicios
                         SET ordem = ?, page = ?, updated_at = CURRENT_TIMESTAMP
                         WHERE id = ? AND atividade_id = ?',
                        [(int) $idx, (int) ($idx + 1), (int) $exId, $atividadeId]
                    );
                }

                // Também persiste a ordem no formato legado da tabela ordem_exercicios
                // Exemplo de ordem_json: [10,11,12]
                $ordemJson = json_encode($ordem, JSON_UNESCAPED_UNICODE);
                $sqlOrdem = "INSERT INTO ordem_exercicios (atividade_id, disciplina_id, ordem_json)
                             VALUES (:atividade_id, :disciplina_id, :ordem_json)
                             ON DUPLICATE KEY UPDATE
                               disciplina_id = VALUES(disciplina_id),
                               ordem_json = VALUES(ordem_json),
                               updated_at = CURRENT_TIMESTAMP";
                $db->executeStatement($sqlOrdem, [
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'ordem_json' => $ordemJson,
                ]);

                $db->commit();
            } catch (\Throwable $txErr) {
                $db->rollBack();
                throw $txErr;
            }

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Ordem dos exercícios atualizada com sucesso.',
                'data' => [
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'ordem' => $ordem,
                    'tabela' => 'atividades_exercicios',
                    'ordem_json' => $ordem,
                    'ordem_exercicios_upsert' => true
                ]
            ]));
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao gravar ordem dos exercícios: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    // POST /crm/atividades-completas - Cria atividade + exercícios + ordem sem exigir JSON "bruto" no frontend
    $group->post('/crm/atividades-completas', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $data = $request->getParsedBody();
            if (empty($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }

            $ehRascunhoCompleta = !empty($data['eh_rascunho']);
            $titulo = trim((string) ($data['titulo'] ?? ''));
            if ($titulo === '') {
                if ($ehRascunhoCompleta) {
                    $titulo = 'Rascunho sem título';
                } else {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => 'O campo titulo é obrigatório.'
                    ]));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            }
            $disciplinaId = isset($data['disciplina_id']) ? (int) $data['disciplina_id'] : -1;
            if ($disciplinaId <= 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'O campo disciplina_id é obrigatório e deve ser > 0.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $anoLetivoIdCompleta = isset($data['ano_letivo_id']) && $data['ano_letivo_id'] !== '' && $data['ano_letivo_id'] !== null
                ? (int) $data['ano_letivo_id'] : null;
            if ($anoLetivoIdCompleta !== null && $anoLetivoIdCompleta > 0) {
                $okAno = $db->fetchOne('SELECT 1 FROM anos_letivos WHERE id = ?', [$anoLetivoIdCompleta]);
                if (!$okAno) {
                    $response->getBody()->write(json_encode([
                        'success' => false,
                        'message' => 'ano_letivo_id não existe em anos_letivos (id ' . $anoLetivoIdCompleta . ').',
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            }

            $exercicios = $data['exercicios'] ?? [];
            if (!is_array($exercicios)) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'O campo exercicios deve ser um array.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $tiposValidos = [
                'introducao', 'video', 'multiple_choice', 'multiple_selection', 'true_false',
                'drag_order', 'map_drag', 'image_multi_points', 'column_matching', 'text_input', 'fill_blanks'
            ];
            $modoPraticar = isset($data['modo_praticar']) ? (((int) $data['modo_praticar']) === 1 ? 1 : 0) : 1;
            $usarTempoLimite = $modoPraticar === 1 && isset($data['usar_tempo_limite']) ? (((int) $data['usar_tempo_limite']) === 1 ? 1 : 0) : 0;
            $tempoLimiteMinutos = ($modoPraticar === 1 && $usarTempoLimite === 1 && isset($data['tempo_limite_minutos']) && is_numeric($data['tempo_limite_minutos']) && (int) $data['tempo_limite_minutos'] > 0)
                ? (int) $data['tempo_limite_minutos']
                : null;

            $db->beginTransaction();
            try {
                $insertAtividade = [
                    'disciplina_id' => $disciplinaId,
                    'titulo' => $titulo,
                    'subtitulo' => isset($data['subtitulo']) ? trim((string) $data['subtitulo']) : null,
                    'descricao' => isset($data['descricao']) ? trim((string) $data['descricao']) : null,
                    'ano_letivo_id' => $anoLetivoIdCompleta !== null && $anoLetivoIdCompleta > 0 ? $anoLetivoIdCompleta : null,
                    'tema' => isset($data['tema']) ? trim((string) $data['tema']) : null,
                    'conteudo_json' => isset($data['conteudo_json']) ? (is_string($data['conteudo_json']) ? $data['conteudo_json'] : json_encode($data['conteudo_json'])) : null,
                    'conteudo_html' => (static function ($raw) {
                        if (!isset($raw)) {
                            return null;
                        }
                        $t = trim((string) $raw);
                        if ($t === '') {
                            return null;
                        }

                        return mp_prepare_conteudo_html_for_storage($t);
                    })($data['conteudo_html'] ?? null),
                    'miniatura_atividade' => array_key_exists('miniatura_atividade', $data)
                        ? mp_normalize_atividade_imagem_campo($data['miniatura_atividade'])
                        : null,
                    'imagem_conteudo' => array_key_exists('imagem_conteudo', $data)
                        ? mp_normalize_atividade_imagem_campo($data['imagem_conteudo'])
                        : null,
                    'exibir_destaque_imagem_conteudo' => isset($data['exibir_destaque_imagem_conteudo']) ? (((int) $data['exibir_destaque_imagem_conteudo']) === 1 ? 1 : 0) : 1,
                    'professor_id' => isset($data['professor_id']) && $data['professor_id'] !== '' ? (int) $data['professor_id'] : null,
                    'modo_aprender' => isset($data['modo_aprender']) ? (((int) $data['modo_aprender']) === 1 ? 1 : 0) : 1,
                    'modo_praticar' => $modoPraticar,
                    'usar_tempo_limite' => $usarTempoLimite,
                    'tempo_limite_minutos' => $tempoLimiteMinutos,
                ];
                try {
                    $hasEhColAc = (bool) $db->fetchOne(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'eh_rascunho' LIMIT 1"
                    );
                    if ($hasEhColAc) {
                        $insertAtividade['eh_rascunho'] = $ehRascunhoCompleta ? 1 : 0;
                    }
                } catch (\Throwable $e) {
                }
                $db->insert('atividades', $insertAtividade);
                $atividadeId = (int) $db->lastInsertId();

                $exerciciosCriados = [];

                foreach ($exercicios as $i => $ex) {
                    if (!is_array($ex)) {
                        continue;
                    }

                    $tipoExercicio = strtolower(trim((string) ($ex['tipo_exercicio'] ?? $ex['tipo'] ?? '')));
                    if (!in_array($tipoExercicio, $tiposValidos, true)) {
                        throw new Exception('Tipo de exercício inválido na posição ' . ($i + 1) . ': ' . $tipoExercicio);
                    }

                    $tipoRegistro = strtolower(trim((string) ($ex['tipo'] ?? 'exercicio')));
                    if (!in_array($tipoRegistro, ['exercicio', 'complementar'], true)) {
                        $tipoRegistro = 'exercicio';
                    }
                    $modoExercicio = strtolower(trim((string) ($ex['modo_exercicio'] ?? '')));
                    if ($modoExercicio === 'praticar') {
                        $tipoRegistro = 'exercicio';
                    }

                    $row = [
                        'disciplina_id' => $disciplinaId,
                        'atividade_id' => $atividadeId,
                        'tipo' => $tipoRegistro,
                        'titulo_atividade' => $titulo,
                        'tipo_exercicio' => $tipoExercicio,
                        'texto' => null,
                        'video' => null,
                        'titulo_exercicio' => isset($ex['titulo_exercicio']) ? trim((string) $ex['titulo_exercicio']) : null,
                        'descricao' => mp_resolve_exercicio_descricao($ex),
                        'opcoes_json' => null,
                        'resposta_correta_json' => null,
                        'resposta_booleana' => null,
                        'coordenada_x' => null,
                        'coordenada_y' => null,
                        'frase_completa' => null,
                        'lacunas_json' => null,
                        'palavras_opcoes_json' => null,
                        'coluna_esquerda_json' => null,
                        'coluna_direita_json' => null,
                        'relacionamentos_json' => null,
                    ];

                    switch ($tipoExercicio) {
                        case 'introducao':
                            $row['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : '';
                            break;
                        case 'video':
                            $row['video'] = isset($ex['video']) ? trim((string) $ex['video']) : null;
                            break;
                        case 'multiple_choice':
                        case 'multiple_selection':
                            $opcoes = $ex['opcoes'] ?? [];
                            $respostaCorreta = $ex['resposta_correta'] ?? ($ex['respostas_corretas'] ?? null);
                            $row['opcoes_json'] = json_encode($opcoes, JSON_UNESCAPED_UNICODE);
                            $row['resposta_correta_json'] = json_encode(is_array($respostaCorreta) ? $respostaCorreta : [$respostaCorreta], JSON_UNESCAPED_UNICODE);
                            break;
                        case 'true_false':
                            $row['resposta_booleana'] = !empty($ex['resposta_booleana']) ? 1 : 0;
                            break;
                        case 'drag_order':
                            $row['opcoes_json'] = json_encode($ex['opcoes'] ?? [], JSON_UNESCAPED_UNICODE);
                            $row['resposta_correta_json'] = json_encode($ex['resposta_correta'] ?? [], JSON_UNESCAPED_UNICODE);
                            break;
                        case 'map_drag':
                            $row['coordenada_x'] = isset($ex['coordenada_x']) ? (int) $ex['coordenada_x'] : null;
                            $row['coordenada_y'] = isset($ex['coordenada_y']) ? (int) $ex['coordenada_y'] : null;
                            break;
                        case 'image_multi_points':
                            $row['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : null;
                            $coords = $ex['coordenada_correta'] ?? [];
                            if (is_array($coords)) {
                                $row['coordenada_x'] = null;
                                $row['coordenada_y'] = null;
                            }
                            break;
                        case 'column_matching':
                            $row['coluna_esquerda_json'] = json_encode($ex['coluna_esquerda'] ?? [], JSON_UNESCAPED_UNICODE);
                            $row['coluna_direita_json'] = json_encode($ex['coluna_direita'] ?? [], JSON_UNESCAPED_UNICODE);
                            $row['relacionamentos_json'] = json_encode($ex['relacionamentos'] ?? [], JSON_UNESCAPED_UNICODE);
                            break;
                        case 'text_input':
                            $row['frase_completa'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
                            $row['lacunas_json'] = json_encode($ex['lacunas'] ?? [], JSON_UNESCAPED_UNICODE);
                            break;
                        case 'fill_blanks':
                            $row['frase_completa'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
                            $row['lacunas_json'] = json_encode($ex['lacunas'] ?? [], JSON_UNESCAPED_UNICODE);
                            $row['palavras_opcoes_json'] = json_encode($ex['palavras_opcoes'] ?? [], JSON_UNESCAPED_UNICODE);
                            break;
                    }

                    $db->insert('exercicios_geral', $row);
                    $exerciciosCriados[] = (int) $db->lastInsertId();
                }

                $ordem = $data['ordem_exercicios'] ?? [];
                if (!is_array($ordem) || empty($ordem)) {
                    $ordem = $exerciciosCriados;
                } else {
                    $ordem = array_values(array_map('intval', $ordem));
                }

                $ordemJson = json_encode($ordem, JSON_UNESCAPED_UNICODE);
                $sqlOrdem = "INSERT INTO ordem_exercicios (atividade_id, disciplina_id, ordem_json)
                             VALUES (:atividade_id, :disciplina_id, :ordem_json)
                             ON DUPLICATE KEY UPDATE
                               disciplina_id = VALUES(disciplina_id),
                               ordem_json = VALUES(ordem_json),
                               updated_at = CURRENT_TIMESTAMP";
                $db->executeStatement($sqlOrdem, [
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'ordem_json' => $ordemJson,
                ]);

                $db->commit();
                $dbName = null;
                try {
                    $dbName = $db->fetchOne('SELECT DATABASE()');
                } catch (\Throwable $e) {
                    $dbName = null;
                }

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade completa criada com sucesso.',
                    'data' => [
                        'atividade_id' => $atividadeId,
                        'exercicios_ids' => $exerciciosCriados,
                        'ordem' => $ordem,
                        'db_name' => $dbName,
                        'exercicios_count' => count($exerciciosCriados)
                    ]
                ]));
                return $response->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $txErr) {
                $db->rollBack();
                throw $txErr;
            }
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao criar atividade completa: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    $crmAtividadesSenha = mp_crm_atividades_senha();

    $group->get('/crm/atividades-todas', function ($request, $response) use ($db, $crmAtividadesSenha) {
        $senha = $request->getQueryParams()['senha'] ?? '';
        if ($senha !== $crmAtividadesSenha) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Senha inválida.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }
        try {
            try {
                $rows = $db->fetchAllAssociative(
                    'SELECT id, disciplina_id, titulo, subtitulo, descricao, ano_letivo_id, tema, conteudo_json, conteudo_html, miniatura_atividade, imagem_conteudo, exibir_destaque_imagem_conteudo, professor_id, modo_aprender, modo_praticar, usar_tempo_limite, tempo_limite_minutos, created_at, updated_at FROM atividades WHERE 1 ORDER BY id DESC'
                );
            } catch (\Throwable $eCol) {
                if (!str_contains(strtolower($eCol->getMessage()), 'exibir_destaque_imagem_conteudo')) {
                    throw $eCol;
                }
                $rows = $db->fetchAllAssociative(
                    'SELECT id, disciplina_id, titulo, subtitulo, descricao, ano_letivo_id, tema, conteudo_json, conteudo_html, miniatura_atividade, imagem_conteudo, professor_id, modo_aprender, modo_praticar, usar_tempo_limite, tempo_limite_minutos, created_at, updated_at FROM atividades WHERE 1 ORDER BY id DESC'
                );
                foreach ($rows as $i => $row) {
                    if (is_array($row)) {
                        $rows[$i]['exibir_destaque_imagem_conteudo'] = 1;
                    }
                }
            }
            $response->getBody()->write(json_encode(['success' => true, 'data' => $rows]));
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    $group->delete('/crm/atividades/{id:[0-9]+}', function ($request, $response, $args) use ($db, $crmAtividadesSenha) {
        $senha = ($request->getQueryParams()['senha'] ?? '') ?: (($request->getParsedBody() ?: [])['senha'] ?? '');
        if ($senha !== $crmAtividadesSenha) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Senha inválida.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }
        $id = (int) $args['id'];
        try {
            $exists = $db->fetchOne('SELECT 1 FROM atividades WHERE id = ?', [$id]);
            if (!$exists) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Atividade não encontrada.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            $db->beginTransaction();
            try {
                $db->executeStatement('DELETE FROM ordem_exercicios WHERE atividade_id = ?', [$id]);
                $db->executeStatement('DELETE FROM atividades_exercicios WHERE atividade_id = ?', [$id]);
                $db->executeStatement('DELETE FROM atividades_disciplinas WHERE atividade_id = ?', [$id]);
                $db->executeStatement('DELETE FROM atividades_anos_letivos WHERE atividade_id = ?', [$id]);
                $db->delete('atividades', ['id' => $id]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            $response->getBody()->write(json_encode(['success' => true, 'message' => 'Atividade excluída.']));
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    $group->put('/crm/atividades/{id:[0-9]+}', function ($request, $response, $args) use ($db, $crmAtividadesSenha) {
        // JSON: preferir o corpo bruto após rewind — o stream pode já ter sido lido pelo BodyParsingMiddleware.
        $data = $request->getParsedBody();
        if (!is_array($data)) {
            $data = [];
        }
        $ctPut = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($ctPut, 'application/json')) {
            $bodyStream = $request->getBody();
            if ($bodyStream->isSeekable()) {
                $bodyStream->rewind();
            }
            $rawJson = (string) $bodyStream->getContents();
            if ($rawJson !== '') {
                $decoded = json_decode($rawJson, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }
        $senha = ($request->getQueryParams()['senha'] ?? '') ?: ($data['senha'] ?? '');
        if ($senha !== $crmAtividadesSenha) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Senha inválida.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }
        $crmPutWarnings = [];
        /** false = coluna ausente; true = existe; null = não foi possível confirmar (tenta gravar na mesma). */
        $hasExibirDestaqueCol = null;
        try {
            $hasExibirDestaqueCol = (bool) $db->fetchOne(
                "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'exibir_destaque_imagem_conteudo' LIMIT 1"
            );
        } catch (\Throwable $e) {
            $hasExibirDestaqueCol = null;
        }
        $id = (int) $args['id'];
        $allowed = ['titulo', 'subtitulo', 'descricao', 'ano_letivo_id', 'tema', 'conteudo_json', 'conteudo_html', 'miniatura_atividade', 'imagem_conteudo', 'exibir_destaque_imagem_conteudo', 'professor_id', 'modo_aprender', 'modo_praticar', 'usar_tempo_limite', 'tempo_limite_minutos', 'eh_rascunho'];
        if (array_key_exists('anexos', $data)) {
            $hasAnexosColumn = false;
            try {
                $hasAnexosColumn = (bool) $db->fetchOne(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades' AND COLUMN_NAME = 'anexos' LIMIT 1"
                );
            } catch (\Throwable $e) {
                $hasAnexosColumn = false;
            }
            if ($hasAnexosColumn) {
                $allowed[] = 'anexos';
            }
        }
        $update = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $data)) continue;
            if ($key === 'titulo') $update[$key] = trim((string) $data[$key]);
            elseif ($key === 'subtitulo' || $key === 'descricao') $update[$key] = $data[$key] === null ? null : trim((string) $data[$key]);
            elseif ($key === 'ano_letivo_id' || $key === 'professor_id' || $key === 'tempo_limite_minutos') $update[$key] = $data[$key] === null || $data[$key] === '' ? null : (int) $data[$key];
            elseif ($key === 'tema') $update[$key] = $data[$key] === null ? null : trim((string) $data[$key]);
            elseif ($key === 'conteudo_json') $update[$key] = is_string($data[$key]) ? $data[$key] : json_encode($data[$key] ?? null);
            elseif ($key === 'conteudo_html') {
                if ($data[$key] === null) {
                    $update[$key] = null;
                } else {
                    $t = trim((string) $data[$key]);
                    $update[$key] = $t === '' ? null : mp_prepare_conteudo_html_for_storage($t);
                }
            } elseif ($key === 'miniatura_atividade' || $key === 'imagem_conteudo') {
                $update[$key] = mp_normalize_atividade_imagem_campo($data[$key]);
            }
            elseif ($key === 'exibir_destaque_imagem_conteudo') {
                if ($hasExibirDestaqueCol === false) {
                    $crmPutWarnings[] = 'A opção «Imagem conteúdo» no separador Conteúdo não foi gravada: a coluna exibir_destaque_imagem_conteudo não existe na tabela atividades. Execute na base de dados o ficheiro database/migration_atividades_exibir_destaque_imagem_conteudo.sql.';
                    continue;
                }
                $update[$key] = ((int) $data[$key]) === 1 ? 1 : 0;
            }
            elseif ($key === 'modo_aprender' || $key === 'modo_praticar' || $key === 'usar_tempo_limite' || $key === 'eh_rascunho') $update[$key] = ((int) $data[$key]) === 1 ? 1 : 0;
            elseif ($key === 'anexos') {
                $anexosInput = $data[$key];
                if ($anexosInput === null || $anexosInput === '') {
                    $update[$key] = null;
                } else {
                    $anexosArray = [];
                    if (is_array($anexosInput)) {
                        $anexosArray = $anexosInput;
                    } elseif (is_string($anexosInput)) {
                        $decoded = json_decode($anexosInput, true);
                        if (is_array($decoded)) {
                            $anexosArray = $decoded;
                        }
                    }
                    $anexosArray = array_values(array_unique(array_filter(array_map('intval', $anexosArray), function ($v) {
                        return $v > 0;
                    })));
                    $update[$key] = !empty($anexosArray) ? json_encode($anexosArray, JSON_UNESCAPED_UNICODE) : null;
                }
            }
        }
        if (isset($update['modo_praticar']) && (int) $update['modo_praticar'] !== 1) {
            $update['usar_tempo_limite'] = 0;
            $update['tempo_limite_minutos'] = null;
        } elseif (isset($update['usar_tempo_limite']) && (int) $update['usar_tempo_limite'] !== 1) {
            $update['tempo_limite_minutos'] = null;
        }
        $wantsAnexosRepoSync = array_key_exists('anexos_ids', $data)
            || array_key_exists('anexos_urls', $data)
            || array_key_exists('anexo_principal_repo_id', $data);
        if (empty($update) && !$wantsAnexosRepoSync) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Nenhum campo para atualizar.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        try {
            $exists = $db->fetchOne('SELECT 1 FROM atividades WHERE id = ?', [$id]);
            if (!$exists) {
                $response->getBody()->write(json_encode(['success' => false, 'message' => 'Atividade não encontrada.']));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
            }
            /* Ao limpar imagem_conteudo na coluna, remover imagem_secundaria do JSON senão o detalhe ainda mostra a foto (fallback). */
            if (array_key_exists('imagem_conteudo', $update) && $update['imagem_conteudo'] === null) {
                $cj = null;
                if (array_key_exists('conteudo_json', $update) && $update['conteudo_json'] !== null && $update['conteudo_json'] !== '') {
                    $decoded = is_string($update['conteudo_json']) ? json_decode($update['conteudo_json'], true) : null;
                    $cj = is_array($decoded) ? $decoded : [];
                }
                if (!is_array($cj)) {
                    $rawJson = $db->fetchOne('SELECT conteudo_json FROM atividades WHERE id = ?', [$id]);
                    $cj = [];
                    if ($rawJson !== null && $rawJson !== false && is_string($rawJson) && trim($rawJson) !== '') {
                        $d = json_decode($rawJson, true);
                        $cj = is_array($d) ? $d : [];
                    }
                }
                if (array_key_exists('imagem_secundaria', $cj)) {
                    unset($cj['imagem_secundaria']);
                    $update['conteudo_json'] = json_encode($cj, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            if (array_key_exists('conteudo_html', $update)) {
                $prevHtml = $db->fetchOne('SELECT conteudo_html FROM atividades WHERE id = ?', [$id]);
                $prevStr = is_string($prevHtml) ? $prevHtml : '';
                $newStr = $update['conteudo_html'];
                $newStr = is_string($newStr) ? $newStr : '';
                $oldIds = mp_extract_anexo_repositorio_ids_from_html($prevStr);
                $newIds = mp_extract_anexo_repositorio_ids_from_html($newStr);
                $removedIds = array_values(array_diff($oldIds, $newIds));
                if ($removedIds !== []) {
                    mp_mark_anexos_repositorio_removidos($db, $removedIds);
                }
            }
            if ($update !== []) {
                try {
                    $db->update('atividades', $update, ['id' => $id]);
                } catch (\Throwable $eUp) {
                    if (
                        array_key_exists('exibir_destaque_imagem_conteudo', $update)
                        && str_contains(strtolower($eUp->getMessage()), 'exibir_destaque_imagem_conteudo')
                    ) {
                        $crmPutWarnings[] = 'A opção «Imagem conteúdo» não foi gravada (erro na coluna exibir_destaque_imagem_conteudo). Execute database/migration_atividades_exibir_destaque_imagem_conteudo.sql na base de dados.';
                        unset($update['exibir_destaque_imagem_conteudo']);
                        if ($update !== []) {
                            $db->update('atividades', $update, ['id' => $id]);
                        } else {
                            throw new \RuntimeException(
                                'A tabela atividades ainda não tem a coluna exibir_destaque_imagem_conteudo. '
                                . 'Execute o ficheiro database/migration_atividades_exibir_destaque_imagem_conteudo.sql na base de dados para gravar esta opção.'
                            );
                        }
                    } else {
                        throw $eUp;
                    }
                }
            }

            // Anexos do repositório (guião): o fluxo de rascunho usa PUT e antes não criava linhas em atividades_anexos.
            if ($wantsAnexosRepoSync) {
                try {
                    $discPrimaryPut = (int) $db->fetchOne('SELECT COALESCE(disciplina_id, 0) FROM atividades WHERE id = ?', [$id]);
                } catch (\Throwable $eDisc) {
                    $discPrimaryPut = 0;
                }
                if ($discPrimaryPut > 0) {
                    mp_crm_sync_anexos_repositorio_to_atividade($db, $id, $discPrimaryPut, $data);
                }
            }

            try {
                $row = $db->fetchAssociative(
                    'SELECT id, disciplina_id, titulo, subtitulo, descricao, ano_letivo_id, tema, professor_id, modo_aprender, modo_praticar, usar_tempo_limite, tempo_limite_minutos, exibir_destaque_imagem_conteudo, created_at, updated_at FROM atividades WHERE id = ?',
                    [$id]
                );
            } catch (\Throwable $eRow) {
                $row = $db->fetchAssociative(
                    'SELECT id, disciplina_id, titulo, subtitulo, descricao, ano_letivo_id, tema, professor_id, modo_aprender, modo_praticar, usar_tempo_limite, tempo_limite_minutos, created_at, updated_at FROM atividades WHERE id = ?',
                    [$id]
                );
            }
            $response->getBody()->write(json_encode([
                'success' => true,
                'data' => $row,
                'warnings' => $crmPutWarnings,
            ]));
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
        return $response->withHeader('Content-Type', 'application/json');
    });

    // GET /crm/atividades/{id}/exercicios?senha=SUA_SENHA
    // Retorna todos os exercícios (aprender + praticar) já normalizados para o CRM.
    $group->get('/crm/atividades/{id:[0-9]+}/exercicios', function ($request, $response, $args) use ($db, $crmAtividadesSenha) {
        $params = $request->getQueryParams();
        $senha = $params['senha'] ?? '';
        if ($senha !== $crmAtividadesSenha) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Senha inválida.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }
        $atividadeId = (int) $args['id'];
        try {
            $rows = $db->fetchAllAssociative(
                'SELECT * FROM atividades_exercicios WHERE atividade_id = ? ORDER BY ordem ASC',
                [$atividadeId]
            );
            // Fallback legado: ordem_exercicios + exercicios_geral
            if (empty($rows)) {
                $ordemJson = $db->fetchOne('SELECT ordem_json FROM ordem_exercicios WHERE atividade_id = ? LIMIT 1', [$atividadeId]);
                if (is_string($ordemJson) && trim($ordemJson) !== '') {
                    $ids = json_decode($ordemJson, true);
                    if (is_array($ids) && count($ids) > 0) {
                        $ids = array_values(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; }));
                        if (count($ids) > 0) {
                            $place = implode(',', array_fill(0, count($ids), '?'));
                            $legacyRows = $db->fetchAllAssociative('SELECT * FROM exercicios_geral WHERE id IN (' . $place . ')', $ids);
                            // Reordenar pela ordem do JSON
                            $byId = [];
                            foreach ($legacyRows as $lr) {
                                if (isset($lr['id'])) $byId[(int) $lr['id']] = $lr;
                            }
                            $rows = [];
                            foreach ($ids as $pos => $id) {
                                if (isset($byId[$id])) {
                                    $r = $byId[$id];
                                    // Compat: campos semelhantes aos da atividades_exercicios
                                    if (!isset($r['atividade_id'])) $r['atividade_id'] = $atividadeId;
                                    if (!isset($r['tipo']) && isset($r['tipo_exercicio'])) $r['tipo'] = $r['tipo_exercicio'];
                                    if (!isset($r['ordem'])) $r['ordem'] = $pos;
                                    if (!isset($r['page'])) $r['page'] = $pos + 1;
                                    $rows[] = $r;
                                }
                            }
                        }
                    }
                }
            }

            // Helpers de normalização (CRM)
            $decodeJsonOrArray = function ($raw) {
                if (is_array($raw)) return $raw;
                if (!is_string($raw)) return null;
                $s = trim($raw);
                if ($s === '') return null;
                $j = json_decode($s, true);
                return is_array($j) ? $j : null;
            };
            $parseCsvList = function ($raw) {
                if (!is_string($raw)) return [];
                $s = trim($raw);
                if ($s === '') return [];
                $parts = array_map('trim', explode(',', $s));
                return array_values(array_filter($parts, function ($v) { return $v !== ''; }));
            };

            // Normaliza opções/campos (quando aplicável)
            $out = [];
            foreach ($rows as $r) {
                $exId = (int) ($r['id'] ?? 0);
                $tipo = strtolower(trim((string) ($r['tipo'] ?? '')));
                $modo = isset($r['modo_exercicio']) ? strtolower(trim((string) $r['modo_exercicio'])) : '';
                if ($modo !== 'aprender' && $modo !== 'praticar') {
                    $modo = in_array($tipo, ['introducao', 'video'], true) ? 'aprender' : 'praticar';
                }

                $item = $r;
                $item['modo_exercicio'] = $modo;
                $item['opcoes'] = [];
                $item['coluna_esquerda'] = [];
                $item['coluna_direita'] = [];

                // Campos normalizados esperados pelo front do CRM (legado: exercicios_geral)
                if (!empty($r['frase_completa'])) {
                    $item['frase_completa'] = (string) $r['frase_completa'];
                } elseif (!empty($r['frase'])) {
                    $item['frase_completa'] = (string) $r['frase'];
                }
                if (!empty($item['frase_completa']) && empty($item['frase'])) {
                    $item['frase'] = (string) $item['frase_completa'];
                }
                if ($tipo === 'fill_blanks') {
                    $lac = $decodeJsonOrArray($r['lacunas_json'] ?? null);
                    if (is_array($lac) && count($lac) > 0) {
                        $item['lacunas'] = array_values($lac);
                    } else {
                        $pairs = $parseCsvList(isset($r['resposta_correta']) ? (string) $r['resposta_correta'] : '');
                        $lacunas = [];
                        foreach ($pairs as $par) {
                            $parts = explode(':', $par, 2);
                            if (count($parts) === 2) {
                                $lacunas[] = ['posicao' => (int) trim($parts[0]), 'palavra' => trim($parts[1])];
                            }
                        }
                        if (count($lacunas) > 0) $item['lacunas'] = $lacunas;
                    }
                    $ops = $decodeJsonOrArray($r['palavras_opcoes_json'] ?? null);
                    if (is_array($ops) && count($ops) > 0) {
                        $item['palavras_opcoes'] = array_values($ops);
                    } else {
                        $pal = $parseCsvList(isset($r['palavras_opcoes']) ? (string) $r['palavras_opcoes'] : '');
                        if (count($pal) > 0) $item['palavras_opcoes'] = $pal;
                    }
                } elseif ($tipo === 'text_input') {
                    $lac = $decodeJsonOrArray($r['lacunas_json'] ?? null);
                    if (is_array($lac) && count($lac) > 0) {
                        $item['lacunas'] = array_values($lac);
                    }
                }

                // Opções em exercicios_opcoes, se existirem
                try {
                    $optsSql = 'SELECT ' . \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::selectColumnsSql()
                        . ' FROM exercicios_opcoes WHERE exercicio_id = ? ORDER BY ordem ASC';
                    $opts = $db->fetchAllAssociative($optsSql, [$exId]);
                    if (mp_is_mc_like_exercicio_tipo($tipo)) {
                        $item['opcoes'] = array_values(array_map(function ($o) {
                            $letra = isset($o['letra']) ? (string) $o['letra'] : null;
                            $decoded = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::decodeRow($o, $letra);
                            if ($letra !== null && $letra !== '' && empty($decoded['letra'])) {
                                $decoded['letra'] = strtoupper($letra);
                            }

                            return $decoded;
                        }, $opts));
                    } elseif (in_array($tipo, ['drag_order'], true)) {
                        $item['opcoes'] = array_values(array_map(function ($o) {
                            return [
                                'id' => isset($o['id_opcao']) ? (string) $o['id_opcao'] : null,
                                'texto' => isset($o['texto']) ? (string) $o['texto'] : ''
                            ];
                        }, $opts));
                    } elseif (in_array($tipo, ['column_matching'], true)) {
                        $left = [];
                        $right = [];
                        foreach ($opts as $o) {
                            $col = isset($o['coluna']) ? strtolower(trim((string) $o['coluna'])) : '';
                            $row = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::decodeRow($o, null);
                            if (!empty($o['id_opcao'])) {
                                $row['id'] = (string) $o['id_opcao'];
                            }
                            if ($col === 'esquerda' || $col === 'left') $left[] = $row;
                            elseif ($col === 'direita' || $col === 'right') $right[] = $row;
                        }
                        $item['coluna_esquerda'] = array_values($left);
                        $item['coluna_direita'] = array_values($right);
                    }
                } catch (\Throwable $e) {
                    // Sem tabela/erro: ignora opções
                }

                // Fallbacks quando não existe exercicios_opcoes (legado: exercicios_geral)
                if ($tipo === 'column_matching') {
                    if (empty($item['coluna_esquerda']) && !empty($r['coluna_esquerda_json'])) {
                        $lj = $decodeJsonOrArray($r['coluna_esquerda_json']);
                        if (is_array($lj)) $item['coluna_esquerda'] = array_values($lj);
                    }
                    if (empty($item['coluna_direita']) && !empty($r['coluna_direita_json'])) {
                        $rj = $decodeJsonOrArray($r['coluna_direita_json']);
                        if (is_array($rj)) $item['coluna_direita'] = array_values($rj);
                    }
                    if (empty($item['relacionamentos']) && !empty($r['relacionamentos_json'])) {
                        $rels = $decodeJsonOrArray($r['relacionamentos_json']);
                        if (is_array($rels)) $item['relacionamentos'] = array_values($rels);
                    }
                    if (!empty($item['relacionamentos']) && empty($item['relacionamentos_corretos'])) {
                        $item['relacionamentos_corretos'] = json_encode(array_values($item['relacionamentos']), JSON_UNESCAPED_UNICODE);
                    }
                    if (!empty($item['relacionamentos']) && empty($item['resposta_correta'])) {
                        $item['resposta_correta'] = $item['relacionamentos_corretos'];
                    }
                }

                // Aliases e parses esperados pelo wizard de edição (criacao-atividade):
                // o JS usa `tipo_exercicio`/`titulo_exercicio` e arrays parseados, enquanto a BD
                // guarda em `tipo`/`titulo`/strings JSON. Sem isto, hydrateFromSession() descarta
                // silenciosamente cada exercício e o passo "Modo Aprender/Praticar" abre vazio.
                $item['tipo_exercicio'] = $tipo;
                if (!isset($item['titulo_exercicio'])) {
                    $item['titulo_exercicio'] = $r['titulo'] ?? null;
                }
                if (!isset($item['descricao_exercicio'])) {
                    $item['descricao_exercicio'] = $r['descricao'] ?? null;
                }
                if (!isset($item['video']) && isset($r['video_url'])) {
                    $item['video'] = (string) $r['video_url'];
                }

                if ($tipo === 'multiple_choice' || $tipo === 'multiple_selection') {
                    $respRaw = $r['resposta_correta'] ?? null;
                    $respArr = $decodeJsonOrArray($respRaw);
                    if (!is_array($respArr)) {
                        $respArr = $parseCsvList(is_string($respRaw) ? $respRaw : '');
                    }
                    $item['resposta_correta'] = array_values(array_filter(array_map(function ($v) {
                        return strtoupper(trim((string) $v));
                    }, $respArr), function ($v) { return $v !== ''; }));
                    if ($tipo === 'multiple_selection' && count($item['resposta_correta']) > 0) {
                        $item['respostas_corretas'] = $item['resposta_correta'];
                    }
                } elseif ($tipo === 'true_false') {
                    $rc = strtolower(trim((string) ($r['resposta_correta'] ?? '')));
                    $item['resposta_booleana'] = in_array($rc, ['1', 'true', 'verdadeiro', 'sim', 'v'], true);
                } elseif ($tipo === 'image_multi_points') {
                    $coord = $decodeJsonOrArray($r['coordenada_correta'] ?? null);
                    $item['coordenada_correta'] = is_array($coord) ? array_values($coord) : [];
                } elseif ($tipo === 'drag_order') {
                    $ord = $parseCsvList((string) ($r['ordem_correta'] ?? ''));
                    if (count($ord) > 0) {
                        $item['ordem_correta'] = $ord;
                    }
                } elseif ($tipo === 'column_matching') {
                    if (empty($item['relacionamentos']) && !empty($r['relacionamentos_corretos'])) {
                        $rels = $decodeJsonOrArray($r['relacionamentos_corretos']);
                        if (is_array($rels)) {
                            $item['relacionamentos'] = array_values($rels);
                        }
                    }
                }

                $out[] = $item;
            }

            $response->getBody()->write(json_encode(['success' => true, 'data' => ['exercicios' => $out]]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // POST /crm/atividades/{id}/exercicios-replace - Substitui TODOS os exercícios da atividade
    // Body: { senha, exercicios: [...payload do CRM...], disciplina_id? }
    $group->post('/crm/atividades/{id:[0-9]+}/exercicios-replace', function ($request, $response, $args) use ($db, $crmAtividadesSenha) {
        $data = $request->getParsedBody();
        if (!is_array($data)) {
            $raw = (string) $request->getBody();
            $data = json_decode($raw, true) ?: [];
        }
        $senha = ($request->getQueryParams()['senha'] ?? '') ?: ($data['senha'] ?? '');
        if ($senha !== $crmAtividadesSenha) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Senha inválida.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }
        $atividadeId = (int) $args['id'];
        $exercicios = $data['exercicios'] ?? [];
        if (!is_array($exercicios)) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'exercicios deve ser um array.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
        $exercicios = array_values($exercicios);
        $allowEmpty = !empty($data['allow_empty']) || !empty($data['force_empty']);

        $atividadeRow = $db->fetchAssociative('SELECT id, disciplina_id, titulo FROM atividades WHERE id = ?', [$atividadeId]);
        if (!$atividadeRow) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Atividade não encontrada.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }
        $disciplinaId = isset($atividadeRow['disciplina_id']) ? (int) $atividadeRow['disciplina_id'] : -1;
        if ($disciplinaId < 0) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Atividade sem disciplina válida para vincular exercícios.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        if ($exercicios === [] && !$allowEmpty) {
            try {
                $existentes = (int) $db->fetchOne(
                    'SELECT COUNT(*) FROM atividades_exercicios WHERE atividade_id = ?',
                    [$atividadeId]
                );
            } catch (\Throwable $e) {
                $existentes = 0;
            }
            if ($existentes > 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Recusa-se a apagar todos os exercícios: envie allow_empty=1 para confirmar remoção total.',
                    'code' => 'exercicios_replace_empty_blocked',
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
        }

        try {
            $db->beginTransaction();
            try {
                // Apaga opções antigas (se tabela existir)
                try {
                    $idsOld = $db->fetchFirstColumn('SELECT id FROM atividades_exercicios WHERE atividade_id = ?', [$atividadeId]);
                    if (is_array($idsOld) && count($idsOld) > 0) {
                        $place = implode(',', array_fill(0, count($idsOld), '?'));
                        $db->executeStatement('DELETE FROM exercicios_opcoes WHERE exercicio_id IN (' . $place . ')', array_values($idsOld));
                    }
                } catch (\Throwable $e) {}

                // Apaga exercícios e ordem
                $db->executeStatement('DELETE FROM ordem_exercicios WHERE atividade_id = ?', [$atividadeId]);
                $db->executeStatement('DELETE FROM atividades_exercicios WHERE atividade_id = ?', [$atividadeId]);

                $exIds = [];
                foreach (array_values($exercicios) as $idx => $ex) {
                    if (!is_array($ex)) continue;
                    $tipoExercicio = strtolower(trim((string) ($ex['tipo_exercicio'] ?? '')));
                    $modoExercicioRaw = strtolower(trim((string) ($ex['modo_exercicio'] ?? '')));
                    $modoExercicio = in_array($modoExercicioRaw, ['aprender', 'praticar'], true)
                        ? $modoExercicioRaw
                        : (in_array($tipoExercicio, ['introducao', 'video'], true) ? 'aprender' : 'praticar');

                    $page = isset($ex['page']) && is_numeric($ex['page']) ? (int) $ex['page'] : ($idx + 1);
                    $ordem = isset($ex['ordem']) && is_numeric($ex['ordem']) ? (int) $ex['ordem'] : $idx;

                    $row = [
                        'atividade_id' => $atividadeId,
                        'disciplina_id' => $disciplinaId,
                        'page' => $page,
                        'tipo' => $tipoExercicio,
                        'titulo' => isset($ex['titulo_exercicio']) ? trim((string) $ex['titulo_exercicio']) : null,
                        'descricao' => mp_resolve_exercicio_descricao($ex),
                        'texto' => null,
                        'imagem_url' => null,
                        'imagem_legenda' => null,
                        'imagem_fonte' => null,
                        'video_url' => null,
                        'resposta_correta' => null,
                        'frase' => null,
                        'palavras_opcoes' => null,
                        'ordem_correta' => null,
                        'coordenada_correta' => null,
                        'relacionamentos_corretos' => null,
                        'ordem' => $ordem,
                    ];
                    // Coluna modo_exercicio (se existir)
                    try {
                        $hasModoExercicioColumn = (bool) $db->fetchOne(
                            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'modo_exercicio' LIMIT 1"
                        );
                        if ($hasModoExercicioColumn) $row['modo_exercicio'] = $modoExercicio;
                    } catch (\Throwable $e) {}
                    // Coluna imagem_url (se existir)
                    try {
                        $hasImagemUrlColumn = (bool) $db->fetchOne(
                            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_url' LIMIT 1"
                        );
                        if ($hasImagemUrlColumn) {
                            $img = isset($ex['imagem_url']) ? trim((string) $ex['imagem_url']) : '';
                            $row['imagem_url'] = ($img !== '') ? $img : null;
                        } else {
                            unset($row['imagem_url']);
                        }
                    } catch (\Throwable $e) {
                        unset($row['imagem_url']);
                    }
                    // Coluna imagem_fonte (se existir)
                    try {
                        $hasImagemFonteColumn = (bool) $db->fetchOne(
                            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_fonte' LIMIT 1"
                        );
                        if ($hasImagemFonteColumn) {
                            $fonte = isset($ex['imagem_fonte']) ? trim((string) $ex['imagem_fonte']) : '';
                            $row['imagem_fonte'] = ($fonte !== '') ? $fonte : null;
                        } else {
                            unset($row['imagem_fonte']);
                        }
                    } catch (\Throwable $e) {
                        unset($row['imagem_fonte']);
                    }
                    // Coluna imagem_legenda (se existir)
                    try {
                        $hasImagemLegendaColumn = (bool) $db->fetchOne(
                            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'atividades_exercicios' AND COLUMN_NAME = 'imagem_legenda' LIMIT 1"
                        );
                        if ($hasImagemLegendaColumn) {
                            $leg = isset($ex['imagem_legenda']) ? trim((string) $ex['imagem_legenda']) : '';
                            $row['imagem_legenda'] = ($leg !== '') ? $leg : null;
                        } else {
                            unset($row['imagem_legenda']);
                        }
                    } catch (\Throwable $e) {
                        unset($row['imagem_legenda']);
                    }

                    switch ($tipoExercicio) {
                        case 'introducao':
                            $row['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : '';
                            break;
                        case 'video':
                            $video = isset($ex['video']) ? trim((string) $ex['video']) : '';
                            $row['video_url'] = $video !== '' ? $video : null;
                            break;
                        case 'multiple_choice':
                        case 'multiple_selection':
                            $resp = $ex['resposta_correta'] ?? ($ex['respostas_corretas'] ?? []);
                            $respArray = is_array($resp) ? array_values($resp) : [$resp];
                            $respArray = array_values(array_filter(array_map(function ($v) { return strtoupper(trim((string) $v)); }, $respArray)));
                            $row['resposta_correta'] = !empty($respArray) ? json_encode(array_values(array_unique($respArray)), JSON_UNESCAPED_UNICODE) : null;
                            break;
                        case 'true_false':
                            $row['resposta_correta'] = !empty($ex['resposta_booleana']) ? '1' : '0';
                            break;
                        case 'drag_order':
                            $ordemCorreta = $ex['resposta_correta'] ?? [];
                            if (!is_array($ordemCorreta)) $ordemCorreta = [];
                            $ordemCorreta = array_values(array_map(function ($v) { return (string) $v; }, $ordemCorreta));
                            $row['ordem_correta'] = implode(',', $ordemCorreta);
                            $row['resposta_correta'] = 'ordered';
                            break;
                        case 'map_drag':
                            $x = isset($ex['coordenada_x']) ? (int) $ex['coordenada_x'] : null;
                            $y = isset($ex['coordenada_y']) ? (int) $ex['coordenada_y'] : null;
                            $row['coordenada_correta'] = ($x !== null && $y !== null) ? json_encode(['x' => $x, 'y' => $y], JSON_UNESCAPED_UNICODE) : null;
                            $row['resposta_correta'] = 'answered';
                            break;
                        case 'image_multi_points':
                            $row['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : null;
                            $coords = $ex['coordenada_correta'] ?? [];
                            if (!is_array($coords)) $coords = [];
                            $stored = \MiniPassageiros\Api\Service\ImageMultiRegions::sanitizeForStorage(array_values($coords));
                            $row['coordenada_correta'] = \MiniPassageiros\Api\Service\ImageMultiRegions::jsonEncodeCoordenadaForDb($stored);
                            if (count($stored) > 0 && $row['coordenada_correta'] === null) {
                                throw new \InvalidArgumentException('Não foi possível serializar coordenada_correta (JSON).');
                            }
                            $row['resposta_correta'] = 'answered';
                            break;
                        case 'column_matching':
                            $rels = $ex['relacionamentos'] ?? [];
                            if (!is_array($rels)) $rels = [];
                            $relsJson = json_encode(array_values($rels), JSON_UNESCAPED_UNICODE);
                            $row['relacionamentos_corretos'] = $relsJson;
                            $row['resposta_correta'] = $relsJson;
                            break;
                        case 'text_input':
                            $row['frase'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
                            $lacunasTi = $ex['lacunas'] ?? [];
                            if (!is_array($lacunasTi)) {
                                $lacunasTi = [];
                            }
                            $row['lacunas_json'] = json_encode(array_values($lacunasTi), JSON_UNESCAPED_UNICODE);
                            $row['resposta_correta'] = 'answered';
                            break;
                        case 'fill_blanks':
                            $row['frase'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
                            $palavras = $ex['palavras_opcoes'] ?? [];
                            if (is_array($palavras)) $row['palavras_opcoes'] = implode(',', array_values(array_map(function ($v) { return trim((string) $v); }, $palavras)));
                            $lacunas = $ex['lacunas'] ?? [];
                            if (!is_array($lacunas)) $lacunas = [];
                            $pares = [];
                            foreach ($lacunas as $lac) {
                                if (is_array($lac) && array_key_exists('posicao', $lac) && array_key_exists('palavra', $lac)) {
                                    $pares[] = ((string) $lac['posicao']) . ':' . ((string) $lac['palavra']);
                                }
                            }
                            $row['resposta_correta'] = implode(',', $pares);
                            break;
                    }

                    $coordErrBulk = \MiniPassageiros\Api\Service\ImageMultiRegions::validateCoordenadaCorretaForDb($row['coordenada_correta'] ?? null);
                    if ($coordErrBulk !== null) {
                        throw new \InvalidArgumentException($coordErrBulk);
                    }

                    $db->insert('atividades_exercicios', $row);
                    $newId = (int) $db->lastInsertId();
                    $exIds[] = $newId;

                    // Recria opções (se tabela existir)
                    try {
                        mp_persist_exercicio_opcoes($db, $newId, $tipoExercicio, $ex);
                    } catch (\Throwable $e) {
                        error_log('[exercicios_opcoes] Falha ao gravar opções (exercicios-replace): ' . $e->getMessage());
                        throw $e;
                    }
                }

                // Grava ordem (CRM e legado)
                $ordemPayload = [
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'ordem_exercicios' => $exIds
                ];
                // Reaproveita o mesmo SQL do endpoint /crm/ordem-exercicios (sem revalidar tudo)
                $ordemJson = json_encode(array_values($exIds), JSON_UNESCAPED_UNICODE);
                $db->executeStatement('UPDATE atividades_exercicios SET ordem = 0 WHERE atividade_id = ?', [$atividadeId]);
                foreach ($exIds as $pos => $eid) {
                    $db->executeStatement('UPDATE atividades_exercicios SET ordem = ? WHERE id = ? AND atividade_id = ?', [(int) $pos, (int) $eid, $atividadeId]);
                }
                $sqlOrdem = "INSERT INTO ordem_exercicios (atividade_id, disciplina_id, ordem_json)
                             VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE ordem_json = VALUES(ordem_json), disciplina_id = VALUES(disciplina_id)";
                $db->executeStatement($sqlOrdem, [$atividadeId, $disciplinaId, $ordemJson]);

                $db->commit();
            } catch (\Throwable $tx) {
                $db->rollBack();
                throw $tx;
            }

            $response->getBody()->write(json_encode(['success' => true, 'data' => ['atividade_id' => $atividadeId, 'ordem_exercicios' => array_values($exIds)]]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\InvalidArgumentException $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Erro ao substituir exercícios: ' . $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        } catch (\Throwable $e) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Erro ao substituir exercícios: ' . $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });

    // GET /crm/professores-filtrados?disciplina_id=1&ano_letivo=5
    // Lista professores que ensinam a disciplina/ano selecionados no CRM.
    $group->get('/crm/professores-filtrados', function ($request, $response) use ($db) {
        if ($denied = mp_assert_crm_professor_or_admin($request)) {
            return $denied;
        }
        try {
            $params = $request->getQueryParams();
            $disciplinaId = isset($params['disciplina_id']) ? (int) $params['disciplina_id'] : null;
            $anoLetivo = isset($params['ano_letivo']) ? trim((string) $params['ano_letivo']) : '';

            if ($disciplinaId === null || $disciplinaId < 0) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'message' => 'Parâmetro disciplina_id é obrigatório e deve ser >= 0.'
                ]));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $disciplinaNome = '';
            $disciplina = $db->fetchAssociative('SELECT id, nome FROM disciplinas WHERE id = ?', [$disciplinaId]);
            if ($disciplina && isset($disciplina['nome'])) {
                $disciplinaNome = trim((string) $disciplina['nome']);
            }

            $hasAnoColumn = false;
            try {
                $col = $db->fetchAssociative(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'perfis_professores' AND COLUMN_NAME = 'ano_letivo'"
                );
                $hasAnoColumn = !empty($col);
            } catch (\Throwable $e) {
                $hasAnoColumn = false;
            }

            $sql = "SELECT
                        pp.id,
                        pp.usuario_id,
                        pp.codigo_unico,
                        pp.disciplinas_ensinadas,
                        " . ($hasAnoColumn ? "pp.ano_letivo," : "NULL AS ano_letivo,") . "
                        pp.created_at,
                        pp.updated_at,
                        u.nome_completo AS professor_nome
                    FROM perfis_professores pp
                    INNER JOIN usuarios u ON u.id = pp.usuario_id
                    WHERE u.tipo_usuario = 'professor' AND u.ativo = 1";
            $rows = $db->fetchAllAssociative($sql);

            $matchesDiscipline = function ($disciplinasStr) use ($disciplinaId, $disciplinaNome): bool {
                $raw = trim((string) ($disciplinasStr ?? ''));
                if ($raw === '') {
                    return false;
                }

                $lower = mb_strtolower($raw, 'UTF-8');
                $discName = mb_strtolower(trim((string) $disciplinaNome), 'UTF-8');

                // Tenta JSON array
                $decoded = null;
                if ((str_starts_with($raw, '[') && str_ends_with($raw, ']')) || (str_starts_with($raw, '{') && str_ends_with($raw, '}'))) {
                    $decoded = json_decode($raw, true);
                }
                if (is_array($decoded)) {
                    $flat = [];
                    array_walk_recursive($decoded, function ($v) use (&$flat) { $flat[] = (string) $v; });
                    foreach ($flat as $item) {
                        $itemTrim = trim($item);
                        if ($itemTrim === (string) $disciplinaId) {
                            return true;
                        }
                        if ($discName !== '' && mb_strtolower($itemTrim, 'UTF-8') === $discName) {
                            return true;
                        }
                    }
                }

                // CSV / texto livre
                $parts = array_map('trim', explode(',', $raw));
                foreach ($parts as $p) {
                    if ($p === '') continue;
                    if ($p === (string) $disciplinaId) return true;
                    if ($discName !== '' && mb_strtolower($p, 'UTF-8') === $discName) return true;
                }

                // fallback em contains para casos legados
                if (preg_match('/\b' . preg_quote((string) $disciplinaId, '/') . '\b/u', $raw)) {
                    return true;
                }
                if ($discName !== '' && str_contains($lower, $discName)) {
                    return true;
                }

                return false;
            };

            $matchesAno = function ($anoField) use ($anoLetivo): bool {
                if ($anoLetivo === '') {
                    return true;
                }
                $raw = trim((string) ($anoField ?? ''));
                if ($raw === '') {
                    return false;
                }

                if ($raw === $anoLetivo) {
                    return true;
                }

                // JSON array ou csv
                $decoded = null;
                if ((str_starts_with($raw, '[') && str_ends_with($raw, ']')) || (str_starts_with($raw, '{') && str_ends_with($raw, '}'))) {
                    $decoded = json_decode($raw, true);
                }
                if (is_array($decoded)) {
                    $flat = [];
                    array_walk_recursive($decoded, function ($v) use (&$flat) { $flat[] = (string) $v; });
                    return in_array($anoLetivo, $flat, true);
                }

                $parts = array_map('trim', explode(',', $raw));
                return in_array($anoLetivo, $parts, true);
            };

            $professores = [];
            foreach ($rows as $r) {
                if (!$matchesDiscipline($r['disciplinas_ensinadas'] ?? '')) {
                    continue;
                }
                if (!$matchesAno($r['ano_letivo'] ?? null)) {
                    continue;
                }

                $professores[] = [
                    'perfil_id' => (int) ($r['id'] ?? 0),
                    'usuario_id' => (int) ($r['usuario_id'] ?? 0),
                    'codigo_unico' => $r['codigo_unico'] ?? null,
                    'disciplinas_ensinadas' => $r['disciplinas_ensinadas'] ?? null,
                    'ano_letivo' => $r['ano_letivo'] ?? null,
                    'professor_nome' => $r['professor_nome'] ?? '',
                ];
            }

            usort($professores, function ($a, $b) {
                return strcmp((string) ($a['professor_nome'] ?? ''), (string) ($b['professor_nome'] ?? ''));
            });

            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Professores filtrados com sucesso.',
                'data' => [
                    'disciplina_id' => $disciplinaId,
                    'disciplina_nome' => $disciplinaNome,
                    'ano_letivo' => $anoLetivo !== '' ? $anoLetivo : null,
                    'professores' => $professores
                ]
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao filtrar professores: ' . $e->getMessage()
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    });
    
    // ============================================
    // 2.9. ROTAS DE ADMINISTRAÇÃO (/admin)
    // ============================================
    
    $group->group('/admin', function (RouteCollectorProxy $group) use ($db, $twig) {
        
        // GET /admin/usuarios - Lista todos os usuários com filtros
        $group->get('/usuarios', function ($request, $response) use ($db) {
            try {
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem listar utilizadores');
                }
                
                $queryParams = $request->getQueryParams();
                $whereClause = '';
                $params = [];
                
                if (!empty($queryParams['tipo_usuario'])) {
                    $whereClause .= ' WHERE u.tipo_usuario = ?';
                    $params[] = $queryParams['tipo_usuario'];
                }
                
                if (!empty($queryParams['ativo'])) {
                    $whereClause .= ($whereClause ? ' AND' : ' WHERE') . ' u.ativo = ?';
                    $params[] = $queryParams['ativo'] === 'true' ? 1 : 0;
                }
                
                $usuarios = $db->fetchAllAssociative(
                    "SELECT u.id, u.nome_completo, u.email, u.tipo_usuario, u.codigo_unico, 
                            u.ativo, u.criado_em, e.nome as escola_nome
                     FROM usuarios u
                     LEFT JOIN escolas e ON u.escola_id = e.id
                     $whereClause
                     ORDER BY u.criado_em DESC",
                    $params
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Utilizadores obtidos com sucesso!',
                    'data' => $usuarios
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // PUT /admin/usuarios/:id/status - Ativa ou desativa um usuário
        $group->put('/usuarios/{id}/status', function ($request, $response, $args) use ($db) {
            try {
                $userType = $request->getAttribute('user_type');
                $usuarioId = $args['id'];
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem alterar o estado de utilizadores');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (!isset($data['ativo'])) {
                    throw new Exception('Campo "ativo" é obrigatório');
                }
                
                $ativo = $data['ativo'] === true ? 1 : 0;
                
                $db->update('usuarios', 
                    ['ativo' => $ativo], 
                    ['id' => $usuarioId]
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Estado do utilizador alterado com sucesso!'
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /admin/usuarios/:id/ano-letivo
        // Permite a um admin/professor corrigir o ano letivo de um aluno fora
        // da janela de setembro (ProgressaoAnoService ignora a janela quando
        // a origem é 'admin'). Mesma classe de defesas: lock, histórico,
        // idempotência, UNIQUE(usuario_id, ciclo).
        $group->post('/usuarios/{id}/ano-letivo', function ($request, $response, $args) use ($db) {
            try {
                $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
                if (!in_array($userType, ['admin', 'professor'], true)) {
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'message' => 'Apenas administradores e professores podem corrigir o ano letivo de um aluno.',
                    ], JSON_UNESCAPED_UNICODE));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }

                $alunoId = (int) ($args['id'] ?? 0);
                if ($alunoId <= 0) {
                    throw new \DomainException('id_invalido', 422);
                }

                $body = json_decode((string) $request->getBody(), true);
                if (!is_array($body)) {
                    $body = [];
                }
                $anoLetivoId = isset($body['ano_letivo_id']) ? (int) $body['ano_letivo_id'] : 0;
                $motivo = isset($body['motivo']) ? substr(trim((string) $body['motivo']), 0, 120) : null;
                $curriculoAdaptado = null;
                if (array_key_exists('curriculo_adaptado', $body) && $body['curriculo_adaptado'] !== null) {
                    $curriculoAdaptado = (bool) $body['curriculo_adaptado'];
                }

                $alvo = $db->fetchAssociative(
                    'SELECT id, tipo_usuario FROM usuarios WHERE id = ?',
                    [$alunoId]
                );
                if (!$alvo || ($alvo['tipo_usuario'] ?? '') !== 'aluno') {
                    throw new \DomainException('nao_aluno', 404);
                }

                $serverParams = $request->getServerParams();
                $ip = (string) ($serverParams['REMOTE_ADDR'] ?? '');

                $service = new \MiniPassageiros\Api\Services\ProgressaoAnoService($db);
                $resultado = $service->confirmar($alunoId, $anoLetivoId, '', [
                    'origem' => $userType === 'admin' ? 'admin' : 'professor',
                    'motivo' => $motivo ?: 'correcao_manual',
                    'ip' => $ip !== '' ? $ip : null,
                    'user_agent' => $request->getHeaderLine('User-Agent') ?: null,
                    'request_id' => isset($body['request_id'])
                        ? substr((string) $body['request_id'], 0, 36)
                        : null,
                    'curriculo_adaptado' => $curriculoAdaptado,
                ]);

                $response->getBody()->write(json_encode([
                    'success' => true,
                    'data' => $resultado,
                ], JSON_UNESCAPED_UNICODE));
            } catch (\DomainException $e) {
                $code = $e->getCode();
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'code' => $e->getMessage(),
                    'message' => 'Não foi possível corrigir o ano letivo: ' . $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));
                return $response
                    ->withStatus($code >= 400 && $code <= 599 ? $code : 422)
                    ->withHeader('Content-Type', 'application/json');
            } catch (\Throwable $e) {
                error_log('[POST /admin/usuarios/{id}/ano-letivo] ' . $e->getMessage());
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => 'Erro interno ao corrigir o ano letivo.',
                ], JSON_UNESCAPED_UNICODE));
                return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
            }

            return $response->withHeader('Content-Type', 'application/json');
        });

        // GET /admin/denuncias - Lista todas as denúncias de conteúdo
        $group->get('/denuncias', function ($request, $response) use ($db) {
            try {
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem ver denúncias');
                }
                
                $denuncias = $db->fetchAllAssociative(
                    'SELECT d.*, u.nome_completo as denunciante_nome, a.titulo as atividade_titulo
                     FROM denuncias d
                     JOIN usuarios u ON d.denunciante_id = u.id
                     JOIN atividades a ON d.atividade_id = a.id
                     ORDER BY d.criado_em DESC'
                );
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Denúncias obtidas com sucesso!',
                    'data' => $denuncias
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // POST /admin/atividades - Cria uma nova atividade oficial (template)
        $group->post('/atividades', function ($request, $response) use ($db) {
            try {
                $userId = $request->getAttribute('user_id');
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem criar atividades oficiais');
                }
                
                $data = json_decode($request->getBody()->getContents(), true);
                
                if (empty($data['titulo']) || empty($data['tipo_template']) || empty($data['conteudo'])) {
                    throw new Exception('Dados obrigatórios: titulo, tipo_template, conteudo');
                }
                
                $db->insert('atividades', [
                    'titulo' => $data['titulo'],
                    'descricao' => $data['descricao'] ?? null,
                    'tipo_template' => $data['tipo_template'],
                    'nivel_complexidade' => $data['nivel_complexidade'] ?? 'media',
                    'conteudo' => json_encode($data['conteudo']),
                    'criador_id' => $userId,
                    'eh_oficial' => true
                ]);
                
                $atividadeId = $db->lastInsertId();
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Atividade oficial criada com sucesso!',
                    'data' => ['id' => $atividadeId]
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });
        
        // GET /admin/relatorios/geral - Obtém estatísticas de uso da plataforma
        $group->get('/relatorios/geral', function ($request, $response) use ($db) {
            try {
                $userType = $request->getAttribute('user_type');
                
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem ver relatórios');
                }
                
                // Estatísticas básicas
                $totalUsuarios = $db->fetchOne('SELECT COUNT(*) FROM usuarios');
                $totalProfessores = $db->fetchOne('SELECT COUNT(*) FROM usuarios WHERE tipo_usuario = "professor"');
                $totalAlunos = $db->fetchOne('SELECT COUNT(*) FROM usuarios WHERE tipo_usuario = "aluno"');
                $totalAtividades = $db->fetchOne('SELECT COUNT(*) FROM atividades');
                $totalAtividadesOficiais = $db->fetchOne('SELECT COUNT(*) FROM atividades WHERE eh_oficial = 1');
                $totalGrupos = $db->fetchOne('SELECT COUNT(*) FROM grupos');
                $totalVinculos = $db->fetchOne('SELECT COUNT(*) FROM vinculos_tutor_aprendiz WHERE status = "ativo"');
                $totalAtribuicoes = $db->fetchOne('SELECT COUNT(*) FROM atividades_atribuidas');
                $totalRespostas = $db->fetchOne('SELECT COUNT(*) FROM respostas_atividades');
                
                $relatorio = [
                    'usuarios' => [
                        'total' => (int)$totalUsuarios,
                        'professores' => (int)$totalProfessores,
                        'alunos' => (int)$totalAlunos
                    ],
                    'atividades' => [
                        'total' => (int)$totalAtividades,
                        'oficiais' => (int)$totalAtividadesOficiais,
                        'criadas_por_professores' => (int)$totalAtividades - (int)$totalAtividadesOficiais
                    ],
                    'grupos' => (int)$totalGrupos,
                    'vinculos' => (int)$totalVinculos,
                    'atribuicoes' => (int)$totalAtribuicoes,
                    'respostas' => (int)$totalRespostas,
                    'gerado_em' => date('Y-m-d H:i:s')
                ];
                
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => 'Relatório geral obtido com sucesso!',
                    'data' => $relatorio
                ]));
                
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'error' => true,
                    'message' => $e->getMessage()
                ]));
                return $response->withStatus(403);
            }
            
            return $response->withHeader('Content-Type', 'application/json');
        });

        // POST /admin/notificacoes/novidade-sistema — Anúncio «Novidade da Aplicação» (payload alinhado a json/notificacoes-detalhes.json)
        $group->post('/notificacoes/novidade-sistema', function ($request, $response) use ($db, $twig) {
            try {
                $userType = $request->getAttribute('user_type');
                if ($userType !== 'admin') {
                    throw new Exception('Acesso negado: apenas administradores podem enviar anúncios de novidade');
                }
                $data = json_decode($request->getBody()->getContents(), true);
                if (!is_array($data)) {
                    throw new Exception('Body JSON inválido');
                }
                $eventosEnvio = [];
                $inseridos = \MiniPassageiros\Api\Helpers\NotificacaoHelper::broadcastNovidadeSistema($db, $data, $eventosEnvio);
                $triggerService = new \MiniPassageiros\Api\Services\NotificationEmailTriggerService($db, $twig);
                $emailSvcNov = new \MiniPassageiros\Api\Services\NotificationEmailService($db, $twig);
                foreach ($eventosEnvio as $evento) {
                    if (($evento['evento'] ?? '') === 'email_sintetico') {
                        $destN = isset($evento['destinatario_id']) ? (int) $evento['destinatario_id'] : 0;
                        $rowN = isset($evento['row']) && is_array($evento['row']) ? $evento['row'] : [];
                        if ($destN > 0 && $rowN !== []) {
                            $emailSvcNov->enviarEmailComLinhaSintetica($destN, $rowN);
                        }
                        continue;
                    }
                    $notificacaoId = isset($evento['notificacao_id']) ? (int) $evento['notificacao_id'] : 0;
                    $destinatarioId = isset($evento['destinatario_id']) ? (int) $evento['destinatario_id'] : 0;
                    if ($notificacaoId <= 0 || $destinatarioId <= 0) {
                        continue;
                    }
                    $triggerService->onCreated($notificacaoId, $destinatarioId);
                }
                $response->getBody()->write(json_encode([
                    'success' => true,
                    'message' => $inseridos > 0
                        ? "Foram criadas {$inseridos} notificação(ões) de novidade."
                        : 'Nenhum destinatário encontrado; nada foi criado.',
                    'data' => ['inseridos' => $inseridos],
                ], JSON_UNESCAPED_UNICODE));
            } catch (\InvalidArgumentException $e) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));

                return $response->withStatus(400)->withHeader('Content-Type', 'application/json; charset=utf-8');
            } catch (Exception $e) {
                $response->getBody()->write(json_encode([
                    'success' => false,
                    'error' => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE));

                return $response->withStatus(403)->withHeader('Content-Type', 'application/json; charset=utf-8');
            }

            return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        });
    });
});

// Adiciona middleware de tratamento de erros
$errorMiddleware = $app->addErrorMiddleware((bool) (\MiniPassageiros\Api\Config\App::getConfig()['app']['debug'] ?? false), true, true);

// Middleware de tratamento de rotas não encontradas
$app->map(['GET', 'POST', 'PUT', 'DELETE', 'PATCH'], '/{routes:.+}', function ($request, $response) {
    $response->getBody()->write(json_encode([
        'error' => true,
        'message' => 'Rota não encontrada',
        'code' => 404,
        'available_routes' => [
            'GET /api/ - Documentação',
            'GET /health - Health check',
            'POST /api/v1/auth/register - Registro de usuário',
            'POST /api/v1/auth/login - Login',
            'POST /api/v1/auth/forgot-password - Pedir link de recuperação (JSON: email)',
            'GET /api/v1/auth/reset-password/validate - Validar token de reset (?token=...)',
            'POST /api/v1/auth/reset-password - Redefinir palavra-passe (JSON: token, senha, confirmar_senha)',
            'GET /api/v1/auth/me - Dados do usuário',
            'PATCH /api/v1/auth/me/preferencias - Atualizar preferências',
            'PUT /api/v1/auth/me - Atualizar perfil',
            'POST /api/v1/auth/me/verify-password - Confirmar palavra-passe atual (JSON: password)',
            'DELETE /api/v1/auth/me - Desativar conta (JSON: password, confirmacao)',
            'GET /api/v1/vinculos/professores - Listar professores vinculados (Aluno)',
            'GET /api/v1/vinculos/meus-professores - Lista todas as disciplinas com professores vinculados (Aluno)',
            'POST /api/v1/vinculos/vincular-professor - Vincular professor a disciplina usando código único (Aluno)',
            'DELETE /api/v1/vinculos/desconectar-professor - Desconectar professor de uma disciplina (Aluno)',
            'GET /api/v1/vinculos/alunos - Listar alunos vinculados (Professor)',
            'POST /api/v1/vinculos/solicitar - Solicitar vínculo',
            'POST /api/v1/vinculos/{id}/aceitar - Aceitar vínculo',
            'DELETE /api/v1/vinculos/{id} - Remover vínculo',
            'GET /api/v1/recursos - Listar recursos',
            'GET /api/v1/recursos/{id} - Obter recurso',
            'POST /api/v1/recursos - Criar recurso (Admin)',
            'PUT /api/v1/recursos/{id} - Atualizar recurso (Admin)',
            'GET /api/v1/atividades/oficiais - Listar atividades oficiais (Professor)',
            'GET /api/v1/atividades/minhas - Listar minhas atividades (Professor)',
            'GET /api/v1/atividades/{id} - Obter atividade',
            'POST /api/v1/atividades/por-disciplina - Obter atividade (disciplina+id), body: { disciplina_id, atividade_id }',
            'GET /api/v1/atividades/{disciplina_id}/{atividade_id}/detalhes - Obter detalhes da atividade',
            'GET /api/v1/atividades/{disciplina_id}/{atividade_id}/exercicios - Obter exercícios da atividade',
            'POST /api/v1/exercicios/por-ordem - Obter exercícios por ordem (ordem_exercicios + exercicios_geral)',
            'GET /api/v1/respostas - Listar minhas respostas (usuarios_atividades_respostas)',
            'GET /api/v1/professores/atividades/{atividade_id}/respostas-meus-alunos - Respostas dos alunos (dono; vínculo ou atribuição) ?disciplina_id=',
            'POST /api/v1/exercicios/respostas - Gravar respostas (exercicios_respostas + usuarios_atividades_respostas)',
            'POST /api/v1/crm/atividades - Criar atividade (CRM)',
            'POST /api/v1/crm/exercicios - Criar exercício unitário (CRM)',
            'POST /api/v1/crm/ordem-exercicios - Gravar ordem dos exercícios (CRM)',
            'POST /api/v1/crm/atividades-completas - Criar atividade + exercícios + ordem (CRM)',
            'GET /api/v1/crm/professores-filtrados - Listar professores filtrados por disciplina/ano (CRM)',
            'POST /api/v1/atividades - Criar atividade (Professor)',
            'DELETE /api/v1/atividades/{id} - Excluir atividade (Professor)',
            'POST /api/v1/atividades/{id}/denunciar - Denunciar atividade',
            'GET /api/v1/disciplinas - Listar disciplinas',
            'GET /api/v1/disciplinas/{id} - Obter disciplina',
            'GET /api/v1/disciplinas/{id}/atividades - Listar atividades da disciplina (tabela atividades)',
            'GET /api/v1/cursos - Listar cursos',
            'GET /api/v1/cursos/{id} - Obter curso',
            'POST /api/v1/cursos/percursos/taxa-conclusao-por-disciplina - Taxa de conclusão por disciplina (Geral vs. Meus alunos)',
            'GET /api/v1/cursos/{cursoId}/taxa-conclusao - Taxa de conclusão agregada de um percurso (Geral vs. Meus alunos)',
            'POST /api/v1/cursos - Criar percurso (Professor)',
            'POST /api/v1/cursos/{id}/capa - Upload imagem de capa (Professor, multipart campo capa)',
            'PUT /api/v1/cursos/{id} - Atualizar percurso (Professor)',
            'PATCH /api/v1/cursos/{id}/atividades/ordem - Reordenar atividades do percurso (Professor)',
            'DELETE /api/v1/cursos/{id} - Eliminar percurso (Professor)',
            'GET /api/v1/home - Dados da página inicial',
            'POST /api/v1/favoritos/atividades - Adicionar atividade aos favoritos',
            'DELETE /api/v1/favoritos/atividades/{disciplina_id}/{atividade_id} - Remover atividade dos favoritos',
            'GET /api/v1/favoritos/atividades - Listar atividades favoritas',
            'POST /api/v1/favoritos/cursos - Adicionar curso aos favoritos',
            'DELETE /api/v1/favoritos/cursos/{curso_id} - Remover curso dos favoritos',
            'GET /api/v1/favoritos/cursos - Listar cursos favoritos',
            'GET /api/v1/destaques - Listar destaques (itens mais favoritados)',
            'GET /api/v1/destaques/recomendacoes - Listar recomendações dos professores',
            'POST /api/v1/visualizacoes/cursos - Registar visualização de curso (Mais Acedidos)',
            'POST /api/v1/visualizacoes/atividades - Registar visualização de atividade (Mais Acedidos)',
            'GET /api/v1/mais-acedidos - Listar mais acedidos (ranking por popularidade)',
            'GET /api/v1/grupos - Listar grupos (Professor)',
            'POST /api/v1/grupos - Criar grupo (Professor)',
            'GET /api/v1/grupos/{id} - Obter grupo (Professor)',
            'PUT /api/v1/grupos/{id} - Atualizar grupo (Professor)',
            'DELETE /api/v1/grupos/{id} - Excluir grupo (Professor)',
            'POST /api/v1/atribuicoes - Atribuir atividade (Professor)',
            'GET /api/v1/atribuicoes/recebidas - Listar atribuições recebidas (Aluno)',
            'GET /api/v1/atribuicoes/enviadas - Listar atribuições enviadas (Professor)',
            'POST /api/v1/atribuicoes/{id}/responder - Responder atividade (Aluno)',
            'GET /api/v1/atribuicoes/{id}/respostas - Ver respostas (Professor)',
            'GET /api/v1/notificacoes - Listar notificações',
            'POST /api/v1/notificacoes/marcar-como-lidas - Marcar como lidas',
            'GET /api/v1/admin/usuarios - Listar usuários (Admin)',
            'PUT /api/v1/admin/usuarios/{id}/status - Alterar status usuário (Admin)',
            'GET /api/v1/admin/denuncias - Listar denúncias (Admin)',
            'POST /api/v1/admin/atividades - Criar atividade oficial (Admin)',
            'GET /api/v1/admin/relatorios/geral - Relatório geral (Admin)',
            'POST /api/v1/admin/notificacoes/novidade-sistema - Anúncio novidade da app (Admin)'
        ]
    ]));
    return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
});

// Executa a aplicação
$app->run();
