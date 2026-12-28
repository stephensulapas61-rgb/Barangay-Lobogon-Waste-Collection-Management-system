<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role('admin', 'login.php');
log_page_view($db, 'admin', 'database_backup');

const WCS_BACKUP_FORMAT = 'wcs-database-backup';
const WCS_BACKUP_VERSION = 1;
const WCS_BACKUP_MAX_UPLOAD_BYTES = 52428800;

function backup_directory(): string
{
    $configuredDirectory = getenv('WCS_BACKUP_DIR');
    $directory = is_string($configuredDirectory) && trim($configuredDirectory) !== ''
        ? trim($configuredDirectory)
        : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'wcs-database-backups';

    if (is_link($directory)) {
        throw new RuntimeException('The backup storage directory cannot be a symbolic link.');
    }
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('The private backup storage directory could not be created.');
    }

    $resolvedDirectory = realpath($directory);
    if ($resolvedDirectory === false || !is_dir($resolvedDirectory) || !is_writable($resolvedDirectory)) {
        throw new RuntimeException('The private backup storage directory is unavailable.');
    }

    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($documentRoot !== false) {
        $publicPath = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $documentRoot), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR;
        $storagePath = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolvedDirectory), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR;
        if (stripos($storagePath, $publicPath) === 0) {
            throw new RuntimeException('Backup storage must be outside the public web directory.');
        }
    }

    if (DIRECTORY_SEPARATOR !== '\\' && !chmod($resolvedDirectory, 0700)) {
        throw new RuntimeException('Private backup storage permissions could not be applied.');
    }

    return $resolvedDirectory;
}

function backup_schema(mysqli $db): array
{
    $schema = [];
    $tablesResult = $db->query('SHOW FULL TABLES');
    while ($tableRow = $tablesResult->fetch_row()) {
        if (($tableRow[1] ?? '') !== 'BASE TABLE') {
            continue;
        }

        $table = (string) $tableRow[0];
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new RuntimeException('A database table name is not supported by the backup tool.');
        }

        $columnsResult = $db->query('SHOW COLUMNS FROM `' . $table . '`');
        $columns = [];
        while ($columnRow = $columnsResult->fetch_assoc()) {
            $columns[] = (string) $columnRow['Field'];
        }
        $schema[$table] = $columns;
    }
    $tablesResult->free();
    ksort($schema, SORT_STRING);

    return $schema;
}

function backup_filename(): string
{
    return 'backup-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.json';
}

function backup_file_path(string $directory, string $filename): string
{
    if (!preg_match('/^backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.json$/', $filename)) {
        throw new InvalidArgumentException('Choose a valid backup file.');
    }

    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path) || !is_file($path) || realpath(dirname($path)) !== realpath($directory)) {
        throw new InvalidArgumentException('The selected backup file is unavailable.');
    }

    return $path;
}

function write_backup_file(string $directory, string $contents): string
{
    $filename = backup_filename();
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    $handle = fopen($path, 'x');
    if ($handle === false) {
        throw new RuntimeException('The backup file could not be created.');
    }

    try {
        if (fwrite($handle, $contents) !== strlen($contents)) {
            throw new RuntimeException('The backup file could not be written completely.');
        }
        if (!fflush($handle)) {
            throw new RuntimeException('The backup file could not be saved.');
        }
    } catch (Throwable $error) {
        fclose($handle);
        unlink($path);
        throw $error;
    }
    fclose($handle);

    if (DIRECTORY_SEPARATOR !== '\\' && !chmod($path, 0600)) {
        unlink($path);
        throw new RuntimeException('Private backup file permissions could not be applied.');
    }

    return $filename;
}

function create_backup_payload(mysqli $db, array $schema): array
{
    $tables = [];
    foreach ($schema as $table => $columns) {
        $quotedColumns = array_map(static function (string $column): string {
            return '`' . str_replace('`', '``', $column) . '`';
        }, $columns);
        $query = 'SELECT ' . implode(', ', $quotedColumns) . ' FROM `' . $table . '`';
        $result = $db->query($query);
        $rows = [];
        while ($row = $result->fetch_row()) {
            $rows[] = $row;
        }
        $result->free();
        $tables[$table] = ['columns' => $columns, 'rows' => $rows];
    }

    return [
        'format' => WCS_BACKUP_FORMAT,
        'version' => WCS_BACKUP_VERSION,
        'database' => WCS_DB_NAME,
        'created_at' => gmdate(DATE_ATOM),
        'tables' => $tables,
    ];
}

