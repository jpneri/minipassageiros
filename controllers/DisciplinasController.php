<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class DisciplinasController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function detalhes(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $disciplinaId = isset($args['id']) ? (int) $args['id'] : 0;
        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL)), '/');
        $token = $_SESSION['token'] ?? '';

        $disciplinaData = [
            'id' => $disciplinaId,
            'nome' => 'Disciplina',
            'cor' => '#22C55E',
            'cor_clara' => '#DCFCE1',
            'slug' => 'default',
        ];
        $atividades = [];
        $totalResultados = 0;
        $nomeDisciplina = 'Disciplina';
        $corDisciplina = '#22C55E';

        // 1) Buscar metadados da disciplina
        $disciplinaApi = $this->apiGetJson($apiBase . '/api/v1/disciplinas/' . $disciplinaId, $token);
        if (($disciplinaApi['success'] ?? false) && isset($disciplinaApi['data']['disciplina']) && is_array($disciplinaApi['data']['disciplina'])) {
            $d = $disciplinaApi['data']['disciplina'];
            $disciplinaData = [
                'id' => $disciplinaId,
                'nome' => $d['nome'] ?? 'Disciplina',
                'cor' => $d['cor'] ?? '#22C55E',
                'cor_clara' => $d['cor_background'] ?? $d['cor_borda'] ?? '#DCFCE1',
                'slug' => $d['slug'] ?? $d['disciplina_slug'] ?? 'default',
            ];
            $nomeDisciplina = $disciplinaData['nome'];
            $corDisciplina = $disciplinaData['cor'];
        }

        if (empty($disciplinaData['slug']) || $disciplinaData['slug'] === 'default') {
            $disciplinaData['slug'] = $this->normalizarSlug((string) ($disciplinaData['nome'] ?? ''));
        }

        $disciplinaData['cor'] = $this->sanitizarCorHex((string) ($disciplinaData['cor'] ?? ''), '#22C55E');
        $disciplinaData['cor_clara'] = $this->sanitizarCorHex((string) ($disciplinaData['cor_clara'] ?? ''), '#DCFCE1');
        $corDisciplina = $disciplinaData['cor'];

        // 2) Buscar atividades da disciplina (nova rota dedicada)
        $atividadesApi = $this->apiGetJson($apiBase . '/api/v1/disciplinas/' . $disciplinaId . '/atividades', $token);
        $atividadesBrutas = [];
        if (($atividadesApi['success'] ?? false) && isset($atividadesApi['data']['atividades']) && is_array($atividadesApi['data']['atividades'])) {
            $atividadesBrutas = $atividadesApi['data']['atividades'];
        } else {
            // Fallback: usa rota já existente /disciplinas/{id} (que retorna disciplina.atividades)
            $disciplinaCompletaApi = $this->apiGetJson($apiBase . '/api/v1/disciplinas/' . $disciplinaId, $token);
            if (($disciplinaCompletaApi['success'] ?? false)
                && isset($disciplinaCompletaApi['data']['disciplina']['atividades'])
                && is_array($disciplinaCompletaApi['data']['disciplina']['atividades'])) {
                $atividadesBrutas = $disciplinaCompletaApi['data']['disciplina']['atividades'];
            }
        }

        if (!empty($atividadesBrutas)) {
            foreach ($atividadesBrutas as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $anoLetivoId = isset($a['ano_letivo_id']) ? (int) $a['ano_letivo_id'] : null;
                $professorId = isset($a['professor_id']) ? (int) $a['professor_id'] : null;
                $professorNome = isset($a['professor_nome']) ? trim((string) $a['professor_nome']) : '';
                $pdfUrl = $this->resolverPdfUrlAtividade($a);
                $pdfAnexoId = $this->resolverPdfAnexoIdAtividade($a);
                $corAtividade = $this->sanitizarCorHex(
                    (string) ($a['disciplina_cor'] ?? $a['cor'] ?? ''),
                    $corDisciplina
                );
                $corClaraAtividade = $this->sanitizarCorHex(
                    (string) ($a['disciplina_cor_background'] ?? $a['cor_background'] ?? $a['cor_borda'] ?? ''),
                    $disciplinaData['cor_clara']
                );
                $atividades[] = [
                    'id' => (int) ($a['id'] ?? 0),
                    'titulo' => $a['titulo'] ?? '',
                    'subtitulo' => $a['subtitulo'] ?? '',
                    'descricao' => $a['descricao'] ?? '',
                    'tema' => $a['tema'] ?? '',
                    'ano' => $anoLetivoId ? ($anoLetivoId . 'º Ano') : '—',
                    'professor' => $professorNome !== '' ? $professorNome : ($professorId ? ('Professor ID ' . $professorId) : '—'),
                    'disciplina' => $nomeDisciplina,
                    'naMinhaLista' => false,
                    'modo_aprender' => $this->resolverModoAtividade($a, 'modo_aprender'),
                    'modo_praticar' => $this->resolverModoAtividade($a, 'modo_praticar'),
                    'possui_pdf' => $this->resolverPossuiPdfAtividade($a),
                    'pdf_anexo_id' => $pdfAnexoId,
                    'pdf_url' => $pdfUrl,
                    'miniatura_atividade' => $this->resolverMiniaturaAtividade($a),
                    'imagem_principal' => $this->resolverImagemPrincipalAtividade($a),
                    'cor' => $corAtividade,
                    'cor_clara' => $corClaraAtividade,
                ];
            }
        }
        $totalResultados = count($atividades);
        
        $html = $this->twig->render('disciplinas/detalhes.html.twig', [
            'activeMenu' => 'home',
            'id' => $args['id'] ?? null,
            'disciplina' => $disciplinaData,
            'atividades' => $atividades,
            'totalResultados' => $totalResultados,
            'nomeDisciplina' => $nomeDisciplina,
            'corDisciplina' => $corDisciplina,
            'corClaraDisciplina' => $disciplinaData['cor_clara'],
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private function apiGetJson(string $url, string $token = ''): array
    {
        $ch = curl_init();
        $headers = ['Content-Type: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $result = curl_exec($ch);
        curl_close($ch);

        if ($result === false) {
            return [];
        }
        $decoded = json_decode((string) $result, true);
        return is_array($decoded) ? $decoded : [];
    }

    public function toggleNaMinhaLista(Request $request, Response $response, array $args): Response
    {
        $body = $request->getBody()->getContents();
        $params = json_decode($body, true);

        $disciplinaId = isset($params['disciplinaId']) ? (int)$params['disciplinaId'] : null;
        $atividadeId = isset($params['atividadeId']) ? (int)$params['atividadeId'] : null;
        $naMinhaLista = isset($params['naMinhaLista']) ? (bool)$params['naMinhaLista'] : null;

        if ($disciplinaId === null || $atividadeId === null || !isset($params['naMinhaLista'])) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Parâmetros inválidos'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = (string) ($_SESSION['token'] ?? '');
        if ($token === '') {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Sessão expirada. Inicie sessão novamente.'
            ]));
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')), '/');
        if ($apiBase === '') {
            $uri = $request->getUri();
            $apiBase = $uri->getScheme() . '://' . $uri->getHost();
            if ($uri->getPort() !== null) {
                $apiBase .= ':' . $uri->getPort();
            }
        }

        if ($naMinhaLista) {
            // Adiciona aos favoritos
            $result = $this->apiRequestJson(
                'POST',
                $apiBase . '/api/v1/favoritos/atividades',
                $token,
                [
                    'atividade_id' => $atividadeId,
                    'disciplina_id' => $disciplinaId
                ]
            );
        } else {
            // Remove dos favoritos
            $result = $this->apiRequestJson(
                'DELETE',
                $apiBase . '/api/v1/favoritos/atividades/' . $disciplinaId . '/' . $atividadeId,
                $token,
                null
            );
        }

        $ok = (bool) ($result['ok'] ?? false);
        $payload = $result['payload'] ?? [];

        if (!$ok || !is_array($payload) || !($payload['success'] ?? false)) {
            $message = 'Erro ao atualizar favoritos';
            if (is_array($payload)) {
                $message = $payload['error']['message'] ?? $payload['message'] ?? $message;
            }
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $message
            ]));
            return $response->withStatus((int) ($result['status'] ?? 500))->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Atualizado com sucesso',
            'naMinhaLista' => $naMinhaLista
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Faz requisição HTTP JSON autenticada para a API.
     * @return array{ok:bool,status:int,payload:array<mixed>|null}
     */
    private function apiRequestJson(string $method, string $url, string $token, ?array $body = null): array
    {
        $ch = curl_init();
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];

        $opts = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        }
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $payload = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $payload = is_array($decoded) ? $decoded : null;
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'payload' => $payload,
        ];
    }

    private function resolverModoAtividade(array $atividade, string $campo): int
    {
        $alternativos = $campo === 'modo_aprender'
            ? ['modo_aprender', 'modoAprender']
            : ['modo_praticar', 'modoPraticar'];

        foreach ($alternativos as $key) {
            if (!array_key_exists($key, $atividade)) {
                continue;
            }
            $valor = $atividade[$key];
            if (is_bool($valor)) {
                return $valor ? 1 : 0;
            }
            if (is_numeric($valor)) {
                return ((int) $valor) === 1 ? 1 : 0;
            }
            if (is_string($valor)) {
                $normalizado = strtolower(trim($valor));
                if (in_array($normalizado, ['1', 'true', 'sim', 'yes'], true)) {
                    return 1;
                }
                if (in_array($normalizado, ['0', 'false', 'nao', 'não', 'no'], true)) {
                    return 0;
                }
            }
        }

        // Mantém compatibilidade: se a API não enviar os campos, assume ambos ativos.
        return 1;
    }

    private function resolverPossuiPdfAtividade(array $atividade): bool
    {
        if ($this->atividadeTemAnexosPreenchidos($atividade)) {
            return true;
        }

        foreach (['possui_pdf', 'tem_pdf', 'pdf_disponivel', 'has_pdf'] as $key) {
            if (!array_key_exists($key, $atividade)) {
                continue;
            }
            $valor = $atividade[$key];
            if (is_bool($valor)) {
                return $valor;
            }
            if (is_numeric($valor)) {
                return ((int) $valor) === 1;
            }
            if (is_string($valor)) {
                $normalizado = strtolower(trim($valor));
                if (in_array($normalizado, ['1', 'true', 'sim', 'yes'], true)) {
                    return true;
                }
                if (in_array($normalizado, ['0', 'false', 'nao', 'não', 'no'], true)) {
                    return false;
                }
            }
        }

        if ($this->resolverPdfAnexoIdAtividade($atividade) !== null) {
            return true;
        }

        if ($this->resolverPdfUrlAtividade($atividade) !== null) {
            return true;
        }

        $conteudoJson = $atividade['conteudo_json'] ?? null;
        if (is_string($conteudoJson) && $conteudoJson !== '') {
            $decoded = json_decode($conteudoJson, true);
            if (is_array($decoded) && !empty($decoded['anexos']) && is_array($decoded['anexos'])) {
                foreach ($decoded['anexos'] as $anexo) {
                    if (!is_array($anexo)) {
                        continue;
                    }
                    $tipo = strtolower(trim((string) ($anexo['tipo'] ?? $anexo['tipo_arquivo'] ?? '')));
                    $url = strtolower(trim((string) ($anexo['url'] ?? $anexo['caminho_arquivo'] ?? '')));
                    $nome = strtolower(trim((string) ($anexo['nome_arquivo'] ?? $anexo['titulo'] ?? '')));
                    if (str_contains($tipo, 'pdf') || str_contains($url, '.pdf') || str_contains($nome, '.pdf')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function resolverPdfAnexoIdAtividade(array $atividade): ?int
    {
        foreach (['pdf_anexo_id', 'pdf_principal_anexo_id'] as $key) {
            if (!isset($atividade[$key]) || !is_numeric($atividade[$key])) {
                continue;
            }
            $id = (int) $atividade[$key];
            if ($id > 0) {
                return $id;
            }
        }

        $anexosRaw = $atividade['anexos'] ?? null;
        if (is_numeric($anexosRaw)) {
            $id = (int) $anexosRaw;
            if ($id > 0) {
                return $id;
            }
        }

        if (is_string($anexosRaw)) {
            $trim = trim($anexosRaw);
            if ($trim !== '' && strtolower($trim) !== 'null') {
                $decoded = json_decode($trim, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    foreach ($decoded as $item) {
                        if (is_numeric($item) && (int) $item > 0) {
                            return (int) $item;
                        }
                    }
                } elseif (is_numeric($trim) && (int) $trim > 0) {
                    return (int) $trim;
                }
            }
        }

        if (is_array($anexosRaw)) {
            foreach ($anexosRaw as $item) {
                if (is_numeric($item) && (int) $item > 0) {
                    return (int) $item;
                }
                if (is_array($item) && isset($item['id']) && is_numeric($item['id']) && (int) $item['id'] > 0) {
                    return (int) $item['id'];
                }
            }
        }

        return null;
    }

    private function resolverPdfUrlAtividade(array $atividade): ?string
    {
        foreach (['pdf_url', 'pdf_principal_url', 'url_pdf'] as $key) {
            $valor = trim((string) ($atividade[$key] ?? ''));
            if ($valor !== '') {
                return $valor;
            }
        }
        return null;
    }

    private function atividadeTemAnexosPreenchidos(array $atividade): bool
    {
        if (!array_key_exists('anexos', $atividade)) {
            return false;
        }

        $anexos = $atividade['anexos'];
        if ($anexos === null) {
            return false;
        }

        if (is_array($anexos)) {
            return count($anexos) > 0;
        }

        if (is_numeric($anexos)) {
            return ((int) $anexos) > 0;
        }

        if (is_string($anexos)) {
            $trim = trim($anexos);
            if ($trim === '' || strtolower($trim) === 'null' || $trim === '[]') {
                return false;
            }
            return true;
        }

        return false;
    }

    private function resolverMiniaturaAtividade(array $atividade): ?string
    {
        foreach (['miniatura_atividade', 'imagem_url'] as $key) {
            $valor = trim((string) ($atividade[$key] ?? ''));
            if ($valor !== '') {
                return $valor;
            }
        }
        return null;
    }

    private function resolverImagemPrincipalAtividade(array $atividade): ?string
    {
        foreach (['imagem_principal', 'imagem_secundaria'] as $key) {
            $valor = trim((string) ($atividade[$key] ?? ''));
            if ($valor !== '') {
                return $valor;
            }
        }

        $conteudoJson = $atividade['conteudo_json'] ?? null;
        if (is_string($conteudoJson) && $conteudoJson !== '') {
            $decoded = json_decode($conteudoJson, true);
            if (is_array($decoded)) {
                foreach (['imagem_principal', 'imagem_secundaria'] as $key) {
                    $valor = trim((string) ($decoded[$key] ?? ''));
                    if ($valor !== '') {
                        return $valor;
                    }
                }
            }
        }

        return null;
    }

    private function normalizarSlug(string $texto): string
    {
        $slug = strtolower(trim($texto));
        if ($slug === '') {
            return 'default';
        }

        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slug);
        if (is_string($ascii) && $ascii !== '') {
            $slug = strtolower($ascii);
        }

        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : 'default';
    }

    private function sanitizarCorHex(string $cor, string $fallback): string
    {
        $c = trim($cor);
        if ($c !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $c)) {
            return $c;
        }

        return $fallback;
    }
}

