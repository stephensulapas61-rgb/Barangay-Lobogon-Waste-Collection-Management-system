<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$role = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['role'] ?? '')
    : ($_GET['role'] ?? '');
if (!in_array($role, ['resident', 'admin'], true)) {
    http_response_code(400);
    exit('Invalid account type.');
}

$errors = [];
$notice = '';
$emailValue = '';
$resetComplete = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $emailValue = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
    $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    if (!filter_var($emailValue, FILTER_VALIDATE_EMAIL) || strlen($emailValue) > 190) {
        $errors[] = 'Enter a valid account email address.';
    }
    if ($currentPassword === '') {
        $errors[] = 'Enter your current password.';
    }
    if (strlen($newPassword) < 10) {
        $errors[] = 'Choose a new password with at least 10 characters.';
    }
    if (!hash_equals($newPassword, $confirmPassword)) {
        $errors[] = 'The new password confirmation does not match.';
    }

    if (!$errors) {
        $findAccount = $db->prepare(
            "SELECT id, password_hash FROM user_accounts
             WHERE email = ? AND role = ? AND status = 'active' LIMIT 1"
        );
        $findAccount->bind_param('ss', $emailValue, $role);
        $findAccount->execute();
        $account = $findAccount->get_result()->fetch_assoc();
        $findAccount->close();

        if (!$account || !password_verify($currentPassword, $account['password_hash'])) {
            $errors[] = 'Email or current password is incorrect, or this account is inactive.';
            log_activity($db, null, $role, 'password_change_failed', 'account', null, 'Password change verification failed');
        } else {
            $accountId = (int) $account['id'];
            $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $db->begin_transaction();
            try {
                $updatePassword = $db->prepare(
                    "UPDATE user_accounts SET password_hash = ?
                     WHERE id = ? AND role = ? AND status = 'active'"
                );
                $updatePassword->bind_param('sis', $passwordHash, $accountId, $role);
                $updatePassword->execute();
                $updated = $updatePassword->affected_rows;
                $updatePassword->close();

                if ($updated !== 1) {
                    throw new RuntimeException('The password could not be saved for this active account.');
                }

                log_activity($db, $accountId, $role, 'changed_password', 'account', $accountId, 'Password changed from the login recovery form');
                $db->commit();
                $resetComplete = true;
                $emailValue = '';
                $notice = 'Your new password has been saved. You can now log in.';
            } catch (Throwable $error) {
                $db->rollback();
                throw $error;
            }
        }
    }
}

$loginPath = $role === 'admin' ? '../admin/login.php' : 'login.php';
$accountLabel = $role === 'admin' ? 'administrator' : 'resident';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Change password</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #eaf5ee; margin: 0; min-height: 100vh; padding: 1rem; display: grid; place-items: center; color: #17231b; }
        main { width: 100%; max-width: 32rem; margin: 0; background: #fff; padding: 2rem; border-radius: 1rem; box-shadow: 0 1rem 2rem #102a1a1c; }
        label { display: block; margin: .8rem 0 .3rem; font-weight: 600; }
        input { width: 100%; box-sizing: border-box; padding: .75rem; border: 1px solid #bac8bf; border-radius: .5rem; }
        button { width: 100%; margin-top: 1.25rem; border: 0; border-radius: .5rem; padding: .8rem 1rem; color: white; background: #087c3d; font-weight: 700; cursor: pointer; }
        .error { padding: .7rem; color: #8b1e1e; background: #fff1f1; border-radius: .4rem; margin: .5rem 0; }
        .notice { padding: .7rem; color: #155724; background: #e8f5e9; border-radius: .4rem; margin: .5rem 0; }
        .identity-note { padding: .7rem; color: #17456b; background: #eef7ff; border-radius: .4rem; margin: .5rem 0; }
    </style>
<link rel="stylesheet" href="../asset/site-background.css">
</head>
<body>
<main>
    <h1><?php echo $resetComplete ? 'Password saved' : 'Reset password'; ?></h1>
    <p>Update the password for your <?php echo h($accountLabel); ?> account.</p>
    <?php if (!$resetComplete): ?>
        <p class="identity-note">To verify it is you, enter your account email and current password. Then choose and confirm a new password.</p>
    <?php endif; ?>
    <?php foreach ($errors as $error): ?>
        <p class="error" role="alert"><?php echo h($error); ?></p>
    <?php endforeach; ?>
    <?php if ($notice !== ''): ?>
        <p class="notice" role="status"><?php echo h($notice); ?></p>
    <?php endif; ?>

    <?php if (!$resetComplete): ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
            <input type="hidden" name="role" value="<?php echo h($role); ?>">
            <label for="email">Account email</label>
            <input id="email" name="email" type="email" maxlength="190" required autocomplete="username" value="<?php echo h($emailValue); ?>">
            <label for="current_password">Current password</label>
            <input id="current_password" name="current_password" type="password" required autocomplete="current-password">
            <label for="new_password">New password (at least 10 characters)</label>
            <input id="new_password" name="new_password" type="password" minlength="10" required autocomplete="new-password">
            <label for="confirm_password">Confirm new password</label>
            <input id="confirm_password" name="confirm_password" type="password" minlength="10" required autocomplete="new-password">
            <button type="submit">Save password</button>
        </form>
    <?php endif; ?>
    <p><a href="<?php echo h($loginPath); ?>">Back to log in</a></p>
</main>
</body>
</html>
