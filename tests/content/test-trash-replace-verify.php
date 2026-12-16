<?php
// Uruchom: php -d zend.assertions=1 tests/content/test-trash-replace-verify.php
// Regresje audytu 2026-12: kosz kończył się failed, a ponowienie kasowało trwale (P-01, P-02);
// verify porównywało surowe żądanie z wartością po sanityzacji (P-06); pusty new rzucał ValueError (P-07).
// Funkcje WordPressa są podstawione: zachowanie rdzenia sprawdza tests/integration/trash-and-replace.php.
declare(strict_types=1);
namespace {
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
define('ASM_PLUGIN_DIR', dirname(__DIR__, 2) . '/');
define('EMPTY_TRASH_DAYS', 30);
define('MEDIA_TRASH', false);
define('MINUTE_IN_SECONDS', 60);
function wp_timezone() { return new DateTimeZone('Europe/Warsaw'); }

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private $data = null) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
$GLOBALS['posts'] = array();
$GLOBALS['meta'] = array();
$GLOBALS['comments'] = array();
$GLOBALS['calls'] = array();
$GLOBALS['fail_terms'] = false;

function wp_slash($v) { return $v; }
function wp_unslash($v) { return $v; }
function is_wp_error($v): bool { return $v instanceof WP_Error; }
function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function get_post_status($id) { return isset($GLOBALS['posts'][(int) $id]) ? $GLOBALS['posts'][(int) $id]->post_status : false; }
function get_post_type($id) { return $GLOBALS['posts'][(int) $id]->post_type ?? false; }
// Jak rdzeń przy zapisie: tytuł po trim, slug po sanitize_title, data w formacie bazy.
function wp_update_post(array $fields, bool $err = false) {
    $p = $GLOBALS['posts'][(int) $fields['ID']] ?? null;
    if (! $p) { return 0; }
    foreach ($fields as $k => $v) {
        if ($k === 'ID' || $k === 'edit_date') { continue; }
        if ($k === 'post_title') { $v = trim($v); }
        if ($k === 'post_name') { $v = sanitize_title($v); }
        if ($k === 'post_date' || $k === 'post_date_gmt') { $v = date_create($v)->format('Y-m-d H:i:s'); }
        $p->{$k} = $v;
    }
    return (int) $fields['ID'];
}
function wp_insert_post(array $fields, bool $err = false) {
    $id = max(array_keys($GLOBALS['posts']) ?: array(0)) + 1;
    $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_title' => '', 'post_content' => '', 'post_excerpt' => '', 'post_name' => '', 'post_type' => 'post', 'post_status' => 'draft', 'post_date' => '', 'post_date_gmt' => '', 'post_modified_gmt' => '');
    wp_update_post(array('ID' => $id) + $fields);
    return $id;
}
function wp_trash_post($id) {
    $GLOBALS['calls'][] = 'trash';
    $p = get_post($id);
    if (! $p || $p->post_status === 'trash') { return false; }
    $GLOBALS['meta'][(int) $id]['_wp_trash_meta_status'] = $p->post_status;
    $p->post_status = 'trash';
    return $p;
}
function wp_untrash_post($id) {
    $GLOBALS['calls'][] = 'untrash';
    $p = get_post($id);
    if (! $p || $p->post_status !== 'trash') { return false; }
    $p->post_status = 'draft';
    return $p;
}
function wp_delete_post($id, bool $force = false) {
    $GLOBALS['calls'][] = 'delete:' . ($force ? 'force' : 'soft');
    $p = get_post($id);
    unset($GLOBALS['posts'][(int) $id]);
    return $p;
}
function wp_unique_post_slug($slug, $id, $status, $type, $parent) {
    foreach ($GLOBALS['posts'] as $other) {
        if ((int) $other->ID !== (int) $id && ($other->post_name ?? '') === $slug && ($other->post_status ?? '') === 'publish') { return $slug . '-2'; }
    }
    return $slug;
}
function sanitize_title($s) { return strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', strtr((string) $s, array('ó' => 'o', 'ł' => 'l'))), '-')); }
function sanitize_post_field($field, $value, $id, $context) { return $field === 'post_title' ? trim($value) : $value; }
function wp_encode_emoji($s) { return str_replace('😀', '&#x1f600;', $s); }
function get_gmt_from_date($d) { return date_create($d)->format('Y-m-d H:i:s'); }
function update_post_meta(int $id, string $k, $v) { $GLOBALS['meta'][$id][$k] = (string) $v; return true; }
function delete_post_meta(int $id, string $k) { unset($GLOBALS['meta'][$id][$k]); return true; }
function add_post_meta(int $id, string $k, $v) { $GLOBALS['meta'][$id][$k] = $v; return true; }
function get_post_meta(int $id, string $k = '', bool $single = false) {
    if ($k === '') { return $GLOBALS['meta'][$id] ?? array(); }
    return $GLOBALS['meta'][$id][$k] ?? ($single ? '' : array());
}
function metadata_exists(string $t, int $id, string $k): bool { return isset($GLOBALS['meta'][$id][$k]); }
function maybe_unserialize($v) { return $v; }
function get_object_taxonomies($t) { return array(); }
function get_taxonomy($t) { return (object) array('cap' => (object) array('assign_terms' => 'x', 'manage_terms' => 'x')); }
function is_object_in_taxonomy($type, $tax) { return true; }
function current_user_can($cap) { return true; }
function get_term($id, $tax) { $t = new WP_Term(); $t->term_id = (int) $id; return $t; }
function wp_get_object_terms($id, $tax, $a = array()) { return array(); }
function wp_set_object_terms($id, $ids, $tax, $append) { return $GLOBALS['fail_terms'] ? new WP_Error('db', 'Błąd zapisu terminów.') : $ids; }
function clean_post_cache($id) {}
function clean_comment_cache($id) {}
function wp_update_comment_count_now($id) {}
final class WP_Term { public int $term_id = 0; }

function get_comments($a = array()) { return array(); }
function get_comment($id) { return $GLOBALS['comments'][(int) $id] ?? null; }
function get_comment_meta($id, $k = '', $s = false) { return array(); }
function wp_get_comment_status($id) { $c = get_comment($id); return $c ? ($c->comment_approved === 'trash' ? 'trash' : 'approved') : false; }
function wp_trash_comment($id) {
    $GLOBALS['calls'][] = 'ctrash';
    $c = get_comment($id);
    if (! $c) { return false; }
    $c->comment_approved = 'trash';
    return true;
}
function wp_untrash_comment($id) { $GLOBALS['calls'][] = 'cuntrash'; get_comment($id)->comment_approved = '0'; return true; }
function wp_delete_comment($id, bool $force = false) { $GLOBALS['calls'][] = 'cdelete:' . ($force ? 'force' : 'soft'); unset($GLOBALS['comments'][(int) $id]); return true; }
// Jak rdzeń: approve i hold zamienia na 1 i 0, adres bez schematu dostaje http://, wynik to liczba zmienionych wierszy.
function wp_update_comment(array $f, bool $err = false) {
    $c = get_comment($f['comment_ID']);
    $changed = 0;
    foreach ($f as $k => $v) {
        if ($k === 'comment_ID') { continue; }
        if ($k === 'comment_approved') { $v = array('approve' => '1', 'hold' => '0')[$v] ?? $v; }
        if ($k === 'comment_author_url') { $v = apply_filters('pre_comment_author_url', $v); }
        $changed += (string) $c->{$k} === (string) $v ? 0 : 1;
        $c->{$k} = (string) $v;
    }
    return $changed ? 1 : 0;
}
function has_filter($hook, $cb = false) { return false; }
function add_filter($hook, $cb) {}
function remove_filter($hook, $cb) {}
function user_can($user, $cap) { return true; }
function apply_filters($hook, $value) { return $hook === 'pre_comment_author_url' && ! str_contains($value, '://') ? 'http://' . $value : $value; }

require ASM_PLUGIN_DIR . 'src/Operations/OperationFailure.php';
require ASM_PLUGIN_DIR . 'src/Resources/ExactReplacement.php';
require ASM_PLUGIN_DIR . 'src/Resources/ContentResource.php';
require ASM_PLUGIN_DIR . 'src/Resources/CommentResource.php';
}

