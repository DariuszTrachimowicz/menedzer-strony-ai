<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file judge-round-1.php
// Sprawdza poprawki po rundzie 1 sędziego (R-01, R-03, R-05, R-06, R-07, R-08) na prawdziwym WordPressie.
// Tworzy menu i pozycje menu: nie uruchamiać na produkcji. Kod wyjścia 1 przy porażce.
if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "Tylko lokalny WordPress testowy.\n");
    exit(1);
}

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
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$storage = new ASM\Storage\PrivateStorage(sys_get_temp_dir() . '/asm-test-storage-' . bin2hex(random_bytes(4)), ABSPATH);

// R-01: nazwa opcji ze spacją nie dochodzi do update_option ani delete_option.
$name = get_option('blogname');
$option = new ASM\Resources\OptionResource('update');
$check($fails(fn() => $option->snapshotWithChange(array('id' => ' blogname'), array('value' => 'x')), 'asm_invalid_option'), 'R-01: nazwa opcji ze spacją odrzucona w podglądzie');
$check($fails(fn() => $option->apply(array('id' => ' blogname'), array('value' => 'x')), 'asm_invalid_option') && get_option('blogname') === $name, 'R-01: odrzucona przy zapisie, opcja bez zmian');

// R-05, R-06: własna wtyczka i błędny identyfikator.
$own = plugin_basename(ASM_PLUGIN_FILE);
foreach (array('delete', 'deactivate') as $action) {
    $check($fails(fn() => (new ASM\Resources\ComponentResource('plugin', $action, $storage))->snapshot(array('id' => $own)), 'asm_component_protected'), 'R-05: plugin.' . $action . ' własnej wtyczki odrzucone');
}
$update = (new ASM\Resources\ComponentResource('plugin', 'update', $storage))->snapshot(array('id' => $own));
$check(! empty($update['exists']) && ($update['state']['id'] ?? '') === $own, 'R-05: plugin.update własnej wtyczki nadal ma podgląd');
$check($fails(fn() => (new ASM\Resources\ComponentResource('plugin', 'delete', $storage))->snapshot(array('id' => 'akismet/nie-ten-plik.php')), 'asm_resource_not_found') && is_dir(WP_PLUGIN_DIR . '/akismet'), 'R-06: błędny plik główny odrzucony, katalog wtyczki zostaje');
$check(! empty((new ASM\Resources\ComponentResource('plugin', 'delete', $storage))->snapshot(array('id' => 'hello.php'))['single_file']), 'R-06: wtyczka jednoplikowa ma podgląd');

// T-01: druga (starsza) kopia Menedżera w innym katalogu też jest chroniona przed usunięciem.
$copyName = 'asm-test-kopia-' . bin2hex(random_bytes(4));
$copy = WP_PLUGIN_DIR . '/' . $copyName;
if (is_writable(WP_PLUGIN_DIR) && mkdir($copy)) {
    file_put_contents($copy . '/stara.php', "<?php\n/*\nPlugin Name: Stara kopia ASM\nVersion: 2.9.6\n*/\nif (false) { define('ASM_VERSION', '2.9.6'); }\n");
    file_put_contents($copy . '/uninstall.php', "<?php\n// update_option('asm_mcp_install_id', 'x');\n");
    wp_cache_delete('plugins', 'plugins');
    $check($fails(fn() => (new ASM\Resources\ComponentResource('plugin', 'delete', $storage))->snapshot(array('id' => $copyName . '/stara.php')), 'asm_component_protected') && is_dir($copy), 'T-01: usunięcie starszej kopii Menedżera odrzucone');
    unlink($copy . '/stara.php');
    unlink($copy . '/uninstall.php');
    rmdir($copy);
    wp_cache_delete('plugins', 'plugins');
}

// T-03: file.create nie zastępuje zerwanego dowiązania symbolicznego.
$uploads = wp_upload_dir()['basedir'];
wp_mkdir_p($uploads);
$dangling = $uploads . '/asm-test-dowiazanie.txt';
if (@symlink($uploads . '/asm-nie-ma-takiego-pliku', $dangling)) {
    $files = new ASM\Resources\FileResource('create', new ASM\Filesystem\PathPolicy(array(ABSPATH)), $storage);
    $refused = false;
    try {
        $files->applyWithSnapshot(array('path' => 'wp-content/uploads/asm-test-dowiazanie.txt'), array('content' => 'x'), array('exists' => false));
    } catch (ASM\Operations\OperationFailure $error) {
        $refused = true;
    }
    $check($refused && is_link($dangling), 'T-03: zerwane dowiązanie zostaje, file.create odmawia');
    unlink($dangling);
}

