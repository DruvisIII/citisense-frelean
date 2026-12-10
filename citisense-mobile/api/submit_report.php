<?php

// ============================================================
// CORS AND JSON HEADERS
// ============================================================

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Accept, X-Auth-Token");

// Handle browser preflight request
if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(200);
    exit;
}


// ============================================================
// ONLY ALLOW POST
// ============================================================

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Only POST requests are allowed."
    ]);

    exit;
}


// ============================================================
// DATABASE CONNECTION
// ============================================================

require_once "config.php";


// ============================================================
// GET FORM DATA
// ============================================================

$userID = trim($_POST["userID"] ?? "");
$barangayID = trim($_POST["barangayID"] ?? "");
$categoryID = trim($_POST["categoryID"] ?? "");
$description = trim($_POST["description"] ?? "");

$latitude = $_POST["latitude"] ?? "";
$longitude = $_POST["longitude"] ?? "";

$address = trim($_POST["address"] ?? "");


// ============================================================
// VALIDATE REQUIRED FIELDS
// ============================================================

if ($userID === "") {
    echo json_encode([
        "success" => false,
        "message" => "User ID is required."
    ]);

    exit;
}

// Only the logged-in owner of this account (a valid session token for
// this userID). A session ended by a password change no longer works.
require_once __DIR__ . '/auth.php';
citisense_require_user($conn, $userID);

if ($barangayID === "") {
    echo json_encode([
        "success" => false,
        "message" => "Barangay ID is required."
    ]);

    exit;
}

if ($categoryID === "") {
    echo json_encode([
        "success" => false,
        "message" => "Category ID is required."
    ]);

    exit;
}

if ($latitude === "" || $longitude === "") {
    echo json_encode([
        "success" => false,
        "message" => "Location coordinates are required."
    ]);

    exit;
}


// ============================================================
// ADDRESS IS REQUIRED
// ============================================================

if ($address === "") {
    echo json_encode([
        "success" => false,
        "message" => "Address is required."
    ]);

    exit;
}


// ============================================================
// VALIDATE COORDINATES
// ============================================================

if (!is_numeric($latitude) || !is_numeric($longitude)) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid latitude or longitude."
    ]);

    exit;
}

$latitude = (float) $latitude;
$longitude = (float) $longitude;


// ============================================================
// VALIDATE LATITUDE / LONGITUDE RANGE
// ============================================================

if ($latitude < -90 || $latitude > 90) {
    echo json_encode([
        "success" => false,
        "message" => "Latitude must be between -90 and 90."
    ]);

    exit;
}

if ($longitude < -180 || $longitude > 180) {
    echo json_encode([
        "success" => false,
        "message" => "Longitude must be between -180 and 180."
    ]);

    exit;
}


// ============================================================
// VALIDATE IMAGE
// ============================================================

if (!isset($_FILES["image"])) {
    echo json_encode([
        "success" => false,
        "message" => "Report image is required."
    ]);

    exit;
}

if ($_FILES["image"]["error"] !== UPLOAD_ERR_OK) {
    echo json_encode([
        "success" => false,
        "message" => "There was an error uploading the image."
    ]);

    exit;
}


// ============================================================
// IMAGE SIZE LIMIT
// 10 MB maximum
// ============================================================

$maxFileSize = 10 * 1024 * 1024;

if ($_FILES["image"]["size"] > $maxFileSize) {
    echo json_encode([
        "success" => false,
        "message" => "Image is too large. Maximum size is 10 MB."
    ]);

    exit;
}


// ============================================================
// VALIDATE IMAGE TYPE
// ============================================================

$tmpFile = $_FILES["image"]["tmp_name"];

$imageInfo = @getimagesize($tmpFile);

if ($imageInfo === false) {
    echo json_encode([
        "success" => false,
        "message" => "Uploaded file is not a valid image."
    ]);

    exit;
}

$allowedMimeTypes = [
    "image/jpeg",
    "image/png",
    "image/webp"
];

$mimeType = $imageInfo["mime"];

if (!in_array($mimeType, $allowedMimeTypes, true)) {
    echo json_encode([
        "success" => false,
        "message" => "Only JPG, PNG, and WebP images are allowed."
    ]);

    exit;
}


// ============================================================
// VALIDATE USER
// ============================================================

$stmt = $conn->prepare("
    SELECT userID
    FROM users
    WHERE userID = ?
    LIMIT 1
");

if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => "Failed to prepare user validation."
    ]);

    exit;
}

$stmt->bind_param(
    "s",
    $userID
);

$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();

    echo json_encode([
        "success" => false,
        "message" => "User does not exist."
    ]);

    exit;
}

