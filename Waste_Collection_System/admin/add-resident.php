<?php
require_once __DIR__ . '/../includes/resident_accounts.php';
require_role('admin', 'login.php');

$errors = [];
$form = [
    'full_name' => trim((string) ($_POST['full_name'] ?? '')),
    'email' => strtolower(trim((string) ($_POST['email'] ?? ''))),
    'phone' => trim((string) ($_POST['phone'] ?? '')),
    'address' => trim((string) ($_POST['address'] ?? '')),
    'purok' => trim((string) ($_POST['purok'] ?? '')),
    'household_number' => trim((string) ($_POST['household_number'] ?? '')),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if ($form['full_name'] === '' || strlen($form['full_name']) > 100) {
        $errors[] = 'Enter a resident name up to 100 characters.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || strlen($form['email']) > 100) {
        $errors[] = 'Enter a valid email address up to 100 characters.';
    }
    if ($form['phone'] === '' || strlen($form['phone']) > 30) {
        $errors[] = 'Enter a phone number up to 30 characters.';
    }
    if ($form['address'] === '' || strlen($form['address']) > 50) {
        $errors[] = 'Enter an address up to 50 characters.';
    }
    if (strlen($form['purok']) > 80 || strlen($form['household_number']) > 80) {
        $errors[] = 'Purok and household number must be at most 80 characters.';
    }
    if (strlen($password) < 10) {
        $errors[] = 'Set an initial password with at least 10 characters.';
    }
    if (!hash_equals($password, $confirmPassword)) {
        $errors[] = 'The password confirmation does not match.';
    }

    if (!$errors) {
        try {
            $admin = current_account();
            create_resident_account($db, $form + ['password' => $password], 'admin', (int) $admin['id']);
            header('Location: Resident_Registry.php?added=1');
            exit;
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() === 1062) {
                $errors[] = 'That email is already registered to an account.';
            } else {
                throw $error;
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Add New Resident - Barangay Lobogon</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="../asset/admin-sidebar.css" rel="stylesheet">
    <style>
        :root{--ink:#17231b;--muted:#68766d;--line:#e4ebe6;--green:#087c3d;--canvas:#f3f7f4}
        *{box-sizing:border-box}body{margin:0;background:var(--canvas);color:var(--ink);font-family:Inter,system-ui,-apple-system,"Segoe UI",sans-serif}
        .layout{min-height:100vh;display:grid;grid-template-columns:250px minmax(0,1fr)}.sidebar{background:#fff;border-right:1px solid var(--line);padding:24px 18px}
        main{padding:32px clamp(18px,4vw,56px)}.card-form{max-width:850px;background:#fff;border:1px solid var(--line);border-radius:16px;padding:clamp(20px,4vw,36px);box-shadow:0 5px 20px #173d2410}
        h1{font-size:27px;font-weight:800;margin:0 0 6px}.intro{color:var(--muted);margin-bottom:24px}.field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.field-grid label{font-weight:650;margin-bottom:6px}
        .actions{display:flex;gap:10px;margin-top:24px}@media(max-width:760px){.layout{grid-template-columns:1fr}.sidebar{border:0;border-bottom:1px solid var(--line);padding:14px}main{padding:22px 16px}}@media(max-width:560px){.field-grid{grid-template-columns:1fr}}
    </style>
<link rel="stylesheet" href="../asset/site-background.css">
<link rel="stylesheet" href="../asset/admin-portal-theme.css">
</head>
<body>
<div class="layout">
    <div class="sidebar"><?php $adminSidebarActive = 'residents'; require __DIR__ . '/../includes/admin-sidebar.php'; ?></div>
    <main>
        <section class="card-form">
            <h1>Add New Resident</h1>
            <p class="intro">Create a resident record and account for the resident portal.</p>
            <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?php echo h($error); ?></div><?php endforeach; ?>
            <form method="post" action="add-resident.php">
                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                <div class="field-grid">
                    <div><label for="full_name">Full name</label><input class="form-control" id="full_name" name="full_name" maxlength="100" required value="<?php echo h($form['full_name']); ?>"></div>
                    <div><label for="email">Email</label><input class="form-control" id="email" name="email" type="email" maxlength="100" required value="<?php echo h($form['email']); ?>"></div>
                    <div><label for="phone">Phone</label><input class="form-control" id="phone" name="phone" maxlength="30" required value="<?php echo h($form['phone']); ?>"></div>
                    <div><label for="address">Address</label><input class="form-control" id="address" name="address" maxlength="50" required value="<?php echo h($form['address']); ?>"></div>
                    <div><label for="purok">Purok</label><input class="form-control" id="purok" name="purok" maxlength="80" value="<?php echo h($form['purok']); ?>" placeholder="Purok - 1"></div>
                    <div><label for="household_number">Household number</label><input class="form-control" id="household_number" name="household_number" maxlength="80" value="<?php echo h($form['household_number']); ?>"></div>
                    <div><label for="password">Initial password</label><input class="form-control" id="password" name="password" type="password" minlength="10" required autocomplete="new-password"><div class="form-text">At least 10 characters; share it with the resident securely.</div></div>
                    <div><label for="confirm_password">Confirm password</label><input class="form-control" id="confirm_password" name="confirm_password" type="password" minlength="10" required autocomplete="new-password"></div>
                </div>
                <div class="actions"><button class="btn btn-success" type="submit"><i class="bi bi-person-plus"></i> Add Resident</button><a class="btn btn-outline-secondary" href="Resident_Household.php">Cancel</a></div>
            </form>
        </section>
    </main>
</div>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
