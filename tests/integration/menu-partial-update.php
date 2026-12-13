<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file menu-partial-update.php
// Sprawdza P-03, P-14, S-04 na prawdziwym WordPressie: częściowa zmiana pozycji menu, status nowej pozycji, cofnięcie.
// Tworzy stronę, menu i pozycje menu: nie uruchamiać na produkcji. Kod wyjścia 1 przy porażce.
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
// Stan pozycji czytany tak, jak widzi go motyw i ekran Menu.
$item = static function (int $id): object {
    clean_post_cache($id);
    return wp_setup_nav_menu_item(get_post($id));
};

$menuId = (int) wp_create_nav_menu('Menu testowe ' . bin2hex(random_bytes(3)));
$otherMenuId = (int) wp_create_nav_menu('Menu drugie ' . bin2hex(random_bytes(3)));
$pageId = (int) wp_insert_post(array('post_type' => 'page', 'post_title' => 'Kontakt testowy', 'post_status' => 'publish'));
$parentId = (int) wp_update_nav_menu_item($menuId, 0, array('menu-item-title' => 'Firma', 'menu-item-url' => 'https://example.test/firma', 'menu-item-status' => 'publish'));
$childId = (int) wp_update_nav_menu_item($menuId, 0, array(
    'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $pageId,
    'menu-item-parent-id' => $parentId, 'menu-item-position' => 2, 'menu-item-status' => 'publish',
    'menu-item-target' => '_blank', 'menu-item-classes' => 'wyrozniona druga', 'menu-item-attr-title' => 'Dymek',
));
$target = array('type' => 'menus', 'id' => $childId);
$update = new ASM\Resources\MenuResource('update');

// 1. Zmiana samego tytułu nazwą z odczytu: reszta pozycji bez zmian, wynik verified.
$snapshot = $update->snapshotWithChange($target, array('title' => 'Napisz do nas'));
$update->apply($target, array('title' => 'Napisz do nas'));
$after = $item($childId);
$check($after->title === 'Napisz do nas', 'menu.update: tytuł zmieniony');
$check($after->type === 'post_type' && $after->object === 'page' && (int) $after->object_id === $pageId, 'menu.update: typ i obiekt (strona) zostają');
$check($after->url === get_permalink($pageId), 'menu.update: adres nadal prowadzi do strony');
$check((int) $after->menu_item_parent === $parentId && (int) $after->menu_order === 2, 'menu.update: rodzic i kolejność zostają');
$check($after->target === '_blank' && $after->classes === array('wyrozniona', 'druga') && $after->attr_title === 'Dymek' && $after->post_status === 'publish', 'menu.update: cel, klasy, dymek i status zostają');
$check(is_object_in_term($childId, 'nav_menu', $menuId) === true, 'menu.update: pozycja nadal w swoim menu');
$check($update->verify($target, array('title' => 'Napisz do nas')) === true, 'menu.update: weryfikacja true');
$check((new ASM\Resources\MenuResource('update'))->verify($target, array('title' => 'Inny tytuł')) === false, 'menu.update: weryfikacja false przy innym tytule');

// 2. Cofnięcie zmiany przywraca pozycję co do pola.
$update->rollback($target, $snapshot);
clean_post_cache($childId);
$restored = $update->snapshot($target);
$check($restored['post']['post_title'] === $snapshot['post']['post_title'] && $restored['post']['menu_order'] === $snapshot['post']['menu_order'] && $restored['post']['post_status'] === $snapshot['post']['post_status'], 'cofnięcie: tytuł, kolejność i status jak przed zmianą');
$check($restored['meta'] == $snapshot['meta'] && $restored['terms'] == $snapshot['terms'], 'cofnięcie: meta _menu_item_* i przypisanie do menu jak przed zmianą');
$check($item($childId)->title === 'Kontakt testowy', 'cofnięcie: pozycja znów bierze tytuł ze strony');

// 3. Zmiana adresu i rodzica nazwami menu-item-* na własnym odnośniku; tytuł zostaje.
$parentTarget = array('type' => 'menus', 'id' => $parentId);
$change = array('menu-item-url' => 'https://example.test/o-firmie', 'menu-item-target' => '_blank');
$update->snapshotWithChange($parentTarget, $change);
$update->apply($parentTarget, $change);
$after = $item($parentId);
$check($after->title === 'Firma' && $after->url === 'https://example.test/o-firmie' && $after->target === '_blank' && $after->type === 'custom', 'menu.update: adres zmieniony, tytuł i typ zostają');
$check($update->verify($parentTarget, $change) === true, 'menu.update adresu: weryfikacja true');

