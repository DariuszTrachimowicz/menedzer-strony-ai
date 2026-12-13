<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file database-storage-search.php
// Sprawdza poprawki audytu z 13.12.2026 (baza, magazyn, wyszukiwarka) na prawdziwym WordPressie. Kod wyjścia 1 przy porażce.
// Zmienia dane testowej instalacji (wpisy, opcje, tabela testowa, audyt): nie uruchamiać na produkcji.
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
global $wpdb;
$storageRoot = sys_get_temp_dir() . '/asm-test-storage-' . bin2hex(random_bytes(4));
$storage = new ASM\Storage\PrivateStorage($storageRoot, ABSPATH);
$policy = new ASM\Database\QueryPolicy(DB_NAME);
$database = static fn(): ASM\Resources\DatabaseResource => new ASM\Resources\DatabaseResource($wpdb, $policy, $storage);
$execute = static function (array $change) use ($database): ?bool {
    $resource = $database();
    $target = array('type' => 'database', '_operation_id' => 'test-' . bin2hex(random_bytes(4)));
    $resource->snapshotWithChange($target, $change);
    $resource->apply($target, $change);
    return $resource->verify($target, $change);
};
$backup = array('backup_query' => 'SELECT 1 LIMIT 1', 'rollback_sql' => array("OPTIMIZE TABLE {$wpdb->options}"));

// 1. database.execute nie sięga do kont ani do tabel wtyczki.
$adminId = (int) get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'))[0];
$passBefore = (string) get_userdata($adminId)->user_pass;
$capsBefore = get_user_meta($adminId, $wpdb->prefix . 'capabilities', true);
$auditBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}asm_audit");
$forbidden = array(
    'UPDATE users (hasło)' => "UPDATE {$wpdb->users} SET user_pass = 'x' WHERE ID = {$adminId}",
    'UPDATE `users` z nazwą bazy' => 'UPDATE `' . DB_NAME . "`.`{$wpdb->users}` SET user_email = 'obcy@example.test' WHERE ID = {$adminId}",
    'UPDATE usermeta (uprawnienia)' => "UPDATE {$wpdb->usermeta} SET meta_value = 'a:1:{s:13:\"administrator\";b:1;}' WHERE meta_key = '{$wpdb->prefix}capabilities'",
    'INSERT do usermeta' => "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) VALUES ({$adminId}, 'asm_full_control', '1')",
    'UPDATE połączeń (termin)' => "UPDATE {$wpdb->prefix}asm_mcp_connections SET expires_at = 0",
    'INSERT połączenia z SELECT' => "INSERT INTO {$wpdb->prefix}asm_mcp_connections (id) SELECT id FROM {$wpdb->prefix}asm_mcp_connections",
    'DELETE audytu' => "DELETE FROM {$wpdb->prefix}asm_audit",
    'DELETE audytu MCP wielkimi literami' => 'DELETE FROM ' . strtoupper($wpdb->prefix . 'asm_mcp_audit'),
    'TRUNCATE operacji' => "TRUNCATE TABLE {$wpdb->prefix}asm_operations",
    'zapis opcji z podzapytaniem do users' => "UPDATE {$wpdb->options} SET option_value = (SELECT user_pass FROM {$wpdb->users} WHERE ID = {$adminId}) WHERE option_name = 'asm_test_sql'",
);
foreach ($forbidden as $name => $sql) {
    $check($fails(static fn() => $execute(array('sql' => $sql) + $backup), 'asm_database_table_protected'), 'odmowa: ' . $name);
}
clean_user_cache($adminId);
$check(
    (string) get_userdata($adminId)->user_pass === $passBefore
        && get_user_meta($adminId, $wpdb->prefix . 'capabilities', true) === $capsBefore
        && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}asm_audit") === $auditBefore,
    'konto administratora i dziennik bez zmian po odmowach'
);
$check($fails(static fn() => $execute(array('sql' => "UPDATE {$wpdb->options} SET option_value = 'x' WHERE option_name = 'asm_test_sql'", 'backup_query' => "SELECT token_hash FROM {$wpdb->prefix}asm_mcp_connections LIMIT 5", 'rollback_sql' => $backup['rollback_sql'])), 'asm_database_table_protected'), 'odmowa odczytu tabeli połączeń w backup_query');
$check($policy->validateRead("SELECT ID, user_login FROM {$wpdb->users} LIMIT 5") === true, 'odczyt users jak dotąd');

