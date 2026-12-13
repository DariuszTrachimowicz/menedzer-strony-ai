<?php
// Uruchom: php -d zend.assertions=1 tests/search/test-search.php
// Audyt 13.12.2026 (S-01, S-02, S-03, B-05): filtr frazy w SQL i jawne obcięcie, polskie znaki,
// alias kolumny z sekretem, inwentarz bez adresów paczek.
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
define('ARRAY_A', 'ARRAY_A');

final class WP_Error
{
    private string $message;
    public function __construct(string $code = '', string $message = '', $data = null) { $this->message = $message; }
    public function get_error_message(): string { return $this->message; }
}

$src = dirname(__DIR__, 2) . '/src/';
require $src . 'Resources/SecretDetector.php';
require $src . 'Database/QueryPolicy.php';
require $src . 'Search/SearchService.php';
require $src . 'Search/WordPressSearchSource.php';
require $src . 'Search/DatabaseSearchSource.php';
require $src . 'Inventory/InventoryService.php';

use ASM\Search\SearchService;
use ASM\Search\WordPressSearchSource;

// Atrapa bazy: zapamiętuje zapytanie i oddaje tyle wierszy, ile mieści LIMIT (z 1200 pasujących).
$wpdb = new class {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $options = 'wp_options';
    public string $comments = 'wp_comments';
    public string $terms = 'wp_terms';
    public string $last_error = '';
    public string $sql = '';
    public array $args = array();
    public int $matching = 1200;
    public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
    public function prepare(string $sql, array $args): string { $this->sql = $sql; $this->args = $args; return $sql; }
    public function query(string $sql) { return 0; }
    public function get_results(string $sql, $output): array {
        $count = count($this->args);
        $limit = (int) $this->args[$count - 2];
        $offset = (int) $this->args[$count - 1];
        $rows = array();
        for ($i = $offset; $i < min($this->matching, $offset + $limit); $i++) {
            $rows[] = array('ID' => (string) (5000 - $i), 'post_title' => 'Wpis ' . $i, 'post_content' => 'Zadzwoń: 100%_tel 22 111 22 33', 'post_excerpt' => '', 'post_name' => 'wpis-' . $i, 'guid' => '');
        }
        return $rows;
    }
};

// S-01: fraza idzie do bazy jako LIKE, bez rewizji i automatycznych szkiców, a nadmiar jest zgłoszony.
$service = new SearchService(array('content' => new WordPressSearchSource('content'), 'media' => new WordPressSearchSource('media')));
$results = $service->search(array('content'), '100%_tel', array());
assert(strpos($wpdb->sql, "post_type <> 'revision' AND post_status <> 'auto-draft'") !== false, $wpdb->sql);
assert(substr_count($wpdb->sql, 'LIKE %s') === 5 && strpos($wpdb->sql, 'LIMIT %d OFFSET %d') !== false);
assert($wpdb->args[0] === '%100\\%\\_tel%', 'znaki % i _ z frazy nie są wzorcem: ' . $wpdb->args[0]);
assert(array_slice($wpdb->args, -2) === array(501, 0), 'o jeden wiersz ponad limit, żeby wykryć obcięcie');
$marker = $results[500];
assert($marker['resource_type'] === 'search_truncated' && $marker['truncated'] === true && $marker['resource_id'] === 'content');
assert(array_keys(array_slice($marker, 0, 7)) === array_keys($results[0]), 'wiersz obcięcia ma te same pola co wynik');
assert(count($results) === 501 && $results[0]['resource_type'] === 'post' && $results[0]['path'] === 'post_content' && $results[0]['occurrences'] === 1);
assert(array_keys($results[0]) === array('resource_type', 'resource_id', 'path', 'context', 'occurrences', 'content_hash', 'redacted'), 'kształt wyniku bez zmian');
// Kolejne strony dochodzą do końca: ostatnia nie ma znacznika obcięcia.
$page3 = $service->search(array('content'), '100%_tel', array('offset' => 1000));
assert(array_slice($wpdb->args, -2) === array(501, 1000) && count($page3) === 200 && ! isset($page3[199]['truncated']));
$service->search(array('media'), 'tel', array('limit' => 5000));
assert(strpos($wpdb->sql, "post_type = 'attachment'") !== false && array_slice($wpdb->args, -2) === array(1001, 0), 'limit najwyżej 1000');

