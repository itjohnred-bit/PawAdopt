<?php

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/functions_audit.php';
startSession();

$pdo = Database::getInstance()->getConnection();

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$user   = getCurrentUser();
$db     = Database::getInstance();

if (!$user) {
    jsonError('Please log in.', 401);
}

switch ($action) {

    case 'submit':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); exit; }
        pa_require_csrf();
        if (!$user || strtoupper($user['role']) !== 'ADOPTER') { jsonError('Adopters only.'); exit; }

        $petId   = (int)($_POST['pet_id'] ?? 0);
        if (!$petId) { jsonError('Pet ID is required.'); exit; }

        $clean = static function (string $key, int $maxLength): string {
            $value = trim(strip_tags((string) ($_POST[$key] ?? '')));
            return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
        };
        $tooShort = static function (string $value, int $minimum): bool {
            $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            return $length < $minimum;
        };

        $appType = (string) ($_POST['app_type'] ?? '');
        if (!in_array($appType, ['Individual', 'Institution'], true)) {
            jsonError('Choose an applicant type.', 422);
            exit;
        }

        $screening = [
            'app_type' => $appType,
            'address' => $clean('address', 500),
            'residence_status' => (string) ($_POST['residence_status'] ?? ''),
            'phone' => trim((string) ($_POST['phone'] ?? '')),
            'income' => (string) ($_POST['income'] ?? ''),
            'income_source' => $clean('income_source', 120),
            'owned_before' => (string) ($_POST['owned_before'] ?? ''),
            'sick_policy' => (string) ($_POST['sick_policy'] ?? ''),
            'has_current_pets' => (string) ($_POST['has_current_pets'] ?? ''),
            'has_vet' => (string) ($_POST['has_vet'] ?? ''),
            'why_adopt' => $clean('why_adopt', 2000),
        ];

        if ($appType === 'Individual') {
            $screening['full_name'] = $clean('full_name', 120);
            $screening['sex'] = (string) ($_POST['sex'] ?? '');
            $screening['dob'] = (string) ($_POST['dob'] ?? '');
            $screening['civil_status'] = (string) ($_POST['civil_status'] ?? '');
            if ($tooShort($screening['full_name'], 2)
                || !in_array($screening['sex'], ['Male', 'Female', 'Prefer not to say'], true)
                || !in_array($screening['civil_status'], ['Single', 'Married', 'Widowed', 'Separated'], true)) {
                jsonError('Complete the applicant information in section 1.', 422);
                exit;
            }
            $dob = DateTimeImmutable::createFromFormat('!Y-m-d', $screening['dob']);
            $dobErrors = DateTimeImmutable::getLastErrors();
            if (!$dob || ($dobErrors && ($dobErrors['warning_count'] || $dobErrors['error_count']))
                || $dob->format('Y-m-d') !== $screening['dob'] || $dob > new DateTimeImmutable('today')) {
                jsonError('Enter a valid date of birth that is not in the future.', 422);
                exit;
            }
        } else {
            $screening['institution_name'] = $clean('institution_name', 160);
            $screening['representative_name'] = $clean('representative_name', 120);
            if ($tooShort($screening['institution_name'], 2) || $tooShort($screening['representative_name'], 2)) {
                jsonError('Enter the institution and representative names in section 1.', 422);
                exit;
            }
        }

        $incomeOptions = ['₱15,000–30,000', '₱31,000–60,000', '₱61,000–90,000', '₱91,000+'];
        if ($tooShort($screening['address'], 8)
            || !in_array($screening['residence_status'], ['Owned', 'Rented', 'Leased', 'Mortgaged'], true)
            || !preg_match('/^(?:\\+?63|0)9[0-9]{9}$/', $screening['phone'])
            || !in_array($screening['income'], $incomeOptions, true)
            || $tooShort($screening['income_source'], 2)
            || !in_array($screening['owned_before'], ['Yes', 'No'], true)
            || !in_array($screening['sick_policy'], ['Bring to Veterinarian', 'Self-medicate', 'Consult Online'], true)
            || !in_array($screening['has_current_pets'], ['Yes', 'No'], true)
            || !in_array($screening['has_vet'], ['Yes', 'No'], true)
            || $tooShort($screening['why_adopt'], 20)) {
            jsonError('Complete all required application fields with valid answers before submitting.', 422);
            exit;
        }

        if ($screening['has_current_pets'] === 'Yes') {
            $screening['current_pet_info'] = $clean('current_pet_info', 1000);
            if ($tooShort($screening['current_pet_info'], 5)) {
                jsonError('Describe your current pets and their vaccination status.', 422);
                exit;
            }
        }
        if ($screening['has_vet'] === 'Yes') {
            $screening['vet_clinic'] = $clean('vet_clinic', 160);
            if ($tooShort($screening['vet_clinic'], 2)) {
                jsonError('Enter your veterinary clinic name.', 422);
                exit;
            }
        }
        $message = $screening['why_adopt'];

        $pet = $db->fetch("SELECT pet_id, shelter_id, status FROM pets WHERE pet_id = ?", [$petId]);
        if (!$pet) { jsonError('Pet not found.'); exit; }
        if ($pet['status'] !== 'Available') { jsonError('This pet is no longer available.'); exit; }

        $existing = $db->fetch(
            "SELECT application_id FROM adoption_applications
             WHERE adopter_id = ? AND pet_id = ?
               AND status IN ('Submitted','Under Review','Approved')",
            [$user['user_id'], $petId]
        );
        if ($existing) { jsonError('You already applied for this pet.'); exit; }

        $screeningJson = $screening ? json_encode($screening, JSON_UNESCAPED_UNICODE) : null;

        $db->execute(
            "INSERT INTO adoption_applications
                 (pet_id, adopter_id, shelter_id, status, message_to_shelter, screening_responses, submitted_at)
             VALUES (?, ?, ?, 'Submitted', ?, ?, NOW())",
            [$petId, $user['user_id'], $pet['shelter_id'], $message, $screeningJson]
        );
        $appId = (int)$db->lastInsertId();

        if (function_exists('log_action')) {
            log_action($user['user_id'], 'submit_application', "Adopter submitted application #$appId for pet #$petId.");
        }
        if (function_exists('createNotification')) {
            createNotification(
                $pet['shelter_id'],
                'NEW_APPLICATION',
                'New adoption application',
                "{$user['username']} applied for one of your pets.",
                APP_URL . '/pages/shelter/applications.php'
            );
        }

        jsonSuccess(['application_id' => $appId], 'Application submitted! 🐾');
        exit;

    case 'cancel':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); exit; }
        pa_require_csrf();
        if (!$user) { jsonError('Please log in.'); exit; }

        $appId = (int)($_POST['application_id'] ?? 0);
        if (!$appId) { jsonError('Application ID required.'); exit; }

        $app = $db->fetch("SELECT * FROM adoption_applications WHERE application_id = ?", [$appId]);
        if (!$app) { jsonError('Application not found.'); exit; }

        $isOwner = (int)$app['adopter_id'] === (int)$user['user_id'];
        $isAdmin = strtoupper($user['role']) === 'ADMIN';
        if (!$isOwner && !$isAdmin) { jsonError('Not authorized to cancel this application.'); exit; }

        if (in_array($app['status'], ['Approved', 'Cancelled'])) {
            jsonError('This application can no longer be cancelled.'); exit;
        }

        $db->execute(
            "UPDATE adoption_applications
                SET status = 'Cancelled', reviewed_at = NOW(),
                    decision_note = CONCAT(IFNULL(decision_note,''), '\nCancelled by user.')
              WHERE application_id = ?",
            [$appId]
        );

        if (function_exists('log_action')) {
            log_action($user['user_id'], 'cancel_application', "Cancelled application #$appId.");
        }

        jsonSuccess([], 'Application cancelled.');
        exit;

    case 'get_detail':
        if (!$user) { jsonError('Please log in.'); exit; }

        $appId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
        if (!$appId) { jsonError('Application ID required.'); exit; }

        $sql = "SELECT aa.*,
                       p.name     AS pet_name,
                       p.species,
                       p.breed,
                       sp.shelter_name,
                       sp.city    AS shelter_city,
                       u.username AS adopter_username,
                       u.email    AS adopter_email,
                       ap.full_name AS adopter_name,
                       ap.phone   AS adopter_phone,
                       ap.city    AS adopter_city,
                       ap.bio     AS adopter_bio
                  FROM adoption_applications aa
                  JOIN pets p  ON aa.pet_id     = p.pet_id
                  JOIN shelter_profiles sp ON p.shelter_id = sp.shelter_id
                  JOIN users u  ON aa.adopter_id = u.user_id
                  LEFT JOIN adopter_profiles ap ON aa.adopter_id = ap.adopter_id
                 WHERE aa.application_id = ?";
        $app = $db->fetch($sql, [$appId]);
        if (!$app) { jsonError('Application not found.'); exit; }

        $role      = strtoupper($user['role']);
        $isShelter = ($role === 'SHELTER' || $role === 'VETERINARY') && (int)$app['shelter_id'] === (int)$user['user_id'];
        $isAdopter = $role === 'ADOPTER' && (int)$app['adopter_id'] === (int)$user['user_id'];
        $isAdmin   = $role === 'ADMIN';
        if (!$isShelter && !$isAdopter && !$isAdmin) {
            jsonError('Not authorized to view this application.'); exit;
        }

        jsonSuccess($app);
        exit;

    case 'review':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); exit; }
        pa_require_csrf();
        if (!$user) { jsonError('Please log in.'); exit; }

        $appId  = (int)($_POST['application_id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $note   = trim($_POST['decision_note'] ?? '');

        $allowed = ['Under Review', 'Approved', 'Rejected'];
        if (!$appId) { jsonError('Application ID required.'); exit; }
        if (!in_array($status, $allowed, true)) { jsonError('Invalid status.'); exit; }

        $app = $db->fetch(
            "SELECT aa.*, p.shelter_id
               FROM adoption_applications aa
               JOIN pets p ON aa.pet_id = p.pet_id
              WHERE aa.application_id = ?",
            [$appId]
        );
        if (!$app) { jsonError('Application not found.'); exit; }

        $role      = strtoupper($user['role']);
        $isShelter = ($role === 'SHELTER' || $role === 'VETERINARY') && (int)$app['shelter_id'] === (int)$user['user_id'];
        $isAdmin   = $role === 'ADMIN';
        if (!$isShelter && !$isAdmin) {
            jsonError('Not authorized to review this application.'); exit;
        }

        $db->execute(
            "UPDATE adoption_applications
                SET status = ?, decision_note = ?, reviewed_at = NOW()
              WHERE application_id = ?",
            [$status, $note, $appId]
        );

        if ($status === 'Approved') {
            $db->execute("UPDATE pets SET status = 'Pending' WHERE pet_id = ?", [$app['pet_id']]);
        }

        if (function_exists('createNotification')) {
            $title = $status === 'Approved' ? '🎉 Application approved!' : ($status === 'Rejected' ? 'Application rejected' : 'Application under review');
            $body  = $note ?: ('Your application has been updated to: ' . $status);
            createNotification($app['adopter_id'], 'APPLICATION_' . strtoupper(str_replace(' ', '_', $status)), $title, $body, APP_URL . '/pages/adopter/applications.php?focus=' . $appId);
        }

        jsonSuccess([], "Application updated to $status.");
        exit;
}

if (!empty($action)) {
    jsonError('Invalid action context endpoint requested.');
    exit;
}
