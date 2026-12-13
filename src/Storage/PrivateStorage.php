<?php

declare(strict_types=1);

namespace ASM\Storage;

use ASM\Operations\OperationFailure;

final class PrivateStorage
{
    /** Limit jednej kopii; nadpisuje go stała ASM_STORAGE_MAX_FILE_BYTES. 128 MB mieści kopię katalogu dużej wtyczki (WooCommerce). */
    public const MAX_FILE_BYTES = 134217728;
    /** Limit całego magazynu; nadpisuje go stała ASM_STORAGE_MAX_BYTES. */
    public const MAX_TOTAL_BYTES = 1073741824;
    private const OWNER_FILE = '.asm-owner';
    private const GUARDS = array(
        '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
        'index.php' => "<?php // cisza\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
    );

    private string $root;
    private string $documentRoot;
    private ?string $owner;
    private ?int $usage = null;

    /** @param string|null $owner Identyfikator instalacji; domyślnie opcja asm_mcp_install_id. */
    public function __construct(string $root, string $documentRoot, ?string $owner = null)
    {
        $this->owner = $owner;
        if (! is_dir($root) && ! mkdir($root, 0700, true) && ! is_dir($root)) {
            throw new \RuntimeException('Nie można utworzyć prywatnego katalogu ASM.');
        }

        $resolvedRoot = realpath($root);
        $resolvedDocumentRoot = realpath($documentRoot);
        if ($resolvedRoot === false || $resolvedDocumentRoot === false) {
            throw new \RuntimeException('Nie można ustalić bezpiecznej ścieżki przechowywania.');
        }

        $rootPrefix = rtrim($this->normalize($resolvedRoot), '/') . '/';
        $documentPrefix = rtrim($this->normalize($resolvedDocumentRoot), '/') . '/';
        // Także odwrotnie: magazyn obejmujący stronę dostałby plik .htaccess z zakazem dostępu, a sprzątanie widziałoby cudze katalogi.
        if (strpos($rootPrefix, $documentPrefix) === 0 || strpos($documentPrefix, $rootPrefix) === 0) {
            throw new \RuntimeException('ASM_PRIVATE_STORAGE musi być osobnym katalogiem poza katalogiem publicznym.');
        }

        $this->root = rtrim($resolvedRoot, DIRECTORY_SEPARATOR);
        $this->documentRoot = rtrim($resolvedDocumentRoot, DIRECTORY_SEPARATOR);
        // Magazyn bywa osiągalny z sieci (domena dodatkowa, WordPress w podkatalogu): pliki ochronne odcinają Apache, LiteSpeed i IIS.
        foreach (self::GUARDS as $name => $content) {
            if (! is_file($this->root . DIRECTORY_SEPARATOR . $name)) {
                @file_put_contents($this->root . DIRECTORY_SEPARATOR . $name, $content);
            }
        }
    }

    public function store(string $operationId, string $relativeName, string $bytes): string
    {
        return $this->commit($operationId, $relativeName, strlen($bytes), static function (string $temporary) use ($bytes): bool {
            return file_put_contents($temporary, $bytes, LOCK_EX) === strlen($bytes);
        });
    }

    /** Kopia pliku z dysku strumieniem, bez wczytywania go do pamięci. */
    public function storeFile(string $operationId, string $relativeName, string $source): string
    {
        $size = is_file($source) ? filesize($source) : false;
        if (! is_int($size)) {
            throw new \RuntimeException('Nie można odczytać pliku do kopii.');
        }
        return $this->commit($operationId, $relativeName, $size, static function (string $temporary) use ($source, $size): bool {
            $copied = copy($source, $temporary);
            clearstatcache(true, $temporary);
            return $copied && filesize($temporary) === $size;
        });
    }

    /** Czy katalog kopii ma znacznik tej instalacji. */
    public function owned(string $name): bool
    {
        $owner = $this->owner();
        return $owner !== '' && $this->ownerOf($name) === $owner;
    }

    /** Skrót położenia magazynu i tożsamości instalacji: klucz dla wyników pamiętanych między żądaniami. */
    public function fingerprint(): string
    {
        return substr(hash('sha256', $this->root . '|' . $this->owner()), 0, 12);
    }

    /** Czy sprzątanie i odinstalowanie mogą usunąć ten katalog: własny znacznik, a w domyślnym magazynie także brak znacznika. */
    public function managed(string $name): bool
    {
        return $this->owned($name) || (! defined('ASM_PRIVATE_STORAGE') && $this->ownerOf($name) === '');
    }

