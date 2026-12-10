<?php
// ============================================================
// ONE-TIME PICTURE IMPORT for the admin website (frelean copy)
//   https://<this admin site>/admin/media_import.php?key=<MEDIA_IMPORT_KEY>
// Copies announcement pictures (uploads/announcements/) and admin
// profile pictures (uploads/profile_pictures/) from the original
// servers into this site's upload folder (CS_UPLOAD_ROOT, or the
// site's own uploads folder). Off unless MEDIA_IMPORT_SOURCE_URL and
// MEDIA_IMPORT_KEY are set; see partial/media_import_core.php.
// ============================================================

require_once __DIR__ . "/partial/media_import_core.php";
cs_media_import_guard();
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/partial/helpers.php";

// Same folder as csUploadDir() in partial/uploads.php.
$uploadBase = (defined("CS_UPLOAD_ROOT") && CS_UPLOAD_ROOT !== "") ? CS_UPLOAD_ROOT : dirname(__DIR__);

cs_media_import_run(
    $conn,
    ["announcements", "profile_pictures"],
    static fn(string $path): string => rtrim($uploadBase, "/") . "/" . $path
);
