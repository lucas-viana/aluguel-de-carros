<?php
declare(strict_types=1);

function getConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = getDatabaseDriver();
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: getDefaultPort($driver);
    $database = getenv('DB_NAME') ?: 'aluguel_veiculos';
    $user = getenv('DB_USER') ?: ($driver === 'pgsql' ? 'postgres' : 'root');
    $password = getenv('DB_PASS') ?: '353742Ap$';
    $autoSeed = readBooleanEnv('DB_AUTO_SEED', true);

    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $serverDsn = buildServerDsn($driver, $host, $port);

    $dsn = buildDatabaseDsn($driver, $host, $port, $database);

    try {
        $serverPdo = new PDO($serverDsn, $user, $password, $options);
        ensureDatabaseExists($serverPdo, $database, $driver);

        $pdo = new PDO($dsn, $user, $password, $options);
        bootstrapDatabaseIfNeeded($pdo, $autoSeed, $driver);
    } catch (PDOException $exception) {
        throw new PDOException(
            'Falha na conexao com o banco de dados. Verifique as credenciais e se o servidor esta em execucao.',
            (int) $exception->getCode(),
            $exception
        );
    }

    return $pdo;
}

function getDatabaseDriver(): string
{
    $driver = strtolower((string) (getenv('DB_DRIVER') ?: 'mysql'));

    if (!in_array($driver, ['mysql', 'pgsql'], true)) {
        return 'mysql';
    }

    return $driver;
}

function getDefaultPort(string $driver): string
{
    return $driver === 'pgsql' ? '5432' : '3306';
}

function buildServerDsn(string $driver, string $host, string $port): string
{
    if ($driver === 'pgsql') {
        $adminDatabase = getenv('DB_ADMIN_DB') ?: 'postgres';
        return sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $adminDatabase);
    }

    return sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port);
}

function buildDatabaseDsn(string $driver, string $host, string $port, string $database): string
{
    if ($driver === 'pgsql') {
        return sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database);
    }

    return sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database);
}

function readBooleanEnv(string $name, bool $default): bool
{
    $value = getenv($name);

    if ($value === false || $value === '') {
        return $default;
    }

    $parsedValue = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsedValue ?? $default;
}

function ensureDatabaseExists(PDO $pdo, string $database, string $driver): void
{
    if ($driver === 'pgsql') {
        $stmt = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :database');
        $stmt->execute(['database' => $database]);

        if ($stmt->fetchColumn()) {
            return;
        }

        $safeDatabase = str_replace('"', '""', $database);
        $pdo->exec(sprintf('CREATE DATABASE "%s"', $safeDatabase));
        return;
    }

    $stmt = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.schemata WHERE SCHEMA_NAME = :database');
    $stmt->execute(['database' => $database]);

    if ($stmt->fetchColumn()) {
        return;
    }

    $safeDatabase = str_replace('`', '``', $database);
    $pdo->exec(
        sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            $safeDatabase
        )
    );
}

function bootstrapDatabaseIfNeeded(PDO $pdo, bool $autoSeed, string $driver): void
{
    $existingTables = countExistingCoreTables($pdo, $driver);
    $schemaFile = $driver === 'pgsql' ? 'schema.pgsql.sql' : 'schema.sql';
    $seedFile = $driver === 'pgsql' ? 'seed.pgsql.sql' : 'seed.sql';

    if ($existingTables === 0) {
        executeSqlFile($pdo, dirname(__DIR__) . '/database/' . $schemaFile);
        if ($autoSeed) {
            executeSqlFile($pdo, dirname(__DIR__) . '/database/' . $seedFile);
        }
        return;
    }

    if ($existingTables === 3 && $autoSeed && areCoreTablesEmpty($pdo)) {
        executeSqlFile($pdo, dirname(__DIR__) . '/database/' . $seedFile);
        return;
    }

    if ($existingTables > 0 && $existingTables < 3) {
        throw new PDOException('Estrutura de banco parcial detectada. Ajuste as tabelas manualmente antes de continuar.');
    }
}

function countExistingCoreTables(PDO $pdo, string $driver): int
{
    if ($driver === 'pgsql') {
        $stmt = $pdo->query(
            "SELECT COUNT(*)
            FROM information_schema.tables
            WHERE table_schema = current_schema()
              AND table_name IN ('usuarios', 'veiculos', 'alugueis')"
        );

        return (int) $stmt->fetchColumn();
    }

    return (int) $pdo->query(
        "SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name IN ('usuarios', 'veiculos', 'alugueis')"
    )->fetchColumn();
}

function areCoreTablesEmpty(PDO $pdo): bool
{
    return (int) $pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM veiculos')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM alugueis')->fetchColumn() === 0;
}

function executeSqlFile(PDO $pdo, string $filePath): void
{
    $sqlScript = file_get_contents($filePath);

    if ($sqlScript === false) {
        throw new PDOException('Nao foi possivel ler o arquivo SQL de inicializacao.');
    }

    $statements = preg_split('/;\s*(?:\r?\n|$)/', $sqlScript);

    if ($statements === false) {
        throw new PDOException('Nao foi possivel processar o script SQL de inicializacao.');
    }

    foreach ($statements as $statement) {
        $trimmed = trim($statement);

        if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
            continue;
        }

        if (preg_match('/^CREATE\s+DATABASE\b/i', $trimmed) === 1 || preg_match('/^USE\s+/i', $trimmed) === 1) {
            continue;
        }

        $pdo->exec($trimmed);
    }
}
