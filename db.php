<?php
declare(strict_types=1);
require_once __DIR__ . '/table_links.php';

function portal_database_config(): array
{
    static $config;
    $path = __DIR__ . '/config.php';
    return $config ??= require is_file($path) ? $path : __DIR__ . '/config.example.php';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!extension_loaded('pdo_sqlsrv')) {
        throw new RuntimeException('Falta habilitar PDO_SQLSRV en PHP.');
    }
    $config = portal_database_config();
    $pdo = new PortalTablePDO($config['dsn'], $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8,
    ]);
    return $pdo;
}

function db_admp24(): PDO
{
    static $pdoAdmp24 = null;
    if ($pdoAdmp24 instanceof PDO) return $pdoAdmp24;
    if (!extension_loaded('pdo_sqlsrv')) {
        throw new RuntimeException('Falta habilitar PDO_SQLSRV en PHP.');
    }
    $config = portal_database_config();
    $dsn = getenv('ADMP24_DSN') ?: ($config['dsn_admp24'] ?? '');
    if ($dsn === '') {
        $dsn = preg_replace_callback('/(^|;)Database\s*=\s*[^;]*/i', static fn(array $match): string => $match[1] . 'Database=ADMP24', (string)$config['dsn'], 1, $replacements);
        if ($replacements === 0) $dsn = rtrim((string)$config['dsn'], ';') . ';Database=ADMP24';
    }
    $pdoAdmp24 = new PortalTablePDO($dsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::SQLSRV_ATTR_ENCODING => PDO::SQLSRV_ENCODING_UTF8,
    ]);
    $pdoAdmp24->portalConnection = 'admp';
    return $pdoAdmp24;
}
