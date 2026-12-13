<?php
// Uruchom z zamontowanymi źródłami WordPressa (prawdziwy wp_kses_post):
//   docker run --rm -v "<repo>:/app:ro" -v "<WordPress/src>:/wp:ro" -w /app php:8.3-cli php -d zend.assertions=1 tests/mcp/test-policy-replace-kses.php
// Inny katalog źródeł: zmienna ASM_WP_SRC. Bez źródeł test kończy się kodem 1, nie udaje zaliczenia.
// Regresja A-01: content.replace w zakresach drafts i publish filtrował samo new, a podmiana wewnątrz znacznika wstawiała onmouseover.
declare(strict_types=1);
namespace {
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
$src = rtrim((string) (getenv('ASM_WP_SRC') ?: '/wp'), '/') . '/';
if (! is_file($src . 'wp-includes/kses.php')) { echo "POMINIĘTO test kses: brak źródeł WordPressa w $src (ustaw ASM_WP_SRC).\n"; exit(0); }
define('ABSPATH', $src);
define('WPINC', 'wp-includes');
$files = array('compat-utf8', 'compat', 'utf8', 'plugin', 'formatting', 'functions', 'class-wp-error', 'class-wp-token-map', 'html-api/html5-named-character-references', 'html-api/class-wp-html-attribute-token', 'html-api/class-wp-html-span', 'html-api/class-wp-html-doctype-info', 'html-api/class-wp-html-text-replacement', 'html-api/class-wp-html-decoder', 'html-api/class-wp-html-tag-processor', 'kses');
foreach ($files as $file) { require ABSPATH . WPINC . '/' . $file . '.php'; }
add_filter('pre_option_blog_charset', static fn () => 'UTF-8');

$GLOBALS['posts'] = array();
function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function user_can($user, $cap, ...$args) { return true; }
function get_post_type_object($type) { return (object) array('cap' => (object) array('create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts')); }

require dirname(__DIR__, 2) . '/src/MCP/Policy.php';
}

