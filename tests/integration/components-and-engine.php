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

// 6. 2.10.2: po zmianie wpisu i cofnięciu tej zmiany da się cofnąć także jego utworzenie (rewizje nie są konfliktem),
// a prawdziwa późniejsza zmiana nadal blokuje cofnięcie.
foreach (array('create', 'update') as $mode) {
    $registry->register('content.' . $mode, new ASM\Resources\ContentResource($mode));
}
$created = $run('content.create', array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Łańcuch cofnięć', 'post_content' => 'wersja pierwsza'));
$chainId = (int) ($created->target()['id'] ?? 0);
$chainTarget = array('type' => 'posts', 'id' => $chainId);
// Zagnieżdżony zapis innego wpisu w czasie operacji (jak robią to inne wtyczki): jego rewizja nie dostaje znacznika.
$bystander = (int) wp_insert_post(array('post_status' => 'draft', 'post_title' => 'Postronny', 'post_content' => 'a'));
$nested = static function ($savedId) use ($chainId, $bystander, &$nested): void {
    if ((int) $savedId === $chainId) {
        remove_action('save_post', $nested, 5);
        wp_update_post(array('ID' => $bystander, 'post_content' => 'zmiana zagnieżdżona'));
    }
};
add_action('save_post', $nested, 5);
$updated = $run('content.update', $chainTarget, array('post_content' => 'wersja druga', 'post_title' => 'Łańcuch po zmianie'));
$bystanderMarks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE p.post_parent = %d AND m.meta_key = '_asm_revision'", $bystander));
$check(count(wp_get_post_revisions($bystander)) > 0 && $bystanderMarks === 0, 'łańcuch: rewizja innego wpisu zapisana w czasie operacji nie ma znacznika');
wp_delete_post($bystander, true);
$check($created->status() === 'verified' && $updated->status() === 'verified' && get_post($chainId)->post_content === 'wersja druga', 'łańcuch: utworzenie i zmiana verified');
$engine->rollback($updated->id());
clean_post_cache($chainId);
$check(get_post($chainId)->post_content === 'wersja pierwsza' && count(wp_get_post_revisions($chainId)) > 0, 'łańcuch: cofnięcie zmiany przywraca treść, rewizje zostają');
$marked = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE p.post_parent = %d AND p.post_type = 'revision' AND m.meta_key = '_asm_revision'", $chainId));
$check($marked === count(wp_get_post_revisions($chainId)) && get_post_meta($chainId, '_asm_revision', true) === '', 'łańcuch: rewizje operacji mają znacznik, wpis nadrzędny go nie dostaje');
$autosave = (int) wp_insert_post(array('post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $chainId, 'post_name' => $chainId . '-autosave-v1', 'post_content' => 'niezapisana praca'));
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($chainId) !== null, 'łańcuch: autozapis redaktora blokuje cofnięcie utworzenia');
wp_delete_post($autosave, true);
$rolled = null;
try {
    $rolled = $engine->rollback($created->id());
} catch (ASM\Operations\OperationFailure $error) {
    echo 'cofnięcie utworzenia: ' . $error->operationCode() . "\n";
}
clean_post_cache($chainId);
$check($rolled !== null && $rolled->status() === 'rolled_back' && get_post($chainId) === null, 'łańcuch: cofnięcie utworzenia po cofniętej zmianie usuwa wpis');

// Drugi administrator zmienia wpis w edytorze i wraca do tej samej treści: jego rewizje nie mają znacznika,
// więc cofnięcie utworzenia (trwałe usunięcie wpisu razem z rewizjami) jest odmawiane.
$created = $run('content.create', array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Wpis z pracą redaktora', 'post_content' => 'wersja pierwsza'));
$editedId = (int) ($created->target()['id'] ?? 0);
$original = get_post($editedId);
wp_update_post(array('ID' => $editedId, 'post_content' => 'zmiana redaktora'));
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($editedId) !== null, 'redaktor: zmieniona treść blokuje cofnięcie utworzenia');
wp_update_post(array('ID' => $editedId, 'post_content' => 'wersja pierwsza'));
$wpdb->update($wpdb->posts, array('post_modified' => $original->post_modified, 'post_modified_gmt' => $original->post_modified_gmt), array('ID' => $editedId));
clean_post_cache($editedId);
$check(get_post($editedId)->post_content === 'wersja pierwsza' && count(wp_get_post_revisions($editedId)) > 0, 'redaktor: treść jak po utworzeniu, w historii są jego rewizje');
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($editedId) !== null && count(wp_get_post_revisions($editedId)) > 0, 'redaktor: rewizje bez znacznika blokują cofnięcie utworzenia');
wp_delete_post($editedId, true);

// Dwóch operatorów połączenia AI: B zmienia wpis A i cofa zmianę. Rewizje B mają znacznik jego operacji,
// więc A nie może cofnąć utworzenia (usunęłoby to historię B).
$operatorA = get_current_user_id();
$operatorB = (int) wp_insert_user(array('user_login' => 'asm-operator-b', 'user_pass' => wp_generate_password(), 'user_email' => 'operator-b@example.com', 'role' => 'administrator'));
$created = $run('content.create', array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Wpis dwóch operatorów', 'post_content' => 'wersja pierwsza'));
$sharedId = (int) ($created->target()['id'] ?? 0);
wp_set_current_user($operatorB);
$foreign = $run('content.update', array('type' => 'posts', 'id' => $sharedId), array('post_content' => 'wersja operatora B'));
$engine->rollback($foreign->id());
wp_set_current_user($operatorA);
clean_post_cache($sharedId);
$check($foreign->actorId() === $operatorB && get_post($sharedId)->post_content === 'wersja pierwsza' && count(wp_get_post_revisions($sharedId)) > 0, 'dwóch operatorów: zmiana B cofnięta, jego rewizje zostały');
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($sharedId) !== null && count(wp_get_post_revisions($sharedId)) > 0, 'dwóch operatorów: rewizje B blokują cofnięcie utworzenia przez A');
// Podrobiony znacznik (nieistniejąca operacja) niczego nie odblokowuje.
foreach (wp_get_post_revisions($sharedId) as $revision) {
    update_metadata('post', (int) $revision->ID, '_asm_revision', 'nie-ma-takiej-operacji');
}
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($sharedId) !== null, 'dwóch operatorów: znacznik bez operacji nie odblokowuje cofnięcia');
wp_delete_post($sharedId, true);

