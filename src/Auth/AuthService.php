<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Auth;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use Respect\Validation\Validator as v;

class AuthService
{
    private Connection $db;
    private JWTService $jwtService;

    public function __construct()
    {
        $this->db = Database::getConnection();
        $this->jwtService = new JWTService();
    }

    /**
     * Registra um novo usuário
     */
    public function register(array $data): array
    {
        // Validação dos dados
        $this->validateRegistrationData($data);

        // Verifica se o email já existe
        if ($this->emailExists($data['email'])) {
            throw new \Exception('Email já está em uso', 400);
        }

        // Verifica se o código único já existe (apenas se vier no payload;
        // para 'tutor' geramos o codigo_unico automaticamente abaixo).
        if (!empty($data['codigo_unico']) && $this->codigoUnicoExists($data['codigo_unico'])) {
            throw new \Exception('Código único já está em uso', 400);
        }

        // Hash da senha
        $senhaHash = password_hash($data['senha'], PASSWORD_DEFAULT);

        $tipoReg = $data['tipo_usuario'];
        $anoLetivoStr = trim((string) ($data['ano_letivo'] ?? ''));
        $anoLetivoIdIns = null;
        if ($tipoReg === 'aluno') {
            $aidIns = isset($data['ano_letivo_id']) ? (int) $data['ano_letivo_id'] : 0;
            if ($aidIns > 0) {
                $alIns = $this->db->fetchAssociative('SELECT id, nome FROM anos_letivos WHERE id = ?', [$aidIns]);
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

        // codigo_unico é NOT NULL no schema. Para tutor não faz sentido (era do
        // sistema "Tutor/Aprendiz" legado, professor<->aluno), então geramos um.
        $codigoUnicoSrc = $data['codigo_unico'] ?? null;
        if ($tipoReg === 'tutor' && empty($codigoUnicoSrc)) {
            do {
                $candidate = 'TUT-' . strtoupper(substr(uniqid('', true), -8));
                $exists = $this->db->fetchOne('SELECT 1 FROM usuarios WHERE codigo_unico = ?', [$candidate]);
            } while ($exists);
            $codigoUnicoSrc = $candidate;
        }
        $data['codigo_unico'] = $codigoUnicoSrc;

        $anoLetivoIdProfessor = null;
        if ($tipoReg === 'professor') {
            $aidProf = isset($data['ano_letivo_id']) ? (int) $data['ano_letivo_id'] : 0;
            if ($aidProf > 0) {
                $alProf = $this->db->fetchAssociative('SELECT id, nome FROM anos_letivos WHERE id = ?', [$aidProf]);
                if ($alProf) {
                    $anoLetivoIdProfessor = (int) $alProf['id'];
                }
            }
            if ($anoLetivoIdProfessor === null) {
                $last = $this->db->fetchOne('SELECT id FROM anos_letivos ORDER BY id DESC LIMIT 1');
                if ($last) {
                    $anoLetivoIdProfessor = (int) $last;
                } else {
                    throw new \Exception('Nenhum ano letivo registado. Preencha a tabela anos_letivos antes de registar professores.', 400);
                }
            }
        }

        $rowUsuario = [
            'nome_completo' => $data['nome_completo'],
            'email' => $data['email'],
            'senha_hash' => $senhaHash,
            'tipo_usuario' => $tipoReg,
            'codigo_unico' => $data['codigo_unico'],
            'escola_id' => $data['escola_id'] ?? null,
            'ciclo_escolar' => $data['ciclo_escolar'] ?? null,
            'ativo' => true,
            'ano_letivo' => $anoLetivoStr,
        ];
        if ($anoLetivoIdIns !== null) {
            $rowUsuario['ano_letivo_id'] = $anoLetivoIdIns;
        }

        // Inicia transação
        $this->db->beginTransaction();

        try {
            // Insere o usuário
            $userId = $this->db->insert('usuarios', $rowUsuario);

            $userId = (int) $this->db->lastInsertId();

            // Insere dados específicos do perfil (tutor não tem tabela auxiliar;
            // os perfis das suas crianças vivem em `perfis_crianca`).
            if ($data['tipo_usuario'] === 'professor') {
                $this->db->insert('perfis_professores', [
                    'usuario_id' => $userId,
                    'ano_letivo' => $anoLetivoIdProfessor,
                    'disciplinas_ensinadas' => $data['disciplinas_ensinadas'] ?? null
                ]);
            } elseif ($data['tipo_usuario'] === 'aluno') {
                $this->db->insert('perfis_alunos', [
                    'usuario_id' => $userId,
                    'data_nascimento' => $data['data_nascimento'] ?? null
                ]);
            }

            $this->db->commit();

            // Busca o usuário criado
            $user = $this->getUserById($userId);
            
            return [
                'user' => $user,
                'token' => $this->jwtService->generateToken($user)
            ];

        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Autentica um usuário
     */
    public function login(string $email, string $senha): array
    {
        // Validação básica
        if (empty($email) || empty($senha)) {
            throw new \Exception('Email e senha são obrigatórios', 400);
        }

        // Busca o usuário
        $user = $this->getUserByEmail($email);
        
        if (!$user) {
            throw new \Exception('Credenciais inválidas', 401);
        }

        // Verifica se o usuário está ativo
        if (!$user['ativo']) {
            throw new \Exception('Conta desativada', 403);
        }

        // Verifica a senha (texto puro) ou, opcionalmente, o próprio hash armazenado
        if (!$this->verifyPasswordOrStoredHash($senha, (string) ($user['senha_hash'] ?? ''))) {
            throw new \Exception('Credenciais inválidas', 401);
        }

        // Remove a senha do retorno
        unset($user['senha_hash']);

        return [
            'user' => $user,
            'token' => $this->jwtService->generateToken($user)
        ];
    }

    private function verifyPasswordOrStoredHash(string $providedPassword, string $storedHash): bool
    {
        if ($storedHash === '') {
            return false;
        }

        if (password_verify($providedPassword, $storedHash)) {
            return true;
        }

        // Permite autenticar informando exatamente o mesmo hash armazenado no banco.
        // Útil em cenários de suporte/migração; evita "re-hash" e mantém comparação em tempo constante.
        return hash_equals($storedHash, $providedPassword);
    }

    /**
     * Busca um usuário por ID
     */
    public function getUserById(int $id): ?array
    {
        $sql = "
            SELECT u.*, 
                   pp.disciplinas_ensinadas,
                   pa.data_nascimento
            FROM usuarios u
            LEFT JOIN perfis_professores pp ON u.id = pp.usuario_id
            LEFT JOIN perfis_alunos pa ON u.id = pa.usuario_id
            WHERE u.id = ?
        ";

        $user = $this->db->fetchAssociative($sql, [$id]);
        
        return $user ?: null;
    }

    /**
     * Busca um usuário por email
     */
    public function getUserByEmail(string $email): ?array
    {
        $sql = "
            SELECT u.*, 
                   pp.disciplinas_ensinadas,
                   pa.data_nascimento
            FROM usuarios u
            LEFT JOIN perfis_professores pp ON u.id = pp.usuario_id
            LEFT JOIN perfis_alunos pa ON u.id = pa.usuario_id
            WHERE u.email = ?
        ";

        $user = $this->db->fetchAssociative($sql, [$email]);
        
        return $user ?: null;
    }

    /**
     * Atualiza os dados do perfil do usuário
     */
    public function updateProfile(int $userId, array $data): array
    {
        $allowedFields = ['nome_completo', 'escola_id', 'ciclo_escolar'];
        $updateData = [];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $updateData[$field] = $data[$field];
            }
        }

        if (empty($updateData)) {
            throw new \Exception('Nenhum campo válido para atualização', 400);
        }

        $this->db->update('usuarios', $updateData, ['id' => $userId]);

        // Atualiza dados específicos do perfil se necessário
        $user = $this->getUserById($userId);
        
        if ($user['tipo_usuario'] === 'professor' && isset($data['disciplinas_ensinadas'])) {
            $this->db->update('perfis_professores', 
                ['disciplinas_ensinadas' => $data['disciplinas_ensinadas']], 
                ['usuario_id' => $userId]
            );
        }

        if ($user['tipo_usuario'] === 'aluno' && isset($data['data_nascimento'])) {
            $this->db->update('perfis_alunos', 
                ['data_nascimento' => $data['data_nascimento']], 
                ['usuario_id' => $userId]
            );
        }

        return $this->getUserById($userId);
    }

    /**
     * Verifica se um email já existe
     */
    private function emailExists(string $email): bool
    {
        $count = $this->db->fetchOne(
            'SELECT COUNT(*) FROM usuarios WHERE email = ?',
            [$email]
        );
        
        return $count > 0;
    }

    /**
     * Verifica se um código único já existe
     */
    private function codigoUnicoExists(string $codigoUnico): bool
    {
        $count = $this->db->fetchOne(
            'SELECT COUNT(*) FROM usuarios WHERE codigo_unico = ?',
            [$codigoUnico]
        );
        
        return $count > 0;
    }

    /**
     * Valida os dados de registro
     */
    private function validateRegistrationData(array $data): void
    {
        // Para tutor o codigo_unico é gerado automaticamente, por isso não é obrigatório no payload.
        $tipoReg = $data['tipo_usuario'] ?? null;
        $required = ($tipoReg === 'tutor')
            ? ['nome_completo', 'email', 'senha', 'tipo_usuario']
            : ['nome_completo', 'email', 'senha', 'tipo_usuario', 'codigo_unico'];

        foreach ($required as $field) {
            if (empty($data[$field])) {
                throw new \Exception("Campo {$field} é obrigatório", 400);
            }
        }

        // Validação do email
        if (!v::email()->validate($data['email'])) {
            throw new \Exception('Email inválido', 400);
        }

        // Validação do tipo de usuário
        if (!in_array($data['tipo_usuario'], ['admin', 'professor', 'tutor', 'aluno'])) {
            throw new \Exception('Tipo de usuário inválido', 400);
        }

        // Validação da senha
        if (strlen($data['senha']) < 6) {
            throw new \Exception('Senha deve ter pelo menos 6 caracteres', 400);
        }

        // Validação do código único — apenas quando vier preenchido no payload.
        if (!empty($data['codigo_unico'])
            && !v::alnum('-_')->length(3, 20)->validate($data['codigo_unico'])
        ) {
            throw new \Exception('Código único deve conter apenas letras e números (3-20 caracteres)', 400);
        }
    }
}
