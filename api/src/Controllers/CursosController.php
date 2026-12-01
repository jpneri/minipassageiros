<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class CursosController
{
    private Connection $db;

    /** Cache por pedido: evita repetir consultas ao information_schema. */
    private ?bool $cacheCursosTemColunaDisciplinaId = null;
    private ?bool $cacheCursosTemColunaAnoLetivoId = null;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * Compatibilidade com bases criadas antes de `ALTER TABLE cursos ADD disciplina_id`.
     * Usa `information_schema` e, em falha ou sem permissões, `SHOW COLUMNS` (costuma funcionar quando o primeiro falha).
     */
    private function cursosTemColunaDisciplinaId(): bool
    {
        if ($this->cacheCursosTemColunaDisciplinaId !== null) {
            return $this->cacheCursosTemColunaDisciplinaId;
        }
        $ok = false;
        try {
            $n = $this->db->fetchOne(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['cursos', 'disciplina_id']
            );
            $ok = ((int) $n) > 0;
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            try {
                $row = $this->db->fetchAssociative("SHOW COLUMNS FROM cursos LIKE 'disciplina_id'");
                $ok = $row !== false && $row !== null;
            } catch (\Throwable $e) {
                $ok = false;
            }
        }
        $this->cacheCursosTemColunaDisciplinaId = $ok;

        return $ok;
    }

    private function cursosTemColunaAnoLetivoId(): bool
    {
        if ($this->cacheCursosTemColunaAnoLetivoId !== null) {
            return $this->cacheCursosTemColunaAnoLetivoId;
        }
        $ok = false;
        try {
            $n = $this->db->fetchOne(
                'SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['cursos', 'ano_letivo_id']
            );
            $ok = ((int) $n) > 0;
        } catch (\Throwable $e) {
            $ok = false;
        }
        if (!$ok) {
            try {
                $row = $this->db->fetchAssociative("SHOW COLUMNS FROM cursos LIKE 'ano_letivo_id'");
                $ok = $row !== false && $row !== null;
            } catch (\Throwable $e) {
                $ok = false;
            }
        }
        $this->cacheCursosTemColunaAnoLetivoId = $ok;

        return $ok;
    }

    /** Converte `1a`, `2A`, `3º`, `1.º ano`… para `1º ano`, `2º ano`… */
    private function formatarAnoLetivoExibicao(string $nome): string
    {
        $s = trim($nome);
        if ($s === '') {
            return '';
        }
        if (preg_match('/^(\d+)\s*[aA]$/u', $s, $m)) {
            return $m[1] . 'º ano';
        }
        if (preg_match('/^(\d+)\s*\.?\s*º\s*ano$/iu', $s, $m)) {
            return $m[1] . 'º ano';
        }
        if (preg_match('/^(\d+)\s*º$/u', $s, $m)) {
            return $m[1] . 'º ano';
        }
        if (preg_match('/^(\d{1,2})\b/u', $s, $m)) {
            $n = (int) $m[1];
            if ($n >= 1 && $n <= 12 && !preg_match('/[a-zA-Zº°]/u', $s)) {
                return $n . 'º ano';
            }
        }

        return $s;
    }

    private function anosLetivoEquivalentes(string $nome): array
    {
        $raw = trim($nome);
        if ($raw === '') {
            return [];
        }
        $fmt = $this->formatarAnoLetivoExibicao($raw);
        $out = [mb_strtolower($raw, 'UTF-8')];
        if ($fmt !== '' && mb_strtolower($fmt, 'UTF-8') !== $out[0]) {
            $out[] = mb_strtolower($fmt, 'UTF-8');
        }

        return array_values(array_unique($out));
    }

    /**
     * Anos letivos em que o professor leciona (perfis_professores).
     *
     * @return list<array{id: int, nome: string}>
     */
    private function fetchAnosDisponiveisProfessor(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT DISTINCT al.id, al.nome
                 FROM perfis_professores pp
                 INNER JOIN anos_letivos al ON al.id = pp.ano_letivo
                 WHERE pp.usuario_id = ?
                 ORDER BY al.id ASC',
                [$userId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'nome' => trim((string) ($row['nome'] ?? '')),
            ];
        }

        return $out;
    }

    private function professorPodeUsarAnoLetivo(int $userId, int $anoLetivoId): bool
    {
        if ($anoLetivoId <= 0) {
            return false;
        }
        foreach ($this->fetchAnosDisponiveisProfessor($userId) as $ano) {
            if ((int) ($ano['id'] ?? 0) === $anoLetivoId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: ?int, 2: ?string} [rótulo em cursos.ano, ano_letivo_id, mensagem de erro]
     */
    private function resolverAnoPayload(array $body, int $userId, bool $ehRascunho): array
    {
        $anoLetivoId = 0;
        if (array_key_exists('ano_letivo_id', $body) && $body['ano_letivo_id'] !== null && $body['ano_letivo_id'] !== '') {
            $anoLetivoId = (int) $body['ano_letivo_id'];
        } elseif (isset($body['ano']) && is_numeric($body['ano']) && (int) $body['ano'] > 0 && !in_array((string) $body['ano'], ['1', '2', '3'], true)) {
            $anoLetivoId = (int) $body['ano'];
        }

        if ($anoLetivoId > 0) {
            if (!$this->professorPodeUsarAnoLetivo($userId, $anoLetivoId)) {
                return ['', null, 'Ano letivo não disponível no seu perfil.'];
            }
            $nomeRow = $this->db->fetchOne('SELECT nome FROM anos_letivos WHERE id = ? LIMIT 1', [$anoLetivoId]);
            if ($nomeRow === false || trim((string) $nomeRow) === '') {
                return ['', null, 'Ano letivo inválido.'];
            }

            return [$this->formatarAnoLetivoExibicao(trim((string) $nomeRow)), $anoLetivoId, null];
        }

        $anoTexto = isset($body['ano']) ? trim((string) $body['ano']) : '';
        if ($anoTexto === '' || $anoTexto === '—') {
            if ($ehRascunho) {
                return ['—', null, null];
            }

            return ['', null, 'Selecione o ano.'];
        }

        foreach ($this->fetchAnosDisponiveisProfessor($userId) as $ano) {
            $nome = trim((string) ($ano['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $alvo = mb_strtolower($anoTexto, 'UTF-8');
            foreach ($this->anosLetivoEquivalentes($nome) as $eq) {
                if ($eq === $alvo) {
                    return [$this->formatarAnoLetivoExibicao($nome), (int) $ano['id'], null];
                }
            }
        }

        if (in_array($anoTexto, ['1', '2', '3', 'sec'], true)) {
            if ($ehRascunho) {
                return [$anoTexto, null, null];
            }

            return ['', null, 'Selecione um ano letivo válido do seu perfil.'];
        }

        if (!$ehRascunho) {
            return ['', null, 'Selecione um ano letivo válido do seu perfil.'];
        }

        return [$anoTexto, null, null];
    }

    /**
     * GET /cursos/anos-disponiveis — Anos letivos do perfil do professor (para criar/editar percurso).
     */
    public function anosDisponiveis(Request $request, Response $response): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem consultar anos disponíveis.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $anos = $this->fetchAnosDisponiveisProfessor($userId);
            $anosFmt = array_map(function (array $ano): array {
                return [
                    'id' => (int) ($ano['id'] ?? 0),
                    'nome' => $this->formatarAnoLetivoExibicao((string) ($ano['nome'] ?? '')),
                ];
            }, $anos);

            return $this->successResponse($response, [
                'anos' => $anosFmt,
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Regra de negócio (sem promoção automática): um percurso só deixa de ser rascunho quando o cliente
     * envia explicitamente eh_rascunho=false num POST ou PUT. Enquanto eh_rascunho=true, aplicam-se defaults
     * de rascunho; para publicar exige nome (≥3 chars, ≤48), ano e pelo menos uma atividade na lista enviada.
     *
     * @param list<array<string, mixed>> $atividadesIn
     * @return non-empty-string|null Mensagem de erro HTTP ou null se válido (nome/ano/imagem podem ser normalizados)
     */
    private function normalizarPayloadModoRascunhoOuPublicacao(
        bool $ehRascunho,
        string &$nome,
        string &$ano,
        string &$imagem,
        array $atividadesIn
    ): ?string {
        if ($ehRascunho) {
            if ($nome === '') {
                $nome = 'Rascunho sem título';
            }
            if (mb_strlen($nome) > 48) {
                return 'O nome do percurso pode ter no máximo 48 caracteres.';
            }
            if ($ano === '') {
                $ano = '—';
            }
            /* Imagem de capa opcional em rascunho — não forçar logo (evita modal de edição a mostrar capa inexistente). */

            return null;
        }

        if (mb_strlen($nome) < 3) {
            return 'Indique um nome com pelo menos 3 caracteres para publicar.';
        }
        if (mb_strlen($nome) > 48) {
            return 'O nome do percurso pode ter no máximo 48 caracteres.';
        }
        if ($ano === '') {
            return 'Indique o ano letivo.';
        }
        if ($imagem === '') {
            $imagem = '/assets/img/logo.svg';
        }
        if ($atividadesIn === []) {
            return 'Selecione pelo menos uma atividade para publicar.';
        }

        return null;
    }

    /** Disciplina classificatória do percurso (opcional); deve existir em `disciplinas`. */
    private function normalizarDisciplinaCursoOpcional(?int $disciplinaId): ?int
    {
        if ($disciplinaId === null || $disciplinaId <= 0) {
            return null;
        }
        $exists = $this->db->fetchOne('SELECT id FROM disciplinas WHERE id = ?', [$disciplinaId]);

        return $exists !== false ? $disciplinaId : null;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: bool, 1: ?int} [campo enviado no JSON, valor normalizado]
     */
    private function parseDisciplinaCursoBody(array $body): array
    {
        if (!array_key_exists('disciplina_id', $body)) {
            return [false, null];
        }
        $raw = $body['disciplina_id'];
        if ($raw === null || $raw === '') {
            return [true, null];
        }

        return [true, $this->normalizarDisciplinaCursoOpcional((int) $raw)];
    }

    /**
     * Carrega os campos editáveis de um percurso para suportar a regra
     * "vazio/ausente no PUT = manter atual" usada em `atualizar()`.
     *
     * Devolve apenas colunas existentes na BD (compat com schemas legados que
     * ainda não tenham `disciplina_id` / `ano_letivo_id` em `cursos`).
     *
     * @return array{
     *   nome:string, ano:string, tema:?string, imagem:string,
     *   disciplina_id:?int, ano_letivo_id:?int, eh_rascunho:int
     * }|null
     */
    private function carregarEstadoAtualCurso(int $cursoId): ?array
    {
        $cols = ['nome', 'ano', 'tema', 'imagem', 'COALESCE(eh_rascunho, 0) AS eh_rascunho'];
        if ($this->cursosTemColunaDisciplinaId()) {
            $cols[] = 'disciplina_id';
        }
        if ($this->cursosTemColunaAnoLetivoId()) {
            $cols[] = 'ano_letivo_id';
        }
        $row = $this->db->fetchAssociative(
            'SELECT ' . implode(', ', $cols) . ' FROM cursos WHERE id = ?',
            [$cursoId]
        );
        if ($row === false) {
            return null;
        }
        return [
            'nome' => (string) ($row['nome'] ?? ''),
            'ano' => (string) ($row['ano'] ?? ''),
            'tema' => isset($row['tema']) && $row['tema'] !== null ? (string) $row['tema'] : null,
            'imagem' => (string) ($row['imagem'] ?? ''),
            'disciplina_id' => array_key_exists('disciplina_id', $row) && $row['disciplina_id'] !== null && $row['disciplina_id'] !== ''
                ? (int) $row['disciplina_id']
                : null,
            'ano_letivo_id' => array_key_exists('ano_letivo_id', $row) && $row['ano_letivo_id'] !== null && $row['ano_letivo_id'] !== ''
                ? (int) $row['ano_letivo_id']
                : null,
            'eh_rascunho' => (int) ($row['eh_rascunho'] ?? 0),
        ];
    }

    /**
     * Variante de `resolverAnoPayload` para edição: se o body não trouxer `ano` nem
     * `ano_letivo_id` (ou se vierem vazios), devolve o ano/ano_letivo_id atuais do
     * percurso em vez de exigir um valor novo. Quando o body trouxer algo, mantém a
     * validação canónica (tem de pertencer ao perfil do professor).
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $atual saída de `carregarEstadoAtualCurso`
     * @return array{0: string, 1: ?int, 2: ?string} [rótulo, ano_letivo_id, mensagem de erro]
     */
    private function resolverAnoEdicao(array $body, int $userId, bool $ehRascunho, array $atual): array
    {
        $temAnoLetivoId = array_key_exists('ano_letivo_id', $body)
            && $body['ano_letivo_id'] !== null
            && $body['ano_letivo_id'] !== '';
        $temAno = array_key_exists('ano', $body) && trim((string) $body['ano']) !== '';

        if (!$temAno && !$temAnoLetivoId) {
            // Nada enviado → mantém os valores atuais sem revalidar.
            return [
                (string) ($atual['ano'] ?? ''),
                isset($atual['ano_letivo_id']) ? (int) $atual['ano_letivo_id'] : null,
                null,
            ];
        }

        return $this->resolverAnoPayload($body, $userId, $ehRascunho);
    }

    /**
     * Variante de `normalizarPayloadModoRascunhoOuPublicacao` para edição.
     *
     * Diferenças face à versão canónica (usada na criação):
     *  - `nome` vazio NÃO devolve erro (já foi merged com o atual em `atualizar()`).
     *  - `ano` vazio NÃO devolve erro (já merged).
     *  - `imagem` vazia NÃO é substituída pelo logo (já merged ou intencional).
     *  - `atividadesIn === []` em publicado: continua a devolver erro APENAS se o cliente
     *    tiver enviado a chave `atividades` deliberadamente (parâmetro `$atividadesPresente`).
     *
     * Mantém o tecto de 48 chars no nome em ambos os modos (limite da UI).
     *
     * @param list<array<string, mixed>> $atividadesIn
     */
    private function normalizarEdicaoPayload(
        bool $ehRascunho,
        string &$nome,
        string &$ano,
        string &$imagem,
        array $atividadesIn,
        bool $atividadesPresente
    ): ?string {
        if (mb_strlen($nome) > 48) {
            return 'O nome do percurso pode ter no máximo 48 caracteres.';
        }
        if ($ehRascunho) {
            return null;
        }
        // Publicado:
        if ($atividadesPresente && $atividadesIn === []) {
            return 'Um percurso publicado precisa de pelo menos uma atividade.';
        }
        return null;
    }

    /**
     * GET /cursos - Lista todos os cursos com suas atividades
     * Retorna estrutura similar ao json/cursos.json
     * Requer autenticação (token JWT)
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id'); // Sempre disponível (rota protegida)

            $discCol = $this->cursosTemColunaDisciplinaId()
                ? 'c.disciplina_id AS curso_disciplina_id'
                : 'NULL AS curso_disciplina_id';
            $anoLetivoCol = $this->cursosTemColunaAnoLetivoId()
                ? 'c.ano_letivo_id AS curso_ano_letivo_id'
                : 'NULL AS curso_ano_letivo_id';
            $sql = 'SELECT c.id AS curso_id, c.nome AS nome_curso, c.ano, c.tema, c.professor, c.imagem,
                        ' . $discCol . ', ' . $anoLetivoCol . ',
                        COALESCE(c.eh_rascunho, 0) AS eh_rascunho,
                        ca.id AS atividade_vinculo_id, ca.atividade_id, ca.disciplina_id, ca.status, ca.ordem,
                        COALESCE(a.eh_rascunho, 0) AS atividade_eh_rascunho,
                        al.nome AS atividade_ano_letivo_nome
                 FROM cursos c 
                 LEFT JOIN cursos_atividades ca ON c.id = ca.curso_id
                 LEFT JOIN atividades a ON a.id = ca.atividade_id AND a.disciplina_id = ca.disciplina_id
                 LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id ';
            if ($this->usuarioEhAluno($request)) {
                $sql .= 'WHERE COALESCE(c.eh_rascunho, 0) = 0 ';
            }
            $sql .= 'ORDER BY c.id, ca.ordem';

            $dados = $this->db->fetchAllAssociative($sql);

            // Agrupar dados por curso
            $cursos = [];
            $cursoAtual = null;
            $cursoIdAtual = null;
            $isAlunoCursos = $this->usuarioEhAluno($request);

            foreach ($dados as $linha) {
                $cursoId = (int) $linha['curso_id'];

                // Se é um novo curso, criar nova entrada
                if ($cursoId !== $cursoIdAtual) {
                    // Salvar curso anterior se existir
                    if ($cursoAtual !== null) {
                        // Verificar se está nos favoritos
                        $naMinhaLista = false;
                        if ($userId) {
                            $favorito = $this->db->fetchAssociative(
                                'SELECT id FROM usuarios_cursos_favoritos 
                                 WHERE usuario_id = ? AND curso_id = ?',
                                [$userId, $cursoIdAtual]
                            );
                            $naMinhaLista = $favorito !== false;
                        }
                        $cursoAtual['naMinhaLista'] = $naMinhaLista;
                        $cursoAtual['atividades'] = $this->deduplicarAtividadesDoMesmoId($cursoAtual['atividades']);
                        $cursos[] = $cursoAtual;
                    }

                    // Criar novo curso
                    $cidMeta = $linha['curso_disciplina_id'] ?? null;
                    $anoLetivoMeta = $linha['curso_ano_letivo_id'] ?? null;
                    $cursoAtual = [
                        'id' => $cursoId,
                        'nome' => $linha['nome_curso'],
                        'ano' => $linha['ano'],
                        'ano_letivo_id' => $anoLetivoMeta !== null && $anoLetivoMeta !== '' ? (int) $anoLetivoMeta : null,
                        'tema' => $linha['tema'],
                        'professor' => $linha['professor'],
                        'imagem' => $linha['imagem'] ?? null,
                        'disciplina_id' => $cidMeta !== null && $cidMeta !== '' ? (int) $cidMeta : null,
                        'eh_rascunho' => (int) ($linha['eh_rascunho'] ?? 0),
                        'atividades' => []
                    ];
                    $cursoIdAtual = $cursoId;
                }

                // Adicionar atividade ao curso atual (sem linha quando o curso ainda não tem atividades)
                if (!empty($linha['atividade_id'])) {
                    $atividadeEhRascunho = (int) ($linha['atividade_eh_rascunho'] ?? 0) === 1;
                    // Fase A.2 do plano "Rascunho real end-to-end": para o aluno,
                    // descartamos atividades em rascunho aqui (a entrada em `cursos_atividades`
                    // continua na BD mas o aluno nao a ve). Para o professor, mantemos com a
                    // flag exposta para o frontend desenhar o chip "Rascunho".
                    if ($isAlunoCursos && $atividadeEhRascunho) {
                        continue;
                    }
                    $anoNomeAt = $linha['atividade_ano_letivo_nome'] ?? null;
                    $cursoAtual['atividades'][] = [
                        'id' => (int) $linha['atividade_id'],
                        'disciplina_id' => (int) $linha['disciplina_id'],
                        'status' => $linha['status'],
                        'ordem' => (int) $linha['ordem'],
                        'atividade_vinculo_id' => (int) $linha['atividade_vinculo_id'],
                        'ano_letivo_nome' => ($anoNomeAt !== null && $anoNomeAt !== '') ? (string) $anoNomeAt : null,
                        'eh_rascunho' => $atividadeEhRascunho ? 1 : 0,
                    ];
                }
            }

            // Adicionar último curso
            if ($cursoAtual !== null) {
                $naMinhaLista = false;
                if ($userId) {
                    $favorito = $this->db->fetchAssociative(
                        'SELECT id FROM usuarios_cursos_favoritos 
                         WHERE usuario_id = ? AND curso_id = ?',
                        [$userId, $cursoIdAtual]
                    );
                    $naMinhaLista = $favorito !== false;
                }
                $cursoAtual['naMinhaLista'] = $naMinhaLista;
                $cursoAtual['atividades'] = $this->deduplicarAtividadesDoMesmoId($cursoAtual['atividades']);
                $cursos[] = $cursoAtual;
            }

            /* Item 6 Fase 1: enriquecer cada atividade de cada curso com `disciplinas` (array
               completo, multi-disciplina). Fazemos uma única query agregando os IDs de todas
               as atividades de todos os cursos (evita N+1). */
            $todosIds = [];
            foreach ($cursos as $c) {
                foreach (($c['atividades'] ?? []) as $a) {
                    $aid = (int) ($a['id'] ?? 0);
                    if ($aid > 0) {
                        $todosIds[$aid] = true;
                    }
                }
            }
            if (!empty($todosIds)) {
                $discMapGlobal = \MiniPassageiros\Api\Helpers\DisciplinasHelper::obterDisciplinasPorAtividades(
                    $this->db,
                    array_keys($todosIds)
                );
                foreach ($cursos as &$cursoRef) {
                    if (empty($cursoRef['atividades'])) {
                        continue;
                    }
                    foreach ($cursoRef['atividades'] as &$ativRef) {
                        $aid = (int) ($ativRef['id'] ?? 0);
                        $ativRef['disciplinas'] = $discMapGlobal[$aid] ?? [];
                    }
                    unset($ativRef);
                }
                unset($cursoRef);
            }

            return $this->successResponse($response, [
                'cursos' => $cursos
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /cursos/:id - Obtém um curso específico com atividades completas
     * (titulo, descricao, tema, ano, professor, disciplina, o_que_vais_aprender, naMinhaLista, ultima_nota)
     * Requer autenticação (token JWT)
     */
    public function obter(Request $request, Response $response, array $args): Response
    {
        try {
            $cursoId = (int) $args['id'];
            $userId = $request->getAttribute('user_id');

            $metaSql = $this->cursosTemColunaDisciplinaId()
                ? ($this->cursosTemColunaAnoLetivoId()
                    ? 'SELECT id, nome, ano, ano_letivo_id, tema, professor, imagem, disciplina_id, COALESCE(eh_rascunho, 0) AS eh_rascunho FROM cursos WHERE id = ?'
                    : 'SELECT id, nome, ano, tema, professor, imagem, disciplina_id, COALESCE(eh_rascunho, 0) AS eh_rascunho FROM cursos WHERE id = ?')
                : ($this->cursosTemColunaAnoLetivoId()
                    ? 'SELECT id, nome, ano, ano_letivo_id, tema, professor, imagem, COALESCE(eh_rascunho, 0) AS eh_rascunho FROM cursos WHERE id = ?'
                    : 'SELECT id, nome, ano, tema, professor, imagem, COALESCE(eh_rascunho, 0) AS eh_rascunho FROM cursos WHERE id = ?');
            $meta = $this->db->fetchAssociative($metaSql, [$cursoId]);
            if ($meta === false) {
                return $this->errorResponse($response, 'Curso não encontrado', 404);
            }

            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType === 'aluno' && (int) ($meta['eh_rascunho'] ?? 0) === 1) {
                return $this->errorResponse($response, 'Curso não encontrado', 404);
            }

            $discSelObter = $this->cursosTemColunaDisciplinaId()
                ? 'c.disciplina_id AS curso_disciplina_id'
                : 'NULL AS curso_disciplina_id';
            // Selecionamos `a.modo_aprender, a.modo_praticar` para calcular dinamicamente
            // `concluida` por atividade (ver bloco no final do método, após o loop).
            // A tabela `atividades` pode não ter essas colunas em bases legadas — por isso
            // tentamos a query nova primeiro e caímos no fallback sem essas colunas se falhar.
            $sqlObterDados = 'SELECT c.id AS curso_id, c.nome AS nome_curso, c.ano, c.tema, c.professor, c.imagem,
                        ' . $discSelObter . ',
                        COALESCE(c.eh_rascunho, 0) AS eh_rascunho,
                        ca.id AS atividade_vinculo_id, ca.atividade_id, ca.disciplina_id, ca.status, ca.ordem,
                        a.titulo, a.descricao, a.subtitulo, a.tema AS atividade_tema, a.miniatura_atividade, a.imagem_conteudo,
                        a.professor_id, a.ano_letivo_id,
                        a.modo_aprender, a.modo_praticar,
                        COALESCE(a.eh_rascunho, 0) AS atividade_eh_rascunho,
                        d.nome AS disciplina_nome, d.slug AS disciplina_slug, d.cor AS disciplina_cor,
                        al.nome AS ano_nome,
                        u.nome_completo AS professor_nome
                 FROM cursos c
                 LEFT JOIN cursos_atividades ca ON c.id = ca.curso_id
                 LEFT JOIN atividades a ON a.id = ca.atividade_id AND a.disciplina_id = ca.disciplina_id
                 LEFT JOIN disciplinas d ON d.id = ca.disciplina_id
                 LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id
                 LEFT JOIN usuarios u ON u.id = a.professor_id
                 WHERE c.id = ?
                 ORDER BY ca.ordem';
            try {
                $dados = $this->db->fetchAllAssociative($sqlObterDados, [$cursoId]);
            } catch (\Throwable $e) {
                $msg = strtolower($e->getMessage());
                if (strpos($msg, 'modo_aprender') !== false || strpos($msg, 'modo_praticar') !== false) {
                    $sqlSemModos = (string) preg_replace(
                        '/\s*a\.modo_aprender,\s*a\.modo_praticar,\s*/',
                        ' ',
                        $sqlObterDados
                    );
                    $dados = $this->db->fetchAllAssociative($sqlSemModos, [$cursoId]);
                } else {
                    throw $e;
                }
            }

            if ($dados === []) {
                return $this->errorResponse($response, 'Curso não encontrado', 404);
            }

            $primeiraLinha = $dados[0];
            $cidCurso = $primeiraLinha['curso_disciplina_id'] ?? null;
            $curso = [
                'id' => (int) $primeiraLinha['curso_id'],
                'nome' => $primeiraLinha['nome_curso'],
                'ano' => $primeiraLinha['ano'],
                'ano_letivo_id' => isset($meta['ano_letivo_id']) && $meta['ano_letivo_id'] !== null && $meta['ano_letivo_id'] !== ''
                    ? (int) $meta['ano_letivo_id']
                    : null,
                'tema' => $primeiraLinha['tema'],
                'professor' => $primeiraLinha['professor'],
                'imagem' => $primeiraLinha['imagem'] ?? null,
                'disciplina_id' => $cidCurso !== null && $cidCurso !== '' ? (int) $cidCurso : null,
                'eh_rascunho' => (int) ($primeiraLinha['eh_rascunho'] ?? 0),
                'atividades' => []
            ];

            // Fase A.3 do plano "Rascunho real end-to-end": para o aluno, descartamos
            // ja aqui as atividades em rascunho — assim nao entram em nenhuma das queries
            // posteriores (favoritos, notas, aprendizado, progresso). O professor continua
            // a ver tudo, com a flag `eh_rascunho` exposta no payload para o frontend
            // desenhar o chip "Rascunho — oculto para os alunos".
            $isAlunoCurso = $this->usuarioEhAluno($request);

            $pares = [];
            foreach ($dados as $linha) {
                if (empty($linha['atividade_id'])) {
                    continue;
                }
                if ($isAlunoCurso && (int) ($linha['atividade_eh_rascunho'] ?? 0) === 1) {
                    continue;
                }
                $pares[] = [(int) $linha['atividade_id'], (int) $linha['disciplina_id']];
            }

            // Fallback: se atividades não tiver linha com disciplina_id, buscar só por id
            $atividadeIds = array_unique(array_column($pares, 0));
            $atividadesFallback = [];
            if (!empty($atividadeIds)) {
                $placeholders = implode(',', array_fill(0, count($atividadeIds), '?'));
                $rows = $this->db->fetchAllAssociative(
                    'SELECT a.id, a.disciplina_id, a.titulo, a.descricao, a.subtitulo, a.tema, a.miniatura_atividade, a.imagem_conteudo, a.professor_id, a.ano_letivo_id,
                            COALESCE(a.eh_rascunho, 0) AS eh_rascunho,
                            al.nome AS ano_nome, u.nome_completo AS professor_nome,
                            d.nome AS disciplina_nome, d.slug AS disciplina_slug, d.cor AS disciplina_cor
                     FROM atividades a
                     LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                     LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id
                     LEFT JOIN usuarios u ON u.id = a.professor_id
                     WHERE a.id IN (' . $placeholders . ')',
                    $atividadeIds
                );
                foreach ($rows as $r) {
                    $atividadesFallback[(int) $r['id']] = $r;
                }
            }

            // Itens "o que vais aprender" por (atividade_id, disciplina_id)
            $aprendizadoMap = [];
            if (!empty($pares)) {
                $conditions = [];
                $params = [];
                foreach ($pares as $p) {
                    $conditions[] = '(atividade_id = ? AND disciplina_id = ?)';
                    $params[] = $p[0];
                    $params[] = $p[1];
                }
                $aprendizadoRows = $this->db->fetchAllAssociative(
                    'SELECT atividade_id, disciplina_id, item, ordem FROM atividades_aprendizado
                     WHERE ' . implode(' OR ', $conditions) . ' ORDER BY atividade_id, disciplina_id, ordem',
                    $params
                );
                foreach ($aprendizadoRows as $row) {
                    $key = (int) $row['atividade_id'] . '_' . (int) $row['disciplina_id'];
                    if (!isset($aprendizadoMap[$key])) {
                        $aprendizadoMap[$key] = [];
                    }
                    $aprendizadoMap[$key][] = $row['item'];
                }
            }

            // Favoritos por atividade (naMinhaLista)
            $favoritosSet = [];
            if ($userId && !empty($pares)) {
                $conditions = [];
                $params = [$userId];
                foreach ($pares as $p) {
                    $conditions[] = '(atividade_id = ? AND disciplina_id = ?)';
                    $params[] = $p[0];
                    $params[] = $p[1];
                }
                $favRows = $this->db->fetchAllAssociative(
                    'SELECT atividade_id, disciplina_id FROM usuarios_atividades_favoritas WHERE usuario_id = ? AND (' . implode(' OR ', $conditions) . ')',
                    $params
                );
                foreach ($favRows as $row) {
                    $favoritosSet[(int) $row['atividade_id'] . '_' . (int) $row['disciplina_id']] = true;
                }
            }

            // Última nota por (atividade_id, disciplina_id)
            $notasMap = [];
            if ($userId && !empty($pares)) {
                $conditions = [];
                $params = [$userId];
                foreach ($pares as $p) {
                    $conditions[] = '(atividade_id = ? AND disciplina_id = ?)';
                    $params[] = $p[0];
                    $params[] = $p[1];
                }
                $notasRows = $this->db->fetchAllAssociative(
                    'SELECT atividade_id, disciplina_id, nota, total_questoes, data_envio
                     FROM usuarios_atividades_respostas
                     WHERE usuario_id = ? AND (' . implode(' OR ', $conditions) . ')
                     ORDER BY data_envio DESC',
                    $params
                );
                foreach ($notasRows as $row) {
                    $key = (int) $row['atividade_id'] . '_' . (int) $row['disciplina_id'];
                    if (!isset($notasMap[$key])) {
                        $notasMap[$key] = [
                            'nota' => \MiniPassageiros\Api\Helpers\NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($row['nota']),
                            'total' => 100,
                        ];
                    }
                }
            }

            $naMinhaListaCurso = false;
            if ($userId) {
                $favorito = $this->db->fetchAssociative(
                    'SELECT id FROM usuarios_cursos_favoritos WHERE usuario_id = ? AND curso_id = ?',
                    [$userId, $cursoId]
                );
                $naMinhaListaCurso = $favorito !== false;
            }
            $curso['naMinhaLista'] = $naMinhaListaCurso;

            foreach ($dados as $linha) {
                if (empty($linha['atividade_id'])) {
                    continue;
                }
                // Mesmo filtro de Fase A.3 que aplicamos ao $pares: aluno nao ve atividades rascunho.
                if ($isAlunoCurso && (int) ($linha['atividade_eh_rascunho'] ?? 0) === 1) {
                    continue;
                }
                $atividadeId = (int) $linha['atividade_id'];
                $disciplinaIdPivot = (int) $linha['disciplina_id'];
                $keyPivot = $atividadeId . '_' . $disciplinaIdPivot;

                $titulo = $linha['titulo'] ?? null;
                $descricao = $linha['descricao'] ?? null;
                $tema = $linha['atividade_tema'] ?? $linha['tema'] ?? null;
                $anoNome = $linha['ano_nome'] ?? null;
                $professorNome = $linha['professor_nome'] ?? null;
                $disciplinaNome = $linha['disciplina_nome'] ?? null;
                $disciplinaSlug = $linha['disciplina_slug'] ?? null;
                $disciplinaCor = $linha['disciplina_cor'] ?? null;
                $imagem = $linha['miniatura_atividade'] ?? $linha['imagem_conteudo'] ?? null;

                $joinTituloMissing = $titulo === null;
                if ($joinTituloMissing && isset($atividadesFallback[$atividadeId])) {
                    $fb = $atividadesFallback[$atividadeId];
                    $titulo = $fb['titulo'] ?? null;
                    $descricao = $descricao ?? $fb['descricao'] ?? null;
                    $tema = $tema ?? $fb['tema'] ?? null;
                    $anoNome = $anoNome ?? $fb['ano_nome'] ?? null;
                    $professorNome = $professorNome ?? $fb['professor_nome'] ?? null;
                    $imagem = $imagem ?? $fb['miniatura_atividade'] ?? $fb['imagem_conteudo'] ?? null;
                    $fbDiscId = (int) ($fb['disciplina_id'] ?? 0);
                    if ($fbDiscId > 0) {
                        $disciplinaNome = $fb['disciplina_nome'] ?? $disciplinaNome;
                        $disciplinaSlug = $fb['disciplina_slug'] ?? $disciplinaSlug;
                        $disciplinaCor = $fb['disciplina_cor'] ?? $disciplinaCor;
                    }
                }

                $disciplinaIdEfetivo = $disciplinaIdPivot;
                if ($joinTituloMissing && isset($atividadesFallback[$atividadeId])) {
                    $fbDisc = (int) ($atividadesFallback[$atividadeId]['disciplina_id'] ?? 0);
                    if ($fbDisc > 0) {
                        $disciplinaIdEfetivo = $fbDisc;
                    }
                }
                $keyCanonica = $atividadeId . '_' . $disciplinaIdEfetivo;

                $oQueAprender = $this->mergeListasAprendizado(
                    $aprendizadoMap[$keyCanonica] ?? [],
                    $aprendizadoMap[$keyPivot] ?? []
                );
                $naMinhaLista = isset($favoritosSet[$keyCanonica]) || isset($favoritosSet[$keyPivot]);
                $notaInfo = $notasMap[$keyCanonica] ?? $notasMap[$keyPivot] ?? null;

                $anoDisplay = $anoNome;
                if ($anoNome && preg_match('/^(\d+)a$/i', trim($anoNome), $m)) {
                    $anoDisplay = $m[1] . 'º ano';
                } elseif ($anoNome && preg_match('/^(\d+)/', trim($anoNome), $m)) {
                    $anoDisplay = $m[1] . 'º ano';
                }

                // Resolve `eh_rascunho` da atividade: o JOIN principal (`a.eh_rascunho`)
                // pode ter falhado se a coluna nao existir na BD legada — usa o fallback
                // se necessario. Aluno nunca chega aqui em rascunho (filtrado acima),
                // entao este campo so e relevante para o professor.
                $atividadeEhRascunho = (int) ($linha['atividade_eh_rascunho']
                    ?? ($atividadesFallback[$atividadeId]['eh_rascunho'] ?? 0)) === 1;

                $curso['atividades'][] = [
                    'id' => $atividadeId,
                    'disciplina_id' => $disciplinaIdEfetivo,
                    'disciplinaId' => $disciplinaIdEfetivo,
                    'status' => $linha['status'] ?? 'incompleto',
                    'ordem' => (int) $linha['ordem'],
                    'atividade_vinculo_id' => (int) $linha['atividade_vinculo_id'],
                    'titulo' => $titulo,
                    'descricao' => $descricao,
                    'tema' => $tema,
                    'ano' => $anoDisplay,
                    'professor' => $professorNome,
                    'disciplina' => $disciplinaNome,
                    'disciplinaSlug' => $disciplinaSlug ?? 'default',
                    'disciplina_cor' => $disciplinaCor,
                    'imagem_url' => $imagem,
                    'o_que_vais_aprender' => $oQueAprender,
                    'naMinhaLista' => $naMinhaLista,
                    'ultima_nota' => $notaInfo['nota'] ?? null,
                    'ultimo_total' => $notaInfo['total'] ?? null,
                    // Modos disponíveis (default 1 quando a coluna é null/ausente):
                    // necessários para calcular conclusão por aluno.
                    'modo_aprender' => (int) ($linha['modo_aprender'] ?? 1) === 1 ? 1 : 0,
                    'modo_praticar' => (int) ($linha['modo_praticar'] ?? 1) === 1 ? 1 : 0,
                    'eh_rascunho' => $atividadeEhRascunho ? 1 : 0,
                ];
            }

            $curso['atividades'] = $this->deduplicarAtividadesDoMesmoId($curso['atividades']);

            /* Item 6 Fase 1: enriquecer cada atividade com `disciplinas` (array completo,
               ordenado alfabeticamente, lendo da tabela N:N atividades_disciplinas com
               fallback para a coluna legacy). Em lote para evitar N+1. O campo singular
               `disciplina` (nome) continua presente por compat. */
            if (!empty($curso['atividades'])) {
                $ativIds = array_map(static fn($a) => (int) $a['id'], $curso['atividades']);
                $discMap = \MiniPassageiros\Api\Helpers\DisciplinasHelper::obterDisciplinasPorAtividades($this->db, $ativIds);
                foreach ($curso['atividades'] as &$ativEnrich) {
                    $aid = (int) $ativEnrich['id'];
                    $ativEnrich['disciplinas'] = $discMap[$aid] ?? [];
                }
                unset($ativEnrich);
            }

            // Cálculo dinâmico de "concluida" por atividade para o utilizador autenticado.
            // Fontes:
            //   - usuarios_atividades_progresso (aprender_concluido_em / praticar_concluido_em)
            //   - visualizacoes_atividades (utilizado quando a atividade não tem nenhum modo)
            // O campo legado `cursos_atividades.status` deixa de ser fonte de verdade para
            // progresso do aluno; mantemos a string `'completo'` no payload apenas para
            // retrocompatibilidade do frontend (templates antigos comparam por string).
            if ($userId && !empty($pares)) {
                $conditions = [];
                $paramsProg = [$userId];
                foreach ($pares as $p) {
                    $conditions[] = '(atividade_id = ? AND disciplina_id = ?)';
                    $paramsProg[] = $p[0];
                    $paramsProg[] = $p[1];
                }

                $progMap = [];
                try {
                    $progRows = $this->db->fetchAllAssociative(
                        'SELECT atividade_id, disciplina_id, aprender_concluido_em, praticar_concluido_em
                         FROM usuarios_atividades_progresso
                         WHERE usuario_id = ? AND (' . implode(' OR ', $conditions) . ')',
                        $paramsProg
                    );
                    foreach ($progRows as $r) {
                        $progMap[(int) $r['atividade_id'] . '_' . (int) $r['disciplina_id']] = $r;
                    }
                } catch (\Throwable $e) {
                    // Em ambientes em que a tabela ainda não foi migrada, todos ficam sem progresso registado.
                }

                $visSet = [];
                $idsUnicos = array_values(array_unique(array_column($pares, 0)));
                if (!empty($idsUnicos)) {
                    try {
                        $placeholdersVis = implode(',', array_fill(0, count($idsUnicos), '?'));
                        $visRows = $this->db->fetchAllAssociative(
                            'SELECT atividade_id FROM visualizacoes_atividades
                             WHERE usuario_id = ? AND atividade_id IN (' . $placeholdersVis . ')',
                            array_merge([$userId], $idsUnicos)
                        );
                        foreach ($visRows as $r) {
                            $visSet[(int) $r['atividade_id']] = true;
                        }
                    } catch (\Throwable $e) {
                        // se a tabela não existir, segue sem visualizações
                    }
                }

                foreach ($curso['atividades'] as &$ativ) {
                    $modoApr = (int) ($ativ['modo_aprender'] ?? 1);
                    $modoPra = (int) ($ativ['modo_praticar'] ?? 1);
                    $key = (int) $ativ['id'] . '_' . (int) $ativ['disciplina_id'];
                    $aprDone = !empty($progMap[$key]['aprender_concluido_em']);
                    $praDone = !empty($progMap[$key]['praticar_concluido_em']);
                    $visto = !empty($visSet[(int) $ativ['id']]);

                    if (!$modoApr && !$modoPra) {
                        $concluida = $visto;
                    } elseif ($modoApr && !$modoPra) {
                        $concluida = $aprDone;
                    } elseif (!$modoApr && $modoPra) {
                        $concluida = $praDone;
                    } else {
                        $concluida = $praDone;
                    }

                    $ativ['concluida'] = (bool) $concluida;
                    if ($concluida) {
                        $ativ['status'] = 'completo';
                    } elseif (!isset($ativ['status']) || $ativ['status'] === null) {
                        $ativ['status'] = 'incompleto';
                    }
                }
                unset($ativ);
            } else {
                // Sem sessão (ou sem atividades): garante a presença do campo para o frontend
                // poder iterar uniformemente sem `?? false`.
                foreach ($curso['atividades'] as &$ativ) {
                    $ativ['concluida'] = false;
                }
                unset($ativ);
            }

            return $this->successResponse($response, [
                'curso' => $curso
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /cursos/percursos/taxa-conclusao-por-disciplina
     *
     * Calcula, por disciplina, duas taxas de conclusão sobre a lista de atividade_ids enviada:
     *  - Geral: % de alunos da plataforma que iniciaram e concluíram pelo menos uma vez as atividades
     *           da disciplina, segundo a mesma regra canónica de conclusão usada em CursosController::obter
     *           (depende de atividades.modo_aprender / atividades.modo_praticar com fallback para
     *           visualizacoes_atividades quando ambos os modos estão desligados).
     *  - Meus alunos: a mesma agregação restrita aos alunos vinculados ao professor autenticado
     *           via professor_aluno (status='connected').
     *
     * Body JSON: { "atividade_ids": [1, 2, 3, ...] }
     *
     * Tolerante a ambientes sem as colunas a.modo_aprender / a.modo_praticar / uap.aprender_concluido_em /
     * uap.praticar_concluido_em (devolve por_disciplina vazio sem rebentar a página).
     */
    public function taxaConclusaoPorDisciplina(Request $request, Response $response): Response
    {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $raw = (string) $request->getBody();
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                return $this->errorResponse($response, 'JSON inválido.', 400);
            }

            $idsInput = $payload['atividade_ids'] ?? [];
            if (!is_array($idsInput)) {
                return $this->errorResponse($response, 'Campo "atividade_ids" deve ser um array.', 400);
            }

            $atividadeIds = [];
            foreach ($idsInput as $v) {
                $n = (int) $v;
                if ($n > 0) {
                    $atividadeIds[$n] = true;
                }
            }
            $atividadeIds = array_keys($atividadeIds);

            $resultado = $this->calcularTaxaConclusaoParaAtividades($atividadeIds, $userId);

            return $this->successResponse($response, [
                'por_disciplina' => $resultado['por_disciplina'],
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /cursos/{cursoId}/taxa-conclusao — Taxa de conclusão agregada de UM percurso específico
     * (Geral plataforma vs Meus alunos), para exibição no aside da página de detalhe do curso.
     *
     * Reutiliza o mesmo helper canónico de `taxaConclusaoPorDisciplina`, apenas restringindo
     * o universo às atividades vinculadas ao curso via cursos_atividades, e devolvendo um agregado
     * achatado (sem agrupamento por disciplina) por ser visualmente representado em um único card dual.
     *
     * Tolerante a ambientes legados (mesma degradação silenciosa): devolve geral/meus com totais=0.
     */
    public function taxaConclusaoDoCurso(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $cursoId = (int) ($args['cursoId'] ?? 0);
            if ($cursoId <= 0) {
                return $this->errorResponse($response, 'cursoId inválido.', 400);
            }

            // Resolve a lista de atividades do curso a partir de cursos_atividades.
            // Esta é a única diferença em relação a `taxaConclusaoPorDisciplina`: o universo já é fixo,
            // não vem do frontend.
            // Fase A.4 do plano "Rascunho real end-to-end" (decisao Q2-A): atividades em
            // rascunho ficam de fora do denominador. Isto garante que um percurso com 10
            // atividades, 1 em rascunho, nao aparece encalhado a 90% — o universo do
            // aluno reduz-se a 9 e 100% e atingivel. Vale para `geral` e `meus alunos`:
            // ninguem pode ter completado uma atividade que esta oculta para todos.
            try {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT ca.atividade_id
                     FROM cursos_atividades ca
                     INNER JOIN atividades a ON a.id = ca.atividade_id
                     WHERE ca.curso_id = ? AND COALESCE(a.eh_rascunho, 0) = 0',
                    [$cursoId]
                );
            } catch (\Throwable $e) {
                // Fallback: BD legada sem coluna `eh_rascunho` — cai no comportamento antigo.
                try {
                    $rows = $this->db->fetchAllAssociative(
                        'SELECT atividade_id FROM cursos_atividades WHERE curso_id = ?',
                        [$cursoId]
                    );
                } catch (\Throwable $e2) {
                    $rows = [];
                }
            }

            $atividadeIds = [];
            foreach ($rows as $r) {
                $aid = (int) ($r['atividade_id'] ?? 0);
                if ($aid > 0) {
                    $atividadeIds[$aid] = true;
                }
            }
            $atividadeIds = array_keys($atividadeIds);

            $resultado = $this->calcularTaxaConclusaoParaAtividades($atividadeIds, $userId);

            return $this->successResponse($response, [
                'geral' => $resultado['agregado']['geral'],
                'meus'  => $resultado['agregado']['meus'],
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Núcleo canónico da métrica de conclusão.
     *
     * Recebe um conjunto de atividades e o id do professor logado, devolve:
     *  - por_disciplina: lista agrupada por disciplina (usado pela página de listagem de percursos),
     *  - agregado: somatório plano (usado pela página de detalhe do curso).
     *
     * Regra de conclusão (idêntica em ambas as agregações):
     *  - modo_praticar=1            → conta se praticar_concluido_em IS NOT NULL
     *  - modo_aprender=1 & modo_praticar=0 → conta se aprender_concluido_em IS NOT NULL
     *  - modo_aprender=0 & modo_praticar=0 → conta sempre (atividade sem modos = "ver" basta)
     *
     * Universo (denominador): UNION de progressos registados + visualizações sem progresso registado,
     * para captar tanto alunos que abriram modo aprender/praticar como os que só viram a atividade.
     *
     * Tolerante a ambientes legados sem as colunas necessárias: devolve totais=0 sem rebentar.
     *
     * @param list<int> $atividadeIds
     * @return array{
     *     por_disciplina: list<array{
     *         disciplina_id: int, disciplina: string, disciplina_slug: string,
     *         geral: array{total:int, concluidas:int, pct:?int},
     *         meus:  array{total:int, concluidas:int, pct:?int}
     *     }>,
     *     agregado: array{
     *         geral: array{total:int, concluidas:int, pct:?int},
     *         meus:  array{total:int, concluidas:int, pct:?int}
     *     }
     * }
     */
    private function calcularTaxaConclusaoParaAtividades(array $atividadeIds, int $professorId): array
    {
        $vazio = [
            'por_disciplina' => [],
            'agregado' => [
                'geral' => ['total' => 0, 'concluidas' => 0, 'pct' => null],
                'meus'  => ['total' => 0, 'concluidas' => 0, 'pct' => null],
            ],
        ];

        if ($atividadeIds === []) {
            return $vazio;
        }

        // Pré-cálculo: ids dos alunos vinculados ao professor (status='connected').
        // Reutilizado nos dois ramos do UNION para identificar "meus alunos" linha a linha.
        try {
            $meusAlunosRows = $this->db->fetchAllAssociative(
                "SELECT id_aluno FROM professor_aluno WHERE id_professor = ? AND status = 'connected'",
                [$professorId]
            );
        } catch (\Throwable $e) {
            $meusAlunosRows = [];
        }
        $meusAlunosIds = [];
        foreach ($meusAlunosRows as $row) {
            $aid = (int) ($row['id_aluno'] ?? 0);
            if ($aid > 0) {
                $meusAlunosIds[$aid] = true;
            }
        }
        $meusAlunosIds = array_keys($meusAlunosIds);

        $placeholdersIds = implode(',', array_fill(0, count($atividadeIds), '?'));

        // "is_meu" é resolvido inline no SELECT via lista pré-carregada (`IN (?,?,...)`) para evitar
        // subconsulta correlacionada repetida no UNION. Quando o professor não tem alunos vinculados,
        // colapsa para a constante literal `0` — total_meus e concluidas_meus ficam sempre 0.
        if ($meusAlunosIds !== []) {
            $placeholdersMeus = implode(',', array_fill(0, count($meusAlunosIds), '?'));
            $exprIsMeu = "IF(t.usuario_id IN ($placeholdersMeus), 1, 0)";
        } else {
            $exprIsMeu = "0";
        }

        // Numerador canónico: aplica modos da atividade para decidir se a linha é "concluída".
        $exprConcluida = <<<SQL
            CASE
                WHEN a.modo_praticar = 1 AND t.praticar_concluido_em IS NOT NULL THEN 1
                WHEN a.modo_aprender = 1 AND a.modo_praticar = 0 AND t.aprender_concluido_em IS NOT NULL THEN 1
                WHEN a.modo_aprender = 0 AND a.modo_praticar = 0 THEN 1
                ELSE 0
            END
            SQL;

        $sql = <<<SQL
            SELECT d.id   AS disciplina_id,
                   d.nome AS disciplina,
                   d.slug AS disciplina_slug,
                   COUNT(*) AS total_geral,
                   SUM($exprConcluida) AS concluidas_geral,
                   SUM($exprIsMeu) AS total_meus,
                   SUM(IF($exprIsMeu = 1 AND ($exprConcluida) = 1, 1, 0)) AS concluidas_meus
            FROM (
                SELECT uap.usuario_id, uap.atividade_id,
                       uap.aprender_concluido_em, uap.praticar_concluido_em
                FROM usuarios_atividades_progresso uap
                WHERE uap.atividade_id IN ($placeholdersIds)
                UNION
                SELECT va.usuario_id, va.atividade_id,
                       NULL AS aprender_concluido_em, NULL AS praticar_concluido_em
                FROM visualizacoes_atividades va
                WHERE va.atividade_id IN ($placeholdersIds)
                  AND NOT EXISTS (
                      SELECT 1 FROM usuarios_atividades_progresso u2
                      WHERE u2.usuario_id = va.usuario_id AND u2.atividade_id = va.atividade_id
                  )
            ) t
            INNER JOIN atividades  a ON a.id = t.atividade_id
            INNER JOIN disciplinas d ON d.id = a.disciplina_id
            GROUP BY d.id, d.nome, d.slug
            HAVING COUNT(*) > 0
            ORDER BY d.nome ASC
            SQL;

        // Ordem dos parâmetros: cada ocorrência de placeholders aparece nesta sequência:
        //   1) `IF(t.usuario_id IN (?...))` no SELECT total_meus  → $meusAlunosIds
        //   2) `IF(t.usuario_id IN (?...))` no SELECT concluidas_meus → $meusAlunosIds
        //   3) `uap.atividade_id IN (?...)` no primeiro ramo do UNION  → $atividadeIds
        //   4) `va.atividade_id IN (?...)`  no segundo ramo do UNION   → $atividadeIds
        $params = [];
        if ($meusAlunosIds !== []) {
            $params = array_merge($params, $meusAlunosIds, $meusAlunosIds);
        }
        $params = array_merge($params, $atividadeIds, $atividadeIds);

        try {
            $rows = $this->db->fetchAllAssociative($sql, $params);
        } catch (\Throwable $e) {
            // Ambiente legado sem alguma coluna (modo_aprender/modo_praticar/aprender_concluido_em/praticar_concluido_em):
            // degrada silenciosamente — frontend esconde os cards de disciplina e mantém o aside utilizável.
            return $vazio;
        }

        $porDisciplina = [];
        $aggTotalGeral = 0;
        $aggConcGeral  = 0;
        $aggTotalMeus  = 0;
        $aggConcMeus   = 0;

        foreach ($rows as $r) {
            $totalGeral = (int) ($r['total_geral'] ?? 0);
            $concGeral  = (int) ($r['concluidas_geral'] ?? 0);
            $totalMeus  = (int) ($r['total_meus'] ?? 0);
            $concMeus   = (int) ($r['concluidas_meus'] ?? 0);

            $porDisciplina[] = [
                'disciplina_id' => (int) ($r['disciplina_id'] ?? 0),
                'disciplina' => (string) ($r['disciplina'] ?? ''),
                'disciplina_slug' => (string) ($r['disciplina_slug'] ?? ''),
                'geral' => [
                    'total' => $totalGeral,
                    'concluidas' => $concGeral,
                    'pct' => $totalGeral > 0 ? (int) round(($concGeral / $totalGeral) * 100) : null,
                ],
                'meus' => [
                    'total' => $totalMeus,
                    'concluidas' => $concMeus,
                    'pct' => $totalMeus > 0 ? (int) round(($concMeus / $totalMeus) * 100) : null,
                ],
            ];

            $aggTotalGeral += $totalGeral;
            $aggConcGeral  += $concGeral;
            $aggTotalMeus  += $totalMeus;
            $aggConcMeus   += $concMeus;
        }

        return [
            'por_disciplina' => $porDisciplina,
            'agregado' => [
                'geral' => [
                    'total' => $aggTotalGeral,
                    'concluidas' => $aggConcGeral,
                    'pct' => $aggTotalGeral > 0 ? (int) round(($aggConcGeral / $aggTotalGeral) * 100) : null,
                ],
                'meus' => [
                    'total' => $aggTotalMeus,
                    'concluidas' => $aggConcMeus,
                    'pct' => $aggTotalMeus > 0 ? (int) round(($aggConcMeus / $aggTotalMeus) * 100) : null,
                ],
            ],
        ];
    }

    /**
     * POST /cursos — Professor cria percurso (rascunho ou publicado). Rascunhos não disparam notificações (não há insert extra aqui).
     * Body JSON: nome, ano, tema?, imagem?, disciplina_id?, eh_rascunho (bool), atividades: [{ atividade_id, disciplina_id, ordem? }]
     *
     * Transição rascunho→publicado: apenas com eh_rascunho=false explícito e validação (ver normalizarPayloadModoRascunhoOuPublicacao).
     */
    public function criar(Request $request, Response $response): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem criar percursos.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $body = json_decode((string) $request->getBody(), true);
            if (!is_array($body)) {
                return $this->errorResponse($response, 'JSON inválido.', 400);
            }

            $ehRascunho = !empty($body['eh_rascunho']);
            $nome = isset($body['nome']) ? trim((string) $body['nome']) : '';
            $tema = isset($body['tema']) ? trim((string) $body['tema']) : '';
            $imagem = isset($body['imagem']) ? trim((string) $body['imagem']) : '';

            [$ano, $anoLetivoId, $erroAno] = $this->resolverAnoPayload($body, $userId, $ehRascunho);
            if ($erroAno !== null) {
                return $this->errorResponse($response, $erroAno, 400);
            }

            /** @var list<array<string, mixed>> $atividadesIn */
            $atividadesIn = [];
            if (!empty($body['atividades']) && is_array($body['atividades'])) {
                $atividadesIn = $body['atividades'];
            }

            [$disciplinaCursoSet, $disciplinaCursoVal] = $this->parseDisciplinaCursoBody($body);

            $professorNome = $this->db->fetchOne(
                'SELECT nome_completo FROM usuarios WHERE id = ? LIMIT 1',
                [$userId]
            );
            $professorNome = $professorNome !== false ? (string) $professorNome : 'Professor';

            $erroModo = $this->normalizarPayloadModoRascunhoOuPublicacao($ehRascunho, $nome, $ano, $imagem, $atividadesIn);
            if ($erroModo !== null) {
                return $this->errorResponse($response, $erroModo, 400);
            }

            $temaDb = $tema !== '' ? $tema : null;
            $anoFinal = $ano !== '' ? $ano : '—';
            $imagemFinal = $ehRascunho
                ? $imagem
                : ($imagem !== '' ? $imagem : '/assets/img/logo.svg');

            if ($this->encontrarCursoDuplicado(
                $professorNome,
                $nome,
                $anoFinal,
                $temaDb,
                $imagemFinal,
                $ehRascunho,
                $atividadesIn,
                null
            ) !== null) {
                return $this->errorResponse(
                    $response,
                    'Já existe um percurso idêntico (nome, ano, tema, imagem e atividades). Altere pelo menos um destes elementos.',
                    409
                );
            }

            $this->db->beginTransaction();
            try {
                $insertCurso = [
                    'nome' => $nome,
                    'ano' => $anoFinal,
                    'tema' => $temaDb,
                    'professor' => $professorNome,
                    'imagem' => $imagemFinal,
                    'eh_rascunho' => $ehRascunho ? 1 : 0,
                ];
                if ($disciplinaCursoSet) {
                    $insertCurso['disciplina_id'] = $disciplinaCursoVal;
                }
                if ($this->cursosTemColunaAnoLetivoId()) {
                    $insertCurso['ano_letivo_id'] = $anoLetivoId !== null && $anoLetivoId > 0 ? $anoLetivoId : null;
                }
                $this->db->insert('cursos', $insertCurso);
                $cursoId = (int) $this->db->lastInsertId();

                foreach ($atividadesIn as $idx => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $aid = isset($row['atividade_id']) ? (int) $row['atividade_id'] : 0;
                    $did = isset($row['disciplina_id']) ? (int) $row['disciplina_id'] : 0;
                    if ($aid <= 0 || $did <= 0) {
                        continue;
                    }
                    $ordem = isset($row['ordem']) ? (int) $row['ordem'] : $idx;
                    $this->db->insert('cursos_atividades', [
                        'curso_id' => $cursoId,
                        'atividade_id' => $aid,
                        'disciplina_id' => $did,
                        'status' => 'incompleto',
                        'ordem' => $ordem,
                    ]);
                }

                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return $this->successResponse($response, [
                'curso_id' => $cursoId,
                'eh_rascunho' => $ehRascunho ? 1 : 0,
                'message' => $ehRascunho ? 'Rascunho guardado.' : 'Percurso publicado.',
            ], 201);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * PUT /cursos/:id — Professor atualiza percurso existente (metadados + lista de atividades).
     * Body JSON: igual a POST /cursos (nome, ano, tema?, imagem?, disciplina_id?, eh_rascunho, atividades: [...])
     *
     * Transição rascunho→publicado: apenas com eh_rascunho=false explícito e validação (ver normalizarPayloadModoRascunhoOuPublicacao).
     */
    public function atualizar(Request $request, Response $response, array $args): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem editar percursos.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $cursoId = (int) ($args['id'] ?? 0);
            if ($cursoId <= 0) {
                return $this->errorResponse($response, 'Identificador de curso inválido.', 400);
            }

            $exists = $this->db->fetchOne('SELECT id FROM cursos WHERE id = ?', [$cursoId]);
            if ($exists === false) {
                return $this->errorResponse($response, 'Curso não encontrado.', 404);
            }

            if (!$this->professorPodeEditarCurso($cursoId, $userId)) {
                return $this->errorResponse($response, 'Sem permissão para editar este percurso.', 403);
            }

            $body = json_decode((string) $request->getBody(), true);
            if (!is_array($body)) {
                return $this->errorResponse($response, 'JSON inválido.', 400);
            }

            // Regra "vazio = manter": carrega o estado atual do percurso para fazer merge antes
            // de validar. Cada campo que vier vazio ou ausente no PUT mantém o valor da BD.
            $atual = $this->carregarEstadoAtualCurso($cursoId);
            if ($atual === null) {
                return $this->errorResponse($response, 'Curso não encontrado.', 404);
            }

            $ehRascunho = array_key_exists('eh_rascunho', $body)
                ? !empty($body['eh_rascunho'])
                : (((int) ($atual['eh_rascunho'] ?? 0)) === 1);

            // Nome / tema / imagem — vazio significa "manter".
            $nomeBody = isset($body['nome']) ? trim((string) $body['nome']) : '';
            $nome = $nomeBody !== '' ? $nomeBody : (string) $atual['nome'];

            $temaPresente = array_key_exists('tema', $body);
            $temaBody = $temaPresente ? trim((string) $body['tema']) : '';
            // Distinção: se a chave não veio → mantém atual. Se veio vazia → também mantém (UX
            // consistente com nome/ano: para realmente apagar tema, o frontend ainda pode mandar
            // explicitamente `tema: null` no futuro; por agora vazio = manter).
            $tema = $temaBody !== ''
                ? $temaBody
                : ($atual['tema'] !== null ? (string) $atual['tema'] : '');

            $imagemBody = isset($body['imagem']) ? trim((string) $body['imagem']) : '';
            $imagem = $imagemBody !== '' ? $imagemBody : (string) $atual['imagem'];

            // Ano: usa variante tolerante (mantém atual se body não trouxer nada).
            [$ano, $anoLetivoId, $erroAno] = $this->resolverAnoEdicao($body, $userId, $ehRascunho, $atual);
            if ($erroAno !== null) {
                return $this->errorResponse($response, $erroAno, 400);
            }

            // Atividades: distingue 3 casos via array_key_exists.
            //   - ausente do JSON → não toca em cursos_atividades (preserva ordem, status, etc.)
            //   - presente com itens → regrava (igual ao atual)
            //   - presente com [] → publicado: erro 400; rascunho: aceite (apaga pivot)
            $atividadesPresente = array_key_exists('atividades', $body) && is_array($body['atividades']);
            /** @var list<array<string, mixed>> $atividadesIn */
            $atividadesIn = $atividadesPresente ? $body['atividades'] : [];

            // Disciplina (do percurso) — chave ausente ou valor vazio/null mantém atual.
            // (Coerente com a regra "vazio = manter"; para realmente desassociar a disciplina
            // o frontend teria de enviar um valor não-vazio inválido — não acontece hoje.)
            [$disciplinaCursoSet, $disciplinaCursoVal] = $this->parseDisciplinaCursoBody($body);
            if (!$disciplinaCursoSet || $disciplinaCursoVal === null) {
                $disciplinaCursoSet = true;
                $disciplinaCursoVal = $atual['disciplina_id'];
            }

            $professorNome = $this->db->fetchOne(
                'SELECT nome_completo FROM usuarios WHERE id = ? LIMIT 1',
                [$userId]
            );
            $professorNome = $professorNome !== false ? (string) $professorNome : 'Professor';

            $erroModo = $this->normalizarEdicaoPayload($ehRascunho, $nome, $ano, $imagem, $atividadesIn, $atividadesPresente);
            if ($erroModo !== null) {
                return $this->errorResponse($response, $erroModo, 400);
            }

            if ($atividadesPresente && !$this->atividadesSelecionadasPertencemAoProfessor($atividadesIn, $userId)) {
                return $this->errorResponse($response, 'Uma ou mais atividades não pertencem ao seu utilizador.', 403);
            }

            $temaDb = $tema !== '' ? $tema : null;
            $anoFinal = $ano !== '' ? $ano : '—';
            $imagemFinal = $imagem !== '' ? $imagem : (string) $atual['imagem'];
            if ($imagemFinal === '') {
                $imagemFinal = '/assets/img/logo.svg';
            }

            // Anti-duplicado deve correr com os valores PÓS-merge (senão um PUT que só altere a
            // imagem nunca dispararia o check porque o "nome" no payload viria vazio).
            // Quando atividades não foi enviada, comparamos com a pivot atual da BD.
            $atividadesParaFingerprint = $atividadesPresente
                ? $atividadesIn
                : $this->fetchAtividadesAtuaisComoPayload($cursoId);

            if ($this->encontrarCursoDuplicado(
                $professorNome,
                $nome,
                $anoFinal,
                $temaDb,
                $imagemFinal,
                $ehRascunho,
                $atividadesParaFingerprint,
                $cursoId
            ) !== null) {
                return $this->errorResponse(
                    $response,
                    'Já existe um percurso idêntico (nome, ano, tema, imagem e atividades). Altere pelo menos um destes elementos.',
                    409
                );
            }

            $statusPorPar = $this->mapStatusAtividadesCurso($cursoId);

            $this->db->beginTransaction();
            try {
                $updateCurso = [
                    'nome' => $nome,
                    'ano' => $anoFinal,
                    'tema' => $temaDb,
                    'professor' => $professorNome,
                    'imagem' => $imagemFinal,
                    'eh_rascunho' => $ehRascunho ? 1 : 0,
                ];
                if ($disciplinaCursoSet) {
                    $updateCurso['disciplina_id'] = $disciplinaCursoVal;
                }
                if ($this->cursosTemColunaAnoLetivoId()) {
                    $updateCurso['ano_letivo_id'] = $anoLetivoId !== null && $anoLetivoId > 0 ? $anoLetivoId : null;
                }
                $this->db->update('cursos', $updateCurso, ['id' => $cursoId]);

                // Só toca em cursos_atividades quando o cliente enviou explicitamente a chave
                // `atividades` no PUT. Caso contrário, ordem/status atuais ficam intactos.
                if ($atividadesPresente) {
                    $this->db->delete('cursos_atividades', ['curso_id' => $cursoId]);

                    foreach ($atividadesIn as $idx => $row) {
                        if (!is_array($row)) {
                            continue;
                        }
                        $aid = isset($row['atividade_id']) ? (int) $row['atividade_id'] : 0;
                        $did = isset($row['disciplina_id']) ? (int) $row['disciplina_id'] : 0;
                        if ($aid <= 0 || $did <= 0) {
                            continue;
                        }
                        $ordem = isset($row['ordem']) ? (int) $row['ordem'] : $idx;
                        $parKey = $aid . ':' . $did;
                        $statusIns = $statusPorPar[$parKey] ?? 'incompleto';

                        $this->db->insert('cursos_atividades', [
                            'curso_id' => $cursoId,
                            'atividade_id' => $aid,
                            'disciplina_id' => $did,
                            'status' => $statusIns,
                            'ordem' => $ordem,
                        ]);
                    }
                }

                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return $this->successResponse($response, [
                'curso_id' => $cursoId,
                'eh_rascunho' => $ehRascunho ? 1 : 0,
                'message' => $ehRascunho ? 'Rascunho guardado.' : 'Percurso publicado.',
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Reconstrói o array `atividades` a partir de `cursos_atividades` no formato esperado
     * por `encontrarCursoDuplicado`. Usado quando o PUT não envia atividades — para o
     * fingerprint de duplicação refletir o estado real do percurso.
     *
     * @return list<array{atividade_id:int, disciplina_id:int, ordem:int}>
     */
    private function fetchAtividadesAtuaisComoPayload(int $cursoId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT atividade_id, disciplina_id, ordem FROM cursos_atividades WHERE curso_id = ? ORDER BY ordem',
            [$cursoId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'atividade_id' => (int) ($r['atividade_id'] ?? 0),
                'disciplina_id' => (int) ($r['disciplina_id'] ?? 0),
                'ordem' => (int) ($r['ordem'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * PATCH /cursos/:id/atividades/ordem — Reordena APENAS a ordem das atividades de um percurso,
     * sem regravar metadados, sem mexer em `cursos_atividades.status`, sem disparar validações
     * pesadas do PUT (anos letivos, capa, duplicados, etc.). Endpoint dedicado para drag-and-drop.
     *
     * Body JSON: { "ordem": [vinculoId1, vinculoId2, ...] }
     *   Cada elemento é um `cursos_atividades.id` (não confundir com `atividades.id`).
     *   O conjunto enviado deve ser IGUAL ao conjunto existente no curso (mesma cardinalidade,
     *   mesmos ids) — apenas a posição muda. Adições/remoções devem usar PUT /cursos/:id.
     *
     * Resposta: { message, ordem: [int, ...] } onde `ordem` ecoa a sequência aplicada.
     */
    public function reordenarAtividades(Request $request, Response $response, array $args): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem reordenar atividades.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $cursoId = (int) ($args['id'] ?? 0);
            if ($cursoId <= 0) {
                return $this->errorResponse($response, 'Identificador de curso inválido.', 400);
            }

            $exists = $this->db->fetchOne('SELECT id FROM cursos WHERE id = ?', [$cursoId]);
            if ($exists === false) {
                return $this->errorResponse($response, 'Curso não encontrado.', 404);
            }

            if (!$this->professorPodeEditarCurso($cursoId, $userId)) {
                return $this->errorResponse($response, 'Sem permissão para editar este percurso.', 403);
            }

            $body = json_decode((string) $request->getBody(), true);
            if (!is_array($body)) {
                return $this->errorResponse($response, 'JSON inválido.', 400);
            }

            $ordemIn = $body['ordem'] ?? null;
            if (!is_array($ordemIn) || $ordemIn === []) {
                return $this->errorResponse($response, 'Campo "ordem" deve ser um array não vazio.', 400);
            }

            $idsRecebidos = [];
            foreach ($ordemIn as $v) {
                $n = (int) $v;
                if ($n <= 0) {
                    return $this->errorResponse($response, 'Lista contém identificadores inválidos.', 400);
                }
                $idsRecebidos[] = $n;
            }

            if (count(array_unique($idsRecebidos)) !== count($idsRecebidos)) {
                return $this->errorResponse($response, 'Lista contém identificadores duplicados.', 400);
            }

            $rowsExist = $this->db->fetchAllAssociative(
                'SELECT id FROM cursos_atividades WHERE curso_id = ?',
                [$cursoId]
            );
            $idsExistentes = [];
            foreach ($rowsExist as $r) {
                $idsExistentes[] = (int) ($r['id'] ?? 0);
            }

            $setRecebido = $idsRecebidos;
            $setExistente = $idsExistentes;
            sort($setRecebido);
            sort($setExistente);
            if ($setRecebido !== $setExistente) {
                return $this->errorResponse(
                    $response,
                    'Lista de atividades não corresponde ao percurso. Use PUT para adicionar/remover atividades.',
                    400
                );
            }

            $this->db->beginTransaction();
            try {
                foreach ($idsRecebidos as $idx => $vinculoId) {
                    $this->db->update(
                        'cursos_atividades',
                        ['ordem' => $idx],
                        ['id' => $vinculoId, 'curso_id' => $cursoId]
                    );
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return $this->successResponse($response, [
                'message' => 'Ordem atualizada.',
                'ordem' => $idsRecebidos,
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /cursos/:id — Professor elimina o percurso e respetivos vínculos.
     */
    public function eliminar(Request $request, Response $response, array $args): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem eliminar percursos.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }

            $cursoId = (int) ($args['id'] ?? 0);
            if ($cursoId <= 0) {
                return $this->errorResponse($response, 'Identificador de curso inválido.', 400);
            }

            $exists = $this->db->fetchOne('SELECT id FROM cursos WHERE id = ?', [$cursoId]);
            if ($exists === false) {
                return $this->errorResponse($response, 'Curso não encontrado.', 404);
            }

            if (!$this->professorPodeEditarCurso($cursoId, $userId)) {
                return $this->errorResponse($response, 'Sem permissão para eliminar este percurso.', 403);
            }

            $this->db->beginTransaction();
            try {
                $this->db->delete('usuarios_cursos_favoritos', ['curso_id' => $cursoId]);
                $this->db->delete('visualizacoes_cursos', ['curso_id' => $cursoId]);
                $this->db->delete('cursos_atividades', ['curso_id' => $cursoId]);
                $this->db->delete('cursos', ['id' => $cursoId]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return $this->successResponse($response, [
                'message' => 'Percurso eliminado.',
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Lista canónica de pares (disciplina_id:atividade_id) do payload, para detetar percursos duplicados.
     *
     * @param list<array<string, mixed>> $atividadesIn
     */
    private function fingerprintAtividadesPayload(array $atividadesIn): string
    {
        $pairs = [];
        foreach ($atividadesIn as $row) {
            if (!is_array($row)) {
                continue;
            }
            $aid = isset($row['atividade_id']) ? (int) $row['atividade_id'] : 0;
            $did = isset($row['disciplina_id']) ? (int) $row['disciplina_id'] : 0;
            if ($aid <= 0 || $did <= 0) {
                continue;
            }
            $pairs[] = sprintf('%d:%d', $did, $aid);
        }
        sort($pairs, SORT_STRING);

        return implode('|', $pairs);
    }

    private function fingerprintCursoAtividadesDb(int $cursoId): string
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT disciplina_id, atividade_id FROM cursos_atividades WHERE curso_id = ?',
            [$cursoId]
        );
        $pairs = [];
        foreach ($rows as $r) {
            $pairs[] = sprintf(
                '%d:%d',
                (int) ($r['disciplina_id'] ?? 0),
                (int) ($r['atividade_id'] ?? 0)
            );
        }
        sort($pairs, SORT_STRING);

        return implode('|', $pairs);
    }

    private function temasCursoEquivalentes(?string $temaDb, mixed $temaRow): bool
    {
        $a = $temaDb === null || $temaDb === '' ? null : trim($temaDb);
        $b = $temaRow === null || $temaRow === '' ? null : trim((string) $temaRow);

        return $a === $b;
    }

    /**
     * Percursos do mesmo professor com mesmo nome (sem distinguir maiúsculas), ano, tema, imagem, modo rascunho
     * e mesmos pares de atividades são considerados duplicados.
     *
     * @param list<array<string, mixed>> $atividadesIn
     * @param positive-int|null $excluirCursoId Ignorar este id (edição do próprio registo).
     */
    private function encontrarCursoDuplicado(
        string $professorNome,
        string $nome,
        string $anoFinal,
        ?string $temaDb,
        string $imagemFinal,
        bool $ehRascunho,
        array $atividadesIn,
        ?int $excluirCursoId
    ): ?int {
        $nomeNorm = mb_strtolower(trim($nome), 'UTF-8');
        $fpNew = $this->fingerprintAtividadesPayload($atividadesIn);

        $sql = 'SELECT id, nome, tema FROM cursos WHERE professor = ?
                AND ano = ? AND imagem = ? AND COALESCE(eh_rascunho, 0) = ?';
        $params = [
            $professorNome,
            $anoFinal,
            $imagemFinal,
            $ehRascunho ? 1 : 0,
        ];
        if ($excluirCursoId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excluirCursoId;
        }

        $candidatos = $this->db->fetchAllAssociative($sql, $params);

        foreach ($candidatos as $row) {
            $nomeRow = mb_strtolower(trim((string) ($row['nome'] ?? '')), 'UTF-8');
            if ($nomeRow !== $nomeNorm) {
                continue;
            }
            if (!$this->temasCursoEquivalentes($temaDb, $row['tema'] ?? null)) {
                continue;
            }
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            if ($this->fingerprintCursoAtividadesDb($cid) === $fpNew) {
                return $cid;
            }
        }

        return null;
    }

    /**
     * Curso sem linhas em cursos_atividades: só o professor cujo nome coincide com c.professor (como na criação).
     * Com atividades: todas as atividades ligadas devem ter professor_id = utilizador (ou não há FK incorrecta).
     *
     * @param positive-int $cursoId
     */
    private function professorPodeEditarCurso(int $cursoId, int $userId): bool
    {
        $nomeUtilizador = $this->db->fetchOne(
            'SELECT nome_completo FROM usuarios WHERE id = ? LIMIT 1',
            [$userId]
        );
        $nomeUtilizador = $nomeUtilizador !== false ? trim((string) $nomeUtilizador) : '';

        $meta = $this->db->fetchAssociative(
            'SELECT professor FROM cursos WHERE id = ?',
            [$cursoId]
        );
        if ($meta === false) {
            return false;
        }

        $nLinks = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM cursos_atividades WHERE curso_id = ?',
            [$cursoId]
        );

        if ($nLinks === 0) {
            return $nomeUtilizador !== ''
                && strcasecmp(trim((string) ($meta['professor'] ?? '')), $nomeUtilizador) === 0;
        }

        $estrangeiros = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM cursos_atividades ca
             INNER JOIN atividades a ON a.id = ca.atividade_id AND a.disciplina_id = ca.disciplina_id
             WHERE ca.curso_id = ?
               AND a.professor_id IS NOT NULL
               AND a.professor_id <> ?',
            [$cursoId, $userId]
        );

        return $estrangeiros === 0;
    }

    /**
     * @param list<array<string, mixed>> $atividadesIn
     */
    private function atividadesSelecionadasPertencemAoProfessor(array $atividadesIn, int $userId): bool
    {
        foreach ($atividadesIn as $row) {
            if (!is_array($row)) {
                continue;
            }
            $aid = isset($row['atividade_id']) ? (int) $row['atividade_id'] : 0;
            $did = isset($row['disciplina_id']) ? (int) $row['disciplina_id'] : 0;
            if ($aid <= 0 || $did <= 0) {
                continue;
            }
            $pid = $this->db->fetchOne(
                'SELECT professor_id FROM atividades WHERE id = ? AND disciplina_id = ? LIMIT 1',
                [$aid, $did]
            );
            if ($pid === false) {
                return false;
            }
            if ($pid !== null && (int) $pid !== $userId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Preserva status (completo / incompleto / bloqueado) ao regravar cursos_atividades.
     *
     * @return array<string, string> mapa "atividade_id:disciplina_id" => status
     */
    private function mapStatusAtividadesCurso(int $cursoId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT atividade_id, disciplina_id, status FROM cursos_atividades WHERE curso_id = ?',
            [$cursoId]
        );
        $map = [];
        foreach ($rows as $r) {
            $aid = (int) ($r['atividade_id'] ?? 0);
            $did = (int) ($r['disciplina_id'] ?? 0);
            if ($aid <= 0 || $did <= 0) {
                continue;
            }
            $map[$aid . ':' . $did] = (string) ($r['status'] ?? 'incompleto');
        }

        return $map;
    }

    private function usuarioEhAluno(Request $request): bool
    {
        return strtolower((string) ($request->getAttribute('user_type') ?? '')) === 'aluno';
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string>
     */
    private function mergeListasAprendizado(array $a, array $b): array
    {
        if ($a === [] && $b === []) {
            return [];
        }

        return array_values(array_unique(array_merge($a, $b), SORT_REGULAR));
    }

    /**
     * Quando cursos_atividades repete o mesmo atividade_id, funde numa única linha
     * (evita lista com o mesmo título e várias "matérias" na página do curso).
     *
     * @param list<array<string, mixed>> $atividades
     * @return list<array<string, mixed>>
     */
    private function deduplicarAtividadesDoMesmoId(array $atividades): array
    {
        if ($atividades === []) {
            return [];
        }

        usort($atividades, static fn (array $x, array $y): int => ((int) ($x['ordem'] ?? 0)) <=> ((int) ($y['ordem'] ?? 0)));

        $porId = [];
        foreach ($atividades as $at) {
            $id = (int) ($at['id'] ?? 0);
            if (!isset($porId[$id])) {
                $porId[$id] = $at;
                continue;
            }
            $porId[$id] = $this->fundirDuplicataAtividadeCurso($porId[$id], $at);
        }

        $out = array_values($porId);
        usort($out, static fn (array $x, array $y): int => ((int) ($x['ordem'] ?? 0)) <=> ((int) ($y['ordem'] ?? 0)));

        return $out;
    }

    /**
     * @param array<string, mixed> $first
     * @param array<string, mixed> $next
     * @return array<string, mixed>
     */
    private function fundirDuplicataAtividadeCurso(array $first, array $next): array
    {
        $oQue = $this->mergeListasAprendizado($first['o_que_vais_aprender'] ?? [], $next['o_que_vais_aprender'] ?? []);

        $n1 = isset($first['ultima_nota']) ? ['nota' => (float) $first['ultima_nota'], 'total' => (int) ($first['ultimo_total'] ?? 0)] : null;
        $n2 = isset($next['ultima_nota']) ? ['nota' => (float) $next['ultima_nota'], 'total' => (int) ($next['ultimo_total'] ?? 0)] : null;
        $melhor = $this->escolherMelhorNotaResumo($n1, $n2);

        return [
            ...$first,
            'ordem' => min((int) ($first['ordem'] ?? 0), (int) ($next['ordem'] ?? 0)),
            'status' => $this->mergeStatusAtividadeCurso((string) ($first['status'] ?? 'incompleto'), (string) ($next['status'] ?? 'incompleto')),
            'naMinhaLista' => !empty($first['naMinhaLista']) || !empty($next['naMinhaLista']),
            'o_que_vais_aprender' => $oQue,
            'ultima_nota' => $melhor['nota'] ?? null,
            'ultimo_total' => isset($melhor['nota']) ? ($melhor['total'] ?? null) : null,
        ];
    }

    private function mergeStatusAtividadeCurso(string $s1, string $s2): string
    {
        if ($s1 === 'completo' || $s2 === 'completo') {
            return 'completo';
        }
        if ($s1 === 'incompleto' || $s2 === 'incompleto') {
            return 'incompleto';
        }

        return 'bloqueado';
    }

    /**
     * @param array{nota: float, total: int}|null $a
     * @param array{nota: float, total: int}|null $b
     * @return array{nota: float, total: int}|array{}
     */
    private function escolherMelhorNotaResumo(?array $a, ?array $b): array
    {
        if ($a === null) {
            return $b ?? [];
        }
        if ($b === null) {
            return $a;
        }
        if ($a['nota'] > $b['nota']) {
            return $a;
        }
        if ($b['nota'] > $a['nota']) {
            return $b;
        }
        if ($a['total'] >= $b['total']) {
            return $a;
        }

        return $b;
    }

    /**
     * POST /cursos/:id/capa — Professor envia ficheiro de capa; devolve URL relativa para o campo `imagem` no PUT.
     */
    public function uploadCapa(Request $request, Response $response, array $args): Response
    {
        try {
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userType !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem enviar imagens de capa.', 403);
            }
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Sessão inválida.', 401);
            }
            $cursoId = (int) ($args['id'] ?? 0);
            if ($cursoId <= 0) {
                return $this->errorResponse($response, 'Identificador de curso inválido.', 400);
            }
            if (!$this->professorPodeEditarCurso($cursoId, $userId)) {
                return $this->errorResponse($response, 'Sem permissão para editar este percurso.', 403);
            }

            $uploadedFiles = $request->getUploadedFiles();
            $capa = $uploadedFiles['capa'] ?? null;
            if (is_array($capa)) {
                $capa = $capa[0] ?? null;
            }
            if ($capa === null) {
                return $this->errorResponse($response, 'Ficheiro em falta. Utilize o campo de formulário \"capa\".', 400);
            }
            if ($capa->getError() !== UPLOAD_ERR_OK) {
                return $this->errorResponse($response, 'Falha no upload (código ' . (string) $capa->getError() . ').', 400);
            }

            $clientName = (string) ($capa->getClientFilename() ?? '');
            $ext = strtolower((string) pathinfo($clientName, PATHINFO_EXTENSION));
            $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
            if ($ext === '' || !in_array($ext, $allowed, true)) {
                return $this->errorResponse($response, 'Formato não permitido. Utilize JPG, PNG, GIF, WEBP ou SVG.', 400);
            }

            $apiRoot = dirname(__DIR__, 2);
            $uploadDir = $apiRoot . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'cursos_capas';
            if (!is_dir($uploadDir)) {
                if (!@mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
                    return $this->errorResponse($response, 'Não foi possível criar o diretório de uploads.', 500);
                }
            }

            $nomeFinal = 'curso_' . $cursoId . '_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $destino = $uploadDir . DIRECTORY_SEPARATOR . $nomeFinal;
            $capa->moveTo($destino);
            $urlRelativa = '/uploads/cursos_capas/' . $nomeFinal;

            return $this->successResponse($response, [
                'imagem' => $urlRelativa,
                'url' => $urlRelativa,
            ]);
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Cria uma resposta de sucesso
     */
    private function successResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data
        ]));
        
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * Cria uma resposta de erro
     */
    private function errorResponse(Response $response, string $message, int $statusCode = 500): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => [
                'message' => $message,
                'code' => $statusCode
            ]
        ]));
        
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }
}
