<?php
// Uruchom: php tests/mcp/test-updater-icons.php (bez WordPressa, funkcje podstawione niżej).
// Regresja 2.9.6: ekran Aktualizacje dostaje ikonę i pole tested, a pliki ikon są w paczce.
define('ASM_PLUGIN_FILE', dirname(__DIR__, 2) . '/ai-site-manager.php');
function plugin_basename($file) { return 'ai-site-manager/ai-site-manager.php'; }
function plugins_url($path, $file) { return 'https://example.test/wp-content/plugins/ai-site-manager/' . $path; }
function get_site_transient($key) { return array('version' => '9.9.9', 'package' => 'https://github.com/DariuszTrachimowicz/menedzer-strony-ai/releases/download/v9.9.9/ai-site-manager-9.9.9.zip', 'url' => 'https://example.test/r'); }
require dirname(__DIR__, 2) . '/src/Updater.php';

$update = ASM\Updater::check(false, array(), 'ai-site-manager/ai-site-manager.php');
$fail = array();
if (($update['tested'] ?? '') === '') { $fail[] = 'brak tested'; }
foreach (array('1x' => 128, '2x' => 256) as $key => $size) {
    $file = dirname(ASM_PLUGIN_FILE) . '/assets/icon-' . $size . 'x' . $size . '.png';
    if (! str_ends_with((string) ($update['icons'][$key] ?? ''), basename($file))) { $fail[] = 'brak icons.' . $key; }
    $dim = is_file($file) ? getimagesize($file) : false;
    if (! $dim || $dim[0] !== $size || $dim[1] !== $size) { $fail[] = 'zły plik ' . basename($file); }
}
if (ASM\Updater::check('x', array(), 'inna/inna.php') !== 'x') { $fail[] = 'obca wtyczka zmieniona'; }
echo $fail ? 'FAIL: ' . implode(', ', $fail) . "\n" : "OK\n";
exit($fail ? 1 : 0);
