<?php
// ============================================================
// ONE-TIME PICTURE IMPORT for this API (frelean copy)
//   https://<this api>/media_import.php?key=<MEDIA_IMPORT_KEY>
// Copies residents' report photos (uploads/reports/) and profile
// pictures (uploads/profile/) from the original API into this
// server's upload folder. Off unless MEDIA_IMPORT_SOURCE_URL and
// MEDIA_IMPORT_KEY are set; see media_import_core.php.
// ============================================================

require_once __DIR__ . '/media_import_core.php';
cs_media_import_guard();
require_once __DIR__ . '/config.php';

// Same folder as submit_report.php and update_profile.php use.
$parentUploads = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
$uploadRoot = rtrim(getenv('UPLOAD_ROOT') ?: (
    is_dir($parentUploads) ? $parentUploads : __DIR__ . DIRECTORY_SEPARATOR . 'uploads'
), '/\\');

cs_media_import_run(
    $conn,
    ['reports', 'profile'],
    // "uploads/reports/x.jpg" is saved as <uploadRoot>/reports/x.jpg
    static fn(string $path): string => $uploadRoot . '/' . substr($path, strlen('uploads/'))
);
