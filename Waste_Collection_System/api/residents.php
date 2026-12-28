<?php

require_once __DIR__ . '/bootstrap.php';

$account = api_require_role('admin');
$method = api_method();
$body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? api_read_json() : [];
$queryId = api_positive_id($_GET['id'] ?? null);

if ($method === 'GET') {
    if ($queryId !== null) {
        $statement = $db->prepare(
            'SELECT id, full_name, address, contact_number, email, purok, household_number,
                    account_status, created_at, updated_at
             FROM residents WHERE id = ? LIMIT 1'
        );
        $statement->bind_param('i', $queryId);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!$row) {
            api_json(404, ['error' => 'Resident not found.']);
        }
        api_json(200, ['data' => $row]);
    }

    $status = trim((string) ($_GET['status'] ?? ''));
    $sql = 'SELECT id, full_name, address, contact_number, email, purok, household_number,
                   account_status, created_at, updated_at
            FROM residents';
    $statement = null;
    if ($status !== '') {
        $sql .= ' WHERE account_status = ?';
        $sql .= ' ORDER BY id DESC';
        $statement = $db->prepare($sql);
        $statement->bind_param('s', $status);
    } else {
        $sql .= ' ORDER BY id DESC';
        $statement = $db->prepare($sql);
    }
    $statement->execute();
    $result = $statement->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $statement->close();
    api_json(200, ['data' => $rows]);
}

