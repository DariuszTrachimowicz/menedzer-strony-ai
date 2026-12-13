<?php
// Uruchom: php -d zend.assertions=1 tests/resources/test-files-options.php
// Regresje po audycie 2026-12-13: zapis [REDACTED] do pliku, brak pola content, pusty new i old w file.patch,
// cofnięcie file.move, opcje chronione, option.update bez value.
declare(strict_types=1);
namespace {
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
define('ASM_PLUGIN_DIR', dirname(__DIR__, 2) . '/');
define('ARRAY_A', 'ARRAY_A');

class WP_Error {
    private string $code;
    private string $message;
    public function __construct(string $code = '', string $message = '', $data = null) { $this->code = $code; $this->message = $message; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

// Tabela opcji: nazwa => [wartość, autoload]. Baza porównuje nazwy bez wielkości liter i akcentów.
$GLOBALS['options'] = array();
$GLOBALS['wpdb'] = new class {
    public string $options = 'wp_options';
    public function prepare(string $sql, ...$args) { return array($sql, $args[0]); }
    private function find(string $name): ?string {
        $fold = static fn(string $v): string => strtolower(strtr(trim($v), array('é' => 'e', 'É' => 'e')));
        foreach (array_keys($GLOBALS['options']) as $stored) {
            if ($fold((string) $stored) === $fold($name)) { return (string) $stored; }
        }
        return null;
    }
    public function get_var(array $query) { return $this->find($query[1]); }
    public function get_row(array $query, $output = null) {
        $stored = $this->find($query[1]);
        return $stored === null ? null : array('option_value' => $GLOBALS['options'][$stored][0], 'autoload' => $GLOBALS['options'][$stored][1]);
    }
};
function maybe_unserialize($v) { return $v; }
function get_option(string $name, $default = false) { return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name][0] : $default; }
function update_option(string $name, $value): bool {
    if (array_key_exists($name, $GLOBALS['options']) && $GLOBALS['options'][$name][0] === $value) { return false; }
    $GLOBALS['options'][$name] = array($value, $GLOBALS['options'][$name][1] ?? 'auto');
    return true;
}
function delete_option(string $name): bool { unset($GLOBALS['options'][$name]); return true; }
function wp_set_option_autoload(string $name, bool $autoload): bool { $GLOBALS['options'][$name][1] = $autoload ? 'on' : 'off'; return true; }
function get_role(string $role) {
    $caps = array('subscriber' => array('read'), 'customer' => array('read'), 'author' => array('read', 'edit_posts', 'upload_files'), 'administrator' => array('read', 'edit_posts', 'manage_options'), 'kadry' => array('read', 'list_users'));
    if (! isset($caps[$role])) { return null; }
    return new class($caps[$role]) {
        private array $caps;
        public function __construct(array $caps) { $this->caps = $caps; }
        public function has_cap(string $cap): bool { return in_array($cap, $this->caps, true); }
    };
}

require ASM_PLUGIN_DIR . 'src/Operations/OperationFailure.php';
require ASM_PLUGIN_DIR . 'src/Filesystem/PathPolicy.php';
require ASM_PLUGIN_DIR . 'src/Storage/PrivateStorage.php';
require ASM_PLUGIN_DIR . 'src/Resources/ExactReplacement.php';
require ASM_PLUGIN_DIR . 'src/Resources/FileResource.php';
require ASM_PLUGIN_DIR . 'src/Resources/OptionResource.php';
}

namespace {
use ASM\Operations\OperationFailure;
use ASM\Resources\FileResource;
use ASM\Resources\OptionResource;

function fails(callable $f, string $code): void {
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}

// ---------- Pliki ----------
$base = sys_get_temp_dir() . '/asm-test-' . bin2hex(random_bytes(4));
mkdir($base . '/site', 0777, true);
$site = realpath($base . '/site');
define('ABSPATH', $site . '/');
$paths = new ASM\Filesystem\PathPolicy(array($site));
$storage = new ASM\Storage\PrivateStorage($base . '/storage', $site);
$file = static fn(string $mode): FileResource => new FileResource($mode, $paths, $storage);
$t = static fn(string $name): array => array('type' => 'files', 'path' => $name, '_operation_id' => 'test');
$put = static function (string $name, string $content) use ($site): void { file_put_contents($site . '/' . $name, $content); };
$read = static fn(string $name): string => (string) file_get_contents($site . '/' . $name);

// 1. Treść z odczytu (hasła jako [REDACTED]) nie wraca do pliku: file.write, file.create, file.patch.
$config = "<?php\ndefine('DB_PASSWORD', 'tajne');\ndefine('AUTH_KEY', 'sol');\n";
$put('wp-config.php', $config);
$shown = $file('read')->get('wp-config.php');
assert($shown['redacted'] === true && substr_count($shown['content'], '[REDACTED]') === 2);
$back = $shown['content'] . "define('WP_DEBUG', true);\n";
fails(fn() => $file('write')->snapshotWithChange($t('wp-config.php'), array('content' => $back)), 'asm_file_redacted_value');
fails(fn() => $file('write')->apply($t('wp-config.php'), array('content' => $back)), 'asm_file_redacted_value');
assert($read('wp-config.php') === $config, 'plik z hasłami bez zmian');
fails(fn() => $file('patch')->apply($t('wp-config.php'), array('old' => "'tajne'", 'new' => "'[REDACTED]'")), 'asm_file_redacted_value');
fails(fn() => $file('create')->apply($t('.env'), array('content' => "DB_PASS=[REDACTED]\n")), 'asm_file_redacted_value');
assert($read('wp-config.php') === $config && ! file_exists($site . '/.env'));
// Dopisanie linii bez ruszania haseł działa.
$patch = array('old' => "define('AUTH_KEY'", 'new' => "define('WP_DEBUG', true);\ndefine('AUTH_KEY'");
$file('patch')->apply($t('wp-config.php'), $patch);
assert(str_contains($read('wp-config.php'), "'tajne'") && $file('patch')->verify($t('wp-config.php'), $patch) === true);
// Plik, który sam ma ten napis w kodzie, da się zapisać, dopóki napisów nie przybywa.
$put('kod.php', "<?php\nreturn '[REDACTED]';\n");
$file('write')->apply($t('kod.php'), array('content' => "<?php\n// zmiana\nreturn '[REDACTED]';\n"));
assert(str_contains($read('kod.php'), '// zmiana'));
fails(fn() => $file('write')->apply($t('kod.php'), array('content' => "<?php\nreturn '[REDACTED][REDACTED]';\n")), 'asm_file_redacted_value');

// 2. Brak content to błąd, nie pusty plik. Pusty tekst tylko jawnie.
$put('styl.css', 'a{color:red}');
fails(fn() => $file('write')->snapshotWithChange($t('styl.css'), array()), 'asm_missing_field');
fails(fn() => $file('write')->apply($t('styl.css'), array()), 'asm_missing_field');
fails(fn() => $file('write')->apply($t('styl.css'), array('contents' => 'x')), 'asm_unsupported_field');
fails(fn() => $file('write')->apply($t('styl.css'), array('content' => array('x'))), 'asm_missing_field');
fails(fn() => $file('create')->apply($t('nowy.txt'), array('body' => 'x')), 'asm_unsupported_field');
fails(fn() => $file('create')->apply($t('nowy.txt'), array()), 'asm_missing_field');
assert($read('styl.css') === 'a{color:red}' && ! file_exists($site . '/nowy.txt'));
$file('write')->apply($t('styl.css'), array('content' => ''));
assert($read('styl.css') === '' && $file('write')->verify($t('styl.css'), array('content' => '')) === true);

// 3. file.create tworzy wyłącznie nowy plik.
$put('robots.txt', 'stary');
fails(fn() => $file('create')->snapshotWithChange($t('robots.txt'), array('content' => 'nowy')), 'asm_file_exists');
fails(fn() => $file('create')->apply($t('robots.txt'), array('content' => 'nowy')), 'asm_file_exists');
assert($read('robots.txt') === 'stary');
$snapshot = $file('create')->snapshotWithChange($t('nowy.txt'), array('content' => 'nowy'));
assert($snapshot['exists'] === false);
$file('create')->apply($t('nowy.txt'), array('content' => 'nowy'));
assert($read('nowy.txt') === 'nowy' && $file('create')->verify($t('nowy.txt'), array('content' => 'nowy')) === true);

// 4. file.patch: pusty new usuwa fragment i przechodzi weryfikację, pusty old to błąd przed zapisem.
$put('tekst.txt', "raz\ndwa\ntrzy\n");
$remove = array('old' => "dwa\n", 'new' => '');
$file('patch')->snapshotWithChange($t('tekst.txt'), $remove);
$file('patch')->apply($t('tekst.txt'), $remove);
assert($read('tekst.txt') === "raz\ntrzy\n" && $file('patch')->verify($t('tekst.txt'), $remove) === true);
$put('tekst.txt', "raz\ndwa\ntrzy\n");
assert($file('patch')->verify($t('tekst.txt'), $remove) === false, 'fragment nadal jest: weryfikacja false');
fails(fn() => $file('patch')->snapshotWithChange($t('tekst.txt'), array('old' => '', 'new' => 'x')), 'asm_invalid_search_value');
fails(fn() => $file('patch')->apply($t('tekst.txt'), array('old' => '', 'new' => 'x')), 'asm_invalid_search_value');
fails(fn() => $file('patch')->apply($t('tekst.txt'), array('old' => 'dwa')), 'asm_missing_field');
fails(fn() => $file('patch')->apply($t('tekst.txt'), array('new' => 'x')), 'asm_missing_field');
assert($read('tekst.txt') === "raz\ndwa\ntrzy\n");

// 5. Cofnięcie file.move działa tylko na własnym przeniesieniu.
$put('a.txt', 'źródło');
$put('b.txt', 'niezależny plik');
$move = $file('move');
$snapshot = $move->snapshotWithChange($t('a.txt'), array('destination' => 'b.txt'));
fails(fn() => $move->applyWithSnapshot($t('a.txt'), array('destination' => 'b.txt'), $snapshot), 'asm_file_move_target_invalid');
fails(fn() => $move->rollback($t('a.txt'), $snapshot), 'asm_file_move_rollback_refused');
assert($read('a.txt') === 'źródło' && $read('b.txt') === 'niezależny plik', 'nieudane przeniesienie: cofnięcie nie rusza plików');
// Udane przeniesienie cofa się normalnie.
$snapshot = $move->snapshotWithChange($t('a.txt'), array('destination' => 'c.txt'));
$move->applyWithSnapshot($t('a.txt'), array('destination' => 'c.txt'), $snapshot);
assert(! file_exists($site . '/a.txt') && $read('c.txt') === 'źródło');
$move->rollback($t('a.txt'), $snapshot);
assert($read('a.txt') === 'źródło' && ! file_exists($site . '/c.txt') && $move->verifyRollback($t('a.txt'), $snapshot) === true);
// Plik docelowy zmieniony po przeniesieniu albo źródło założone na nowo: odmowa.
$snapshot = $move->snapshotWithChange($t('a.txt'), array('destination' => 'c.txt'));
$move->applyWithSnapshot($t('a.txt'), array('destination' => 'c.txt'), $snapshot);
$put('c.txt', 'ktoś zmienił');
fails(fn() => $move->rollback($t('a.txt'), $snapshot), 'asm_file_move_rollback_refused');
assert($read('c.txt') === 'ktoś zmienił' && ! file_exists($site . '/a.txt'));
$put('c.txt', 'źródło');
$put('a.txt', 'nowy plik pod starym adresem');
fails(fn() => $move->rollback($t('a.txt'), $snapshot), 'asm_file_move_rollback_refused');
assert($read('a.txt') === 'nowy plik pod starym adresem' && $read('c.txt') === 'źródło');
fails(fn() => $move->apply($t('a.txt'), array()), 'asm_missing_field');
// Zerwane dowiązanie w miejscu docelowym nie „istnieje”, a rename by je zastąpił.
if (@symlink($site . '/nie-ma-takiego-pliku', $site . '/wiszace.txt')) {
    $before = $read('a.txt');
    fails(fn() => $move->apply($t('a.txt'), array('destination' => 'wiszace.txt')), 'asm_file_move_target_invalid');
    assert(is_link($site . '/wiszace.txt') && $read('a.txt') === $before, 'dowiązanie i plik źródłowy zostają');
    unlink($site . '/wiszace.txt');
}

// 6. Kontrola składni PHP przed zapisem, także przy zmianie rozszerzenia przez file.move.
$put('dobry.php', "<?php\necho 1;\n");
fails(fn() => $file('write')->apply($t('dobry.php'), array('content' => "<?php\necho 1\n}")), 'asm_php_syntax_error');
assert($read('dobry.php') === "<?php\necho 1;\n");
$put('zly.txt', "<?php\nfunction (");
fails(fn() => $move->apply($t('zly.txt'), array('destination' => 'zly.php')), 'asm_php_syntax_error');
assert(file_exists($site . '/zly.txt') && ! file_exists($site . '/zly.php'));

// ---------- Opcje ----------
$update = new OptionResource('update');
$delete = new OptionResource('delete');
$secret = new OptionResource('replace_secret');
$o = static fn(string $name): array => array('type' => 'options', 'id' => $name);
$GLOBALS['options'] = array(
    'siteurl' => array('https://example.test', 'on'), 'home' => array('https://example.test', 'on'),
    'default_role' => array('subscriber', 'on'), 'wp_user_roles' => array(array(), 'on'),
    'active_plugins' => array(array(), 'on'), 'blogname' => array('Strona', 'on'),
    'duza_opcja' => array(array('a' => 1), 'on'), 'asm_mcp_install_id' => array('id', 'off'),
);
$before = $GLOBALS['options'];

// 7. Opcje chronione: odmowa w podglądzie i przy zapisie, dla zmiany, usunięcia i podmiany hasła.
$protected = array('siteurl', 'home', 'active_plugins', 'active_sitewide_plugins', 'template', 'stylesheet', 'admin_email', 'new_admin_email',
    'wp_user_roles', 'wp_2_user_roles', 'asm_mcp_install_id', 'asm_schema_version', '_site_transient_asm_update_release', '_transient_timeout_asm_mcp_cimd_x',
    'SiteURL', 'sitéurl', 'users_can_register', 'upload_path', '_site_transient_update_plugins');
foreach ($protected as $name) {
    fails(fn() => $update->snapshotWithChange($o($name), array('value' => 'x')), 'asm_option_protected');
    fails(fn() => $update->apply($o($name), array('value' => 'x')), 'asm_option_protected');
    fails(fn() => $update->apply($o($name), array('autoload' => false)), 'asm_option_protected');
    fails(fn() => $delete->apply($o($name), array()), 'asm_option_protected');
    fails(fn() => $secret->apply($o($name), array('value' => 'x')), 'asm_option_protected');
}
foreach (array('administrator', 'author', 'kadry', 'nie-ma-takiej', array('subscriber'), '') as $role) {
    fails(fn() => $update->apply($o('default_role'), array('value' => $role)), 'asm_option_protected');
    fails(fn() => $secret->apply($o('Default_Role'), array('value' => $role)), 'asm_option_protected');
}
assert($GLOBALS['options'] === $before, 'żadna odmowa nie zmieniła opcji');
$update->apply($o('default_role'), array('value' => 'customer'));
assert($GLOBALS['options']['default_role'][0] === 'customer' && $update->verify($o('default_role'), array('value' => 'customer')) === true);
$update->apply($o('blogname'), array('value' => 'Nowa nazwa'));
assert($GLOBALS['options']['blogname'][0] === 'Nowa nazwa');

// 8. option.update bez value nie rusza wartości; sama zmiana autoload działa; pusta zmiana to błąd.
$update->snapshotWithChange($o('duza_opcja'), array('autoload' => false));
$update->apply($o('duza_opcja'), array('autoload' => false));
assert($GLOBALS['options']['duza_opcja'] === array(array('a' => 1), 'off'), 'wartość bez zmian, autoload wyłączony');
assert($update->verify($o('duza_opcja'), array('autoload' => false)) === true);
assert($update->verify($o('duza_opcja'), array('autoload' => true)) === false);
$update->apply($o('duza_opcja'), array('value' => array('a' => 1), 'autoload' => true));
assert($GLOBALS['options']['duza_opcja'] === array(array('a' => 1), 'on'), 'ta sama wartość z autoload: autoload zmieniony');
assert($update->verify($o('duza_opcja'), array('value' => array('a' => 1), 'autoload' => true)) === true);
fails(fn() => $update->snapshotWithChange($o('duza_opcja'), array()), 'asm_empty_change');
fails(fn() => $update->apply($o('duza_opcja'), array()), 'asm_empty_change');
fails(fn() => $update->apply($o('duza_opcja'), array('autoload' => 'no')), 'asm_invalid_autoload');
fails(fn() => $update->apply($o('duza_opcja'), array('val' => 'x')), 'asm_unsupported_field');
fails(fn() => $secret->apply($o('smtp_pass'), array()), 'asm_missing_field');
fails(fn() => $update->apply($o('nie_ma'), array('autoload' => false)), 'asm_resource_not_found');
fails(fn() => $delete->apply($o('blogname'), array('force' => true)), 'asm_unsupported_field');
assert($GLOBALS['options']['duza_opcja'][0] === array('a' => 1) && ! isset($GLOBALS['options']['nie_ma']));
// Jawna pusta wartość nadal jest dozwolona.
$update->apply($o('blogname'), array('value' => ''));
assert($GLOBALS['options']['blogname'][0] === '' && $update->verify($o('blogname'), array('value' => '')) === true);
// 9. Wartość z odczytu nadal nie wraca do opcji.
fails(fn() => $update->apply($o('wp_mail_smtp'), array('value' => array('smtp' => array('pass' => '[REDACTED]')))), 'asm_option_redacted_value');

echo "OK\n";
}
