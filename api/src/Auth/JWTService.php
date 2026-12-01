<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Auth;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use Firebase\JWT\BeforeValidException;
use MiniPassageiros\Api\Config\App;

class JWTService
{
    private string $secret;
    private string $algorithm;
    private int $expiration;
    private int $refreshBefore;

    public function __construct()
    {
        $config = App::getConfig();
        $this->secret = $config['jwt']['secret'];
        $this->algorithm = $config['jwt']['algorithm'];
        $this->expiration = (int) $config['jwt']['expiration'];
        $this->refreshBefore = (int) ($config['jwt']['refresh_before'] ?? 1800);
    }

    /**
     * Gera um token JWT para um usuário
     */
    public function generateToken(array $user): string
    {
        $now = time();
        $payload = [
            'iss' => 'mini-passageiros-api', // Issuer
            'aud' => 'mini-passageiros-users', // Audience
            'iat' => $now, // Issued at
            'nbf' => $now, // Not before
            'exp' => $now + $this->expiration, // Expiration
            'data' => [
                'user_id' => $user['id'] ?? ($user['user_id'] ?? null),
                'email' => $user['email'] ?? null,
                'tipo_usuario' => $user['tipo_usuario'] ?? null,
                'nome_completo' => $user['nome_completo'] ?? null,
                'codigo_unico' => $user['codigo_unico'] ?? null,
                'escola_id' => $user['escola_id'] ?? null,
                'ativo' => $user['ativo'] ?? true,
                // Perfil-criança ativo (modelo Netflix, Fase 1 — LEGADO).
                // Mantido por compatibilidade durante a transição para a Fase 2;
                // pode ser removido depois de todos os perfis terem migrado para
                // o novo modelo (linha de aluno-real em `usuarios`).
                'perfil_ativo_id' => $user['perfil_ativo_id'] ?? null,
                // Fase 2: quando o JWT representa um aluno-criança gerado a partir
                // de um perfil-criança, este campo contém o `usuarios.id` do
                // tutor-pai (que entrou no perfil pelo /perfis). É usado em
                // `GET /auth/me` para anexar `user._tutor` à resposta, e nas
                // UIs para mostrar "Conta gerida por <Tutor>" — sem ele, o
                // aluno seria indistinguível de um aluno legado.
                'gerido_por_tutor_id' => $user['gerido_por_tutor_id'] ?? null,
            ]
        ];

        return JWT::encode($payload, $this->secret, $this->algorithm);
    }

    /**
     * Valida e decodifica um token JWT
     */
    public function validateToken(string $token): array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algorithm));
            return (array) $decoded;
        } catch (ExpiredException $e) {
            throw new \Exception('Token expirado', 401);
        } catch (SignatureInvalidException $e) {
            throw new \Exception('Token inválido', 401);
        } catch (BeforeValidException $e) {
            throw new \Exception('Token ainda não é válido', 401);
        } catch (\Exception $e) {
            throw new \Exception('Token malformado', 401);
        }
    }

    /**
     * Extrai o token do cabeçalho Authorization
     */
    public function extractTokenFromHeader(string $authorizationHeader): ?string
    {
        if (empty($authorizationHeader)) {
            return null;
        }

        // Remove "Bearer " do início do header
        if (strpos($authorizationHeader, 'Bearer ') === 0) {
            return substr($authorizationHeader, 7);
        }

        return null;
    }

    /**
     * True quando faltam menos de refresh_before segundos para expirar.
     */
    public function isTokenNearExpiration(string $token): bool
    {
        try {
            $decoded = $this->validateToken($token);
            $exp = (int) ($decoded['exp'] ?? 0);
            if ($exp <= 0) {
                return false;
            }

            return ($exp - time()) < $this->refreshBefore;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Renova um token (gera um novo com os mesmos dados do payload).
     */
    public function refreshToken(string $token): string
    {
        $decoded = $this->validateToken($token);
        $userData = $decoded['data'] ?? [];
        if ($userData instanceof \stdClass) {
            $userData = (array) $userData;
        }
        if (!is_array($userData)) {
            $userData = [];
        }
        if (!isset($userData['id']) && isset($userData['user_id'])) {
            $userData['id'] = $userData['user_id'];
        }

        return $this->generateToken($userData);
    }
}