$stmt->close();


// ============================================================
// VALIDATE BARANGAY
// ============================================================

$stmt = $conn->prepare("
    SELECT barangayID
    FROM barangay
    WHERE barangayID = ?
    LIMIT 1
");

if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => "Failed to prepare barangay validation."
    ]);

    exit;
}

$stmt->bind_param(
    "s",
    $barangayID
);

$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();

    echo json_encode([
        "success" => false,
        "message" => "Barangay does not exist."
    ]);

    exit;
}

$stmt->close();


// ============================================================
// VALIDATE CATEGORY
// The newer categories (Blocked Drainage, Flooding, ...) are added to
// the categories table if they are missing (rewards_core.php).
// ============================================================

require_once __DIR__ . '/rewards_core.php';
csEnsureRewardsSchema($conn);

$stmt = $conn->prepare("
    SELECT categoryID, categoryName
    FROM categories
    WHERE categoryID = ?
    LIMIT 1
");

if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => "Failed to prepare category validation."
    ]);

    exit;
}

$stmt->bind_param(
    "s",
    $categoryID
);

$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();

    echo json_encode([
        "success" => false,
        "message" => "Category does not exist."
    ]);

    exit;
}

$categoryRow = $result->fetch_assoc();

$categoryName = $categoryRow["categoryName"];

$stmt->close();


// ============================================================
// "OTHERS" NEEDS A DESCRIPTION
// The category alone does not say what the problem is.
// ============================================================

$isOthersCategory = $categoryID === "CATE004"
    || strtolower(trim((string) $categoryName)) === "others";

if ($isOthersCategory && $description === "") {
    echo json_encode([
        "success" => false,
        "message" => "Add a description so your barangay knows what the issue is."
    ]);

    exit;
}

if (mb_strlen($description) > 300) {
    echo json_encode([
        "success" => false,
        "message" => "Please keep the description within 300 characters."
    ]);

    exit;
}


// ============================================================
// GENERATE REPORT ID
// Example:
// REP001
// REP002
// REP003
// ============================================================

function generateNextID(
    mysqli $conn,
    string $table,
    string $column,
    string $prefix,
    int $numberLength = 3
): string {

    // These values are internal constants in this script,
    // so they are not coming directly from the user.

    $sql = "
        SELECT $column
        FROM $table
        WHERE $column LIKE ?
        ORDER BY CAST(
            SUBSTRING(
                $column,
                ?
            ) AS UNSIGNED
        ) DESC
        LIMIT 1
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new Exception(
            "Unable to generate ID for $table."
        );
    }

    $likePattern = $prefix . "%";
    $prefixLength = strlen($prefix) + 1;

    $stmt->bind_param(
        "si",
        $likePattern,
        $prefixLength
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $nextNumber = 1;

    if ($result->num_rows > 0) {

        $row = $result->fetch_assoc();

        $lastID = $row[$column];

        $numberPart = substr(
            $lastID,
            strlen($prefix)
        );

        $lastNumber = intval(
            $numberPart
        );

        $nextNumber = $lastNumber + 1;
    }

    $stmt->close();

    return $prefix .
        str_pad(
            $nextNumber,
            $numberLength,
            "0",
            STR_PAD_LEFT
        );
}


// ============================================================
// DUPLICATE (RETRY) CHECK HELPERS
// ============================================================

