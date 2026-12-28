<?php

require_once __DIR__ . '/bootstrap.php';

function create_resident_account(mysqli $db, array $resident, string $actorRole, ?int $actorId): int
{
    $db->begin_transaction();

    try {
        $email = strtolower(trim($resident['email']));
        $findResident = $db->prepare('SELECT id FROM residents WHERE email = ? LIMIT 1');
        $findResident->bind_param('s', $email);
        $findResident->execute();
        $existingResident = $findResident->get_result()->fetch_assoc();
        $findResident->close();

        $fullName = trim($resident['full_name']);
        $address = trim($resident['address']);
        $phone = trim($resident['phone']);
        $purok = trim($resident['purok']);
        $householdNumber = trim($resident['household_number']);

        if ($existingResident) {
            $residentId = (int) $existingResident['id'];
            $updateResident = $db->prepare(
                'UPDATE residents
                 SET full_name = ?, address = ?, contact_number = ?, purok = ?, household_number = ?, account_status = ?
                 WHERE id = ?'
            );
            $status = 'active';
            $updateResident->bind_param('ssssssi', $fullName, $address, $phone, $purok, $householdNumber, $status, $residentId);
            $updateResident->execute();
            $updateResident->close();
        } else {
            $insertResident = $db->prepare(
                'INSERT INTO residents (full_name, address, contact_number, email, purok, household_number, account_status)
                 VALUES (?, ?, ?, ?, ?, ?, \'active\')'
            );
            $insertResident->bind_param('ssssss', $fullName, $address, $phone, $email, $purok, $householdNumber);
            $insertResident->execute();
            $residentId = (int) $insertResident->insert_id;
            $insertResident->close();
        }

        $username = trim($resident['username'] ?? '');
        $usernameValue = $username === '' ? null : $username;
        $passwordHash = password_hash($resident['password'], PASSWORD_DEFAULT);
        $createAccount = $db->prepare(
            "INSERT INTO user_accounts (resident_id, full_name, username, email, password_hash, role, status)
             VALUES (?, ?, ?, ?, ?, 'resident', 'active')"
        );
        $createAccount->bind_param('issss', $residentId, $fullName, $usernameValue, $email, $passwordHash);
        $createAccount->execute();
        $accountId = (int) $createAccount->insert_id;
        $createAccount->close();

        log_activity($db, $actorId, $actorRole, 'created', 'resident_account', $accountId, 'Resident account created');
        $db->commit();

        return $accountId;
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
