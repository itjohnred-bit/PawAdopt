<?php
require_once __DIR__ . '/../config/database.php';

// ─── Shared HTTP hardening ─────────────────────────────────────────
function pa_emit_server_timing(): void {
    if (headers_sent()) return;

    $startedAt = (float) ($GLOBALS['pa_request_started_at'] ?? microtime(true));
    $marks = $GLOBALS['pa_timing_marks'] ?? [];
    $metrics = [
        'app;dur=' . round((microtime(true) - $startedAt) * 1000, 2),
    ];

    $cumulative = [
        'database_config' => 'database_config_complete',
        'functions_include' => 'functions_include_complete',
        'session' => 'session_complete',
    ];
    foreach ($cumulative as $name => $mark) {
        if (isset($marks[$mark])) {
            $metrics[] = $name . ';dur=' . round(($marks[$mark] - $startedAt) * 1000, 2);
        }
    }

    $durations = [
        'db_connect' => ['db_connect_start', 'db_connect_complete'],
        'landing_query' => ['landing_query_start', 'landing_query_complete'],
    ];
    foreach ($durations as $name => [$startMark, $completeMark]) {
        if (isset($marks[$startMark], $marks[$completeMark])) {
            $metrics[] = $name . ';dur=' . round(($marks[$completeMark] - $marks[$startMark]) * 1000, 2);
        }
    }

    header('Server-Timing: ' . implode(', ', $metrics));
}

function pa_security_headers(): void {
    if (headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    pa_emit_server_timing();
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://pagead2.googlesyndication.com; style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://fonts.googleapis.com https://cdn.jsdelivr.net; font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com; img-src 'self' data: blob: https:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function pa_client_ip(): string {
    $ip = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }
    return 'unknown';
}

function pa_same_origin(): bool {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    foreach ([$origin, $referer] as $url) {
        if ($url === '') continue;
        $parts = parse_url($url);
        if (isset($parts['host']) && strcasecmp($parts['host'], $host) === 0) return true;
    }

    return false;
}

