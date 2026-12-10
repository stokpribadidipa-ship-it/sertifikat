<?php

declare(strict_types=1);

function attendance_all_count(int $participantId, ?int $eventId = null): int
{
    $sql = 'SELECT COUNT(DISTINCT COALESCE(es.tanggal, DATE(al.attended_at)))
            FROM attendance_logs al
            LEFT JOIN event_sessions es ON es.id = al.event_session_id
            WHERE al.participant_id = :participant_id
              AND al.status = \'valid\'';
    $params = ['participant_id' => $participantId];
    if ($eventId !== null) {
        $sql .= ' AND es.event_id = :event_id';
        $params['event_id'] = $eventId;
    }
    $stmt = database()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function attendance_all_progress(int $participantId, int $minimum = 1, ?int $eventId = null): array
{
    $count = attendance_all_count($participantId, $eventId);
    return [
        'count' => $count,
        'minimum' => $minimum,
        'progress' => $count . '/' . $minimum,
        'eligible' => $count >= $minimum,
        'status' => $count >= $minimum
            ? 'MEMENUHI SYARAT'
            : 'BELUM MEMENUHI SYARAT',
    ];
}

function attendance_all_participants(int $minimum = 1): array
{
    $stmt = database()->prepare(
        'SELECT p.id, p.kode_peserta, p.nama, p.nis, p.kelas,
                COUNT(DISTINCT CASE WHEN al.status = \'valid\' THEN COALESCE(es.tanggal, DATE(al.attended_at)) END) AS attendance_count
         FROM participants p
         LEFT JOIN attendance_logs al ON al.participant_id = p.id
         LEFT JOIN event_sessions es ON es.id = al.event_session_id
         GROUP BY p.id, p.kode_peserta, p.nama, p.nis, p.kelas
         ORDER BY p.nama'
    );
    $stmt->execute();
    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $count = (int) $row['attendance_count'];
        $row['progress'] = $count . '/' . $minimum;
        $row['eligible'] = $count >= $minimum;
        $row['status'] = $count >= $minimum
            ? 'MEMENUHI SYARAT'
            : 'BELUM MEMENUHI SYARAT';
    }
    unset($row);
    return $rows;
}