function findRecentSameReport(
    mysqli $conn,
    string $userID,
    string $categoryID,
    string $description,
    float $latitude,
    float $longitude,
    string $tmpFile,
    string $uploadDirectory
): ?array {

    $stmt = $conn->prepare("
        SELECT
            r.reportID,
            r.locationID,
            ri.imagesID,
            ri.imagePath
        FROM reports r
        JOIN location l
            ON l.locationID = r.locationID
        JOIN reportimages ri
            ON ri.reportID = r.reportID
        WHERE r.userID = ?
          AND r.categoryID = ?
          AND r.description = ?
          AND r.dateReported >= NOW() - INTERVAL 10 MINUTE
          AND ABS(l.latitude - ?) < 0.00001
          AND ABS(l.longitude - ?) < 0.00001
        ORDER BY r.dateReported DESC
    ");

    if (!$stmt) {
        return null;
    }

    $stmt->bind_param(
        "sssdd",
        $userID,
        $categoryID,
        $description,
        $latitude,
        $longitude
    );
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (!$rows) {
        return null;
    }

    $newPhoto = @md5_file($tmpFile);
    if ($newPhoto === false) {
        return null;
    }

    foreach ($rows as $row) {
        $savedFile = rtrim($uploadDirectory, "/\\") .
            DIRECTORY_SEPARATOR .
            basename((string) $row["imagePath"]);

        if (is_file($savedFile) && md5_file($savedFile) === $newPhoto) {
            return [
                "reportID" => $row["reportID"],
                "locationID" => $row["locationID"],
                "imagesID" => $row["imagesID"],
                "imagePath" => $row["imagePath"]
            ];
        }
    }

    return null;
}

function releaseSubmitLock(mysqli $conn, string $lockName): void
{
    $stmt = $conn->prepare('SELECT RELEASE_LOCK(?)');
    if ($stmt) {
        $stmt->bind_param('s', $lockName);
        $stmt->execute();
        $stmt->close();
    }
}


// ============================================================
// START DATABASE TRANSACTION
// ============================================================

// One submission per resident at a time, so a retry that arrives while
// the first attempt is still saving waits for it (see the duplicate check).
$submitLock = 'citisense_submit_' . $userID;
$lockStmt = $conn->prepare('SELECT GET_LOCK(?, 15)');
if ($lockStmt) {
    $lockStmt->bind_param('s', $submitLock);
    $lockStmt->execute();
    $lockStmt->close();
}

$conn->begin_transaction();


// ============================================================
// VARIABLES FOR CLEANUP
// ============================================================

$uploadedFilePath = null;


try {

    // --------------------------------------------------------
    // GENERATE ALL REQUIRED IDs
    // --------------------------------------------------------

    $reportID = generateNextID(
        $conn,
        "reports",
        "reportID",
        "REP"
    );

    $locationID = generateNextID(
        $conn,
        "location",
        "locationID",
        "LOC"
    );

    $imagesID = generateNextID(
        $conn,
        "reportimages",
        "imagesID",
        "IMG"
    );

    $historyID = generateNextID(
        $conn,
        "reporthistory",
        "historyID",
        "HIS"
    );


    // --------------------------------------------------------
    // GENERATE REPORT TITLE
    // --------------------------------------------------------

    $title = $categoryName . " Report";


    // --------------------------------------------------------
    // DEFAULT VALUES
    // --------------------------------------------------------

    $statusID = "STAT001";

    $noOfReports = "1";


    // --------------------------------------------------------
    // CREATE UPLOAD DIRECTORY
    // --------------------------------------------------------

    // XAMPP: images live in citisense/uploads (next to the api folder).
    // Railway: the api folder is the web root, so keep them in
    // api/uploads, which is served at <server>/uploads/... and matches
    // imageBaseUrl in the app. UPLOAD_ROOT can override both.
    $parentUploads = dirname(__DIR__) . DIRECTORY_SEPARATOR . "uploads";

    $uploadRoot = getenv("UPLOAD_ROOT") ?: (
        is_dir($parentUploads)
            ? $parentUploads
            : __DIR__ . DIRECTORY_SEPARATOR . "uploads"
    );

    $uploadDirectory =
        rtrim($uploadRoot, "/\\") .
        DIRECTORY_SEPARATOR .
        "reports";


    if (!is_dir($uploadDirectory)) {

        if (!mkdir(
            $uploadDirectory,
            0777,
            true
        )) {
            throw new Exception(
                "Failed to create image upload directory."
            );
        }
    }


    // --------------------------------------------------------
    // SAME REPORT SENT AGAIN?
    // If the connection drops after the report was saved, the app
    // shows an error and the resident tries again. The same resident,
    // category, description, location and photo within 10 minutes is
    // that retry: return the saved report (and its original time)
    // instead of saving a second one.
    // --------------------------------------------------------

    $existing = findRecentSameReport(
        $conn,
        $userID,
        $categoryID,
        $description,
        (float) $latitude,
        (float) $longitude,
        $tmpFile,
        $uploadDirectory
    );

    if ($existing !== null) {
        $conn->rollback();

        echo json_encode([
            "success" => true,
            "message" => "Report submitted successfully.",
            "data" => $existing + [
                "address" => $address,
                "alreadySubmitted" => true
            ]
        ]);

        releaseSubmitLock($conn, $submitLock);
        $conn->close();
        exit;
    }


    // --------------------------------------------------------
    // DETERMINE IMAGE EXTENSION
    // --------------------------------------------------------

    switch ($mimeType) {

        case "image/jpeg":
            $extension = "jpg";
            break;

        case "image/png":
            $extension = "png";
            break;

        case "image/webp":
            $extension = "webp";
            break;

        default:
            throw new Exception(
                "Unsupported image type."
            );
    }


    // --------------------------------------------------------
    // IMAGE FILE NAME
    // --------------------------------------------------------

    $fileName =
        $reportID .
        "." .
        $extension;


    $destination =
        $uploadDirectory .
        DIRECTORY_SEPARATOR .
        $fileName;


    // --------------------------------------------------------
    // MOVE IMAGE
    // --------------------------------------------------------

    if (!move_uploaded_file(
        $tmpFile,
        $destination
    )) {
        throw new Exception(
            "Failed to save the report image."
        );
    }

    $uploadedFilePath = $destination;


    // --------------------------------------------------------
    // DATABASE IMAGE PATH
    // --------------------------------------------------------

    $imagePath =
        "uploads/reports/" .
        $fileName;


    // ========================================================
    // INSERT LOCATION
    // ========================================================

    $stmt = $conn->prepare("
        INSERT INTO location (
            locationID,
            latitude,
            longitude,
            address
        )
        VALUES (?, ?, ?, ?)
    ");

    if (!$stmt) {
        throw new Exception(
            "Failed to prepare location query."
        );
    }

    $stmt->bind_param(
        "sdds",
        $locationID,
        $latitude,
        $longitude,
        $address
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Failed to save location: " .
            $stmt->error
        );
    }

    $stmt->close();


    // ========================================================
    // INSERT REPORT
    // ========================================================

    $stmt = $conn->prepare("
        INSERT INTO reports (
            reportID,
            userID,
            barangayID,
            categoryID,
            statusID,
            locationID,
            title,
            description,
            noOfReports,
            dateReported,
            timeline
        )
        VALUES (
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
    ");

    if (!$stmt) {
        throw new Exception(
            "Failed to prepare report query."
        );
    }

    $stmt->bind_param(
        "sssssssss",
        $reportID,
        $userID,
        $barangayID,
        $categoryID,
        $statusID,
        $locationID,
        $title,
        $description,
        $noOfReports
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Failed to save report: " .
            $stmt->error
        );
    }

    $stmt->close();


    // ========================================================
    // INSERT REPORT IMAGE
    // ========================================================

    $stmt = $conn->prepare("
        INSERT INTO reportimages (
            imagesID,
            reportID,
            imagePath,
            uploadedAt
        )
        VALUES (
            ?,
            ?,
            ?,
            CURRENT_TIMESTAMP
        )
    ");

    if (!$stmt) {
        throw new Exception(
            "Failed to prepare image query."
        );
    }

    $stmt->bind_param(
        "sss",
        $imagesID,
        $reportID,
        $imagePath
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Failed to save report image record: " .
            $stmt->error
        );
    }

    $stmt->close();


    // ========================================================
    // INSERT REPORT HISTORY
    // ========================================================

    $remarks = "Report submitted";

    $stmt = $conn->prepare("
        INSERT INTO reporthistory (
            historyID,
            reportID,
            userID,
            statusID,
            remarks,
            dateChanged
        )
        VALUES (
            ?,
            ?,
            ?,
            ?,
            ?,
            CURRENT_TIMESTAMP
        )
    ");

    if (!$stmt) {
        throw new Exception(
            "Failed to prepare report history query."
        );
    }

    $stmt->bind_param(
        "sssss",
        $historyID,
        $reportID,
        $userID,
        $statusID,
        $remarks
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Failed to save report history: " .
            $stmt->error
        );
    }

    $stmt->close();


    // ========================================================
    // COMMIT TRANSACTION
    // ========================================================

    $conn->commit();


    // ========================================================
    // SUCCESS RESPONSE
    // ========================================================

    echo json_encode([
        "success" => true,
        "message" => "Report submitted successfully.",
        "data" => [
            "reportID" => $reportID,
            "locationID" => $locationID,
            "imagesID" => $imagesID,
            "historyID" => $historyID,
            "imagePath" => $imagePath,
            "address" => $address
        ]
    ]);

} catch (Exception $e) {

    // ========================================================
    // ROLLBACK
    // ========================================================

    $conn->rollback();


    // ========================================================
    // DELETE UPLOADED IMAGE IF DATABASE FAILED
    // ========================================================

    if (
        $uploadedFilePath !== null &&
        file_exists($uploadedFilePath)
    ) {
        @unlink($uploadedFilePath);
    }


    // ========================================================
    // ERROR RESPONSE
    // ========================================================

    error_log("CitiSense submit report error: " . $e->getMessage());
    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Your report could not be sent. Please try again."
    ]);

    
}


// ============================================================
// CLOSE CONNECTION
// ============================================================

releaseSubmitLock($conn, $submitLock);
$conn->close();

?>