function pa_require_csrf(): void {
    if (!in_array(strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) return;
    if (!pa_same_origin() && !empty($_SERVER['HTTP_ORIGIN'])) {
        jsonError('Cross-origin request denied.', 403);
        exit;
    }
    $token = (string) ($_POST['csrf_token'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $legacyToken = (string) ($_SESSION['csrf'] ?? '');
    if ($token === '' || (!verifyCsrfToken($token) && ($legacyToken === '' || !hash_equals($legacyToken, $token)))) {
        jsonError('Invalid CSRF token. Refresh the page and try again.', 403);
        exit;
    }
}

function pa_login_throttle(string $key, int $limit = 5, int $windowSeconds = 900): bool {
    $now = time();
    $_SESSION['pa_login_attempts'] ??= [];
    $bucket = $_SESSION['pa_login_attempts'][$key] ?? [];
    $bucket = array_values(array_filter($bucket, static fn($time) => $now - (int) $time < $windowSeconds));
    if (count($bucket) >= $limit) {
        $_SESSION['pa_login_attempts'][$key] = $bucket;
        return false;
    }
    $bucket[] = $now;
    $_SESSION['pa_login_attempts'][$key] = $bucket;
    return true;
}

function pa_login_is_throttled(string $key, int $limit = 5, int $windowSeconds = 900): bool {
    $now = time();
    $bucket = $_SESSION['pa_login_attempts'][$key] ?? [];
    $bucket = array_values(array_filter($bucket, static fn($time) => $now - (int) $time < $windowSeconds));
    $_SESSION['pa_login_attempts'][$key] = $bucket;
    return count($bucket) >= $limit;
}

function pa_login_throttle_count(string $key, int $windowSeconds = 900): int {
    $now = time();
    $bucket = $_SESSION['pa_login_attempts'][$key] ?? [];
    $bucket = array_values(array_filter($bucket, static fn($time) => $now - (int) $time < $windowSeconds));
    $_SESSION['pa_login_attempts'][$key] = $bucket;
    return count($bucket);
}

function pa_login_throttle_clear(string $key): void {
    unset($_SESSION['pa_login_attempts'][$key]);
}

// ─── Session & Auth ─────────────────────────────────────────────────
function startSession(): void {
    pa_security_headers();
    if (session_status() !== PHP_SESSION_NONE) return;

    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    $secure = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'));
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();

    $now = time();
    if (isset($_SESSION['pa_idle_at']) && ($now - (int) $_SESSION['pa_idle_at']) > 1800) {
        $_SESSION = [];
        session_destroy();
        session_start();
    }
    $_SESSION['pa_idle_at'] = $now;
}

function isLoggedIn(): bool {
    startSession();
    return isset($_SESSION['user_id']);
}

function getCurrentUser(): ?array {
    if (!isLoggedIn()) return null;

    $userId = (int) $_SESSION['user_id'];
    $dbUser = Database::getInstance()->fetch(
        'SELECT user_id, username, email, role, is_active FROM users WHERE user_id = ? AND is_active = 1',
        [$userId]
    );

    if (!$dbUser) {
        $_SESSION = [];
        return null;
    }

    $role = strtoupper((string) $dbUser['role']);
    $_SESSION['role'] = $role;
    $_SESSION['user'] = [
        'user_id'  => (int) $dbUser['user_id'],
        'username' => (string) $dbUser['username'],
        'email'    => (string) ($dbUser['email'] ?? ''),
        'role'     => $role,
    ];

    return $_SESSION['user'];
}

function requireLogin(): void {
    if (!isLoggedIn()) {
        header('Location: ' . APP_URL . '/index.php');
        exit;
    }
}

function requireRole(string $role): void {
    requireLogin();
    $user = getCurrentUser();
    if (!$user || $user['role'] !== $role) {
        header('Location: ' . APP_URL . '/index.php?error=unauthorized');
        exit;
    }
}

function requireAnyRole(array $roles): void {
    requireLogin();
    $user = getCurrentUser();
    if (!$user || !in_array($user['role'], $roles)) {
        header('Location: ' . APP_URL . '/index.php?error=unauthorized');
        exit;
    }
}

function logout(): void {
    startSession();
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p["path"], $p["domain"], $p["secure"], $p["httponly"]);
    }
    session_destroy();
    header('Location: ' . APP_URL . '/index.php');
    exit;
}

date_default_timezone_set('Asia/Manila'); 
// ─── Security ───────────────────────────────────────────────────────
function sanitize(string $input): string {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

function maskEmail(string $email): string {
    $email = trim($email);
    if ($email === '') return '';

    $localPart = strstr($email, '@', true);
    if ($localPart === false) $localPart = $email;

    $length = strlen($localPart);
    if ($length <= 4) return str_repeat('*', $length);

    return str_repeat('*', $length - 4) . substr($localPart, -4);
}

function generateCsrfToken(): string {
    startSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(string $token): bool {
    startSession();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// ─── JSON Response ──────────────────────────────────────────────────
function jsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function jsonSuccess(array $data = [], string $message = 'Success'): void {
    jsonResponse(['success' => true, 'message' => $message, 'data' => $data]);
}

function jsonError(string $message, int $code = 400): void {
    jsonResponse(['success' => false, 'message' => $message], $code);
}

// ─── File Upload ────────────────────────────────────────────────────
function uploadImage(array $file, string $subdir = 'pets'): ?string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if (($file['size'] ?? 0) > MAX_FILE_SIZE) return null;

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return null;

    $info = @getimagesize($tmp);
    $mime = is_array($info) ? ($info['mime'] ?? '') : '';
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    if (!isset($allowed[$mime])) return null;
    if (($info[0] ?? 0) > 6000 || ($info[1] ?? 0) > 6000) return null;

    $subdir = preg_replace('/[^a-zA-Z0-9_-]/', '', $subdir) ?: 'pets';
    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $dir = UPLOAD_PATH . $subdir . '/';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
    $path = $dir . $filename;

    if (!move_uploaded_file($tmp, $path)) return null;
    @chmod($path, 0644);
    return 'uploads/' . $subdir . '/' . $filename;
}

// ─── Notifications ──────────────────────────────────────────────────
function createNotification($userId, $type, $title, $message, $link = '') {
    $db = Database::getInstance();
    return $db->query(
        "INSERT INTO notifications (user_id, type, title, message, link, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())",
        [$userId, $type, $title, $message, $link]
    );
}
function getUnreadNotificationCount(int $userId): int {
    $db = Database::getInstance();
    $result = $db->fetch("SELECT COUNT(*) as cnt FROM notifications WHERE user_id = ? AND is_read = 0", [$userId]);
    return $result ? (int)$result['cnt'] : 0;
}

function getUnreadMessageCount(int $userId): int {
    $db = Database::getInstance();
    $result = $db->fetch(
        "SELECT COUNT(*) as cnt FROM messages WHERE is_read = 0 AND sender_user_id != ?
         AND conversation_id IN (
             SELECT conversation_id FROM conversations
             WHERE adopter_id = ? OR shelter_id = ?
         )",
        [$userId, $userId, $userId]
    );
    return $result ? (int)$result['cnt'] : 0;
}

// ─── Helpers ────────────────────────────────────────────────────────
function formatAge(int $months): string {
    if ($months < 12) return $months . ' month' . ($months !== 1 ? 's' : '');
    $years = floor($months / 12);
    $rem = $months % 12;
    $str = $years . ' year' . ($years !== 1 ? 's' : '');
    if ($rem > 0) $str .= ' ' . $rem . ' mo';
    return $str;
}

function getPetPrimaryPhoto(int $petId): string {
    $db = Database::getInstance();
    $photo = $db->fetch("SELECT photo_url FROM pet_photos WHERE pet_id = ? AND is_primary = 1 LIMIT 1", [$petId]);
    if ($photo) return APP_URL . '/' . $photo['photo_url'];
    $any = $db->fetch("SELECT photo_url FROM pet_photos WHERE pet_id = ? LIMIT 1", [$petId]);
    if ($any) return APP_URL . '/' . $any['photo_url'];
    return APP_URL . '/assets/images/pet-placeholder.png';
}

function timeAgo(string $datetime): string {
    $time = strtotime($datetime);
    $diff = time() - $time;
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff/60) . 'm ago';
    if ($diff < 86400) return floor($diff/3600) . 'h ago';
    if ($diff < 604800) return floor($diff/86400) . 'd ago';
    return date('M j, Y', $time);
}

function statusBadge(string $status): string {
    $colors = [
        'Available'    => 'badge-success',
        'Pending'      => 'badge-warning',
        'Adopted'      => 'badge-info',
        'Removed'      => 'badge-danger',
        'Submitted'    => 'badge-primary',
        'Under Review' => 'badge-warning',
        'Validated'    => 'badge-success',
        'Approved'     => 'badge-success',
        'Rejected'     => 'badge-danger',
        'Cancelled'    => 'badge-secondary',
        'PENDING'      => 'badge-warning',
        'APPROVED'     => 'badge-success',
        'REJECTED'     => 'badge-danger',
    ];
    $cls = $colors[$status] ?? 'badge-secondary';
    return "<span class='badge $cls'>$status</span>";
}

function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

function flashMessage(string $type, string $msg): void {
    startSession();
    $_SESSION['flash'] = ['type' => $type, 'message' => $msg];
}

function getFlash(): ?array {
    startSession();
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

/* ─── Paste at bottom of: includes/functions.php ─── */

function pa_validate_email(string $email, ?string &$err = null): bool {
    $email = strtolower(trim($email));
    if ($email === '' || strlen($email) > 254)            { $err='Email is required.'; return false; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL))      { $err='Email format is invalid.'; return false; }
    if (!preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $email)) {
        $err='Email format is invalid.'; return false;
    }
    [$local, $domain] = explode('@', $email, 2);

    $allowed = trim((string)(getenv('PAWADOPT_ALLOWED_DOMAINS') ?: ''));
    if ($allowed !== '') {
        $list = array_filter(array_map('trim', explode(',', strtolower($allowed))));
        if ($list && !in_array($domain, $list, true)) {
            $err = 'Only emails from approved domains are accepted.'; return false;
        }
    }

    $blacklist = ['mailinator.com','tempmail.com','temp-mail.org','10minutemail.com',
        'guerrillamail.com','yopmail.com','sharklasers.com','trashmail.com',
        'trashmail.de','fakeinbox.com','getnada.com','maildrop.cc',
        'dispostable.com','mintemail.com','spamgourmet.com','mailnesia.com',
        'tempinbox.com','throwawaymail.com','jetable.org','spam4.me','grr.la',
        'mohmal.com','tempemail.com','spambox.us'];
    if (in_array($domain, $blacklist, true)) {
        $err = 'Disposable / temporary email addresses are not allowed.'; return false;
    }

    if (function_exists('checkdnsrr')) { @checkdnsrr($domain, 'MX'); }

    $err = null; return true;
}

function pa_validate_password(string $pw, ?string &$err = null): bool {
    if (strlen($pw) < 8) { $err='Password must be at least 8 characters.'; return false; }
    $classes = 0;
    if (preg_match('/[A-Z]/', $pw))         $classes++;
    if (preg_match('/[a-z]/', $pw))         $classes++;
    if (preg_match('/\d/',    $pw))         $classes++;
    if (preg_match('/[^A-Za-z0-9]/', $pw)) $classes++;
    if ($classes < 3) { $err='Password must include uppercase, lowercase, and a number or symbol.'; return false; }
    $err = null; return true;
}

function pa_fill_monthly_registration_chart(array $rows, int $range): array {
    $counts = [];
    foreach ($rows as $row) {
        $monthKey = (string) ($row['month_key'] ?? '');
        if ($monthKey !== '') {
            $counts[$monthKey] = (int) ($row['count'] ?? 0);
        }
    }

    if ($range <= 0) {
        ksort($counts);
        $result = [];
        foreach ($counts as $monthKey => $count) {
            $month = DateTimeImmutable::createFromFormat('!Y-m', $monthKey);
            $result[] = [
                'month' => $month ? $month->format('M Y') : $monthKey,
                'month_key' => $monthKey,
                'count' => $count,
            ];
        }
        return $result;
    }

    $start = new DateTimeImmutable('first day of this month');
    $start = $start->modify('-' . ($range - 1) . ' months');
    $result = [];
    for ($i = 0; $i < $range; $i++) {
        $month = $start->modify("+{$i} months");
        $monthKey = $month->format('Y-m');
        $result[] = [
            'month' => $month->format('M Y'),
            'month_key' => $monthKey,
            'count' => $counts[$monthKey] ?? 0,
        ];
    }
    return $result;
}

if (!function_exists('pa_get_csrf')) {
    function pa_get_csrf(): string {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['csrf'];
    }
    function pa_verify_csrf(): bool {
        return ($_POST['csrf'] ?? '') === ($_SESSION['csrf'] ?? '');
    }
}

/* In-app notification helper. If your project already has /api/notifications.php,
   route pa_create_notification through that API instead of touching the table directly. */
if (!function_exists('pa_create_notification')) {
    function pa_create_notification(
        int $userId, string $title, string $body, ?string $link = null, string $type = 'info'
    ): bool {
        try {
            $db = Database::getInstance();
            $db->execute(
                "INSERT INTO notifications (user_id, type, title, body, link_url, is_read)
                 VALUES (?, ?, ?, ?, ?, 0)",
                [$userId, $type, $title, $body, $link]
            );
            log_action($userId, 'notification', "$type: $title");
            return true;
        } catch (Throwable $e) {
            error_log('[pa_notify] ' . $e->getMessage());
            return false;
        }
    }
}
