<?php
// ============================================================
// ONE-TIME PICTURE IMPORT (frelean copy)
// ------------------------------------------------------------
// The same file is in citisense-mobile/api/ and CITISENSE/admin/partial/.
//
// After the database was copied, it still names pictures such as
// "uploads/reports/REP001_1.jpg". The files themselves are on the
// ORIGINAL servers' Railway volumes, not in git and not in the
// database. This downloads each missing picture once, by plain
// GET requests (read only, like opening the picture in a browser),
// and saves it on THIS server's own volume.
//
// It never sends anything to the original servers except those GET
// requests, and it is switched off unless both variables are set:
//   MEDIA_IMPORT_SOURCE_URL  original server address(es), separated
//                            by spaces, e.g. https://old-api.up.railway.app/
//   MEDIA_IMPORT_KEY         any long random text; the URL needs ?key=…
// Delete both variables when the import reports "done": true.
// ============================================================

declare(strict_types=1);

const CS_MEDIA_IMPORT_MAX_BYTES = 15 * 1024 * 1024;
const CS_MEDIA_IMPORT_SECONDS = 20;

/** Stops with 404 unless the import is switched on and the key matches. */
function cs_media_import_guard(): array
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $key = trim((string) getenv('MEDIA_IMPORT_KEY'));
    $sources = preg_split('~[\s,]+~', trim((string) getenv('MEDIA_IMPORT_SOURCE_URL')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

    if ($key === '' || $sources === []) {
        http_response_code(404);
        exit(json_encode(['success' => false]));
    }

    $given = (string) ($_GET['key'] ?? $_POST['key'] ?? '');
    if (!hash_equals($key, $given)) {
        http_response_code(403);
        exit(json_encode(['success' => false, 'message' => 'Wrong key.']));
    }

    $own = parse_url('http://' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $ownHost = (string) ($own['host'] ?? '');
    $ownPort = $own['port'] ?? null;
    $clean = [];
    foreach ($sources as $source) {
        $parts = parse_url($source);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            http_response_code(500);
            exit(json_encode(['success' => false, 'message' => 'MEDIA_IMPORT_SOURCE_URL is not a web address: ' . $source]));
        }
        $samePort = $ownPort === null || !isset($parts['port']) || (int) $parts['port'] === (int) $ownPort;
        if (strtolower($parts['host']) === $ownHost && $samePort) {
            http_response_code(500);
            exit(json_encode(['success' => false, 'message' => 'MEDIA_IMPORT_SOURCE_URL is this server itself. Use the ORIGINAL server address.']));
        }
        $clean[] = rtrim($source, '/') . '/';
    }

    return $clean;
}

/** Every picture path under the given folders that the database mentions. */
function cs_media_import_paths(mysqli $conn, array $folders): array
{
    $pattern = '~uploads/(?:' . implode('|', array_map('preg_quote', $folders)) . ')/[A-Za-z0-9._/-]+?\.(?:jpe?g|png|webp|gif)~i';

    $columns = $conn->query(
        "SELECT c.TABLE_NAME, c.COLUMN_NAME
           FROM information_schema.COLUMNS c
           JOIN information_schema.TABLES t
             ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
          WHERE c.TABLE_SCHEMA = DATABASE()
            AND t.TABLE_TYPE = 'BASE TABLE'
            AND c.DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext')"
    )->fetch_all(MYSQLI_NUM);

    $paths = [];
    foreach ($columns as [$table, $column]) {
        $t = str_replace('`', '``', $table);
        $c = str_replace('`', '``', $column);
        $result = $conn->query("SELECT DISTINCT `$c` FROM `$t` WHERE `$c` LIKE '%uploads/%'");
        while ($row = $result->fetch_row()) {
            if (preg_match_all($pattern, (string) $row[0], $m)) {
                foreach ($m[0] as $path) {
                    if (!str_contains($path, '..')) {
                        $paths[$path] = true;
                    }
                }
            }
        }
    }

    $paths = array_keys($paths);
    sort($paths);
    return $paths;
}

/** Downloads one picture, or returns why it could not. */
function cs_media_import_fetch(array $sources, string $path): array
{
    $urls = [];
    foreach ($sources as $source) {
        $urls[] = $source . $path;
        // The original API also serves admin pictures through media.php.
        $urls[] = $source . 'media.php?p=' . rawurlencode($path);
    }

    $last = 'not found';
    foreach ($urls as $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPGET => true,
            CURLOPT_USERAGENT => 'CitiSense-copy-media-import',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static fn($c, $dlTotal, $dl) => $dl > CS_MEDIA_IMPORT_MAX_BYTES ? 1 : 0,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            $last = $error ?: 'download failed';
            continue;
        }
        if ($status !== 200) {
            $last = 'HTTP ' . $status;
            continue;
        }
        if (@getimagesizefromstring($body) === false) {
            $last = 'not a picture';
            continue;
        }
        return ['ok' => true, 'body' => $body];
    }

    return ['ok' => false, 'reason' => $last];
}

/**
 * Imports missing pictures for up to CS_MEDIA_IMPORT_SECONDS, then reports
 * progress. Call again until "done" is true. Files already here are skipped,
 * so calling it again never downloads a picture twice.
 *
 * @param callable(string):string $destination relative path -> absolute file
 */
function cs_media_import_run(mysqli $conn, array $folders, callable $destination): void
{
    $sources = cs_media_import_guard();
    set_time_limit(CS_MEDIA_IMPORT_SECONDS + 60);
    $started = microtime(true);

    $paths = cs_media_import_paths($conn, $folders);
    $already = 0;
    $copied = 0;
    $remaining = 0;
    $failed = [];

    foreach ($paths as $path) {
        $file = $destination($path);
        if (is_file($file)) {
            $already++;
            continue;
        }
        if (microtime(true) - $started > CS_MEDIA_IMPORT_SECONDS) {
            $remaining++;
            continue;
        }

        $got = cs_media_import_fetch($sources, $path);
        if (!$got['ok']) {
            $failed[] = ['path' => $path, 'reason' => $got['reason']];
            continue;
        }

        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $failed[] = ['path' => $path, 'reason' => 'cannot create folder'];
            continue;
        }
        $tmp = $file . '.part';
        if (file_put_contents($tmp, $got['body']) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            $failed[] = ['path' => $path, 'reason' => 'cannot save file'];
            continue;
        }
        $copied++;
    }

    echo json_encode([
        'success' => true,
        'done' => $remaining === 0,
        'pictures_in_database' => count($paths),
        'already_here' => $already,
        'copied_now' => $copied,
        'remaining' => $remaining,
        'failed' => count($failed),
        'failed_list' => array_slice($failed, 0, 50),
        'next' => $remaining > 0
            ? 'Open this address again to continue.'
            : 'Finished. Delete MEDIA_IMPORT_SOURCE_URL and MEDIA_IMPORT_KEY from this service.',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
