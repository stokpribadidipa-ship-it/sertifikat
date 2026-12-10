<?php

declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_PORT = '3306';
const DB_NAME = 'event_certificate';
const DB_USER = 'root';
const DB_PASS = '';

function env_or_default(string $name, string $default): string
{
    $value = getenv($name);
    return is_string($value) && $value !== '' ? $value : $default;
}

function database(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $host = env_or_default('DB_HOST', DB_HOST);
        $port = env_or_default('DB_PORT', DB_PORT);
        $name = env_or_default('DB_NAME', DB_NAME);
        $user = env_or_default('DB_USER', DB_USER);
        $pass = env_or_default('DB_PASS', DB_PASS);
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    return $pdo;
}
