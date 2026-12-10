<?php

declare(strict_types=1);

function schedule_settings(?PDO $pdo = null): array
{
    $connection = $pdo ?? database();
    $settings = $connection->query(
        'SELECT id, timezone, period_start_date, period_end_date, day_start_time, day_end_time
         FROM schedule_system_settings
         WHERE id = 1'
    )->fetch();

    if (!$settings) {
        throw new RuntimeException('Pengaturan periode jadwal belum tersedia.');
    }

    try {
        $timezone = new DateTimeZone((string) $settings['timezone']);
    } catch (Throwable $exception) {
        throw new RuntimeException('Timezone pengaturan jadwal tidak valid.', 0, $exception);
    }

    date_default_timezone_set($timezone->getName());
    return $settings;
}

function schedule_parse_date(string $date, string $timezone): DateTimeImmutable
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone($timezone));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$parsed || ($errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Format tanggal tidak valid.');
    }

    return $parsed;
}

function schedule_parse_time(string $time): string
{
    if (!preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $time)) {
        throw new InvalidArgumentException('Format waktu tidak valid.');
    }

    $parts = explode(':', $time);
    $hour = (int) $parts[0];
    $minute = (int) $parts[1];
    $second = isset($parts[2]) ? (int) $parts[2] : 0;
    if ($hour > 23 || $minute > 59 || $second > 59) {
        throw new InvalidArgumentException('Format waktu tidak valid.');
    }

    return sprintf('%02d:%02d:%02d', $hour, $minute, $second);
}

function schedule_validate_window(
    string $date,
    string $startTime,
    string $endTime,
    array $settings,
    ?array $parent = null
): void {
    $timezone = (string) $settings['timezone'];
    schedule_parse_date($date, $timezone);
    $start = schedule_parse_time($startTime);
    $end = schedule_parse_time($endTime);
    $periodStart = schedule_parse_date((string) $settings['period_start_date'], $timezone);
    $periodEnd = schedule_parse_date((string) $settings['period_end_date'], $timezone);
    $targetDate = schedule_parse_date($date, $timezone);

    if ($targetDate < $periodStart || $targetDate > $periodEnd) {
        throw new InvalidArgumentException(
            'Tanggal harus berada pada periode ' .
            schedule_format_date((string) $settings['period_start_date'], $timezone) . ' sampai ' .
            schedule_format_date((string) $settings['period_end_date'], $timezone) . '.'
        );
    }
    if ($start < schedule_parse_time((string) $settings['day_start_time'])
        || $end > schedule_parse_time((string) $settings['day_end_time'])
    ) {
        throw new InvalidArgumentException(
            'Waktu harus berada di antara ' .
            substr((string) $settings['day_start_time'], 0, 5) . ' dan ' .
            substr((string) $settings['day_end_time'], 0, 5) . ' WIB.'
        );
    }
    if ($end <= $start) {
        throw new InvalidArgumentException('Waktu selesai harus lebih besar daripada waktu mulai.');
    }

    if ($parent !== null) {
        if ($date !== (string) $parent['schedule_date']) {
            throw new InvalidArgumentException('Tanggal sesi harus sama dengan tanggal jadwal induk.');
        }
        if ($start < schedule_parse_time((string) $parent['start_time'])
            || $end > schedule_parse_time((string) $parent['end_time'])
        ) {
            throw new InvalidArgumentException('Rentang sesi harus berada di dalam rentang waktu jadwal induk.');
        }
    }
}

function schedule_format_date(string $date, ?string $timezone = null): string
{
    $timezone = $timezone ?? date_default_timezone_get();
    $value = schedule_parse_date($date, $timezone);
    $days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
    $months = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    return $days[(int) $value->format('N') - 1] . ', ' .
        $value->format('j') . ' ' . $months[(int) $value->format('n')] . ' ' . $value->format('Y');
}