namespace {
use ASM\Resources\ContentResource as C;
use ASM\Resources\CommentResource as K;
use ASM\Operations\OperationFailure;

function fails(callable $f, string $code): void {
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}
function post(int $id, array $fields = array()): array {
    $GLOBALS['posts'][$id] = (object) array_merge(array('ID' => $id, 'post_title' => 'Tytuł', 'post_content' => 'treść', 'post_excerpt' => '', 'post_name' => 'tytul', 'post_type' => 'post', 'post_status' => 'publish', 'post_date' => '2026-01-01 10:00:00', 'post_date_gmt' => '2026-01-01 09:00:00', 'post_modified' => '', 'post_modified_gmt' => ''), $fields);
    return array('type' => 'posts', 'id' => $id);
}

// 1. content.delete bez force: kosz dla każdego typu wpisu (wp_trash_post, nie wp_delete_post) i verified.
$d = new C('delete');
foreach (array(1 => 'post', 2 => 'page', 3 => 'produkt') as $id => $type) {
    $t = post($id, array('post_type' => $type));
    $GLOBALS['calls'] = array();
    $d->snapshotWithChange($t, array());
    $d->apply($t, array());
    assert($GLOBALS['calls'] === array('trash'), "$type: tylko wp_trash_post");
    assert(get_post($id)->post_status === 'trash' && $d->verify($t, array()) === true, "$type: kosz to verified");
}
// 2. Ponowienie na wpisie w koszu: błąd przed zapisem, nic nie znika.
$t = array('type' => 'posts', 'id' => 1);
$GLOBALS['calls'] = array();
fails(fn() => $d->snapshotWithChange($t, array()), 'asm_already_trashed');
fails(fn() => $d->apply($t, array('force' => false)), 'asm_already_trashed');
assert($GLOBALS['calls'] === array() && get_post(1) !== null);
// 3. force musi być typem logicznym: "no" nie kasuje trwale.
fails(fn() => $d->snapshotWithChange($t, array('force' => 'no')), 'asm_invalid_force');
fails(fn() => $d->apply($t, array('force' => 1)), 'asm_invalid_force');
assert(get_post(1) !== null);
// 4. Cofnięcie z kosza: wp_untrash_post, potem status z kopii.
$t = post(4);
$snapshot = $d->snapshot($t);
$d->apply($t, array());
$GLOBALS['calls'] = array();
$GLOBALS['wpdb'] = new class { public string $posts = 'p'; public function update(...$a) { return 1; } };
$d->rollback($t, $snapshot);
assert($GLOBALS['calls'] === array('untrash') && get_post(4)->post_status === 'publish', 'cofnięcie przywraca status sprzed kosza');
// 5. Trwałe usunięcie tylko z force: true; verify wymaga wtedy braku wpisu.
$t = array('type' => 'posts', 'id' => 1);
assert($d->verify($t, array('force' => true)) === false, 'wpis w koszu to nie trwałe usunięcie');
$GLOBALS['calls'] = array();
$d->snapshotWithChange($t, array('force' => true));
$d->apply($t, array('force' => true));
assert($GLOBALS['calls'] === array('delete:force') && $d->verify($t, array('force' => true)) === true);
assert($d->verify($t, array()) === false, 'brak wpisu to nie kosz');

// 6. content.replace z pustym new: zapis i verified zamiast ValueError.
$r = new C('replace');
$t = post(10, array('post_content' => 'Ala ma kota. Usuń to zdanie. Koniec.'));
$ch = array('field' => 'post_content', 'old' => ' Usuń to zdanie.', 'new' => '', 'expected_occurrences' => 1);
$r->snapshotWithChange($t, $ch);
$r->apply($t, $ch);
assert(get_post(10)->post_content === 'Ala ma kota. Koniec.' && $r->verify($t, $ch) === true);
get_post(10)->post_content = 'Ala ma kota. Usuń to zdanie. Koniec.';
assert($r->verify($t, $ch) === false, 'fragment nadal w treści');
// 7. Pusty old: błąd już w podglądzie i przed zapisem.
$empty = array('field' => 'post_content', 'old' => '', 'new' => 'x', 'expected_occurrences' => 1);
fails(fn() => $r->snapshotWithChange($t, $empty), 'asm_invalid_search_value');
fails(fn() => $r->apply($t, $empty), 'asm_invalid_search_value');
assert(get_post(10)->post_content === 'Ala ma kota. Usuń to zdanie. Koniec.');
// Zwykła podmiana bez zmian w zachowaniu.
$ch = array('field' => 'post_content', 'old' => 'kota', 'new' => 'psa', 'expected_occurrences' => 1);
$r->apply($t, $ch);
assert($r->verify($t, $ch) === true && $r->verify($t, array('old' => 'psa', 'new' => 'chomika') + $ch) === null, 'inna operacja bez dowodu nie korzysta z zapamiętanego wyniku');

// Ponowna ocena korzysta wyłącznie z kopii danego wpisu.
$fresh = new C('replace');
$t = post(18, array('post_content' => 'A B'));
$ch = array('field' => 'content', 'old' => 'A', 'new' => 'B');
$copy = $fresh->snapshotWithChange($t, $ch);
assert($fresh->verifyReplacementFromSnapshot($t, $ch, $copy) === false);
get_post(18)->post_content = 'B B';
assert($fresh->verifyReplacementFromSnapshot($t, $ch, $copy) === true);
assert($fresh->verifyReplacementFromSnapshot($t, $ch, array()) === null);
get_post(18)->post_content = 'B B po cudzej edycji';
assert($fresh->verifyReplacementFromSnapshot($t, $ch, $copy) === null);
$t = post(19, array('post_content' => 'aabb'));
$ch = array('old' => 'ab', 'new' => '');
$copy = $fresh->snapshotWithChange($t, $ch);
get_post(19)->post_content = 'ab';
assert($fresh->verifyReplacementFromSnapshot($t, $ch, $copy) === true);
assert($fresh->verifyReplacementFromSnapshot(array('id' => 18), $ch, $copy) === null);

// Brak terminu i zbyt bliski termin nie mogą prowadzić do publikacji.
$plan = new C('update');
$change = array('post_status' => 'future');
fails(fn() => $plan->snapshotWithChange($t, $change), 'asm_invalid_schedule');
$change['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() + 30);
fails(fn() => $plan->apply($t, $change), 'asm_invalid_schedule');
assert(! C::fieldMatches(get_post(19), 'post_status', 'future'));
$change['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() + 3600);
$plan->snapshotWithChange($t, $change);
$change['post_date'] = '2026-02-31 12:00:00';
fails(fn() => $plan->snapshotWithChange($t, $change), 'asm_invalid_schedule');

// 8. verify po normalizacji WordPressa: slug, data ISO, spacje w tytule, emoji.
$u = new C('update');
$t = post(20);
$ch = array('post_title' => '  Nowy tytuł  ', 'post_name' => 'Mój Wpis', 'post_date' => '2026-12-20T10:00:00');
$u->snapshotWithChange($t, $ch);
$u->apply($t, $ch);
$p = get_post(20);
assert($p->post_title === 'Nowy tytuł' && $p->post_name === 'moj-wpis' && $p->post_date === '2026-12-20 10:00:00');
assert($u->verify($t, $ch) === true, 'poprawny zapis po normalizacji to verified');
foreach (array('0', '1', '02') as $badSuffix) {
    $p->post_name = 'moj-wpis-' . $badSuffix;
    assert($u->verify($t, $ch) === false);
}
$p->post_name = 'moj-wpis-2';
foreach (array('draft', 'pending', 'auto-draft') as $status) {
    $p->post_status = $status;
    assert($u->verify($t, $ch) === false);
}
$p->post_status = 'publish';
assert($u->verify($t, $ch) === null, 'sufiks liczbowy bez zajętego sluga to unknown (zajętość mogła się zmienić)');
post(21, array('post_name' => 'moj-wpis'));
assert($u->verify($t, $ch) === true, 'zajęty slug z sufiksem liczbowym');
$p->post_name = 'moj-wpis-7';
assert($u->verify($t, $ch) === null, 'inny sufiks niż nadałby WordPress to unknown');
unset($GLOBALS['posts'][21]);
$p->post_name = 'inny-wpis';
assert($u->verify($t, $ch) === false, 'inny slug to nadal failed');
$p->post_name = 'moj-wpis';
$p->post_date = '2026-12-21 10:00:00';
assert($u->verify($t, $ch) === false, 'inna data to nadal failed');
$p->post_date = '2026-12-20 10:00:00';
$p->post_title = 'Inny tytuł';
assert($u->verify($t, $ch) === false, 'inny tytuł to nadal failed');
$p->post_title = 'Emoji &#x1f600;';
assert($u->verify($t, array('post_title' => 'Emoji 😀')) === true, 'emoji zakodowane przez bazę utf8');

// 9. content.meta bez value nie zapisuje pustej wartości.
$m = new C('meta');
$GLOBALS['meta'][20] = array('_klucz' => 'ważne');
fails(fn() => $m->snapshotWithChange($t, array('meta_key' => '_klucz')), 'asm_invalid_meta');
fails(fn() => $m->apply($t, array('meta_key' => '_klucz')), 'asm_invalid_meta');
fails(fn() => $m->snapshotWithChange($t, array('value' => 'x')), 'asm_invalid_meta_key');
assert($GLOBALS['meta'][20]['_klucz'] === 'ważne');
$m->snapshotWithChange($t, array('meta_key' => '_klucz', 'delete' => true));
$m->apply($t, array('meta_key' => '_klucz', 'delete' => true));
assert($m->verify($t, array('meta_key' => '_klucz', 'delete' => true)) === true);

// 10. content.create: błąd terminów po utworzeniu wpisu nie zostawia sieroty (C-33).
$c = new C('create');
$before = array_keys($GLOBALS['posts']);
$GLOBALS['fail_terms'] = true;
fails(fn() => $c->apply(array('type' => 'posts'), array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Sierota', 'terms' => array('category' => array(5)))), 'asm_term_write_failed');
$GLOBALS['fail_terms'] = false;
assert(array_keys($GLOBALS['posts']) === $before, 'wpis utworzony przed błędem został usunięty');

// 11. comment.delete: kosz to verified, ponowienie bez force to błąd, force kasuje trwale.
$comment = fn(int $id, string $status = '1') => $GLOBALS['comments'][$id] = (object) array('comment_ID' => (string) $id, 'comment_post_ID' => '1', 'comment_approved' => $status, 'comment_content' => 'Stara treść', 'comment_author' => 'Jan', 'comment_author_email' => 'jan@example.test', 'comment_author_url' => '', 'comment_parent' => '0', 'user_id' => '0');
$kd = new K('delete');
foreach (array(1 => '1', 2 => 'spam') as $id => $status) {
    $comment($id, $status);
    $t = array('type' => 'comments', 'id' => $id);
    $GLOBALS['calls'] = array();
    $kd->snapshotWithChange($t, array());
    $kd->apply($t, array());
    assert($GLOBALS['calls'] === array('ctrash') && $kd->verify($t, array()) === true, "komentarz $status: kosz to verified");
}
$t = array('type' => 'comments', 'id' => 1);
$GLOBALS['calls'] = array();
fails(fn() => $kd->snapshotWithChange($t, array()), 'asm_already_trashed');
fails(fn() => $kd->apply($t, array()), 'asm_already_trashed');
fails(fn() => $kd->apply($t, array('force' => 'no')), 'asm_invalid_force');
assert($GLOBALS['calls'] === array() && get_comment(1) !== null);
// Cofnięcie z kosza.
$snapshot = array('comment' => array('comment_ID' => '2', 'comment_post_ID' => '1', 'comment_approved' => 'spam'), 'meta' => array());
$kd->rollback(array('type' => 'comments', 'id' => 2), $snapshot);
assert($GLOBALS['calls'] === array('cuntrash') && get_comment(2)->comment_approved === 'spam', 'cofnięcie przywraca status sprzed kosza');
$GLOBALS['calls'] = array();
$kd->snapshotWithChange($t, array('force' => true));
$kd->apply($t, array('force' => true));
assert($GLOBALS['calls'] === array('cdelete:force') && $kd->verify($t, array('force' => true)) === true && $kd->verify($t, array()) === false);

// 12. comment.update: status approve i hold, adres po filtrze, te same wartości, nieznane pola.
$ku = new K('update');
$comment(5, '0');
$t = array('type' => 'comments', 'id' => 5);
$ch = array('comment_approved' => 'approve', 'comment_author_url' => 'example.test', 'comment_content' => 'Nowa treść');
$ku->snapshotWithChange($t, $ch);
$ku->apply($t, $ch);
assert(get_comment(5)->comment_approved === '1' && get_comment(5)->comment_author_url === 'http://example.test');
assert($ku->verify($t, $ch) === true, 'approve zapisane jako 1 to verified');
assert($ku->verify($t, array('comment_approved' => 'hold')) === false && $ku->verify($t, array('comment_content' => 'Inna')) === false);
$ku->apply($t, $ch);
assert($ku->verify($t, $ch) === true, 'te same wartości (0 zmienionych wierszy) to nie błąd');
fails(fn() => $ku->snapshotWithChange($t, array('content' => 'x')), 'asm_unsupported_field');
fails(fn() => $ku->apply($t, array('comment_content' => 'x', 'status' => 'approve')), 'asm_unsupported_field');
fails(fn() => $ku->snapshotWithChange($t, array()), 'asm_empty_change');
assert(get_comment(5)->comment_content === 'Nowa treść');

echo "OK\n";
}