// W-01: rewizja nie jest celem zmian, przypisy wpisu nadrzędnego zostają.
$parentPost = (int) wp_insert_post(array('post_title' => 'Wpis z przypisami', 'post_content' => 'wersja 1', 'post_status' => 'publish'));
wp_update_post(array('ID' => $parentPost, 'post_content' => 'wersja 2'));
update_post_meta($parentPost, 'footnotes', 'aktualne przypisy');
$revisions = wp_get_post_revisions($parentPost);
$revisionId = $revisions ? (int) array_key_first($revisions) : 0;
foreach (array('update' => array('meta' => array('footnotes' => 'aktualne przypisy')), 'meta' => array('meta_key' => 'footnotes', 'value' => 'x'), 'replace' => array('field' => 'post_content', 'old' => 'wersja', 'new' => 'x')) as $contentMode => $contentChange) {
    $content = new ASM\Resources\ContentResource($contentMode);
    $revisionTarget = array('type' => 'posts', 'id' => $revisionId);
    $check($revisionId > 0 && $fails(fn() => $content->snapshotWithChange($revisionTarget, $contentChange), 'asm_unsupported_target') && $fails(fn() => $content->apply($revisionTarget, $contentChange), 'asm_unsupported_target'), 'W-01: content.' . $contentMode . ' na rewizji odrzucone');
}
$check(get_post_meta($parentPost, 'footnotes', true) === 'aktualne przypisy', 'W-01: przypisy wpisu nadrzędnego bez zmian');
// X-01: rewizji nie przenosi się do kosza ani nie usuwa: meta kosza trafiłoby do wpisu nadrzędnego.
foreach (array(array(), array('force' => true)) as $deleteChange) {
    $deleteContent = new ASM\Resources\ContentResource('delete');
    $check($fails(fn() => $deleteContent->snapshotWithChange(array('type' => 'posts', 'id' => $revisionId), $deleteChange), 'asm_unsupported_target') && $fails(fn() => $deleteContent->apply(array('type' => 'posts', 'id' => $revisionId), $deleteChange), 'asm_unsupported_target'), 'X-01: content.delete rewizji odrzucone' . ($deleteChange ? ' (force)' : ''));
}
$check(get_post($revisionId) !== null && ! metadata_exists('post', $parentPost, '_wp_trash_meta_time'), 'X-01: rewizja zostaje, wpis nadrzędny bez meta kosza');
// X-02: content.create nie tworzy załącznika wskazującego istniejący plik.
$existingName = 'asm-test-' . bin2hex(random_bytes(4)) . '.txt';
$existingFile = wp_upload_dir()['basedir'] . '/' . $existingName;
wp_mkdir_p(dirname($existingFile));
file_put_contents($existingFile, 'plik biblioteki');
$attachmentChange = array('post_type' => 'attachment', 'post_title' => 'Podstawiony', 'post_status' => 'draft', 'meta' => array('_wp_attached_file' => $existingName));
$createContent = new ASM\Resources\ContentResource('create');
$check($fails(fn() => $createContent->snapshotWithChange(array('type' => 'posts'), $attachmentChange), 'asm_unsupported_target') && $fails(fn() => $createContent->apply(array('type' => 'posts'), $attachmentChange), 'asm_unsupported_target') && is_file($existingFile), 'X-02: content.create typu attachment odrzucone, plik zostaje');
$check($fails(fn() => (new ASM\Resources\ContentResource('update'))->apply(array('type' => 'posts', 'id' => $parentPost), array('post_type' => 'attachment')), 'asm_unsupported_target') && get_post_type($parentPost) === 'post', 'X-02: zmiana typu wpisu na attachment odrzucona');
// Y-01: nazwa typu, którą WordPress znormalizowałby do attachment, też jest odrzucana, przed zapisem.
$postsBefore = (int) wp_count_posts('attachment')->inherit;
foreach (array('Attachment', 'ATTACHMENT', 'attach ment', ' revision') as $oddType) {
    $check($fails(fn() => (new ASM\Resources\ContentResource('create'))->apply(array('type' => 'posts'), array('post_type' => $oddType, 'post_title' => 'Podstawiony', 'meta' => array('_wp_attached_file' => $existingName, 'footnotes' => array('x')))), 'asm_invalid_field'), 'Y-01: post_type „' . $oddType . '” odrzucony');
}
$check(is_file($existingFile) && (int) wp_count_posts('attachment')->inherit === $postsBefore, 'Y-01: plik zostaje, żaden załącznik nie powstał');
unlink($existingFile);
wp_delete_post($parentPost, true);

