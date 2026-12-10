<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$pdo = database();
$adminId = (int) $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
if (!$adminId) {
    throw new RuntimeException('An Admin record is required for the RFID smoke test.');
}

$suffix = strtoupper(bin2hex(random_bytes(4)));
$pdo->beginTransaction();

try {
    $insert = $pdo->prepare(
        'INSERT INTO participants (kode_peserta, nama, nis, kelas, password)
         VALUES (:code, :name, :nis, :class, :password)'
    );
    $insert->execute([
        'code' => 'AUDIT-' . $suffix . '-1',
        'name' => 'Audit Temporary 1',
        'nis' => 'AUDIT-' . $suffix . '-1',
        'class' => 'TEST',
        'password' => password_hash('AuditOnlyPass123', PASSWORD_DEFAULT),
    ]);
    $firstId = (int) $pdo->lastInsertId();

    $insert->execute([
        'code' => 'AUDIT-' . $suffix . '-2',
        'name' => 'Audit Temporary 2',
        'nis' => 'AUDIT-' . $suffix . '-2',
        'class' => 'TEST',
        'password' => password_hash('AuditOnlyPass123', PASSWORD_DEFAULT),
    ]);
    $secondId = (int) $pdo->lastInsertId();

    $initial = $pdo->prepare(
        'SELECT rfid_uid, rfid_status FROM participants WHERE id = :id'
    );
    $initial->execute(['id' => $firstId]);
    $initialState = $initial->fetch();
    if ($initialState['rfid_uid'] !== null || $initialState['rfid_status'] !== 'inactive') {
        throw new RuntimeException('New participants must start without an active RFID card.');
    }

    $uid = 'AUDIT-UID-' . $suffix;
    $update = $pdo->prepare(
        'UPDATE participants SET rfid_uid = :uid, rfid_status = :status WHERE id = :id'
    );
    $update->execute(['uid' => $uid, 'status' => 'active', 'id' => $firstId]);

    $history = $pdo->prepare(
        "INSERT INTO rfid_history
         (participant_id, admin_id, action, new_rfid_uid, new_status)
         VALUES (:participant, :admin, 'assigned', :uid, 'active')"
    );
    $history->execute(['participant' => $firstId, 'admin' => $adminId, 'uid' => $uid]);

    $update->execute(['uid' => $uid, 'status' => 'inactive', 'id' => $firstId]);
    $status = $pdo->prepare('SELECT rfid_status FROM participants WHERE id = :id');
    $status->execute(['id' => $firstId]);
    if ($status->fetchColumn() !== 'inactive') {
        throw new RuntimeException('The inactive RFID state did not persist.');
    }

    $duplicateRejected = false;
    try {
        $update->execute(['uid' => $uid, 'status' => 'active', 'id' => $secondId]);
    } catch (PDOException $exception) {
        $duplicateRejected = (string) $exception->getCode() === '23000';
    }
    if (!$duplicateRejected) {
        throw new RuntimeException('The unique RFID UID constraint did not reject a duplicate.');
    }

    $pdo->rollBack();
    echo "RFID schema smoke test passed; all temporary data rolled back.\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
