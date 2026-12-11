<?php
// Suppress warnings / notices from polluting JSON API output
error_reporting(0);
ini_set('display_errors', '0');
ob_start();

/**
 * Endpoint: /api/citizen/verify-citizen.php
 * Handles Citizen Verification Form submissions, rework resubmissions, and status checks.
 */

// 1. CORS Configuration
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_ORIGIN']);
    header('Access-Control-Allow-Credentials: true');
} else {
    header('Access-Control-Allow-Origin: *');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';

// Helper to save base64 uploaded photos to server disk
if (!function_exists('saveBase64Image')) {
    function saveBase64Image($dataUrl, $prefix = 'photo') {
        if (empty($dataUrl)) return null;
        $dataUrl = trim($dataUrl);

        $baseUrl = rtrim(getenv('API_BASE_URL') ?: getenv('APP_URL') ?: 'https://api-citizen.civentral.tech', '/');

        // Automatically normalize dead/stale domain references
        if (strpos($dataUrl, 'https://citizenship.civentral.tech') !== false) {
            $dataUrl = str_replace('https://citizenship.civentral.tech', $baseUrl, $dataUrl);
        }

        if (strpos($dataUrl, 'http://') === 0 || strpos($dataUrl, 'https://') === 0) {
            if (preg_match('#/(?:assets/)?uploads/verifications/([^/?#]+)#', $dataUrl, $m)) {
                return $baseUrl . '/assets/uploads/verifications/' . $m[1];
            }
            return $dataUrl;
        }

        if (strpos($dataUrl, 'assets/') === 0 || strpos($dataUrl, 'uploads/') === 0 || strpos($dataUrl, '/uploads/') === 0 || strpos($dataUrl, '/assets/') === 0) {
            $clean = ltrim($dataUrl, '/');
            if (strpos($clean, 'uploads/') === 0) {
                $clean = 'assets/' . $clean;
            }
            return $baseUrl . '/' . $clean;
        }

        $ext = 'jpg';
        $data = null;

        // Support any base64 Data URI: JPEG, PNG, WebP, GIF, SVG, HEIC, and PDF
        if (preg_match('#^data:(image\/[a-zA-Z0-9\+\-]+|application\/pdf)(?:;[^,]*)?;base64,(.+)$#s', $dataUrl, $m)) {
            $mime = strtolower($m[1]);
            $data = $m[2];
            if (strpos($mime, 'png') !== false) {
                $ext = 'png';
            } elseif (strpos($mime, 'webp') !== false) {
                $ext = 'webp';
            } elseif (strpos($mime, 'gif') !== false) {
                $ext = 'gif';
            } elseif (strpos($mime, 'svg') !== false) {
                $ext = 'svg';
            } elseif (strpos($mime, 'pdf') !== false) {
                $ext = 'pdf';
            } elseif (strpos($mime, 'heic') !== false) {
                $ext = 'heic';
            } else {
                $ext = 'jpg';
            }
        } elseif (preg_match('#^data:[^;]+;base64,(.+)$#s', $dataUrl, $m)) {
            $data = $m[1];
        } elseif (strlen($dataUrl) > 50 && preg_match('/^[a-zA-Z0-9\/+=\s]+$/', $dataUrl)) {
            $data = $dataUrl;
        }

        if ($data !== null) {
            $decoded = base64_decode(preg_replace('/\s+/', '', $data));
            if ($decoded !== false && strlen($decoded) > 0) {
                // Detect extension from magic bytes if not detected or default jpg
                if ($ext === 'jpg') {
                    if (strncmp($decoded, "\x89PNG\r\n\x1a\n", 8) === 0) {
                        $ext = 'png';
                    } elseif (strncmp($decoded, "GIF8", 4) === 0) {
                        $ext = 'gif';
                    } elseif (strncmp($decoded, "RIFF", 4) === 0 && substr($decoded, 8, 4) === "WEBP") {
                        $ext = 'webp';
                    } elseif (strncmp($decoded, "%PDF-", 5) === 0) {
                        $ext = 'pdf';
                    }
                }

                $filename = $prefix . '_' . time() . '_' . substr(md5(uniqid()), 0, 8) . '.' . $ext;

                $targetDirs = [
                    '/var/www/html/assets/uploads/verifications/',
                    __DIR__ . '/../../assets/uploads/verifications/',
                    '/var/www/html/uploads/verifications/',
                    __DIR__ . '/../../uploads/verifications/',
                    'C:/xampp/htdocs/citizen-information-and-engagement-final-try/assets/uploads/verifications/'
                ];

                foreach ($targetDirs as $dir) {
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                        @chmod($dir, 0775);
                    }
                    if (is_dir($dir)) {
                        @file_put_contents($dir . $filename, $decoded);
                    }
                }

                return $baseUrl . '/assets/uploads/verifications/' . $filename;
            }
        }

        return $dataUrl;
    }
}

