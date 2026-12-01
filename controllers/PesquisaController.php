<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class PesquisaController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function detalhes(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        // Obter termo de pesquisa da query string
        $queryParams = $request->getQueryParams();
        $rawSearchTerm = isset($queryParams['q']) ? trim($queryParams['q']) : '';
        
        // Sanitizar o termo de pesquisa para prevenir injeção de HTML/XSS
        // Remover tags HTML
        $searchTerm = strip_tags($rawSearchTerm);
        
        // Limpar caracteres especiais perigosos, mas manter caracteres acentuados e espaços
        // Remove apenas caracteres que podem ser usados em scripts maliciosos
        $searchTerm = preg_replace('/[<>"\']/', '', $searchTerm);
        
        // Limitar tamanho do termo de pesquisa (máximo 200 caracteres)
        $searchTerm = mb_substr($searchTerm, 0, 200);
        
        // Trim novamente após sanitização
        $searchTerm = trim($searchTerm);
        
        // Identidade do utilizador (necessária antes da resolução de filtros para
        // suportar defaults baseados no perfil — ex.: ano letivo do aluno).
        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        $userId = (int) ($_SESSION['user']['id'] ?? 0);
        $userNome = trim((string) ($_SESSION['user']['nome_completo'] ?? ''));

        // Obter filtros adicionais da query string. A URL é a única fonte de verdade
        // dentro de uma navegação: se `?ano=` está presente (mesmo vazio), respeitamos
        // a escolha do utilizador; caso contrário, aplicamos o default automático
        // associado ao perfil. Não há memória persistente em sessão — "nova pesquisa"
        // (URL sem `?ano=`) volta ao default.
        $anoParamPresent = array_key_exists('ano', $queryParams);
        $filtroAno = $anoParamPresent ? array_values(array_filter(explode(',', (string) $queryParams['ano']), 'strlen')) : [];
        $filtroTema = isset($queryParams['tema']) ? explode(',', $queryParams['tema']) : [];
        $filtroDisciplina = isset($queryParams['disciplina']) ? explode(',', $queryParams['disciplina']) : [];
        $filtroProfessor = isset($queryParams['professor']) ? $queryParams['professor'] : null;

        // Default automático para ALUNO: o próprio ano escolar é pré-marcado quando
        // a URL não traz `?ano=`. O aluno pode desmarcar/marcar livremente — o filtro
        // não é trancado (ver especificação: "usuário pode remover o filtro manualmente"
        // e "alunos podem pesquisar anos acima/abaixo se quiserem").
        $alunoAnoLetivoDefault = '';
        if ($tipoUsuario === 'aluno' && !$anoParamPresent) {
            $anoSessao = $this->resolverAnoLetivoAluno();
            if ($anoSessao !== ''
                && strcasecmp($anoSessao, 'aluno') !== 0
                && strcasecmp($anoSessao, 'professor') !== 0
            ) {
                $filtroAno = [$anoSessao];
                $alunoAnoLetivoDefault = $anoSessao;
            }
        }

        // Lista de anos letivos para o filtro lateral (e para mapear o ciclo do
        // professor → conjunto de anos correspondentes). Buscada server-side para
        // evitar 401 no browser (interceptor auth-fetch.js desloga).
        // `nome` mantém o valor literal da BD (usado em `value` para casar com o
        // filtro do PHP), `label` é a versão formatada para mostrar ao utilizador
        // (ex.: "5a" → "5º Ano").
        $anosLetivos = [];
        $payloadAnos = $this->fetchApiLocal('/api/v1/anos-letivos');
        if (is_array($payloadAnos) && !empty($payloadAnos['success'])) {
            $listaAnos = $payloadAnos['data']['anos_letivos'] ?? [];
            if (is_array($listaAnos)) {
                foreach ($listaAnos as $a) {
                    if (!is_array($a)) {
                        continue;
                    }
                    $nomeAno = trim((string) ($a['nome'] ?? ''));
                    if ($nomeAno !== '') {
                        $anosLetivos[] = [
                            'id' => (int) ($a['id'] ?? 0),
                            'nome' => $nomeAno,
                            'label' => $this->formatarNomeAno($nomeAno),
                        ];
                    }
                }
            }
        }

        // Default para PROFESSOR: ao entrar na pesquisa sem `?ano=` na URL,
        // pré-selecionamos os anos letivos correspondentes ao `ciclo_escolar` do
        // perfil — mas os filtros NÃO são trancados (o professor pode mudar à vontade)
        // e não há memória persistente: cada nova navegação sem `?ano=` reaplica.
        $professorAnoLetivoDefault = [];
        if ($tipoUsuario === 'professor' && !$anoParamPresent) {
            $cicloProf = $this->resolverCicloProfessor();
            if ($cicloProf !== '') {
                $anosDoCiclo = $this->anosLetivosDoCiclo($cicloProf, $anosLetivos);
                if ($anosDoCiclo !== []) {
                    $filtroAno = $anosDoCiclo;
                    $professorAnoLetivoDefault = $anosDoCiclo;
                }
            }
        }

        // Função auxiliar para verificar se atividade passa nos filtros
        $filtrarAtividade = function ($atividade, $disciplinaNome = null) use ($searchTerm, $filtroAno, $filtroTema, $filtroDisciplina, $filtroProfessor) {
            // Se há termo de pesquisa, verificar se passa
            if (!empty($searchTerm)) {
                $searchTermLower = mb_strtolower($searchTerm, 'UTF-8');
                $titulo = mb_strtolower($atividade['titulo'] ?? '', 'UTF-8');
                $subtitulo = mb_strtolower($atividade['subtitulo'] ?? '', 'UTF-8');
                $descricao = mb_strtolower($atividade['descricao'] ?? '', 'UTF-8');

                $passaTermo = mb_strpos($titulo, $searchTermLower) !== false ||
                              mb_strpos($subtitulo, $searchTermLower) !== false ||
                              mb_strpos($descricao, $searchTermLower) !== false;

                if (!$passaTermo) {
                    return false;
                }
            }

            // Filtrar por ano
            if (!empty($filtroAno) && !empty($atividade['ano'])) {
                if (!in_array($atividade['ano'], $filtroAno)) {
                    return false;
                }
            }

            // Filtrar por tema
            if (!empty($filtroTema) && !empty($atividade['tema'])) {
                if (!in_array($atividade['tema'], $filtroTema)) {
                    return false;
                }
            }

            // Filtrar por disciplina
            if (!empty($filtroDisciplina) && $disciplinaNome) {
                if (!in_array($disciplinaNome, $filtroDisciplina)) {
                    return false;
                }
            }

            // Filtrar por professor (se implementado)
            // Nota: filtroProfessor pode ser 'meus' ou outro valor, mas precisa de lógica adicional
            return true;
        };

        // Função auxiliar para verificar se curso passa nos filtros
        $filtrarCurso = function ($curso) use ($searchTerm, $filtroAno, $filtroTema) {
            // Se há termo de pesquisa, verificar se passa
            if (!empty($searchTerm)) {
                $searchTermLower = mb_strtolower($searchTerm, 'UTF-8');
                $titulo = mb_strtolower($curso['nome'] ?? '', 'UTF-8');

                if (mb_strpos($titulo, $searchTermLower) === false) {
                    return false;
                }
            }

            // Filtrar por ano
            if (!empty($filtroAno) && !empty($curso['ano'])) {
                if (!in_array($curso['ano'], $filtroAno)) {
                    return false;
                }
            }

            // Filtrar por tema
            if (!empty($filtroTema) && !empty($curso['tema'])) {
                if (!in_array($curso['tema'], $filtroTema)) {
                    return false;
                }
            }

            return true;
        };

        $atividadesFiltradas = [];
        $cursosFiltrados = [];

        /**
         * Professor: a pesquisa deve listar apenas conteúdo do próprio professor.
         * Aluno: mantém pesquisa global (disciplinas.json + API externa).
         */
        if ($tipoUsuario === 'professor') {
            $disciplinasById = $this->buscarDisciplinasDaAPILocalMap();

            // Minhas atividades (API local) → busca todas as páginas, depois filtra por termo/ano/tema/disciplinas.
            $minhasAtividades = $this->buscarMinhasAtividadesDaAPILocal(200);

            // Index por id (ajuda a filtrar percursos por “atividades pertencem ao professor”).
            $minhasAtividadesIds = [];
            foreach ($minhasAtividades as $a) {
                $aid = (int) ($a['id'] ?? 0);
                if ($aid > 0) {
                    $minhasAtividadesIds[$aid] = true;
                }
            }

            // Filtrar atividades em memória (mesma regra do aluno, mas em cima do array API).
            foreach ($minhasAtividades as $atividade) {
                $discId = (int) ($atividade['disciplina_id'] ?? 0);
                $disc = $discId > 0 && isset($disciplinasById[$discId]) ? $disciplinasById[$discId] : null;

                // Normaliza os campos para o formato usado no template.
                $atividadeCompleta = $atividade;
                if (!isset($atividadeCompleta['disciplinaId'])) {
                    $atividadeCompleta['disciplinaId'] = $discId ?: null;
                }
                if ($disc) {
                    $atividadeCompleta['disciplina'] = $atividadeCompleta['disciplina'] ?? ($disc['nome'] ?? null);
                    $atividadeCompleta['disciplinaSlug'] = $atividadeCompleta['disciplinaSlug'] ?? ($disc['slug'] ?? null);
                    $atividadeCompleta['disciplina_cor'] = $atividadeCompleta['disciplina_cor'] ?? ($disc['cor'] ?? null);
                    $atividadeCompleta['disciplina_cor_background'] = $atividadeCompleta['disciplina_cor_background'] ?? ($disc['cor_background'] ?? null);
                    if ((empty($atividadeCompleta['disciplina_cor_background']) || !is_string($atividadeCompleta['disciplina_cor_background']))
                        && !empty($atividadeCompleta['disciplina_cor'])
                        && is_string($atividadeCompleta['disciplina_cor'])
                        && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $atividadeCompleta['disciplina_cor'])
                    ) {
                        $atividadeCompleta['disciplina_cor_background'] = (string) $atividadeCompleta['disciplina_cor'] . '1A';
                    }
                }

                // Reusa a função de filtro (usa disciplina nome).
                $discNome = $disc ? (string) ($disc['nome'] ?? '') : null;
                if ($filtrarAtividade($atividadeCompleta, $discNome)) {
                    $atividadesFiltradas[] = $atividadeCompleta;
                }
            }

            // Percursos (API local /api/v1/cursos) → filtra apenas “meus”.
            $cursosApi = $this->buscarCursosDaAPILocal();
            foreach ($cursosApi as $curso) {
                $cursoAtividades = isset($curso['atividades']) && is_array($curso['atividades']) ? $curso['atividades'] : [];

                $ehMeu = false;
                if ($cursoAtividades === []) {
                    // Regra do controller API: sem atividades → ownership por nome.
                    $ehMeu = $userNome !== '' && strcasecmp(trim((string) ($curso['professor'] ?? '')), $userNome) === 0;
                } else {
                    // Com atividades → todas devem estar no conjunto “minhas atividades”.
                    $allMine = true;
                    foreach ($cursoAtividades as $ca) {
                        if (!is_array($ca)) {
                            continue;
                        }
                        $aid = (int) ($ca['atividade_id'] ?? 0);
                        if ($aid <= 0 || empty($minhasAtividadesIds[$aid])) {
                            $allMine = false;
                            break;
                        }
                    }
                    $ehMeu = $allMine;
                }

                if (!$ehMeu) {
                    continue;
                }

                // Normaliza para o template (numAtividades + cores pela 1ª atividade).
                $cursoOut = $curso;
                $cursoOut['numAtividades'] = is_array($cursoAtividades) ? count($cursoAtividades) : 0;
                if ($cursoAtividades !== []) {
                    $first = $cursoAtividades[0] ?? null;
                    if (is_array($first)) {
                        $did = (int) ($first['disciplina_id'] ?? 0);
                        if ($did > 0 && isset($disciplinasById[$did])) {
                            $d = $disciplinasById[$did];
                            $cursoOut['disciplina_cor'] = $cursoOut['disciplina_cor'] ?? ($d['cor'] ?? null);
                            $cursoOut['disciplina_cor_background'] = $cursoOut['disciplina_cor_background'] ?? ($d['cor_background'] ?? null);
                            if ((empty($cursoOut['disciplina_cor_background']) || !is_string($cursoOut['disciplina_cor_background']))
                                && !empty($cursoOut['disciplina_cor'])
                                && is_string($cursoOut['disciplina_cor'])
                                && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $cursoOut['disciplina_cor'])
                            ) {
                                $cursoOut['disciplina_cor_background'] = (string) $cursoOut['disciplina_cor'] . '1A';
                            }
                        }
                    }
                }

                if ($filtrarCurso($cursoOut)) {
                    $cursosFiltrados[] = $cursoOut;
                }
            }
        } else {
            // Carregar e filtrar atividades do disciplinas.json (pesquisa global do aluno)
            // Buscar cursos da API externa (dominio-configurado)
            $cursosFiltrados = $this->buscarCursosDaAPI($searchTerm, $filtroAno, $filtroTema);
            // Aplicar filtros apenas se houver pelo menos um filtro (termo de pesquisa ou outros filtros)
            $temFiltros = !empty($searchTerm) || !empty($filtroAno) || !empty($filtroTema) || !empty($filtroDisciplina) || !empty($filtroProfessor);

            if ($temFiltros) {
                $disciplinasPath = __DIR__ . '/../json/disciplinas.json';
                if (file_exists($disciplinasPath)) {
                    $disciplinasContent = file_get_contents($disciplinasPath);
                    $disciplinasData = json_decode($disciplinasContent, true);

                    // Percorrer todas as disciplinas e atividades
                    if (isset($disciplinasData['disciplinas'])) {
                        foreach ($disciplinasData['disciplinas'] as $disciplina) {
                            if (isset($disciplina['atividades'])) {
                                foreach ($disciplina['atividades'] as $atividade) {
                                    // Verificar se atividade passa nos filtros
                                    if ($filtrarAtividade($atividade, $disciplina['nome'] ?? '')) {
                                        // Adicionar informações da disciplina à atividade
                                        $atividadeCompleta = $atividade;
                                        $corDisciplina = $disciplina['cor'] ?? null;
                                        $corBackground = $disciplina['cor_background'] ?? null;
                                        if ((empty($corBackground) || !is_string($corBackground))
                                            && is_string($corDisciplina)
                                            && preg_match('/^#[0-9a-fA-F]{6}$/', $corDisciplina)) {
                                            $corBackground = $corDisciplina . '1A';
                                        }
                                        $atividadeCompleta['disciplinaId'] = $disciplina['id'] ?? null;
                                        $atividadeCompleta['disciplina_cor'] = $corDisciplina;
                                        $atividadeCompleta['disciplina_cor_background'] = $corBackground;
                                        $atividadeCompleta['disciplinaSlug'] = $disciplina['slug'] ?? null;
                                        if (empty($atividadeCompleta['disciplina']) && !empty($disciplina['nome'])) {
                                            $atividadeCompleta['disciplina'] = $disciplina['nome'];
                                        }
                                        $atividadesFiltradas[] = $atividadeCompleta;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        
        $html = $this->twig->render('pesquisa/detalhes.html.twig', [
            'activeMenu' => 'home',
            'searchTerm' => $searchTerm,
            'atividadesFiltradas' => $atividadesFiltradas,
            'cursosFiltrados' => $cursosFiltrados,
            // Ano letivo do aluno pré-marcado na 1ª visita (vazio para professor/admin
            // ou aluno sem ano associado). Editável — apenas um "default" sugerido.
            'alunoAnoLetivoDefault' => $alunoAnoLetivoDefault,
            // Conjunto de anos letivos pré-marcado para o professor (baseado no
            // `ciclo_escolar`). Editável — apenas um "default" sugerido.
            'professorAnoLetivoDefault' => $professorAnoLetivoDefault,
            // Lista de anos letivos para popular o filtro lateral.
            'anosLetivos' => $anosLetivos,
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Busca cursos da API externa usando CURL e o token da SESSION
     * Aplica filtros de pesquisa, ano e tema
     * 
     * @param string $searchTerm Termo de pesquisa
     * @param array $filtroAno Filtros de ano
     * @param array $filtroTema Filtros de tema
     * @return array Array de cursos formatados ou array vazio em caso de erro
     */
    private function buscarCursosDaAPI(string $searchTerm, array $filtroAno, array $filtroTema): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/cursos';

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
            error_log('Erro ao buscar cursos da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar cursos da API: ' . $httpCode);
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

        // Verificar se há cursos
        if (!isset($data['data']['cursos']) || !is_array($data['data']['cursos'])) {
            return [];
        }

        $cursos = $data['data']['cursos'];
        $cursosFiltrados = [];
        $mapaCoresDisciplinasLocais = $this->mapaCoresDisciplinasLocalJson();

        foreach ($cursos as $curso) {
            // Aplicar filtro de pesquisa (termo de pesquisa)
            if (!empty($searchTerm)) {
                $searchTermLower = mb_strtolower($searchTerm, 'UTF-8');
                $nomeCurso = mb_strtolower($curso['nome'] ?? '', 'UTF-8');
                
                if (mb_strpos($nomeCurso, $searchTermLower) === false) {
                    continue; // Não passa no filtro de pesquisa
                }
            }
            
            // Aplicar filtro de ano
            if (!empty($filtroAno) && !empty($curso['ano'])) {
                if (!in_array($curso['ano'], $filtroAno)) {
                    continue; // Não passa no filtro de ano
                }
            }
            
            // Aplicar filtro de tema
            if (!empty($filtroTema) && !empty($curso['tema'])) {
                if (!in_array($curso['tema'], $filtroTema)) {
                    continue; // Não passa no filtro de tema
                }
            }
            
            // Contar número de atividades do curso
            $numAtividades = isset($curso['atividades']) ? count($curso['atividades']) : 0;

            // Placeholder “Destaque percurso”: cores da 1.ª atividade da API; se faltarem campos, enriquecer com disciplinas.json (como /dash/curso/id).
            $coresTrilha = $this->coresPlaceholderTrilhaPorAtividades($curso, $mapaCoresDisciplinasLocais);
            $disciplinaCor = $coresTrilha['disciplina_cor'];
            $disciplinaCorBg = $coresTrilha['disciplina_cor_background'];

            if ($disciplinaCor === '' && $disciplinaCorBg === '') {
                // Fallback: campos ao nível do curso na API; depois #cor+1A e defaults no Twig
                $disciplinaCor = $curso['disciplina_cor'] ?? $curso['cor'] ?? '';
                $disciplinaCor = is_string($disciplinaCor) ? trim($disciplinaCor) : '';
                $disciplinaCorBg = $curso['disciplina_cor_background'] ?? $curso['cor_clara'] ?? '';
                $disciplinaCorBg = is_string($disciplinaCorBg) ? trim($disciplinaCorBg) : '';
            }

            if ($disciplinaCorBg === '' && $disciplinaCor !== '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $disciplinaCor) === 1) {
                $disciplinaCorBg = $disciplinaCor . '1A';
            }

            $cursosFiltrados[] = [
                'id' => $curso['id'] ?? 0,
                'nome' => $curso['nome'] ?? 'Curso',
                'ano' => $curso['ano'] ?? '',
                'tema' => $curso['tema'] ?? '',
                'professor' => $curso['professor'] ?? '',
                'imagem' => !empty($curso['imagem']) ? $curso['imagem'] : null,
                'numAtividades' => $numAtividades,
                'disciplina_cor' => $disciplinaCor !== '' ? $disciplinaCor : null,
                'disciplina_cor_background' => $disciplinaCorBg !== '' ? $disciplinaCorBg : null,
            ];
        }

        return $cursosFiltrados;
    }

    /**
     * Converte nomes literais vindos da BD para o formato canónico
     * "5º ano". Aceita variações conhecidas: "5", "5a", "5o", "5º",
     * "5°", "5 º", "5º ano", "5.º ano", "5.º Ano", etc. Devolve o
     * original quando o padrão não é reconhecido (ex.: "Pré-escolar",
     * "CEF", "Profissional").
     */
    private function formatarNomeAno(string $nome): string
    {
        $n = trim($nome);
        if ($n === '') {
            return $n;
        }
        // Casamento amplo: número (1 ou 2 dígitos) + ponto opcional + marcador
        // opcional (a/o/º/°) + palavra "ano" opcional. Cobre o formato novo
        // canónico "5º ano" e todas as variações antigas/intermédias.
        if (preg_match('/^(\d{1,2})\s*\.?\s*[aoº°]?\s*(?:ano)?$/iu', $n, $m) === 1) {
            return $m[1] . 'º ano';
        }
        return $n;
    }

    /**
     * Lê o `ciclo_escolar` do professor preferindo a sessão. Quando vazio (caso
     * típico de sessões antigas, criadas antes do login passar a devolver
     * `ciclo_escolar`), faz fallback server-side em `/api/v1/auth/me` e popula
     * a sessão para próximas requests.
     *
     * Devolve uma string normalizada (`'1_ciclo'` | `'2_ciclo'` | `'ambos'`) ou
     * '' quando não houver valor utilizável.
     */
    private function resolverCicloProfessor(): string
    {
        $ciclo = isset($_SESSION['user']['ciclo_escolar'])
            ? trim((string) $_SESSION['user']['ciclo_escolar'])
            : '';
        if ($ciclo !== '') {
            return $ciclo;
        }

        $payload = $this->fetchApiLocal('/api/v1/auth/me');
        if (!is_array($payload) || empty($payload['success'])) {
            return '';
        }

        $user = $payload['data']['user'] ?? [];
        $candidato = is_array($user) && isset($user['ciclo_escolar']) && $user['ciclo_escolar'] !== null
            ? trim((string) $user['ciclo_escolar'])
            : '';

        if ($candidato === '') {
            return '';
        }

        if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
            $_SESSION['user'] = [];
        }
        $_SESSION['user']['ciclo_escolar'] = $candidato;

        return $candidato;
    }

    /**
     * Converte um valor de `ciclo_escolar` (`1_ciclo` | `2_ciclo` | `ambos`) no
     * conjunto de `anos_letivos.nome` correspondentes, com base no número extraído
     * de cada nome (ex.: "5a" → 5, "5º Ano" → 5).
     *
     * Mapeamento PT-PT consolidado para os dois tickets do enum:
     *  - `1_ciclo`  → 1.º a 4.º ano (apenas o 1.º ciclo clássico)
     *  - `2_ciclo`  → 1.º a 9.º ano (próprio ciclo + 1.º ciclo, pois professores
     *                 do 2.º ciclo podem aceder a conteúdos do 1.º ciclo;
     *                 o inverso não se aplica)
     *  - `ambos`    → todos os anos disponíveis
     *
     * @param array<int, array{nome:string, label?:string, id?:int}> $anosLetivos
     * @return list<string> Nomes literais (compatíveis com `value` dos checkboxes)
     */
    private function anosLetivosDoCiclo(string $ciclo, array $anosLetivos): array
    {
        $cicloLower = strtolower(trim($ciclo));
        if ($cicloLower === '' || $anosLetivos === []) {
            return [];
        }

        if ($cicloLower === 'ambos') {
            return array_values(array_map(static fn (array $a): string => (string) ($a['nome'] ?? ''), $anosLetivos));
        }

        $intervalo = match ($cicloLower) {
            '1_ciclo' => [1, 4],
            '2_ciclo' => [1, 9],
            default => null,
        };
        if ($intervalo === null) {
            return [];
        }

        [$min, $max] = $intervalo;
        $resultado = [];
        foreach ($anosLetivos as $a) {
            $nome = trim((string) ($a['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            // Extrai o número do nome ("5a" → 5, "5º Ano" → 5, "10a" → 10).
            if (preg_match('/^(\d{1,2})/', $nome, $m) !== 1) {
                continue;
            }
            $n = (int) $m[1];
            if ($n >= $min && $n <= $max) {
                $resultado[] = $nome;
            }
        }

        return $resultado;
    }

    /**
     * Lê o ano letivo do aluno preferindo a sessão. Quando vazio (caso típico de
     * sessões antigas, criadas antes do login passar a devolver `ano_letivo`),
     * faz um fallback server-side em `/api/v1/auth/me` e popula a sessão para
     * próximas requests — evita pedir re-login ao utilizador.
     */
    private function resolverAnoLetivoAluno(): string
    {
        $anoSessao = trim((string) ($_SESSION['user']['ano_letivo'] ?? ''));
        if ($anoSessao !== ''
            && strcasecmp($anoSessao, 'aluno') !== 0
            && strcasecmp($anoSessao, 'professor') !== 0
        ) {
            return $anoSessao;
        }

        $payload = $this->fetchApiLocal('/api/v1/auth/me');
        if (!is_array($payload) || empty($payload['success'])) {
            return $anoSessao;
        }

        $user = $payload['data']['user'] ?? [];
        $profile = $payload['data']['profile'] ?? [];

        $candidato = '';
        if (is_array($user) && isset($user['ano_letivo']) && $user['ano_letivo'] !== null) {
            $candidato = trim((string) $user['ano_letivo']);
        }
        // O perfil de aluno pode trazer o ano em casos legacy; usamos como fallback do fallback.
        if ($candidato === '' && is_array($profile) && isset($profile['ano_letivo'])) {
            $candidato = trim((string) $profile['ano_letivo']);
        }

        if ($candidato === ''
            || strcasecmp($candidato, 'aluno') === 0
            || strcasecmp($candidato, 'professor') === 0
        ) {
            return $anoSessao;
        }

        // Atualiza a sessão para evitar nova chamada server-to-server em cada pesquisa.
        if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
            $_SESSION['user'] = [];
        }
        $_SESSION['user']['ano_letivo'] = $candidato;
        if (is_array($user) && isset($user['ano_letivo_id']) && $user['ano_letivo_id'] !== null && $user['ano_letivo_id'] !== '') {
            $_SESSION['user']['ano_letivo_id'] = (int) $user['ano_letivo_id'];
        }

        return $candidato;
    }

    /**
     * GET à API local com Bearer da sessão (mesmo padrão que ProfessoresController).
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

    /**
     * @return array<int, array{ id:int, nome:string, slug?:string, cor?:string, cor_background?:string }>
     */
    private function buscarDisciplinasDaAPILocalMap(): array
    {
        $payload = $this->fetchApiLocal('/api/v1/disciplinas');
        if (!is_array($payload) || empty($payload['success'])) {
            return [];
        }

        $items = $payload['data']['disciplinas'] ?? ($payload['data'] ?? []);
        if (!is_array($items)) {
            return [];
        }

        $map = [];
        foreach ($items as $d) {
            if (!is_array($d)) {
                continue;
            }
            $id = (int) ($d['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $map[$id] = [
                'id' => $id,
                'nome' => (string) ($d['nome'] ?? ''),
                'slug' => isset($d['slug']) ? (string) $d['slug'] : null,
                'cor' => isset($d['cor']) ? (string) $d['cor'] : null,
                'cor_background' => isset($d['cor_background']) ? (string) $d['cor_background'] : (isset($d['cor_clara']) ? (string) $d['cor_clara'] : null),
            ];
        }

        return $map;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buscarMinhasAtividadesDaAPILocal(int $limit = 200): array
    {
        $perPage = max(1, (int) $limit);
        $page = 1;
        $acc = [];

        // Guardrail para evitar loops infinitos se a API responder errado
        $maxPages = 50;

        while ($page <= $maxPages) {
            $payload = $this->fetchApiLocal('/api/v1/atividades/minhas?limit=' . $perPage . '&page=' . $page);
            if (!is_array($payload) || empty($payload['success'])) {
                break;
            }
            // Compat: algumas rotas retornam data como lista; outras como { atividades: [...] }.
            $items = $payload['data']['atividades'] ?? ($payload['data'] ?? []);
            if (!is_array($items) || $items === []) {
                break;
            }
            foreach ($items as $it) {
                if (is_array($it)) {
                    $acc[] = $it;
                }
            }
            // Se veio menos que o limite, acabou.
            if (count($items) < $perPage) {
                break;
            }
            $page += 1;
        }

        return $acc;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buscarCursosDaAPILocal(): array
    {
        $payload = $this->fetchApiLocal('/api/v1/cursos');
        if (!is_array($payload) || empty($payload['success'])) {
            return [];
        }
        $items = $payload['data']['cursos'] ?? ($payload['data'] ?? []);
        return is_array($items) ? $items : [];
    }

    /**
     * Cores do placeholder: sempre a primeira atividade de curso['atividades'] (ordem da API).
     * Se o array estiver vazio ou o primeiro item não for válido, retorna vazio → fallback nível curso / Twig.
     *
     * @param array<string, mixed> $curso
     * @param array{id: array<int, array{disciplina_cor: string, disciplina_cor_background: string}>, nome: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>, slug: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>} $mapaCoresDisciplinasLocais
     * @return array{disciplina_cor: string, disciplina_cor_background: string}
     */
    private function coresPlaceholderTrilhaPorAtividades(array $curso, array $mapaCoresDisciplinasLocais): array
    {
        $atividades = $curso['atividades'] ?? null;
        if (!is_array($atividades) || $atividades === []) {
            return ['disciplina_cor' => '', 'disciplina_cor_background' => ''];
        }

        $primeira = $atividades[0];
        if (!is_array($primeira)) {
            return ['disciplina_cor' => '', 'disciplina_cor_background' => ''];
        }

        return $this->coresCompletasPrimeiraAtividadeTrilha($primeira, $mapaCoresDisciplinasLocais);
    }

    /**
     * Mapa de cores a partir de json/disciplinas.json (alinhado ao catálogo local usado na pesquisa de atividades).
     *
     * @return array{id: array<int, array{disciplina_cor: string, disciplina_cor_background: string}>, nome: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>, slug: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>}
     */
    private function mapaCoresDisciplinasLocalJson(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $porId = [];
        $porLocale = [];
        $porSlug = [];
        $path = __DIR__ . '/../json/disciplinas.json';
        if (!is_readable($path)) {
            return $cache = ['id' => $porId, 'nome' => $porLocale, 'slug' => $porSlug];
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !isset($decoded['disciplinas']) || !is_array($decoded['disciplinas'])) {
            return $cache = ['id' => $porId, 'nome' => $porLocale, 'slug' => $porSlug];
        }

        foreach ($decoded['disciplinas'] as $disciplina) {
            if (!is_array($disciplina)) {
                continue;
            }
            $id = (int) ($disciplina['id'] ?? -1);
            $cor = isset($disciplina['cor']) && is_string($disciplina['cor']) ? trim($disciplina['cor']) : '';
            if ($cor === '') {
                continue;
            }
            $bg = isset($disciplina['cor_background']) && is_string($disciplina['cor_background'])
                ? trim($disciplina['cor_background'])
                : '';
            if ($bg === '' && preg_match('/^#[0-9A-Fa-f]{6}$/', $cor) === 1) {
                $bg = $cor . '1A';
            }
            $row = ['disciplina_cor' => $cor, 'disciplina_cor_background' => $bg];
            if ($id >= 0) {
                $porId[$id] = $row;
            }
            $nome = trim((string) ($disciplina['nome'] ?? ''));
            if ($nome !== '') {
                $porLocale[mb_strtolower($nome, 'UTF-8')] = $row;
            }
            $slug = trim((string) ($disciplina['slug'] ?? ''));
            if ($slug !== '') {
                $porSlug[mb_strtolower($slug, 'UTF-8')] = $row;
            }
        }

        return $cache = ['id' => $porId, 'nome' => $porLocale, 'slug' => $porSlug];
    }

    /**
     * @param array<string, mixed> $primeira
     * @param array{id: array<int, array{disciplina_cor: string, disciplina_cor_background: string}>, nome: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>, slug: array<string, array{disciplina_cor: string, disciplina_cor_background: string}>} $mapa
     * @return array{disciplina_cor: string, disciplina_cor_background: string}
     */
    private function coresCompletasPrimeiraAtividadeTrilha(array $primeira, array $mapa): array
    {
        $out = $this->extrairCoresAtividadeTrilha($primeira);

        $porId = $mapa['id'] ?? [];
        $porNome = $mapa['nome'] ?? [];
        $porSlug = $mapa['slug'] ?? [];
        $linha = null;

        $dId = (int) ($primeira['disciplina_id'] ?? $primeira['disciplinaId'] ?? 0);
        if ($dId > 0 && isset($porId[$dId])) {
            $linha = $porId[$dId];
        }

        if ($linha === null) {
            $slugRaw = trim((string) ($primeira['disciplina_slug'] ?? $primeira['disciplinaSlug'] ?? $primeira['slug'] ?? ''));
            if ($slugRaw !== '') {
                $slugKey = mb_strtolower($slugRaw, 'UTF-8');
                if (isset($porSlug[$slugKey])) {
                    $linha = $porSlug[$slugKey];
                } else {
                    $slugNorm = $this->normalizarSlugDisciplinaTrilha($slugKey);
                    if (isset($porSlug[$slugNorm])) {
                        $linha = $porSlug[$slugNorm];
                    }
                }
            }
        }

        if ($linha === null) {
            $nome = trim((string) ($primeira['disciplina'] ?? $primeira['disciplina_nome'] ?? ''));
            if ($nome !== '' && isset($porNome[mb_strtolower($nome, 'UTF-8')])) {
                $linha = $porNome[mb_strtolower($nome, 'UTF-8')];
            }
        }

        // Catálogo local alinha com /dash/atividade e json: se houver match, sobrepõe cores da API
        // (a listagem /cursos por vezes traz hex incorreto ou genérico mesmo com disciplina correta).
        if ($linha !== null) {
            $out = [
                'disciplina_cor' => $linha['disciplina_cor'],
                'disciplina_cor_background' => $linha['disciplina_cor_background'],
            ];
        }

        return $this->aplicarFundoHexMaisAlphaEmCoresTrilha($out);
    }

    /**
     * Alinha slugs da API com chaves do disciplinas.json (ex.: historia-e-geografia → historia-geografia).
     */
    private function normalizarSlugDisciplinaTrilha(string $slugLower): string
    {
        $aliases = [
            'historia-e-geografia' => 'historia-geografia',
            'geografia-e-historia' => 'historia-geografia',
        ];

        return $aliases[$slugLower] ?? $slugLower;
    }

    /**
     * @param array{disciplina_cor: string, disciplina_cor_background: string} $cores
     * @return array{disciplina_cor: string, disciplina_cor_background: string}
     */
    private function aplicarFundoHexMaisAlphaEmCoresTrilha(array $cores): array
    {
        if (($cores['disciplina_cor_background'] ?? '') === ''
            && ($cores['disciplina_cor'] ?? '') !== ''
            && preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $cores['disciplina_cor']) === 1) {
            $cores['disciplina_cor_background'] = $cores['disciplina_cor'] . '1A';
        }

        return $cores;
    }

    /**
      * @param array<string, mixed> $atividade
      * @return array{disciplina_cor: string, disciplina_cor_background: string}
      */
    private function extrairCoresAtividadeTrilha(array $atividade): array
    {
        $cor = $atividade['disciplina_cor'] ?? $atividade['cor'] ?? '';
        $cor = is_string($cor) ? trim($cor) : '';
        $bg = $atividade['disciplina_cor_background']
            ?? $atividade['cor_clara']
            ?? $atividade['cor_background']
            ?? $atividade['cor_borda']
            ?? '';
        $bg = is_string($bg) ? trim($bg) : '';

        return [
            'disciplina_cor' => $cor,
            'disciplina_cor_background' => $bg,
        ];
    }
}

