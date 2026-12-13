<?php

declare(strict_types=1);

namespace ASM\Search;

use ASM\Database\QueryPolicy;

final class DatabaseSearchSource
{
    /** @var object */
    private $database;
    private QueryPolicy $policy;

    public function __construct(object $database, QueryPolicy $policy)
    {
        $this->database = $database;
        $this->policy = $policy;
    }

    private string $error = '';

    public function error(): string
    {
        return $this->error;
    }

    public function records(array $filters): array
    {
        $query = (string) ($filters['query'] ?? '');
        $this->error = '';
        $rows = $this->policy->fetch($this->database, $query);
        if ($rows instanceof \WP_Error) {
            $this->error = $rows->get_error_message();
            return array();
        }
        // Alias (user_pass AS b) zmienia nazwę kolumny, więc sekretu szukamy też w treści zapytania i w kluczu wiersza.
        // Celowo cała treść zapytania, także napisy: nazwa opcji albo klucza meta z hasłem stoi zwykle w warunku WHERE.
        $tainted = \ASM\Resources\SecretDetector::isSecretName($query);
        $records = array();
        foreach ($rows as $index => $row) {
            $rowSecret = $tainted || \ASM\Resources\SecretDetector::isSecretName((string) ($row['meta_key'] ?? '') . ' ' . (string) ($row['option_name'] ?? ''));
            foreach ((array) $row as $column => $value) {
                $records[] = array(
                    'resource_type' => 'database_row',
                    'resource_id' => (string) $index,
                    'path' => (string) $column,
                    'content' => is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value),
                    'secret' => $rowSecret || \ASM\Resources\SecretDetector::isSecretName((string) $column),
                );
            }
        }
        return $records;
    }
}