function validate_backup_payload(string $contents, array $schema): array
{
    try {
        $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new InvalidArgumentException('The uploaded file is not a valid JSON backup.');
    }

    if (!is_array($payload)
        || ($payload['format'] ?? null) !== WCS_BACKUP_FORMAT
        || ($payload['version'] ?? null) !== WCS_BACKUP_VERSION
        || !isset($payload['tables'])
        || !is_array($payload['tables'])) {
        throw new InvalidArgumentException('The uploaded file is not a supported database backup.');
    }

    $uploadedTables = $payload['tables'];
    $uploadedNames = array_keys($uploadedTables);
    $expectedNames = array_keys($schema);
    sort($uploadedNames, SORT_STRING);
    sort($expectedNames, SORT_STRING);
    if ($uploadedNames !== $expectedNames) {
        throw new InvalidArgumentException('The backup tables do not match this system database.');
    }

    foreach ($schema as $table => $expectedColumns) {
        $tableData = $uploadedTables[$table];
        if (!is_array($tableData)
            || !isset($tableData['columns'], $tableData['rows'])
            || !is_array($tableData['columns'])
            || !is_array($tableData['rows'])
            || array_values($tableData['columns']) !== $expectedColumns) {
            throw new InvalidArgumentException('The backup structure does not match the current database.');
        }

        foreach ($tableData['rows'] as $row) {
            if (!is_array($row) || count($row) !== count($expectedColumns)) {
                throw new InvalidArgumentException('The backup contains an invalid database record.');
            }
            foreach ($row as $value) {
                if (!is_scalar($value) && $value !== null) {
                    throw new InvalidArgumentException('The backup contains an unsupported field value.');
                }
                if (is_float($value) && !is_finite($value)) {
                    throw new InvalidArgumentException('The backup contains an invalid numeric value.');
                }
            }
        }
    }

    return $payload;
}

