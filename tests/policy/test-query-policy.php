<?php
// Uruchom: php -d zend.assertions=1 tests/policy/test-query-policy.php
// Audyt 13.12.2026 (B-02, C-16): database.execute nie sięga do kont ani tabel wtyczki, odczyt ma twardy limit wierszy.
declare(strict_types=1);
if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }

final class WP_Error
{
    private string $code;
    public function __construct(string $code = '', string $message = '', $data = null) { $this->code = $code; }
    public function get_error_code(): string { return $this->code; }
}

require dirname(__DIR__, 2) . '/src/Database/QueryPolicy.php';

$policy = new ASM\Database\QueryPolicy('wordpress', 'wp_');
$code = static function ($result): string {
    return $result instanceof WP_Error ? $result->get_error_code() : 'ok';
};

// Zapis: konta i tabele wtyczki odrzucone w każdym zapisie nazwy.
$protected = array(
    "UPDATE wp_users SET user_pass = 'x' WHERE ID = 1",
    "UPDATE `wp_users` SET user_email = 'x' WHERE ID = 1",
    "UPDATE `wordpress`.`wp_users` SET user_email = 'x' WHERE ID = 1",
    "UPDATE wordpress . wp_users SET user_email = 'x' WHERE ID = 1",
    "update WP_USERS set user_login = 'x' where id = 1",
    "UPDATE wp_usermeta SET meta_value = 'a:1:{s:13:\"administrator\";b:1;}' WHERE meta_key = 'wp_capabilities' AND user_id = 2",
    "INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (2, 'wp_capabilities', 'x')",
    "DELETE FROM wp_users WHERE ID = 1",
    "REPLACE INTO wp_users (ID, user_login) VALUES (1, 'x')",
    'ALTER TABLE wp_users ADD COLUMN x INT',
    'ALTER TABLE wp_posts RENAME TO wp_users',
    'DROP TABLE wp_usermeta',
    'TRUNCATE TABLE `wp_users`',
    'CREATE TABLE wp_kopia SELECT * FROM wp_users',
    'CREATE TABLE wp_kopia LIKE wp_asm_mcp_connections',
    "UPDATE wp_asm_mcp_connections SET expires_at = 0 WHERE id = 'abc'",
    'INSERT INTO wp_asm_mcp_connections (id) SELECT id FROM wp_asm_mcp_connections',
    'DELETE FROM wp_asm_audit',
    'DELETE FROM `wp_asm_mcp_audit`',
    'DELETE FROM wp_asm_operations WHERE 1 = 1',
    'TRUNCATE TABLE wp_asm_locks',
    'DELETE FROM wp_asm_mcp_oauth_credentials',
    // Wiele tabel i podzapytanie: wystarczy, że chroniona tabela występuje gdziekolwiek.
    "UPDATE wp_options o, wp_users u SET u.user_email = 'x' WHERE u.ID = 1",
    "UPDATE wp_options o JOIN `wp_usermeta` m ON 1 = 1 SET m.meta_value = 'x'",
    "UPDATE wp_options SET option_value = (SELECT user_pass FROM wp_users WHERE ID = 1) WHERE option_name = 'x'",
    'INSERT INTO wp_options (option_name, option_value) SELECT user_login, user_pass FROM wp_users',
    "DELETE p FROM wp_posts p JOIN wp_asm_audit a ON a.id = p.ID",
    // Sieć witryn: tabele wtyczki pod prefiksem witryny.
    'DELETE FROM wp_2_asm_audit',
);
foreach ($protected as $sql) {
    assert($code($policy->validateMutation($sql)) === 'asm_database_table_protected', $sql . ' => ' . $code($policy->validateMutation($sql)));
}

// Komentarz w środku nazwy albo polecenia odrzuca już normalizacja.
foreach (array(
    "UPDATE wp_/**/users SET user_pass = 'x'",
    "UPDATE /* x */ wp_users SET user_pass = 'x'",
    "UPDATE wp_users -- x\n SET user_pass = 'x'",
    "UPDATE wp_options SET option_value = 'x' # wp_users",
) as $sql) {
    assert($code($policy->validateMutation($sql)) === 'asm_database_query_forbidden', $sql);
}

