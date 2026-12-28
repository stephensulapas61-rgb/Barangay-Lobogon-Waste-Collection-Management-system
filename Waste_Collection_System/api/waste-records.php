<?php

require_once __DIR__ . '/bootstrap.php';

$account = api_require_role('admin');
$method = api_method();

if ($method !== 'GET') {
    api_json(405, ['error' => 'Method not allowed. Only GET is supported.']);
}

$queryId = api_positive_id($_GET['id'] ?? null);
if ($queryId !== null) {
    $statement = $db->prepare(
        'SELECT wr.id, wr.resident_id, wr.user_account_id, wr.collection_date, wr.purok,
                wr.waste_type, wr.weight_kg, wr.status, wr.notes, wr.recorded_by,
                wr.created_at, wr.updated_at, r.full_name AS resident_name
         FROM waste_records wr
         LEFT JOIN residents r ON r.id = wr.resident_id
         WHERE wr.id = ?
         LIMIT 1'
    );
    $statement->bind_param('i', $queryId);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();
    if (!$row) {
        api_json(404, ['error' => 'Waste record not found.']);
    }
    api_json(200, ['data' => $row]);
}

$where = [];
$types = '';
$params = [];
if (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['date'])) {
    $where[] = 'wr.collection_date = ?';
    $types .= 's';
    $params[] = (string) $_GET['date'];
}
if (isset($_GET['status']) && in_array((string) $_GET['status'], ['pending', 'collected', 'cancelled'], true)) {
    $where[] = 'wr.status = ?';
    $types .= 's';
    $params[] = (string) $_GET['status'];
}

$sql = 'SELECT wr.id, wr.resident_id, wr.user_account_id, wr.collection_date, wr.purok,
               wr.waste_type, wr.weight_kg, wr.status, wr.notes, wr.recorded_by,
               wr.created_at, wr.updated_at, r.full_name AS resident_name
        FROM waste_records wr
        LEFT JOIN residents r ON r.id = wr.resident_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY wr.collection_date DESC, wr.id DESC';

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
