<?php

declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../models/schedule.php';

require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);

    try {
        $pdo = database();
        $settings = schedule_settings($pdo);

        if ($action === 'save_settings') {
            $timezone = trim((string) ($_POST['timezone'] ?? ''));
            $periodStart = trim((string) ($_POST['period_start_date'] ?? ''));
            $periodEnd = trim((string) ($_POST['period_end_date'] ?? ''));
            $dayStart = trim((string) ($_POST['day_start_time'] ?? ''));
            $dayEnd = trim((string) ($_POST['day_end_time'] ?? ''));

            if (!in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                throw new InvalidArgumentException('Pilih timezone yang tersedia.');
            }
            $newSettings = [
                'timezone' => $timezone,
                'period_start_date' => $periodStart,
                'period_end_date' => $periodEnd,
                'day_start_time' => schedule_parse_time($dayStart),
                'day_end_time' => schedule_parse_time($dayEnd),
            ];
            $start = schedule_parse_date($periodStart, $timezone);
            $end = schedule_parse_date($periodEnd, $timezone);
            if ($end < $start || $newSettings['day_end_time'] <= $newSettings['day_start_time']) {
                throw new InvalidArgumentException('Batas tanggal dan waktu periode tidak valid.');
            }

            $pdo->beginTransaction();
            $existingSchedules = $pdo->query(
                'SELECT schedule_date, start_time, end_time FROM event_schedules'
            )->fetchAll();
            foreach ($existingSchedules as $row) {
                schedule_validate_window(
                    (string) $row['schedule_date'],
                    (string) $row['start_time'],
                    (string) $row['end_time'],
                    $newSettings
                );
            }
            $existingSessions = $pdo->query(
                'SELECT tanggal, waktu_mulai, waktu_selesai FROM event_sessions'
            )->fetchAll();
            foreach ($existingSessions as $row) {
                schedule_validate_window(
                    (string) $row['tanggal'],
                    (string) $row['waktu_mulai'],
                    (string) $row['waktu_selesai'],
                    $newSettings
                );
            }
            $activeSlots = $pdo->query(
                'SELECT start_time, end_time FROM schedule_time_slots WHERE is_active = 1'
            )->fetchAll();
            foreach ($activeSlots as $slot) {
                $slotStart = schedule_parse_time((string) $slot['start_time']);
                $slotEnd = schedule_parse_time((string) $slot['end_time']);
                if ($slotStart < $newSettings['day_start_time'] || $slotEnd > $newSettings['day_end_time']) {
                    throw new InvalidArgumentException('Periode baru akan membuat template sesi aktif berada di luar jam resmi.');
                }
            }

            $update = $pdo->prepare(
                'UPDATE schedule_system_settings
                 SET timezone = :timezone,
                     period_start_date = :period_start,
                     period_end_date = :period_end,
                     day_start_time = :day_start,
                     day_end_time = :day_end,
                     updated_by = :admin_id
                 WHERE id = 1'
            );
            $update->execute([
                'timezone' => $timezone,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'day_start' => $newSettings['day_start_time'],
                'day_end' => $newSettings['day_end_time'],
                'admin_id' => (int) $_SESSION['auth']['id'],
            ]);
            $pdo->commit();
            date_default_timezone_set($timezone);
            $_SESSION['flash_success'] = 'Periode resmi dan timezone berhasil diperbarui.';
        } elseif (in_array($action, ['create_slot', 'save_slot'], true)) {
            $label = trim((string) ($_POST['label'] ?? ''));
            $start = schedule_parse_time(trim((string) ($_POST['start_time'] ?? '')));
            $end = schedule_parse_time(trim((string) ($_POST['end_time'] ?? '')));
            $isBreak = isset($_POST['is_break']) ? 1 : 0;
            $isActive = $action === 'create_slot'
                ? 1
                : ((string) ($_POST['is_active'] ?? '0') === '1' ? 1 : 0);
            if ($label === '' || mb_strlen($label, 'UTF-8') > 80 || $end <= $start) {
                throw new InvalidArgumentException('Nama dan durasi template harus valid.');
            }
            if ($start < schedule_parse_time((string) $settings['day_start_time'])
                || $end > schedule_parse_time((string) $settings['day_end_time'])
            ) {
                throw new InvalidArgumentException('Template harus berada di dalam jam resmi.');
            }

            if ($isActive) {
                $otherSlots = $pdo->prepare(
                    'SELECT id, start_time, end_time
                     FROM schedule_time_slots
                     WHERE is_active = 1 AND id <> :id'
                );
                $otherSlots->execute(['id' => $action === 'save_slot' && $id ? $id : 0]);
                foreach ($otherSlots->fetchAll() as $other) {
                    if ($start < schedule_parse_time((string) $other['end_time'])
                        && $end > schedule_parse_time((string) $other['start_time'])
                    ) {
                        throw new InvalidArgumentException('Template bertabrakan dengan slot aktif #' . (int) $other['id'] . '.');
                    }
                }
            }

            if ($action === 'create_slot') {
                $order = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM schedule_time_slots')->fetchColumn();
                $stmt = $pdo->prepare(
                    'INSERT INTO schedule_time_slots (label, start_time, end_time, is_break, is_active, sort_order)
                     VALUES (:label, :start, :end, :is_break, :is_active, :sort_order)'
                );
                $stmt->execute([
                    'label' => $label,
                    'start' => $start,
                    'end' => $end,
                    'is_break' => $isBreak,
                    'is_active' => $isActive,
                    'sort_order' => $order,
                ]);
                $_SESSION['flash_success'] = 'Template sesi berhasil ditambahkan.';
            } else {
                if (!$id || $id < 1) {
                    throw new InvalidArgumentException('ID template sesi tidak valid.');
                }
                $stmt = $pdo->prepare(
                    'UPDATE schedule_time_slots
                     SET label = :label, start_time = :start, end_time = :end,
                         is_break = :is_break, is_active = :is_active
                     WHERE id = :id'
                );
                $stmt->execute([
                    'label' => $label,
                    'start' => $start,
                    'end' => $end,
                    'is_break' => $isBreak,
                    'is_active' => $isActive,
                    'id' => $id,
                ]);
                $_SESSION['flash_success'] = 'Template diperbarui. Sesi yang sudah dibuat tidak berubah otomatis.';
            }
        } elseif ($action === 'toggle_slot') {
            if (!$id || $id < 1) {
                throw new InvalidArgumentException('ID template sesi tidak valid.');
            }
            $active = filter_input(INPUT_POST, 'is_active', FILTER_VALIDATE_INT);
            if (!in_array($active, [0, 1], true)) {
                throw new InvalidArgumentException('Status template tidak valid.');
            }
            if ($active === 1) {
                $slot = $pdo->prepare('SELECT start_time, end_time FROM schedule_time_slots WHERE id = :id');
                $slot->execute(['id' => $id]);
                $slotData = $slot->fetch();
                if (!$slotData) {
                    throw new InvalidArgumentException('Template tidak ditemukan.');
                }
                $start = schedule_parse_time((string) $slotData['start_time']);
                $end = schedule_parse_time((string) $slotData['end_time']);
                if ($start < schedule_parse_time((string) $settings['day_start_time'])
                    || $end > schedule_parse_time((string) $settings['day_end_time'])
                ) {
                    throw new InvalidArgumentException('Template berada di luar jam resmi.');
                }
                $others = $pdo->prepare(
                    'SELECT id, start_time, end_time
                     FROM schedule_time_slots
                     WHERE is_active = 1 AND id <> :id'
                );
                $others->execute(['id' => $id]);
                foreach ($others->fetchAll() as $other) {
                    if ($start < schedule_parse_time((string) $other['end_time'])
                        && $end > schedule_parse_time((string) $other['start_time'])
                    ) {
                        throw new InvalidArgumentException('Template bertabrakan dengan slot aktif #' . (int) $other['id'] . '.');
                    }
                }
            }
            $stmt = $pdo->prepare('UPDATE schedule_time_slots SET is_active = :active WHERE id = :id');
            $stmt->execute(['active' => $active, 'id' => $id]);
            $_SESSION['flash_success'] = $active ? 'Template diaktifkan.' : 'Template dinonaktifkan.';
        } else {
            throw new InvalidArgumentException('Aksi pengaturan jadwal tidak dikenali.');
        }
    } catch (InvalidArgumentException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_error'] = $exception->getMessage();
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Schedule configuration update failed', $exception);
        $_SESSION['flash_error'] = 'Pengaturan jadwal tidak dapat disimpan.';
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        log_exception('Schedule configuration update failed', $exception);
        $_SESSION['flash_error'] = 'Terjadi kesalahan saat mengubah pengaturan jadwal.';
    }

    redirect('/admin/jadwal/pengaturan.php');
}

