<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/schedule.php';

if (env_or_default('DB_NAME', DB_NAME) !== 'event_certificate_schedule_smoke') {
    throw new RuntimeException('Run this smoke test only against event_certificate_schedule_smoke.');
}

$pdo = database();
$settings = schedule_settings($pdo);

function schedule_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function schedule_test_rejects(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $exception) {
        return;
    }

    throw new RuntimeException($message);
}

$windowSettings = [
    'timezone' => 'Asia/Jakarta',
    'period_start_date' => '2026-12-10',
    'period_end_date' => '2026-12-17',
    'day_start_time' => '07:00:00',
    'day_end_time' => '12:00:00',
];

schedule_validate_window('2026-12-10', '07:00', '12:00', $windowSettings);
schedule_validate_window('2026-12-17', '07:00', '12:00', $windowSettings);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-09', '07:00', '08:00', $windowSettings),
    'A schedule before the official period was accepted.'
);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-18', '07:00', '08:00', $windowSettings),
    'A schedule after the official period was accepted.'
);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-10', '06:59', '08:00', $windowSettings),
    'A session before the official start time was accepted.'
);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-10', '11:00', '12:01', $windowSettings),
    'A session after the official end time was accepted.'
);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-10', '08:00', '08:00', $windowSettings),
    'A zero-duration session was accepted.'
);
schedule_test_rejects(
    static fn() => schedule_validate_window('2026-12-10', '09:00', '08:00', $windowSettings),
    'A session ending before its start was accepted.'
);

$individualEvent = $pdo->query(
    "SELECT id FROM events WHERE jenis_pendaftaran = 'individual' ORDER BY id LIMIT 1"
)->fetchColumn();
$teamEvent = $pdo->query(
    "SELECT id, min_anggota, max_anggota FROM events WHERE jenis_pendaftaran = 'team' ORDER BY id LIMIT 1"
)->fetch();
$location = $pdo->query(
    'SELECT id, name FROM event_locations ORDER BY id LIMIT 1'
)->fetch();
$adminId = (int) $pdo->query('SELECT id FROM admins ORDER BY id LIMIT 1')->fetchColumn();
if (!$individualEvent || !$teamEvent || !$location || !$adminId) {
    throw new RuntimeException('Smoke database must contain an individual event, team event, venue, and admin.');
}