if ($method === 'POST') {
    $fullName = trim((string) ($body['full_name'] ?? ''));
    $address = trim((string) ($body['address'] ?? ''));
    $contactNumber = trim((string) ($body['contact_number'] ?? ''));
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $purok = trim((string) ($body['purok'] ?? ''));
    $householdNumber = trim((string) ($body['household_number'] ?? ''));

    if ($fullName === '' || strlen($fullName) > 100) {
        api_json(422, ['error' => 'full_name is required and must be at most 100 characters.']);
    }
    if ($address === '' || strlen($address) > 50) {
        api_json(422, ['error' => 'address is required and must be at most 50 characters.']);
    }
    if (strlen($contactNumber) > 30) {
        api_json(422, ['error' => 'contact_number must be at most 30 characters.']);
    }
    if ($email === '' || strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        api_json(422, ['error' => 'email must be a valid address of at most 100 characters.']);
    }
    if (strlen($purok) > 80 || strlen($householdNumber) > 80) {
        api_json(422, ['error' => 'purok and household_number must be at most 80 characters.']);
    }

    $db->begin_transaction();
    try {
        $check = $db->prepare("SELECT id FROM residents WHERE email = ? AND account_status <> 'rejected' LIMIT 1");
        $check->bind_param('s', $email);
        $check->execute();
        $exists = (bool) $check->get_result()->fetch_assoc();
        $check->close();
        if ($exists) {
            $db->rollback();
            api_json(409, ['error' => 'A resident with this email already exists.']);
        }

        $statement = $db->prepare(
            'INSERT INTO residents
             (full_name, address, contact_number, email, purok, household_number, account_status)
             VALUES (?, ?, ?, ?, NULLIF(?, ""), NULLIF(?, ""), "active")'
        );
        $statement->bind_param('ssssss', $fullName, $address, $contactNumber, $email, $purok, $householdNumber);
        $statement->execute();
        $id = (int) $statement->insert_id;
        $statement->close();
        log_activity($db, (int) $account['id'], 'admin', 'created', 'resident', $id, 'Created resident via API');
        $db->commit();
        api_json(201, ['data' => ['id' => $id]]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to create resident.']);
    }
}

if ($method === 'PUT' || $method === 'PATCH') {
    if ($queryId === null) {
        api_json(400, ['error' => 'A valid id query parameter is required.']);
    }
    $allowed = ['full_name', 'address', 'contact_number', 'email', 'purok', 'household_number', 'account_status'];
    $fields = [];
    $types = '';
    $values = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $body)) {
            continue;
        }
        $value = is_string($body[$field]) ? trim($body[$field]) : '';
        if ($field === 'full_name' && (strlen($value) === 0 || strlen($value) > 100)) {
            api_json(422, ['error' => 'full_name must be between 1 and 100 characters.']);
        }
        if ($field === 'address' && (strlen($value) === 0 || strlen($value) > 50)) {
            api_json(422, ['error' => 'address must be between 1 and 50 characters.']);
        }
        if ($field === 'contact_number' && strlen($value) > 30) {
            api_json(422, ['error' => 'contact_number must be at most 30 characters.']);
        }
        if (in_array($field, ['purok', 'household_number'], true) && strlen($value) > 80) {
            api_json(422, ['error' => $field . ' must be at most 80 characters.']);
        }
        if ($field === 'email') {
            $value = strtolower($value);
            if (!filter_var($value, FILTER_VALIDATE_EMAIL) || strlen($value) > 100) {
                api_json(422, ['error' => 'email must be a valid address of at most 100 characters.']);
            }
        }
        if ($field === 'account_status' && !in_array($value, ['active', 'inactive', 'pending', 'rejected'], true)) {
            api_json(422, ['error' => 'account_status is invalid.']);
        }
        $fields[] = '`' . $field . '` = NULLIF(?, "")';
        $types .= 's';
        $values[] = $value;
    }
    if (!$fields) {
        api_json(422, ['error' => 'Provide at least one supported field.']);
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare('UPDATE residents SET ' . implode(', ', $fields) . ' WHERE id = ?');
        $types .= 'i';
        $values[] = $queryId;
        $statement->bind_param($types, ...$values);
        $statement->execute();
        $changed = $statement->affected_rows > 0;
        $statement->close();
        if (!$changed) {
            $exists = $db->prepare('SELECT id FROM residents WHERE id = ? LIMIT 1');
            $exists->bind_param('i', $queryId);
            $exists->execute();
            $found = (bool) $exists->get_result()->fetch_assoc();
            $exists->close();
            if (!$found) {
                $db->rollback();
                api_json(404, ['error' => 'Resident not found.']);
            }
        }
        if (array_key_exists('full_name', $body) || array_key_exists('email', $body)) {
            $accountName = array_key_exists('full_name', $body) ? trim((string) $body['full_name']) : null;
            $accountEmail = array_key_exists('email', $body) ? strtolower(trim((string) $body['email'])) : null;
            if ($accountName !== null) {
                $sync = $db->prepare('UPDATE user_accounts SET full_name = ? WHERE resident_id = ? AND role = "resident"');
                $sync->bind_param('si', $accountName, $queryId);
                $sync->execute();
                $sync->close();
            }
            if ($accountEmail !== null) {
                $sync = $db->prepare('UPDATE user_accounts SET email = ? WHERE resident_id = ? AND role = "resident"');
                $sync->bind_param('si', $accountEmail, $queryId);
                $sync->execute();
                $sync->close();
            }
        }
        log_activity($db, (int) $account['id'], 'admin', 'updated', 'resident', $queryId, 'Updated resident via API');
        $db->commit();
        api_json(200, ['data' => ['id' => $queryId]]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to update resident.']);
    }
}

if ($method === 'DELETE') {
    if ($queryId === null) {
        api_json(400, ['error' => 'A valid id query parameter is required.']);
    }
    $db->begin_transaction();
    try {
        $statement = $db->prepare("UPDATE residents SET account_status = 'inactive' WHERE id = ?");
        $statement->bind_param('i', $queryId);
        $statement->execute();
        $changed = $statement->affected_rows > 0;
        $statement->close();
        if (!$changed) {
            $db->rollback();
            api_json(404, ['error' => 'Resident not found or already inactive.']);
        }
        $accountUpdate = $db->prepare("UPDATE user_accounts SET status = 'inactive' WHERE resident_id = ?");
        $accountUpdate->bind_param('i', $queryId);
        $accountUpdate->execute();
        $accountUpdate->close();
        log_activity($db, (int) $account['id'], 'admin', 'deleted', 'resident', $queryId, 'Soft-deactivated resident via API');
        $db->commit();
        api_json(200, ['data' => ['id' => $queryId, 'account_status' => 'inactive']]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to deactivate resident.']);
    }
}

api_json(405, ['error' => 'Method not allowed.']);
