<?php
// Uruchom: php -d zend.assertions=1 tests/content/test-update-meta.php
// Regresja: content.update z polem meta zwracał verified, a meta nie zapisywał.
declare(strict_types=1);
namespace {
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
define('ASM_PLUGIN_DIR', dirname(__DIR__, 2) . '/');

$GLOBALS['posts'] = array();
$GLOBALS['meta'] = array();
$GLOBALS['updates'] = 0;

function wp_slash($v) { return $v; }
function is_wp_error($v): bool { return false; }
function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function wp_update_post(array $fields, bool $err = false) {
    $GLOBALS['updates']++;
    $p = $GLOBALS['posts'][(int) $fields['ID']] ?? null;
    if (! $p) { return 0; }
    foreach ($fields as $k => $v) { if ($k !== 'ID') { $p->{$k} = $v; } }
    return (int) $fields['ID'];
}
function wp_insert_post(array $fields, bool $err = false) {
    $id = max(array_keys($GLOBALS['posts']) ?: array(0)) + 1;
    $p = (object) array_merge(array('ID' => $id, 'post_title' => '', 'post_content' => '', 'post_type' => 'post', 'post_modified_gmt' => ''), $fields);
    $GLOBALS['posts'][$id] = $p;
    return $id;
}
// Jak WordPress po odczycie z bazy: skalary wracają jako tekst (true jako "1", false i null jako ""), tablice po unserialize.
function update_post_meta(int $id, string $k, $v) {
    $GLOBALS['meta'][$id][$k] = (is_array($v) || is_object($v)) ? unserialize(serialize($v)) : ($v === true ? '1' : (string) $v);
    return true;
}
function delete_post_meta(int $id, string $k) { unset($GLOBALS['meta'][$id][$k]); return true; }
function get_post_meta(int $id, string $k = '', bool $single = false) {
    if ($k === '') { return $GLOBALS['meta'][$id] ?? array(); }
    return $GLOBALS['meta'][$id][$k] ?? ($single ? '' : array());
}
function get_object_taxonomies($t) { return array(); }
function wp_get_object_terms($id, $tax, $a = array()) { return array(); }
function metadata_exists(string $t, int $id, string $k): bool { return isset($GLOBALS['meta'][$id][$k]); }

require ASM_PLUGIN_DIR . 'src/Operations/OperationFailure.php';
require ASM_PLUGIN_DIR . 'src/Resources/ContentResource.php';
}

