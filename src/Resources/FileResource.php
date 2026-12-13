<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Filesystem\PathPolicy;
use ASM\Operations\OperationFailure;
use ASM\Storage\PrivateStorage;

final class FileResource
{
    /** @var array<string,string> Skrót treści zapisanej w tym żądaniu, do weryfikacji. */
    private array $written = array();

    private string $mode;
    private PathPolicy $paths;
    private PrivateStorage $storage;

    public function __construct(string $mode, PathPolicy $paths, PrivateStorage $storage)
    {
        $this->mode = $mode;
        $this->paths = $paths;
        $this->storage = $storage;
    }

    public function list(array $params = array())
    {
        $path = (string) ($params['path'] ?? '.');
        $resolved = $this->paths->resolve($path, true);
        if ($resolved instanceof \WP_Error) {
            return $resolved;
        }
        if (! is_dir($resolved)) {
            return new \WP_Error('asm_not_a_directory', 'Wskazana ścieżka nie jest katalogiem.', array('status' => 400));
        }
        $items = array();
        foreach ((array) scandir($resolved) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $child = $resolved . DIRECTORY_SEPARATOR . $name;
            $items[] = array(
                'id' => $this->relative($child),
                'name' => $name,
                'type' => is_dir($child) ? 'directory' : 'file',
                'size' => is_file($child) ? filesize($child) : null,
                'modified' => filemtime($child),
                'writable' => is_writable($child),
                'symlink' => is_link($child),
            );
        }
        return $items;
    }

    public function get(string $id)
    {
        $resolved = $this->paths->resolve(rawurldecode($id), true);
        if ($resolved instanceof \WP_Error) {
            return $resolved;
        }
        if (! is_file($resolved) || filesize($resolved) > 2097152) {
            return new \WP_Error('asm_file_not_readable', 'Plik nie istnieje albo przekracza limit odczytu.', array('status' => 400));
        }
        $content = file_get_contents($resolved);
        if (! is_string($content) || strpos($content, "\0") !== false) {
            return new \WP_Error('asm_binary_file', 'Odczyt binarnych plików przez ten endpoint jest zablokowany.', array('status' => 415));
        }
        return array(
            'id' => $this->relative($resolved),
            'content' => $this->redactConfig($resolved, $content),
            'redacted' => $this->redactConfig($resolved, $content) !== $content,
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'modified' => filemtime($resolved),
        );
    }

    public function snapshot(array $target): array
    {
        $path = (string) ($target['path'] ?? $target['id'] ?? '');
        $resolved = $this->paths->resolve($path, $this->mode !== 'create');
        if ($resolved instanceof \WP_Error) {
            if ($this->mode === 'create' && $resolved->get_error_code() === 'asm_path_not_found') {
                return array('exists' => false, 'path' => $path);
            }
            throw new OperationFailure($resolved->get_error_code(), $resolved->get_error_message());
        }
        if (! file_exists($resolved)) {
            return array('exists' => false, 'path' => $resolved);
        }
        if (! is_file($resolved)) {
            throw new OperationFailure('asm_not_a_file', 'Operacja obsługuje wyłącznie pliki.');
        }
        $bytes = file_get_contents($resolved);
        if (! is_string($bytes)) {
            throw new OperationFailure('asm_file_unreadable', 'Nie można odczytać pliku.');
        }
        $operationId = (string) ($target['_operation_id'] ?? 'snapshot-' . bin2hex(random_bytes(8)));
        $backup = $this->storage->store($operationId, 'files/' . hash('sha256', $resolved) . '-' . basename($resolved), $bytes);
        return array(
            'exists' => true,
            'path' => $resolved,
            'backup_path' => $backup,
            'sha256' => hash('sha256', $bytes),
            'permissions' => fileperms($resolved) & 0777,
            'size' => strlen($bytes),
        );
    }