function restore_backup_payload(mysqli $db, array $schema, array $payload, int $accountId): void
{
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        $db->begin_transaction();
        try {
            foreach (array_keys($schema) as $table) {
                $db->query('DELETE FROM `' . $table . '`');
            }

            foreach ($schema as $table => $columns) {
                $rows = $payload['tables'][$table]['rows'];
                if (!$rows) {
                    continue;
                }

                $quotedColumns = array_map(static function (string $column): string {
                    return '`' . str_replace('`', '``', $column) . '`';
                }, $columns);
                $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                $statement = $db->prepare(
                    'INSERT INTO `' . $table . '` (' . implode(', ', $quotedColumns) . ') VALUES (' . $placeholders . ')'
                );
                $types = str_repeat('s', count($columns));

                foreach ($rows as $row) {
                    $bindArguments = [$types];
                    foreach ($row as $index => &$value) {
                        $bindArguments[] = &$value;
                    }
                    call_user_func_array([$statement, 'bind_param'], $bindArguments);
                    unset($value);
                    $statement->execute();
                }
                $statement->close();
            }

            log_activity($db, $accountId, 'admin', 'restored', 'database_backup', null, 'Restored database records from a backup');
            $db->commit();
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    } finally {
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
}

$backupDirectory = backup_directory();
$schema = backup_schema($db);
$errors = [];
$notice = '';
$account = current_account();
$accountId = (int) $account['id'];

if (isset($_GET['download'])) {
    $filename = is_string($_GET['download']) ? $_GET['download'] : '';
    $path = backup_file_path($backupDirectory, $filename);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, private');
    readfile($path);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    verify_csrf();
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';

    if ($action === 'create') {
        $payload = create_backup_payload($db, $schema);
        $contents = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $filename = write_backup_file($backupDirectory, $contents);
        log_activity($db, $accountId, 'admin', 'created', 'database_backup', null, 'Created backup ' . $filename);
        $notice = 'A database backup was created successfully.';
    } elseif ($action === 'upload') {
        $upload = $_FILES['backup_file'] ?? null;
        if (!is_array($upload) || (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $uploadError = (int) (is_array($upload) ? ($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE);
            $errors[] = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                ? 'The backup file exceeds the 50 MB upload limit.'
                : 'Select a backup JSON file to upload.';
        } elseif (!is_uploaded_file((string) $upload['tmp_name'])) {
            $errors[] = 'The uploaded backup could not be verified.';
        } else {
            $uploadSize = filesize((string) $upload['tmp_name']);
            if ($uploadSize === false || $uploadSize < 1 || $uploadSize > WCS_BACKUP_MAX_UPLOAD_BYTES) {
                $errors[] = 'Choose a backup file between 1 byte and 50 MB.';
            } else {
                $contents = file_get_contents((string) $upload['tmp_name']);
                if ($contents === false) {
                    throw new RuntimeException('The uploaded backup could not be read.');
                }
                try {
                    $payload = validate_backup_payload($contents, $schema);
                    $storedContents = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $filename = write_backup_file($backupDirectory, $storedContents);
                    log_activity($db, $accountId, 'admin', 'uploaded', 'database_backup', null, 'Uploaded backup ' . $filename);
                    $notice = 'The backup was validated and uploaded. Review it in the history before restoring.';
                } catch (InvalidArgumentException $error) {
                    $errors[] = $error->getMessage();
                }
            }
        }
    } elseif ($action === 'restore' || $action === 'delete') {
        $filename = is_string($_POST['filename'] ?? null) ? $_POST['filename'] : '';
        try {
            $path = backup_file_path($backupDirectory, $filename);
            if ($action === 'restore') {
                $fileSize = filesize($path);
                if ($fileSize === false) {
                    throw new RuntimeException('The selected backup size could not be read.');
                }
                $contents = file_get_contents($path);
                if ($contents === false) {
                    throw new RuntimeException('The selected backup could not be read.');
                }
                $payload = validate_backup_payload($contents, $schema);
                restore_backup_payload($db, $schema, $payload, $accountId);
                $notice = 'The database records were restored successfully.';
            } else {
                if (!unlink($path)) {
                    throw new RuntimeException('The selected backup could not be deleted.');
                }
                log_activity($db, $accountId, 'admin', 'deleted', 'database_backup', null, 'Deleted backup ' . $filename);
                $notice = 'The selected backup was deleted.';
            }
        } catch (InvalidArgumentException $error) {
            $errors[] = $error->getMessage();
        }
    } else {
        http_response_code(400);
        exit('Invalid backup action.');
    }
}

$history = [];
foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . 'backup-*.json') ?: [] as $path) {
    $filename = basename($path);
    if (is_link($path) || !preg_match('/^backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{16}\.json$/', $filename)) {
        continue;
    }
    $history[] = [
        'filename' => $filename,
        'created_at' => filemtime($path) ?: 0,
        'size' => filesize($path) ?: 0,
    ];
}
usort($history, static function (array $left, array $right): int {
    return $right['created_at'] <=> $left['created_at'];
});
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Database Backup &amp; Restore — Brgy. Lobogon Waste Collection Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../asset/admin-sidebar.css">
    <link rel="stylesheet" href="../asset/site-background.css">
    <link rel="stylesheet" href="../asset/admin-portal-theme.css">
    <link rel="stylesheet" href="../asset/admin-notification-bell.css">
    <style>
        body { margin: 0; color: #17231b; font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif; }
        .backup-card { max-width: 1160px; margin: 0 auto; padding: clamp(20px, 3vw, 34px); background: #fff; border: 1px solid #e4ebe6; border-radius: 16px; box-shadow: 0 5px 20px #173d2410; }
        .backup-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; margin-bottom: 24px; }
        .backup-header h1 { margin: 0 0 6px; font-size: clamp(23px, 3vw, 30px); font-weight: 800; }
        .backup-header p, .backup-help { color: #68766d; }
        .backup-section { padding: 22px 0; border-top: 1px solid #e7ede9; }
        .backup-section h2 { font-size: 18px; font-weight: 750; margin: 0 0 6px; }
        .backup-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
        .history-table th { color: #58675e; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; }
        .history-table td { vertical-align: middle; }
        .history-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 7px; }
        @media (max-width: 760px) { .backup-header { flex-direction: column; } .history-actions { justify-content: flex-start; } }
    </style>
</head>
<body>
<div class="admin-feature-layout">
    <?php $adminSidebarActive = 'database-backup'; require __DIR__ . '/../includes/admin-sidebar.php'; ?>
    <main class="admin-feature-main">
        <section class="backup-card" aria-labelledby="backupTitle">
            <header class="backup-header">
                <div>
                    <h1 id="backupTitle">Database Backup &amp; Restore</h1>
                    <p class="mb-0">Create secure copies of system records or restore from a verified backup.</p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <?php require __DIR__ . '/../includes/admin-notification-bell.php'; ?>
                </div>
            </header>

            <?php foreach ($errors as $error): ?><div class="alert alert-danger py-2" role="alert"><?php echo h($error); ?></div><?php endforeach; ?>
            <?php if ($notice !== ''): ?><div class="alert alert-success py-2" role="status"><?php echo h($notice); ?></div><?php endif; ?>

            <section class="backup-section" aria-labelledby="createBackupTitle">
                <h2 id="createBackupTitle"><i class="bi bi-database-down text-success me-2" aria-hidden="true"></i>Create a backup</h2>
                <p class="backup-help">Create a downloadable snapshot of all database tables and records.</p>
                <form method="post" class="backup-actions">
                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                    <input type="hidden" name="action" value="create">
                    <button class="btn btn-success" type="submit"><i class="bi bi-download me-1" aria-hidden="true"></i>Create Backup</button>
                </form>
            </section>

            <section class="backup-section" aria-labelledby="uploadBackupTitle">
                <h2 id="uploadBackupTitle"><i class="bi bi-cloud-arrow-up text-success me-2" aria-hidden="true"></i>Upload an existing backup</h2>
                <p class="backup-help">Upload a JSON backup from this system. It will be validated and added to backup history; restoring it is a separate action.</p>
                <form method="post" enctype="multipart/form-data" class="backup-actions">
                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                    <input type="hidden" name="action" value="upload">
                    <input type="hidden" name="MAX_FILE_SIZE" value="<?php echo WCS_BACKUP_MAX_UPLOAD_BYTES; ?>">
                    <input class="form-control" style="max-width: 430px" type="file" name="backup_file" accept=".json,application/json" required aria-label="Choose database backup file">
                    <button class="btn btn-outline-success" type="submit"><i class="bi bi-upload me-1" aria-hidden="true"></i>Upload Backup</button>
                </form>
                <p class="backup-help small mt-2 mb-0">Maximum file size: 50 MB. Uploaded files must match the current database structure.</p>
            </section>

            <section class="backup-section" aria-labelledby="backupHistoryTitle">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h2 id="backupHistoryTitle"><i class="bi bi-clock-history text-success me-2" aria-hidden="true"></i>Backup history</h2>
                        <p class="backup-help mb-0">Archives are stored outside the public web directory and only available to authenticated admins.</p>
                    </div>
                    <span class="badge text-bg-light"><?php echo count($history); ?> backup<?php echo count($history) === 1 ? '' : 's'; ?></span>
                </div>
                <?php if ($history): ?>
                    <div class="table-responsive">
                        <table class="table table-hover history-table align-middle mb-0">
                            <thead><tr><th>Backup file</th><th>Saved</th><th>Size</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                            <?php foreach ($history as $backup): ?>
                                <tr>
                                    <td><i class="bi bi-file-earmark-lock2 text-success me-1" aria-hidden="true"></i><?php echo h($backup['filename']); ?></td>
                                    <td><?php echo $backup['created_at'] ? h(date('M j, Y g:i A', $backup['created_at'])) : 'Unknown'; ?></td>
                                    <td><?php echo h(number_format($backup['size'] / 1024, 1)); ?> KB</td>
                                    <td>
                                        <div class="history-actions">
                                            <a class="btn btn-outline-secondary btn-sm" href="?download=<?php echo rawurlencode($backup['filename']); ?>"><i class="bi bi-download me-1" aria-hidden="true"></i>Download</a>
                                            <form method="post" onsubmit="return confirm('Restore all database records from this backup? Current records will be replaced.');">
                                                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                                <input type="hidden" name="action" value="restore">
                                                <input type="hidden" name="filename" value="<?php echo h($backup['filename']); ?>">
                                                <button class="btn btn-outline-success btn-sm" type="submit"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore</button>
                                            </form>
                                            <form method="post" onsubmit="return confirm('Permanently delete this backup file?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="filename" value="<?php echo h($backup['filename']); ?>">
                                                <button class="btn btn-outline-danger btn-sm" type="submit"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="text-secondary py-3">No backups have been created or uploaded yet.</div>
                <?php endif; ?>
            </section>
            <div class="alert alert-warning mb-0" role="note"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Restoring replaces all current database records. Create a fresh backup first if you may need to recover the current data.</div>
        </section>
    </main>
</div>
<?php require __DIR__ . '/../includes/refresh-button.php'; ?>
</body>
</html>
