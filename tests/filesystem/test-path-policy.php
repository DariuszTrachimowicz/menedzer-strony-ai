<?php
// Uruchom: php -d zend.assertions=1 tests/filesystem/test-path-policy.php
// PathPolicy to bariera między asystentem a systemem plików serwera (J-05).
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private $data = []) {}
    public function get_error_code() { return $this->code; }
}
require dirname(__DIR__, 2) . '/src/Filesystem/PathPolicy.php';

use ASM\Filesystem\PathPolicy;

$base = sys_get_temp_dir() . '/asm-path-' . bin2hex(random_bytes(6));
$root = $base . '/www';
mkdir($root . '/wp-content', 0777, true);
mkdir($base . '/www2');           // katalog o wspólnym prefiksie nazwy
mkdir($base . '/outside');
file_put_contents($root . '/wp-content/a.php', 'a');
file_put_contents($base . '/outside/secret.txt', 's');
file_put_contents($base . '/www2/b.php', 'b');
$root = (string) realpath($root); $base = (string) realpath($base);
$sep = DIRECTORY_SEPARATOR;
$policy = new PathPolicy([$root]);
$code = static fn($r): string => $r instanceof WP_Error ? $r->get_error_code() : 'ok';

// Dozwolone: ścieżka względna, bezwzględna w katalogu, sam katalog, przyszły plik.
assert($policy->resolve('wp-content/a.php') === $root . $sep . 'wp-content' . $sep . 'a.php');
assert($policy->resolve($root . '/wp-content/a.php') === $root . $sep . 'wp-content' . $sep . 'a.php');
assert($policy->resolve($root) === $root);
assert($policy->resolve('wp-content/nowy/plik.php', false) === $root . $sep . 'wp-content' . $sep . 'nowy' . $sep . 'plik.php');
assert($code($policy->resolve('wp-content/brak.php')) === 'asm_path_not_found');

// Wyjście przez „..” w każdej postaci, także gdy wynik wróciłby do katalogu.
foreach (['../outside/secret.txt', 'wp-content/../../outside/secret.txt', '..', 'wp-content/..', 'wp-content\\..\\..\\outside\\secret.txt', $root . '/../outside/secret.txt', 'wp-content/../wp-content/a.php'] as $path) {
    assert($code($policy->resolve($path)) === 'asm_path_forbidden', $path);
    assert($code($policy->resolve($path, false)) === 'asm_path_forbidden', $path . ' (przyszła)');
}
// Ścieżki bezwzględne poza katalogiem, katalog o wspólnym prefiksie, pusta ścieżka, bajt zerowy.
foreach ([$base . '/outside/secret.txt', $base . '/www2/b.php', $base, '/etc/passwd', '', "wp-content/a.php\0.txt"] as $path) {
    assert($code($policy->resolve($path)) === 'asm_path_forbidden', $path);
}
foreach ([$base . '/outside/nowy.txt', $base . '/www2/nowy.php', '/etc/asm-nowy'] as $path) {
    assert($code($policy->resolve($path, false)) === 'asm_path_forbidden', $path . ' (przyszła)');
}

// Dowiązania symboliczne wychodzące poza katalog: plik, katalog i przyszły plik w dowiązanym katalogu.
$links = @symlink($base . '/outside/secret.txt', $root . '/link.txt') && @symlink($base . '/outside', $root . '/linkdir');
if ($links) {
    assert($code($policy->resolve('link.txt')) === 'asm_path_forbidden');
    assert($code($policy->resolve('linkdir/secret.txt')) === 'asm_path_forbidden');
    assert($code($policy->resolve('linkdir/nowy.txt', false)) === 'asm_path_forbidden');
    // Dowiązanie wewnątrz katalogu jest dozwolone i rozwiązuje się do celu.
    assert(symlink($root . '/wp-content', $root . '/inside') && $policy->resolve('inside/a.php') === $root . $sep . 'wp-content' . $sep . 'a.php');
} else {
    echo "POMINIĘTO: dowiązania symboliczne (brak uprawnień w tym systemie)\n";
}

// Brak prawidłowego katalogu dozwolonego to błąd konstrukcji, nie polityka bez granic.
try { new PathPolicy([$base . '/nie-ma']); assert(false, 'brak wyjątku'); } catch (InvalidArgumentException $e) {}

// Sprzątanie.
foreach (['/www/link.txt', '/www/linkdir', '/www/inside'] as $link) { if (is_link($base . $link)) { DIRECTORY_SEPARATOR === '\\' && is_dir($base . $link) ? rmdir($base . $link) : unlink($base . $link); } }
foreach (['/www/wp-content/a.php', '/outside/secret.txt', '/www2/b.php'] as $file) { unlink($base . $file); }
foreach (['/www/wp-content', '/www', '/www2', '/outside', ''] as $dir) { rmdir($base . $dir); }
echo "OK\n";
