<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Database\QueryPolicy;
use ASM\Operations\OperationFailure;
use ASM\Storage\PrivateStorage;

final class DatabaseResource
{
    /** @var object */
    private $database;
    private QueryPolicy $policy;
    private PrivateStorage $storage;
    private ?int $lastAffected = null;
    private bool $lastRollbackSucceeded = false;

    public function __construct(object $database, QueryPolicy $policy, PrivateStorage $storage)
    {
        $this->database = $database;
        $this->policy = $policy;
        $this->storage = $storage;
    }

    public function list(array $params = array()): array
    {
        $databaseName = defined('DB_NAME') ? DB_NAME : '';
        $rows = $this->database->get_results(
            $this->database->prepare(
                'SELECT TABLE_NAME, ENGINE, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, TABLE_COLLATION '
                . 'FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s ORDER BY TABLE_NAME',
                $databaseName
            ),
            ARRAY_A
        );
        return array_values((array) $rows);
    }

    public function get(string $id)
    {
        if (preg_match('/^[A-Za-z0-9_$-]+$/', $id) !== 1) {
            return new \WP_Error('asm_invalid_table', 'Nieprawidłowa nazwa tabeli.', array('status' => 400));
        }
        $exists = $this->database->get_var(
            $this->database->prepare('SHOW TABLES LIKE %s', $id)
        );
        if ($exists !== $id) {
            return new \WP_Error('asm_resource_not_found', 'Nie znaleziono tabeli.', array('status' => 404));
        }
        $create = $this->database->get_row('SHOW CREATE TABLE `' . str_replace('`', '``', $id) . '`', ARRAY_A);
        $indexes = $this->database->get_results('SHOW INDEX FROM `' . str_replace('`', '``', $id) . '`', ARRAY_A);
        return array('table' => $id, 'create' => $create, 'indexes' => $indexes);
    }

    public function snapshot(array $target): array
    {
        return array('target' => $target);
    }