$suffix = strtoupper(bin2hex(random_bytes(5)));
$participantInsert = $pdo->prepare(
    'INSERT INTO participants (kode_peserta, nama, nis, kelas, password)
     VALUES (:code, :name, :nis, :class, :password)'
);
$sessionInsert = $pdo->prepare(
    'INSERT INTO event_sessions
     (event_id, session_code, nama_sesi, tanggal, waktu_mulai, waktu_selesai, lokasi, location_id, status)
     VALUES (:event_id, :code, :name, :date, :start, :end, :location_name, :location_id, \'draft\')'
);
$pdo->beginTransaction();

try {
    $participants = [];
    $participantCount = max(5, (int) $teamEvent['min_anggota']);
    if ($participantCount > (int) $teamEvent['max_anggota']) {
        throw new RuntimeException('Team event has an invalid configured member limit.');
    }
    for ($index = 1; $index <= $participantCount; $index++) {
        $participantInsert->execute([
            'code' => 'SCH-' . $suffix . '-' . $index,
            'name' => 'Schedule Smoke ' . $suffix . ' ' . $index,
            'nis' => 'SCH-' . $suffix . '-' . $index,
            'class' => 'TEST',
            'password' => password_hash('ScheduleSmokeOnly123', PASSWORD_DEFAULT),
        ]);
        $participants[] = (int) $pdo->lastInsertId();
    }

    $directRegistration = $pdo->prepare(
        'INSERT INTO event_registrations (participant_id, event_id, status)
         VALUES (:participant_id, :event_id, \'approved\')'
    );
    $directRegistration->execute([
        'participant_id' => $participants[0],
        'event_id' => (int) $individualEvent,
    ]);
    $directRegistrationId = (int) $pdo->lastInsertId();

    $directSessionDate = '2026-12-11';
    $sessionInsert->execute([
        'event_id' => (int) $individualEvent,
        'code' => schedule_new_session_code($directSessionDate),
        'name' => 'Schedule smoke participant session',
        'date' => $directSessionDate,
        'start' => '07:00:00',
        'end' => '08:30:00',
        'location_name' => null,
        'location_id' => null,
    ]);
    $directSessionId = (int) $pdo->lastInsertId();
    $directAssignment = $pdo->prepare(
        'INSERT INTO event_session_participants
         (session_id, event_id, participant_id, registration_id, assigned_by)
         VALUES (:session_id, :event_id, :participant_id, :registration_id, :admin_id)'
    );
    $directAssignment->execute([
        'session_id' => $directSessionId,
        'event_id' => (int) $individualEvent,
        'participant_id' => $participants[0],
        'registration_id' => $directRegistrationId,
        'admin_id' => $adminId,
    ]);
    $participantConflicts = schedule_find_session_conflicts($pdo, [
        'date' => $directSessionDate,
        'start_time' => '07:30:00',
        'end_time' => '08:00:00',
        'location_id' => null,
        'location_name' => '',
        'participant_ids' => [$participants[0]],
        'team_ids' => [],
    ]);
    schedule_test_assert(
        count($participantConflicts) === 1 && in_array('peserta', $participantConflicts[0]['reasons'], true),
        'An overlapping participant assignment was not detected.'
    );

    $teamInsert = $pdo->prepare(
        'INSERT INTO teams (event_id, nama_tim, captain_id)
         VALUES (:event_id, :name, :captain_id)'
    );
    $teamInsert->execute([
        'event_id' => (int) $teamEvent['id'],
        'name' => 'Schedule Smoke ' . $suffix,
        'captain_id' => $participants[0],
    ]);
    $teamId = (int) $pdo->lastInsertId();
    $teamRegistration = $pdo->prepare(
        'INSERT INTO event_registrations (participant_id, event_id, team_id, status)
         VALUES (:participant_id, :event_id, :team_id, \'approved\')'
    );
    $teamMember = $pdo->prepare(
        'INSERT INTO team_members (team_id, event_id, participant_id, role)
         VALUES (:team_id, :event_id, :participant_id, :role)'
    );
    foreach ($participants as $index => $participantId) {
        $teamRegistration->execute([
            'participant_id' => $participantId,
            'event_id' => (int) $teamEvent['id'],
            'team_id' => $teamId,
        ]);
        $teamMember->execute([
            'team_id' => $teamId,
            'event_id' => (int) $teamEvent['id'],
            'participant_id' => $participantId,
            'role' => $index === 0 ? 'captain' : 'member',
        ]);
    }

    $teamSessionDate = '2026-12-11';
    $sessionInsert->execute([
        'event_id' => (int) $teamEvent['id'],
        'code' => schedule_new_session_code($teamSessionDate),
        'name' => 'Schedule smoke team session',
        'date' => $teamSessionDate,
        'start' => '09:00:00',
        'end' => '10:00:00',
        'location_name' => null,
        'location_id' => null,
    ]);
    $teamSessionId = (int) $pdo->lastInsertId();
    $teamAssignment = $pdo->prepare(
        'INSERT INTO event_session_teams (session_id, event_id, team_id, assigned_by)
         VALUES (:session_id, :event_id, :team_id, :admin_id)'
    );
    $teamAssignment->execute([
        'session_id' => $teamSessionId,
        'event_id' => (int) $teamEvent['id'],
        'team_id' => $teamId,
        'admin_id' => $adminId,
    ]);
    $teamResources = schedule_session_resources($pdo, $teamSessionId);
    $teamConflicts = schedule_find_session_conflicts($pdo, [
        'date' => $teamSessionDate,
        'start_time' => '09:30:00',
        'end_time' => '09:45:00',
        'location_id' => null,
        'location_name' => '',
        'participant_ids' => $teamResources['participant_ids'],
        'team_ids' => $teamResources['team_ids'],
    ]);
    schedule_test_assert(
        count($teamConflicts) === 1
            && in_array('tim', $teamConflicts[0]['reasons'], true)
            && in_array('peserta', $teamConflicts[0]['reasons'], true),
        'An overlapping team/member assignment was not detected: ' . json_encode($teamConflicts)
    );

    $roomSessionDate = '2026-12-14';
    $sessionInsert->execute([
        'event_id' => (int) $individualEvent,
        'code' => schedule_new_session_code($roomSessionDate),
        'name' => 'Schedule smoke room session',
        'date' => $roomSessionDate,
        'start' => '09:00:00',
        'end' => '10:00:00',
        'location_name' => $location['name'],
        'location_id' => (int) $location['id'],
    ]);
    $roomConflicts = schedule_find_session_conflicts($pdo, [
        'date' => $roomSessionDate,
        'start_time' => '09:30:00',
        'end_time' => '10:30:00',
        'location_id' => (int) $location['id'],
        'location_name' => (string) $location['name'],
        'participant_ids' => [],
        'team_ids' => [],
    ]);
    schedule_test_assert(
        count($roomConflicts) === 1 && in_array('lokasi', $roomConflicts[0]['reasons'], true),
        'An overlapping venue reservation was not detected.'
    );

    $scheduleDate = '2026-12-15';
    $scheduleInsert = $pdo->prepare(
        'INSERT INTO event_schedules
         (event_id, location_id, title, schedule_date, start_time, end_time, status)
         VALUES (:event_id, :location_id, :title, :date, \'07:00:00\', \'08:30:00\', \'draft\')'
    );
    $scheduleInsert->execute([
        'event_id' => (int) $individualEvent,
        'location_id' => (int) $location['id'],
        'title' => 'Schedule Smoke ' . $suffix,
        'date' => $scheduleDate,
    ]);
    $scheduleId = (int) $pdo->lastInsertId();
    $scheduleConflicts = schedule_find_schedule_conflicts($pdo, [
        'date' => $scheduleDate,
        'start_time' => '08:00:00',
        'end_time' => '09:00:00',
        'location_id' => (int) $location['id'],
        'location_name' => (string) $location['name'],
    ]);
    schedule_test_assert(
        count($scheduleConflicts) === 1 && in_array('lokasi', $scheduleConflicts[0]['reasons'], true),
        'An overlapping schedule-level venue reservation was not detected.'
    );
    $parentConflicts = schedule_find_parent_schedule_conflicts($pdo, [
        'date' => $scheduleDate,
        'start_time' => '07:30:00',
        'end_time' => '08:00:00',
        'location_id' => (int) $location['id'],
        'location_name' => (string) $location['name'],
    ]);
    schedule_test_assert(
        count($parentConflicts) === 1 && in_array('lokasi', $parentConflicts[0]['reasons'], true),
        'A session overlapping a parent schedule venue reservation was not detected.'
    );
    $excludingOwnSchedule = schedule_find_schedule_conflicts($pdo, [
        'date' => $scheduleDate,
        'start_time' => '07:00:00',
        'end_time' => '08:30:00',
        'location_id' => (int) $location['id'],
        'location_name' => (string) $location['name'],
        'exclude_schedule_id' => $scheduleId,
    ]);
    schedule_test_assert($excludingOwnSchedule === [], 'Editing a schedule detected itself as a conflict.');

    $pdo->rollBack();
    echo "Schedule rules smoke test passed; date/time boundaries and location, participant, and team conflicts verified; temporary rows rolled back.\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
