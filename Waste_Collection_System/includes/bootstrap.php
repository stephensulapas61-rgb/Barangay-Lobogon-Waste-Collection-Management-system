<?php

require_once __DIR__ . '/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(WCS_DB_HOST, WCS_DB_USER, WCS_DB_PASSWORD, WCS_DB_NAME);
$db->set_charset('utf8mb4');

const WCS_REMEMBER_COOKIE = 'wcs_remember';
const WCS_REMEMBER_TTL = 2592000;

function h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function current_account(): ?array
{
    $account = $_SESSION['account'] ?? null;
    return is_array($account) ? $account : null;
}

function current_resident_profile(mysqli $db): array
{
    $account = current_account();
    if ($account === null || !isset($account['id'])) {
        return [];
    }

    $accountId = (int) $account['id'];
    $statement = $db->prepare(
        'SELECT ua.id, ua.full_name, ua.email, ua.phone, ua.address AS account_address,
                ua.status, ua.created_at, r.id AS resident_id, r.address AS resident_address,
                r.contact_number, r.purok, r.household_number
         FROM user_accounts ua
         LEFT JOIN residents r ON r.id = ua.resident_id
         WHERE ua.id = ? AND ua.role = \'resident\'
         LIMIT 1'
    );
    $statement->bind_param('i', $accountId);
    $statement->execute();
    $profile = $statement->get_result()->fetch_assoc() ?: [];
    $statement->close();

    if ($profile) {
        $profile['phone'] = $profile['contact_number'] ?: ($profile['phone'] ?? '');
        $profile['address'] = $profile['resident_address'] ?: ($profile['account_address'] ?? '');
    }
    return $profile;
}

function verify_csrf(): void
{
    $submittedToken = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';

    if (!is_string($submittedToken) || !is_string($sessionToken) || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        http_response_code(400);
        exit('The form expired. Reload the page and try again.');
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function clear_remember_token(mysqli $db): void
{
    $token = $_COOKIE[WCS_REMEMBER_COOKIE] ?? '';
    if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
        $tokenHash = hash('sha256', $token);
        $statement = $db->prepare('DELETE FROM account_remember_tokens WHERE token_hash = ?');
        $statement->bind_param('s', $tokenHash);
        $statement->execute();
        $statement->close();
    }

    setcookie(WCS_REMEMBER_COOKIE, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[WCS_REMEMBER_COOKIE]);
}

function issue_remember_token(mysqli $db, int $accountId): void
{
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + WCS_REMEMBER_TTL);
    $statement = $db->prepare(
        'INSERT INTO account_remember_tokens (user_account_id, token_hash, expires_at)
         VALUES (?, ?, ?)'
    );
    $statement->bind_param('iss', $accountId, $tokenHash, $expiresAt);
    $statement->execute();
    $statement->close();

    setcookie(WCS_REMEMBER_COOKIE, $token, [
        'expires' => time() + WCS_REMEMBER_TTL,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function restore_remembered_account(mysqli $db): void
{
    if (current_account() !== null) {
        return;
    }

    $token = $_COOKIE[WCS_REMEMBER_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return;
    }

    $tokenHash = hash('sha256', $token);
    $statement = $db->prepare(
        'SELECT ua.id, ua.full_name, ua.email, ua.role
         FROM account_remember_tokens art
         JOIN user_accounts ua ON ua.id = art.user_account_id
         WHERE art.token_hash = ? AND art.expires_at > NOW() AND ua.status = \'active\'
         LIMIT 1'
    );
    $statement->bind_param('s', $tokenHash);
    $statement->execute();
    $account = $statement->get_result()->fetch_assoc();
    $statement->close();

    if (!$account) {
        clear_remember_token($db);
        return;
    }

    session_regenerate_id(true);
    $_SESSION['account'] = [
        'id' => (int) $account['id'],
        'full_name' => $account['full_name'],
        'email' => $account['email'],
        'role' => $account['role'],
    ];
}

function ensure_current_account_remembered(mysqli $db): void
{
    $account = current_account();
    if ($account === null) {
        return;
    }

    $token = $_COOKIE[WCS_REMEMBER_COOKIE] ?? '';
    if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
        return;
    }

    issue_remember_token($db, (int) $account['id']);
}

restore_remembered_account($db);
ensure_current_account_remembered($db);

function require_role(string $role, string $loginPath): void
{
    $account = $_SESSION['account'] ?? null;

    if (!is_array($account) || ($account['role'] ?? '') !== $role) {
        header('Location: ' . $loginPath);
        exit;
    }
}

function log_activity(
    mysqli $db,
    ?int $actorId,
    string $actorRole,
    string $action,
    string $entityType,
    ?int $entityId = null,
    string $details = ''
): void {
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    $statement = $db->prepare(
        'INSERT INTO activity_logs (actor_account_id, actor_role, action, entity_type, entity_id, details, ip_address)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->bind_param('isssiss', $actorId, $actorRole, $action, $entityType, $entityId, $details, $ipAddress);
    $statement->execute();
    $statement->close();
}

function data_revision(mysqli $db): int
{
    $result = $db->query(
        "SELECT COALESCE((
             SELECT id
             FROM activity_logs
             WHERE action NOT IN (
                 'viewed', 'filtered', 'document_preview_added', 'document_preview_removed',
                 'signed_in', 'signed_out', 'sign_in_failed', 'password_change_failed'
             )
             ORDER BY id DESC
             LIMIT 1
         ), 0) AS revision"
    );
    return (int) $result->fetch_assoc()['revision'];
}

function log_page_view(mysqli $db, string $role, string $page): void
{
    $account = current_account();
    log_activity(
        $db,
        isset($account['id']) ? (int) $account['id'] : null,
        $role,
        'viewed',
        'page',
        null,
        $page
    );
}

function normalized_date_range(string $range): array
{
    $parts = preg_split('/\s+-\s+/', trim($range), 2);
    if (count($parts) === 2) {
        $start = strtotime(trim($parts[0]));
        $end = strtotime(trim($parts[1]));
        if ($start !== false && $end !== false && $start <= $end) {
            return [date('Y-m-d', $start), date('Y-m-d', $end)];
        }
    }

    return [date('Y-m-01'), date('Y-m-d')];
}

function normalized_purok(string $purok): string
{
    if (preg_match('/^Purok\s*-?\s*(\d+)$/i', trim($purok), $matches)) {
        return 'Purok - ' . $matches[1];
    }

    return trim($purok);
}