// 2. Zwykły zapis działa, a zapis bez skutku nie jest potwierdzany.
update_option('asm_test_sql', 'stara', false);
$change = array(
    'sql' => "UPDATE {$wpdb->options} SET option_value = 'nowa' WHERE option_name = 'asm_test_sql' LIMIT 1",
    'backup_query' => "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name = 'asm_test_sql' LIMIT 1",
    'rollback_sql' => array("UPDATE {$wpdb->options} SET option_value = 'stara' WHERE option_name = 'asm_test_sql' LIMIT 1"),
);
$resource = $database();
$target = array('type' => 'database', '_operation_id' => 'test-update');
$snapshot = $resource->snapshotWithChange($target, $change);
$resource->apply($target, $change);
$check($resource->verify($target, $change) === true && $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'asm_test_sql'") === 'nowa', 'UPDATE wp_options z LIMIT: wykonany i potwierdzony');
$resource->rollback($target, $snapshot);
$check($resource->verifyRollback($target, $snapshot) === true && $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'asm_test_sql'") === 'stara', 'cofnięcie UPDATE przywraca wartość');
$miss = array('sql' => "UPDATE {$wpdb->options} SET option_value = 'x' WHERE option_name = 'asm_test_nie_ma_takiej'") + $backup;
$check($execute($miss) === false, 'UPDATE bez trafionego wiersza: weryfikacja false');
$check($execute($miss + array('verification_query' => 'SELECT 1 LIMIT 1')) === false, 'samo verification_query bez skrótu nie potwierdza pustego zapisu');
$check($execute($miss + array('expected_affected_rows' => 0)) === true, 'zadeklarowane zero wierszy: weryfikacja true');
$check($fails(static fn() => $execute(array('sql' => $change['sql'], 'backup_query' => "SELECT * FROM {$wpdb->prefix}asm_test_brak LIMIT 1", 'rollback_sql' => $change['rollback_sql'])), 'asm_database_read_failed'), 'błąd odczytu kopii zatrzymuje operację');
$check($fails(static fn() => $execute(array('sql' => $change['sql'], 'backup_query' => "SELECT option_name FROM {$wpdb->options} LIMIT 100000000", 'rollback_sql' => $change['rollback_sql'])), 'asm_database_limit_too_high'), 'LIMIT ponad granicę odrzucony');
$manyRows = $policy->fetch($wpdb, "SELECT COUNT(*) AS n FROM {$wpdb->options}");
$check(is_array($manyRows) && (int) $manyRows[0]['n'] > 0 && (int) $wpdb->get_var('SELECT @@SESSION.sql_select_limit = @@GLOBAL.sql_select_limit') === 1, 'odczyt z limitem sesji działa i limit wraca do domyślnego');

// 3. DROP i TRUNCATE: kopię robi wtyczka i da się z niej odtworzyć tabelę.
$table = $wpdb->prefix . 'asmtest_kopia';
$wpdb->query("DROP TABLE IF EXISTS `{$table}`");
$wpdb->query("CREATE TABLE `{$table}` (id bigint unsigned NOT NULL AUTO_INCREMENT, nazwa varchar(100) NOT NULL, uwagi text NULL, PRIMARY KEY (id))");
$wpdb->insert($table, array('nazwa' => 'Zażółć gęślą jaźń', 'uwagi' => null));
$wpdb->insert($table, array('nazwa' => "cudzysłów ' i ukośnik \\", 'uwagi' => 'x'));
$rowsBefore = $wpdb->get_results("SELECT * FROM `{$table}` ORDER BY id", ARRAY_A);
foreach (array('TRUNCATE' => "TRUNCATE TABLE `{$table}`", 'DROP' => "DROP TABLE {$table}") as $kind => $sql) {
    $resource = $database();
    $target = array('type' => 'database', '_operation_id' => 'test-' . strtolower($kind));
    // Fikcyjna kopia od wołającego (jak w audycie) nie ma znaczenia: liczy się kopia wtyczki.
    $change = array('sql' => $sql) + $backup;
    $snapshot = $resource->snapshotWithChange($target, $change);
    $resource->apply($target, $change);
    $gone = $kind === 'DROP' ? $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === null : (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`") === 0;
    $resource->rollback($target, $snapshot);
    $check($gone && $snapshot['rows_count'] === 2 && $resource->verifyRollback($target, $snapshot) === true && $wpdb->get_results("SELECT * FROM `{$table}` ORDER BY id", ARRAY_A) === $rowsBefore, $kind . ': tabela odtworzona z kopii wtyczki co do wiersza');
}
$check($fails(static fn() => $execute(array('sql' => "DROP TABLE {$table}, {$wpdb->prefix}asmtest_inna") + $backup), 'asm_database_backup_required'), 'DROP wielu tabel naraz odrzucony');
$check($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table, 'odrzucony DROP nie usunął tabeli');
$wpdb->query("DROP TABLE IF EXISTS `{$table}`");

// 4. Wyszukiwanie znajduje frazę w starym wpisie mimo ponad 1000 nowszych wpisów i rewizji, a nadmiar zgłasza.
$phrase = 'tel-' . bin2hex(random_bytes(6));
$oldId = (int) wp_insert_post(array('post_title' => 'Stary wpis z telefonem', 'post_content' => "Zadzwoń pod numer {$phrase} w mieście ŁÓDŹ", 'post_status' => 'publish'));
wp_insert_post(array('post_title' => 'Rewizja', 'post_content' => $phrase, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $oldId));
wp_insert_post(array('post_title' => 'Automatyczny szkic', 'post_content' => $phrase, 'post_status' => 'auto-draft'));
$now = current_time('mysql');
for ($i = 0; $i < 1100; $i++) {
    $wpdb->insert($wpdb->posts, array('post_title' => 'Wypełniacz ' . $i, 'post_content' => 'bez frazy', 'post_status' => 'publish', 'post_type' => $i % 2 ? 'post' : 'revision', 'post_date' => $now, 'post_date_gmt' => $now, 'post_modified' => $now, 'post_modified_gmt' => $now, 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => ''));
}
$search = new ASM\Search\SearchService(array('content' => new ASM\Search\WordPressSearchSource('content'), 'meta' => new ASM\Search\WordPressSearchSource('meta'), 'options' => new ASM\Search\WordPressSearchSource('options')));
$found = $search->search(array('content'), $phrase, array());
$check(count($found) === 1 && $found[0]['resource_id'] === (string) $oldId && $found[0]['path'] === 'post_content', 'fraza znaleziona w wpisie starszym niż 1000 nowszych, bez rewizji i automatycznego szkicu');
$check(array_keys($found[0]) === array('resource_type', 'resource_id', 'path', 'context', 'occurrences', 'content_hash', 'redacted'), 'kształt wyniku bez zmian');
$check(count($search->search(array('content'), 'łódź', array('limit' => 1000))) >= 1, 'polskie znaki: „łódź” znajduje „ŁÓDŹ”');
$twoMore = array(
    (int) wp_insert_post(array('post_title' => 'Drugi wpis z telefonem', 'post_content' => $phrase, 'post_status' => 'publish')),
    (int) wp_insert_post(array('post_title' => 'Trzeci wpis z telefonem', 'post_content' => $phrase, 'post_status' => 'publish')),
);
$page1 = $search->search(array('content'), $phrase, array('limit' => 2));
$page2 = $search->search(array('content'), $phrase, array('limit' => 2, 'offset' => 2));
$check(count($page1) === 3 && $page1[0]['resource_type'] === 'search_truncated' && $page1[0]['truncated'] === true, 'więcej wyników niż limit: jawny wiersz obcięcia');
$check(count($page2) === 1 && $page2[0]['resource_id'] === (string) $oldId, 'kolejna strona (offset) oddaje resztę bez znacznika obcięcia');
update_post_meta($oldId, '_asm_test_telefon', $phrase);
update_option('asm_test_telefon', array('stopka' => $phrase), false);
$check(count($search->search(array('meta'), $phrase, array())) === 1 && count($search->search(array('options'), $phrase, array())) === 1, 'fraza znaleziona w meta i w opcji');

// 5. Sprzątanie usuwa wpisy audytu starsze niż 30 dni, świeże zostają; pliki ochronne magazynu istnieją.
$marker = 'test.' . bin2hex(random_bytes(4));
foreach (array('stary' => time() - 31 * 86400, 'swiezy' => time() - 29 * 86400) as $name => $when) {
    $wpdb->insert($wpdb->prefix . 'asm_audit', array('operation_id' => wp_generate_uuid4(), 'event_name' => $marker . '.' . $name, 'actor_id' => 1, 'metadata' => '{}', 'created_at' => gmdate('Y-m-d H:i:s', $when)));
}
ASM\Storage\Retention::run($wpdb, $storage);
$left = $wpdb->get_col($wpdb->prepare("SELECT event_name FROM {$wpdb->prefix}asm_audit WHERE event_name LIKE %s", $wpdb->esc_like($marker) . '%'));
$check($left === array($marker . '.swiezy'), 'audyt: wpis sprzed 31 dni usunięty, sprzed 29 dni zostaje');
$check(is_file($storageRoot . '/.htaccess') && is_file($storageRoot . '/index.php') && is_file($storageRoot . '/web.config'), 'magazyn ma pliki ochronne');
$check(wp_next_scheduled('asm_mcp_cleanup') !== false, 'zadanie sprzątania jest zaplanowane');

// Porządki po teście.
$wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_title LIKE 'Wypełniacz %' AND post_content = 'bez frazy'");
foreach (array_merge(array($oldId), $twoMore) as $id) {
    wp_delete_post($id, true);
}
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_content = %s", $phrase));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}asm_audit WHERE event_name LIKE %s", $wpdb->esc_like($marker) . '%'));
delete_option('asm_test_sql');
delete_option('asm_test_telefon');

echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: {$failures}\n";
exit($failures === 0 ? 0 : 1);