function schedule_format_time(string $time): string
{
    return substr(schedule_parse_time($time), 0, 5);
}

function schedule_lock_date(PDO $pdo, string $date): void
{
    $lock = $pdo->prepare(
        'SELECT id FROM event_sessions WHERE tanggal = :date ORDER BY id FOR UPDATE'
    );
    $lock->execute(['date' => $date]);
    $lock->fetchAll();

    $scheduleLock = $pdo->prepare(
        'SELECT id FROM event_schedules WHERE schedule_date = :date ORDER BY id FOR UPDATE'
    );
    $scheduleLock->execute(['date' => $date]);
    $scheduleLock->fetchAll();
}

function schedule_session_resources(PDO $pdo, int $sessionId): array
{
    $participantStmt = $pdo->prepare(
        'SELECT participant_id
         FROM event_session_participants
         WHERE session_id = :session_id'
    );
    $participantStmt->execute(['session_id' => $sessionId]);
    $participantIds = array_map('intval', array_column($participantStmt->fetchAll(), 'participant_id'));

    $teamStmt = $pdo->prepare(
        'SELECT team_id
         FROM event_session_teams
         WHERE session_id = :session_id'
    );
    $teamStmt->execute(['session_id' => $sessionId]);
    $teamIds = array_map('intval', array_column($teamStmt->fetchAll(), 'team_id'));

    if ($teamIds) {
        $placeholders = implode(',', array_fill(0, count($teamIds), '?'));
        $members = $pdo->prepare(
            'SELECT DISTINCT participant_id
             FROM team_members
             WHERE team_id IN (' . $placeholders . ')'
        );
        $members->execute($teamIds);
        $participantIds = array_merge($participantIds, array_map('intval', array_column($members->fetchAll(), 'participant_id')));
    }

    return [
        'participant_ids' => array_values(array_unique($participantIds)),
        'team_ids' => array_values(array_unique($teamIds)),
    ];
}