    /**
     * Katalogi kopii, których ta instalacja nie sprząta (inna instalacja, adres strony sprzed zmiany domeny,
     * w ASM_PRIVATE_STORAGE także kopie bez znacznika), a które liczą się do limitu magazynu.
     *
     * @return array{directories:int,bytes:int}
     */
    public function unmanaged(): array
    {
        $result = array('directories' => 0, 'bytes' => 0);
        foreach ((array) scandir($this->root) as $name) {
            $name = (string) $name;
            $path = $this->root . DIRECTORY_SEPARATOR . $name;
            if ($name === '.' || $name === '..' || ! preg_match('/^[A-Za-z0-9._-]+$/', $name) || ! is_dir($path) || is_link($path) || $this->managed($name)) {
                continue;
            }
            $result['directories']++;
            // Nieczytelny albo znikający w trakcie katalog nie może wyłączyć panelu ani zastąpić błędu asm_storage_full: rozmiar bywa wtedy zaniżony.
            try {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $item) {
                    $result['bytes'] += $item->isFile() && ! $item->isLink() ? (int) @filesize($item->getPathname()) : 0;
                }
            } catch (\Throwable $error) {
                continue;
            }
        }
        return $result;
    }

    /** Usuwa pliki ochronne i sam magazyn, jeśli nie ma w nim już nic innego (odinstalowanie). */
    public function removeIfEmpty(): void
    {
        if (array_diff((array) scandir($this->root), array('.', '..'), array_keys(self::GUARDS)) !== array()) {
            return;
        }
        // Tylko pliki ochronne o naszej treści; ręcznie wskazany katalog zostaje.
        foreach (self::GUARDS as $name => $content) {
            $path = $this->root . DIRECTORY_SEPARATOR . $name;
            if (is_file($path) && file_get_contents($path) === $content) {
                @unlink($path);
            }
        }
        if (! defined('ASM_PRIVATE_STORAGE')) {
            @rmdir($this->root);
        }
    }

    /** @param array{directories:int,bytes:int} $unmanaged */
    public static function unmanagedNotice(array $unmanaged): string
    {
        return sprintf(
            'W magazynie kopii są katalogi, których ta instalacja nie sprząta: %d (%d MB). Należą do innej instalacji, do adresu strony sprzed zmiany domeny albo nie mają znacznika. Jeśli nie są potrzebne, usuń je ręcznie z katalogu magazynu.',
            $unmanaged['directories'],
            (int) ceil($unmanaged['bytes'] / 1048576)
        );
    }

    /** @param callable(string):bool $write Zapisuje treść do pliku tymczasowego. */
    private function commit(string $operationId, string $relativeName, int $size, callable $write): string
    {
        $relativeName = $this->validateRelative($operationId, $relativeName);

        // Limity przed zapisem: operacja bez kopii ma się nie wykonać, a dysk klienta nie może się zapełnić po cichu.
        $fileLimit = defined('ASM_STORAGE_MAX_FILE_BYTES') ? (int) ASM_STORAGE_MAX_FILE_BYTES : self::MAX_FILE_BYTES;
        $totalLimit = defined('ASM_STORAGE_MAX_BYTES') ? (int) ASM_STORAGE_MAX_BYTES : self::MAX_TOTAL_BYTES;
        if ($size > $fileLimit) {
            throw new OperationFailure('asm_storage_file_too_large', sprintf('Kopia ma %d MB, a limit jednej kopii to %d MB (stała ASM_STORAGE_MAX_FILE_BYTES). Operacja nie została wykonana.', (int) ceil($size / 1048576), (int) floor($fileLimit / 1048576)));
        }
        // Ponowny zapis tej samej kopii (podgląd, potem wykonanie) zastępuje plik, więc liczy się tylko przyrost.
        $existing = $this->root . DIRECTORY_SEPARATOR . $operationId . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($relativeName, './'));
        $replaced = is_file($existing) ? (int) filesize($existing) : 0;
        if ($this->usage() + $size - $replaced > $totalLimit) {
            $foreign = $this->unmanaged();
            throw new OperationFailure('asm_storage_full', sprintf('Magazyn kopii przekroczyłby limit %d MB (stała ASM_STORAGE_MAX_BYTES). Kopie starsze niż 30 dni znikają same. Operacja nie została wykonana.', (int) floor($totalLimit / 1048576))
                . ($foreign['directories'] > 0 ? ' ' . self::unmanagedNotice($foreign) : ''));
        }

        $relativeName = ltrim($relativeName, './');
        $directory = $this->root . DIRECTORY_SEPARATOR . $operationId . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, dirname($relativeName));
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Nie można utworzyć katalogu kopii.');
        }
        // Znacznik właściciela: sprzątanie innej instalacji ze wspólnym ASM_PRIVATE_STORAGE nie ruszy tego katalogu.
        $marker = $this->root . DIRECTORY_SEPARATOR . $operationId . DIRECTORY_SEPARATOR . self::OWNER_FILE;
        if ($this->owner() !== '' && ! is_file($marker)) {
            @file_put_contents($marker, $this->owner());
        }

        $target = $directory . DIRECTORY_SEPARATOR . basename($relativeName);
        $temporary = tempnam($directory, '.asm-');
        if ($temporary === false) {
            throw new \RuntimeException('Nie można utworzyć pliku tymczasowego.');
        }

        try {
            if (! $write($temporary)) {
                throw new \RuntimeException('Nie udało się zapisać pełnej kopii.');
            }
            $this->usage += $size - $replaced;
            @chmod($temporary, 0600);
            if (! rename($temporary, $target)) {
                throw new \RuntimeException('Nie udało się zatwierdzić kopii atomowo.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        @chmod($target, 0600);
        $resolved = realpath($target);
        if ($resolved === false) {
            throw new \RuntimeException('Nie można odczytać zapisanej kopii.');
        }

        return $resolved;
    }

    public function path(string $operationId, string $relativeName): string
    {
        $relativeName = $this->validateRelative($operationId, $relativeName);
        $candidate = $this->root . DIRECTORY_SEPARATOR . $operationId . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativeName);
        $resolved = realpath($candidate);
        $rootPrefix = rtrim($this->normalize($this->root), '/') . '/';
        if ($resolved === false || strpos($this->normalize($resolved), $rootPrefix) !== 0 || ! is_file($resolved)) {
            throw new \RuntimeException('Nie znaleziono prywatnego pliku ASM.');
        }
        return $resolved;
    }

    /** @return array<string,int> Katalogi kopii (operacje i wgrane pliki) z czasem ostatniej zmiany. */
    public function directories(): array
    {
        $items = array();
        foreach ((array) scandir($this->root) as $name) {
            $name = (string) $name;
            $path = $this->root . DIRECTORY_SEPARATOR . $name;
            if ($name !== '.' && $name !== '..' && preg_match('/^[A-Za-z0-9._-]+$/', $name) && is_dir($path) && ! is_link($path)) {
                // Katalog ze znacznikiem innej instalacji nie jest nasz; bez znacznika (stary układ) jak dotąd.
                $owner = $this->ownerOf($name);
                if ($owner === '' || $owner === $this->owner()) {
                    $items[$name] = (int) filemtime($path);
                }
            }
        }
        return $items;
    }

    /**
     * Właściciel kopii: identyfikator instalacji razem z adresem strony. Klon (staging) dziedziczy identyfikator z bazy,
     * a przy wspólnym ASM_PRIVATE_STORAGE nie może uznać kopii produkcji za swoje.
     */
    public static function identity(string $installId): string
    {
        return $installId === '' || ! function_exists('home_url')
            ? $installId
            : $installId . ':' . substr(hash('sha256', (string) home_url('/')), 0, 12);
    }

    private function owner(): string
    {
        if ($this->owner === null) {
            $this->owner = function_exists('get_option') ? self::identity((string) get_option('asm_mcp_install_id', '')) : '';
        }
        return $this->owner;
    }

    private function ownerOf(string $name): string
    {
        $marker = $this->root . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . self::OWNER_FILE;
        return is_file($marker) ? trim((string) file_get_contents($marker)) : '';
    }

    private function usage(): int
    {
        if ($this->usage === null) {
            $this->usage = 0;
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                // Plik tymczasowy innego żądania może zniknąć w trakcie liczenia.
                $this->usage += $item->isFile() && ! $item->isLink() ? (int) @filesize($item->getPathname()) : 0;
            }
        }
        return $this->usage;
    }

    /** Usuwa katalog kopii jednej operacji. Dowiązań nie śledzi, więc nie wyjdzie poza magazyn. */
    public function remove(string $name): void
    {
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $name) || $name === '.' || $name === '..') {
            throw new \InvalidArgumentException('Nieprawidłowy katalog kopii.');
        }
        $path = $this->root . DIRECTORY_SEPARATOR . $name;
        if (! is_dir($path) || is_link($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }

    private function validateRelative(string $operationId, string $relativeName): string
    {
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $operationId)) {
            throw new \InvalidArgumentException('Nieprawidłowy identyfikator operacji.');
        }

        $relativeName = str_replace('\\', '/', $relativeName);
        if ($relativeName === '' || $relativeName[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $relativeName)) {
            throw new \InvalidArgumentException('Nieprawidłowa ścieżka kopii.');
        }
        return ltrim($relativeName, './');
    }

    private function normalize(string $path): string
    {
        return strtolower(str_replace('\\', '/', $path));
    }
}
