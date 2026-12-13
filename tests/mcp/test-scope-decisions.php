<?php
// Uruchom: php -d zend.assertions=1 tests/mcp/test-scope-decisions.php
// Decyzje o dostępie (J-04): które narzędzia i akcje przechodzą dla każdego zakresu połączenia, a które nie.
declare(strict_types=1);
require __DIR__ . '/stubs.php';

use ASM\Auth\CapabilityMap;
use ASM\MCP\NativeBridge;
use ASM\MCP\Policy;
use ASM\MCP\Tools;

$owner = ['manage_options', 'asm_full_control', 'edit_posts', 'publish_posts', 'edit_post', 'read_post'];
$GLOBALS['caps'] = $owner;
$GLOBALS['posts'] = [1 => fake_post(1, 'draft'), 2 => fake_post(2, 'publish')];
$c = static fn(string $scope): array => ['id' => 'c1', 'owner_id' => 7, 'scope' => $scope];
$names = static fn(string $scope): array => array_column(Tools::schemas($c($scope)), 'name');
$code = static fn($result): string => is_wp_error($result) ? $result->get_error_code() : 'ok';

// Narzędzia widoczne dla zakresu.
$read = ['wp_site_status', 'wp_resource_list', 'wp_resource_get', 'wp_search', 'wp_logs'];
$operations = ['wp_operation_preview', 'wp_operation_execute', 'wp_operation_status', 'wp_operation_rollback'];
assert($names('publicread') === $read);
assert($names('drafts') === array_merge($read, $operations) && $names('publish') === $names('drafts'));
foreach (['wp_inventory', 'wp_capabilities', 'wp_media_stage'] as $native) {
    assert(in_array($native, $names('full'), true) && ! in_array($native, $names('drafts'), true) && ! in_array($native, $names('publish'), true), $native);
}
// Zakresy treści nie widzą akcji plików, bazy ani wtyczek nawet w schemacie.
foreach (['drafts', 'publish'] as $scope) {
    $preview = array_column(Tools::schemas($c($scope)), null, 'name')['wp_operation_preview'];
    assert($preview['inputSchema']['properties']->action['enum'] === ['content.create', 'content.update', 'content.replace'], $scope);
}
// Wywołanie narzędzia spoza zakresu jest odmową, nie próbą wykonania.
foreach (['wp_operation_preview', 'wp_operation_execute', 'wp_operation_rollback', 'wp_inventory', 'wp_media_stage'] as $tool) {
    assert($code(Tools::call($c('publicread'), $tool, [])) === 'asm_mcp_forbidden', $tool);
}
assert($code(Tools::call($c('drafts'), 'wp_media_stage', ['url' => 'https://example.test/a.png'])) === 'asm_mcp_forbidden');