    public function snapshotWithChange(array $target, array $change): array
    {
        $sql = (string) ($change['sql'] ?? '');
        $allowed = $this->policy->validateMutation($sql);
        if ($allowed instanceof \WP_Error) {
            throw new OperationFailure($allowed->get_error_code(), $allowed->get_error_message());
        }

        $backupQuery = (string) ($change['backup_query'] ?? '');
        $rollbackSql = (array) ($change['rollback_sql'] ?? array());
        $nonData = preg_match('/^(OPTIMIZE|REPAIR)\s+TABLE\b/i', ltrim($sql)) === 1;
        // DROP i TRUNCATE: kopię całej tabeli robi wtyczka, bo backup_query i rollback_sql od wołającego nie muszą jej odtwarzać.
        $dump = null;
        if (preg_match('/^\s*(DROP|TRUNCATE)\s+TABLE\b/i', $sql, $kind) === 1) {
            if (preg_match('/^\s*(?:DROP|TRUNCATE)\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_$]+)`?\s*;?\s*$/i', $sql, $name) !== 1) {
                throw new OperationFailure('asm_database_backup_required', 'DROP i TRUNCATE przyjmują jedną tabelę na operację, bez nazwy bazy.');
            }
            $count = $this->policy->fetch($this->database, 'SELECT COUNT(*) AS n FROM `' . $name[1] . '`');
            $create = (array) $this->database->get_row('SHOW CREATE TABLE `' . $name[1] . '`', ARRAY_N);
            if ($count instanceof \WP_Error || empty($create[1])) {
                throw new OperationFailure('asm_database_backup_failed', 'Nie udało się odczytać tabeli do kopii.');
            }
            if ((int) ($count[0]['n'] ?? 0) > QueryPolicy::MAX_ROWS) {
                throw new OperationFailure('asm_database_backup_too_large', 'Tabela ma ponad ' . QueryPolicy::MAX_ROWS . ' wierszy: wtyczka nie zrobi jej kopii, więc nie wykona polecenia.');
            }
            $dump = array('name' => $name[1], 'create' => (string) $create[1], 'dropped' => strtoupper($kind[1]) === 'DROP');
            $backupQuery = 'SELECT * FROM `' . $name[1] . '` LIMIT ' . QueryPolicy::MAX_ROWS;
            $rollbackSql = array();
        }
        if (! $nonData && $dump === null && ($backupQuery === '' || $rollbackSql === array())) {
            throw new OperationFailure(
                'asm_database_backup_required',
                'Zmiana danych wymaga backup_query oraz rollback_sql.'
            );
        }

        $rows = array();
        if ($backupQuery !== '') {
            $rows = $this->policy->fetch($this->database, $backupQuery);
            // Błąd odczytu nie może udawać pustej kopii.
            if ($rows instanceof \WP_Error) {
                throw new OperationFailure($rows->get_error_code(), $rows->get_error_message());
            }
            if (isset($change['expected_rows']) && count($rows) !== (int) $change['expected_rows']) {
                throw new OperationFailure('asm_database_row_conflict', 'Liczba rekordów nie zgadza się z oczekiwaniem.');
            }
            if (! empty($change['expected_rows_hash'])) {
                $actualHash = hash('sha256', (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                if (! hash_equals((string) $change['expected_rows_hash'], $actualHash)) {
                    throw new OperationFailure('asm_database_row_conflict', 'Zbiór rekordów zmienił się od czasu podglądu.');
                }
            }
        }
        foreach ($rollbackSql as $statement) {
            $rollbackAllowed = $this->policy->validateMutation((string) $statement);
            if ($rollbackAllowed instanceof \WP_Error) {
                throw new OperationFailure($rollbackAllowed->get_error_code(), 'Niedozwolone polecenie rollback SQL.');
            }
        }

        $operationId = (string) ($target['_operation_id'] ?? 'snapshot-' . bin2hex(random_bytes(8)));
        $payload = json_encode(
            array(
                'rows' => $rows,
                'backup_query' => $backupQuery,
                'rollback_sql' => array_values($rollbackSql),
                'table' => $dump,
            ),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        $backupPath = $this->storage->store($operationId, 'database/backup.json', $payload);
        return array(
            'backup_path' => $backupPath,
            'rows_count' => count($rows),
            'rows_hash' => hash('sha256', (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'query_hash' => hash('sha256', $sql),
        );
    }

    public function apply(array $target, array $change): void
    {
        $sql = (string) ($change['sql'] ?? '');
        $allowed = $this->policy->validateMutation($sql);
        if ($allowed instanceof \WP_Error) {
            throw new OperationFailure($allowed->get_error_code(), $allowed->get_error_message());
        }
        $result = $this->database->query($sql);
        if ($result === false) {
            throw new OperationFailure('asm_database_execution_failed', 'Polecenie SQL nie zostało wykonane.');
        }
        $this->lastAffected = (int) $result;
    }

    public function verify(array $target, array $change): ?bool
    {
        if (! empty($change['verification_query'])) {
            $rows = $this->policy->fetch($this->database, (string) $change['verification_query']);
            if ($rows instanceof \WP_Error) {
                return false;
            }
            if (! empty($change['verification_hash'])) {
                $hash = hash('sha256', (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                return hash_equals((string) $change['verification_hash'], $hash);
            }
            // Samo zapytanie bez oczekiwanego skrótu niczego nie potwierdza: decyduje liczba zmienionych wierszy.
        }
        if (isset($change['expected_affected_rows'])) {
            return $this->lastAffected === (int) $change['expected_affected_rows'];
        }
        // Zapis, który nie zmienił żadnego wiersza, nie jest potwierdzony (oczekiwane zero: expected_affected_rows).
        $changesRows = preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) ($change['sql'] ?? '')) === 1;
        return $this->lastAffected !== null && ($this->lastAffected > 0 || ! $changesRows);
    }

    public function rollback(array $target, array $snapshot): void
    {
        $this->lastRollbackSucceeded = false;
        $json = file_get_contents((string) ($snapshot['backup_path'] ?? ''));
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($payload)) {
            throw new OperationFailure('asm_database_backup_missing', 'Brakuje prywatnej kopii bazy.');
        }
        $dump = $payload['table'] ?? null;
        if (is_array($dump) && preg_match('/^[A-Za-z0-9_$]+$/', (string) ($dump['name'] ?? '')) === 1) {
            $table = (string) $dump['name'];
            $failed = ! empty($dump['dropped']) && $this->database->query((string) $dump['create']) === false;
            // Wiersze wracają tylko do pustej tabeli: cofnięcie polecenia, które się nie wykonało, niczego nie dubluje.
            $failed = $failed || (int) $this->database->get_var('SELECT COUNT(*) FROM `' . $table . '`') !== 0 || ! empty($this->database->last_error);
            foreach ((array) ($payload['rows'] ?? array()) as $row) {
                $failed = $failed || $this->database->insert($table, (array) $row) === false;
            }
            if ($failed) {
                throw new OperationFailure('asm_database_rollback_failed', 'Nie udało się odtworzyć tabeli z kopii.');
            }
        }
        foreach ((array) ($payload['rollback_sql'] ?? array()) as $statement) {
            $allowed = $this->policy->validateMutation((string) $statement);
            if ($allowed instanceof \WP_Error || $this->database->query((string) $statement) === false) {
                throw new OperationFailure('asm_database_rollback_failed', 'Nie udało się wykonać rollbacku bazy.');
            }
        }
        $this->lastRollbackSucceeded = true;
    }

    public function verifyRollback(array $target, array $snapshot): bool
    {
        if (! $this->lastRollbackSucceeded) {
            return false;
        }
        $json = file_get_contents((string) ($snapshot['backup_path'] ?? ''));
        $payload = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($payload)) {
            return false;
        }
        $query = (string) ($payload['backup_query'] ?? '');
        if ($query === '') {
            return true;
        }
        $rows = $this->policy->fetch($this->database, $query);
        if ($rows instanceof \WP_Error) {
            return false;
        }
        $hash = hash(
            'sha256',
            (string) json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
        return hash_equals((string) ($snapshot['rows_hash'] ?? ''), $hash);
    }
}
