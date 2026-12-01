<?php

declare(strict_types=1);

/**
 * Reescreve URLs de anexos em conteudo_html e anexos_repositorio.url_arquivo para formato assinado.
 *
 * Uso (CLI): php scripts/migrate-anexo-signed-urls.php
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

\MiniPassageiros\Api\Config\App::loadEnvironment();
\MiniPassageiros\Api\Config\App::setTimezone();

use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Execute apenas via CLI.\n");
    exit(1);
}

$db = Database::getConnection();
$ttl = AnexoSignedUrlHelper::TTL_CONTENT;

$rows = $db->fetchAllAssociative('SELECT id, conteudo_html FROM atividades WHERE conteudo_html IS NOT NULL AND conteudo_html != \'\'');
$updatedAtividades = 0;
foreach ($rows as $row) {
    $id = (int) $row['id'];
    $html = (string) ($row['conteudo_html'] ?? '');
    $newHtml = AnexoSignedUrlHelper::signAnexoUrlsInHtml($html, $ttl);
    if ($newHtml !== null && $newHtml !== $html) {
        $db->update('atividades', ['conteudo_html' => $newHtml], ['id' => $id]);
        $updatedAtividades++;
    }
}

$repos = $db->fetchAllAssociative('SELECT id FROM anexos_repositorio WHERE status = \'ativo\'');
$updatedRepos = 0;
foreach ($repos as $repo) {
    $rid = (int) $repo['id'];
    $url = AnexoSignedUrlHelper::buildUrl($rid, $ttl);
    $db->update('anexos_repositorio', ['url_arquivo' => $url], ['id' => $rid]);
    $updatedRepos++;
}

echo "Atividades atualizadas: {$updatedAtividades}\n";
echo "Anexos repositório atualizados: {$updatedRepos}\n";
