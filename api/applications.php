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

    case 'download_proof':
        $appId = (int) ($_GET['id'] ?? 0);
        if (!$appId) { jsonError('Application ID required.', 422); exit; }
        $application = $db->fetch(
            "SELECT aa.application_id, aa.adopter_id, aa.screening_responses, p.shelter_id
               FROM adoption_applications aa
               JOIN pets p ON aa.pet_id = p.pet_id
              WHERE aa.application_id = ?",
            [$appId]
        );
        if (!$application) { jsonError('Application not found.', 404); exit; }

        $role = strtoupper((string) ($user['role'] ?? ''));
        $isAdopter = $role === 'ADOPTER' && (int) $application['adopter_id'] === (int) $user['user_id'];
        $isReviewer = in_array($role, ['SHELTER', 'VETERINARY'], true)
            && (int) $application['shelter_id'] === (int) $user['user_id'];
        if (!$isAdopter && !$isReviewer && $role !== 'ADMIN') {
            jsonError('Not authorized to download this proof of income.', 403);
            exit;
        }

        $screening = json_decode((string) ($application['screening_responses'] ?? ''), true);
        $proofName = is_array($screening) ? (string) ($screening['income_proof'] ?? '') : '';
        $originalName = is_array($screening) ? (string) ($screening['income_proof_name'] ?? '') : '';
        if (!preg_match('/\A[a-f0-9]{32}\.(?:pdf|jpg|jpeg|png|webp)\z/', $proofName)) {
            jsonError('Proof of income is unavailable.', 404);
            exit;
        }
        $proofPath = UPLOAD_PATH . 'adoption-proofs/' . $proofName;
        if (!is_file($proofPath) || !is_readable($proofPath)) {
            jsonError('Proof of income is unavailable.', 404);
            exit;
        }

        $safeName = basename(str_replace('\\', '/', $originalName)) ?: 'income-proof';
        $fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $safeName) ?: 'income-proof';
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($safeName));
        header('Content-Length: ' . (string) filesize($proofPath));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($proofPath);
        exit;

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
            if ($dob->diff(new DateTimeImmutable('today'))->y < 18) {
                jsonError('You must be at least 18 years old to submit an adoption application.', 422);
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
        if (($_POST['privacy_consent'] ?? '') !== '1') {
            jsonError('Please review and accept the privacy consent before submitting.', 422);
            exit;
        }

        $proof = $_FILES['income_proof'] ?? null;
        if (!$proof || ($proof['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            jsonError('Upload proof of income in section 3 before submitting.', 422);
            exit;
        }
        if (($proof['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            jsonError('The proof of income could not be uploaded. Choose a file no larger than 5 MB and try again.', 422);
            exit;
        }
        if (($proof['size'] ?? 0) <= 0 || ($proof['size'] ?? 0) > MAX_FILE_SIZE) {
            jsonError('Proof of income must be a non-empty file no larger than 5 MB.', 422);
            exit;
        }
        $proofTmp = (string) ($proof['tmp_name'] ?? '');
        if ($proofTmp === '' || !is_uploaded_file($proofTmp)) {
            jsonError('The uploaded proof of income is invalid. Please choose the file again.', 422);
            exit;
        }
        $extension = strtolower(pathinfo((string) ($proof['name'] ?? ''), PATHINFO_EXTENSION));
        $allowedProofTypes = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        ];
        if (!class_exists('finfo')) {
            jsonError('Proof of income validation is unavailable. Please contact support.', 500);
            exit;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($proofTmp);
        if (!isset($allowedProofTypes[$extension]) || $mime !== $allowedProofTypes[$extension]) {
            jsonError('Proof of income must be a valid PDF, JPG, PNG, or WEBP file.', 422);
            exit;
        }

        $message = $screening['why_adopt'];

        $pet = $db->fetch("SELECT pet_id, shelter_id, status FROM pets WHERE pet_id = ?", [$petId]);
        if (!$pet) { jsonError('Pet not found.'); exit; }
        if ($pet['status'] !== 'Available') { jsonError('This pet is no longer available.'); exit; }

        $existing = $db->fetch(
            "SELECT application_id FROM adoption_applications
             WHERE adopter_id = ? AND pet_id = ?
               AND status IN ('Submitted','Under Review','Validated','Approved')",
            [$user['user_id'], $petId]
        );
        if ($existing) { jsonError('You already applied for this pet.'); exit; }

        $proofDirectory = UPLOAD_PATH . 'adoption-proofs/';
        if (!is_dir($proofDirectory) && !mkdir($proofDirectory, 0750, true) && !is_dir($proofDirectory)) {
            jsonError('Proof of income storage is unavailable. Please try again later.', 500);
            exit;
        }
        if (file_put_contents($proofDirectory . '.htaccess', "Options -Indexes\nRequire all denied\n", LOCK_EX) === false) {
            jsonError('Private proof of income storage could not be secured. Please try again later.', 500);
            exit;
        }
        $proofFilename = bin2hex(random_bytes(16)) . '.' . $extension;
        if (!move_uploaded_file($proofTmp, $proofDirectory . $proofFilename)) {
            jsonError('Proof of income could not be saved. Please try again.', 500);
            exit;
        }
        if (!chmod($proofDirectory . $proofFilename, 0640)) {
            unlink($proofDirectory . $proofFilename);
            jsonError('Proof of income could not be secured. Please try again.', 500);
            exit;
        }
        $originalProofName = basename(str_replace('\\', '/', (string) ($proof['name'] ?? 'income-proof')));
        $originalProofName = preg_replace('/[\x00-\x1F\x7F]/', '', $originalProofName) ?: 'income-proof.' . $extension;
        $originalProofName = function_exists('mb_substr')
            ? mb_substr($originalProofName, 0, 255, 'UTF-8')
            : substr($originalProofName, 0, 255);
        $screening['income_proof'] = $proofFilename;
        $screening['income_proof_name'] = $originalProofName;
        $screening['privacy_consent'] = true;
        $screening['privacy_consent_at'] = date('Y-m-d H:i:s');

        $screeningJson = $screening
            ? json_encode($screening, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : null;

        try {
            $db->execute(
                "INSERT INTO adoption_applications
                     (pet_id, adopter_id, shelter_id, status, message_to_shelter, screening_responses, submitted_at)
                 VALUES (?, ?, ?, 'Submitted', ?, ?, NOW())",
                [$petId, $user['user_id'], $pet['shelter_id'], $message, $screeningJson]
            );
        } catch (PDOException $exception) {
            unlink($proofDirectory . $proofFilename);
            throw $exception;
        }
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

        if (in_array($app['status'], ['Validated', 'Approved', 'Cancelled'])) {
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

        $allowed = ['Under Review', 'Validated'];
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
        if (in_array($app['status'], ['Validated', 'Approved', 'Rejected', 'Cancelled'], true)) {
            jsonError('This application has already been resolved.', 409);
            exit;
        }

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

        if ($status === 'Validated') {
            $db->execute("UPDATE pets SET status = 'Pending' WHERE pet_id = ?", [$app['pet_id']]);
        }

        if (function_exists('createNotification')) {
            $title = $status === 'Validated' ? '✅ Adoption application validated' : 'Application under review';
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