// Zwykłe zapisy przechodzą: nazwa chroniona w tekście, podobne nazwy tabel, LIMIT.
$allowed = array(
    "UPDATE wp_options SET option_value = 'x' WHERE option_name = 'blogname' LIMIT 1",
    "UPDATE `wp_options` SET option_value = 'wp_users i wp_asm_audit' WHERE option_name = 'notatka'",
    "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (1, 'users', 'wp_usermeta')",
    "DELETE FROM wp_posts WHERE post_type = 'revision' LIMIT 100",
    'ALTER TABLE wp_posts ADD INDEX asm_idx (post_name)',
    'CREATE TABLE wp_kopia SELECT * FROM wp_posts',
    "UPDATE wp_users_archiwum SET x = 1",
    "UPDATE wp_wc_customer_lookup SET email = 'x' WHERE customer_id = 1",
    'OPTIMIZE TABLE wp_posts',
);
foreach ($allowed as $sql) {
    assert($policy->validateMutation($sql) === true, $sql . ' => ' . $code($policy->validateMutation($sql)));
}

// Odczyt: konta jak dotąd, tabele połączeń i OAuth odrzucone, reszta tabel wtyczki czytelna.
assert($policy->validateRead('SELECT ID, user_login FROM wp_users LIMIT 5') === true);
assert($policy->validateRead("SELECT meta_key FROM wp_usermeta WHERE user_id = 1 LIMIT 5") === true);
assert($policy->validateRead('SELECT event_name FROM wp_asm_audit LIMIT 5') === true);
foreach (array(
    'SELECT token_hash FROM wp_asm_mcp_connections LIMIT 1',
    'SELECT * FROM `wordpress`.`WP_ASM_MCP_CONNECTIONS` LIMIT 1',
    'SELECT hash FROM wp_asm_mcp_oauth_credentials LIMIT 1',
    'SELECT p.ID FROM wp_posts p JOIN wp_asm_mcp_connections c ON 1 = 1 LIMIT 1',
    'SELECT ID FROM wp_posts WHERE ID IN (SELECT owner_id FROM wp_asm_mcp_connections) LIMIT 1',
    'SELECT COUNT(*) FROM wp_asm_mcp_oauth_consents',
    'SHOW CREATE TABLE wp_asm_mcp_connections',
) as $sql) {
    assert($code($policy->validateRead($sql)) === 'asm_database_table_protected', $sql . ' => ' . $code($policy->validateRead($sql)));
}

// Twardy limit wierszy: jawny LIMIT nie większy niż MAX_ROWS, także w zapisie „offset, liczba”.
$max = ASM\Database\QueryPolicy::MAX_ROWS;
assert($policy->validateRead("SELECT ID FROM wp_posts LIMIT {$max}") === true);
assert($policy->validateRead("SELECT ID FROM wp_posts LIMIT 100000, 50") === true);
assert($policy->validateRead("SELECT ID FROM wp_posts LIMIT 50 OFFSET 100000") === true);
assert($code($policy->validateRead('SELECT ID FROM wp_posts LIMIT 100000000')) === 'asm_database_limit_too_high');
assert($code($policy->validateRead('SELECT ID FROM wp_posts LIMIT 0, 5001')) === 'asm_database_limit_too_high');
assert($code($policy->validateRead('SELECT ID FROM wp_posts')) === 'asm_database_limit_required');

// fetch(): limit sesji obejmuje SELECT bez LIMIT, błąd bazy nie udaje pustego wyniku, nadmiar wierszy to błąd.
$db = new class {
    public string $last_error = '';
    public array $queries = array();
    public $rows = array();
    public function query(string $sql) { $this->queries[] = $sql; return 0; }
    public function get_results(string $sql, $output) { $this->queries[] = $sql; return $this->rows; }
};
$db->rows = array(array('n' => '3'));
assert($policy->fetch($db, 'SELECT COUNT(*) AS n FROM wp_posts') === array(array('n' => '3')));
assert($db->queries === array('SET SESSION sql_select_limit = ' . ($max + 1), 'SELECT COUNT(*) AS n FROM wp_posts', 'SET SESSION sql_select_limit = DEFAULT'));
$db->rows = array_fill(0, $max + 1, array('ID' => '1'));
assert($code($policy->fetch($db, 'SELECT MAX(ID), ID FROM wp_posts GROUP BY ID')) === 'asm_database_limit_too_high');
$db->rows = null;
$db->last_error = 'Table does not exist';
assert($code($policy->fetch($db, 'SELECT ID FROM wp_brak LIMIT 1')) === 'asm_database_read_failed');
$before = count($db->queries);
assert($code($policy->fetch($db, 'SELECT token_hash FROM wp_asm_mcp_connections LIMIT 1')) === 'asm_database_table_protected');
assert(count($db->queries) === $before, 'odrzucone zapytanie nie trafia do bazy');

echo "OK\n";