// Z-01: klon z tym samym identyfikatorem instalacji, ale innym adresem, nie jest właścicielem kopii produkcji.
$sharedRoot = sys_get_temp_dir() . '/asm-test-wspolny-' . bin2hex(random_bytes(4));
$installId = (string) get_option('asm_mcp_install_id');
$production = new ASM\Storage\PrivateStorage($sharedRoot, ABSPATH);
$production->store('op-produkcji', 'files/kopia.txt', 'kopia produkcji');
$asStaging = static fn() => 'https://staging.example.test/';
add_filter('home_url', $asStaging);
$clone = new ASM\Storage\PrivateStorage($sharedRoot, ABSPATH, ASM\Storage\PrivateStorage::identity($installId));
$check($installId !== '' && $production->owned('op-produkcji') && ! $clone->owned('op-produkcji') && ! isset($clone->directories()['op-produkcji']), 'Z-01: klon z innym adresem nie widzi kopii produkcji jako swojej');
remove_filter('home_url', $asStaging);
foreach (array('', '0') as $emptyType) {
    $check($fails(fn() => (new ASM\Resources\ContentResource('update'))->apply(array('type' => 'posts', 'id' => 1), array('post_type' => $emptyType)), 'asm_invalid_field'), 'Z-02: pusty post_type odrzucony');
}
$production->remove('op-produkcji');
$production->removeIfEmpty();

// R-07: pierwsza pozycja z kolejnością 0 nie przeskakuje na koniec po zmianie samego tytułu.
$menuId = (int) wp_create_nav_menu('Menu sędziego ' . bin2hex(random_bytes(3)));
$first = (int) wp_update_nav_menu_item($menuId, 0, array('menu-item-title' => 'Pierwsza', 'menu-item-url' => 'https://example.test/1', 'menu-item-status' => 'publish'));
$second = (int) wp_update_nav_menu_item($menuId, 0, array('menu-item-title' => 'Druga', 'menu-item-url' => 'https://example.test/2', 'menu-item-status' => 'publish'));
global $wpdb;
$wpdb->update($wpdb->posts, array('menu_order' => 0), array('ID' => $first));
clean_post_cache($first);
$menu = new ASM\Resources\MenuResource('update');
$target = array('type' => 'menus', 'id' => $first);
$menu->apply($target, array('title' => 'Pierwsza po zmianie'));
clean_post_cache($first);
$order = array_map(static fn($item) => (int) $item->ID, wp_get_nav_menu_items($menuId));
$check((int) get_post($first)->menu_order === 0 && $order === array($first, $second) && get_post($first)->post_title === 'Pierwsza po zmianie', 'R-07: pozycja z kolejnością 0 zostaje pierwsza');
$check($menu->verify($target, array('title' => 'Pierwsza po zmianie')) === true, 'R-07: weryfikacja true');

// R-08: adres pozycji prowadzącej do strony.
$pageId = (int) wp_insert_post(array('post_type' => 'page', 'post_title' => 'Strona sędziego', 'post_status' => 'publish'));
$pageItem = (int) wp_update_nav_menu_item($menuId, 0, array('menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $pageId, 'menu-item-status' => 'publish'));
$check($fails(fn() => $menu->snapshotWithChange(array('type' => 'menus', 'id' => $pageItem), array('url' => 'https://example.test/inny')), 'asm_invalid_field'), 'R-08: url pozycji typu strona odrzucony w podglądzie');
$menu->apply(array('type' => 'menus', 'id' => $pageItem), array('url' => 'https://example.test/inny', 'type' => 'custom', 'title' => 'Odnośnik'));
$check(get_post_meta($pageItem, '_menu_item_url', true) === 'https://example.test/inny', 'R-08: url razem z type custom zapisany');

// R-03: stary REST przyjmuje puste change (akcje usuwania).
$validate = ASM\Rest\Schema::operationPreviewArgs()['change']['validate_callback'];
$check($validate(array()) === true && $validate('x') === false, 'R-03: puste change przechodzi walidację REST');

wp_delete_nav_menu($menuId);
wp_delete_post($pageId, true);
echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: $failures\n";
exit($failures === 0 ? 0 : 1);