    public function snapshotWithChange(array $target, array $change): array
    {
        $this->assertChange($change);
        $snapshot = $this->snapshot($target);
        if ($this->mode === 'create' && ! empty($snapshot['exists'])) {
            throw new OperationFailure('asm_file_exists', 'Plik już istnieje. Istniejący plik zmienia się akcją file.write albo file.patch.');
        }
        if (in_array($this->mode, array('create', 'write', 'patch'), true)) {
            $this->plannedContent(empty($snapshot['exists']) ? '' : (string) file_get_contents((string) $snapshot['path']), $change);
        }
        if ($this->mode === 'move') {
            $snapshot['destination'] = (string) ($change['destination'] ?? '');
        }
        return $snapshot;
    }

    public function apply(array $target, array $change): void
    {
        $this->applyWithSnapshot($target, $change, array());
    }

    public function applyWithSnapshot(array $target, array $change, array $snapshot): void
    {
        $this->assertChange($change);
        $path = (string) ($target['path'] ?? $target['id'] ?? '');
        $resolved = $this->paths->resolve($path, ! in_array($this->mode, array('create'), true));
        if ($resolved instanceof \WP_Error) {
            throw new OperationFailure($resolved->get_error_code(), $resolved->get_error_message());
        }
        if ($this->mode === 'delete') {
            if (! unlink($resolved)) {
                throw new OperationFailure('asm_file_delete_failed', 'Nie udało się przenieść pliku do kopii prywatnej.');
            }
            return;
        }
        if ($this->mode === 'move') {
            $destination = $this->paths->resolve((string) ($change['destination'] ?? ''), false);
            // Zerwane dowiązanie symboliczne nie „istnieje”, a rename by je zastąpił.
            if ($destination instanceof \WP_Error || file_exists($destination) || is_link($destination)) {
                throw new OperationFailure('asm_file_move_target_invalid', 'Docelowa ścieżka jest nieprawidłowa lub zajęta.');
            }
            if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0755, true)) {
                throw new OperationFailure('asm_file_directory_failed', 'Nie udało się utworzyć katalogu docelowego.');
            }
            // Zmiana rozszerzenia na .php nie może ominąć kontroli składni.
            $this->assertPhpSyntax($destination, (string) file_get_contents($resolved));
            if (! rename($resolved, $destination)) {
                throw new OperationFailure('asm_file_move_failed', 'Nie udało się przenieść pliku.');
            }
            return;
        }

        // Zerwane dowiązanie symboliczne nie „istnieje”, a zapis by je zastąpił.
        if ($this->mode === 'create' && (file_exists($resolved) || is_link($resolved))) {
            throw new OperationFailure('asm_file_exists', 'Plik już istnieje. Istniejący plik zmienia się akcją file.write albo file.patch.');
        }
        $current = is_file($resolved) ? file_get_contents($resolved) : '';
        if (! is_string($current)) {
            throw new OperationFailure('asm_file_unreadable', 'Nie można odczytać pliku przed zapisem.');
        }
        $content = $this->plannedContent($current, $change);
        $this->atomicWrite($resolved, $content, (int) ($snapshot['permissions'] ?? 0644), $this->mode === 'create');
        $this->written[$resolved . '|' . md5(serialize($change))] = hash('sha256', $content);
    }

    /** Brak wymaganego pola albo nieznane pole to błąd przed zapisem, nie pusty plik. */
    private function assertChange(array $change): void
    {
        $fields = array(
            'create' => array('content'),
            'write' => array('content'),
            'patch' => array('old', 'new', 'expected_occurrences'),
            'move' => array('destination'),
        )[$this->mode] ?? array();
        $unknown = array_values(array_diff(array_map('strval', array_keys($change)), $fields));
        if ($unknown) {
            throw new OperationFailure('asm_unsupported_field', 'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Dozwolone: ' . implode(', ', $fields) . '.');
        }
        foreach (array_diff($fields, array('expected_occurrences')) as $field) {
            if (! is_string($change[$field] ?? null)) {
                throw new OperationFailure('asm_missing_field', 'Pole ' . $field . ' jest wymagane i musi być tekstem. Pusty tekst trzeba podać jawnie.');
            }
        }
    }

    /** Treść po zmianie. Odmawia, gdy zapis wstawiłby znacznik redakcji w miejsce ukrytych haseł. */
    private function plannedContent(string $current, array $change): string
    {
        $content = (string) ($change['content'] ?? '');
        if ($this->mode === 'patch') {
            $content = ExactReplacement::apply(
                $current,
                (string) $change['old'],
                (string) $change['new'],
                (int) ($change['expected_occurrences'] ?? 1)
            );
            if ($content instanceof \WP_Error) {
                throw new OperationFailure($content->get_error_code(), $content->get_error_message());
            }
        }
        // Odczyt oddaje hasła jako [REDACTED]. Napis bywa też w zwykłym kodzie, więc liczy się przyrost wystąpień,
        // a przy zapisie całego pliku także każda linia ze znacznikiem: musi istnieć w tej postaci na dysku.
        $marked = static fn(string $text): array => array_count_values(array_filter(preg_split('/\R/', $text) ?: array(), static fn(string $line): bool => str_contains($line, '[REDACTED]')));
        $moved = false;
        if ($this->mode !== 'patch') {
            $had = $marked($current);
            foreach ($marked($content) as $line => $count) {
                $moved = $moved || $count > ($had[$line] ?? 0);
            }
        }
        if ($moved || substr_count($content, '[REDACTED]') > substr_count($current, '[REDACTED]')) {
            throw new OperationFailure('asm_file_redacted_value', 'Treść zawiera [REDACTED] w miejscu ukrytych haseł. Zmień sam fragment akcją file.patch.');
        }
        return $content;
    }

    public function verify(array $target, array $change): ?bool
    {
        $path = (string) ($target['path'] ?? $target['id'] ?? '');
        if ($this->mode === 'move') {
            $destination = $this->paths->resolve((string) ($change['destination'] ?? ''), true);
            return ! ($destination instanceof \WP_Error) && is_file($destination);
        }
        // Po usunięciu szukamy pliku w trybie „musi istnieć”: tylko wtedy brak daje asm_path_not_found.
        $resolved = $this->paths->resolve($path, true);
        if ($this->mode === 'delete') {
            return $resolved instanceof \WP_Error && $resolved->get_error_code() === 'asm_path_not_found';
        }
        if ($resolved instanceof \WP_Error || ! is_file($resolved)) {
            return false;
        }
        $content = file_get_contents($resolved);
        // W tym samym żądaniu znamy pełną treść po zmianie: porównujemy całość, nie liczbę wystąpień.
        $written = $this->written[$resolved . '|' . md5(serialize($change))] ?? null;
        if ($written !== null) {
            return is_string($content) && hash_equals($written, hash('sha256', $content));
        }
        if ($this->mode === 'patch') {
            // Pusty new to usunięcie fragmentu: wtedy sprawdzamy, że old zniknął.
            $new = (string) ($change['new'] ?? '');
            return is_string($content) && ($new === ''
                ? ($change['old'] ?? '') !== '' && substr_count($content, (string) $change['old']) === 0
                : substr_count($content, $new) >= (int) ($change['expected_occurrences'] ?? 1));
        }
        return is_string($content) && hash_equals(hash('sha256', (string) ($change['content'] ?? '')), hash('sha256', $content));
    }

    public function rollback(array $target, array $snapshot): void
    {
        if (empty($snapshot['exists'])) {
            $resolved = $this->paths->resolve((string) ($target['path'] ?? ''), true);
            if (! ($resolved instanceof \WP_Error) && is_file($resolved)) {
                unlink($resolved);
            }
            return;
        }
        $destination = (string) $snapshot['path'];
        $moved = null;
        if ($this->mode === 'move') {
            $moved = $this->paths->resolve((string) ($snapshot['destination'] ?? ''), true);
            // Cofamy tylko własne przeniesienie: pod adresem docelowym leży plik z kopii, a źródła nie ma.
            if (
                $moved instanceof \WP_Error || ! is_file($moved) || file_exists($destination)
                || ! hash_equals((string) ($snapshot['sha256'] ?? ''), (string) hash_file('sha256', $moved))
            ) {
                throw new OperationFailure('asm_file_move_rollback_refused', 'Stan plików nie odpowiada wykonanemu przeniesieniu. Niczego nie zmieniono.');
            }
        }
        $bytes = file_get_contents((string) $snapshot['backup_path']);
        if (! is_string($bytes)) {
            throw new OperationFailure('asm_file_backup_missing', 'Brakuje prywatnej kopii pliku.');
        }
        $this->atomicWrite($destination, $bytes, (int) $snapshot['permissions']);
        if ($moved !== null) {
            unlink($moved);
        }
    }

    public function verifyRollback(array $target, array $snapshot): bool
    {
        if (empty($snapshot['exists'])) {
            $resolved = $this->paths->resolve((string) ($target['path'] ?? $target['id'] ?? ''), true);
            return $resolved instanceof \WP_Error && $resolved->get_error_code() === 'asm_path_not_found';
        }

        $path = (string) ($snapshot['path'] ?? '');
        if (! is_file($path) || ! hash_equals((string) $snapshot['sha256'], (string) hash_file('sha256', $path))) {
            return false;
        }
        if ($this->mode !== 'move') {
            return true;
        }

        $destination = $this->paths->resolve((string) ($snapshot['destination'] ?? ''), true);
        return $destination instanceof \WP_Error && $destination->get_error_code() === 'asm_path_not_found';
    }

    private function atomicWrite(string $path, string $content, int $permissions, bool $exclusive = false): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new OperationFailure('asm_file_directory_failed', 'Nie udało się utworzyć katalogu.');
        }
        $this->assertPhpSyntax($path, $content);
        $temporary = tempnam($directory, '.asm-write-');
        if ($temporary === false || file_put_contents($temporary, $content, LOCK_EX) !== strlen($content)) {
            // Niepełny plik tymczasowy leżałby w katalogu publicznym.
            if (is_string($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
            throw new OperationFailure('asm_file_write_failed', 'Nie udało się zapisać pliku tymczasowego.');
        }
        chmod($temporary, $permissions > 0 ? $permissions : 0644);
        // Tworzenie: link() nie zastąpi pliku, który ktoś założył po naszym sprawdzeniu (rename by go nadpisał).
        if ($exclusive && function_exists('link') && @link($temporary, $path)) {
            @unlink($temporary);
        } elseif ($exclusive && (file_exists($path) || is_link($path))) {
            @unlink($temporary);
            throw new OperationFailure('asm_file_exists', 'Plik już istnieje. Istniejący plik zmienia się akcją file.write albo file.patch.');
        } elseif (! rename($temporary, $path)) {
            @unlink($temporary);
            throw new OperationFailure('asm_file_write_failed', 'Nie udało się atomowo zatwierdzić pliku.');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    private function assertPhpSyntax(string $path, string $content): void
    {
        if (strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) === 'php') {
            try {
                token_get_all($content, TOKEN_PARSE);
            } catch (\ParseError $error) {
                throw new OperationFailure('asm_php_syntax_error', $error->getMessage());
            }
        }
    }

    private function relative(string $path): string
    {
        $root = rtrim(str_replace('\\', '/', ABSPATH), '/');
        $path = str_replace('\\', '/', $path);
        return strpos($path, $root . '/') === 0 ? substr($path, strlen($root) + 1) : $path;
    }

    private function redactConfig(string $path, string $content): string
    {
        $name = strtolower(basename($path));
        if (! in_array($name, array('wp-config.php', '.env', '.user.ini'), true)) {
            return $content;
        }
        $content = preg_replace(
            // Każda stała z PASS, SECRET, KEY, SALT albo TOKEN w nazwie (np. WPMS_SMTP_PASS, WP_REDIS_PASSWORD),
            // także gdy wartość zawiera cudzysłów poprzedzony ukośnikiem.
            '/(define\s*\(\s*[\'\"][A-Z0-9_]*(?:PASS|SECRET|KEY|SALT|TOKEN)[A-Z0-9_]*[\'\"]\s*,\s*)(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")(\s*\))/i',
            '$1\'[REDACTED]\'$2',
            $content
        );
        return (string) preg_replace('/(^\s*[^#=]*(?:PASS|SECRET|TOKEN|KEY)[^=]*=).+$/mi', '$1[REDACTED]', (string) $content);
    }
}
