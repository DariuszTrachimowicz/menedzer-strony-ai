<?php
// Uruchom: php -d zend.assertions=1 tests/updater/test-package-guard.php
// Aktualizator: nazwa katalogu paczki (N-05, N-21), suma kontrolna i obcy adres paczki w pamięci (B-08).
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
final class WP_Error {
    public function __construct(private string $code = '', private string $message = '') {}
    public function get_error_code() { return $this->code; }
}
$tmp = sys_get_temp_dir() . '/asm-upd-' . bin2hex(random_bytes(6));
mkdir($tmp . '/good/ai-site-manager', 0777, true); mkdir($tmp . '/bad/ai-site-manager-2.9.9', 0777, true); mkdir($tmp . '/empty/ai-site-manager', 0777, true);
file_put_contents($tmp . '/good/ai-site-manager/ai-site-manager.php', '<?php');
file_put_contents($tmp . '/bad/ai-site-manager-2.9.9/ai-site-manager.php', '<?php');
file_put_contents($tmp . '/package.zip', 'paczka');
define('ASM_PLUGIN_FILE', '/wp-content/plugins/ai-site-manager/ai-site-manager.php');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['hooks'] = []; $GLOBALS['http'] = []; $GLOBALS['transient'] = false; $GLOBALS['downloads'] = 0;
function add_filter($hook, $cb, $prio = 10, $args = 1) { $GLOBALS['hooks'][$hook] = [$cb, $args]; }
function plugin_basename($file) { return 'ai-site-manager/ai-site-manager.php'; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_remote_get($url, $args = []) { $GLOBALS['http_url'] = $url; return $GLOBALS['http']; }
function wp_remote_head($url, $args = []) { return ['headers' => ['location' => 'https://github.com/DariuszTrachimowicz/menedzer-strony-ai/releases/tag/v9.9.9']]; }
function wp_remote_retrieve_header($r, $h) { return $r['headers'][$h] ?? ''; }
function wp_remote_retrieve_response_code($r) { return $r['code'] ?? 0; }
function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
function download_url($url, $timeout = 300) { $GLOBALS['downloads']++; $copy = $GLOBALS['tmp'] . '/download-' . $GLOBALS['downloads'] . '.zip'; copy($GLOBALS['tmp'] . '/package.zip', $copy); return $copy; }
function get_site_transient($k) { return $GLOBALS['transient']; }
function set_site_transient($k, $v, $ttl) { $GLOBALS['transient'] = $v; }
$GLOBALS['tmp'] = $tmp;
require dirname(__DIR__, 2) . '/src/Updater.php';

use ASM\Updater;

Updater::hooks();
assert(($GLOBALS['hooks']['upgrader_source_selection'][1] ?? 0) === 4 && ($GLOBALS['hooks']['upgrader_pre_download'][1] ?? 0) === 2);
$code = static fn($r): string => $r instanceof WP_Error ? $r->get_error_code() : (string) $r;
$own = ['plugin' => 'ai-site-manager/ai-site-manager.php'];

// Katalog paczki: dobra nazwa przechodzi (także z ukośnikiem na końcu, jak podaje WordPress), zła daje błąd przed instalacją.
assert(Updater::source($tmp . '/good/ai-site-manager/', $tmp . '/good', null, $own) === $tmp . '/good/ai-site-manager/');
assert($code(Updater::source($tmp . '/bad/ai-site-manager-2.9.9/', $tmp . '/bad', null, $own)) === 'asm_update_directory');
assert($code(Updater::source($tmp . '/empty/ai-site-manager/', $tmp . '/empty', null, $own)) === 'asm_update_directory', 'brak pliku głównego');
// Cudze wtyczki, motywy i wcześniejszy błąd przechodzą bez zmian.
assert(Updater::source($tmp . '/bad/ai-site-manager-2.9.9/', $tmp . '/bad', null, ['plugin' => 'inna/inna.php']) === $tmp . '/bad/ai-site-manager-2.9.9/');
assert(Updater::source($tmp . '/bad/ai-site-manager-2.9.9/', $tmp . '/bad', null, ['theme' => 'motyw']) === $tmp . '/bad/ai-site-manager-2.9.9/');
$earlier = new WP_Error('wczesniejszy');
assert(Updater::source($earlier, '', null, $own) === $earlier);

// Suma kontrolna.
$package = 'https://github.com/DariuszTrachimowicz/menedzer-strony-ai/releases/download/v2.9.9/ai-site-manager-2.9.9.zip';
$sum = hash('sha256', 'paczka');
$GLOBALS['http'] = ['code' => 200, 'body' => $sum . "  ai-site-manager-2.9.9.zip\n"];
$file = Updater::download(false, $package);
assert(is_string($file) && is_file($file) && $GLOBALS['http_url'] === $package . '.sha256', 'zgodna suma: paczka pobrana');
$GLOBALS['http'] = ['code' => 200, 'body' => str_repeat('0', 64) . "  ai-site-manager-2.9.9.zip\n"];
$before = $GLOBALS['downloads'];
assert($code(Updater::download(false, $package)) === 'asm_update_checksum');
assert(! is_file($tmp . '/download-' . ($before + 1) . '.zip'), 'niezgodna paczka usunięta');
// Starsze wydanie bez pliku sumy, błąd sieci albo śmieci w pliku: WordPress pobiera jak dotąd.
foreach ([['code' => 404, 'body' => 'Not Found'], new WP_Error('http'), ['code' => 200, 'body' => '<html>']] as $reply) {
    $GLOBALS['http'] = $reply; $before = $GLOBALS['downloads'];
    assert(Updater::download(false, $package) === false && $GLOBALS['downloads'] === $before);
}
// Cudze paczki i adresy podobne do własnego nie są dotykane.
$GLOBALS['http'] = ['code' => 200, 'body' => str_repeat('0', 64)]; $GLOBALS['http_url'] = null;
foreach (['https://downloads.wordpress.org/plugin/akismet.zip', 'https://github.com/obcy/menedzer-strony-ai/releases/download/v2.9.9/ai-site-manager-2.9.9.zip', 'https://github.com/DariuszTrachimowicz/menedzer-strony-ai/releases/download/v2.9.9/ai-site-manager-2.9.8.zip', $package . '?x=1', 'https://github.com.example.net/DariuszTrachimowicz/menedzer-strony-ai/releases/download/v2.9.9/ai-site-manager-2.9.9.zip'] as $foreign) {
    assert(Updater::download(false, $foreign) === false && $GLOBALS['http_url'] === null, $foreign);
}
assert(Updater::download('wynik-innego-filtra', $package) === 'wynik-innego-filtra');

// Pamięć wydania z obcym adresem paczki (zmieniona w bazie) nie trafia do WordPressa: odczyt idzie od nowa.
$GLOBALS['transient'] = ['version' => '99.0.0', 'package' => 'https://obcy.example/x.zip', 'url' => 'https://obcy.example/'];
$release = Updater::release();
assert($release['version'] === '9.9.9' && str_starts_with($release['package'], 'https://github.com/DariuszTrachimowicz/menedzer-strony-ai/releases/download/v9.9.9/'));
// Poprawna pamięć i zapamiętany brak wydania działają jak dotąd.
assert(Updater::release() === $release);
$GLOBALS['transient'] = [];
assert(Updater::release() === null);

foreach (glob($tmp . '/*.zip') ?: [] as $f) { unlink($f); }
unlink($tmp . '/good/ai-site-manager/ai-site-manager.php'); unlink($tmp . '/bad/ai-site-manager-2.9.9/ai-site-manager.php');
foreach (['/good/ai-site-manager', '/good', '/bad/ai-site-manager-2.9.9', '/bad', '/empty/ai-site-manager', '/empty', ''] as $dir) { rmdir($tmp . $dir); }
echo "OK\n";
