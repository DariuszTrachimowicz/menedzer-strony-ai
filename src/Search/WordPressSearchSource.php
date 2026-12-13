<?php

declare(strict_types=1);

namespace ASM\Search;

use ASM\Resources\SecretDetector;

final class WordPressSearchSource
{
    private string $area;
    private bool $truncated = false;
    private string $error = '';

    public function error(): string
    {
        return $this->error;
    }

    public function __construct(string $area)
    {
        $this->area = $area;
    }

    /** Czy ostatnie records() pominęło dalsze pasujące wiersze (jest ich więcej niż limit). */
    public function truncated(): bool
    {
        return $this->truncated;
    }

    /**
     * Frazę filtruje baza (LIKE), więc limit liczy pasujące wiersze, a nie najnowsze wiersze tabeli.
     * Stronicowanie: filters.limit (domyślnie 500, najwyżej 1000) i filters.offset.
     */
    public function records(array $filters, string $needle = ''): array
    {
        global $wpdb;
        $this->truncated = false;
        $this->error = '';
        $limit = max(1, min(1000, (int) ($filters['limit'] ?? 500)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $like = '%' . $wpdb->esc_like($needle) . '%';

        if ($this->area === 'content' || $this->area === 'media') {
            // Rewizje i automatyczne szkice zajmowały większość limitu, a nie są treścią strony.
            $where = $this->area === 'media' ? "post_type = 'attachment'" : "post_type <> 'revision' AND post_status <> 'auto-draft'";
            $fields = array('post_title', 'post_content', 'post_excerpt', 'post_name', 'guid');
            $rows = $this->rows(
                "SELECT ID, post_title, post_content, post_excerpt, post_name, guid FROM {$wpdb->posts} WHERE {$where} AND ("
                . implode(' LIKE %s OR ', $fields) . ' LIKE %s) ORDER BY ID DESC',
                array_fill(0, count($fields), $like),
                $limit,
                $offset
            );
            $records = array();
            foreach ($rows as $row) {
                foreach ($fields as $field) {
                    if ((string) $row[$field] !== '') {
                        $records[] = $this->record(
                            $this->area === 'media' ? 'media' : 'post',
                            (string) $row['ID'],
                            $field,
                            (string) $row[$field]
                        );
                    }
                }
            }
            return $records;
        }

        if ($this->area === 'meta') {
            $rows = $this->rows(
                "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id"
                . " WHERE p.post_type <> 'revision' AND m.meta_value LIKE %s ORDER BY m.meta_id DESC",
                array($like),
                $limit,
                $offset
            );
            return array_map(function (array $row): array {
                return $this->record(
                    'post_meta',
                    (string) $row['post_id'],
                    (string) $row['meta_key'],
                    (string) $row['meta_value'],
                    SecretDetector::isSecretName((string) $row['meta_key'])
                );
            }, $rows);
        }

        if ($this->area === 'options') {
            $rows = $this->rows(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_value LIKE %s ORDER BY option_id ASC",
                array($like),
                $limit,
                $offset
            );
            return array_map(function (array $row): array {
                return $this->record(
                    'option',
                    (string) $row['option_name'],
                    'value',
                    (string) $row['option_value'],
                    SecretDetector::isSecretName((string) $row['option_name'])
                );
            }, $rows);
        }

        if ($this->area === 'comments') {
            $rows = $this->rows(
                "SELECT comment_ID, comment_content, comment_author FROM {$wpdb->comments} WHERE (comment_content LIKE %s OR comment_author LIKE %s) ORDER BY comment_ID DESC",
                array($like, $like),
                $limit,
                $offset
            );
            $records = array();
            foreach ($rows as $row) {
                $records[] = $this->record('comment', (string) $row['comment_ID'], 'comment_content', (string) $row['comment_content']);
                $records[] = $this->record('comment', (string) $row['comment_ID'], 'comment_author', (string) $row['comment_author']);
            }
            return $records;
        }

        if ($this->area === 'terms') {
            $rows = $this->rows(
                "SELECT term_id, name, slug FROM {$wpdb->terms} WHERE (name LIKE %s OR slug LIKE %s) ORDER BY term_id DESC",
                array($like, $like),
                $limit,
                $offset
            );
            $records = array();
            foreach ($rows as $row) {
                $records[] = $this->record('term', (string) $row['term_id'], 'name', (string) $row['name']);
                $records[] = $this->record('term', (string) $row['term_id'], 'slug', (string) $row['slug']);
            }
            return $records;
        }

        return array();
    }

    /**
     * Pobiera o jeden wiersz więcej niż limit: nadmiarowy wiersz oznacza obcięcie i nie trafia do wyniku.
     * @param array<int,string> $args
     * @return array<int,array<string,mixed>>
     */
    private function rows(string $sql, array $args, int $limit, int $offset): array
    {
        global $wpdb;
        $rows = (array) $wpdb->get_results(
            $wpdb->prepare($sql . ' LIMIT %d OFFSET %d', array_merge($args, array($limit + 1, $offset))),
            ARRAY_A
        );
        if (! empty($wpdb->last_error)) {
            $this->error = 'błąd odczytu bazy';
        }
        $this->truncated = count($rows) > $limit;
        return array_slice($rows, 0, $limit);
    }

    private function record(string $type, string $id, string $path, string $content, bool $secret = false): array
    {
        return array(
            'resource_type' => $type,
            'resource_id' => $id,
            'path' => $path,
            'content' => $content,
            'secret' => $secret,
        );
    }
}
