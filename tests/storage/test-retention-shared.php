<?php
// Uruchom: php -d zend.assertions=1 tests/storage/test-retention-shared.php (pisze tylko w katalogu tymczasowym)
// 2.10.1 (A-01, A-02 z rundy 10 sędziego): wspólny ASM_PRIVATE_STORAGE. Klon ze skopiowaną bazą nie usuwa
// nieoznaczonych kopii produkcji, a kopie sprzed zmiany adresu strony są widoczne w diagnostyce.
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }

$src = dirname(__DIR__, 2) . '/src/';
require $src . 'Operations/OperationFailure.php';
require $src . 'Storage/PrivateStorage.php';
require $src . 'Storage/Retention.php';

use ASM\Storage\PrivateStorage;

$base = sys_get_temp_dir() . '/asm-test-' . bin2hex(random_bytes(4));
$public = $base . '/public';
$root = $base . '/magazyn';
mkdir($public, 0700, true);
define('ASM_PRIVATE_STORAGE', $root);

// Tożsamość zależy od adresu strony: klon i strona po zmianie domeny dostają inną przy tym samym identyfikatorze.
$GLOBALS['home'] = 'https://produkcja.example/';
function home_url(string $path = ''): string { return $GLOBALS['home']; }
$production = PrivateStorage::identity('instalacja');
$GLOBALS['home'] = 'https://klon.example/';
$clone = PrivateStorage::identity('instalacja');
assert($production !== $clone && strpos($production, 'instalacja:') === 0 && PrivateStorage::identity('') === '');

$prod = new PrivateStorage($root, $public, $production);
$copy = new PrivateStorage($root, $public, $clone);
$prod->store('op-prod', 'files/kopia.txt', 'produkcja');
$copy->store('op-klon', 'files/kopia.txt', 'klon');
// Kopia sprzed 2.10.0: bez znacznika, a jej identyfikator jest w bazie produkcji i w bazie klonu.
mkdir($root . '/op-stara/files', 0700, true);
file_put_contents($root . '/op-stara/files/kopia.txt', 'stara produkcji');
mkdir($root . '/op-stara-after', 0700, true);
foreach (array('op-prod', 'op-klon', 'op-stara', 'op-stara-after') as $name) {
    touch($root . '/' . $name, time() - 2 * 86400);
}

// Baza klonu: wszystkie trzy operacje są starsze niż 30 dni i właśnie znikają z tabeli.
$db = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public function prepare(string $sql, ...$args): string { return $sql; }
    public function get_col(string $sql): array { return strpos($sql, 'updated_at <') !== false ? array('op-prod', 'op-klon', 'op-stara') : array(); }
    public function query(string $sql) { return 0; }
};
ASM\Storage\Retention::run($db, $copy);
clearstatcache();
assert(! is_dir($root . '/op-klon'), 'klon sprząta własną kopię');
assert(file_get_contents($root . '/op-stara/files/kopia.txt') === 'stara produkcji' && is_dir($root . '/op-stara-after'), 'nieoznaczona kopia produkcji zostaje');
assert(file_get_contents($root . '/op-prod/files/kopia.txt') === 'produkcja', 'oznaczona kopia produkcji zostaje');

// Diagnostyka klonu: dwie nieoznaczone i jedna cudza, razem z rozmiarem.
$unmanaged = $copy->unmanaged();
assert($unmanaged['directories'] === 3 && $unmanaged['bytes'] === strlen('stara produkcji') + strlen('produkcja') + strlen($production), json_encode($unmanaged));

// Zmiana domeny produkcji: stare kopie nie są już własne, sprzątanie ich nie rusza, a diagnostyka je pokazuje.
$GLOBALS['home'] = 'https://nowa-domena.example/';
$moved = new PrivateStorage($root, $public, PrivateStorage::identity('instalacja'));
assert(! $moved->owned('op-prod') && ! $moved->managed('op-prod') && array_keys($moved->directories()) === array('op-stara', 'op-stara-after'));
ASM\Storage\Retention::run($db, $moved);
clearstatcache();
assert(is_dir($root . '/op-prod') && is_dir($root . '/op-stara'), 'po zmianie adresu nic nie znika');
assert($moved->unmanaged()['directories'] === 3);
// Komunikat o pełnym magazynie mówi, co go zajmuje.
define('ASM_STORAGE_MAX_BYTES', 10);
try {
    $moved->store('op-nowa', 'files/a.txt', str_repeat('x', 100));
    assert(false, 'brak błędu asm_storage_full');
} catch (ASM\Operations\OperationFailure $error) {
    assert($error->operationCode() === 'asm_storage_full' && strpos($error->getMessage(), 'nie sprząta: 3 (') !== false, $error->getMessage());
}

// Nieczytelny katalog cudzej kopii nie przerywa diagnostyki (ekran systemu, błąd asm_storage_full). Root czyta wszystko,
// więc pomiar idzie z konta bez uprawnień.
if (function_exists('posix_seteuid') && posix_geteuid() === 0) {
    foreach (array($base, $public, $root, $root . '/op-prod') as $dir) { chmod($dir, 0755); }
    chmod($root . '/op-prod/.asm-owner', 0644);
    chmod($root . '/op-prod/files', 0700);
    assert(posix_seteuid(65534), 'zmiana konta na nieuprzywilejowane');
    $measured = $moved->unmanaged();
    posix_seteuid(0);
    assert($measured['directories'] === 3, 'nieczytelny katalog jest policzony, rozmiar może być zaniżony: ' . json_encode($measured));
}
foreach (array('op-prod', 'op-stara', 'op-stara-after') as $name) { $prod->remove($name); }
$prod->removeIfEmpty();
rmdir($root); rmdir($public); rmdir($base);
echo "OK\n";
