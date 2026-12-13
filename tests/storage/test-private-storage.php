<?php
// Uruchom: php -d zend.assertions=1 tests/storage/test-private-storage.php (pisze tylko w katalogu tymczasowym)
// Audyt 13.12.2026 (B-04, N-01, C-02, J-07): pliki ochronne, limity i kopiowanie strumieniowe magazynu,
// sprzątanie tylko własnych katalogów, czyszczenie audytu partiami.
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }

define('ASM_STORAGE_MAX_FILE_BYTES', 1000);
define('ASM_STORAGE_MAX_BYTES', 3500);

$src = dirname(__DIR__, 2) . '/src/';
require $src . 'Operations/OperationFailure.php';
require $src . 'Storage/PrivateStorage.php';
require $src . 'Storage/Retention.php';

use ASM\Operations\OperationFailure;
use ASM\Storage\PrivateStorage;

function fails(callable $f, string $code): void {
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}

$base = sys_get_temp_dir() . '/asm-test-' . bin2hex(random_bytes(4));
$public = $base . '/public';
$root = $base . '/magazyn';
mkdir($public, 0700, true);

// Pliki ochronne powstają przy tworzeniu magazynu i wracają przy kolejnej inicjalizacji.
$a = new PrivateStorage($root, $public, 'instalacja-a');
assert(strpos((string) file_get_contents($root . '/.htaccess'), 'Require all denied') !== false, '.htaccess dla Apache 2.4');
assert(strpos((string) file_get_contents($root . '/.htaccess'), 'Deny from all') !== false, '.htaccess dla Apache 2.2');
assert(file_get_contents($root . '/index.php') === "<?php // cisza\n");
assert(strpos((string) file_get_contents($root . '/web.config'), 'accessType="Deny"') !== false);
unlink($root . '/.htaccess');
$a = new PrivateStorage($root, $public, 'instalacja-a');
assert(is_file($root . '/.htaccess'), 'brakujący plik ochronny wraca');
assert($a->directories() === array(), 'pliki ochronne nie są katalogami kopii');

// Zapis z pamięci i strumieniem z pliku dają tę samą treść; istniejące położenie plików bez zmian.
$path = $a->store('op-1', 'files/kopia.txt', 'kopia');
assert($path === realpath($root . '/op-1/files/kopia.txt') && file_get_contents($path) === 'kopia');
$source = $base . '/zrodlo.bin';
file_put_contents($source, str_repeat('z', 600));
$copied = $a->storeFile('op-1', 'media/plik.bin', $source);
assert(hash_file('sha256', $copied) === hash_file('sha256', $source) && $a->path('op-1', 'media/plik.bin') === $copied);

// Limit jednej kopii i limit magazynu: błąd przed zapisem, na dysku nic nie przybywa.
fails(static fn() => $a->store('op-2', 'files/duzy.txt', str_repeat('x', 1001)), 'asm_storage_file_too_large');
file_put_contents($source, str_repeat('z', 1001));
fails(static fn() => $a->storeFile('op-2', 'media/duzy.bin', $source), 'asm_storage_file_too_large');
assert(! is_dir($root . '/op-2'), 'odrzucona kopia nie zostawia katalogu');
$a->store('op-3', 'files/a.txt', str_repeat('x', 900));
$a->store('op-3', 'files/b.txt', str_repeat('x', 900));
fails(static fn() => $a->store('op-3', 'files/c.txt', str_repeat('x', 900)), 'asm_storage_full');
assert(! is_file($root . '/op-3/files/c.txt'));
// Zajętość liczy się z dysku, więc nowy obiekt (kolejne żądanie) widzi ten sam limit.
fails(static fn() => (new PrivateStorage($root, $public, 'instalacja-a'))->store('op-4', 'files/c.txt', str_repeat('x', 900)), 'asm_storage_full');
$a->remove('op-3');

// Wspólny magazyn dwóch instalacji: każda widzi swoje katalogi i stare katalogi bez znacznika.
$b = new PrivateStorage($root, $public, 'instalacja-b');
$b->store('op-b', 'files/kopia.txt', 'b');
mkdir($root . '/stary-uklad/files', 0700, true);
file_put_contents($root . '/stary-uklad/files/kopia.txt', 'stara');
assert(array_keys($a->directories()) === array('op-1', 'stary-uklad'), json_encode(array_keys($a->directories())));
assert(array_keys($b->directories()) === array('op-b', 'stary-uklad'));
assert($a->owned('op-1') && ! $a->owned('op-b') && ! $a->owned('stary-uklad'));
// Domyślny magazyn: kopie bez znacznika sprzątamy, cudze nie i to one trafiają do diagnostyki.
assert($a->managed('op-1') && $a->managed('stary-uklad') && ! $a->managed('op-b'));
assert($a->unmanaged() === array('directories' => 1, 'bytes' => 1 + strlen('instalacja-b')), json_encode($a->unmanaged()));
assert(strpos(PrivateStorage::unmanagedNotice($a->unmanaged()), 'nie sprząta: 1 (1 MB)') !== false);

// Sprzątanie instalacji A: jej osierocony katalog i stary katalog bez znacznika znikają po dobie, cudzy zostaje.
$db = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $queries = array();
    public int $audit = 12000;
    public function prepare(string $sql, ...$args): string { return $sql . ' | ' . json_encode($args); }
    public function get_col(string $sql): array { return array(); }
    public function query(string $sql) {
        $this->queries[] = $sql;
        if (strpos($sql, 'wp_asm_audit') === false) { return 0; }
        $deleted = min(5000, $this->audit);
        $this->audit -= $deleted;
        return $deleted;
    }
};
foreach (array('op-1', 'op-b', 'stary-uklad') as $name) {
    touch($root . '/' . $name, time() - 2 * 86400);
}
ASM\Storage\Retention::run($db, $a);
clearstatcache();
assert(! is_dir($root . '/op-1') && ! is_dir($root . '/stary-uklad'), 'własne i stare katalogi usunięte');
assert(file_get_contents($root . '/op-b/files/kopia.txt') === 'b', 'kopia innej instalacji zostaje');

// Audyt: usuwany partiami z limitem, aż partia wróci niepełna; warunek po dacie, okres 30 dni.
$audit = array_values(array_filter($db->queries, static fn(string $q): bool => strpos($q, 'wp_asm_audit') !== false));
assert(count($audit) === 3 && $db->audit === 0, 'trzy partie: 5000, 5000, 2000');
assert(strpos($audit[0], 'DELETE FROM wp_asm_audit WHERE created_at < %s ORDER BY id LIMIT %d') === 0);
$args = json_decode(substr($audit[0], strpos($audit[0], ' | ') + 3), true);
assert($args[1] === 5000 && abs(strtotime($args[0] . ' UTC') - (time() - 30 * 86400)) < 5, 'granica 30 dni');

// Odinstalowanie: pusty magazyn znika razem z plikami ochronnymi, niepusty zostaje.
$a->removeIfEmpty();
assert(is_dir($root), 'magazyn z cudzą kopią zostaje');
$b->remove('op-b');
$b->removeIfEmpty();
clearstatcache();
assert(! file_exists($root), 'pusty magazyn usunięty');

echo "OK\n";
