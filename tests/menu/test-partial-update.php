<?php
// Uruchom: php -d zend.assertions=1 tests/menu/test-partial-update.php
// Regresja P-03, P-14, S-04: menu.update z częścią pól zerował resztę pozycji, menu.create tworzył szkic bez menu.
declare(strict_types=1);
namespace {
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
define('ASM_PLUGIN_DIR', dirname(__DIR__, 2) . '/');

$GLOBALS['posts'] = array();
$GLOBALS['meta'] = array();
$GLOBALS['terms'] = array();
$GLOBALS['menus'] = array(3 => (object) array('term_id' => 3, 'name' => 'Główne'), 4 => (object) array('term_id' => 4, 'name' => 'Stopka'));
$GLOBALS['writes'] = 0;

function wp_slash($v) { return $v; }
function is_wp_error($v): bool { return false; }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $v)); }
function sanitize_html_class($v) { return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $v); }
function sanitize_url($v) { return (string) $v; }
function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function get_post_meta(int $id, string $k = '', bool $single = false) {
    if ($k === '') { return $GLOBALS['meta'][$id] ?? array(); }
    return $GLOBALS['meta'][$id][$k] ?? '';
}
function update_post_meta(int $id, string $k, $v) { $GLOBALS['meta'][$id][$k] = $v; return true; }
function wp_get_object_terms($id, $tax, $a = array()) { return $GLOBALS['terms'][(int) $id] ?? array(); }
function get_term($id, $tax = '') { return $tax === 'nav_menu' ? ($GLOBALS['menus'][(int) $id] ?? null) : null; }
function wp_delete_post($id, $force = false) {
    $p = $GLOBALS['posts'][(int) $id] ?? null;
    unset($GLOBALS['posts'][(int) $id], $GLOBALS['meta'][(int) $id], $GLOBALS['terms'][(int) $id]);
    return $p;
}
// Skrót rdzenia 7.0.1 (nav-menu.php): pominięte pola dostają wartości domyślne i są zapisywane bezwarunkowo.
function wp_update_nav_menu_item($menuId = 0, $dbId = 0, $data = array()) {
    $GLOBALS['writes']++;
    $a = array_merge(array(
        'menu-item-object-id' => 0, 'menu-item-object' => '', 'menu-item-parent-id' => 0, 'menu-item-position' => 0,
        'menu-item-type' => 'custom', 'menu-item-title' => '', 'menu-item-url' => '', 'menu-item-description' => '',
        'menu-item-attr-title' => '', 'menu-item-target' => '', 'menu-item-classes' => '', 'menu-item-xfn' => '', 'menu-item-status' => '',
    ), $data);
    if ($menuId === 0) {
        $a['menu-item-position'] = 1;
    } elseif ((int) $a['menu-item-position'] === 0) {
        $a['menu-item-position'] = 99;
    }
    if ($a['menu-item-type'] === 'custom') {
        $a['menu-item-url'] = trim($a['menu-item-url']);
    } else {
        $a['menu-item-url'] = '';
        $original = $a['menu-item-type'] === 'post_type' ? get_post($a['menu-item-object-id']) : null;
        if ($a['menu-item-title'] === ($original ? $original->post_title : '')) { $a['menu-item-title'] = ''; }
        if ($a['menu-item-title'] === '' && $a['menu-item-description'] === '') { $a['menu-item-description'] = ' '; }
    }
    $update = $dbId !== 0;
    if (! $update) {
        $dbId = max(array_keys($GLOBALS['posts'])) + 1;
        $GLOBALS['posts'][$dbId] = (object) array('ID' => $dbId, 'post_type' => 'nav_menu_item', 'post_status' => $a['menu-item-status'] === 'publish' ? 'publish' : 'draft');
    } else {
        $GLOBALS['posts'][$dbId]->post_status = $a['menu-item-status'] === 'draft' ? 'draft' : 'publish';
    }
    $p = $GLOBALS['posts'][$dbId];
    $p->post_title = trim($a['menu-item-title']);
    $p->post_content = $a['menu-item-description'];
    $p->post_excerpt = $a['menu-item-attr-title'];
    $p->menu_order = (int) $a['menu-item-position'];
    if ($menuId && (! $update || ! in_array($menuId, $GLOBALS['terms'][$dbId] ?? array(), true))) { $GLOBALS['terms'][$dbId] = array($menuId); }
    if ($a['menu-item-type'] === 'custom') { $a['menu-item-object-id'] = $dbId; $a['menu-item-object'] = 'custom'; }
    if ((int) $a['menu-item-parent-id'] === $dbId) { $a['menu-item-parent-id'] = 0; }
    $GLOBALS['meta'][$dbId] = array(
        '_menu_item_type' => sanitize_key($a['menu-item-type']),
        '_menu_item_menu_item_parent' => (string) (int) $a['menu-item-parent-id'],
        '_menu_item_object_id' => (string) (int) $a['menu-item-object-id'],
        '_menu_item_object' => sanitize_key($a['menu-item-object']),
        '_menu_item_target' => sanitize_key($a['menu-item-target']),
        '_menu_item_classes' => array_map('sanitize_html_class', explode(' ', $a['menu-item-classes'])),
        '_menu_item_xfn' => implode(' ', array_map('sanitize_html_class', explode(' ', $a['menu-item-xfn']))),
        '_menu_item_url' => sanitize_url($a['menu-item-url']),
    );
    return $dbId;
}

