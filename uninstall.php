<?php

/**
 * Odinstalowanie usuwa dane wtyczki: tabele, opcje, zadanie crona i kopie operacji tej instalacji
 * (kopie zawierają dane osobowe: konta, komentarze, wiersze bazy).
 * Dostęp AI kończy się od razu: ponowna instalacja nie wskrzesza starych połączeń ani uprawnień.
 */

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Usuwana jest inna kopia wtyczki niż ta, która właśnie działa (drugi katalog, stara paczka): dane zostają.
if (defined('ASM_PLUGIN_FILE') && (realpath(__DIR__) === false || realpath(dirname(ASM_PLUGIN_FILE)) !== realpath(__DIR__))) {
    return;
}

global $wpdb;

// Nowy identyfikator instalacji zmienia wiązanie, więc stare tokeny przestają działać. Nie usuwamy go:
// po ponownej instalacji Connections::install() może się nie uruchomić (zostaje asm_mcp_schema_version),
// a bez identyfikatora nowe logowanie OAuth kończyłoby się invalid_grant.
$asmInstallId = (string) get_option('asm_mcp_install_id', '');
update_option('asm_mcp_install_id', wp_generate_uuid4(), false);
$connections = $wpdb->prefix . 'asm_mcp_connections';
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $connections)) === $connections) {
    $wpdb->query($wpdb->prepare("UPDATE {$connections} SET revoked = 1, revoked_at = %d WHERE revoked = 0", time()));
}
$credentials = $wpdb->prefix . 'asm_mcp_oauth_credentials';
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $credentials)) === $credentials) {
    $wpdb->query("DELETE FROM {$credentials}");
}

// Uprawnienie jest nadawane pojedynczym kontom, więc zdejmujemy je każdemu, nie tylko roli.
foreach (get_users(array('capability' => 'asm_full_control', 'fields' => 'all')) as $user) {
    $user->remove_cap('asm_full_control');
}
$role = get_role('administrator');
if (is_object($role) && method_exists($role, 'remove_cap')) {
    $role->remove_cap('asm_full_control');
}

// Kopie operacji: katalogi ze znacznikiem tej instalacji, a bez znacznika (stary układ) te z własnego,
// domyślnego magazynu albo z tabeli operacji. Przy wspólnym ASM_PRIVATE_STORAGE cudze kopie zostają.
// Ścieżka jak w ASM\Plugin::privateStorage(); z WP-CLI (pusty DOCUMENT_ROOT) może wskazać inne miejsce, wtedy nic nie znika.
try {
    $asmDocumentRoot = isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== ''
        ? $_SERVER['DOCUMENT_ROOT']
        : ABSPATH;
    $asmStorageRoot = defined('ASM_PRIVATE_STORAGE')
        ? (string) ASM_PRIVATE_STORAGE
        : dirname(rtrim($asmDocumentRoot, '/\\')) . DIRECTORY_SEPARATOR . '.asm-private-' . substr(hash('sha256', home_url('/')), 0, 12);
    if (is_dir($asmStorageRoot)) {
        require_once __DIR__ . '/src/Operations/OperationFailure.php';
        require_once __DIR__ . '/src/Storage/PrivateStorage.php';
        $asmStorage = new ASM\Storage\PrivateStorage($asmStorageRoot, $asmDocumentRoot, $asmInstallId);
        $asmOperations = $wpdb->prefix . 'asm_operations';
        $asmKnown = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $asmOperations)) === $asmOperations
            ? array_flip(array_map('strval', (array) $wpdb->get_col("SELECT id FROM {$asmOperations}")))
            : array();
        foreach (array_keys($asmStorage->directories()) as $asmName) {
            $asmName = (string) $asmName;
            if ($asmStorage->owned($asmName) || ! defined('ASM_PRIVATE_STORAGE') || isset($asmKnown[(string) preg_replace('/-after$/', '', $asmName)])) {
                $asmStorage->remove($asmName);
            }
        }
        $asmStorage->removeIfEmpty();
    }
} catch (\Throwable $asmError) {
    // Niedostępny magazyn nie może zatrzymać reszty odinstalowania.
}

foreach (array('operations', 'idempotency', 'operation_steps', 'audit', 'locks', 'mcp_connections', 'mcp_operations', 'mcp_audit', 'mcp_oauth_clients', 'mcp_oauth_consents', 'mcp_oauth_credentials', 'mcp_oauth_limits') as $asmTable) {
    $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}asm_{$asmTable}`");
}

wp_clear_scheduled_hook('asm_mcp_cleanup');
delete_site_transient('asm_update_release');
// asm_mcp_install_id zostaje (nowa wartość wyżej). Bez wersji schematu ponowna instalacja odtworzy tabele.
foreach (array('asm_schema_version', 'asm_migrated_to', 'asm_mcp_schema_version', 'asm_mcp_discovery', 'asm_v1_compat_until', 'asm_key_hash', 'asm_uninstalled_at') as $asmOption) {
    delete_option($asmOption);
}
// delete_option czyści też trwałą pamięć podręczną opcji.
foreach (array('asm_mcp_cimd_ok_', '_transient_asm_mcp_', '_transient_timeout_asm_mcp_', '_transient_asm_staged_', '_transient_timeout_asm_staged_') as $asmPrefix) {
    foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($asmPrefix) . '%')) as $name) {
        delete_option($name);
    }
}