// S-02: polskie znaki. Wielkość liter, wycinek w znakach, treść spoza UTF-8 liczona bajtowo.
$fake = new class {
    public array $records = array();
    public function records(array $filters): array { return $this->records; }
};
$text = str_repeat('ą', 100) . ' Biuro w mieście ŁÓDŹ, ul. Żółta 5 ' . str_repeat('ę', 200);
$fake->records = array(
    array('resource_type' => 'post', 'resource_id' => '1', 'path' => 'post_content', 'content' => $text),
    array('resource_type' => 'post', 'resource_id' => '2', 'path' => 'post_content', 'content' => "stare kodowanie: \xB3\xF3d\xBC i telefon"),
);
$found = (new SearchService(array('content' => $fake)))->search(array('content'), 'łódź', array());
assert($found[0]['occurrences'] === 1 && mb_check_encoding($found[0]['context'], 'UTF-8'), 'wycinek nie tnie znaków');
assert(mb_strpos($found[0]['context'], 'ŁÓDŹ') === 81 && mb_strlen($found[0]['context']) === 166, 'wycinek liczony w znakach: 80 przed, fraza + 160, dwa wielokropki');
$bytes = (new SearchService(array('content' => $fake)))->search(array('content'), 'telefon', array());
assert(count($bytes) === 1 && $bytes[0]['resource_id'] === '2' && $bytes[0]['occurrences'] === 1, 'treść spoza UTF-8 nie znika z wyników');

// B-05: alias kolumny nie odsłania hasła, klucz wiersza (meta_key, option_name) też decyduje o ukryciu.
$db = new class {
    public string $last_error = '';
    public array $rows = array();
    public function query(string $sql) { return 0; }
    public function get_results(string $sql, $output): array { return $this->rows; }
};
$search = new SearchService(array('database' => new ASM\Search\DatabaseSearchSource($db, new ASM\Database\QueryPolicy('wordpress', 'wp_'))));
$db->rows = array(array('a' => 'admin', 'b' => '$wp$2y$10$skrothasla'));
$aliased = $search->search(array('database'), '$', array('query' => 'SELECT user_login a, user_pass b FROM wp_users LIMIT 50'));
assert(count($aliased) === 1 && $aliased[0]['context'] === '[REDACTED]' && $aliased[0]['redacted'] === true);
$db->rows = array(
    array('umeta_id' => '1', 'meta_key' => 'session_tokens', 'meta_value' => 'a:1:{s:64:"abcdef";}'),
    array('umeta_id' => '2', 'meta_key' => 'nickname', 'meta_value' => 'abcdef'),
);
$meta = $search->search(array('database'), 'abcdef', array('query' => 'SELECT * FROM wp_usermeta LIMIT 50'));
assert($meta[0]['context'] === '[REDACTED]' && $meta[1]['context'] === 'abcdef', 'ukryty tylko wiersz z kluczem sekretu');
assert($search->search(array('database'), 'x', array('query' => 'SELECT token_hash FROM wp_asm_mcp_connections LIMIT 5'))[0]['resource_type'] === 'search_error', 'tabela połączeń poza wyszukiwarką, odmowa widoczna w wyniku');
// Słowo-sekret w dowolnym miejscu zapytania ukrywa wyniki: celowo zachowawczo.
$db->rows = array(array('post_title' => 'abcdef'));
assert($search->search(array('database'), 'abcdef', array('query' => "SELECT option_value AS post_title FROM wp_options WHERE option_name = 'stripe_secret_key' LIMIT 5"))[0]['context'] === '[REDACTED]', 'nazwa sekretu w warunku też ukrywa wynik');
assert($search->search(array('database'), 'abcdef', array('query' => 'SELECT user_pass AS post_title FROM wp_users LIMIT 5'))[0]['context'] === '[REDACTED]');