require ASM_PLUGIN_DIR . 'src/Operations/OperationFailure.php';
require ASM_PLUGIN_DIR . 'src/Resources/MenuResource.php';
}

namespace {
use ASM\Resources\MenuResource as M;
use ASM\Operations\OperationFailure;

function fails(callable $f, string $code): void {
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}
function seed(): void {
    $GLOBALS['posts'] = array(
        7 => (object) array('ID' => 7, 'post_type' => 'page', 'post_title' => 'Kontakt', 'post_status' => 'publish'),
        20 => (object) array('ID' => 20, 'post_type' => 'nav_menu_item', 'post_title' => 'Firma', 'post_content' => '', 'post_excerpt' => '', 'post_status' => 'publish', 'menu_order' => 1),
        21 => (object) array('ID' => 21, 'post_type' => 'nav_menu_item', 'post_title' => 'Napisz', 'post_content' => 'Opis', 'post_excerpt' => 'Dymek', 'post_status' => 'publish', 'menu_order' => 2),
    );
    $GLOBALS['meta'] = array(
        20 => array('_menu_item_type' => 'custom', '_menu_item_menu_item_parent' => '0', '_menu_item_object_id' => '20', '_menu_item_object' => 'custom', '_menu_item_target' => '', '_menu_item_classes' => array(''), '_menu_item_xfn' => '', '_menu_item_url' => 'https://example.test/firma'),
        21 => array('_menu_item_type' => 'post_type', '_menu_item_menu_item_parent' => '20', '_menu_item_object_id' => '7', '_menu_item_object' => 'page', '_menu_item_target' => '_blank', '_menu_item_classes' => array('a', 'b'), '_menu_item_xfn' => 'nofollow', '_menu_item_url' => ''),
    );
    $GLOBALS['terms'] = array(20 => array(3), 21 => array(3));
}

$u = new M('update');
$t = array('type' => 'menus', 'id' => 21);

// 1. Sam tytuł (nazwa z odczytu): typ, obiekt, rodzic, kolejność, opis, klasy i menu zostają.
seed();
$metaBefore = $GLOBALS['meta'][21];
$ch = array('title' => 'Kontakt z nami');
$u->snapshotWithChange($t, $ch);
$u->apply($t, $ch);
assert($GLOBALS['posts'][21]->post_title === 'Kontakt z nami');
assert($GLOBALS['meta'][21] === $metaBefore, 'meta pozycji bez zmian');
assert($GLOBALS['posts'][21]->menu_order === 2 && $GLOBALS['posts'][21]->post_content === 'Opis' && $GLOBALS['posts'][21]->post_excerpt === 'Dymek');
assert($GLOBALS['terms'][21] === array(3));
assert($u->verify($t, $ch) === true);

// 2. To samo nazwą menu-item-*; verify w nowym obiekcie (bez stanu sprzed zapisu) sprawdza pole zmieniane.
seed();
$ch = array('menu-item-title' => 'Inny');
$u->apply($t, $ch);
assert($GLOBALS['meta'][21] === $metaBefore && $GLOBALS['posts'][21]->post_title === 'Inny');
assert((new M('update'))->verify($t, $ch) === true);
assert((new M('update'))->verify($t, array('title' => 'Nie ten')) === false);

// 3. Dawny błąd: zapis samych podanych pól zeruje resztę, verify to wykrywa.
seed();
$broken = new M('update');
$broken->snapshotWithChange($t, $ch);
$plan = new ReflectionMethod(M::class, 'plan');
$plan->setAccessible(true);
$before = new ReflectionProperty(M::class, 'before');
$before->setAccessible(true);
$before->setValue($broken, array(21 => $plan->invoke($broken, $t, $ch)[2]));
wp_update_nav_menu_item(3, 21, array('menu-item-title' => 'Inny'));
assert($GLOBALS['meta'][21]['_menu_item_type'] === 'custom', 'atrapa rdzenia zeruje pominięte pola');
assert($broken->verify($t, $ch) === false, 'wyzerowane pola niezmieniane to nie verified');

// 4. Każde zmieniane pole jest sprawdzane.
seed();
$ch = array('url' => ' https://example.test/nowy ', 'parent' => 0, 'order' => 5, 'type' => 'custom', 'target' => '_blank', 'classes' => array('x', 'y'), 'description' => 'Nowy opis', 'status' => 'draft');
$u->apply($t, $ch);
assert($u->verify($t, $ch) === true);
assert($GLOBALS['meta'][21]['_menu_item_url'] === 'https://example.test/nowy' && $GLOBALS['meta'][21]['_menu_item_classes'] === array('x', 'y'));
assert($GLOBALS['posts'][21]->post_status === 'draft' && $GLOBALS['posts'][21]->menu_order === 5);
foreach (array('_menu_item_url' => 'x', '_menu_item_menu_item_parent' => '20', '_menu_item_target' => '', '_menu_item_classes' => array('x')) as $key => $bad) {
    $good = $GLOBALS['meta'][21][$key];
    $GLOBALS['meta'][21][$key] = $bad;
    assert($u->verify($t, $ch) === false, "verify nie wykrył zmiany $key");
    $GLOBALS['meta'][21][$key] = $good;
}
$GLOBALS['posts'][21]->menu_order = 9;
assert($u->verify($t, $ch) === false, 'verify nie wykrył kolejności');

// 5. Tytuł równy tytułowi strony WordPress zapisuje jako pusty: to nadal verified.
seed();
$ch = array('title' => 'Kontakt');
$u->apply($t, $ch);
assert($GLOBALS['posts'][21]->post_title === '');
assert($u->verify($t, $ch) === true);

// 6. Przeniesienie do innego menu samym menu_id.
seed();
$ch = array('menu_id' => 4);
$u->snapshotWithChange($t, $ch);
$u->apply($t, $ch);
assert($GLOBALS['terms'][21] === array(4) && $GLOBALS['meta'][21] === $metaBefore);
assert($u->verify($t, $ch) === true);

// 7. Błędy przed zapisem.
seed();
$w = $GLOBALS['writes'];
fails(fn() => $u->snapshotWithChange($t, array('title' => 'A', 'label' => 'x')), 'asm_unsupported_field');
fails(fn() => $u->apply($t, array('menu-item-db-id' => 5)), 'asm_unsupported_field');
fails(fn() => $u->snapshotWithChange($t, array()), 'asm_empty_change');
fails(fn() => $u->apply($t, array('title' => array('a'))), 'asm_invalid_field');
fails(fn() => $u->apply($t, array('parent' => 'abc')), 'asm_invalid_field');
fails(fn() => $u->apply($t, array('status' => 'trash')), 'asm_invalid_field');
fails(fn() => $u->apply($t, array('title' => 'A', 'menu_id' => 99)), 'asm_menu_not_found');
fails(fn() => $u->apply(array('type' => 'menus', 'id' => 7), array('title' => 'A')), 'asm_resource_not_found');
$GLOBALS['terms'][21] = array();
fails(fn() => $u->apply($t, array('title' => 'A')), 'asm_menu_not_found');
assert($GLOBALS['writes'] === $w, 'błąd nie może niczego zapisać');

// 8. create: status publish, menu z change.menu_id, pełna weryfikacja.
seed();
$c = new M('create');
$ct = array('type' => 'menus');
$cc = array('menu_id' => 3, 'title' => 'Blog', 'url' => 'https://example.test/blog', 'parent' => 20);
assert($c->snapshotWithChange($ct, $cc) === array('exists' => false));
$new = $c->apply($ct, $cc)['target']['id'];
$nt = array('type' => 'menus', 'id' => $new);
assert($GLOBALS['posts'][$new]->post_status === 'publish' && $GLOBALS['terms'][$new] === array(3));
assert($GLOBALS['meta'][$new]['_menu_item_menu_item_parent'] === '20' && $GLOBALS['meta'][$new]['_menu_item_url'] === 'https://example.test/blog');
assert($c->verify($nt, $cc) === true);
$GLOBALS['posts'][$new]->post_status = 'draft';
assert($c->verify($nt, $cc) === false, 'szkic to nie verified');
$GLOBALS['posts'][$new]->post_status = 'publish';
$GLOBALS['terms'][$new] = array();
assert($c->verify($nt, $cc) === false, 'pozycja bez menu to nie verified');
$draft = array('menu_id' => 3, 'title' => 'Szkic', 'status' => 'draft');
$did = $c->apply($ct, $draft)['target']['id'];
assert($GLOBALS['posts'][$did]->post_status === 'draft' && $c->verify(array('id' => $did), $draft) === true);
// Pozycja typu strona: tytuł pusty, adres pusty.
$page = array('menu_id' => 3, 'type' => 'post_type', 'object' => 'page', 'object_id' => 7);
$pid = $c->apply($ct, $page)['target']['id'];
assert($GLOBALS['meta'][$pid]['_menu_item_object_id'] === '7' && $c->verify(array('id' => $pid), $page) === true);
$w = $GLOBALS['writes'];
fails(fn() => $c->snapshotWithChange($ct, array('title' => 'Bez menu')), 'asm_menu_not_found');
fails(fn() => $c->apply($ct, array('title' => 'Złe menu', 'menu_id' => 99)), 'asm_menu_not_found');
fails(fn() => $c->snapshotWithChange($ct, array('menu_id' => 3)), 'asm_empty_change');
fails(fn() => $c->snapshotWithChange($ct, array('menu_id' => 3, 'name' => 'X')), 'asm_unsupported_field');
assert($GLOBALS['writes'] === $w);

// 9. delete: udane usunięcie to verified; obcy wpis nie jest kasowany.
seed();
$d = new M('delete');
$d->snapshotWithChange($t, array());
$d->apply($t, array());
assert(! isset($GLOBALS['posts'][21]) && $d->verify($t, array()) === true);
fails(fn() => $d->apply(array('id' => 7), array()), 'asm_resource_not_found');
assert(isset($GLOBALS['posts'][7]));

echo "OK\n";
}