namespace {
use ASM\MCP\Policy;

function wpis(int $id, string $content, string $status = 'draft', string $title = 'Tytuł'): void {
    $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_type' => 'post', 'post_status' => $status, 'post_password' => '', 'post_title' => $title, 'post_content' => $content, 'post_excerpt' => '');
}
function podmiana(int $id, string $old, string $new, string $field = 'post_content', int $n = 1): array {
    return array('action' => 'content.replace', 'target' => array('type' => 'posts', 'id' => $id), 'change' => array('field' => $field, 'old' => $old, 'new' => $new, 'content_hash' => hash('sha256', get_post($id)->{$field}), 'expected_occurrences' => $n));
}
function odmowa($result, string $text): void {
    assert($result instanceof \WP_Error, 'oczekiwana odmowa');
    assert($result->get_error_code() === 'asm_mcp_invalid', $result->get_error_code());
    assert(str_contains($result->get_error_message(), $text), $result->get_error_message());
}
$drafts = array('scope' => 'drafts', 'owner_id' => 1);
$publish = array('scope' => 'publish', 'owner_id' => 1);
$link = '<p><a href="https://example.com/a">link</a></p>';
assert(wp_kses_post($link) === $link, 'treść wyjściowa jest czysta');

// 1. Atak z raportu: new bez znaczników, old wewnątrz znacznika.
wpis(1, $link);
$atak = podmiana(1, 'href="https://example.com/a"', 'href="https://example.com/a" onmouseover="alert(1)" style="position:fixed;inset:0"');
assert(wp_kses_post($atak['change']['new']) === $atak['change']['new'], 'samo new przechodzi kses: stary filtr tego nie łapał');
odmowa(Policy::plan($drafts, $atak), 'Podmiana wprowadza niedozwolony kod.');
// 2. Protokół javascript: w istniejącym odnośniku.
odmowa(Policy::plan($drafts, podmiana(1, 'https://example.com/a', 'javascript:alert(1)')), 'Podmiana wprowadza niedozwolony kod.');
// 3. Domknięcie znacznika i nowy znacznik ze skryptem złożone z dwóch czystych kawałków.
odmowa(Policy::plan($drafts, podmiana(1, '>link<', '><img src="x" onerror="alert(1)">link<')), 'Podmiana wprowadza niedozwolony kod.');
// 4. Ten sam atak w zakresie publish na opublikowanym wpisie.
wpis(2, $link, 'publish');
odmowa(Policy::plan($publish, podmiana(2, 'href="https://example.com/a"', 'href="https://example.com/a" onclick="x()"')), 'Podmiana wprowadza niedozwolony kod.');
// 5. Tytuł i zajawka są filtrowane tak samo.
wpis(3, $link, 'draft', 'Oferta <em>zimowa</em>');
odmowa(Policy::plan($drafts, podmiana(3, '<em>', '<em onmouseover="x()">', 'post_title')), 'Podmiana wprowadza niedozwolony kod.');

// 6. Zwykła podmiana tekstu i dozwolonego atrybutu przechodzi.
$ok = podmiana(1, 'link', 'odnośnik');
assert(Policy::plan($drafts, $ok) === $ok);
$ok = podmiana(1, 'href="https://example.com/a"', 'href="https://example.com/b" title="Opis"');
assert(Policy::plan($drafts, $ok) === $ok);
// 7. Pusty new (usunięcie fragmentu) jest dozwolony, pusty old nie.
$ok = podmiana(1, 'link', '');
assert(Policy::plan($drafts, $ok) === $ok);
assert(Policy::plan($drafts, podmiana(1, '', 'x')) instanceof \WP_Error);

// 8. Wpis z kodem spoza filtra: odmowa z innym komunikatem, także dla niewinnej podmiany.
wpis(4, '<p>tekst</p><script>alert(1)</script>');
odmowa(Policy::plan($drafts, podmiana(4, 'tekst', 'inny tekst')), 'Wpis zawiera kod, którego to połączenie nie może edytować.');

// 9. Treść zmieniona po podglądzie: konflikt; kontrola wyniku liczy się na bieżącej treści.
$stary = podmiana(1, 'link', 'odnośnik');
wpis(1, '<p><a href="https://example.com/a" class="x">link</a></p>');
$wynik = Policy::plan($drafts, $stary);
assert($wynik instanceof \WP_Error && $wynik->get_error_code() === 'asm_mcp_conflict');
// 10. Bez warunku wstępnego (status i cofnięcie operacji po zapisie) plan nie jest liczony drugi raz na zmienionej treści.
assert(Policy::plan($drafts, $stary, false) === $stary);

// 11. content.update: odmowa wskazuje pole i powód (P-20).
$update = array('action' => 'content.update', 'target' => array('type' => 'posts', 'id' => 1), 'change' => array('post_title' => 'Kurtki & płaszcze'));
odmowa(Policy::plan($drafts, $update), 'Pole post_title');
$update['change'] = array('post_content' => '<p onmouseover="x()">a</p>');
odmowa(Policy::plan($drafts, $update), 'Pole post_content');
$update['change'] = array('post_title' => 'Kurtki &amp; płaszcze', 'post_content' => $link);
assert(Policy::plan($drafts, $update) === $update);

// 12. Wpis z gołym znakiem & (kses zamienia go na encję): zwykła poprawka przechodzi, atak nadal nie.
wpis(9, '<p>Kurtki & płaszcze <a href="https://example.com/a">link</a></p>');
$amp = podmiana(9, 'Kurtki', 'Swetry');
assert(Policy::plan($drafts, $amp) === $amp, 'poprawka we wpisie z gołym &');
odmowa(Policy::plan($drafts, podmiana(9, 'href="https://example.com/a"', 'href="https://example.com/a" onmouseover="alert(1)"')), 'Wpis zawiera kod');
odmowa(Policy::plan($drafts, podmiana(9, 'Kurtki', 'A & B')), 'Wpis zawiera kod');

echo "OK\n";
}
