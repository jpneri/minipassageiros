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
            'iss' => 'mini-passageiros-api',
            'aud' => 'mini-passageiros-users',
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $this->expiration,
            'data' => [
                'user_id' => $user['id'] ?? ($user['user_id'] ?? null),
                'email' => $user['email'] ?? null,
                'tipo_usuario' => $user['tipo_usuario'] ?? null,
                'nome_completo' => $user['nome_completo'] ?? null,
                'codigo_unico' => $user['codigo_unico'] ?? null,
                'escola_id' => $user['escola_id'] ?? null,
                'ativo' => $user['ativo'] ?? true,
                'perfil_ativo_id' => $user['perfil_ativo_id'] ?? null,
                'gerido_por_tutor_id' => $user['gerido_por_tutor_id'] ?? null,
            ],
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
