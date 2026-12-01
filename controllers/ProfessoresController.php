<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\ProgressaoAnoHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class ProfessoresController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function index(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));

        if ($tipoUsuario === 'professor') {
            return $response->withHeader('Location', '/dash/meus-alunos')->withStatus(302);
        }

        // Buscar professores da API externa usando CURL e SESSION
        $professoresApi = $this->buscarProfessoresDaAPI();
        
        // Disciplinas devem vir da API (lista completa de matérias)
        $disciplinasMap = $this->montarDisciplinasMap($this->buscarDisciplinasDaAPI());
        
        $professoresConectados = [];
        $professoresPendentes = [];
        $professoresAdd = [];
        
        $disciplinasComCard = [];

        // Processar professores da API
        foreach ($professoresApi as $professorApi) {
            $materiaId = $professorApi['materia_id'] ?? null;
            
            if ($materiaId === null || !isset($disciplinasMap[$materiaId])) {
                continue; // Pular se materia_id não for válido
            }
            
            $disciplina = $disciplinasMap[$materiaId];
            $status = $professorApi['status'] ?? 'add';
            
            // Mapear dados da API para o formato esperado pelo template
            $professor = [
                'id' => $materiaId, // Usar materia_id como ID
                'materia' => $disciplina['nome'],
                'slug' => $disciplina['slug'],
                'tipo_card' => $status,
                'nome_professor' => $professorApi['nome_professor'] ?? null,
                'escola' => $professorApi['nome_escola'] ?? null,
                'avatar' => !empty($professorApi['foto']) ? $professorApi['foto'] : null,
                'cor' => $professorApi['cor_nome_materia'] ?? $disciplina['cor'],
                'cor_clara' => $professorApi['cor_background_texto_botoes_convite'] ?? $disciplina['cor_clara']
            ];
            $disciplinasComCard[(int)$materiaId] = true;
            
            // Filtrar por tipo de card
            switch ($status) {
                case 'connected':
                    $professoresConectados[] = $professor;
                    break;
                case 'pending_enviado':
                case 'pending_recebido':
                    $professoresPendentes[] = $professor;
                    break;
                case 'add':
                    $professoresAdd[] = $professor;
                    break;
            }
        }

        // Garante que todas as disciplinas apareçam pelo menos como "Adicionar Prof."
        foreach ($disciplinasMap as $discId => $disciplina) {
            if (isset($disciplinasComCard[(int)$discId])) {
                continue;
            }
            $professoresAdd[] = [
                'id' => (int)$discId,
                'materia' => $disciplina['nome'],
                'slug' => $disciplina['slug'],
                'tipo_card' => 'add',
                'nome_professor' => null,
                'escola' => null,
                'avatar' => null,
                'cor' => $disciplina['cor'],
                'cor_clara' => $disciplina['cor_clara']
            ];
        }
        
        $html = $this->twig->render('professores/index.html.twig', [
            'activeMenu' => 'professores',
            'tipoUsuario' => $tipoUsuario,
            'professoresConectados' => $professoresConectados,
            'professoresPendentes' => $professoresPendentes,
            'professoresAdd' => $professoresAdd,
            'disciplinasInfoJson' => $this->montarDisciplinasInfoBySlug($disciplinasMap)
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Professor: listagem "Meus Alunos" (rotas dedicadas).
     */
    public function meusAlunos(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario !== 'professor') {
            return $response->withHeader('Location', '/dash/professores')->withStatus(302);
        }

        $dashProfessor = $this->dadosAlunosVinculadosProfessorDaAPILocal();
        $html = $this->twig->render('professores/index.html.twig', [
            'activeMenu' => 'professores',
            'tipoUsuario' => $tipoUsuario,
            'alunosVinculados' => $dashProfessor['alunos'],
            'refinarAnos' => $dashProfessor['refinarAnos'],
            'refinarDisciplinas' => $dashProfessor['refinarDisciplinas'],
            /** Mesmo JWT da sessão usado no cURL — alinha Desvincular com a listagem SSR. */
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Professor: página «Os meus grupos» (lista + criar via API GET/POST /grupos).
     */
    public function meusGrupos(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario !== 'professor') {
            return $response->withHeader('Location', '/dash/professores')->withStatus(302);
        }

        $queryParams = $request->getQueryParams();
        $debugId = isset($queryParams['id']) ? (int) $queryParams['id'] : 0;
        $debugGruposVisual = ($debugId === 123456);

        $html = $this->twig->render('professores/meus-grupos.html.twig', [
            'activeMenu' => 'meus-grupos',
            'tipoUsuario' => $tipoUsuario,
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
            'debugGruposVisual' => $debugGruposVisual,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Professor: dashboard de um grupo (membros, atribuições, estatísticas).
     */
    public function grupoPerfil(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario !== 'professor') {
            return $response->withHeader('Location', '/dash/professores')->withStatus(302);
        }

        $grupoId = (int) ($args['grupo_id'] ?? 0);
        if ($grupoId < 1) {
            return $response->withHeader('Location', '/dash/meus-grupos')->withStatus(302);
        }

        $html = $this->twig->render('professores/grupo-perfil.html.twig', [
            'activeMenu' => 'meus-grupos',
            'tipoUsuario' => $tipoUsuario,
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
            'grupoId' => $grupoId,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Legacy: mantém /dash/professores/aluno/:id a redirecionar para /dash/meus-alunos/:id.
     */
    public function alunoPerfilLegacy(Request $request, Response $response, array $args): Response
    {
        $alunoId = (int) ($args['aluno_id'] ?? 0);
        if ($alunoId < 1) {
            return $response->withHeader('Location', '/dash/meus-alunos')->withStatus(302);
        }
        return $response->withHeader('Location', '/dash/meus-alunos/' . $alunoId)->withStatus(302);
    }

    /**
     * Vista professor: perfil do aluno com respostas e resumo (requer vínculo tutor/aprendiz).
     */
    public function alunoPerfil(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario !== 'professor') {
            return $response->withHeader('Location', '/dash/professores')->withStatus(302);
        }

        $alunoId = (int) ($args['aluno_id'] ?? 0);
        if ($alunoId < 1) {
            return $response->withHeader('Location', '/dash/meus-alunos')->withStatus(302);
        }

        $lista = $this->dadosAlunosVinculadosProfessorDaAPILocal();
        $aluno = null;
        foreach ($lista['alunos'] ?? [] as $row) {
            if ((int) ($row['aluno_id'] ?? 0) === $alunoId) {
                $aluno = $row;
                break;
            }
        }

        if ($aluno === null) {
            return $response->withHeader('Location', '/dash/meus-alunos')->withStatus(302);
        }

        $disciplinas = [];
        if (isset($aluno['disciplinas']) && is_array($aluno['disciplinas'])) {
            $disciplinas = $aluno['disciplinas'];
        }

        // Enriquecer com informação necessária para o botão "Corrigir ano"
        // (lista de anos letivos) e badge "Currículo adaptado". Tolerante a
        // erros: se falhar, devolve valores neutros sem quebrar a página.
        $anoLetivoIdAluno = 0;
        $curriculoAdaptadoAluno = false;
        $anosLetivos = [];
        try {
            $conn = Database::getConnection();
            $rowAluno = $conn->fetchAssociative(
                'SELECT u.ano_letivo_id, pa.curriculo_adaptado
                   FROM usuarios u
              LEFT JOIN perfis_alunos pa ON pa.usuario_id = u.id
                  WHERE u.id = ?',
                [$alunoId]
            );
            if ($rowAluno) {
                $anoLetivoIdAluno = isset($rowAluno['ano_letivo_id']) ? (int) $rowAluno['ano_letivo_id'] : 0;
                $curriculoAdaptadoAluno = !empty($rowAluno['curriculo_adaptado']);
            }
            $anosLetivos = ProgressaoAnoHelper::listarAnosLetivosAtivos($conn);
        } catch (\Throwable $e) {
            error_log('[ProfessoresController::alunoPerfil] ' . $e->getMessage());
        }

        $html = $this->twig->render('professores/aluno-perfil.html.twig', [
            'activeMenu' => 'professores',
            'tipoUsuario' => $tipoUsuario,
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
            'alunoPerfil' => [
                'aluno_id' => $alunoId,
                'vinculo_id' => (int) ($aluno['id'] ?? 0),
                'nome' => (string) ($aluno['nome_completo'] ?? ''),
                'escola' => (string) ($aluno['escola_nome'] ?? '—'),
                'ano' => isset($aluno['ano_letivo_texto']) && trim((string) $aluno['ano_letivo_texto']) !== ''
                    ? trim((string) $aluno['ano_letivo_texto'])
                    : '—',
                'ano_letivo_id' => $anoLetivoIdAluno,
                'curriculo_adaptado' => $curriculoAdaptadoAluno,
                'disciplinas' => $disciplinas,
            ],
            'anosLetivosDisponiveis' => $anosLetivos,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Gera um slug a partir de uma string, removendo acentos e caracteres especiais
     * 
     * @param string $texto Texto a ser convertido em slug
     * @return string Slug gerado
     */
    private function gerarSlug(string $texto): string
    {
        // Converter para minúsculas
        $slug = mb_strtolower($texto, 'UTF-8');
        
        // Mapeamento de caracteres acentuados para não acentuados
        $acentos = [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
            'Á' => 'a', 'À' => 'a', 'Ã' => 'a', 'Â' => 'a', 'Ä' => 'a',
            'É' => 'e', 'È' => 'e', 'Ê' => 'e', 'Ë' => 'e',
            'Í' => 'i', 'Ì' => 'i', 'Î' => 'i', 'Ï' => 'i',
            'Ó' => 'o', 'Ò' => 'o', 'Õ' => 'o', 'Ô' => 'o', 'Ö' => 'o',
            'Ú' => 'u', 'Ù' => 'u', 'Û' => 'u', 'Ü' => 'u',
            'Ç' => 'c', 'Ñ' => 'n'
        ];
        
        // Remover acentos
        $slug = strtr($slug, $acentos);
        
        // Substituir espaços e caracteres especiais por hífen
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        
        // Remover hífens no início e fim
        $slug = trim($slug, '-');
        
        // Remover múltiplos hífens consecutivos
        $slug = preg_replace('/-+/', '-', $slug);
        
        return $slug;
    }
    
    /**
     * Determina o tipo_card a partir do formato antigo (status + convite_status)
     * Mantém compatibilidade durante a migração
     * 
     * @param array $professor Dados do professor
     * @return string Tipo do card: 'connected', 'add', 'pending_enviado', 'pending_recebido'
     */
    private function determinarTipoCardLegado(array $professor): string
    {
        $status = isset($professor['status']) ? trim((string)$professor['status']) : '';
        $conviteStatus = isset($professor['convite_status']) && $professor['convite_status'] !== null 
            ? trim((string)$professor['convite_status']) 
            : null;
        
        if ($status === 'conectado' && $conviteStatus === null) {
            return 'connected';
        }
        if ($status === 'desconectado' && $conviteStatus === 'pendente') {
            return 'add';
        }
        if ($status === 'desconectado' && $conviteStatus === 'enviado') {
            return 'pending_enviado';
        }
        if ($status === 'desconectado' && $conviteStatus === 'recebido') {
            return 'pending_recebido';
        }
        
        // Fallback padrão
        return 'add';
    }
    
    /**
     * Cancela um convite de professor
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function cancelarConvite(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $data = $request->getParsedBody();
        $materiaId = isset($data['id']) ? (int)$data['id'] : null;
        
        if ($materiaId === null) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da matéria não fornecido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        // Chamar API para cancelar convite
        $resultado = $this->cancelarConviteAPI($materiaId);
        
        if (!$resultado['success']) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $resultado['message'] ?? 'Erro ao cancelar convite'
            ]));
            return $response->withStatus($resultado['statusCode'] ?? 400)->withHeader('Content-Type', 'application/json');
        }
        
        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Convite cancelado com sucesso'
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    
    /**
     * Valida o código do professor e conecta o aluno ao professor
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function validarCodigo(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $data = $request->getParsedBody();
        $codigo = isset($data['codigo']) ? trim((string)$data['codigo']) : null;
        $materiaId = isset($data['professor_id']) ? (int)$data['professor_id'] : null;
        
        if (!$codigo) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Código não fornecido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        if ($materiaId === null) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da matéria não fornecido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        // Chamar API para vincular professor
        $resultado = $this->vincularProfessorAPI($codigo, $materiaId);
        
        if (!$resultado['success']) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $resultado['message'] ?? 'Erro ao vincular professor'
            ]));
            return $response->withStatus($resultado['statusCode'] ?? 400)->withHeader('Content-Type', 'application/json');
        }
        
        // Disciplinas devem vir da API (lista completa de matérias)
        $disciplinasMap = $this->montarDisciplinasMap($this->buscarDisciplinasDaAPI());
        
        $disciplina = $disciplinasMap[$materiaId] ?? null;
        
        if (!$disciplina) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Matéria não encontrada'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        // Retornar dados do professor atualizado
        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => $resultado['data']['message'] ?? 'Professor vinculado com sucesso',
            'professor' => [
                'id' => $materiaId,
                'materia' => $disciplina['nome'],
                'nome_professor' => $resultado['data']['professor'] ?? null,
                'tipo_card' => 'pending_enviado',
                'slug' => $disciplina['slug'],
                'cor' => $disciplina['cor'],
                'cor_clara' => $disciplina['cor_clara']
            ]
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Busca disciplinas da API.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buscarDisciplinasDaAPI(): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/disciplinas';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [];
        }
        if (!isset($data['success']) || !$data['success']) {
            return [];
        }
        if (isset($data['data']['disciplinas']) && is_array($data['data']['disciplinas'])) {
            return $data['data']['disciplinas'];
        }

        return [];
    }

    /**
     * Monta mapa de disciplinas por ID usando retorno da API.
     *
     * @param array<int, array<string, mixed>> $disciplinasApi
     * @return array<int, array<string, string>>
     */
    private function montarDisciplinasMap(array $disciplinasApi): array
    {
        $map = [];
        foreach ($disciplinasApi as $d) {
            $id = isset($d['id']) ? (int)$d['id'] : 0;
            $nome = trim((string)($d['nome'] ?? ''));
            if ($id < 0 || $nome === '') {
                continue;
            }
            $cor = trim((string)($d['cor'] ?? '')) ?: '#6B7280';
            $corClara = trim((string)($d['cor_background'] ?? '')) ?: '#E5E7EB';
            $map[$id] = [
                'nome' => $nome,
                'slug' => $this->gerarSlug($nome),
                'cor' => $cor,
                'cor_clara' => $corClara
            ];
        }
        ksort($map);
        return $map;
    }

    /**
     * Monta objeto consumido pelo JS do template (chave por slug).
     *
     * @param array<int, array<string, string>> $disciplinasMap
     * @return array<string, array<string, string>>
     */
    private function montarDisciplinasInfoBySlug(array $disciplinasMap): array
    {
        $info = [];
        foreach ($disciplinasMap as $d) {
            $slug = $d['slug'] ?? '';
            if ($slug === '') {
                continue;
            }
            $cor = $d['cor'] ?? '#6B7280';
            $corClara = $d['cor_clara'] ?? '#E5E7EB';
            $info[$slug] = [
                'nome' => $d['nome'] ?? '',
                'borderColor' => $cor,
                'checkIconColor' => $cor,
                'badgeBg' => $corClara,
                'badgeColor' => $cor,
                'avatarBorder' => $corClara,
                'avatarImg' => '/assets/img/user_desc.png'
            ];
        }
        return $info;
    }
    
    /**
     * Desconecta um professor
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function desconectar(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $data = $request->getParsedBody();
        $materiaId = isset($data['id']) ? (int)$data['id'] : null;
        
        if ($materiaId === null) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da matéria não fornecido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        // Chamar API para desconectar professor
        $resultado = $this->desconectarProfessorAPI($materiaId);
        
        if (!$resultado['success']) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $resultado['message'] ?? 'Erro ao desconectar professor'
            ]));
            return $response->withStatus($resultado['statusCode'] ?? 400)->withHeader('Content-Type', 'application/json');
        }
        
        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => $resultado['data']['message'] ?? 'Professor desconectado com sucesso'
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }
    
    /**
     * Aceita um convite de professor
     * 
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function aceitarConvite(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $data = $request->getParsedBody();
        $materiaId = isset($data['id']) ? (int)$data['id'] : null;
        
        if ($materiaId === null) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'ID da matéria não fornecido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
        
        // Chamar API para aceitar convite
        $resultado = $this->aceitarConviteAPI($materiaId);
        
        if (!$resultado['success']) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $resultado['message'] ?? 'Erro ao aceitar convite'
            ]));
            return $response->withStatus($resultado['statusCode'] ?? 400)->withHeader('Content-Type', 'application/json');
        }
        
        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Convite aceito com sucesso'
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Vincula um professor usando código único e materia_id
     * 
     * @param string $codigoUnico Código único do professor
     * @param int $materiaId ID da matéria
     * @return array Resultado da operação
     */
    private function vincularProfessorAPI(string $codigoUnico, int $materiaId): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return ['success' => false, 'message' => 'Token não encontrado na sessão', 'statusCode' => 401];
        }

        $token = $_SESSION['token'];
        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL)), '/');
        $apiUrl = $apiBase . '/api/v1/vinculos/vincular-professor';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'codigo_unico' => $codigoUnico,
                'materia_id' => $materiaId
            ]),
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'content-type: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('Erro CURL ao vincular professor: ' . $curlError);
            return ['success' => false, 'message' => 'Erro ao conectar com a API', 'statusCode' => 500];
        }

        $data = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON: ' . json_last_error_msg());
            return ['success' => false, 'message' => 'Erro ao processar resposta da API', 'statusCode' => 500];
        }

        if ($httpCode !== 200) {
            $message = $data['message'] ?? $data['error']['message'] ?? 'Erro ao vincular professor';
            error_log('Erro HTTP ao vincular professor: ' . $httpCode . ' - ' . $message);
            return ['success' => false, 'message' => $message, 'statusCode' => $httpCode, 'data' => $data];
        }

        if (!isset($data['success']) || !$data['success']) {
            $message = $data['message'] ?? 'Erro ao vincular professor';
            return ['success' => false, 'message' => $message, 'statusCode' => 400, 'data' => $data];
        }

        return ['success' => true, 'data' => $data];
    }

    /**
     * Cancela um convite de professor
     * 
     * @param int $materiaId ID da matéria
     * @return array Resultado da operação
     */
    private function cancelarConviteAPI(int $materiaId): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return ['success' => false, 'message' => 'Token não encontrado na sessão', 'statusCode' => 401];
        }
        $token = $_SESSION['token'];
        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL)), '/');
        $apiUrl = $apiBase . '/api/v1/vinculos/convite-professor/cancelar';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'materia_id' => $materiaId
            ]),
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'content-type: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('Erro CURL ao cancelar convite: ' . $curlError);
            return ['success' => false, 'message' => 'Erro ao conectar com a API', 'statusCode' => 500];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ['success' => false, 'message' => 'Erro ao processar resposta da API', 'statusCode' => 500];
        }
        if ($httpCode !== 200) {
            $message = $data['message'] ?? $data['error']['message'] ?? 'Erro ao cancelar convite';
            return ['success' => false, 'message' => $message, 'statusCode' => $httpCode, 'data' => $data];
        }
        if (!isset($data['success']) || !$data['success']) {
            $message = $data['message'] ?? 'Erro ao cancelar convite';
            return ['success' => false, 'message' => $message, 'statusCode' => 400, 'data' => $data];
        }
        return ['success' => true, 'data' => $data];
    }

    /**
     * Aceita um convite de professor
     * 
     * @param int $materiaId ID da matéria
     * @return array Resultado da operação
     */
    private function aceitarConviteAPI(int $materiaId): array
    {
        // Mantém compatibilidade: no modelo correto, o professor aceita (via notificação/e-mail).
        // Se este endpoint for chamado no frontend antigo, retornamos erro claro.
        return ['success' => false, 'message' => 'Aceitação de convite deve ser feita pelo professor.', 'statusCode' => 400];
    }

    /**
     * Desconecta um professor
     * 
     * @param int $materiaId ID da matéria
     * @return array Resultado da operação
     */
    private function desconectarProfessorAPI(int $materiaId): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return ['success' => false, 'message' => 'Token não encontrado na sessão', 'statusCode' => 401];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/vinculos/desconectar-professor';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_POSTFIELDS => json_encode([
                'materia_id' => $materiaId
            ]),
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'content-type: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('Erro CURL ao desconectar professor: ' . $curlError);
            return ['success' => false, 'message' => 'Erro ao conectar com a API', 'statusCode' => 500];
        }

        $data = json_decode($response, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON: ' . json_last_error_msg());
            return ['success' => false, 'message' => 'Erro ao processar resposta da API', 'statusCode' => 500];
        }

        if ($httpCode !== 200) {
            $message = $data['message'] ?? $data['error']['message'] ?? 'Erro ao desconectar professor';
            error_log('Erro HTTP ao desconectar professor: ' . $httpCode . ' - ' . $message);
            return ['success' => false, 'message' => $message, 'statusCode' => $httpCode, 'data' => $data];
        }

        if (!isset($data['success']) || !$data['success']) {
            $message = $data['message'] ?? 'Erro ao desconectar professor';
            return ['success' => false, 'message' => $message, 'statusCode' => 400, 'data' => $data];
        }

        return ['success' => true, 'data' => $data];
    }

    /**
     * Busca professores da API externa usando CURL e o token da SESSION
     * 
     * @return array Array de professores ou array vazio em caso de erro
     */
    private function buscarProfessoresDaAPI(): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/vinculos/meus-professores';

        // Inicializar CURL
        $ch = curl_init();

        // Configurar opções do CURL
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        // Executar requisição
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        // Verificar erros do CURL
        if ($response === false) {
            error_log('Erro ao buscar professores da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar professores da API: ' . $httpCode);
            return [];
        }

        // Decodificar resposta JSON
        $data = json_decode($response, true);

        // Verificar se a decodificação foi bem-sucedida
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON da API: ' . json_last_error_msg());
            return [];
        }

        // Verificar estrutura da resposta
        if (!isset($data['success']) || !$data['success']) {
            error_log('API retornou success=false');
            return [];
        }

        // Retornar professores ou array vazio
        if (isset($data['data']) && is_array($data['data'])) {
            return $data['data'];
        }

        return [];
    }

    /**
     * Alunos vinculados + opções de refinamento (anos/disciplinas do perfil do professor).
     *
     * @return array{
     *   alunos: list<array<string, mixed>>,
     *   refinarAnos: list<array<string, mixed>>,
     *   refinarDisciplinas: list<array<string, mixed>>
     * }
     */
    private function dadosAlunosVinculadosProfessorDaAPILocal(): array
    {
        $empty = [
            'alunos' => [],
            'refinarAnos' => [],
            'refinarDisciplinas' => [],
        ];

        $payload = $this->fetchApiLocal('/api/v1/vinculos/alunos');
        if (!is_array($payload)) {
            return $empty;
        }

        $refinarAnos = $payload['refinar_anos'] ?? [];
        $refinarDisciplinas = $payload['refinar_disciplinas'] ?? [];
        if (!is_array($refinarAnos)) {
            $refinarAnos = [];
        }
        if (!is_array($refinarDisciplinas)) {
            $refinarDisciplinas = [];
        }

        if (!isset($payload['success']) || !$payload['success'] || !isset($payload['data']) || !is_array($payload['data'])) {
            return [
                'alunos' => [],
                'refinarAnos' => $refinarAnos,
                'refinarDisciplinas' => $refinarDisciplinas,
            ];
        }

        return [
            'alunos' => $payload['data'],
            'refinarAnos' => $refinarAnos,
            'refinarDisciplinas' => $refinarDisciplinas,
        ];
    }

    /**
     * GET à API local com Bearer da sessão (mesmo padrão que HomeController).
     *
     * @return array<string, mixed>
     */
    private function fetchApiLocal(string $path): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . $path;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $_SESSION['token'],
            ],
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return [];
        }

        return $data;
    }
}

