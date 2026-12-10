<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$databaseName = env_or_default('DB_NAME', DB_NAME);
if ($databaseName !== 'event_certificate_schedule_smoke') {
    throw new RuntimeException('Run this smoke test only on the isolated event_certificate_schedule_smoke database.');
}

$pdo = database();
$identity = 'auth-smoke-' . bin2hex(random_bytes(8));
$_SERVER['REMOTE_ADDR'] = '192.0.2.123';

$pdo->beginTransaction();

try {
    if (auth_login_is_limited($identity)) {
        throw new RuntimeException('A new test identity was unexpectedly rate limited.');
    }

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        auth_record_login_failure($identity);
    }
    if (auth_login_is_limited($identity)) {
        throw new RuntimeException('Rate limiting activated before the configured threshold.');
    }

    auth_record_login_failure($identity);
    if (!auth_login_is_limited($identity)) {
        throw new RuntimeException('Rate limiting did not activate after five failed attempts.');
    }

    $failureCount = $pdo->prepare(
        'SELECT COUNT(*) FROM auth_login_failures WHERE identity_hash = :identity_hash'
    );
    $failureCount->execute(['identity_hash' => auth_hash($identity)]);
    if ((int) $failureCount->fetchColumn() !== 5) {
        throw new RuntimeException('The expected number of hashed login failures was not stored.');
    }

    $pdo->rollBack();
    echo "Authentication security smoke test passed; all temporary data rolled back.\n";
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    throw $exception;
}