// 4. Przeniesienie pozycji do innego menu samym menu_id i powrót przez cofnięcie.
$moveSnapshot = $update->snapshotWithChange($target, array('menu_id' => $otherMenuId));
$update->apply($target, array('menu_id' => $otherMenuId));
$check(is_object_in_term($childId, 'nav_menu', $otherMenuId) === true && is_object_in_term($childId, 'nav_menu', $menuId) === false && $update->verify($target, array('menu_id' => $otherMenuId)) === true, 'menu.update: przeniesienie do innego menu');
$update->rollback($target, $moveSnapshot);
$check(is_object_in_term($childId, 'nav_menu', $menuId) === true && is_object_in_term($childId, 'nav_menu', $otherMenuId) === false, 'cofnięcie: pozycja wraca do swojego menu');

// 5. Błędy przed zapisem.
$check($fails(static fn() => $update->snapshotWithChange($target, array('label' => 'X')), 'asm_unsupported_field'), 'menu.update: nieznane pole odrzucone');
$check($fails(static fn() => $update->snapshotWithChange($target, array()), 'asm_empty_change'), 'menu.update: pusta zmiana odrzucona');
$check($fails(static fn() => $update->snapshotWithChange(array('type' => 'menus', 'id' => $pageId), array('title' => 'X')), 'asm_resource_not_found'), 'menu.update: wpis, który nie jest pozycją menu, odrzucony');

// 6. menu.create bez statusu: pozycja opublikowana, w menu, na końcu; cofnięcie ją usuwa.
$create = new ASM\Resources\MenuResource('create');
$createTarget = array('type' => 'menus');
$createChange = array('menu_id' => $menuId, 'title' => 'Blog', 'url' => 'https://example.test/blog', 'parent' => $parentId);
$createSnapshot = $create->snapshotWithChange($createTarget, $createChange);
$result = $create->apply($createTarget, $createChange);
$newId = (int) $result['target']['id'];
$newTarget = array('type' => 'menus', 'id' => $newId);
$new = $item($newId);
$check($new->post_status === 'publish', 'menu.create bez statusu: publish');
$check(is_object_in_term($newId, 'nav_menu', $menuId) === true && get_post_meta($newId, '_menu_item_orphaned', true) === '', 'menu.create: pozycja przypisana do menu');
$check($new->title === 'Blog' && $new->url === 'https://example.test/blog' && (int) $new->menu_item_parent === $parentId && (int) $new->menu_order > 2, 'menu.create: tytuł, adres, rodzic, kolejność na końcu');
$check($create->verify($newTarget, $createChange) === true, 'menu.create: weryfikacja true');
$check(in_array($newId, wp_list_pluck((array) wp_get_nav_menu_items($menuId), 'ID'), true), 'menu.create: pozycja widoczna w menu');
$create->rollback($newTarget, $createSnapshot);
$check(get_post($newId) === null, 'cofnięcie menu.create usuwa pozycję');
$check($fails(static fn() => $create->snapshotWithChange($createTarget, array('title' => 'Bez menu')), 'asm_menu_not_found'), 'menu.create bez menu_id odrzucone');
$check($fails(static fn() => $create->snapshotWithChange($createTarget, array('title' => 'Złe menu', 'menu_id' => 999999)), 'asm_menu_not_found'), 'menu.create z nieistniejącym menu odrzucone');
$pageChange = array('menu_id' => $menuId, 'type' => 'post_type', 'object' => 'page', 'object_id' => $pageId);
$pageItemId = (int) $create->apply($createTarget, $pageChange)['target']['id'];
$check($item($pageItemId)->title === 'Kontakt testowy' && $create->verify(array('type' => 'menus', 'id' => $pageItemId), $pageChange) === true, 'menu.create pozycji typu strona: tytuł ze strony, weryfikacja true');

// 7. menu.delete: udane usunięcie daje weryfikację true, cofnięcie odtwarza pozycję.
$delete = new ASM\Resources\MenuResource('delete');
$deleteSnapshot = $delete->snapshotWithChange($target, array());
$delete->apply($target, array());
$check(get_post($childId) === null && $delete->verify($target, array()) === true, 'menu.delete: pozycja usunięta i weryfikacja true');
$delete->rollback($target, $deleteSnapshot);
$back = $item($childId);
$check($back->type === 'post_type' && (int) $back->object_id === $pageId && (int) $back->menu_item_parent === $parentId && is_object_in_term($childId, 'nav_menu', $menuId) === true, 'cofnięcie menu.delete odtwarza pozycję w menu');
$check($fails(static fn() => $delete->apply(array('type' => 'menus', 'id' => $pageId), array()), 'asm_resource_not_found') && get_post($pageId) !== null, 'menu.delete nie kasuje wpisu, który nie jest pozycją menu');

wp_delete_nav_menu($menuId);
wp_delete_nav_menu($otherMenuId);
wp_delete_post($pageId, true);

echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: {$failures}\n";
exit($failures === 0 ? 0 : 1);
