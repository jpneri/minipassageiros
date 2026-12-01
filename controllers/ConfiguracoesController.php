<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class ConfiguracoesController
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

        $jsonPath = __DIR__ . '/../json/configuracoes.json';
        $configuracoesData = [];
        if (file_exists($jsonPath)) {
            $raw = file_get_contents($jsonPath);
            $configuracoesData = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        }

        $me = $this->buscarMeDaAPI($request);
        $tipoUsuario = '';
        // Modelo "Tutor + perfis-criança" (Netflix) — Fase 1: quando há um
        // perfil-criança activo, a API marca o `user` como `tipo_usuario='aluno'`
        // e anexa `user._tutor` com os dados originais do tutor. O template usa
        // estas duas variáveis para mostrar "Conta gerida por <Tutor>" no card
        // de Conta e esconder os botões sensíveis (palavra-passe, desativar)
        // que devem ficar restritos à conta-tutor.
        $tutorGestor = null;
        $perfilCriancaAtivo = false;
        if ($me !== null) {
            ['perfil' => $perfil, 'conta' => $conta] = $this->montarPerfilEConta($me);
            /** @var array<string, mixed> $user */
            $user = is_array($me['user'] ?? null) ? $me['user'] : [];
            $tipoUsuario = (string) ($user['tipo_usuario'] ?? '');
            if (isset($user['_tutor']) && is_array($user['_tutor'])) {
                $perfilCriancaAtivo = true;
                $tutorGestor = [
                    'nome' => (string) ($user['_tutor']['nome_completo'] ?? ''),
                    'email' => (string) ($user['_tutor']['email'] ?? ''),
                    'codigoUnico' => (string) ($user['_tutor']['codigo_unico'] ?? ''),
                ];
            }
        } else {
            $perfil = $configuracoesData['perfil'] ?? [];
            $conta = $configuracoesData['conta'] ?? [];
        }

        ['perfil' => $perfil, 'conta' => $conta] = $this->aplicarFallbackPerfilConta(
            is_array($perfil) ? $perfil : [],
            is_array($conta) ? $conta : []
        );

        if ($tipoUsuario === 'professor') {
            $d = trim((string) ($perfil['disciplinas'] ?? ''));
            if ($d !== '' && $d !== 'Não informado') {
                $perfil['disciplinas'] = $this->resolverDisciplinasProfessorParaExibicao($request, $d);
            }
        }

        $perfil['disciplinas_resumo'] = $this->resumirDisciplinasCampoPerfil(trim((string) ($perfil['disciplinas'] ?? '')));

        $notificacoes = $configuracoesData['notificacoes'] ?? [];
        $acessibilidade = $configuracoesData['acessibilidade'] ?? [];
        if ($me !== null && isset($me['preferencias']) && is_array($me['preferencias'])) {
            $prefsMerged = PreferenciasUsuarioHelper::mergeArmazenadoComPadrao($me['preferencias'], $tipoUsuario);
            $exib = PreferenciasUsuarioHelper::paraExibicao($prefsMerged, $tipoUsuario);
            $notificacoes = $exib['notificacoes'];
            $acessibilidade = $exib['acessibilidade'];
        }

        $apiBaseUrl = $this->resolverApiBaseUrl($request);
        $token = $_SESSION['token'] ?? '';

        // (Removido em Jun 2026) — `$anosLetivos` deixou de ser passado ao Twig
        // depois de retirarmos o <select> editável de "Ano letivo atual" do card
        // de Perfil. No painel-criança a edição faz-se em `/perfis → Editar
        // perfil`; para alunos legados o ano fica visível em "Ciclo Escolar".

        $html = $this->twig->render('configuracoes/index.html.twig', [
            'activeMenu' => 'configuracoes',
            'tipoUsuario' => $tipoUsuario,
            'perfil' => $perfil,
            'conta' => $conta,
            'notificacoes' => $notificacoes,
            'acessibilidade' => $acessibilidade,
            'ajudaSuporte' => $configuracoesData['ajudaSuporte'] ?? [],
            'apiBaseUrl' => $apiBaseUrl,
            'token' => $token,
            'perfilCriancaAtivo' => $perfilCriancaAtivo,
            'tutorGestor' => $tutorGestor,
            'supportUser' => SuporteController::supportContext(),
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * @return array<string, mixed>|null — ['user' => ..., 'profile' => ...] ou null
     */
    private function buscarMeDaAPI(Request $request): ?array
    {
        if (empty($_SESSION['token'])) {
            return null;
        }

        $apiBase = rtrim($this->resolverApiBaseUrl($request), '/');
        $apiUrl = $apiBase . '/api/v1/auth/me';

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $_SESSION['token'],
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($httpCode !== 200 || $apiResponse === false) {
            return null;
        }

        $data = json_decode($apiResponse, true);
        if (!is_array($data) || empty($data['success'])) {
            return null;
        }

        $payload = $data['data'] ?? null;
        if (!is_array($payload) || !isset($payload['user'])) {
            return null;
        }

        return $payload;
    }

    private function resolverApiBaseUrl(Request $request): string
    {
        $apiBase = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        if ($apiBase === '') {
            $uri = $request->getUri();
            $scheme = $uri->getScheme() ?: (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
            $authority = $uri->getAuthority();
            if ($authority === '') {
                $authority = $_SERVER['HTTP_HOST'] ?? '';
            }
            $apiBase = $scheme . '://' . $authority;
        }

        return rtrim($apiBase, '/');
    }

    /**
     * Preenche campos vazios (null, string vazia ou só espaços) com texto acessível.
     *
     * @param array<string, mixed> $perfil
     * @param array<string, mixed> $conta
     * @return array{perfil: array<string, string>, conta: array<string, string>}
     */
    private function aplicarFallbackPerfilConta(array $perfil, array $conta): array
    {
        $vazio = 'Não informado';
        $norm = static function ($s) use ($vazio): string {
            $t = trim((string) ($s ?? ''));
            return $t === '' ? $vazio : $t;
        };

        return [
            'perfil' => [
                'nome' => $norm($perfil['nome'] ?? ''),
                'dataNascimento' => $norm($perfil['dataNascimento'] ?? ''),
                'escola' => $norm($perfil['escola'] ?? ''),
                'cicloEscolar' => $norm($perfil['cicloEscolar'] ?? ''),
                'disciplinas' => $norm($perfil['disciplinas'] ?? ''),
                // Campos do aluno: preservar tipos (int/bool) — não passam por $norm.
                'anoLetivoId' => isset($perfil['anoLetivoId']) ? (int) $perfil['anoLetivoId'] : 0,
                'anoLetivoNome' => $norm($perfil['anoLetivoNome'] ?? ''),
                'curriculoAdaptado' => !empty($perfil['curriculoAdaptado']),
            ],
            'conta' => [
                'email' => $norm($conta['email'] ?? ''),
                'idAluno' => $norm($conta['idAluno'] ?? ''),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $meData
     * @return array{perfil: array<string, string>, conta: array<string, string>}
     */
    private function montarPerfilEConta(array $meData): array
    {
        /** @var array<string, mixed> $user */
        $user = $meData['user'] ?? [];
        /** @var array<string, mixed> $profile */
        $profile = is_array($meData['profile'] ?? null) ? $meData['profile'] : [];
        $tipo = (string) ($user['tipo_usuario'] ?? '');

        $dataNasc = '';
        if ($tipo === 'aluno' && !empty($profile['data_nascimento'])) {
            $raw = (string) $profile['data_nascimento'];
            $ts = strtotime($raw);
            if ($ts !== false) {
                $dataNasc = date('d/m/Y', $ts);
                // Anexa a idade calculada no formato "dd/mm/aaaa - N ano(s)".
                // Decremento se o aniversário deste ano ainda não chegou.
                $hoje = new \DateTimeImmutable('today');
                $nasc = (new \DateTimeImmutable('@' . $ts))->setTimezone($hoje->getTimezone());
                $idade = (int) $hoje->diff($nasc)->y;
                if ($idade >= 0) {
                    $dataNasc .= ' - ' . $idade . ' ' . ($idade === 1 ? 'ano' : 'anos');
                }
            } else {
                $dataNasc = $raw;
            }
        }

        $disciplinas = '';
        if ($tipo === 'professor') {
            // O /api/v1/auth/me devolve "profile" como 1ª linha + "profile.vinculos" com TODAS as linhas.
            // Em BD, o professor pode ter múltiplas disciplinas (uma linha por disciplina↔ano).
            $ids = [];
            $vinculos = $profile['vinculos'] ?? null;
            if (is_array($vinculos) && $vinculos !== []) {
                foreach ($vinculos as $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    if (!array_key_exists('disciplinas_ensinadas', $v)) {
                        continue;
                    }
                    $raw = $v['disciplinas_ensinadas'];
                    if ($raw === null || $raw === '') {
                        continue;
                    }
                    $n = (int) $raw;
                    if ($n >= 0) {
                        $ids[$n] = true;
                    }
                }
            } else {
                $rawDisc = $profile['disciplinas_ensinadas'] ?? null;
                if ($rawDisc !== null && $rawDisc !== '') {
                    $n = (int) $rawDisc;
                    if ($n >= 0) {
                        $ids[$n] = true;
                    }
                }
            }

            if ($ids !== []) {
                $disciplinas = implode(',', array_map('strval', array_keys($ids)));
            }
        }

        $anoLetivoIdAluno = 0;
        $anoLetivoNomeAluno = '';
        $curriculoAdaptado = false;
        if ($tipo === 'aluno') {
            $anoLetivoIdAluno = isset($user['ano_letivo_id']) && $user['ano_letivo_id'] !== null
                ? (int) $user['ano_letivo_id']
                : 0;
            $anoLetivoNomeAluno = trim((string) ($user['ano_letivo'] ?? ''));
            $curriculoAdaptado = !empty($profile['curriculo_adaptado']);
        }

        return [
            'perfil' => [
                'nome' => (string) ($user['nome_completo'] ?? ''),
                'dataNascimento' => $dataNasc,
                'escola' => (string) ($user['escola_nome'] ?? ''),
                'cicloEscolar' => $this->obterCicloEscolarParaExibicao($user, $tipo),
                'disciplinas' => $disciplinas,
                'anoLetivoId' => $anoLetivoIdAluno,
                'anoLetivoNome' => $anoLetivoNomeAluno,
                'curriculoAdaptado' => $curriculoAdaptado,
            ],
            'conta' => [
                'email' => (string) ($user['email'] ?? ''),
                'idAluno' => (string) ($user['codigo_unico'] ?? ''),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $user
     */
    private function obterCicloEscolarParaExibicao(array $user, string $tipo = 'aluno'): string
    {
        if ($tipo === 'professor') {
            return $this->formatarCicloEscolarRegisto($user['ciclo_escolar'] ?? null);
        }

        $ano = trim((string) ($user['ano_letivo'] ?? ''));
        if ($ano !== '') {
            if (preg_match('/^(\d{1,2})/', $ano, $m)) {
                $n = (int) $m[1];
                if ($n >= 1 && $n <= 12) {
                    return $n . 'º ano';
                }
            }

            return $ano;
        }

        return $this->formatarCicloEscolarRegisto($user['ciclo_escolar'] ?? null);
    }

    /**
     * @param mixed $ciclo valor de usuarios.ciclo_escolar
     */
    private function formatarCicloEscolarRegisto(mixed $ciclo): string
    {
        if ($ciclo === null || $ciclo === '') {
            return '';
        }

        return match ((string) $ciclo) {
            '1_ciclo' => '1.º ciclo',
            '2_ciclo' => '2.º ciclo',
            'ambos' => 'Ambos os ciclos',
            default => (string) $ciclo,
        };
    }

    /**
     * Converte ID(s) em perfis_professores.disciplinas_ensinadas para nome(s) via GET /api/v1/disciplinas/{id}.
     *
     * @param non-empty-string $disciplinasTexto ids separados por vírgula ou um único id
     */
    private function resolverDisciplinasProfessorParaExibicao(Request $request, string $disciplinasTexto): string
    {
        $t = trim($disciplinasTexto);
        if ($t === '') {
            return 'Não informado';
        }

        // Importante: aceitar disciplina id 0 como válida (Português, neste projeto).
        // Não usar array_filter() "padrão", porque remove 0.
        $idsMap = [];
        foreach (explode(',', $t) as $x) {
            $sx = trim((string) $x);
            if ($sx === '' || !is_numeric($sx)) {
                continue;
            }
            $n = (int) $sx;
            if ($n >= 0) {
                $idsMap[$n] = true;
            }
        }
        $ids = array_keys($idsMap);

        if ($ids === []) {
            return $t;
        }

        $token = $_SESSION['token'] ?? '';
        if ($token === '') {
            return $t;
        }

        $apiBase = rtrim($this->resolverApiBaseUrl($request), '/');
        $nomes = [];
        foreach ($ids as $id) {
            $nome = $this->buscarNomeDisciplinaApi($apiBase, $token, $id);
            if ($nome !== '') {
                $nomes[] = $nome;
            }
        }

        return $nomes !== [] ? implode(', ', $nomes) : $t;
    }

    private function buscarNomeDisciplinaApi(string $apiBase, string $token, int $disciplinaId): string
    {
        // Aceita id 0 como válido.
        if ($disciplinaId < 0) {
            return '';
        }

        $url = $apiBase . '/api/v1/disciplinas/' . $disciplinaId;
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $token,
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($httpCode !== 200 || $apiResponse === false) {
            return '';
        }

        $data = json_decode((string) $apiResponse, true);
        if (!is_array($data) || empty($data['success'])) {
            return '';
        }

        $payload = $data['data'] ?? null;
        if (!is_array($payload)) {
            return '';
        }

        $disc = $payload['disciplina'] ?? null;
        if (!is_array($disc)) {
            return '';
        }

        return trim((string) ($disc['nome'] ?? ''));
    }

    /**
     * Texto para o input «Disciplina» (perfil): evita cortes tipo «Mat., …» por CSS.
     * Inclui só disciplinas completas; se faltar espaço, termina com «...» sem vírgula antes.
     */
    private function resumirDisciplinasCampoPerfil(string $texto): string
    {
        $t = trim($texto);
        if ($t === '' || $t === 'Não informado') {
            return $t;
        }

        $limite = 54;
        if (mb_strlen($t) <= $limite) {
            return $t;
        }

        $partes = preg_split('/\s*,\s*/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($partes)) {
            return rtrim(mb_substr($t, 0, max(1, $limite - 1))) . '...';
        }
        $partes = array_values(array_filter(array_map('trim', $partes), static fn ($p) => $p !== ''));
        if ($partes === []) {
            return rtrim(mb_substr($t, 0, max(1, $limite - 1))) . '...';
        }

        if (count($partes) === 1) {
            $p0 = $partes[0];
            if (mb_strlen($p0) <= $limite) {
                return $p0;
            }

            return rtrim(mb_substr($p0, 0, max(1, $limite - 1))) . '...';
        }

        $blocos = [];
        foreach ($partes as $p) {
            $tentativa = $blocos === [] ? $p : implode(', ', $blocos) . ', ' . $p;
            if (mb_strlen($tentativa) > $limite) {
                break;
            }
            $blocos[] = $p;
        }

        if ($blocos === []) {
            $p0 = $partes[0];

            return mb_strlen($p0) > $limite
                ? rtrim(mb_substr($p0, 0, max(1, $limite - 1))) . '...'
                : $p0;
        }

        $base = implode(', ', $blocos);
        if (count($blocos) === count($partes)) {
            return $base;
        }

        return $base . '...';
    }
}
