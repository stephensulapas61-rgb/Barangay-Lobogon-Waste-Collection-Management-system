<?php
require_once __DIR__ . '/../includes/resident_accounts.php';

if (($_SESSION['account']['role'] ?? '') === 'resident') {
    header('Location: Dashboard.php');
    exit;
}
if (($_SESSION['account']['role'] ?? '') === 'admin') {
    header('Location: login.php');
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $resident = [
        'full_name' => trim($_POST['full_name'] ?? ''),
        'username' => trim($_POST['username'] ?? ''),
        'email' => strtolower(trim($_POST['email'] ?? '')),
        'phone' => trim($_POST['phone'] ?? ''),
        'household_number' => trim($_POST['household_number'] ?? ''),
        'address' => trim($_POST['address'] ?? ''),
        'purok' => trim($_POST['purok'] ?? ''),
        'password' => $_POST['password'] ?? '',
    ];
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($resident['full_name'] === '' || strlen($resident['full_name']) > 100) {
        $errors[] = 'Enter your name (up to 100 characters).';
    }
    if (!filter_var($resident['email'], FILTER_VALIDATE_EMAIL) || strlen($resident['email']) > 100) {
        $errors[] = 'Enter a valid email address (up to 100 characters).';
    }
    if ($resident['username'] !== '' && !preg_match('/^[A-Za-z0-9._-]{3,60}$/', $resident['username'])) {
        $errors[] = 'Username must be 3–60 characters and use only letters, numbers, dots, dashes, or underscores.';
    }
    if (strlen($resident['password']) < 10) {
        $errors[] = 'Choose a password with at least 10 characters.';
    }
    if (!hash_equals($resident['password'], $confirmPassword)) {
        $errors[] = 'The password confirmation does not match.';
    }
    if (
        strlen($resident['phone']) > 30 ||
        strlen($resident['address']) > 50 ||
        strlen($resident['purok']) > 80 ||
        strlen($resident['household_number']) > 80
    ) {
        $errors[] = 'Phone and address are too long, or household and purok details exceed 80 characters.';
    }

    if (!$errors) {
        try {
            $accountId = create_resident_account($db, $resident, 'resident', null);
            session_regenerate_id(true);
            $_SESSION['account'] = [
                'id' => $accountId,
                'full_name' => $resident['full_name'],
                'email' => $resident['email'],
                'role' => 'resident',
            ];
            log_activity($db, $accountId, 'resident', 'registered', 'account', $accountId, 'Resident account registered from the front end');
            log_activity($db, $accountId, 'resident', 'signed_in', 'account', $accountId, 'Resident signed in after registration');
            header('Location: Dashboard.php');
            exit;
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() === 1062) {
                $errors[] = 'That email address or username is already registered.';
            } else {
                throw $error;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create resident account</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #eaf5ee; margin: 0; padding: 2rem; color: #17231b; }
        main { max-width: 42rem; margin: 3vh auto; background: #fff; padding: 2rem; border-radius: 1rem; box-shadow: 0 1rem 2rem #102a1a1c; }
        .fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(15rem, 1fr)); gap: .8rem 1rem; }
        label { display: block; margin: .6rem 0 .3rem; font-weight: 600; }
        input { width: 100%; box-sizing: border-box; padding: .75rem; border: 1px solid #bac8bf; border-radius: .5rem; }
        button { margin-top: 1.25rem; border: 0; border-radius: .5rem; padding: .8rem 1rem; color: white; background: #087c3d; font-weight: 700; cursor: pointer; }
        .error { padding: .7rem; color: #8b1e1e; background: #fff1f1; border-radius: .4rem; margin: .5rem 0; }
    </style>
<link rel="stylesheet" href="../asset/site-background.css">
</head>
<body>
<main>
    <h1>Create a resident account</h1>
    <p>Register to view collection schedules and your waste records.</p>
    <?php foreach ($errors as $error): ?>
        <p class="error"><?php echo h($error); ?></p>
    <?php endforeach; ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
        <div class="fields">
            <div><label for="full_name">Full name</label><input id="full_name" name="full_name" maxlength="100" required value="<?php echo h($_POST['full_name'] ?? ''); ?>"></div>
            <div><label for="email">Email</label><input id="email" name="email" type="email" maxlength="100" required value="<?php echo h($_POST['email'] ?? ''); ?>"></div>
            <div><label for="username">Username (optional)</label><input id="username" name="username" maxlength="60" value="<?php echo h($_POST['username'] ?? ''); ?>"></div>
            <div><label for="phone">Phone</label><input id="phone" name="phone" maxlength="30" value="<?php echo h($_POST['phone'] ?? ''); ?>"></div>
            <div><label for="household_number">Household number</label><input id="household_number" name="household_number" maxlength="80" value="<?php echo h($_POST['household_number'] ?? ''); ?>"></div>
            <div><label for="purok">Purok</label><input id="purok" name="purok" maxlength="80" value="<?php echo h($_POST['purok'] ?? ''); ?>"></div>
            <div><label for="address">Address</label><input id="address" name="address" maxlength="50" required value="<?php echo h($_POST['address'] ?? ''); ?>"></div>
            <div><label for="password">Password (at least 10 characters)</label><input id="password" name="password" type="password" minlength="10" required></div>
            <div><label for="confirm_password">Confirm password</label><input id="confirm_password" name="confirm_password" type="password" minlength="10" required></div>
        </div>
        <button type="submit">Create account</button>
    </form>
    <p>Already registered? <a href="login.php">Log in</a></p>
</main>
</body>
</html>