$settings = schedule_settings();
$slots = database()->query(
    'SELECT st.*,
            (SELECT COUNT(*) FROM event_sessions es WHERE es.template_id = st.id) AS generated_count
     FROM schedule_time_slots st
     ORDER BY st.sort_order, st.id'
)->fetchAll();
$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Pengaturan Periode &amp; Template</h1><p>Perubahan periode memeriksa seluruh jadwal dan sesi agar tidak keluar dari batas baru.</p></div>
    <a class="btn btn-outline-primary" href="admin/jadwal/index.php"><i class="bi bi-calendar-week me-1"></i> Kembali ke Jadwal</a>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="row g-3">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white fw-semibold">Periode resmi Classmeet</div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?><input type="hidden" name="action" value="save_settings">
                    <label class="form-label" for="timezone">Timezone</label>
                    <select class="form-select mb-3" id="timezone" name="timezone" required>
                        <?php foreach (['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'UTC'] as $timezone): ?>
                            <option value="<?= e($timezone) ?>" <?= $settings['timezone'] === $timezone ? 'selected' : '' ?>><?= e($timezone) ?></option>
                        <?php endforeach; ?>
                        <?php if (!in_array($settings['timezone'], ['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura', 'UTC'], true)): ?>
                            <option value="<?= e($settings['timezone']) ?>" selected><?= e($settings['timezone']) ?></option>
                        <?php endif; ?>
                    </select>
                    <div class="row g-3">
                        <div class="col-sm-6"><label class="form-label" for="period_start_date">Tanggal mulai</label><input class="form-control" id="period_start_date" name="period_start_date" type="date" value="<?= e($settings['period_start_date']) ?>" required></div>
                        <div class="col-sm-6"><label class="form-label" for="period_end_date">Tanggal selesai</label><input class="form-control" id="period_end_date" name="period_end_date" type="date" value="<?= e($settings['period_end_date']) ?>" required></div>
                        <div class="col-sm-6"><label class="form-label" for="day_start_time">Jam mulai</label><input class="form-control" id="day_start_time" name="day_start_time" type="time" value="<?= e(substr($settings['day_start_time'], 0, 5)) ?>" required></div>
                        <div class="col-sm-6"><label class="form-label" for="day_end_time">Jam selesai</label><input class="form-control" id="day_end_time" name="day_end_time" type="time" value="<?= e(substr($settings['day_end_time'], 0, 5)) ?>" required></div>
                    </div>
                    <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-save me-1"></i> Simpan Periode</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Tambah template sesi</div>
            <div class="card-body">
                <form method="post" class="row g-2 align-items-end">
                    <?= csrf_field() ?><input type="hidden" name="action" value="create_slot">
                    <div class="col-md-4"><label class="form-label" for="new_label">Nama</label><input class="form-control" id="new_label" name="label" maxlength="80" required></div>
                    <div class="col-md-3"><label class="form-label" for="new_start">Mulai</label><input class="form-control" id="new_start" name="start_time" type="time" required></div>
                    <div class="col-md-3"><label class="form-label" for="new_end">Selesai</label><input class="form-control" id="new_end" name="end_time" type="time" required></div>
                    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i class="bi bi-plus-lg"></i> Tambah</button></div>
                    <div class="col-12"><label class="form-check"><input class="form-check-input" type="checkbox" name="is_break" value="1"><span class="form-check-label">Waktu istirahat (tidak dibuat menjadi sesi)</span></label></div>
                </form>
            </div>
        </div>
        <div class="table-card mt-3">
            <div class="table-card-header"><strong>Template waktu generator</strong><span class="text-secondary small"><?= count(array_filter($slots, static fn(array $slot): bool => (bool) $slot['is_active'])) ?> aktif</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Label</th><th>Rentang</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
                    <tbody>
                    <?php if (!$slots): ?><tr><td colspan="4" class="text-center py-4 text-secondary">Belum ada template waktu.</td></tr><?php endif; ?>
                    <?php foreach ($slots as $slot): ?>
                        <tr>
                            <?php $slotFormId = 'slot-form-' . (int) $slot['id']; ?>
                            <td><input class="form-control form-control-sm" form="<?= e($slotFormId) ?>" name="label" value="<?= e($slot['label']) ?>" maxlength="80" required></td>
                            <td>
                                    <div class="d-flex gap-1"><input class="form-control form-control-sm" form="<?= e($slotFormId) ?>" type="time" name="start_time" value="<?= e(substr($slot['start_time'], 0, 5)) ?>" required><input class="form-control form-control-sm" form="<?= e($slotFormId) ?>" type="time" name="end_time" value="<?= e(substr($slot['end_time'], 0, 5)) ?>" required></div>
                                    <label class="form-check mt-1"><input class="form-check-input" form="<?= e($slotFormId) ?>" type="checkbox" name="is_break" value="1" <?= $slot['is_break'] ? 'checked' : '' ?>><span class="form-check-label small">Istirahat</span></label>
                            </td>
                            <td><span class="badge <?= $slot['is_active'] ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $slot['is_active'] ? 'Aktif' : 'Nonaktif' ?></span><div class="small text-secondary"><?= (int) $slot['generated_count'] ?> sesi dibuat</div></td>
                            <td class="text-end text-nowrap">
                                    <form method="post" id="<?= e($slotFormId) ?>">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="save_slot"><input type="hidden" name="id" value="<?= (int) $slot['id'] ?>"><input type="hidden" name="is_active" value="<?= $slot['is_active'] ? 1 : 0 ?>">
                                    </form>
                                    <button class="btn btn-sm btn-outline-primary" form="<?= e($slotFormId) ?>" type="submit"><i class="bi bi-save"></i><span class="visually-hidden">Simpan template</span></button>
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="toggle_slot"><input type="hidden" name="id" value="<?= (int) $slot['id'] ?>"><input type="hidden" name="is_active" value="<?= $slot['is_active'] ? 0 : 1 ?>">
                                    <button class="btn btn-sm <?= $slot['is_active'] ? 'btn-outline-secondary' : 'btn-outline-success' ?>" type="submit"><i class="bi <?= $slot['is_active'] ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i><span class="visually-hidden"><?= $slot['is_active'] ? 'Nonaktifkan' : 'Aktifkan' ?></span></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php
$content = ob_get_clean();
render_admin_shell('Pengaturan Jadwal', $content);
