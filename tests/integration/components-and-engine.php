<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file components-and-engine.php
// Sprawdza poprawki po audycie z 13.12.2026: prawdziwe statusy instalacji i usuwania wtyczek oraz motywów,
// cofnięcie operacji failed, weryfikację crona i odczyt wersji rdzenia. Kod wyjścia 1 przy porażce.
// Instaluje i usuwa wtyczki oraz motyw testowej instalacji: nie uruchamiać na produkcji.
if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "Tylko lokalny WordPress testowy.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/theme.php';

$failures = 0;
$check = static function (bool $ok, string $name) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
};
$fails = static function (callable $call, string $code): bool {
    try {
        $call();
    } catch (ASM\Operations\OperationFailure $error) {
        return $error->operationCode() === $code;
    }
    return false;
};
global $wpdb;
$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
wp_set_current_user((int) ($admins[0] ?? 0));
$storage = new ASM\Storage\PrivateStorage(sys_get_temp_dir() . '/asm-test-storage-' . bin2hex(random_bytes(4)), ABSPATH);

// Weryfikacja opcji, którą test może wyłączyć: tak wygląda operacja failed po wykonanym zapisie.
$option = new class {
    public bool $verifies = true;
    private ASM\Resources\OptionResource $inner;
    public function __construct() { $this->inner = new ASM\Resources\OptionResource('update'); }
    public function snapshot(array $target): array { return $this->inner->snapshot($target); }
    public function apply(array $target, array $change): void { $this->inner->apply($target, $change); }
    public function verify(array $target, array $change): ?bool { return $this->verifies ? $this->inner->verify($target, $change) : false; }
    public function rollback(array $target, array $snapshot): void { $this->inner->rollback($target, $snapshot); }
};
$registry = new ASM\Operations\OperationRegistry();
$registry->register('option.update', $option);
foreach (array('install', 'delete') as $action) {
    $registry->register('plugin.' . $action, new ASM\Resources\ComponentResource('plugin', $action, $storage));
    $registry->register('theme.' . $action, new ASM\Resources\ComponentResource('theme', $action, $storage));
}
foreach (array('schedule', 'run', 'delete') as $mode) {
    $registry->register('cron.' . $mode, new ASM\Resources\CronResource($mode));
}
$engine = new ASM\Operations\OperationEngine($registry, new ASM\Storage\OperationStore($wpdb));
// Jak połączenie pełne MCP: podgląd ze strażnikiem, potem wykonanie.
$run = static function (string $action, array $target, array $change) use ($engine): ASM\Operations\Operation {
    $operation = $engine->preview(array('action' => $action, 'target' => $target, 'change' => $change), get_current_user_id(), true);
    return $engine->execute($operation->id(), 'test-' . bin2hex(random_bytes(8)));
};

// 1. Instalacja wtyczki po slugu kończy się verified, a operacja zna identyfikator katalog/plik.php.
$slug = 'hello-dolly';
$present = array_filter(array_keys(get_plugins()), static fn(string $file): bool => dirname($file) === $slug);
if ($present !== array()) {
    delete_plugins(array_values($present));
    wp_clean_plugins_cache(false);
}
if (is_wp_error(plugins_api('plugin_information', array('slug' => $slug, 'fields' => array('sections' => false))))) {
    echo "POMINIĘTO instalację po slugu: brak połączenia z wordpress.org.\n";
} else {
    $installed = $run('plugin.install', array('type' => 'plugins'), array('slug' => $slug));
    $file = (string) ($installed->target()['id'] ?? '');
    wp_clean_plugins_cache(false);
    $check($installed->status() === 'verified' && dirname($file) === $slug && isset(get_plugins()[$file]), 'plugin.install po slugu: verified, target.id = ' . $file);

    // 2a. Usunięcie zainstalowanej wtyczki: verified, a nie failed z pamięci listy wtyczek.
    get_plugins();
    $deleted = $run('plugin.delete', array('type' => 'plugins', 'id' => $file), array());
    $check($deleted->status() === 'verified' && ! file_exists(WP_PLUGIN_DIR . '/' . $slug), 'plugin.delete po instalacji: verified, katalogu nie ma');
}

// 2b. Usunięcie wtyczki bez sieci: lokalna wtyczka testowa, lista wtyczek wczytana przed usunięciem.
$dummy = 'asm-test-delete/asm-test-delete.php';
wp_mkdir_p(WP_PLUGIN_DIR . '/asm-test-delete');
file_put_contents(WP_PLUGIN_DIR . '/' . $dummy, "<?php\n/*\nPlugin Name: ASM Test Delete\nVersion: 1.0.0\n*/\n");
wp_clean_plugins_cache(false);
$check(isset(get_plugins()[$dummy]), 'wtyczka testowa widoczna przed usunięciem');
$deleted = $run('plugin.delete', array('type' => 'plugins', 'id' => $dummy), array());
$check($deleted->status() === 'verified' && ! file_exists(WP_PLUGIN_DIR . '/asm-test-delete'), 'plugin.delete: verified po udanym usunięciu (' . $deleted->status() . ' ' . $deleted->errorCode() . ')');

