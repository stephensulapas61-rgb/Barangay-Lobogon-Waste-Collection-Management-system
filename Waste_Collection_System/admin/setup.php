<?php
require_once __DIR__ . '/../includes/config.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

if (($_SESSION['account']['role'] ?? '') === 'admin') {
    header('Location: Admin_Overview.php');
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$server = new mysqli(WCS_DB_HOST, WCS_DB_USER, WCS_DB_PASSWORD);
$server->set_charset('utf8mb4');
$server->query('CREATE DATABASE IF NOT EXISTS `' . WCS_DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$server->select_db(WCS_DB_NAME);

$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($schema === false) {
    throw new RuntimeException('The database schema file could not be read.');
}
$server->multi_query($schema);
do {
    if ($result = $server->store_result()) {
        $result->free();
    }
} while ($server->more_results() && $server->next_result());

$columnsToEnsure = [
    'user_accounts' => [
        'phone' => 'VARCHAR(40) NULL',
        'address' => 'VARCHAR(255) NULL',
        'office_code' => 'VARCHAR(40) NULL',
    ],
    'residents' => [
        'purok' => 'VARCHAR(80) NULL',
        'household_number' => 'VARCHAR(80) NULL',
        'account_status' => "VARCHAR(20) NOT NULL DEFAULT 'active'",
        'created_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    'collection_schedule' => [
        'start_time' => 'TIME NULL',
        'end_time' => 'TIME NULL',
        'notes' => 'TEXT NULL',
        'created_by' => 'INT(11) NULL',
        'created_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
    'waste_records' => [
        'resident_id' => 'INT(11) NULL',
        'user_account_id' => 'INT(11) NULL',
        'status' => "ENUM('pending', 'collected', 'cancelled') NOT NULL DEFAULT 'collected'",
        'notes' => 'TEXT NULL',
        'updated_at' => 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ],
];

foreach ($columnsToEnsure as $table => $columns) {
    foreach ($columns as $column => $definition) {
        $check = $server->prepare(
            'SELECT COUNT(*) AS total FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $check->bind_param('ss', $table, $column);
        $check->execute();
        $exists = (int) $check->get_result()->fetch_assoc()['total'] > 0;
        $check->close();

        if (!$exists) {
            $server->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }
}

$residentIndex = $server->query("SHOW INDEX FROM waste_records WHERE Key_name = 'idx_waste_records_resident'");
if ($residentIndex->num_rows === 0) {
    $server->query('ALTER TABLE waste_records ADD KEY idx_waste_records_resident (resident_id)');
}
$residentIndex->free();

$accountIndex = $server->query("SHOW INDEX FROM waste_records WHERE Key_name = 'idx_waste_records_account'");
if ($accountIndex->num_rows === 0) {
    $server->query('ALTER TABLE waste_records ADD KEY idx_waste_records_account (user_account_id)');
}
$accountIndex->free();

$server->query(
    "ALTER TABLE waste_records
     MODIFY status ENUM('pending', 'collected', 'cancelled') NOT NULL DEFAULT 'collected'"
);

$adminCountResult = $server->query("SELECT COUNT(*) AS total FROM user_accounts WHERE role = 'admin'");
if ((int) $adminCountResult->fetch_assoc()['total'] > 0) {
    header('Location: login.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        http_response_code(400);
        exit('The form expired. Reload the page and try again.');
    }

    $name = trim($_POST['full_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($name === '' || strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter your name and a valid email address.';
    }
    if (strlen($password) < 10) {
        $errors[] = 'Choose a password with at least 10 characters.';
    }
    if (!hash_equals($password, $confirmPassword)) {
        $errors[] = 'The password confirmation does not match.';
    }

    if (!$errors) {
        $statement = $server->prepare(
            "INSERT INTO user_accounts (full_name, email, password_hash, role, status)
             VALUES (?, ?, ?, 'admin', 'active')"
        );
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $statement->bind_param('sss', $name, $email, $passwordHash);
        $statement->execute();
        $adminId = (int) $statement->insert_id;
        $statement->close();

        $log = $server->prepare(
            "INSERT INTO activity_logs (actor_account_id, actor_role, action, entity_type, entity_id, details, ip_address)
             VALUES (?, 'admin', 'created', 'admin_account', ?, 'Initial administrator account created', ?)"
        );
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
        $log->bind_param('iis', $adminId, $adminId, $ipAddress);
        $log->execute();
        $log->close();

        $_SESSION['account'] = [
            'id' => $adminId,
            'full_name' => $name,
            'email' => $email,
            'role' => 'admin',
        ];
        session_regenerate_id(true);
        header('Location: Admin_Overview.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set Up Brgy. Lobogon Waste Collection Management System</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #eef5f1; margin: 0; padding: 2rem; color: #17231b; }
        main { max-width: 34rem; margin: 4vh auto; background: white; padding: 2rem; border-radius: 1rem; box-shadow: 0 1rem 2rem #102a1a1c; }
        label { display: block; margin: 1rem 0 .35rem; font-weight: 600; }
        input { width: 100%; box-sizing: border-box; padding: .8rem; border: 1px solid #bac8bf; border-radius: .5rem; }
        button { margin-top: 1.5rem; border: 0; border-radius: .5rem; padding: .85rem 1rem; color: white; background: #087c3d; font-weight: 700; cursor: pointer; }
        .error { padding: .7rem; color: #8b1e1e; background: #fff1f1; border-radius: .4rem; margin: .5rem 0; }
        .hint { color: #53645a; line-height: 1.5; }
    </style>
<link rel="stylesheet" href="../asset/site-background.css">
<link rel="stylesheet" href="../asset/admin-portal-theme.css">
</head>
<body>
<main>
    <h1>Set up the admin account</h1>
    <p class="hint">The database is ready. Create the first administrator account to finish setup.</p>
    <?php foreach ($errors as $error): ?>
        <p class="error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endforeach; ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
        <label for="full_name">Full name</label>
        <input id="full_name" name="full_name" required value="<?php echo htmlspecialchars($_POST['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
        <label for="email">Admin email</label>
        <input id="email" name="email" type="email" required value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
        <label for="password">Password (at least 10 characters)</label>
        <input id="password" name="password" type="password" minlength="10" required>
        <label for="confirm_password">Confirm password</label>
        <input id="confirm_password" name="confirm_password" type="password" minlength="10" required>
        <button type="submit">Create admin account</button>
    </form>
</main>
</body>
</html>