// T-02: hasło w wartości złożonej nie trafia do kontekstu.
$db->rows = array(array('v' => 'a:1:{s:4:"smtp";a:2:{s:4:"host";s:9:"abcdef.pl";s:4:"pass";s:6:"tajne1";}}'), array('v' => 'abcdef zwykły tekst o pass'));
$nested = $search->search(array('database'), 'abcdef', array('query' => 'SELECT v FROM wp_x LIMIT 5'));
assert($nested[0]['context'] === '[REDACTED]' && $nested[0]['redacted'] === true && $nested[1]['context'] !== '[REDACTED]', 'wartość złożona z kluczem pass ukryta, zwykły tekst nie');
$inner = serialize(array('host' => 'abcdef.pl', 'pwd' => 'tajne1'));
$db->rows = array(
    array('v' => $inner),
    array('v' => serialize($inner)),
    array('v' => 'C:5:"Klasa":20:{abcdef password dane}'),
    array('v' => 'O:5:"Klasa":1:{s:8:"password";s:6:"abcdef";}'),
    array('v' => '  {"smtp":{"host":"abcdef","api_key":"x"}}'),
    array('v' => 'a:2:{uszkodzone abcdef'),
    array('v' => '[{"elType":"widget","settings":{"title":"abcdef Polityka cookies i passion"}}]'),
    array('v' => serialize(array('tytul' => 'abcdef o sesjach i tokenach'))),
    array('v' => '{"password":"abcdef", uszkodzony'),
    array('v' => 's:99:"password abcdef'),
    array('v' => '{"\u0070assword":"abcdef"}'),
    array('v' => '{"\u0070assword":"abcdef", uszkodzony'),
    array('v' => serialize(array('ustawienia' => '{"\u0070assword":"abcdef"}'))),
    array('v' => json_encode(array('a' => array('b' => array('c' => array('d' => array('e' => array('f' => array('g' => array('h' => array('i' => array('j' => 'abcdef cookies')))))))))))),
);
$cases = array_column($search->search(array('database'), 'abcdef', array('query' => 'SELECT v FROM wp_x LIMIT 50')), 'redacted');
assert($cases === array(true, true, true, true, true, false, false, false, true, true, true, true, true, false), 'U-01, U-02, V-01, V-03: ' . json_encode($cases));

// S-03: z danych aktualizacji zostaje nazwa i wersje, bez adresu paczki z kluczem licencji.
$transient = (object) array(
    'checked' => array('premium/premium.php' => '1.0.0', 'inna/inna.php' => '2.0.0'),
    'response' => array(
        'premium/premium.php' => (object) array('slug' => 'premium', 'new_version' => '1.1.0', 'package' => 'https://example.test/pobierz?license_key=TAJNY-KLUCZ', 'url' => 'https://example.test/'),
        'inna/inna.php' => (object) array('new_version' => '2.1.0', 'package' => ''),
    ),
);
$updates = ASM\Inventory\InventoryService::pendingUpdates($transient, array('premium/premium.php' => array('name' => 'Premium', 'version' => '1.0.0')));
assert($updates === array(
    array('name' => 'Premium', 'version' => '1.0.0', 'new_version' => '1.1.0'),
    array('name' => 'inna/inna.php', 'version' => '2.0.0', 'new_version' => '2.1.0'),
));
assert(strpos((string) json_encode($updates), 'TAJNY') === false && strpos((string) json_encode($updates), 'package') === false);
$themes = (object) array('checked' => array('motyw' => '3.0'), 'response' => array('motyw' => array('theme' => 'motyw', 'new_version' => '3.1', 'package' => 'https://example.test/m.zip?key=TAJNY')));
assert(ASM\Inventory\InventoryService::pendingUpdates($themes) === array(array('name' => 'motyw', 'version' => '3.0', 'new_version' => '3.1')));
assert(ASM\Inventory\InventoryService::pendingUpdates(false) === array(), 'brak danych aktualizacji');

echo "OK\n";