// Policy::plan: zakres x akcja.
$plan = static fn(string $scope, string $action, array $target, array $change) => $code(Policy::plan($c($scope), ['action' => $action, 'target' => $target, 'change' => $change]));
$draft = ['post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'T'];
$cases = [
    // zakres, akcja, target, change, oczekiwany wynik
    ['publicread', 'content.create', ['type' => 'posts'], $draft, 'asm_mcp_forbidden'],
    ['publicread', 'content.update', ['type' => 'posts', 'id' => 1], ['post_title' => 'X'], 'asm_mcp_forbidden'],
    ['drafts', 'content.create', ['type' => 'posts'], $draft, 'ok'],
    ['drafts', 'content.create', ['type' => 'posts'], ['post_status' => 'publish'] + $draft, 'asm_mcp_forbidden'],
    ['drafts', 'content.update', ['type' => 'posts', 'id' => 1], ['post_title' => 'X'], 'ok'],
    ['drafts', 'content.update', ['type' => 'posts', 'id' => 1], ['post_status' => 'publish'], 'asm_mcp_forbidden'],
    ['drafts', 'content.update', ['type' => 'posts', 'id' => 2], ['post_title' => 'X'], 'asm_mcp_forbidden'],
    ['drafts', 'content.update', ['type' => 'posts', 'id' => 1], ['post_date' => '2027-01-01 10:00:00'], 'asm_mcp_invalid'],
    ['publish', 'content.create', ['type' => 'posts'], ['post_status' => 'publish'] + $draft, 'ok'],
    ['publish', 'content.update', ['type' => 'posts', 'id' => 2], ['post_title' => 'X'], 'ok'],
    ['publish', 'content.update', ['type' => 'posts', 'id' => 404], ['post_title' => 'X'], 'asm_mcp_forbidden'],
    ['publish', 'content.update', ['type' => 'posts', 'id' => 2], ['post_author' => '1'], 'asm_mcp_invalid'],
    ['publish', 'content.update', ['type' => 'pages', 'id' => 2], ['post_title' => 'X'], 'asm_mcp_invalid'],
];
// Akcje zakresu pełnego nigdy nie przechodzą przez politykę zakresów treści.
foreach (['content.delete', 'content.meta', 'file.write', 'database.execute', 'plugin.install', 'user.create', 'option.update'] as $action) {
    foreach (['drafts', 'publish'] as $scope) { $cases[] = [$scope, $action, ['type' => 'posts', 'id' => 1], ['post_title' => 'X'], 'asm_mcp_invalid']; }
}
foreach ($cases as $i => [$scope, $action, $target, $change, $expected]) {
    $got = $plan($scope, $action, $target, $change);
    assert($got === $expected, "przypadek $i: $scope $action -> $got, oczekiwano $expected");
}
// Właściciel bez asm_full_control albo bez manage_options nie zapisuje w żadnym zakresie.
foreach (['asm_full_control', 'manage_options'] as $missing) {
    $GLOBALS['caps'] = array_values(array_diff($owner, [$missing]));
    foreach (['drafts', 'publish'] as $scope) { assert($plan($scope, 'content.create', ['type' => 'posts'], $draft) === 'asm_mcp_forbidden', "$scope bez $missing"); }
}
// Odczyt: publicread widzi tylko opublikowane, a wpis z hasłem nikt.
$GLOBALS['caps'] = $owner;
assert(Policy::readable($c('publicread'), $GLOBALS['posts'][2]) && ! Policy::readable($c('publicread'), $GLOBALS['posts'][1]) && Policy::readable($c('drafts'), $GLOBALS['posts'][1]));
$locked = fake_post(3, 'publish'); $locked->post_password = 'x';
assert(! Policy::readable($c('publish'), $locked));

// CapabilityMap: każda akcja mostu ma niepustą listę uprawnień i typ zasobu, a najgroźniejsze wymagają asm_full_control.
$actions = (new ReflectionClassConstant(NativeBridge::class, 'ACTIONS'))->getValue();
$types = (new ReflectionClassConstant(NativeBridge::class, 'TYPES'))->getValue();
foreach ($actions as $action => $key) { assert(CapabilityMap::forAction($key) !== [], "$action -> $key bez uprawnień"); }
foreach (['file.create', 'file.write', 'file.patch', 'file.move', 'file.delete', 'database.execute'] as $action) {
    $caps = CapabilityMap::forAction($actions[$action]);
    assert(in_array('asm_full_control', $caps, true) && in_array('manage_options', $caps, true), $action);
}
assert(CapabilityMap::forAction('nie.ma') === [] && CapabilityMap::forAction('') === []);
// Każda akcja zarejestrowana w silniku jest w moście (albo jest starą akcją taksonomii spoza MCP) i odwrotnie.
$source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Plugin.php');
preg_match_all("~register\('([a-z_.]+[a-z])'\s*,~", $source, $m);
$registered = array_diff($m[1], ['term.create', 'post.category.move', 'post.tags.append', 'post.tags.remove']);
foreach ($registered as $action) { assert(isset($actions[$action]), "akcja silnika bez wpisu w moście: $action"); }
foreach (array_keys($actions) as $action) { assert(in_array($action, $registered, true) || preg_match('~^(plugin|theme)\.~', $action) === 1, "akcja mostu bez rejestracji: $action"); }
// Odmowa w authorize, gdy operator nie ma uprawnienia akcji.
$authorize = new ReflectionMethod(NativeBridge::class, 'authorize');
$GLOBALS['caps'] = ['manage_options'];
assert($code($authorize->invoke(null, 'file.write', ['type' => 'files'], [])) === 'asm_mcp_forbidden');
assert($code($authorize->invoke(null, 'option.update', ['type' => 'options', 'id' => 'x'], [])) === 'ok');
assert($code($authorize->invoke(null, 'plugin.install', ['type' => 'plugins'], [])) === 'asm_mcp_forbidden');
assert($code($authorize->invoke(null, 'nie.ma', [], [])) === 'asm_mcp_invalid');
assert(count($types) === count(array_unique($types)));
echo "OK\n";
