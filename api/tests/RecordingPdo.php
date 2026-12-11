<?php

declare(strict_types=1);

namespace Cpdc\Tests;

use Cpdc\Env;
use PDO;

/** A test connection that remembers every statement it prepares, so a test can check what ran in which order. */
final class RecordingPdo extends PDO
{
    /** @var list<string> */
    public array $log = [];

    /** A new connection to the test database, already inside a transaction (the test rolls it back). */
    public static function begin(): self
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            Env::get('DB_HOST'),
            Env::get('DB_PORT'),
            Env::get('DB_NAME')
        );
        $pdo = new self($dsn, Env::get('DB_USER'), Env::get('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->beginTransaction();

        return $pdo;
    }

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->log[] = $query;

        return parent::prepare($query, $options);
    }

    /** @return list<string> the statements that take a row lock, in the order they ran */
    public function lockStatements(): array
    {
        return array_values(array_filter($this->log, static fn (string $q): bool => str_contains($q, 'FOR UPDATE')));
    }
}