// Stary REST: podgląd przygotowuje A, wykonuje i cofa B. Rewizje zapisuje B, więc nie dostają znacznika operacji A
// i blokują cofnięcie utworzenia przez A.
$created = $run('content.create', array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Podgląd A, wykonanie B', 'post_content' => 'wersja pierwsza'));
$mixedId = (int) ($created->target()['id'] ?? 0);
$preview = $engine->preview(array('action' => 'content.update', 'target' => array('type' => 'posts', 'id' => $mixedId), 'change' => array('post_content' => 'wykonane przez B')), $operatorA, true);
wp_set_current_user($operatorB);
$executed = $engine->execute($preview->id(), 'test-' . bin2hex(random_bytes(8)));
$engine->rollback($preview->id());
wp_set_current_user($operatorA);
clean_post_cache($mixedId);
$mixedMarks = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->postmeta m JOIN $wpdb->posts p ON p.ID = m.post_id WHERE p.post_parent = %d AND m.meta_key = '_asm_revision'", $mixedId));
$check($executed->status() === 'verified' && get_post($mixedId)->post_content === 'wersja pierwsza' && count(wp_get_post_revisions($mixedId)) > 0 && $mixedMarks === 0, 'podgląd A, wykonanie B: rewizje B bez znacznika');
// Nawet z dopisanym znacznikiem cofniętej operacji A rewizja autora B zostaje w pomiarze.
foreach (wp_get_post_revisions($mixedId) as $revision) {
    update_metadata('post', (int) $revision->ID, '_asm_revision', $preview->id());
}
$check($fails(static fn() => $engine->rollback($created->id()), 'asm_conflict') && get_post($mixedId) !== null, 'podgląd A, wykonanie B: rewizje autora B blokują cofnięcie utworzenia mimo znacznika');
wp_delete_post($mixedId, true);

// Stary REST, odwrotnie: podgląd utworzenia przygotowuje A, wykonuje B. A zmienia wpis i cofa zmianę (rewizje A
// mają znacznik). Cofnięcie utworzenia przez B skasowałoby historię A, więc jest odmawiane; A też nie może
// (skrót po utworzeniu zmierzył B), co jest odmową ostrożną.
$preview = $engine->preview(array('action' => 'content.create', 'target' => array('type' => 'posts'), 'change' => array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Utworzenie A, wykonanie B', 'post_content' => 'wersja pierwsza')), $operatorA, true);
wp_set_current_user($operatorB);
$createdByB = $engine->execute($preview->id(), 'test-' . bin2hex(random_bytes(8)));
$crossId = (int) ($createdByB->target()['id'] ?? 0);
wp_set_current_user($operatorA);
$ownChange = $run('content.update', array('type' => 'posts', 'id' => $crossId), array('post_content' => 'zmiana A'));
$engine->rollback($ownChange->id());
clean_post_cache($crossId);
wp_set_current_user($operatorB);
$refusedB = $fails(static fn() => $engine->rollback($preview->id()), 'asm_conflict');
wp_set_current_user($operatorA);
$check($createdByB->status() === 'verified' && $refusedB && get_post($crossId) !== null && count(wp_get_post_revisions($crossId)) > 0, 'utworzenie A wykonane przez B: B nie cofnie utworzenia, rewizje A zostają');
wp_delete_post($crossId, true);

// Błąd SQL przy odczycie powiązań przerywa pomiar: brak listy rewizji to nie „brak rewizji”.
$created = $run('content.create', array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Błąd odczytu', 'post_content' => 'wersja pierwsza'));
$brokenId = (int) ($created->target()['id'] ?? 0);
wp_update_post(array('ID' => $brokenId, 'post_content' => 'zmiana redaktora'));
wp_update_post(array('ID' => $brokenId, 'post_content' => 'wersja pierwsza'));
$wpdb->update($wpdb->posts, array('post_modified' => get_post($brokenId)->post_date, 'post_modified_gmt' => '0000-00-00 00:00:00'), array('ID' => $brokenId));
clean_post_cache($brokenId);
$breakChildren = static function ($query) { return strpos($query, 'WHERE post_parent=') !== false ? 'SELECT * FROM asm_nie_ma_takiej_tabeli' : $query; };
add_filter('query', $breakChildren);
$suppressed = $wpdb->suppress_errors(true);
$refused = $fails(static fn() => $engine->rollback($created->id()), 'asm_storage_failed');
$wpdb->suppress_errors($suppressed);
remove_filter('query', $breakChildren);
$check($refused && get_post($brokenId) !== null && count(wp_get_post_revisions($brokenId)) > 0, 'błąd SQL przy odczycie wpisów podrzędnych: cofnięcie odmówione, wpis i rewizje zostają');
wp_delete_post($brokenId, true);
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user($operatorB);

// Długi slug: WordPress skraca podstawę, żeby sufiks zmieścił się w 200 znakach.
$long = str_repeat('a', 200);
$longHolder = (int) wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Długi', 'post_name' => $long));
$longOther = (int) wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Długi drugi'));
$longRun = $run('content.update', array('type' => 'posts', 'id' => $longOther), array('post_name' => $long));
$check($longRun->status() === 'verified' && get_post($longOther)->post_name === str_repeat('a', 198) . '-2', 'długi slug: skrócony z sufiksem to verified');
wp_delete_post($longHolder, true);
clean_post_cache($longOther);
$check((new ASM\Resources\ContentResource('update'))->verify(array('type' => 'posts', 'id' => $longOther), array('post_name' => $long)) === null, 'długi slug: po zwolnieniu adresu stan nieustalony');
wp_delete_post($longOther, true);

// 7. 2.10.2: slug z sufiksem po zwolnieniu zajętego adresu to stan nieustalony, nie failed.
$holder = (int) wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Oferta', 'post_name' => 'oferta-asm-test'));
$other = (int) wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Druga oferta'));
$slugChange = array('post_name' => 'oferta-asm-test');
$slugged = $run('content.update', array('type' => 'posts', 'id' => $other), $slugChange);
$contentUpdate = new ASM\Resources\ContentResource('update');
$check($slugged->status() === 'verified' && get_post($other)->post_name === 'oferta-asm-test-2', 'slug: zajęty adres dostaje sufiks i verified');
wp_delete_post($holder, true);
clean_post_cache($other);
$check($contentUpdate->verify(array('type' => 'posts', 'id' => $other), $slugChange) === null, 'slug: po zwolnieniu adresu ponowna weryfikacja zwraca stan nieustalony');
$check($contentUpdate->verify(array('type' => 'posts', 'id' => $other), array('post_name' => 'zupelnie-inny-adres')) === false, 'slug: inny adres to nadal failed');
wp_delete_post($other, true);

echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: {$failures}\n";
exit($failures === 0 ? 0 : 1);