function schedule_find_session_conflicts(PDO $pdo, array $target): array
{
    $sql = 'SELECT es.id, es.nama_sesi, es.tanggal, es.waktu_mulai, es.waktu_selesai,
                   es.location_id, COALESCE(el.name, NULLIF(es.lokasi, \'\')) AS location_name
            FROM event_sessions es
            LEFT JOIN event_locations el ON el.id = es.location_id
            WHERE es.tanggal = :date
              AND es.waktu_mulai < :target_end
              AND es.waktu_selesai > :target_start
              AND es.status <> \'cancelled\'';
    $params = [
        'date' => $target['date'],
        'target_end' => $target['end_time'],
        'target_start' => $target['start_time'],
    ];
    if (!empty($target['exclude_session_id'])) {
        $sql .= ' AND es.id <> :exclude_session_id';
        $params['exclude_session_id'] = (int) $target['exclude_session_id'];
    }
    if (!empty($target['exclude_schedule_id'])) {
        $sql .= ' AND (es.event_schedule_id IS NULL OR es.event_schedule_id <> :exclude_schedule_id)';
        $params['exclude_schedule_id'] = (int) $target['exclude_schedule_id'];
    }
    $sql .= ' ORDER BY es.waktu_mulai, es.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $sessions = $stmt->fetchAll();
    if (!$sessions) {
        return [];
    }

    $sessionIds = array_map(static fn(array $session): int => (int) $session['id'], $sessions);
    $sessionPlaceholders = implode(',', array_fill(0, count($sessionIds), '?'));
    $participantMap = [];
    $teamMap = [];

    $direct = $pdo->prepare(
        'SELECT session_id, participant_id
         FROM event_session_participants
         WHERE session_id IN (' . $sessionPlaceholders . ')'
    );
    $direct->execute($sessionIds);
    foreach ($direct->fetchAll() as $row) {
        $participantMap[(int) $row['session_id']][] = (int) $row['participant_id'];
    }

    $teamAssignments = $pdo->prepare(
        'SELECT session_id, team_id
         FROM event_session_teams
         WHERE session_id IN (' . $sessionPlaceholders . ')'
    );
    $teamAssignments->execute($sessionIds);
    $assignedTeams = $teamAssignments->fetchAll();
    $teamIds = [];
    foreach ($assignedTeams as $row) {
        $sessionId = (int) $row['session_id'];
        $teamId = (int) $row['team_id'];
        $teamMap[$sessionId][] = $teamId;
        $teamIds[] = $teamId;
    }

    if ($teamIds) {
        $teamPlaceholders = implode(',', array_fill(0, count($teamIds), '?'));
        $teamMembers = $pdo->prepare(
            'SELECT tm.team_id, tm.participant_id
             FROM team_members tm
             WHERE tm.team_id IN (' . $teamPlaceholders . ')'
        );
        $teamMembers->execute($teamIds);
        $membersByTeam = [];
        foreach ($teamMembers->fetchAll() as $row) {
            $membersByTeam[(int) $row['team_id']][] = (int) $row['participant_id'];
        }
        foreach ($assignedTeams as $row) {
            $sessionId = (int) $row['session_id'];
            $teamId = (int) $row['team_id'];
            $participantMap[$sessionId] = array_merge(
                $participantMap[$sessionId] ?? [],
                $membersByTeam[$teamId] ?? []
            );
        }
    }

    $targetPeople = array_fill_keys(array_map('intval', $target['participant_ids'] ?? []), true);
    $targetTeams = array_fill_keys(array_map('intval', $target['team_ids'] ?? []), true);
    $conflicts = [];
    foreach ($sessions as $session) {
        $reasons = [];
        $targetLocationId = isset($target['location_id']) ? (int) $target['location_id'] : 0;
        $existingLocationId = isset($session['location_id']) ? (int) $session['location_id'] : 0;
        $targetLocationName = trim((string) ($target['location_name'] ?? ''));
        $existingLocationName = trim((string) ($session['location_name'] ?? ''));
        if (($targetLocationId > 0 && $targetLocationId === $existingLocationId)
            || ($targetLocationName !== '' && $existingLocationName !== ''
                && mb_strtolower($targetLocationName, 'UTF-8') === mb_strtolower($existingLocationName, 'UTF-8'))
        ) {
            $reasons[] = 'lokasi';
        }

        foreach ($participantMap[(int) $session['id']] ?? [] as $participantId) {
            if (isset($targetPeople[$participantId])) {
                $reasons[] = 'peserta';
                break;
            }
        }
        foreach ($teamMap[(int) $session['id']] ?? [] as $teamId) {
            if (isset($targetTeams[$teamId])) {
                $reasons[] = 'tim';
                break;
            }
        }
        if ($reasons) {
            $conflicts[] = [
                'id' => (int) $session['id'],
                'nama_sesi' => (string) $session['nama_sesi'],
                'tanggal' => (string) $session['tanggal'],
                'waktu_mulai' => (string) $session['waktu_mulai'],
                'waktu_selesai' => (string) $session['waktu_selesai'],
                'lokasi' => $existingLocationName !== '' ? $existingLocationName : 'Lokasi belum ditentukan',
                'reasons' => array_values(array_unique($reasons)),
            ];
        }
    }

    return $conflicts;
}

function schedule_conflict_message(array $conflicts, string $timezone): string
{
    $details = [];
    foreach ($conflicts as $conflict) {
        $details[] = $conflict['nama_sesi'] . ' (' . implode(', ', $conflict['reasons']) . ') pada ' .
            schedule_format_date((string) $conflict['tanggal'], $timezone) . ', ' .
            schedule_format_time((string) $conflict['waktu_mulai']) . '–' .
            schedule_format_time((string) $conflict['waktu_selesai']) . ', lokasi: ' . $conflict['lokasi'];
    }

    return 'Bentrok dengan ' . implode('; ', $details) . '. Ubah waktu, lokasi, peserta, atau tim sebelum menyimpan.';
}

function schedule_find_parent_schedule_conflicts(PDO $pdo, array $target): array
{
    $targetLocationId = isset($target['location_id']) ? (int) $target['location_id'] : 0;
    $targetLocationName = trim((string) ($target['location_name'] ?? ''));
    if ($targetLocationId < 1 && $targetLocationName === '') {
        return [];
    }

    $sql = 'SELECT sc.id, sc.title AS nama_sesi, sc.schedule_date AS tanggal,
                   sc.start_time AS waktu_mulai, sc.end_time AS waktu_selesai,
                   sc.location_id, COALESCE(el.name, \'\') AS location_name
            FROM event_schedules sc
            LEFT JOIN event_locations el ON el.id = sc.location_id
            WHERE sc.schedule_date = :date
              AND sc.start_time < :target_end
              AND sc.end_time > :target_start
              AND sc.status <> \'cancelled\'';
    $params = [
        'date' => $target['date'],
        'target_end' => $target['end_time'],
        'target_start' => $target['start_time'],
    ];
    if (!empty($target['exclude_schedule_id'])) {
        $sql .= ' AND sc.id <> :exclude_schedule_id';
        $params['exclude_schedule_id'] = (int) $target['exclude_schedule_id'];
    }
    $sql .= ' ORDER BY sc.start_time, sc.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $conflicts = [];
    foreach ($stmt->fetchAll() as $schedule) {
        $existingLocationId = (int) ($schedule['location_id'] ?? 0);
        $existingLocationName = trim((string) $schedule['location_name']);
        $sameLocation = ($targetLocationId > 0 && $targetLocationId === $existingLocationId)
            || ($targetLocationName !== '' && $existingLocationName !== ''
                && mb_strtolower($targetLocationName, 'UTF-8') === mb_strtolower($existingLocationName, 'UTF-8'));
        if ($sameLocation) {
            $conflicts[] = [
                'id' => (int) $schedule['id'],
                'nama_sesi' => (string) $schedule['nama_sesi'],
                'tanggal' => (string) $schedule['tanggal'],
                'waktu_mulai' => (string) $schedule['waktu_mulai'],
                'waktu_selesai' => (string) $schedule['waktu_selesai'],
                'lokasi' => $existingLocationName !== '' ? $existingLocationName : $targetLocationName,
                'reasons' => ['lokasi'],
            ];
        }
    }

    return $conflicts;
}

function schedule_find_schedule_conflicts(PDO $pdo, array $target): array
{
    $conflicts = schedule_find_parent_schedule_conflicts($pdo, $target);
    $sessionTarget = $target;
    $sessionTarget['participant_ids'] = [];
    $sessionTarget['team_ids'] = [];
    $sessionTarget['exclude_schedule_id'] = $target['exclude_schedule_id'] ?? null;
    return array_merge($conflicts, schedule_find_session_conflicts($pdo, $sessionTarget));
}

function schedule_collect_conflicts(PDO $pdo, ?string $startDate = null, ?string $endDate = null): array
{
    $sql = 'SELECT es.id, es.nama_sesi, es.tanggal, es.waktu_mulai, es.waktu_selesai,
                   es.location_id, COALESCE(el.name, NULLIF(es.lokasi, \'\')) AS location_name
            FROM event_sessions es
            LEFT JOIN event_locations el ON el.id = es.location_id
            WHERE es.status <> \'cancelled\'';
    $params = [];
    if ($startDate !== null) {
        $sql .= ' AND es.tanggal >= :start_date';
        $params['start_date'] = $startDate;
    }
    if ($endDate !== null) {
        $sql .= ' AND es.tanggal <= :end_date';
        $params['end_date'] = $endDate;
    }
    $sql .= ' ORDER BY es.tanggal, es.waktu_mulai, es.id';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $sessions = $stmt->fetchAll();
    if (count($sessions) < 2) {
        return [];
    }

    $ids = array_map(static fn(array $session): int => (int) $session['id'], $sessions);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $participantsBySession = [];
    $teamsBySession = [];
    $direct = $pdo->prepare(
        'SELECT session_id, participant_id
         FROM event_session_participants
         WHERE session_id IN (' . $placeholders . ')'
    );
    $direct->execute($ids);
    foreach ($direct->fetchAll() as $row) {
        $participantsBySession[(int) $row['session_id']][(int) $row['participant_id']] = true;
    }

    $teamAssignments = $pdo->prepare(
        'SELECT session_id, team_id
         FROM event_session_teams
         WHERE session_id IN (' . $placeholders . ')'
    );
    $teamAssignments->execute($ids);
    $assignedTeams = $teamAssignments->fetchAll();
    $teamIds = [];
    foreach ($assignedTeams as $row) {
        $sessionId = (int) $row['session_id'];
        $teamId = (int) $row['team_id'];
        $teamsBySession[$sessionId][$teamId] = true;
        $teamIds[$teamId] = true;
    }
    if ($teamIds) {
        $teamIdList = array_keys($teamIds);
        $teamPlaceholders = implode(',', array_fill(0, count($teamIdList), '?'));
        $members = $pdo->prepare(
            'SELECT tm.team_id, tm.participant_id
             FROM team_members tm
             WHERE tm.team_id IN (' . $teamPlaceholders . ')'
        );
        $members->execute($teamIdList);
        $membersByTeam = [];
        foreach ($members->fetchAll() as $row) {
            $membersByTeam[(int) $row['team_id']][] = (int) $row['participant_id'];
        }
        foreach ($assignedTeams as $row) {
            $sessionId = (int) $row['session_id'];
            foreach ($membersByTeam[(int) $row['team_id']] ?? [] as $participantId) {
                $participantsBySession[$sessionId][$participantId] = true;
            }
        }
    }

    $conflicts = [];
    $count = count($sessions);
    for ($i = 0; $i < $count; $i++) {
        $first = $sessions[$i];
        for ($j = $i + 1; $j < $count; $j++) {
            $second = $sessions[$j];
            if ($first['tanggal'] !== $second['tanggal']) {
                if ($second['tanggal'] > $first['tanggal']) {
                    break;
                }
                continue;
            }
            if ($first['waktu_mulai'] >= $second['waktu_selesai']
                || $first['waktu_selesai'] <= $second['waktu_mulai']
            ) {
                continue;
            }

            $firstLocation = trim((string) ($first['location_name'] ?? ''));
            $secondLocation = trim((string) ($second['location_name'] ?? ''));
            $sameLocation = $firstLocation !== '' && $secondLocation !== ''
                && mb_strtolower($firstLocation, 'UTF-8') === mb_strtolower($secondLocation, 'UTF-8');
            $sameTeam = array_intersect_key(
                $teamsBySession[(int) $first['id']] ?? [],
                $teamsBySession[(int) $second['id']] ?? []
            ) !== [];
            $sameParticipant = array_intersect_key(
                $participantsBySession[(int) $first['id']] ?? [],
                $participantsBySession[(int) $second['id']] ?? []
            ) !== [];
            $reasons = [];
            if ($sameLocation) {
                $reasons[] = 'lokasi';
            }
            if ($sameParticipant) {
                $reasons[] = 'peserta';
            }
            if ($sameTeam) {
                $reasons[] = 'tim';
            }
            if ($reasons) {
                $conflicts[] = [
                    'first' => $first,
                    'second' => $second,
                    'reasons' => $reasons,
                ];
            }
        }
    }

    return $conflicts;
}

function schedule_new_session_code(string $date): string
{
    $normalized = schedule_parse_date($date, date_default_timezone_get())->format('Ymd');
    return 'ES-' . $normalized . '-' . strtoupper(bin2hex(random_bytes(4)));
}

function schedule_record_change(
    PDO $pdo,
    ?int $scheduleId,
    ?int $sessionId,
    ?int $adminId,
    string $summary
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO schedule_change_logs (event_schedule_id, event_session_id, admin_id, summary)
         VALUES (:schedule_id, :session_id, :admin_id, :summary)'
    );
    $stmt->execute([
        'schedule_id' => $scheduleId,
        'session_id' => $sessionId,
        'admin_id' => $adminId,
        'summary' => $summary,
    ]);
}

function schedule_participant_sessions(PDO $pdo, int $participantId, int $limit = 0): array
{
    $limitSql = $limit > 0 ? ' LIMIT ' . (int) $limit : '';
    $stmt = $pdo->prepare(
        'SELECT DISTINCT es.id, es.session_code, es.nama_sesi, es.tanggal,
                es.waktu_mulai, es.waktu_selesai, es.status,
                COALESCE(el.name, NULLIF(es.lokasi, \'\')) AS location_name,
                e.nama_event, sc.title AS schedule_title, sc.status AS schedule_status,
                (SELECT scl.summary
                 FROM schedule_change_logs scl
                 WHERE scl.event_session_id = es.id
                 ORDER BY scl.created_at DESC, scl.id DESC
                 LIMIT 1) AS session_change,
                (SELECT scl.summary
                 FROM schedule_change_logs scl
                 WHERE scl.event_schedule_id = sc.id
                 ORDER BY scl.created_at DESC, scl.id DESC
                 LIMIT 1) AS schedule_change
         FROM event_sessions es
         JOIN events e ON e.id = es.event_id
         JOIN event_schedules sc ON sc.id = es.event_schedule_id
         LEFT JOIN event_locations el ON el.id = es.location_id
         WHERE sc.status IN (\'published\',\'ongoing\',\'completed\')
           AND es.status IN (\'scheduled\',\'published\',\'open\',\'ongoing\',\'closed\',\'completed\')
           AND (
             EXISTS (
               SELECT 1
               FROM event_session_participants esp
               JOIN event_registrations er ON er.id = esp.registration_id
               WHERE esp.session_id = es.id
                 AND esp.participant_id = :participant_direct
                 AND er.status = \'approved\'
             )
             OR EXISTS (
               SELECT 1
               FROM event_session_teams est
               JOIN team_members tm ON tm.team_id = est.team_id AND tm.event_id = est.event_id
               JOIN event_registrations er
                 ON er.team_id = est.team_id
                AND er.event_id = est.event_id
                AND er.participant_id = tm.participant_id
               WHERE est.session_id = es.id
                 AND tm.participant_id = :participant_team
                 AND er.status = \'approved\'
             )
           )
         ORDER BY es.tanggal, es.waktu_mulai, es.id' . $limitSql
    );
    $stmt->execute([
        'participant_direct' => $participantId,
        'participant_team' => $participantId,
    ]);

    return $stmt->fetchAll();
}

function schedule_published_schedules(PDO $pdo, string $startDate, string $endDate): array
{
    $stmt = $pdo->prepare(
        'SELECT sc.id, sc.title, sc.description, sc.schedule_date, sc.start_time, sc.end_time,
                sc.status, e.nama_event, el.name AS location_name
         FROM event_schedules sc
         LEFT JOIN events e ON e.id = sc.event_id
         LEFT JOIN event_locations el ON el.id = sc.location_id
         WHERE sc.status IN (\'published\', \'ongoing\', \'completed\')
           AND sc.schedule_date BETWEEN :start_date AND :end_date
         ORDER BY sc.schedule_date, sc.start_time, sc.id'
    );
    $stmt->execute([
        'start_date' => $startDate,
        'end_date' => $endDate,
    ]);

    return $stmt->fetchAll();
}
