<?php
// Atrapy WordPressa dla testów punktu MCP bez WordPressa. Plik pomocniczy: tests/run.sh go nie uruchamia.
// Stan sterowany z testu: $GLOBALS['caps'] (uprawnienia właściciela), $GLOBALS['posts'] (wpisy), $GLOBALS['rest'] (odpowiedź natywnego API).
declare(strict_types=1);
namespace ASM\MCP {
    // Połączenia i OAuth wymagają bazy: tu tylko to, czego używają Endpoint, Tools i NativeBridge.
    final class Connections {
        public static function authenticate(string $authorization, bool $count) { return $GLOBALS['connection'] ?? new \WP_Error('asm_mcp_auth', 'auth', ['status' => 401]); }
        public static function recheck(array $c) { return $c; }
        public static function used(array $c, bool $status): bool { return true; }
        public static function audit(array $c, string $tool, string $result, string $operation = ''): bool { $GLOBALS['audit'][] = [$tool, $result]; return true; }
        public static function lockName(string $id): string { return 'lock-' . $id; }
        public static function table(string $name): string { return 'wp_asm_mcp_' . $name; }
        public static function logs(array $c, int $limit): array { return []; }
    }
    final class OAuthGrant { public static function authenticate(string $a, bool $count) { return Connections::authenticate($a, $count); } }
    final class OAuthDiscovery { public static function resourceMetadataUrl(): string { return 'https://example.test/.well-known/oauth-protected-resource'; } }
}
namespace {
    if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
    define('ASM_VERSION', '0.0.0-test');
    define('ABSPATH', sys_get_temp_dir() . '/');
    final class WP_Error {
        public function __construct(private string $code = '', private string $message = '', private $data = []) {}
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
    final class WP_REST_Response {
        public array $headers = [];
        public function __construct(public $data = null, public int $status = 200) {}
        public function header($k, $v) { $this->headers[$k] = $v; }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
        public function is_error() { return $this->status >= 400; }
    }
    final class WP_REST_Request {
        public array $headers = []; public array $query = []; public string $body = '';
        public function __construct(public string $method = 'POST', public string $route = '/asm-mcp/v1/mcp') {}
        public function get_route() { return $this->route; }
        public function get_method() { return $this->method; }
        public function get_body() { return $this->body; }
        public function set_body($b) { $this->body = (string) $b; }
        public function get_header($k) { return $this->headers[$k] ?? null; }
        public function set_header($k, $v) { $this->headers[$k] = $v; }
        public function get_query_params() { return $this->query; }
        public function set_query_params($q) { $this->query = $q; }
    }
    final class FakeWpdb {
        public string $last_error = '';
        public function suppress_errors($v = true) { return false; }
        public function prepare($sql, ...$args) { return $sql; }
        public function get_var($sql) { return '1'; }
    }
    $GLOBALS['wpdb'] = new FakeWpdb();
    $GLOBALS['caps'] = []; $GLOBALS['posts'] = []; $GLOBALS['audit'] = [];
    $_SERVER['HTTP_HOST'] = 'example.test';
    function is_wp_error($v) { return $v instanceof WP_Error; }
    function wp_parse_url($url, $component = -1) { return parse_url((string) $url, $component); }
    function home_url($path = '') { return 'https://example.test' . $path; }
    function is_ssl() { return true; }
    function wp_get_environment_type() { return 'production'; }
    function trailingslashit($v) { return rtrim((string) $v, '/') . '/'; }
    function get_bloginfo($k = '') { return 'Strona testowa'; }
    function get_site_icon_url($size = 512) { return ''; }
    function wp_specialchars_decode($v, $flags = 0) { return $v; }
    function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
    function get_current_user_id() { return $GLOBALS['user'] ?? 0; }
    function wp_set_current_user($id) { $GLOBALS['user'] = (int) $id; }
    function user_can($user, $cap, ...$args) { return in_array($cap, $GLOBALS['caps'], true); }
    function current_user_can($cap, ...$args) { return in_array($cap, $GLOBALS['caps'], true); }
    function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
    function clean_post_cache($id) {}
    function get_permalink($id) { return 'https://example.test/?p=' . $id; }
    function wp_kses_post($v) { return $v; }
    function wp_timezone_string() { return 'UTC'; }
    function get_post_type_object($type) {
        return (object) ['cap' => (object) ['create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts', 'edit_posts' => 'edit_posts']];
    }
    function rest_do_request($request) { $GLOBALS['rest_request'] = $request; return new WP_REST_Response(['data' => $GLOBALS['rest']], 200); }
    function fake_post(int $id, string $status, string $content = 'Treść'): object {
        return (object) ['ID' => $id, 'post_type' => 'post', 'post_status' => $status, 'post_password' => '', 'post_title' => 'Tytuł', 'post_content' => $content, 'post_excerpt' => '', 'post_name' => 'tytul', 'post_modified_gmt' => '2026-12-13 10:00:00', 'post_parent' => 0, 'post_mime_type' => ''];
    }
    /** Jedno żądanie JSON-RPC przez prawdziwy Endpoint::handle. Zwraca pole result albo całą odpowiedź przy błędzie. */
    function mcp(string $method, ?array $params = null) {
        $r = new WP_REST_Request();
        $r->headers = ['authorization' => 'Bearer test', 'content-type' => 'application/json', 'accept' => 'application/json, text/event-stream'];
        $r->body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method] + ($params === null ? [] : ['params' => (object) $params]));
        $data = ASM\MCP\Endpoint::handle($r)->get_data();
        return $data['result'] ?? $data;
    }
    $src = dirname(__DIR__, 2) . '/src/';
    foreach (['MCP/Policy.php', 'MCP/Tools.php', 'MCP/NativeBridge.php', 'MCP/Endpoint.php', 'MCP/Operations.php', 'Auth/CapabilityMap.php', 'Operations/Operation.php', 'Operations/OperationFailure.php', 'Operations/OperationEngine.php'] as $file) { require $src . $file; }
}
