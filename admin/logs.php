<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';

require_admin();
date_default_timezone_set('Asia/Jakarta');

function redact_sensitive_context(array $context): array
{
    $sensitiveKeys = ['password', 'token', 'csrf', 'session', 'cookie', 'secret', 'authorization', 'rfid_uid'];
    $clean = [];
    foreach ($context as $key => $value) {
        $lowerKey = strtolower((string) $key);
        $isSensitive = false;
        foreach ($sensitiveKeys as $needle) {
            if (str_contains($lowerKey, $needle)) {
                $isSensitive = true;
                break;
            }
        }
        if ($isSensitive) {
            $clean[$key] = '[DISENSOR]';
        } elseif (is_array($value)) {
            $clean[$key] = redact_sensitive_context($value);
        } elseif (is_scalar($value) || $value === null) {
            $str = (string) $value;
            $str = preg_replace('/(password|token|session_id|phpsessid)=[^\s&;]+/i', '$1=[DISENSOR]', $str);
            $clean[$key] = $str;
        }
    }
    return $clean;
}

$logFile = dirname(__DIR__) . '/storage/logs/app.log';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'clear_logs') {
        if (is_file($logFile) && is_writable($logFile)) {
            file_put_contents($logFile, '');
            $_SESSION['flash_success'] = 'Log aplikasi berhasil dibersihkan.';
        } else {
            $_SESSION['flash_error'] = 'File log tidak ditemukan atau tidak dapat ditulis.';
        }
    }
    redirect('/admin/logs.php');
}
$entries = [];
$logError = null;
if (is_file($logFile)) {
    $handle = fopen($logFile, 'rb');
    if ($handle === false) {
        $logError = 'File log tersedia tetapi tidak dapat dibaca. Periksa izin folder storage/logs.';
    } else {
        $size = filesize($logFile);
        if (is_int($size) && $size > 524288) {
            fseek($handle, -524288, SEEK_END);
            fgets($handle);
        }
        $contents = stream_get_contents($handle);
        fclose($handle);
        if ($contents === false) {
            $logError = 'Isi file log tidak dapat dibaca.';
        } else {
            $lines = array_slice(array_filter(explode("\n", trim($contents))), -300);
            foreach (array_reverse($lines) as $line) {
                $jsonStart = strpos($line, '{');
                $decoded = $jsonStart !== false ? json_decode(substr($line, $jsonStart), true) : null;
                if (is_array($decoded) && isset($decoded['level'], $decoded['message'])) {
                    $ctx = is_array($decoded['context'] ?? null) ? redact_sensitive_context($decoded['context']) : [];
                    $tsRaw = (string) ($decoded['timestamp'] ?? '');
                    $tsFormatted = $tsRaw;
                    try {
                        if ($tsRaw !== '') {
                            $dt = new DateTimeImmutable($tsRaw);
                            $tsFormatted = $dt->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('d-m-Y H:i:s') . ' WIB';
                        }
                    } catch (Throwable $e) {
                        $tsFormatted = $tsRaw;
                    }
                    $process = (string) ($ctx['path'] ?? '');
                    if ($process === '' && isset($ctx['file'])) {
                        $process = basename((string) $ctx['file']) . (isset($ctx['line']) ? ':' . (int) $ctx['line'] : '');
                    }
                    if ($process === '' && isset($ctx['method'])) {
                        $process = 'Auth (' . (string) $ctx['method'] . ')';
                    }
                    unset($ctx['path'], $ctx['file'], $ctx['line']);
                    $entries[] = [
                        'time' => $tsFormatted,
                        'level' => strtolower((string) $decoded['level']),
                        'message' => (string) $decoded['message'],
                        'process' => $process !== '' ? $process : '-',
                        'detail' => $ctx ? json_encode($ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '-',
                    ];
                } else {
                    $entries[] = [
                        'time' => '-',
                        'level' => 'error',
                        'message' => 'Log sistem PHP',
                        'process' => 'PHP Runtime',
                        'detail' => preg_replace('/(password|token|session_id|phpsessid)=[^\s&;]+/i', '$1=[DISENSOR]', $line),
                    ];
                }
            }
        }
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$levelFilter = strtolower(trim((string) ($_GET['level'] ?? '')));
if (!in_array($levelFilter, ['critical', 'error', 'warning', 'info'], true)) {
    $levelFilter = '';
}

$filtered = array_values(array_filter($entries, static function (array $entry) use ($search, $levelFilter): bool {
    if ($levelFilter !== '' && $entry['level'] !== $levelFilter) {
        return false;
    }
    if ($search !== '') {
        return stripos($entry['message'], $search) !== false
            || stripos($entry['process'], $search) !== false
            || stripos($entry['detail'], $search) !== false;
    }
    return true;
}));

$levelCounts = ['critical' => 0, 'error' => 0, 'warning' => 0, 'info' => 0];
foreach ($entries as $eItem) {
    if (isset($levelCounts[$eItem['level']])) {
        $levelCounts[$eItem['level']]++;
    }
}

$error = flash('flash_error');
$success = flash('flash_success');
ob_start();
?>
<div class="page-heading">
    <div><h1>Monitoring Error</h1><p>Catatan error dan kejadian keamanan aplikasi khusus Admin (informasi sensitif disensor).</p></div>
    <?php if ($entries): ?>
        <form method="post" onsubmit="return confirm('Bersihkan seluruh catatan log aplikasi?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="clear_logs">
            <button class="btn btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i> Bersihkan Log</button>
        </form>
    <?php endif; ?>
</div>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="row g-3 mb-3">
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-exclamation-octagon text-danger"></i><div><strong><?= $levelCounts['critical'] ?></strong><span>Critical</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-bug text-danger"></i><div><strong><?= $levelCounts['error'] ?></strong><span>Error</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-exclamation-triangle text-warning"></i><div><strong><?= $levelCounts['warning'] ?></strong><span>Warning</span></div></div></div>
    <div class="col-6 col-md-3"><div class="stat-card"><i class="bi bi-list-ul"></i><div><strong><?= count($entries) ?></strong><span>Total Baris Log</span></div></div></div>
</div>

<form class="card border-0 shadow-sm p-3 mb-3" method="get">
    <div class="row g-2">
        <div class="col-md-6"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Cari pesan error, halaman, atau detail"></div>
        <div class="col-md-4">
            <select class="form-select" name="level">
                <option value="">Semua jenis</option>
                <?php foreach (['critical', 'error', 'warning', 'info'] as $lvl): ?>
                    <option value="<?= e($lvl) ?>" <?= $levelFilter === $lvl ? 'selected' : '' ?>><?= e(ucfirst($lvl)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button class="btn btn-outline-primary flex-fill" type="submit"><i class="bi bi-search"></i> Filter</button>
            <?php if ($search !== '' || $levelFilter !== ''): ?><a class="btn btn-outline-secondary" href="admin/logs.php"><i class="bi bi-x-lg"></i></a><?php endif; ?>
        </div>
    </div>
</form>

<?php if ($logError): ?>
    <div class="alert alert-warning"><?= e($logError) ?></div>
<?php elseif (!$filtered): ?>
    <div class="alert alert-success">Tidak ada log error yang sesuai dengan filter saat ini.</div>
<?php else: ?>
    <div class="table-card">
        <div class="table-card-header">
            <strong>Riwayat Error &amp; Keamanan</strong>
            <span class="text-secondary small"><?= count($filtered) ?> catatan</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Jenis</th><th>Pesan</th><th>Halaman / Proses</th><th>Detail</th></tr></thead>
                <tbody>
                <?php foreach ($filtered as $row): ?>
                    <?php
                    $badge = match ($row['level']) {
                        'critical', 'error' => 'text-bg-danger',
                        'warning' => 'text-bg-warning',
                        default => 'text-bg-info',
                    };
                    ?>
                    <tr>
                        <td class="small text-nowrap"><?= e($row['time']) ?></td>
                        <td><span class="badge <?= e($badge) ?>"><?= e(strtoupper($row['level'])) ?></span></td>
                        <td><strong><?= e($row['message']) ?></strong></td>
                        <td class="small"><code><?= e($row['process']) ?></code></td>
                        <td class="small text-secondary" style="max-width:340px;overflow-wrap:anywhere"><?= e($row['detail']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php
$content = ob_get_clean();
render_admin_shell('Monitoring Error', $content);
