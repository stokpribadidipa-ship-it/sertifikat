<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../models/schedule.php';

require_participant();
$participantId = (int) $_SESSION['auth']['id'];
$pdo = database();
$settings = schedule_settings($pdo);
$timezone = new DateTimeZone((string) $settings['timezone']);
$todayObj = new DateTimeImmutable('today', $timezone);
$today = $todayObj->format('Y-m-d');

$calendarView = (string) ($_GET['view'] ?? 'week');
if (!in_array($calendarView, ['week', 'month'], true)) {
    $calendarView = 'week';
}
$anchorInput = trim((string) ($_GET['anchor'] ?? (string) $settings['period_start_date']));
try {
    $anchor = schedule_parse_date($anchorInput, (string) $settings['timezone']);
} catch (InvalidArgumentException $exception) {
    $anchor = schedule_parse_date((string) $settings['period_start_date'], (string) $settings['timezone']);
}

if ($calendarView === 'week') {
    $rangeStart = $anchor->modify('monday this week');
    $rangeEnd = $rangeStart->modify('+6 days');
} else {
    $monthStart = $anchor->modify('first day of this month');
    $monthEnd = $anchor->modify('last day of this month');
    $rangeStart = $monthStart->modify('monday this week');
    $rangeEnd = $monthEnd->modify('sunday this week');
}

$publishedSchedules = schedule_published_schedules(
    $pdo,
    $rangeStart->format('Y-m-d'),
    $rangeEnd->format('Y-m-d')
);
$sessions = schedule_participant_sessions($pdo, $participantId);

$schedulesByDate = [];
foreach ($publishedSchedules as $sc) {
    $schedulesByDate[$sc['schedule_date']][] = $sc;
}
$mySessionsByDate = [];
foreach ($sessions as $s) {
    $mySessionsByDate[$s['tanggal']][] = $s;
}
$weekDates = [];
for ($day = $rangeStart; $day <= $rangeEnd; $day = $day->modify('+1 day')) {
    $weekDates[] = $day;
}
$rangeTitle = $calendarView === 'week'
    ? schedule_format_date($rangeStart->format('Y-m-d'), (string) $settings['timezone']) . ' – ' . schedule_format_date($rangeEnd->format('Y-m-d'), (string) $settings['timezone'])
    : schedule_format_date($anchor->modify('first day of this month')->format('Y-m-d'), (string) $settings['timezone']);

ob_start();
?>
<div class="page-heading">
    <div><h1>Jadwal Lomba</h1><p>Kalender jadwal resmi yang sudah dipublikasikan dan sesi yang ditautkan ke akun/tim Anda.</p></div>
</div>
<div class="alert alert-info"><i class="bi bi-info-circle me-1"></i> Jadwal berstatus draft belum ditampilkan. Hanya jadwal resmi (dipublikasikan) dan sesi Anda yang muncul di halaman ini.</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
        <strong><i class="bi bi-calendar3 me-1"></i> Kalender Jadwal Resmi</strong>
        <div class="btn-group btn-group-sm" role="group" aria-label="Tampilan kalender">
            <a class="btn <?= $calendarView === 'week' ? 'btn-primary' : 'btn-outline-primary' ?>" href="peserta/jadwal.php?<?= http_build_query(['view' => 'week', 'anchor' => $anchor->format('Y-m-d')]) ?>">Minggu</a>
            <a class="btn <?= $calendarView === 'month' ? 'btn-primary' : 'btn-outline-primary' ?>" href="peserta/jadwal.php?<?= http_build_query(['view' => 'month', 'anchor' => $anchor->format('Y-m-d')]) ?>">Bulan</a>
        </div>
    </div>
    <div class="card-body">
        <?php
        $step = $calendarView === 'week' ? '7 days' : '1 month';
        $previous = $anchor->modify('-' . $step)->format('Y-m-d');
        $next = $anchor->modify('+' . $step)->format('Y-m-d');
        ?>
        <div class="d-flex justify-content-between align-items-center mb-3">
            <a class="btn btn-sm btn-light" href="peserta/jadwal.php?<?= http_build_query(['view' => $calendarView, 'anchor' => $previous]) ?>" aria-label="Periode sebelumnya"><i class="bi bi-chevron-left"></i></a>
            <strong class="small text-center"><?= e($rangeTitle) ?></strong>
            <a class="btn btn-sm btn-light" href="peserta/jadwal.php?<?= http_build_query(['view' => $calendarView, 'anchor' => $next]) ?>" aria-label="Periode berikutnya"><i class="bi bi-chevron-right"></i></a>
        </div>
        <div class="schedule-calendar <?= $calendarView === 'month' ? 'schedule-calendar-month' : 'schedule-calendar-week' ?>">
            <?php foreach (['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'] as $dayLabel): ?>
                <div class="schedule-calendar-heading"><?= e($dayLabel) ?></div>
            <?php endforeach; ?>
            <?php foreach ($weekDates as $day): ?>
                <?php $dayValue = $day->format('Y-m-d'); ?>
                <?php $weekdayShort = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'][(int) $day->format('N') - 1]; ?>
                <section class="schedule-calendar-day <?= $day->format('m') !== $anchor->format('m') ? 'is-outside-month' : '' ?> <?= $dayValue === $today ? 'is-today' : '' ?>">
                    <header><span><?= e($day->format('j')) ?></span><small><?= e($weekdayShort . ' ' . $day->format('d/m')) ?></small></header>
                    <div class="schedule-calendar-items">
                        <?php foreach ($schedulesByDate[$dayValue] ?? [] as $sc): ?>
                            <div class="schedule-calendar-item schedule-status-<?= e($sc['status']) ?>">
                                <strong><?= e($sc['title']) ?></strong>
                                <span><?= e(substr($sc['start_time'], 0, 5)) ?>–<?= e(substr($sc['end_time'], 0, 5)) ?></span>
                                <small><?= e($sc['nama_event'] ?: 'Kegiatan umum') ?></small>
                            </div>
                        <?php endforeach; ?>
                        <?php foreach ($mySessionsByDate[$dayValue] ?? [] as $ms): ?>
                            <div class="schedule-calendar-item schedule-session-item">
                                <strong>Sesi Saya: <?= e($ms['nama_sesi']) ?></strong>
                                <span><?= e(substr($ms['waktu_mulai'], 0, 5)) ?>–<?= e(substr($ms['waktu_selesai'], 0, 5)) ?></span>
                                <small><?= e($ms['nama_event']) ?> · <?= e($ms['location_name'] ?: 'Lokasi belum ditentukan') ?></small>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>
        <?php if (!$publishedSchedules && !$sessions): ?>
            <p class="text-secondary small text-center mt-3 mb-0">Belum ada jadwal resmi yang dipublikasikan pada rentang ini.</p>
        <?php endif; ?>
    </div>
