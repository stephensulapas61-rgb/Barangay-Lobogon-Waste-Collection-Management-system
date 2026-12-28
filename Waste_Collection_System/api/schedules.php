<?php

require_once __DIR__ . '/bootstrap.php';

$account = api_require_role('admin');
$method = api_method();
$body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? api_read_json() : [];
$queryId = api_positive_id($_GET['id'] ?? null);

if ($method === 'GET') {
    if ($queryId !== null) {
        $statement = $db->prepare(
            'SELECT id, zone, waste_type, collection_date, status, start_time, end_time, notes, created_by, created_at, updated_at
             FROM collection_schedule WHERE id = ? LIMIT 1'
        );
        $statement->bind_param('i', $queryId);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();
        if (!$row) {
            api_json(404, ['error' => 'Collection schedule not found.']);
        }
        api_json(200, ['data' => $row]);
    }

    $where = [];
    $types = '';
    $params = [];
    if (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['date'])) {
        $where[] = 'collection_date = ?';
        $types .= 's';
        $params[] = (string) $_GET['date'];
    }
    if (isset($_GET['status']) && is_string($_GET['status'])) {
        $where[] = 'LOWER(status) = LOWER(?)';
        $types .= 's';
        $params[] = trim((string) $_GET['status']);
    }

    $sql = 'SELECT id, zone, waste_type, collection_date, status, start_time, end_time, notes, created_by, created_at, updated_at
            FROM collection_schedule';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY collection_date, COALESCE(start_time, \'00:00:00\'), id';

    $statement = $db->prepare($sql);
    if ($params) {
        $statement->bind_param($types, ...$params);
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
    $zone = trim((string) ($body['zone'] ?? ''));
    $wasteType = trim((string) ($body['waste_type'] ?? ''));
    $date = trim((string) ($body['collection_date'] ?? ''));
    $status = trim((string) ($body['status'] ?? 'Upcoming'));
    $startTime = trim((string) ($body['start_time'] ?? ''));
    $endTime = trim((string) ($body['end_time'] ?? ''));
    $notes = trim((string) ($body['notes'] ?? ''));

    $dateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dateValue || $dateValue->format('Y-m-d') !== $date) {
        api_json(422, ['error' => 'collection_date must use YYYY-MM-DD format.']);
    }
    if ($zone === '' || strlen($zone) > 50 || $wasteType === '' || strlen($wasteType) > 100) {
        api_json(422, ['error' => 'zone and waste_type are required and must respect field limits.']);
    }
    if (strlen($status) > 50) {
        api_json(422, ['error' => 'status must be at most 50 characters.']);
    }
    if ($startTime !== '' && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $startTime)) {
        api_json(422, ['error' => 'start_time must use HH:MM:SS format.']);
    }
    if ($endTime !== '' && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $endTime)) {
        api_json(422, ['error' => 'end_time must use HH:MM:SS format.']);
    }

    $db->begin_transaction();
    try {
        $statement = $db->prepare(
            'INSERT INTO collection_schedule
             (zone, waste_type, collection_date, status, start_time, end_time, notes, created_by)
             VALUES (?, ?, ?, ?, NULLIF(?, ""), NULLIF(?, ""), NULLIF(?, ""), ?)'
        );
        $accountId = (int) $account['id'];
        $statement->bind_param('sssssssi', $zone, $wasteType, $date, $status, $startTime, $endTime, $notes, $accountId);
        $statement->execute();
        $id = (int) $statement->insert_id;
        $statement->close();
        log_activity($db, $accountId, 'admin', 'created', 'collection_schedule', $id, 'Created collection schedule via API');
        $db->commit();
        api_json(201, ['data' => ['id' => $id]]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to create collection schedule.']);
    }
}

if ($method === 'PUT' || $method === 'PATCH') {
    if ($queryId === null) {
        api_json(400, ['error' => 'A valid id query parameter is required.']);
    }
    $allowed = ['zone', 'waste_type', 'collection_date', 'status', 'start_time', 'end_time', 'notes'];
    $fields = [];
    $types = '';
    $values = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $body)) {
            continue;
        }
        $value = trim((string) $body[$field]);
        if ($field === 'zone' && (strlen($value) === 0 || strlen($value) > 50)) {
            api_json(422, ['error' => 'zone must be between 1 and 50 characters.']);
        }
        if ($field === 'waste_type' && (strlen($value) === 0 || strlen($value) > 100)) {
            api_json(422, ['error' => 'waste_type must be between 1 and 100 characters.']);
        }
        if ($field === 'status' && strlen($value) > 50) {
            api_json(422, ['error' => 'status must be at most 50 characters.']);
        }
        if ($field === 'collection_date') {
            $dateValue = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$dateValue || $dateValue->format('Y-m-d') !== $value) {
                api_json(422, ['error' => 'collection_date must use YYYY-MM-DD format.']);
            }
        }
        if (in_array($field, ['start_time', 'end_time'], true) && $value !== '' && !preg_match('/^\d{2}:\d{2}:\d{2}$/', $value)) {
            api_json(422, ['error' => $field . ' must use HH:MM:SS format.']);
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
        $statement = $db->prepare('UPDATE collection_schedule SET ' . implode(', ', $fields) . ' WHERE id = ?');
        $types .= 'i';
        $values[] = $queryId;
        $statement->bind_param($types, ...$values);
        $statement->execute();
        $changed = $statement->affected_rows > 0;
        $statement->close();
        if (!$changed) {
            $exists = $db->prepare('SELECT id FROM collection_schedule WHERE id = ? LIMIT 1');
            $exists->bind_param('i', $queryId);
            $exists->execute();
            $found = (bool) $exists->get_result()->fetch_assoc();
            $exists->close();
            if (!$found) {
                $db->rollback();
                api_json(404, ['error' => 'Collection schedule not found.']);
            }
        }
        log_activity($db, (int) $account['id'], 'admin', 'updated', 'collection_schedule', $queryId, 'Updated collection schedule via API');
        $db->commit();
        api_json(200, ['data' => ['id' => $queryId]]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to update collection schedule.']);
    }
}

if ($method === 'DELETE') {
    if ($queryId === null) {
        api_json(400, ['error' => 'A valid id query parameter is required.']);
    }
    $db->begin_transaction();
    try {
        $statement = $db->prepare('DELETE FROM collection_schedule WHERE id = ?');
        $statement->bind_param('i', $queryId);
        $statement->execute();
        $changed = $statement->affected_rows > 0;
        $statement->close();
        if (!$changed) {
            $db->rollback();
            api_json(404, ['error' => 'Collection schedule not found.']);
        }
        log_activity($db, (int) $account['id'], 'admin', 'deleted', 'collection_schedule', $queryId, 'Deleted collection schedule via API');
        $db->commit();
        api_json(200, ['data' => ['id' => $queryId]]);
    } catch (Throwable $error) {
        $db->rollback();
        api_json(500, ['error' => 'Unable to delete collection schedule.']);
    }
}

api_json(405, ['error' => 'Method not allowed.']);
