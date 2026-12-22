<?php
/** PAWAdopt - Fixed Authentication System with Audit Logging */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions_audit.php';
if (file_exists(__DIR__ . '/../config/mailjet.php')) {
    require_once __DIR__ . '/../config/mailjet.php';
}
startSession();

$pdo = Database::getInstance()->getConnection();

if (!function_exists('pa_auth_ensure_login_attempts_table')) {
    function pa_auth_ensure_login_attempts_table(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS auth_login_attempts (
                identifier_hash CHAR(64) NOT NULL,
                ip_hash CHAR(64) NOT NULL,
                failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                window_started_at DATETIME NOT NULL,
                locked_until DATETIME DEFAULT NULL,
                PRIMARY KEY (identifier_hash, ip_hash),
                KEY idx_auth_login_locked_until (locked_until)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $ready = true;
        } catch (Throwable $e) {
            error_log('PawAdopt login lockout storage unavailable: ' . $e->getMessage());
            $ready = false;
        }
        return $ready;
    }

    function pa_auth_login_key(string $username, string $ip): array
    {
        $accountHash = hash('sha256', strtolower(trim($username)));
        $ipHash = hash('sha256', $ip !== '' ? $ip : 'unknown');
        return [
            'pair' => [$accountHash, $ipHash],
            'account' => [$accountHash, hash('sha256', 'account-only')],
            'ip' => [hash('sha256', 'ip-only'), $ipHash],
        ];
    }

    function pa_auth_is_login_locked(PDO $pdo, string $identifierHash, string $ipHash): bool
    {
        try {
            $stmt = $pdo->prepare('SELECT (locked_until > NOW()) AS is_locked FROM auth_login_attempts WHERE identifier_hash = ? AND ip_hash = ?');
            $stmt->execute([$identifierHash, $ipHash]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            error_log('PawAdopt login lockout check failed: ' . $e->getMessage());
            return false;
        }
    }

    function pa_auth_record_login_failure(PDO $pdo, string $identifierHash, string $ipHash): array
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO auth_login_attempts
                (identifier_hash, ip_hash, failed_attempts, window_started_at, locked_until)
            VALUES (?, ?, 1, NOW(), NULL)
            ON DUPLICATE KEY UPDATE
                locked_until = IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), NULL,
                    IF(failed_attempts >= 4 AND (locked_until IS NULL OR locked_until < NOW()),
                        DATE_ADD(NOW(), INTERVAL 15 MINUTE), locked_until)),
                failed_attempts = IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, failed_attempts + 1),
                window_started_at = IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE), NOW(), window_started_at)");
            $stmt->execute([$identifierHash, $ipHash]);
            $stmt = $pdo->prepare('SELECT failed_attempts, (locked_until > NOW()) AS is_locked FROM auth_login_attempts WHERE identifier_hash = ? AND ip_hash = ?');
            $stmt->execute([$identifierHash, $ipHash]);
            $attempt = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            return ['failed_attempts' => (int) ($attempt['failed_attempts'] ?? 0), 'locked' => (bool) ($attempt['is_locked'] ?? false)];
        } catch (Throwable $e) {
            error_log('PawAdopt login lockout update failed: ' . $e->getMessage());
            return ['failed_attempts' => 0, 'locked' => false];
        }
    }
}