</div>

<h2 class="h5 mb-3">Daftar Sesi Terjadwal Saya</h2>
<?php if (!$sessions): ?>
    <div class="card border-0 shadow-sm"><div class="card-body text-center py-5">
        <i class="bi bi-calendar-x display-5 text-secondary"></i>
        <h3 class="h5 mt-3">Belum ada sesi khusus untuk akun Anda</h3>
        <p class="text-secondary mb-0">Sesi akan muncul setelah pendaftaran lomba disetujui, Admin menautkan Anda atau tim ke sesi, dan jadwal dipublikasikan.</p>
    </div></div>
<?php else: ?>
    <div class="schedule-agenda">
        <?php foreach ($sessions as $session): ?>
            <?php $isToday = $session['tanggal'] === $today; ?>
            <article class="schedule-agenda-card <?= $isToday ? 'is-today' : '' ?>">
                <div class="schedule-agenda-date">
                    <span><?= e((new DateTimeImmutable($session['tanggal'], $timezone))->format('d')) ?></span>
                    <small><?= e((new DateTimeImmutable($session['tanggal'], $timezone))->format('m/Y')) ?></small>
                </div>
                <div class="schedule-agenda-content">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <div>
                            <span class="badge <?= $isToday ? 'text-bg-warning' : 'text-bg-light border text-dark' ?>"><?= e(schedule_format_date((string) $session['tanggal'], (string) $settings['timezone'])) ?><?= $isToday ? ' · Hari ini' : '' ?></span>
                            <h3 class="h5 mt-2 mb-1"><?= e($session['nama_event']) ?> — <?= e($session['nama_sesi']) ?></h3>
                            <p class="text-secondary mb-2"><?= e($session['schedule_title']) ?></p>
                        </div>
                        <span class="badge <?= in_array($session['status'], ['open', 'ongoing'], true) ? 'text-bg-success' : ($session['status'] === 'cancelled' ? 'text-bg-danger' : 'text-bg-primary') ?> align-self-start"><?= e(ucfirst($session['status'])) ?></span>
                    </div>
                    <div class="d-flex flex-wrap gap-3 small">
                        <span><i class="bi bi-clock me-1"></i><?= e(schedule_format_time((string) $session['waktu_mulai'])) ?>–<?= e(schedule_format_time((string) $session['waktu_selesai'])) ?> WIB</span>
                        <span><i class="bi bi-geo-alt me-1"></i><?= e($session['location_name'] ?: 'Lokasi belum ditentukan') ?></span>
                        <span><i class="bi bi-upc me-1"></i><?= e($session['session_code']) ?></span>
                    </div>
                    <?php if ($session['session_change'] || $session['schedule_change']): ?>
                        <div class="schedule-update-note mt-3">
                            <strong><i class="bi bi-arrow-repeat me-1"></i> Informasi perubahan</strong>
                            <?php if ($session['schedule_change']): ?><p class="mb-1"><?= e($session['schedule_change']) ?></p><?php endif; ?>
                            <?php if ($session['session_change']): ?><p class="mb-0"><?= e($session['session_change']) ?></p><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php
$content = ob_get_clean();
render_participant_shell('Jadwal Lomba', $content);
