<?php

declare(strict_types=1);

namespace ASM\Search;

final class SearchService
{
    /** @var array<string,object> */
    private array $sources;

    /** @param array<string,object> $sources */
    public function __construct(array $sources)
    {
        $this->sources = $sources;
    }

    /**
     * @param array<int,string> $areas
     * @param array<string,mixed> $filters
     * @return array<int,array<string,mixed>>
     */
    public function search(array $areas, string $needle, array $filters): array
    {
        if ($needle === '') {
            return array();
        }

        $results = array();
        $markers = array();
        foreach ($areas as $area) {
            if (! isset($this->sources[$area])) {
                continue;
            }
            $records = $this->sources[$area]->records($filters, $needle);
            // Błąd źródła nie może wyglądać jak brak wyników.
            if (method_exists($this->sources[$area], 'error') && $this->sources[$area]->error() !== '') {
                $markers[] = array(
                    'resource_type' => 'search_error',
                    'resource_id' => (string) $area,
                    'path' => '',
                    'context' => 'Wyszukiwanie w obszarze „' . $area . '” nie wykonało się: ' . $this->sources[$area]->error(),
                    'occurrences' => 0,
                    'content_hash' => '',
                    'redacted' => false,
                );
            }
            // Obcięcie jest jawnym wierszem na końcu wyniku: bez niego „podmień wszędzie” pomija resztę po cichu.
            if (method_exists($this->sources[$area], 'truncated') && $this->sources[$area]->truncated()) {
                $markers[] = array(
                    'resource_type' => 'search_truncated',
                    'resource_id' => (string) $area,
                    'path' => '',
                    'context' => 'Wyników w obszarze „' . $area . '” jest więcej, niż zwrócono. Pobierz kolejną stronę (filters.offset, w plikach węższy filters.path) albo zawęź frazę.',
                    'occurrences' => 0,
                    'content_hash' => '',
                    'redacted' => false,
                    'truncated' => true,
                );
            }
            foreach ($records as $record) {
                $content = isset($record['content']) ? (string) $record['content'] : '';
                $occurrences = $this->occurrences($content, $needle);
                if ($occurrences === 0) {
                    continue;
                }

                // Hasła siedzą też w wartościach złożonych (np. wp_mail_smtp: smtp.pass): opcja, meta albo wiersz SQL
                // z serializacją lub JSON-em i kluczem o nazwie sekretu nie pokazuje fragmentu treści.
                $nested = ! in_array($record['resource_type'] ?? $area, array('post', 'file', 'comment', 'term'), true)
                    && preg_match('/^\s*(?:[aO]:\d+:|\{|\[)/', $content) === 1
                    && \ASM\Resources\SecretDetector::isSecretName($content);
                $secret = ! empty($record['secret']) || $nested;
                $results[] = array(
                    'resource_type' => (string) ($record['resource_type'] ?? $area),
                    'resource_id' => (string) ($record['resource_id'] ?? ''),
                    'path' => (string) ($record['path'] ?? ''),
                    'context' => $secret ? '[REDACTED]' : $this->context($content, $needle),
                    'occurrences' => $occurrences,
                    'content_hash' => hash('sha256', $content),
                    'redacted' => $secret,
                );
            }
        }

        return array_merge($results, $markers);
    }

    private function occurrences(string $content, string $needle): int
    {
        $matched = preg_match_all('/' . preg_quote($needle, '/') . '/iu', $content, $matches);
        // Treść spoza UTF-8 (stare kodowanie, dane binarne) wywraca flagę u: wtedy liczymy bajtowo, zamiast zgłaszać zero.
        if (! is_int($matched)) {
            $matched = preg_match_all('/' . preg_quote($needle, '/') . '/i', $content, $matches);
        }
        return is_int($matched) ? $matched : 0;
    }

    private function context(string $content, string $needle): string
    {
        // Pozycje w znakach: bajtowe stripos nie łączy „ŁÓDŹ” z „łódź”, a substr tnie polskie litery w połowie.
        if (function_exists('mb_stripos') && mb_check_encoding($content, 'UTF-8')) {
            $position = mb_stripos($content, $needle, 0, 'UTF-8');
            if ($position === false) {
                return '';
            }
            $start = max(0, $position - 80);
            $length = mb_strlen($needle, 'UTF-8') + 160;
            return ($start > 0 ? '…' : '') . mb_substr($content, $start, $length, 'UTF-8')
                . (($start + $length) < mb_strlen($content, 'UTF-8') ? '…' : '');
        }
        $position = stripos($content, $needle);
        if ($position === false) {
            return '';
        }

        $start = max(0, $position - 80);
        $length = strlen($needle) + 160;
        $context = substr($content, $start, $length);
        return ($start > 0 ? '…' : '') . $context
            . (($start + $length) < strlen($content) ? '…' : '');
    }
}