if (!function_exists('pa_auth_clear_login_failures')) {
    function pa_auth_clear_login_failures(PDO $pdo, array $keys): void
    {
        try {
            $stmt = $pdo->prepare('DELETE FROM auth_login_attempts WHERE identifier_hash = ? AND ip_hash = ?');
            foreach ($keys as [$identifierHash, $ipHash]) {
                $stmt->execute([$identifierHash, $ipHash]);
            }
        } catch (Throwable $e) {
            error_log('PawAdopt login lockout cleanup failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('pa_has_account_deletion_table')) {
    function pa_has_account_deletion_table(PDO $pdo): bool
    {
        static $hasTable = null;

        if ($hasTable !== null) {
            return $hasTable;
        }

        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'account_deletion_requests'");
            $hasTable = (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $hasTable = false;
        }

        return $hasTable;
    }
}

if (!function_exists('pa_table_columns')) {
    function pa_table_columns(PDO $pdo, string $table): array
    {
        static $cache = [];

        if (isset($cache[$table])) {
            return $cache[$table];
        }

        $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($dbName === '') {
            return $cache[$table] = [];
        }

        $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
        $stmt->execute([$dbName, $table]);

        $cols = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $col) {
            $cols[(string) $col] = true;
        }

        return $cache[$table] = $cols;
    }
}

if (!function_exists('pa_delete_notification_rows')) {
    function pa_delete_notification_rows(Database $db, PDO $pdo, int $userId): void
    {
        $cols = pa_table_columns($pdo, 'notifications');
        if (!$cols) {
            return;
        }

        if (isset($cols['user_id'])) {
            $db->execute('DELETE FROM notifications WHERE user_id = ?', [$userId]);
        }
        if (isset($cols['recipient_id'])) {
            $db->execute('DELETE FROM notifications WHERE recipient_id = ?', [$userId]);
        }
    }
}

if (!function_exists('pa_delete_adopter_account')) {
    function pa_delete_adopter_account(Database $db, PDO $pdo, int $userId): void
    {
        $pdo->beginTransaction();

        try {
            $convRows = $db->fetchAll('SELECT conversation_id FROM conversations WHERE adopter_id = ?', [$userId]);
            foreach ($convRows as $conv) {
                $db->execute('DELETE FROM messages WHERE conversation_id = ?', [$conv['conversation_id']]);
            }

            $db->execute('DELETE FROM messages WHERE sender_id = ? OR receiver_id = ?', [$userId, $userId]);
            $db->execute('DELETE FROM conversations WHERE adopter_id = ?', [$userId]);
            $db->execute('DELETE FROM favorites WHERE adopter_id = ?', [$userId]);
            $db->execute('DELETE FROM adoption_applications WHERE adopter_id = ?', [$userId]);
            $db->execute('DELETE FROM adopter_profiles WHERE adopter_id = ?', [$userId]);

            if (pa_table_columns($pdo, 'user_feedback')) {
                $db->execute('DELETE FROM user_feedback WHERE user_id = ?', [$userId]);
            }
            if (pa_table_columns($pdo, 'admin_reports')) {
                $db->execute('DELETE FROM admin_reports WHERE user_id = ?', [$userId]);
            }
            if (pa_has_account_deletion_table($pdo)) {
                $db->execute("UPDATE account_deletion_requests SET status = 'PROCESSED', processed_at = NOW() WHERE user_id = ? AND status = 'PENDING'", [$userId]);
            }

            pa_delete_notification_rows($db, $pdo, $userId);
            $db->execute('DELETE FROM users WHERE user_id = ? AND role = ?', [$userId, 'ADOPTER']);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('pa_cleanup_due_deletions')) {
    function pa_cleanup_due_deletions(Database $db, PDO $pdo): void
    {
        if (!pa_has_account_deletion_table($pdo)) {
            return;
        }

        $due = $db->fetchAll(
            "SELECT adr.user_id
             FROM account_deletion_requests adr
             JOIN users u ON u.user_id = adr.user_id
             WHERE adr.status = 'PENDING' AND adr.scheduled_for <= NOW() AND u.role = 'ADOPTER'",
            []
        );

        foreach ($due as $row) {
            pa_delete_adopter_account($db, $pdo, (int) $row['user_id']);
        }
    }
}

pa_cleanup_due_deletions(Database::getInstance(), $pdo);

if (!function_exists('pa_has_password_reset_table')) {
    function pa_has_password_reset_table(PDO $pdo): bool
    {
        static $hasTable = null;

        if ($hasTable !== null) {
            return $hasTable;
        }

        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'password_reset_otps'");
            $hasTable = (bool) $stmt->fetchColumn();
        } catch (Throwable $e) {
            $hasTable = false;
        }

        return $hasTable;
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   EMAIL VERIFICATION (new accounts) — added for the adopter signup gate.
   Mirrors the password-reset OTP flow: 6-digit code, hashed, 10-minute
   expiry, one active code per email, self-creating storage.
   ═══════════════════════════════════════════════════════════════════════ */

if (!function_exists('pa_auth_ensure_email_verified_column')) {
    /**
     * Adds users.email_verified_at on first use, the same way
     * pa_auth_ensure_login_attempts_table() adds auth_login_attempts.
     * Returns false when the DB user cannot ALTER the table, so the caller
     * can fall back to the old behaviour instead of locking people out.
     */
    function pa_auth_ensure_email_verified_column(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;

        try {
            $cols = pa_table_columns($pdo, 'users');
            if (!isset($cols['email_verified_at'])) {
                $pdo->exec('ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL DEFAULT NULL');
                // Legacy accounts predate this check — treat them as verified.
                $pdo->exec('UPDATE users SET email_verified_at = created_at WHERE email_verified_at IS NULL');
            }
            $ready = true;
        } catch (Throwable $e) {
            error_log('PawAdopt email verification column unavailable: ' . $e->getMessage());
            $ready = false;
        }
        return $ready;
    }
}

if (!function_exists('pa_auth_ensure_email_verifications_table')) {
    function pa_auth_ensure_email_verifications_table(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready !== null) return $ready;

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS email_verification_otps (
                verify_id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                email VARCHAR(255) NOT NULL,
                otp_hash VARCHAR(255) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                request_ip VARCHAR(64) NULL,
                KEY idx_ev_email (email),
                KEY idx_ev_user (user_id),
                KEY idx_ev_expiry (expires_at),
                KEY idx_ev_request_ip (request_ip)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $ready = true;
        } catch (Throwable $e) {
            error_log('PawAdopt email verification storage unavailable: ' . $e->getMessage());
            $ready = false;
        }
        return $ready;
    }
}

if (!function_exists('pa_auth_issue_email_otp')) {
    /**
     * Creates a fresh 6-digit code and mails it. Same shape as the reset
     * flow: the row is removed again if the mail throws, and any older
     * code for that email is invalidated.
     */
    function pa_auth_issue_email_otp(PDO $pdo, int $userId, string $email, string $username, string $role = 'ADOPTER'): void
    {
        $otp = (string) random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));
        $requestIp = $_SERVER['REMOTE_ADDR'] ?? '';

        $ins = $pdo->prepare('INSERT INTO email_verification_otps (user_id, email, otp_hash, expires_at, request_ip) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$userId, $email, $otpHash, $expiresAt, $requestIp]);
        $verifyId = (int) $pdo->lastInsertId();

        try {
            pa_send_verification_otp_email($email, $username, $otp);
        } catch (Throwable $mailError) {
            $pdo->prepare('DELETE FROM email_verification_otps WHERE verify_id = ?')->execute([$verifyId]);
            throw $mailError;
        }

        $pdo->prepare('UPDATE email_verification_otps SET used_at = NOW() WHERE email = ? AND used_at IS NULL AND verify_id <> ?')
            ->execute([$email, $verifyId]);

        log_action($userId, 'verification_otp_sent', 'Email verification code sent', strtoupper($role), $username);
    }
}

if (!function_exists('pa_send_mailjet_mail')) {
    function pa_send_mailjet_mail(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody = ''): bool
    {
        $apiKey = defined('MJ_APIKEY_PUBLIC') ? trim((string) MJ_APIKEY_PUBLIC) : '';
        $apiSecret = defined('MJ_APIKEY_PRIVATE') ? trim((string) MJ_APIKEY_PRIVATE) : '';
        $fromEmail = defined('SENDER_EMAIL') ? trim((string) SENDER_EMAIL) : '';
        $fromName = defined('SENDER_NAME') ? trim((string) SENDER_NAME) : 'PawAdopt';

        if ($apiKey === '' || $apiSecret === '' || $fromEmail === '') {
            throw new RuntimeException('Mailjet settings are incomplete.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for Mailjet.');
        }

        $payload = [
            'Messages' => [[
                'From' => ['Email' => $fromEmail, 'Name' => $fromName],
                'To' => [['Email' => $toEmail, 'Name' => $toName]],
                'Subject' => $subject,
                'TextPart' => $textBody !== '' ? $textBody : trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody))),
                'HTMLPart' => $htmlBody,
            ]],
        ];

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonPayload === false) {
            throw new RuntimeException('Unable to encode the Mailjet request.');
        }

        $curl = curl_init('https://api.mailjet.com/v3.1/send');
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize the Mailjet request.');
        }

        if (!curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_USERPWD => $apiKey . ':' . $apiSecret,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
        ])) {
            curl_close($curl);
            throw new RuntimeException('Unable to configure the Mailjet request.');
        }

        $response = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        error_log('MJ HTTP=' . $statusCode . ' curl_error=' . $curlError . ' response=' . $response, 0);

        if ($response === false || $curlError !== '') {
            throw new RuntimeException('Mailjet request failed: ' . $curlError);
        }
        if ($statusCode !== 200) {
            throw new RuntimeException('Mailjet rejected the request (HTTP ' . $statusCode . ').');
        }

        return true;
    }
}

