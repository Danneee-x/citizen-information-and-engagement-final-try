<?php
/**
 * Civentral Admin API - Bulk Citizen Actions
 * Endpoint: POST /api/admin/bulk-citizens.php
 * Handles: mark_validation, change_status, assign_household, archive, unarchive, permanent_delete, edit_citizen
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

require_once __DIR__ . '/../../config/database.php';

$raw = file_get_contents('php://input');
$input = json_decode($raw, true) ?? [];
if (empty($input) && !empty($_POST)) {
    $input = $_POST;
}

$action = trim($input['action'] ?? '');
$citizenIds = $input['citizen_ids'] ?? ($input['ids'] ?? []);
if (empty($citizenIds) && !empty($input['verification_id'])) {
    $citizenIds = [$input['verification_id']];
}
if (empty($citizenIds) && !empty($input['citizen_id'])) {
    $citizenIds = [$input['citizen_id']];
}

if (empty($citizenIds) || !is_array($citizenIds)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'No citizen IDs provided.']);
    exit;
}

try {
    $pdo = getDbConnection();

    // Ensure helper columns exist in citizen_verifications
    $checkCols = $pdo->query("SHOW COLUMNS FROM citizen_verifications")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('household_id', $checkCols)) {
        $pdo->exec("ALTER TABLE citizen_verifications ADD COLUMN `household_id` VARCHAR(50) NULL");
    }
    if (!in_array('citizen_status', $checkCols)) {
        $pdo->exec("ALTER TABLE citizen_verifications ADD COLUMN `citizen_status` VARCHAR(50) DEFAULT 'Active'");
    }
    if (!in_array('is_archived', $checkCols)) {
        $pdo->exec("ALTER TABLE citizen_verifications ADD COLUMN `is_archived` TINYINT(1) DEFAULT 0");
    }
    if (!in_array('admin_action_notes', $checkCols)) {
        $pdo->exec("ALTER TABLE citizen_verifications ADD COLUMN `admin_action_notes` TEXT NULL");
    }

    $resolveVid = static function ($id): int {
        if (is_numeric($id)) {
            return (int)$id;
        }
        if (is_string($id) && preg_match('/^CAL-\d{4}-(\d+)$/i', trim($id), $m)) {
            return (int)$m[1];
        }
        return 0;
    };

    $collectCitizenUserIds = function (array $ids) use ($pdo, $resolveVid): array {
        $findUidStmt = $pdo->prepare("SELECT DISTINCT citizen_user_id FROM citizen_verifications WHERE (citizen_id_number = :cid OR verification_id = :vid) AND citizen_user_id IS NOT NULL");
        $uids = [];
        foreach ($ids as $id) {
            $findUidStmt->execute([':cid' => (string)$id, ':vid' => $resolveVid($id)]);
            foreach ($findUidStmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                if ((int)$uid > 0) {
                    $uids[(int)$uid] = true;
                }
            }
        }
        return array_keys($uids);
    };

    $syncRegistryCompleted = function (array $userIds) use ($pdo): void {
        if (empty($userIds)) {
            return;
        }
        try {
            $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM citizen_verifications WHERE citizen_user_id = ? AND verification_status = 'Approved' AND COALESCE(is_archived, 0) = 0 AND COALESCE(citizen_status, '') != 'Archived'");
            $updUserStmt = $pdo->prepare("UPDATE citizen_users SET registry_completed = ?, updated_at = NOW() WHERE citizen_user_id = ?");
            foreach ($userIds as $uid) {
                $chkStmt->execute([$uid]);
                $hasActiveApproved = ((int)$chkStmt->fetchColumn() > 0) ? 1 : 0;
                $updUserStmt->execute([$hasActiveApproved, $uid]);
            }
        } catch (Exception $e) {
            // Best-effort sync with citizen_users
        }
    };

    $affected = 0;

    switch ($action) {
        case 'mark_validation':
            $stmt = $pdo->prepare("
                UPDATE citizen_verifications 
                SET citizen_status = 'Pending Validation',
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Marked for re-validation by staff.')
                WHERE citizen_id_number = :cid OR verification_id = :vid
            ");
            foreach ($citizenIds as $id) {
                $stmt->execute([':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                $affected += $stmt->rowCount();
            }
            $msg = count($citizenIds) . " citizen(s) marked for validation.";
            break;

        case 'change_status':
            $newStatus = trim($input['status'] ?? 'Active');
            $validStatuses = ['Active', 'Inactive', 'Senior Citizen', 'Pending Validation', 'Deceased', 'Transferred Out'];
            if (!in_array($newStatus, $validStatuses)) {
                $newStatus = 'Active';
            }

            $stmt = $pdo->prepare("
                UPDATE citizen_verifications 
                SET citizen_status = :status,
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Status changed to ', :status_note, ' by staff.')
                WHERE citizen_id_number = :cid OR verification_id = :vid
            ");
            foreach ($citizenIds as $id) {
                $stmt->execute([':status' => $newStatus, ':status_note' => $newStatus, ':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                $affected += $stmt->rowCount();
            }
            $msg = "Status changed to '{$newStatus}' for " . count($citizenIds) . " citizen(s).";
            break;

        case 'assign_household':
            $householdId = trim($input['household_id'] ?? '');
            if (empty($householdId)) {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'Household ID is required.']);
                exit;
            }

            $stmt = $pdo->prepare("
                UPDATE citizen_verifications 
                SET household_id = :hh,
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Linked to household ', :hh_note, ' by staff.')
                WHERE citizen_id_number = :cid OR verification_id = :vid
            ");
            foreach ($citizenIds as $id) {
                $stmt->execute([':hh' => $householdId, ':hh_note' => $householdId, ':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                $affected += $stmt->rowCount();
            }
            $msg = count($citizenIds) . " citizen(s) linked to household {$householdId}.";
            break;

        case 'archive':
            $reason = trim($input['reason'] ?? 'Archived by administrator.');
            $syncUserIds = $collectCitizenUserIds($citizenIds);
            $stmt = $pdo->prepare("
                UPDATE citizen_verifications 
                SET is_archived = 1,
                    citizen_status = 'Archived',
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Archived: ', :reason)
                WHERE citizen_id_number = :cid OR verification_id = :vid
            ");
            foreach ($citizenIds as $id) {
                $stmt->execute([':reason' => $reason, ':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                $affected += $stmt->rowCount();
            }
            $syncRegistryCompleted($syncUserIds);
            $msg = count($citizenIds) . " citizen record(s) archived successfully.";
            break;

        case 'unarchive':
            $syncUserIds = $collectCitizenUserIds($citizenIds);
            $stmt = $pdo->prepare("
                UPDATE citizen_verifications 
                SET is_archived = 0,
                    citizen_status = CASE 
                        WHEN birth_date IS NOT NULL AND birth_date > '1900-01-01' AND TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) >= 60 THEN 'Senior Citizen'
                        ELSE 'Active'
                    END,
                    verification_status = CASE 
                        WHEN verification_status = 'Superseded' THEN 'Pending'
                        ELSE verification_status
                    END,
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Unarchived and restored by administrator.')
                WHERE (citizen_id_number = :cid OR verification_id = :vid)
                  AND (COALESCE(is_archived, 0) = 1 OR citizen_status = 'Archived')
            ");
            foreach ($citizenIds as $id) {
                $stmt->execute([':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                $affected += $stmt->rowCount();
            }
            $syncRegistryCompleted($syncUserIds);
            $msg = "{$affected} citizen record(s) unarchived and restored successfully.";
            break;

        case 'permanent_delete':
            $pdo->beginTransaction();
            try {
                $findStmt = $pdo->prepare("
                    SELECT verification_id, citizen_user_id
                    FROM citizen_verifications
                    WHERE (citizen_id_number = :cid OR verification_id = :vid)
                      AND (COALESCE(is_archived, 0) = 1 OR citizen_status = 'Archived')
                ");
                $delVerifStmt = $pdo->prepare("DELETE FROM citizen_verifications WHERE verification_id = :vid");

                $deletedVids = [];
                $affectedUserIds = [];

                foreach ($citizenIds as $id) {
                    $findStmt->execute([':cid' => (string)$id, ':vid' => $resolveVid($id)]);
                    $matches = $findStmt->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($matches as $m) {
                        $vid = (int)$m['verification_id'];
                        if (!in_array($vid, $deletedVids, true)) {
                            $deletedVids[] = $vid;
                            if (!empty($m['citizen_user_id'])) {
                                $affectedUserIds[] = (int)$m['citizen_user_id'];
                            }
                        }
                    }
                }

                if (!empty($deletedVids)) {
                    // Clean up duplicate_flags references if table exists
                    try {
                        $delDupStmt = $pdo->prepare("DELETE FROM duplicate_flags WHERE verification_id_a = :vid_a OR verification_id_b = :vid_b");
                        foreach ($deletedVids as $vid) {
                            $delDupStmt->execute([':vid_a' => $vid, ':vid_b' => $vid]);
                        }
                    } catch (Throwable $dupEx) {
                        // duplicate_flags may not exist in all environments
                    }

                    foreach ($deletedVids as $vid) {
                        $delVerifStmt->execute([':vid' => $vid]);
                        $affected += $delVerifStmt->rowCount();
                    }

                    // Reset citizen_users.registry_completed if user no longer has an approved verification
                    if (!empty($affectedUserIds)) {
                        try {
                            $checkUserStmt = $pdo->prepare("SELECT COUNT(*) FROM citizen_verifications WHERE citizen_user_id = :uid AND verification_status = 'Approved' AND COALESCE(is_archived, 0) = 0");
                            $resetUserStmt = $pdo->prepare("UPDATE citizen_users SET registry_completed = 0, updated_at = NOW() WHERE citizen_user_id = :uid");
                            foreach (array_unique($affectedUserIds) as $uid) {
                                $checkUserStmt->execute([':uid' => $uid]);
                                if ((int)$checkUserStmt->fetchColumn() === 0) {
                                    $resetUserStmt->execute([':uid' => $uid]);
                                }
                            }
                        } catch (Throwable $userEx) {
                            // citizen_users sync is best-effort
                        }
                    }
                }

                $pdo->commit();
            } catch (Throwable $txEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $txEx;
            }
            $msg = "{$affected} archived citizen record(s) permanently deleted.";
            break;

        case 'edit_citizen':
            $targetId = $citizenIds[0];
            $vid = $resolveVid($targetId);

            $firstName = trim($input['first_name'] ?? '');
            $lastName  = trim($input['last_name'] ?? '');
            if ($firstName === '' || $lastName === '') {
                http_response_code(400);
                echo json_encode(['status' => 'error', 'message' => 'First name and last name are required.']);
                exit;
            }

            $middleName       = trim($input['middle_name'] ?? '');
            $suffix           = trim($input['suffix'] ?? '');
            $sex              = trim($input['sex'] ?? 'Male');
            $civilStatus      = trim($input['civil_status'] ?? 'Single');
            $employmentStatus = trim($input['employment_status'] ?? '');
            $occupation       = trim($input['occupation'] ?? '');
            $district         = trim($input['district'] ?? 'District 1');
            $barangay         = trim($input['barangay'] ?? '');
            $streetAddress    = trim($input['street_address'] ?? '');
            $householdId      = strtoupper(trim($input['household_id'] ?? ''));
            $citizenStatus    = trim($input['citizen_status'] ?? 'Active');
            $validStatuses    = ['Active', 'Inactive', 'Senior Citizen', 'Pending Validation', 'Deceased', 'Transferred Out'];
            if (!in_array($citizenStatus, $validStatuses, true)) {
                $citizenStatus = 'Active';
            }

            $findStmt = $pdo->prepare("SELECT verification_id, citizen_user_id FROM citizen_verifications WHERE citizen_id_number = :cid OR verification_id = :vid LIMIT 1");
            $findStmt->execute([':cid' => (string)$targetId, ':vid' => $vid]);
            $existing = $findStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                http_response_code(404);
                echo json_encode(['status' => 'error', 'message' => 'Citizen record not found.']);
                exit;
            }

            $realVid = (int)$existing['verification_id'];
            $editSummary = trim($input['edit_note'] ?? "Updated profile details ({$lastName}, {$firstName}; {$barangay}; Status: {$citizenStatus})");

            $updStmt = $pdo->prepare("
                UPDATE citizen_verifications
                SET first_name = :first_name,
                    middle_name = :middle_name,
                    last_name = :last_name,
                    suffix = :suffix,
                    sex = :sex,
                    civil_status = :civil_status,
                    employment_status = COALESCE(NULLIF(:employment_status, ''), employment_status),
                    occupation = COALESCE(NULLIF(:occupation, ''), occupation),
                    district = :district,
                    barangay = :barangay,
                    street_address = :street_address,
                    household_id = NULLIF(:household_id, ''),
                    citizen_status = :citizen_status,
                    admin_action_notes = CONCAT(COALESCE(admin_action_notes, ''), '\n[', NOW(), '] Profile Edited: ', :edit_note)
                WHERE verification_id = :vid
            ");
            $updStmt->execute([
                ':first_name'        => $firstName,
                ':middle_name'       => $middleName !== '' ? $middleName : null,
                ':last_name'         => $lastName,
                ':suffix'            => $suffix !== '' ? $suffix : null,
                ':sex'               => $sex,
                ':civil_status'      => $civilStatus,
                ':employment_status' => $employmentStatus,
                ':occupation'        => $occupation,
                ':district'          => $district,
                ':barangay'          => $barangay,
                ':street_address'    => $streetAddress,
                ':household_id'      => $householdId,
                ':citizen_status'    => $citizenStatus,
                ':edit_note'         => $editSummary,
                ':vid'               => $realVid,
            ]);
            $affected = $updStmt->rowCount();

            if (!empty($existing['citizen_user_id'])) {
                try {
                    $uStmt = $pdo->prepare("UPDATE citizen_users SET first_name = :fn, last_name = :ln, updated_at = NOW() WHERE citizen_user_id = :uid");
                    $uStmt->execute([':fn' => $firstName, ':ln' => $lastName, ':uid' => (int)$existing['citizen_user_id']]);
                } catch (Throwable $ue) {}
            }

            $msg = "Updated citizen record for {$firstName} {$lastName}.";
            break;

        default:
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => "Unknown action '{$action}'."]);
            exit;
    }

    echo json_encode([
        'status' => 'success',
        'message' => $msg,
        'action' => $action,
        'affected_count' => $affected,
        'total_selected' => count($citizenIds)
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
