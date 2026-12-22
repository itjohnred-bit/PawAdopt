<?php
require_once __DIR__ . '/../includes/functions.php';
startSession();
requireRole('ADMIN');

$db     = Database::getInstance();
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$user   = getCurrentUser();
require_once __DIR__ . '/../includes/functions_audit.php';
$pdo = Database::getInstance()->getConnection(); 

startSession();
requireRole('ADMIN');

switch ($action) {

    // ─── User management ──────────────────────────────────────────
    case 'users':
        $search = trim($_GET['search'] ?? '');
        $role   = $_GET['role'] ?? '';
        $where  = []; $params = [];
        if ($search) { $where[] = '(username LIKE ? OR email LIKE ?)'; $params[] = "%$search%"; $params[] = "%$search%"; }
        if ($role)   { $where[] = 'role = ?'; $params[] = $role; }
        $whereStr = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $users = $db->fetchAll("SELECT user_id, role, username, email, is_active, created_at FROM users $whereStr ORDER BY created_at DESC", $params);
        jsonSuccess($users);
        break;

    case 'toggle_user':
        $userId = (int)($_POST['user_id'] ?? 0);
        if (!$userId) { jsonError('User ID required.'); break; }
        
        $targetUser = $db->fetch("SELECT username, is_active FROM users WHERE user_id = ?", [$userId]);
        if (!$targetUser) { jsonError('User not found.'); break; }
        
        // Fix: Explicitly set new status
        $newActiveStatus = $targetUser['is_active'] ? 0 : 1;
        $db->execute("UPDATE users SET is_active = ? WHERE user_id = ?", [$newActiveStatus, $userId]);
        
        if (function_exists('log_action')) {
            $statusLabel = $newActiveStatus ? 'ACTIVATED' : 'DEACTIVATED';
            log_action(
                $user['user_id'], 
                'toggle_user', 
                "Admin changed status of user '{$targetUser['username']}' (ID: {$userId}) to {$statusLabel}"
            );
        }

        jsonSuccess([], 'User status updated.');
        break;

    case 'delete_user':
        $userId = (int)($_POST['user_id'] ?? 0);
        if (!$userId || $userId === $user['user_id']) { jsonError('Cannot delete this user.'); break; }
        
        $targetUser = $db->fetch("SELECT username FROM users WHERE user_id = ?", [$userId]);
        if (!$targetUser) { jsonError('User not found.'); break; }

        $db->execute("DELETE FROM users WHERE user_id = ?", [$userId]);

        if (function_exists('log_action')) {
            log_action(
                $user['user_id'], 
                'delete_user', 
                "Admin permanently deleted user account: '{$targetUser['username']}' (ID: {$userId})"
            );
        }

        jsonSuccess([], 'User deleted.');
        break;

    // ─── Shelter verifications ─────────────────────────────────────
    case 'shelters':
        $status = $_GET['status'] ?? '';
        $where  = $status ? 'WHERE sv.status = ?' : '';
        $params = $status ? [$status] : [];
        $shelters = $db->fetchAll(
            "SELECT sv.*, sp.shelter_name, sp.city, sp.phone, sp.is_verified, u.email, u.username
             FROM shelter_verifications sv
             JOIN shelter_profiles sp ON sv.shelter_id = sp.shelter_id
             JOIN users u ON sv.shelter_id = u.user_id
             $where
             ORDER BY sv.submitted_at DESC",
            $params
        );
        jsonSuccess($shelters);
        break;

    case 'verify_shelter':
        $shelId  = (int)($_POST['shelter_id'] ?? 0);
        $status  = $_POST['status'] ?? '';
        $note    = trim($_POST['note'] ?? '');
        if (!$shelId || !in_array($status, ['APPROVED','REJECTED'])) { jsonError('Invalid parameters.'); break; }

        $shelter = $db->fetch("SELECT shelter_name FROM shelter_profiles WHERE shelter_id = ?", [$shelId]);

        $db->execute(
            "UPDATE shelter_verifications SET status = ?, remarks = ?, updated_at = NOW() WHERE shelter_id = ?",
            [$status, $note, $shelId]
        );

        $verified = ($status === 'APPROVED') ? 1 : 0;
        $db->execute("UPDATE shelter_profiles SET is_verified = ? WHERE shelter_id = ?", [$verified, $shelId]);

        // Keep the login gate in sync: an approved shelter/veterinary account
        // may sign in; a rejected one stays locked out. (Self-contained column
        // check — pa_table_columns lives in api/auth.php, not loaded here.)
        try {
            $hasApprovalCol = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'approval_status'")->fetch();
        } catch (Throwable $colErr) {
            $hasApprovalCol = false;
        }
        if ($hasApprovalCol) {
            $db->execute(
                "UPDATE users SET approval_status = ? WHERE user_id = ? AND role IN ('SHELTER','VETERINARY')",
                [$status, $shelId]
            );
        }

        $msg = $status === 'APPROVED'
            ? 'Your shelter has been verified! You can now post pet listings. 🎉'
            : 'Your shelter verification was not approved. Note: ' . $note;

        if (function_exists('createNotification')) {
            createNotification($shelId, 'SHELTER_VERIFIED', 'Shelter Verification Update', $msg, APP_URL . '/pages/shelter/profile.php');
        }

        if (function_exists('log_action')) {
            $shelterName = $shelter['shelter_name'] ?? 'Unknown Shelter';
            log_action(
                $user['user_id'], 
                'verify_shelter', 
                "Admin updated verification for '{$shelterName}' (ID: {$shelId}) to status: {$status}. Note: " . ($note ?: 'None')
            );
        }

        jsonSuccess([], "Shelter $status.");
        break;

    // ─── Veterinary / shelter approval queue ──────────────
    case 'pending_count':
        $c = 0;
        try {
            $hasCol = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'approval_status'")->fetch();
            if ($hasCol) {
                $row = $db->fetch("SELECT COUNT(*) AS c FROM users WHERE approval_status = 'PENDING'");
                $c = (int)($row['c'] ?? 0);
            }
        } catch (Throwable $e) { $c = 0; }
        jsonSuccess(['count' => $c]);
        break;

    // approve_user — lets an admin approve / reject a veterinary or shelter
    // account so it can sign in. Writes users.approval_status (the login gate),
    // shelter_profiles.is_verified, the legacy shelter_verifications row,
    // a notification for the applicant and an audit entry.
    case 'approve_user':
        $targetId = (int)($_POST['user_id'] ?? 0);
        $status   = strtoupper(trim((string)($_POST['status'] ?? '')));
        $note     = trim((string)($_POST['note'] ?? ''));
        if (!$targetId || !in_array($status, ['APPROVED', 'REJECTED', 'PENDING'], true)) {
            jsonError('Invalid parameters.');
        }
        $target = $db->fetch("SELECT user_id, role, username, email FROM users WHERE user_id = ?", [$targetId]);
        if (!$target) { jsonError('User not found.'); }
        if (!in_array($target['role'], ['SHELTER', 'VETERINARY'], true)) {
            jsonError('Only veterinary or shelter accounts require approval.');
        }

        $hasCol = false;
        try {
            $hasCol = (bool)$pdo->query("SHOW COLUMNS FROM `users` LIKE 'approval_status'")->fetch();
        } catch (Throwable $e) { $hasCol = false; }
        if (!$hasCol) {
            jsonError('Run sql/vet_approval.sql first: users.approval_status is missing.', 500);
        }

        $db->execute("UPDATE users SET approval_status = ? WHERE user_id = ?", [$status, $targetId]);
        $db->execute("UPDATE shelter_profiles SET is_verified = ? WHERE shelter_id = ?",
                     [$status === 'APPROVED' ? 1 : 0, $targetId]);

        $verif = $db->fetch("SELECT verification_id FROM shelter_verifications WHERE shelter_id = ?", [$targetId]);
        if ($verif) {
            $db->execute("UPDATE shelter_verifications SET status = ?, remarks = ?, updated_at = NOW() WHERE shelter_id = ?",
                         [$status, $note !== '' ? $note : null, $targetId]);
        } else {
            $db->execute("INSERT INTO shelter_verifications (shelter_id, status, remarks) VALUES (?, ?, ?)",
                         [$targetId, $status, $note !== '' ? $note : null]);
        }

        $msg = $status === 'APPROVED'
            ? 'Your account has been approved. You can now sign in.'
            : ($status === 'REJECTED'
                ? 'Your account application was not approved.' . ($note !== '' ? ' Note: ' . $note : '')
                : 'Your account was set back to pending review.');
        if (function_exists('createNotification')) {
            createNotification($targetId, 'ACCOUNT_APPROVAL', 'Account Approval Update', $msg, APP_URL . '/login.php');
        }
        if (function_exists('log_action')) {
            log_action($user['user_id'], 'approve_user',
                "Admin set approval_status={$status} for '{$target['username']}' (ID: {$targetId}). Note: " . ($note ?: 'None'));
        }

        jsonSuccess(['approval_status' => $status], "Account {$status}.");
        break;

    // ─── Pet moderation ───────────────────────────────────────────
    case 'all_pets':
        $status = $_GET['status'] ?? '';
        $where  = $status ? 'WHERE p.status = ?' : '';
        $params = $status ? [$status] : [];
        $pets = $db->fetchAll(
            "SELECT p.*, sp.shelter_name,
             (SELECT pp.photo_url FROM pet_photos pp WHERE pp.pet_id = p.pet_id ORDER BY pp.is_primary DESC, pp.photo_id ASC LIMIT 1) as primary_photo
             FROM pets p JOIN shelter_profiles sp ON p.shelter_id = sp.shelter_id
             $where ORDER BY p.created_at DESC",
            $params
        );
        
        if (function_exists('formatAge')) {
            foreach ($pets as &$p) {
                $p['photo_url'] = $p['primary_photo'] ? APP_URL . '/' . $p['primary_photo'] : APP_URL . '/assets/images/pet-placeholder.png';
                $p['age_display'] = formatAge($p['age_months']);
            }
        }
        jsonSuccess($pets);
        break;

    case 'remove_pet':
        $petId = (int)($_POST['pet_id'] ?? 0);
        if (!$petId) { jsonError('Pet ID required.'); break; }
        
        $pet = $db->fetch("SELECT name FROM pets WHERE pet_id = ?", [$petId]);
        $db->execute("UPDATE pets SET status = 'Removed' WHERE pet_id = ?", [$petId]);

        if (function_exists('log_action')) {
            $petName = $pet['name'] ?? 'Unknown Pet';
            log_action(
                $user['user_id'], 
                'remove_pet', 
                "Admin forcefully changed status of pet listing '{$petName}' (ID: {$petId}) to 'Removed'"
            );
        }

        jsonSuccess([], 'Pet removed.');
        break;

    // ─── Reports & analytics ──────────────────────────────────────
    case 'reports':
        $stats = [
            'total_users'     => $db->fetch("SELECT COUNT(*) as c FROM users")['c'] ?? 0,
            'total_adopters'  => $db->fetch("SELECT COUNT(*) as c FROM users WHERE role='ADOPTER'")['c'] ?? 0,
            'total_shelters'  => $db->fetch("SELECT COUNT(*) as c FROM users WHERE role='SHELTER'")['c'] ?? 0,
            'total_pets'      => $db->fetch("SELECT COUNT(*) as c FROM pets WHERE status != 'Removed'")['c'] ?? 0,
            'available_pets'  => $db->fetch("SELECT COUNT(*) as c FROM pets WHERE status='Available'")['c'] ?? 0,
            'adopted_pets'    => $db->fetch("SELECT COUNT(*) as c FROM pets WHERE status='Adopted'")['c'] ?? 0,
            'total_apps'      => $db->fetch("SELECT COUNT(*) as c FROM adoption_applications")['c'] ?? 0,
            'approved_apps'   => $db->fetch("SELECT COUNT(*) as c FROM adoption_applications WHERE status IN ('Validated','Approved')")['c'] ?? 0,
            'pending_verif'   => $db->fetch("SELECT COUNT(*) as c FROM shelter_verifications WHERE status='PENDING'")['c'] ?? 0,
        ];

        // Monthly registrations (last 6 months)
        $monthlyRegs = $db->fetchAll(
            "SELECT DATE_FORMAT(created_at,'%b %Y') as month, COUNT(*) as count
             FROM users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY DATE_FORMAT(created_at,'%Y-%m')
             ORDER BY MIN(created_at) ASC"
        );

        // Monthly adoptions
        $monthlyAdoptions = $db->fetchAll(
            "SELECT DATE_FORMAT(reviewed_at,'%b %Y') as month, COUNT(*) as count
             FROM adoption_applications WHERE status IN ('Validated','Approved') AND reviewed_at >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
             GROUP BY DATE_FORMAT(reviewed_at,'%Y-%m')
             ORDER BY MIN(reviewed_at) ASC"
        );

        // Top species
        $topSpecies = $db->fetchAll(
            "SELECT species, COUNT(*) as count FROM pets WHERE status != 'Removed' GROUP BY species ORDER BY count DESC"
        );

        jsonSuccess(compact('stats','monthlyRegs','monthlyAdoptions','topSpecies'));
        break;

    case 'registration_chart':
        $registrationRange = (int) ($_POST['registration_range'] ?? $_GET['registration_range'] ?? 6);
        if (!in_array($registrationRange, [6, 12, 24, 0], true)) {
            $registrationRange = 6;
        }

        $registrationSql = "SELECT DATE_FORMAT(created_at,'%b %Y') AS month,
                                   DATE_FORMAT(created_at,'%Y-%m') AS month_key,
                                   COUNT(*) AS count
                            FROM users";
        $registrationParams = [];
        if ($registrationRange > 0) {
            $start = new DateTimeImmutable('first day of this month');
            $start = $start->modify('-' . ($registrationRange - 1) . ' months');
            $registrationSql .= " WHERE created_at >= ?";
            $registrationParams[] = $start->format('Y-m-d H:i:s');
        }
        $registrationSql .= " GROUP BY month_key ORDER BY month_key";

        $monthlyRegs = $db->fetchAll($registrationSql, $registrationParams);
        jsonSuccess([
            'monthlyRegs' => pa_fill_monthly_registration_chart($monthlyRegs, $registrationRange),
        ]);
        break;

    // ─── Update site content ──────────────────────────────────────
    case 'update_content':
        $key   = trim($_POST['key'] ?? '');
        $value = trim($_POST['value'] ?? '');
        if (!$key) { jsonError('Key required.'); break; }
        
        $db->execute(
            "INSERT INTO site_content (content_key, content_value, updated_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE content_value = VALUES(content_value), updated_by = VALUES(updated_by), updated_at = NOW()",
            [$key, $value, $user['user_id']]
        );

        if (function_exists('log_action')) {
            log_action(
                $user['user_id'], 
                'update_content', 
                "Admin updated dynamic site configuration component key: '{$key}'"
            );
        }

        jsonSuccess([], 'Content updated.');
        break;

    default:
        jsonError('Unknown action.', 400);
}
?>