if (!function_exists('pa_send_reset_otp_email')) {
    function pa_send_reset_otp_email(string $toEmail, string $username, string $otp): bool
    {
        $subject = 'PawAdopt Password Reset OTP';
        $html = '<div style="font-family:Arial,sans-serif;padding:20px;color:#1f2937">'
            . '<h2 style="margin:0 0 12px;color:#0f766e">Password Reset Request</h2>'
            . '<p style="margin:0 0 14px">Hello ' . htmlspecialchars($username ?: 'PawAdopt user', ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p style="margin:0 0 14px">Use this one-time password to reset your PawAdopt account:</p>'
            . '<div style="display:inline-block;padding:14px 20px;border-radius:12px;background:#ecfeff;color:#0f766e;font-size:28px;font-weight:800;letter-spacing:6px">' . htmlspecialchars($otp, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<p style="margin:16px 0 8px">This OTP expires in 10 minutes.</p>'
            . '<p style="margin:0;color:#6b7280">If you did not request a password reset, you can ignore this email.</p>'
            . '</div>';
        $text = "PawAdopt Password Reset\n\nHello {$username},\n\nUse this OTP to reset your password: {$otp}\nThis OTP expires in 10 minutes.\n\nIf you did not request this, ignore this email.";

        return pa_send_mailjet_mail($toEmail, $username, $subject, $html, $text);
    }
}

if (!function_exists('pa_send_verification_otp_email')) {
    function pa_send_verification_otp_email(string $toEmail, string $username, string $otp): bool
    {
        $subject = 'PawAdopt Email Verification Code';
        $html = '<div style="font-family:Arial,sans-serif;padding:20px;color:#1f2937">'
            . '<h2 style="margin:0 0 12px;color:#0f766e">Verify Your Email</h2>'
            . '<p style="margin:0 0 14px">Hello ' . htmlspecialchars($username ?: 'PawAdopt user', ENT_QUOTES, 'UTF-8') . ',</p>'
            . '<p style="margin:0 0 14px">Use this code to activate your PawAdopt account:</p>'
            . '<div style="display:inline-block;padding:14px 20px;border-radius:12px;background:#ecfeff;color:#0f766e;font-size:28px;font-weight:800;letter-spacing:6px">' . htmlspecialchars($otp, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<p style="margin:16px 0 8px">This code expires in 10 minutes.</p>'
            . '<p style="margin:0;color:#6b7280">If you did not create this account, you can ignore this email.</p>'
            . '</div>';
        $text = "PawAdopt Email Verification\n\nHello {$username},\n\nYour verification code: {$otp}\nThis code expires in 10 minutes.\n\nIf you did not create this account, ignore this email.";

        return pa_send_mailjet_mail($toEmail, $username, $subject, $html, $text);
    }
}

if (!function_exists('pa_allowed_email_domains')) {
    function pa_allowed_email_domains(): array
    {
        return [
            'gmail.com',
            'icloud.com',
            'outlook.com',
            'yahoo.com',
            'hotmail.com',
            'aol.com',
            'proton.me',
            'protonmail.com',
            'zoho.com',
            'comcast.net',
            'msn.com',
        ];
    }
}

if (!function_exists('pa_disposable_email_domains')) {
    function pa_disposable_email_domains(): array
    {
        return [
            'mailinator.com', 'tempmail.com', 'temp-mail.org', '10minutemail.com',
            'guerrillamail.com', 'yopmail.com', 'sharklasers.com', 'trashmail.com',
            'trashmail.de', 'trashmail.io', 'fakeinbox.com', 'getnada.com', 'maildrop.cc',
            'dispostable.com', 'mintemail.com', 'spamgourmet.com', 'mailnesia.com',
            'tempr.email', 'tempinbox.com', 'throwawaymail.com', 'jetable.org',
            'spam4.me', 'grr.la', 'mailcatch.com', 'mohmal.com', 'tempemail.com', 'spambox.us',
        ];
    }
}

if (!function_exists('pa_validate_email')) {
    function pa_validate_email(string $email, ?string &$error = null): bool
    {
        $email = strtolower(trim($email));

        if ($email === '') {
            $error = 'Email address is required.';
            return false;
        }

        if (strlen($email) > 254) {
            $error = 'Email address is too long.';
            return false;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
            return false;
        }

        $parts = explode('@', $email);
        $domain = $parts[1] ?? '';

        if ($domain === '') {
            $error = 'Email domain is invalid.';
            return false;
        }

        if (in_array($domain, pa_disposable_email_domains(), true)) {
            $error = 'Disposable / temporary email addresses are not allowed.';
            return false;
        }

        $allowed = pa_allowed_email_domains();
        if (!in_array($domain, $allowed, true)) {
            $error = 'Use a supported email provider only: ' . implode(', ', $allowed);
            return false;
        }

        if (function_exists('checkdnsrr')) {
            $hasMx = checkdnsrr($domain, 'MX');
            $hasA = checkdnsrr($domain, 'A');
            $hasAaaa = checkdnsrr($domain, 'AAAA');
            if (!$hasMx && !$hasA && !$hasAaaa) {
                $error = 'Email domain could not be verified.';
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('pa_validate_password')) {
    function pa_validate_password(string $password, ?string &$error = null): bool
    {
        if (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters.';
            return false;
        }

        $classes = 0;
        $classes += preg_match('/[A-Z]/', $password) ? 1 : 0;
        $classes += preg_match('/[a-z]/', $password) ? 1 : 0;
        $classes += preg_match('/\d/', $password) ? 1 : 0;
        $classes += preg_match('/[^A-Za-z0-9]/', $password) ? 1 : 0;

        if ($classes < 3) {
            $error = 'Password must include at least 3 of these: uppercase, lowercase, number, and symbol.';
            return false;
        }

        return true;
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
pa_require_csrf();

switch ($action) {
    case 'login':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }

        $username  = trim($_POST['username'] ?? '');
        $password  = $_POST['password'] ?? '';
        $selectedRole = strtoupper(trim((string) ($_POST['role'] ?? '')));

        if (!$username || !$password) {
            jsonError('All fields are required.', 400);
            break;
        }
        if (!in_array($selectedRole, ['ADOPTER', 'SHELTER', 'ADMIN'], true)) {
            jsonError('Select a valid role.', 400);
            break;
        }

        $db = Database::getInstance();
        $user = $db->fetch(
            'SELECT * FROM users WHERE (username = ? OR email = ?) AND is_active = 1',
            [$username, $username]
        );

        $lockoutEnabled = pa_auth_ensure_login_attempts_table($pdo);
        $loginIdentity = $user ? 'user:' . (int) $user['user_id'] : 'input:' . strtolower($username);
        $clientIp = pa_client_ip();
        $throttleKeys = [
            'pair' => 'login:' . $loginIdentity . ':' . $clientIp,
            'account' => 'login-account:' . $loginIdentity,
            'ip' => 'login-ip:' . $clientIp,
        ];
        $loginKeys = pa_auth_login_key($loginIdentity, $clientIp);
        $locked = false;
        if ($lockoutEnabled) {
            foreach ($loginKeys as [$identifierHash, $ipHash]) {
                if (pa_auth_is_login_locked($pdo, $identifierHash, $ipHash)) {
                    $locked = true;
                    break;
                }
            }
        } else {
            foreach ($throttleKeys as $throttleKey) {
                if (pa_login_is_throttled($throttleKey, 5, 900)) {
                    $locked = true;
                    break;
                }
            }
        }
        if ($locked) {
            header('Retry-After: 900');
            jsonError('Too many unsuccessful login attempts. Please wait 15 minutes before trying again.', 429);
            break;
        }

        $respondInvalidLogin = static function () use ($pdo, $lockoutEnabled, $loginKeys, $throttleKeys): void {
            $attempts = [];
            if ($lockoutEnabled) {
                foreach ($loginKeys as [$identifierHash, $ipHash]) {
                    $attempts[] = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                }
            } else {
                foreach ($throttleKeys as $throttleKey) {
                    pa_login_throttle($throttleKey, 5, 900);
                }
                $attempts[] = ['failed_attempts' => max(array_map(
                    static fn(string $key): int => pa_login_throttle_count($key),
                    array_values($throttleKeys)
                )),
                    'locked' => false];
            }
            $failedAttempts = max(array_map(static fn(array $attempt): int => (int) ($attempt['failed_attempts'] ?? 0), $attempts));
            $locked = (bool) array_filter($attempts, static fn(array $attempt): bool => (bool) ($attempt['locked'] ?? false));
            $remaining = max(0, 5 - $failedAttempts);
            $message = $locked
                ? 'Too many unsuccessful login attempts. Your account is locked for 15 minutes.'
                : 'Invalid username/email or password. ' . $remaining . ' attempts remaining before a 15-minute lockout.';
            if ($locked) {
                header('Retry-After: 900');
            }
            jsonResponse([
                'success' => false,
                'message' => $message,
                'data' => ['attempts_remaining' => $remaining, 'locked' => $locked, 'cooldown_minutes' => $locked ? 15 : 0],
            ], $locked ? 429 : 401);
        };

        if (!$user) {
            $respondInvalidLogin();
        }

        if (!password_verify($password, $user['password_hash'])) {
            log_action($user['user_id'], 'failed_login', 'Failed login attempt for user: ' . $user['username'], strtoupper($user['role']), $user['username']);
            $respondInvalidLogin();
        }

        $userRole = strtoupper($user['role']);
        $roleMatches = $selectedRole === 'SHELTER'
            ? in_array($userRole, ['SHELTER', 'VETERINARY'], true)
            : $userRole === $selectedRole;
        if (!$roleMatches) {
            log_action($user['user_id'], 'failed_login', 'Role mismatch for user: ' . $user['username'], $userRole, $user['username']);
            $respondInvalidLogin();
        }

        // Veterinary/shelter accounts sign in only after admin approval
        // (sql/vet_approval.sql adds the approval_status column).
        $userCols = pa_table_columns($pdo, 'users');
        if (isset($userCols['approval_status'])
            && in_array($userRole, ['SHELTER', 'VETERINARY'], true)
            && strtoupper($user['approval_status'] ?? 'APPROVED') !== 'APPROVED') {
            jsonError('Your veterinary account is awaiting admin approval. You will be able to sign in once it has been reviewed.');
            break;
        }

        /* ── EMAIL VERIFICATION GATE (new) ────────────────────────────────
           Unverified accounts get HTTP 403 + data.needs_verification so the
           login page can jump straight to the verify panel. */
        if (pa_auth_ensure_email_verified_column($pdo) && empty($user['email_verified_at'])) {
            jsonResponse([
                'success' => false,
                'message' => 'Please verify your email address first. We sent a 6-digit code to ' . $user['email'] . '.',
                'data' => [
                    'needs_verification' => true,
                    'email'    => $user['email'],
                    'redirect' => APP_URL . '/login.php?verify=1&email=' . rawurlencode((string) $user['email']),
                ],
            ], 403);
            break;
        }
        /* ── end email verification gate ──────────────────────────────── */

        if ($lockoutEnabled) {
            pa_auth_clear_login_failures($pdo, array_values($loginKeys));
        } else {
            foreach ($throttleKeys as $throttleKey) {
                pa_login_throttle_clear($throttleKey);
            }
        }
        session_regenerate_id(true);
        $_SESSION['user_id']  = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role']     = strtoupper($user['role']);
        $_SESSION['user']     = [
            'user_id'  => $user['user_id'],
            'username' => $user['username'],
            'role'     => strtoupper($user['role']),
        ];

        log_action($user['user_id'], 'login', 'Successful login from ' . $user['username']);

        $roleDir = strtolower($user['role']);
        if ($roleDir === 'veterinary') $roleDir = 'shelter';
        $redirect = APP_URL . "/pages/{$roleDir}/dashboard.php";

        jsonSuccess(['redirect' => $redirect], 'Login successful!');
        break;

    case 'register':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }

        $username      = trim($_POST['username'] ?? '');
        $email         = strtolower(trim($_POST['email'] ?? ''));
        $password      = $_POST['password'] ?? '';
        $confirm       = $_POST['confirm_password'] ?? '';
        $role          = 'ADOPTER';
        $privacyAccept = ($_POST['privacy_accepted'] ?? '0') === '1';

        if (!$privacyAccept) {
            jsonError('You must accept the privacy policy to create an account.');
            break;
        }

        if (strlen($username) < 3) {
            jsonError('Username must be at least 3 characters.');
            break;
        }

        $emailErr = null;
        if (!pa_validate_email($email, $emailErr)) {
            jsonError($emailErr ?? 'Invalid email address.');
            break;
        }

        $pwErr = null;
        if (!pa_validate_password($password, $pwErr)) {
            jsonError($pwErr ?? 'Invalid password.');
            break;
        }

        if ($password !== $confirm) {
            jsonError('Passwords do not match.');
            break;
        }

        if (!pa_auth_ensure_email_verifications_table($pdo)
            || !pa_auth_ensure_email_verified_column($pdo)) {
            jsonError('Email verification is not available right now. Please try again later.');
            break;
        }

        $db = Database::getInstance();
        $exists = $db->fetch(
            'SELECT user_id FROM users WHERE username = ? OR email = ?',
            [$username, $email]
        );
        if ($exists) {
            jsonError('Username or email already registered.');
            break;
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);

        try {
            // Veterinary/shelter accounts require admin approval before they can
            // sign in; adopters are approved immediately. The two extra columns
            // are added dynamically only when sql/vet_approval.sql was applied,
            // so the build keeps working on databases without the migration.
            $needsApproval = in_array($role, ['SHELTER', 'VETERINARY'], true);
            $userCols = pa_table_columns($pdo, 'users');
            $colList  = 'role, username, email, password_hash';
            $marks    = '?, ?, ?, ?';
            $params   = [$role, $username, $email, $hash];
            if (isset($userCols['approval_status'])) {
                $colList .= ', approval_status';
                $marks    .= ', ?';
                $params[]  = $needsApproval ? 'PENDING' : 'APPROVED';
            }
            if (isset($userCols['privacy_accepted_at'])) {
                $colList .= ', privacy_accepted_at';
                $marks    .= ', NOW()';
            }
            $db->execute(
                "INSERT INTO users ($colList) VALUES ($marks)",
                $params
            );
            $userId = (int)$db->lastInsertId();

            if ($role === 'ADOPTER') {
                $db->execute('INSERT INTO adopter_profiles (adopter_id) VALUES (?)', [$userId]);
            } elseif ($role === 'SHELTER' || $role === 'VETERINARY') {
                $db->execute(
                    'INSERT INTO shelter_profiles (shelter_id, shelter_name) VALUES (?, ?)',
                    [$userId, $username . "'s " . ($role === 'VETERINARY' ? 'Clinic' : 'Shelter')]
                );
                $db->execute('INSERT INTO shelter_verifications (shelter_id) VALUES (?)', [$userId]);
            }

            log_action($userId, 'privacy_consent', 'Accepted privacy policy at registration', $role, $username);
            log_action($userId, 'register', 'New account registered: ' . $username);

            /* No session is created until verify_email_otp succeeds. */
            try {
                pa_auth_issue_email_otp($pdo, $userId, $email, $username, $role);
            } catch (Throwable $mailError) {
                error_log('PawAdopt verification OTP send failed: ' . $mailError->getMessage());
                jsonSuccess(
                    [
                        'needs_verification' => true,
                        'otp_sent'           => false,
                        'email'              => $email,
                        'redirect'           => APP_URL . '/login.php?verify=1&email=' . rawurlencode($email),
                    ],
                    'Account created, but we could not send the verification code. Tap "Resend code" to try again.'
                );
                break;
            }

            jsonSuccess(
                [
                    'needs_verification' => true,
                    'otp_sent'           => true,
                    'email'              => $email,
                    'redirect'           => APP_URL . '/login.php?verify=1&email=' . rawurlencode($email),
                ],
                'Account created! We sent a 6-digit verification code to ' . $email . '.'
            );
        } catch (Exception $e) {
            jsonError('Registration failed.');
        }
        break;

    /* ═══════════════════════════════════════════════════════════════════
       NEW: verify_email_otp / resend_verification_otp
       Same conventions as request_reset_otp / reset_password_otp.
       ═══════════════════════════════════════════════════════════════════ */

    case 'verify_email_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }

        if (!pa_auth_ensure_email_verifications_table($pdo) || !pa_auth_ensure_email_verified_column($pdo)) {
            jsonError('Email verification is not available right now.');
            break;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        $otp = trim($_POST['otp'] ?? '');

        if ($email === '' || $otp === '') {
            jsonError('Email and verification code are required.');
            break;
        }
        if (!preg_match('/^\d{6}$/', $otp)) {
            jsonError('The verification code must be 6 digits.');
            break;
        }

        $clientIp = pa_client_ip();
        $verifyKeys = pa_auth_login_key('email_verify:' . $email, $clientIp);
        $verifyLocked = false;
        foreach ($verifyKeys as [$identifierHash, $ipHash]) {
            if (pa_auth_is_login_locked($pdo, $identifierHash, $ipHash)) {
                $verifyLocked = true;
                break;
            }
        }
        if ($verifyLocked) {
            header('Retry-After: 900');
            jsonError('Too many verification attempts. Request a new code and wait 15 minutes.', 429);
            break;
        }

        $db = Database::getInstance();
        $user = $db->fetch('SELECT * FROM users WHERE email = ? AND is_active = 1 LIMIT 1', [$email]);
        if (!$user) {
            foreach ($verifyKeys as [$identifierHash, $ipHash]) {
                $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                if (!empty($attempt['locked'])) {
                    header('Retry-After: 900');
                    jsonError('Too many verification attempts. Request a new code and wait 15 minutes.', 429);
                }
            }
            jsonError('Invalid email or verification code.');
            break;
        }
        if (!empty($user['email_verified_at'])) {
            jsonError('This email is already verified. You can sign in now.');
            break;
        }

        $verifyRows = $db->fetchAll(
            "SELECT *
             FROM email_verification_otps
             WHERE user_id = ? AND used_at IS NULL
             ORDER BY verify_id DESC
             LIMIT 5",
            [$user['user_id']]
        );
        if (!$verifyRows) {
            jsonError('No active verification code found. Request a new code first.');
            break;
        }

        $matchedVerify = null;
        $hasUnexpiredOtp = false;
        foreach ($verifyRows as $row) {
            if (strtotime((string) $row['expires_at']) < time()) {
                $db->execute('UPDATE email_verification_otps SET used_at = NOW() WHERE verify_id = ?', [$row['verify_id']]);
                continue;
            }

            $hasUnexpiredOtp = true;
            if (password_verify($otp, (string) $row['otp_hash'])) {
                $matchedVerify = $row;
                break;
            }
        }

        if (!$hasUnexpiredOtp) {
            jsonError('Verification code expired. Request a new one.');
            break;
        }
        if (!$matchedVerify) {
            foreach ($verifyKeys as [$identifierHash, $ipHash]) {
                $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                if (!empty($attempt['locked'])) {
                    header('Retry-After: 900');
                    jsonError('Too many verification attempts. Request a new code and wait 15 minutes.', 429);
                }
            }
            jsonError('Invalid verification code.');
            break;
        }

        $db->execute('UPDATE users SET email_verified_at = NOW() WHERE user_id = ?', [$user['user_id']]);
        $db->execute('UPDATE email_verification_otps SET used_at = NOW() WHERE email = ? AND used_at IS NULL', [$email]);
        pa_auth_clear_login_failures($pdo, array_values($verifyKeys));

        $userRole = strtoupper((string) ($user['role'] ?? 'ADOPTER'));
        log_action((int) $user['user_id'], 'email_verified', 'Email address verified', $userRole, (string) ($user['username'] ?? ''));

        // Vets/shelters still need admin approval before they get a session.
        $userCols = pa_table_columns($pdo, 'users');
        if (in_array($userRole, ['SHELTER', 'VETERINARY'], true)
            && isset($userCols['approval_status'])
            && strtoupper((string) ($user['approval_status'] ?? 'APPROVED')) !== 'APPROVED') {
            jsonSuccess(
                ['redirect' => APP_URL . '/login.php?pending=1', 'pending' => true],
                'Email verified! Your veterinary account is still awaiting admin approval.'
            );
            break;
        }

        // Verified — now (and only now) start the session, same shape as login.
        session_regenerate_id(true);
        $_SESSION['user_id']  = $user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role']     = $userRole;
        $_SESSION['user']     = [
            'user_id'  => $user['user_id'],
            'username' => $user['username'],
            'email'    => $email,
            'role'     => $userRole,
        ];

        log_action((int) $user['user_id'], 'login', 'Successful login after email verification');

        $roleDir = strtolower((string) $user['role']);
        if ($roleDir === 'veterinary') $roleDir = 'shelter';

        jsonSuccess(
            ['redirect' => APP_URL . "/pages/{$roleDir}/dashboard.php"],
            'Email verified! Welcome to PawAdopt.'
        );
        break;

    case 'resend_verification_otp':
        error_log('HIT resend_verification_otp', 0);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }

        if (!pa_auth_ensure_email_verifications_table($pdo) || !pa_auth_ensure_email_verified_column($pdo)) {
            jsonError('Email verification is not available right now.');
            break;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonError('Please enter a valid email address.');
            break;
        }

        $resendThrottleKey = 'verify_request:' . $email . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (!pa_login_throttle($resendThrottleKey, 3, 600)) {
            jsonError('Too many code requests. Please wait 10 minutes and try again.', 429);
            break;
        }

        $db = Database::getInstance();
        $recentByEmail = $db->fetch(
            "SELECT COUNT(*) AS c FROM email_verification_otps WHERE email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            [$email]
        );
        $requestIp = $_SERVER['REMOTE_ADDR'] ?? '';
        $recentByIp = $db->fetch(
            "SELECT COUNT(*) AS c FROM email_verification_otps WHERE request_ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            [$requestIp]
        );
        if ((int) ($recentByEmail['c'] ?? 0) >= 3 || ($requestIp !== '' && (int) ($recentByIp['c'] ?? 0) >= 10)) {
            jsonError('Too many code requests. Please wait a few minutes and try again.');
            break;
        }

        $user = $db->fetch(
            'SELECT user_id, username, role, email, email_verified_at FROM users WHERE email = ? AND is_active = 1 LIMIT 1',
            [$email]
        );

        // Same "don't confirm the account exists" rule as request_reset_otp.
        if (!$user || !empty($user['email_verified_at'])) {
            jsonSuccess([], 'If that account still needs verification, a new code has been sent.');
            break;
        }

        try {
            pa_auth_issue_email_otp($pdo, (int) $user['user_id'], $email, (string) $user['username'], (string) $user['role']);
        } catch (Throwable $e) {
            error_log('PawAdopt verification OTP send failed: ' . $e->getMessage());
            jsonError('Unable to send the verification code right now. Please try again later.');
            break;
        }

        jsonSuccess([], 'A new 6-digit code has been sent to ' . $email . '.');
        break;

    case 'request_reset_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }
        if (!pa_has_password_reset_table($pdo)) {
            jsonError('Password reset is not ready yet. Run the password reset SQL migration first.');
            break;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        $clientIp = pa_client_ip();
        $otpThrottleKey = 'otp_request:' . $email . ':' . $clientIp;
        $resetRequestKeys = pa_auth_login_key('reset_request:' . $email, $clientIp);
        foreach ($resetRequestKeys as [$identifierHash, $ipHash]) {
            if (pa_auth_is_login_locked($pdo, $identifierHash, $ipHash)) {
                header('Retry-After: 900');
                jsonError('Too many OTP requests. Please wait 15 minutes and try again.', 429);
                break;
            }
        }
        if (!pa_login_throttle($otpThrottleKey, 3, 600)) {
            jsonError('Too many OTP requests. Please wait 10 minutes and try again.', 429);
            break;
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            jsonError('Please enter a valid email address.');
            break;
        }

        $db = Database::getInstance();
        $recentByEmail = $db->fetch(
            "SELECT COUNT(*) AS c FROM password_reset_otps WHERE email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            [$email]
        );
        $requestIp = $clientIp;
        $recentByIp = $db->fetch(
            "SELECT COUNT(*) AS c FROM password_reset_otps WHERE request_ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)",
            [$requestIp]
        );
        if ((int)($recentByEmail['c'] ?? 0) >= 3 || ($requestIp !== '' && (int)($recentByIp['c'] ?? 0) >= 10)) {
            header('Retry-After: 600');
            jsonError('Too many OTP requests. Please wait a few minutes and try again.', 429);
            break;
        }

        $user = $db->fetch('SELECT user_id, username, email, role FROM users WHERE email = ? AND is_active = 1 LIMIT 1', [$email]);
        if (!$user) {
            foreach ($resetRequestKeys as [$identifierHash, $ipHash]) {
                $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                if (!empty($attempt['locked'])) {
                    header('Retry-After: 900');
                    jsonError('Too many OTP requests. Please wait 15 minutes and try again.', 429);
                }
            }
            jsonSuccess([], 'If that email exists, an OTP has been sent.');
            break;
        }

        foreach ($resetRequestKeys as [$identifierHash, $ipHash]) {
            $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
            if (!empty($attempt['locked'])) {
                header('Retry-After: 900');
                jsonError('Too many OTP requests. Please wait 15 minutes and try again.', 429);
            }
        }

        $otp = (string) random_int(100000, 999999);
        $otpHash = password_hash($otp, PASSWORD_DEFAULT);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));

        try {
            $db->execute(
                'INSERT INTO password_reset_otps (user_id, email, otp_hash, expires_at, request_ip) VALUES (?, ?, ?, ?, ?)',
                [$user['user_id'], $email, $otpHash, $expiresAt, $requestIp]
            );
            $resetId = (int) $db->lastInsertId();
            try {
                pa_send_reset_otp_email($email, (string)($user['username'] ?? 'User'), $otp);
            } catch (Throwable $mailError) {
                try {
                    $db->execute('DELETE FROM password_reset_otps WHERE reset_id = ?', [$resetId]);
                } catch (Throwable $cleanupError) {
                    error_log('PawAdopt failed to remove unsent reset OTP: ' . $cleanupError->getMessage());
                }
                throw $mailError;
            }
            $db->execute(
                'UPDATE password_reset_otps SET used_at = NOW() WHERE email = ? AND used_at IS NULL AND reset_id <> ?',
                [$email, $resetId]
            );
            $userRole = strtoupper((string)($user['role'] ?? 'ADOPTER'));
            log_action((int)$user['user_id'], 'request_password_reset_otp', 'Requested password reset OTP', $userRole, (string)($user['username'] ?? ''));
            jsonSuccess([], 'If that email exists, an OTP has been sent.');
        } catch (Throwable $e) {
            error_log('PawAdopt OTP send failed: ' . $e->getMessage());
            jsonError('Unable to send OTP right now. Check email configuration and try again.');
        }
        break;

    case 'reset_password_otp':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { jsonError('Method not allowed', 405); break; }
        if (!pa_has_password_reset_table($pdo)) {
            jsonError('Password reset is not ready yet. Run the password reset SQL migration first.');
            break;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        $otp = trim($_POST['otp'] ?? '');
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($email === '' || $otp === '' || $password === '' || $confirm === '') {
            jsonError('All reset fields are required.');
            break;
        }
        if (!preg_match('/^\d{6}$/', $otp)) {
            jsonError('OTP must be 6 digits.');
            break;
        }

        $clientIp = pa_client_ip();
        $otpKeys = pa_auth_login_key('otp_verify:' . $email, $clientIp);
        $otpLocked = false;
        foreach ($otpKeys as [$identifierHash, $ipHash]) {
            if (pa_auth_is_login_locked($pdo, $identifierHash, $ipHash)) {
                $otpLocked = true;
                break;
            }
        }
        if ($otpLocked) {
            header('Retry-After: 900');
            jsonError('Too many OTP attempts. Request a new OTP and wait 15 minutes.', 429);
            break;
        }

        if ($password !== $confirm) {
            jsonError('Passwords do not match.');
            break;
        }

        $pwErr = null;
        if (!pa_validate_password($password, $pwErr)) {
            jsonError($pwErr ?? 'Invalid password.');
            break;
        }

        $db = Database::getInstance();
        $user = $db->fetch('SELECT user_id, username, role FROM users WHERE email = ? LIMIT 1', [$email]);
        if (!$user) {
            foreach ($otpKeys as [$identifierHash, $ipHash]) {
                $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                if (!empty($attempt['locked'])) {
                    header('Retry-After: 900');
                    jsonError('Too many OTP attempts. Request a new OTP and wait 15 minutes.', 429);
                }
            }
            jsonError('Invalid email or OTP.');
            break;
        }

        $resetRows = $db->fetchAll(
            "SELECT *
             FROM password_reset_otps
             WHERE email = ? AND used_at IS NULL
             ORDER BY reset_id DESC
             LIMIT 5",
            [$email]
        );
        if (!$resetRows) {
            jsonError('No active OTP request found. Request a new OTP first.');
            break;
        }

        $matchedReset = null;
        $hasUnexpiredOtp = false;
        foreach ($resetRows as $reset) {
            if (strtotime((string)$reset['expires_at']) < time()) {
                $db->execute('UPDATE password_reset_otps SET used_at = NOW() WHERE reset_id = ?', [$reset['reset_id']]);
                continue;
            }

            $hasUnexpiredOtp = true;
            if (password_verify($otp, (string)$reset['otp_hash'])) {
                $matchedReset = $reset;
                break;
            }
        }

        if (!$hasUnexpiredOtp) {
            jsonError('OTP expired. Request a new one.');
            break;
        }

        if (!$matchedReset) {
            foreach ($otpKeys as [$identifierHash, $ipHash]) {
                $attempt = pa_auth_record_login_failure($pdo, $identifierHash, $ipHash);
                if (!empty($attempt['locked'])) {
                    header('Retry-After: 900');
                    jsonError('Too many OTP attempts. Request a new OTP and wait 15 minutes.', 429);
                }
            }
            jsonError('Invalid OTP.');
            break;
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        try {
            $db->execute('UPDATE users SET password_hash = ?, is_active = 1 WHERE user_id = ?', [$hash, $user['user_id']]);
            $db->execute('UPDATE password_reset_otps SET used_at = NOW() WHERE email = ? AND used_at IS NULL', [$email]);
            pa_auth_clear_login_failures($pdo, array_values($otpKeys));
            log_action((int)$user['user_id'], 'reset_password', 'Password reset via OTP', strtoupper((string)$user['role'] ?? 'ADOPTER'), (string)$user['username']);
            jsonSuccess([], 'Password reset successful. You can now sign in.');
        } catch (Throwable $e) {
            jsonError('Unable to reset password right now.');
        }
        break;

    case 'logout':
        if (isset($_SESSION['user_id'])) {
            log_action($_SESSION['user_id'], 'logout', 'User logged out');
        }

        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            jsonSuccess([], 'Logged out.');
        } else {
            header('Location: ' . APP_URL . '/index.php');
            exit;
        }
        break;

    default:
        jsonError('Unknown action.', 400);
}