date_default_timezone_set('Asia/Manila');

try {
    $pdo = getDbConnection();

    // Auto-migrate newly added columns if they don't exist yet
    $verifColumns = [
        'citizen_id_number' => "VARCHAR(30) NULL",
        'photo_1x1_url' => "VARCHAR(500) NULL",
        'signature_photo_url' => "VARCHAR(500) NULL",
        'qr_code_token' => "VARCHAR(255) NULL",
        'qr_code_image_url' => "VARCHAR(500) NULL",
        'admin_action_notes' => "TEXT NULL"
    ];
    foreach ($verifColumns as $col => $colDef) {
        try {
            $checkCol = $pdo->query("SHOW COLUMNS FROM `citizen_verifications` LIKE '$col'")->fetch();
            if (!$checkCol) {
                $pdo->exec("ALTER TABLE `citizen_verifications` ADD COLUMN `$col` $colDef");
            }
        } catch (Exception $e) {}
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Database connection failure: " . $e->getMessage()]);
    exit;
}

// 2. Handle GET: System Health & Status Check
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $countStmt = $pdo->query("SELECT COUNT(*) as total FROM `citizen_verifications`");
        $total = $countStmt->fetchColumn();

        $recentStmt = $pdo->query("SELECT verification_id, citizen_id_number, citizen_user_id, first_name, last_name, verification_status, submitted_at FROM `citizen_verifications` ORDER BY `verification_id` DESC LIMIT 10");
        $recent = $recentStmt->fetchAll();

        echo json_encode([
            'status' => 'success',
            'database' => 'citizen_verification',
            'message' => 'Civentral Citizen Verification API is online and healthy.',
            'total_verifications_stored' => (int)$total,
            'recent_submissions' => $recent
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

// 3. Handle POST: Citizen Verification Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true);

    if (!$data && !empty($rawInput)) {
        $clean = mb_convert_encoding($rawInput, 'UTF-8', 'UTF-8');
        $data = json_decode($clean, true);
    }
    if (!$data && !empty($_POST)) {
        $data = $_POST;
    }

    if (!$data) {
        http_response_code(400);
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid JSON payload received.',
            'debug' => json_last_error_msg()
        ]);
        exit;
    }

    // Extract & sanitize fields
    $firstName     = trim($data['first_name'] ?? '');
    $lastName      = trim($data['last_name'] ?? '');
    $middleName    = trim($data['middle_name'] ?? '') ?: null;
    $suffix        = trim($data['suffix'] ?? '') ?: null;
    $sex           = $data['sex'] ?? 'Male';
    $placeOfBirth  = trim($data['place_of_birth'] ?? '');
    $birthDate     = $data['birth_date'] ?? '2000-01-01';
    $civilStatus   = $data['civil_status'] ?? 'Single';
    $employment    = $data['employment_status'] ?? 'Employed';
    $occupation    = $data['occupation'] ?? 'Other';
    $education     = $data['educational_attainment'] ?? 'College Graduate';
    $district      = $data['district'] ?? 'District 1';
    $barangay      = $data['barangay'] ?? '';
    $streetAddress = trim($data['street_address'] ?? '');
    $yearsResident = intval($data['years_resident'] ?? 1);
    $validIdType   = $data['valid_id_type'] ?? 'PhilSys National ID';
    $validIdNumber = trim($data['valid_id_number'] ?? '');
    $rawIdFront    = $data['id_front_photo_url'] ?? null;
    $rawSelfie     = $data['selfie_photo_url'] ?? null;
    $rawPhoto1x1   = $data['photo_1x1_url'] ?? null;
    $rawSignature  = $data['signature_photo_url'] ?? null;
    $citizenUserId = intval($data['citizen_user_id'] ?? 0);

    if (empty($firstName) || empty($lastName) || empty($barangay) || empty($validIdNumber)) {
        http_response_code(422);
        echo json_encode([
            "success" => false,
            "status"  => "error",
            "message" => "Required fields missing: First Name, Last Name, Barangay, and Valid ID Number are required."
        ]);
        exit;
    }

    $email = !empty($data['email']) ? trim($data['email']) : '';
    $phone = !empty($data['phone']) ? trim($data['phone']) : (!empty($data['mobile_number']) ? trim($data['mobile_number']) : '');

    if (empty($email) && $citizenUserId <= 0) {
        http_response_code(401);
        echo json_encode([
            "success" => false,
            "status"  => "error",
            "message" => "Authentication required. Please log in to your citizen account before verifying your citizenship."
        ]);
        exit;
    }

    try {
        // 1. If email is provided, resolve the real user ID from citizen_users
        if (!empty($email)) {
            $emailStmt = $pdo->prepare("SELECT citizen_user_id FROM citizen_users WHERE email = ? LIMIT 1");
            $emailStmt->execute([$email]);
            $foundUid = $emailStmt->fetchColumn();
            if ($foundUid) {
                $citizenUserId = (int)$foundUid;
            } else {
                // Register user in citizen_users first
                if (empty($phone)) {
                    $phone = '09' . substr(str_shuffle('0123456789'), 0, 9);
                }
                $insUser = $pdo->prepare("INSERT INTO citizen_users (
                    first_name, middle_name, last_name, suffix, email, mobile_number, status, registry_completed
                ) VALUES (?, ?, ?, ?, ?, ?, 'Active', 0)");
                $insUser->execute([$firstName, $middleName, $lastName, $suffix, $email, $phone]);
                $citizenUserId = (int)$pdo->lastInsertId();
            }
        } elseif ($citizenUserId > 0) {
            // Ensure user exists in citizen_users if citizenUserId > 0
            $userCheck = $pdo->prepare("SELECT citizen_user_id FROM citizen_users WHERE citizen_user_id = ?");
            $userCheck->execute([$citizenUserId]);
            if (!$userCheck->fetch()) {
                $fallbackEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $firstName . '.' . $lastName)) . '_' . $citizenUserId . '@citizen.local';
                $fallbackPhone = '09' . str_pad($citizenUserId, 9, '0', STR_PAD_LEFT);

                $emailCheck = $pdo->prepare("SELECT citizen_user_id FROM citizen_users WHERE email = ?");
                $emailCheck->execute([$fallbackEmail]);
                if ($emailCheck->fetch()) {
                    $fallbackEmail = 'user_' . $citizenUserId . '_' . time() . '@citizen.local';
                }

                $phoneCheck = $pdo->prepare("SELECT citizen_user_id FROM citizen_users WHERE mobile_number = ?");
                $phoneCheck->execute([$fallbackPhone]);
                if ($phoneCheck->fetch()) {
                    $fallbackPhone = '09' . substr(str_shuffle('0123456789'), 0, 9);
                }

                $insUser = $pdo->prepare("INSERT INTO citizen_users (
                    citizen_user_id, first_name, middle_name, last_name, suffix, email, mobile_number, status, registry_completed
                ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Active', 0)");
                $insUser->execute([
                    $citizenUserId,
                    $firstName,
                    $middleName,
                    $lastName,
                    $suffix,
                    $fallbackEmail,
                    $fallbackPhone
                ]);
            }
        } else {
            // Find user by name or create a new user entry
            $findUser = $pdo->prepare("SELECT citizen_user_id FROM citizen_users WHERE first_name = ? AND last_name = ? LIMIT 1");
            $findUser->execute([$firstName, $lastName]);
            $existing = $findUser->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $citizenUserId = (int)$existing['citizen_user_id'];
            } else {
                $fallbackEmail = strtolower(preg_replace('/[^a-z0-9]/', '', $firstName . '.' . $lastName)) . '_' . time() . '@citizen.local';
                $fallbackPhone = !empty($phone) ? $phone : ('09' . substr(str_shuffle('0123456789'), 0, 9));
                $insUser = $pdo->prepare("INSERT INTO citizen_users (
                    first_name, middle_name, last_name, suffix, email, mobile_number, status, registry_completed
                ) VALUES (?, ?, ?, ?, ?, ?, 'Active', 0)");
                $insUser->execute([$firstName, $middleName, $lastName, $suffix, $fallbackEmail, $fallbackPhone]);
                $citizenUserId = (int)$pdo->lastInsertId();
            }
        }

        // Process and save photos & signatures
        $idFrontSavedPath   = saveBase64Image($rawIdFront, 'id_front');
        $selfieSavedPath    = saveBase64Image($rawSelfie, 'selfie');
        $photo1x1SavedPath  = saveBase64Image($rawPhoto1x1, 'photo_1x1');
        $signatureSavedPath = saveBase64Image($rawSignature, 'signature');

        // Check for ANY active (non-archived) Pending, Under_Review, Approved, or Returned application for this citizen_user_id
        $colsStmt = $pdo->query("SHOW COLUMNS FROM citizen_verifications");
        $existingCols = $colsStmt ? $colsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
        $activeFilter = '';
        if (in_array('is_archived', $existingCols, true)) {
            $activeFilter .= " AND COALESCE(is_archived, 0) = 0";
        }
        if (in_array('citizen_status', $existingCols, true)) {
            $activeFilter .= " AND COALESCE(citizen_status, '') != 'Archived'";
        }

        $dupCheckStmt = $pdo->prepare("SELECT verification_id, verification_status, id_front_photo_url, selfie_photo_url, photo_1x1_url, signature_photo_url 
            FROM citizen_verifications 
            WHERE citizen_user_id = ? {$activeFilter}
              AND verification_status IN ('Pending', 'Under_Review', 'Approved', 'Returned_For_Correction')
            ORDER BY FIELD(verification_status, 'Approved', 'Pending', 'Under_Review', 'Returned_For_Correction'), verification_id DESC LIMIT 1");
        $dupCheckStmt->execute([$citizenUserId]);
        $existingRecord = $dupCheckStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingRecord) {
            $curStatus = $existingRecord['verification_status'];

            // 1. Pending or Under_Review: Reject duplicate submission with 409 Conflict
            if ($curStatus === 'Pending' || $curStatus === 'Under_Review') {
                http_response_code(409);
                echo json_encode([
                    "success"             => false,
                    "status"              => "error",
                    "message"             => "You already have an active application under review.",
                    "verification_status" => $curStatus,
                    "verification_id"     => (int)$existingRecord['verification_id']
                ]);
                exit;
            }

            // 2. Approved: Citizen is already registered
            if ($curStatus === 'Approved') {
                http_response_code(409);
                echo json_encode([
                    "success"             => false,
                    "status"              => "error",
                    "message"             => "Citizen is already verified and registered.",
                    "verification_status" => "Approved",
                    "verification_id"     => (int)$existingRecord['verification_id']
                ]);
                exit;
            }

            // 3. Returned_For_Correction: UPDATE existing record instead of inserting a duplicate row!
            if ($curStatus === 'Returned_For_Correction') {
                $finalIdFront   = $idFrontSavedPath ?: $existingRecord['id_front_photo_url'];
                $finalSelfie    = $selfieSavedPath ?: $existingRecord['selfie_photo_url'];
                $finalPhoto1x1  = $photo1x1SavedPath ?: $existingRecord['photo_1x1_url'];
                $finalSignature = $signatureSavedPath ?: $existingRecord['signature_photo_url'];

                $updateStmt = $pdo->prepare("UPDATE citizen_verifications SET
                    first_name = :first_name,
                    middle_name = :middle_name,
                    last_name = :last_name,
                    suffix = :suffix,
                    sex = :sex,
                    place_of_birth = :place_of_birth,
                    birth_date = :birth_date,
                    civil_status = :civil_status,
                    employment_status = :employment_status,
                    occupation = :occupation,
                    educational_attainment = :educational_attainment,
                    district = :district,
                    barangay = :barangay,
                    street_address = :street_address,
                    years_resident = :years_resident,
                    valid_id_type = :valid_id_type,
                    valid_id_number = :valid_id_number,
                    id_front_photo_url = :id_front_photo_url,
                    selfie_photo_url = :selfie_photo_url,
                    photo_1x1_url = :photo_1x1_url,
                    signature_photo_url = :signature_photo_url,
                    verification_status = 'Pending',
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[Resubmitted by Applicant at ', NOW(), ']'),
                    submitted_at = NOW(),
                    updated_at = NOW()
                    WHERE verification_id = :verification_id");

                $updateStmt->execute([
                    ':first_name'             => $firstName,
                    ':middle_name'            => $middleName,
                    ':last_name'              => $lastName,
                    ':suffix'                 => $suffix,
                    ':sex'                    => $sex,
                    ':place_of_birth'         => $placeOfBirth,
                    ':birth_date'             => $birthDate,
                    ':civil_status'           => $civilStatus,
                    ':employment_status'      => $employment,
                    ':occupation'             => $occupation,
                    ':educational_attainment' => $education,
                    ':district'               => $district,
                    ':barangay'               => $barangay,
                    ':street_address'         => $streetAddress,
                    ':years_resident'         => $yearsResident,
                    ':valid_id_type'          => $validIdType,
                    ':valid_id_number'        => $validIdNumber,
                    ':id_front_photo_url'     => $finalIdFront,
                    ':selfie_photo_url'       => $finalSelfie,
                    ':photo_1x1_url'          => $finalPhoto1x1,
                    ':signature_photo_url'    => $finalSignature,
                    ':verification_id'        => $existingRecord['verification_id']
                ]);

                http_response_code(200);
                echo json_encode([
                    "success"             => true,
                    "status"              => "success",
                    "message"             => "Application corrections submitted successfully and is now pending review.",
                    "verification_id"     => (int)$existingRecord['verification_id'],
                    "verification_status" => "Pending",
                    "reference_number"    => 'VER-' . str_pad($existingRecord['verification_id'], 4, '0', STR_PAD_LEFT),
                    "is_resubmission"     => true,
                    "id_front_saved"      => !empty($finalIdFront),
                    "selfie_saved"        => !empty($finalSelfie),
                    "photo_1x1_saved"     => !empty($finalPhoto1x1),
                    "signature_saved"     => !empty($finalSignature)
                ]);
                exit;
            }
        }

        // 4. Fresh Application: Insert new row into citizen_verifications
        $stmt = $pdo->prepare("INSERT INTO citizen_verifications (
            citizen_user_id, first_name, middle_name, last_name, suffix, sex,
            place_of_birth, birth_date, civil_status, employment_status, occupation,
            educational_attainment, district, barangay, street_address, years_resident,
            valid_id_type, valid_id_number, id_front_photo_url, selfie_photo_url,
            photo_1x1_url, signature_photo_url, verification_status, submitted_at, updated_at
        ) VALUES (
            :citizen_user_id, :first_name, :middle_name, :last_name, :suffix, :sex,
            :place_of_birth, :birth_date, :civil_status, :employment_status, :occupation,
            :educational_attainment, :district, :barangay, :street_address, :years_resident,
            :valid_id_type, :valid_id_number, :id_front_photo_url, :selfie_photo_url,
            :photo_1x1_url, :signature_photo_url, 'Pending', :submitted_at, :submitted_at
        )");

        $stmt->execute([
            ':citizen_user_id'         => $citizenUserId,
            ':first_name'              => $firstName,
            ':middle_name'             => $middleName,
            ':last_name'               => $lastName,
            ':suffix'                  => $suffix,
            ':sex'                     => $sex,
            ':place_of_birth'          => $placeOfBirth,
            ':birth_date'              => $birthDate,
            ':civil_status'            => $civilStatus,
            ':employment_status'       => $employment,
            ':occupation'              => $occupation,
            ':educational_attainment'  => $education,
            ':district'                => $district,
            ':barangay'                => $barangay,
            ':street_address'          => $streetAddress,
            ':years_resident'          => $yearsResident,
            ':valid_id_type'           => $validIdType,
            ':valid_id_number'         => $validIdNumber,
            ':id_front_photo_url'      => $idFrontSavedPath,
            ':selfie_photo_url'        => $selfieSavedPath,
            ':photo_1x1_url'           => $photo1x1SavedPath,
            ':signature_photo_url'     => $signatureSavedPath,
            ':submitted_at'            => date('Y-m-d H:i:s'),
        ]);

        $verificationId = (int)$pdo->lastInsertId();

        // Check for duplicate valid_id_number
        $dupStmt = $pdo->prepare("SELECT COUNT(*) FROM citizen_verifications WHERE valid_id_number = :id_num AND verification_id != :curr_id");
        $dupStmt->execute([
            ':id_num' => $validIdNumber,
            ':curr_id' => $verificationId
        ]);
        $dupCount = (int)$dupStmt->fetchColumn();

        if ($dupCount > 0) {
            $updateDup = $pdo->prepare("UPDATE citizen_verifications SET is_duplicate = 1, duplicate_notes = :notes WHERE verification_id = :id");
            $updateDup->execute([
                ':notes' => "Potential duplicate ID number matched {$dupCount} other verification record(s).",
                ':id' => $verificationId
            ]);
        }

        http_response_code(200);
        echo json_encode([
            "success"             => true,
            "status"              => "success",
            "message"             => "Citizen verification submitted successfully and is under review.",
            "verification_id"     => $verificationId,
            "verification_status" => "Pending",
            "reference_number"    => 'VER-' . str_pad($verificationId, 4, '0', STR_PAD_LEFT),
            "id_front_saved"      => !empty($idFrontSavedPath),
            "selfie_saved"        => !empty($selfieSavedPath),
            "photo_1x1_saved"     => !empty($photo1x1SavedPath),
            "signature_saved"     => !empty($signatureSavedPath)
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "status"  => "error",
            "message" => "Database insertion error: " . $e->getMessage()
        ]);
        exit;
    }
}