// 2c. To samo dla motywu: lista motywów jest trzymana w zmiennych statycznych rdzenia.
$themeDir = get_theme_root() . '/asm-test-theme';
wp_mkdir_p($themeDir);
file_put_contents($themeDir . '/style.css', "/*\nTheme Name: ASM Test Theme\nVersion: 1.0.0\n*/\n");
file_put_contents($themeDir . '/index.php', "<?php\n");
wp_clean_themes_cache(false);
$check(isset(wp_get_themes()['asm-test-theme']), 'motyw testowy widoczny przed usunięciem');
$deleted = $run('theme.delete', array('type' => 'themes', 'id' => 'asm-test-theme'), array());
$check($deleted->status() === 'verified' && ! file_exists($themeDir), 'theme.delete: verified po udanym usunięciu (' . $deleted->status() . ' ' . $deleted->errorCode() . ')');

// 3. Operacja failed po wykonanym zapisie daje się cofnąć; późniejsza zmiana blokuje cofnięcie.
$read = static function () use ($wpdb): string {
    return (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'test_asm_failed'");
};
delete_option('test_asm_failed');
add_option('test_asm_failed', 'stara', '', false);
$option->verifies = false;
$failed = $run('option.update', array('type' => 'options', 'id' => 'test_asm_failed'), array('value' => 'nowa'));
$check($failed->status() === 'failed' && $failed->errorCode() === 'asm_verification_failed' && $read() === 'nowa', 'operacja failed: zapis został na stronie');
$check($engine->rollbackAvailable($failed) && $failed->afterHash() !== null, 'operacja failed ma zmierzony stan po zapisie');
$rolledBack = $engine->rollback($failed->id());
$check($rolledBack->status() === 'rolled_back' && $read() === 'stara', 'cofnięcie operacji failed przywraca wartość sprzed zmiany');

$failed = $run('option.update', array('type' => 'options', 'id' => 'test_asm_failed'), array('value' => 'nowa'));
update_option('test_asm_failed', 'zmiana człowieka');
$check($fails(static fn() => $engine->rollback($failed->id()), 'asm_conflict') && $read() === 'zmiana człowieka', 'cofnięcie failed odmawia, gdy stan zmienił się po operacji');
$option->verifies = true;
delete_option('test_asm_failed');

// 4. Cron: usunięcie jednego z dwóch terminów tego samego hooka jest verified, uruchomienie pustego hooka failed.
$hook = 'asm_test_cron_' . bin2hex(random_bytes(4));
$first = time() + 3600;
$second = time() + 7200;
wp_schedule_single_event($first, $hook);
wp_schedule_single_event($second, $hook);
$deleted = $run('cron.delete', array('type' => 'cron', 'hook' => $hook, 'timestamp' => $first), array());
$check($deleted->status() === 'verified' && wp_get_scheduled_event($hook, array(), $first) === false && wp_get_scheduled_event($hook, array(), $second) !== false, 'cron.delete: verified, drugi termin hooka zostaje');
$missing = $run('cron.delete', array('type' => 'cron', 'hook' => $hook, 'timestamp' => $first), array());
$check($missing->status() === 'failed' && $missing->errorCode() === 'asm_cron_delete_failed', 'cron.delete nieistniejącego zdarzenia: failed');
$empty = $run('cron.run', array('type' => 'cron', 'hook' => $hook), array());
$check($empty->status() === 'failed' && $empty->errorCode() === 'asm_cron_hook_unhandled', 'cron.run hooka bez funkcji: failed, nie verified');
$ran = 0;
add_action($hook, static function () use (&$ran): void { $ran++; });
$done = $run('cron.run', array('type' => 'cron', 'hook' => $hook), array());
$check($done->status() === 'verified' && $ran === 1, 'cron.run hooka z funkcją: verified po jednym uruchomieniu');
wp_clear_scheduled_hook($hook);

// 5. Rdzeń: weryfikacja czyta wersję z pliku (aktualizacji nie uruchamiamy).
$core = new ASM\Resources\CoreResource();
$check($core->verify(array(), array('version' => get_bloginfo('version'))) === true && $core->verify(array(), array('version' => '999.0')) === false, 'core.update verify: wersja z wp-includes/version.php');

echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: {$failures}\n";
exit($failures === 0 ? 0 : 1);
