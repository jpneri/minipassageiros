<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

use Doctrine\DBAL\Connection;

/**
 * Geração de `usuarios.codigo_unico` para os vários tipos de utilizador.
 *
 * Contexto:
 *   - `usuarios.codigo_unico` é NOT NULL + UNIQUE no schema.
 *   - Para professores e alunos legados, o código vem do payload do
 *     registo (ex.: um código fornecido pela escola).
 *   - Para tutores (e, a partir da Fase 2, para os alunos-criança
 *     criados pela UI de /perfis), o código tem de ser gerado pelo
 *     próprio sistema.
 *
 * Formato:
 *   - Tutor:        `TUT-XXXXXXXX`  (8 hex maiúsculo, total 12 chars)
 *   - Aluno-criança: `MP-XXXXXXXX`  (8 hex maiúsculo, total 11 chars)
 *
 *   O prefixo serve só para identificar a origem rapidamente em logs e
 *   queries de diagnóstico — não tem significado semântico para a app
 *   (qualquer endpoint que aceite `codigo_unico` continua a funcionar
 *   com qualquer formato).
 *
 *   `MP-` vem da marca "Mini Passageiros" e foi escolhido para se
 *   distinguir do `TUT-` do tutor e de eventuais códigos externos
 *   (escolas costumam usar números puros). O comprimento mantém-se
 *   próximo do `TUT-` para a UI não precisar de ajustes.
 *
 * Anti-colisão:
 *   Apesar do espaço de hashes ser enorme (~16^8 = 4.3B), o método faz
 *   um `do/while` com `SELECT 1` para tolerar a possibilidade teórica
 *   de duas chamadas concorrentes gerarem o mesmo código. Idêntico ao
 *   padrão original do `AuthController` (mantido por compatibilidade).
 *
 * Performance:
 *   `uniqid('', true)` usa o relógio em microssegundos + entropia, é
 *   barato. O `SELECT 1 FROM usuarios WHERE codigo_unico = ?` usa o
 *   índice UNIQUE — uma única ida ao disco no pior caso.
 */
final class CodigoUnicoHelper
{
    /** Prefixo do código único de um tutor. */
    public const PREFIX_TUTOR = 'TUT-';

    /** Prefixo do código único de um aluno-criança criado via /perfis. */
    public const PREFIX_ALUNO_CRIANCA = 'MP-';

    /**
     * Gera um `codigo_unico` para um tutor.
     *
     * Mantido por compatibilidade com o registo de tutor existente em
     * `api/index.php` (rota POST /register) e `api/src/Auth/AuthService.php`.
     */
    public static function gerarParaTutor(Connection $db): string
    {
        return self::gerarComPrefixo($db, self::PREFIX_TUTOR);
    }

    /**
     * Gera um `codigo_unico` para um aluno-criança (linha de `usuarios`
     * criada a partir de um `perfis_crianca` na Fase 2).
     */
    public static function gerarParaAlunoCrianca(Connection $db): string
    {
        return self::gerarComPrefixo($db, self::PREFIX_ALUNO_CRIANCA);
    }

    private static function gerarComPrefixo(Connection $db, string $prefix): string
    {
        do {
            $candidate = $prefix . strtoupper(substr(uniqid('', true), -8));
            $exists = $db->fetchOne(
                'SELECT 1 FROM usuarios WHERE codigo_unico = ?',
                [$candidate]
            );
        } while ($exists);

        return $candidate;
    }
}