namespace {
use ASM\Resources\ContentResource as C;
use ASM\Operations\OperationFailure;

function fails(callable $f, string $code): void {
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}

$GLOBALS['posts'][10] = (object) array('ID' => 10, 'post_title' => 'Stary', 'post_content' => 'x', 'post_type' => 'post', 'post_modified_gmt' => '');
$GLOBALS['meta'][10] = array('_dxsm_seo_title' => 'stary tytuł', '_usun' => 'a');
$u = new C('update');
$t = array('type' => 'posts', 'id' => 10);

// 1. Tytuł i meta razem: zapis i weryfikacja.
$ch = array('post_title' => 'Nowy', 'meta' => array('_dxsm_seo_title' => 'Nowy tytuł SEO', '_dxsm_seo_keyphrase' => 'fraza', '_usun' => null));
$u->snapshotWithChange($t, $ch);
$u->apply($t, $ch);
assert($GLOBALS['posts'][10]->post_title === 'Nowy');
assert($GLOBALS['meta'][10]['_dxsm_seo_title'] === 'Nowy tytuł SEO');
assert($GLOBALS['meta'][10]['_dxsm_seo_keyphrase'] === 'fraza');
assert(! isset($GLOBALS['meta'][10]['_usun']));
assert($u->verify($t, $ch) === true);

// 2. Weryfikacja wykrywa niezapisane meta (dawny błąd: zawsze verified).
$GLOBALS['meta'][10]['_dxsm_seo_title'] = 'ktoś zmienił';
assert($u->verify($t, $ch) === false);

// 3. Samo meta: bez wp_update_post.
$before = $GLOBALS['updates'];
$only = array('meta' => array('_dxsm_seo_description' => 'Opis'));
$u->apply($t, $only);
assert($GLOBALS['updates'] === $before);
assert($GLOBALS['meta'][10]['_dxsm_seo_description'] === 'Opis');
assert($u->verify($t, $only) === true);

// 4. Nieznane pole: błąd już w podglądzie, nie ciche pominięcie.
fails(fn() => $u->snapshotWithChange($t, array('post_title' => 'A', 'tags_input' => 'x')), 'asm_unsupported_field');
fails(fn() => $u->apply($t, array('seo_title' => 'A')), 'asm_unsupported_field');
// 5. Złe meta.
fails(fn() => $u->snapshotWithChange($t, array('meta' => array('a b' => 1))), 'asm_invalid_meta_key');
fails(fn() => $u->snapshotWithChange($t, array('meta' => array('x', 'y'))), 'asm_invalid_meta');
fails(fn() => $u->snapshotWithChange($t, array('meta' => array())), 'asm_invalid_meta');
fails(fn() => $u->snapshotWithChange($t, array('meta' => 'tekst')), 'asm_invalid_meta');
fails(fn() => $u->snapshotWithChange($t, array('meta' => array_fill_keys(array_map(fn($i) => "k$i", range(1, 51)), 1))), 'asm_invalid_meta');
// 6. Pusta zmiana.
fails(fn() => $u->snapshotWithChange($t, array()), 'asm_empty_change');
// 7. Samo meta na nieistniejącym wpisie.
fails(fn() => $u->apply(array('type' => 'posts', 'id' => 999), $only), 'asm_resource_not_found');

// 8. Podgląd zwraca ten sam stan co snapshot (hash warunku przy wykonaniu bez zmian).
assert($u->snapshotWithChange($t, $only) == $u->snapshot($t));

// 9. create z meta.
$c = new C('create');
$cc = array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Szkic', 'meta' => array('_dxsm_seo_keyphrase' => 'nowa fraza'));
$c->snapshotWithChange(array('type' => 'posts'), $cc);
$res = $c->apply(array('type' => 'posts'), $cc);
$nid = $res['target']['id'];
assert($GLOBALS['meta'][$nid]['_dxsm_seo_keyphrase'] === 'nowa fraza');
assert($c->verify(array('type' => 'posts', 'id' => $nid), $cc) === true);
fails(fn() => $c->snapshotWithChange(array('type' => 'posts'), array('post_title' => 'A', 'meta_input' => array())), 'asm_unsupported_field');

// 10. content.meta bez zmian w zachowaniu.
$m = new C('meta');
$mc = array('meta_key' => '_dxsm_seo_title', 'value' => 'Przez content.meta');
$m->snapshotWithChange($t, $mc);
$m->apply($t, $mc);
assert($m->verify($t, $mc) === true);

// 11. Ścisła weryfikacja (uwagi do PR #2).
$GLOBALS['meta'][10]['_num'] = '01';
assert($u->verify($t, array('meta' => array('_num' => '1'))) === false, '"01" to nie "1"');
assert($m->verify($t, array('meta_key' => '_num', 'value' => '1')) === false, 'content.meta: "01" to nie "1"');
unset($GLOBALS['meta'][10]['_brak']);
assert($u->verify($t, array('meta' => array('_brak' => ''))) === false, 'brak klucza to nie zapisany pusty tekst');
assert($m->verify($t, array('meta_key' => '_brak', 'value' => '')) === false, 'content.meta: brak klucza');
// Pusty tekst faktycznie zapisany przechodzi.
$u->apply($t, array('meta' => array('_pusty' => '')));
assert($u->verify($t, array('meta' => array('_pusty' => ''))) === true);
// Typy, które WordPress zwraca z bazy: liczba i bool jako tekst, tablica bez zmian.
$typy = array('meta' => array('_int' => 1, '_true' => true, '_false' => false, '_float' => 1.5, '_arr' => array('a' => 1, 'b' => array('x'))));
$u->apply($t, $typy);
assert($GLOBALS['meta'][10]['_int'] === '1' && $GLOBALS['meta'][10]['_true'] === '1' && $GLOBALS['meta'][10]['_false'] === '');
assert($u->verify($t, $typy) === true);
assert($u->verify($t, array('meta' => array('_arr' => array('a' => '1', 'b' => array('x'))))) === false, 'tablica: 1 to nie "1"');
assert($u->verify($t, array('meta' => array('_int' => '1'))) === true);
assert($u->verify($t, array('meta' => array('_int' => array(1)))) === false, 'tekst to nie tablica');
assert($u->verify($t, array('meta' => array('_arr' => 'a'))) === false, 'tablica to nie tekst');

echo "OK\n";
}
