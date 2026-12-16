<?php
// Tylko lokalny WordPress testowy. Uruchom przez wp eval-file z --user=1.
use ASM\Operations\Operation;
use ASM\Operations\OperationEngine;
use ASM\Operations\OperationFailure;
use ASM\Operations\OperationRegistry;
use ASM\Resources\ContentResource;
use ASM\Storage\OperationStore;

if (wp_get_environment_type() !== 'local') {
    exit(2);
}
global $wpdb;
$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failures += (int) ! $ok;
};
$rejected = static function (callable $call): bool {
    try {
        $call();
    } catch (OperationFailure $e) {
        return $e->operationCode() === 'asm_invalid_schedule';
    }
    return false;
};
$draft = static fn(string $text) => wp_insert_post(array(
    'post_title' => wp_generate_uuid4(), 'post_content' => $text, 'post_status' => 'draft',
), true);
$registry = new OperationRegistry();
$store = new OperationStore($wpdb);
$registry->register('content.replace', new ContentResource('replace'));
$engine = new OperationEngine($registry, $store);
$published = 0;
$onPublish = static function () use (&$published): void { ++$published; };
add_action('publish_post', $onPublish);
foreach (array('create', 'update') as $mode) {
    $resource = new ContentResource($mode);
    $target = array('type' => 'posts');
    if ($mode === 'update') {
        $target['id'] = $draft('Przed zmianą');
    }
    $plan = array('post_status' => 'future', 'post_title' => wp_generate_uuid4());
    foreach (array(null, -60, 30, 59) as $offset) {
        $change = $plan;
        if ($offset !== null) {
            $change['post_date'] = wp_date('Y-m-d H:i:s', time() + $offset);
        }
        $label = $mode . ' ' . ($offset ?? 'bez daty');
        $check($rejected(fn() => $resource->snapshotWithChange($target, $change)), 'podgląd odrzucony: ' . $label);
        $check($rejected(fn() => $resource->apply($target, $change)), 'zapis odrzucony: ' . $label);
    }
    $change = $plan + array('post_date' => wp_date('Y-m-d H:i:s', time() + HOUR_IN_SECONDS));
    $resource->snapshotWithChange($target, $change);
    $result = $resource->apply($target, $change);
    $saved = $result['target'] ?? $target;
    $check(get_post_status($saved['id']) === 'future' && $resource->verify($saved, $change) === true, $mode . ': poprawny termin');
    $sample = get_post($saved['id']);
    $sample->post_status = 'publish';
    $check(! ContentResource::fieldMatches($sample, 'post_status', 'future'), 'przedwczesna publikacja nie jest planowaniem');
}
// Termin minął po podglądzie lub wtyczka zmieniła status tuż przed SQL.
$target = array('type' => 'posts', 'id' => $draft('Próba graniczna'));
$resource = new ContentResource('update');
$valid = array('post_status' => 'future', 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() + HOUR_IN_SECONDS));
$resource->snapshotWithChange($target, $valid);
$invalid = $valid + array('post_date' => wp_date('Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS));
$check($rejected(fn() => $resource->apply($target, $invalid)), 'sprzeczne daty lokalna i UTC');
$forcePublish = static function (array $data): array {
    $data['post_status'] = 'publish';
    return $data;
};
add_filter('wp_insert_post_data', $forcePublish, 99);
try {
    $check($rejected(fn() => $resource->apply($target, $valid)) && get_post_status($target['id']) === 'draft',
        'zmiana statusu podczas zapisu nie publikuje szkicu');
} finally {
    remove_filter('wp_insert_post_data', $forcePublish, 99);
}
$resource->apply($target, $valid);
$check(get_post_status($target['id']) === 'future' && get_post($target['id'])->post_date === get_date_from_gmt($valid['post_date_gmt']),
    'termin podany w UTC ma poprawną datę lokalną');
remove_action('publish_post', $onPublish);
$check($published === 0, 'brak zdarzeń natychmiastowej publikacji');

foreach (array(
    array('A B', 'A', 'B', false, 'failed'),
    array('A B', 'A', 'B', true, 'verified'),
    array('aabb', 'ab', '', true, 'verified'),
    array('aabb', 'ab', '', false, 'failed'),
) as [$text, $old, $new, $write, $expected]) {
    $target = array('type' => 'posts', 'id' => $draft($text));
    $change = array('field' => 'content', 'old' => $old, 'new' => $new, 'expected_occurrences' => 1);
    $op = $engine->preview(array('action' => 'content.replace', 'target' => $target, 'change' => $change), get_current_user_id(), true);
    $op->setStatus('executing');
    $state = $op->toArray();
    $state['status_at'] = time() - OperationEngine::STALE_EXECUTING_SECONDS - 1;
    $store->save(Operation::fromArray($state));
    if ($write) {
        (new ContentResource('replace'))->apply($target, $change);
    }
    $before = get_post($target['id'])->post_content;
    $checked = $engine->reconcile($op->id());
    $check($checked->status() === $expected && get_post($target['id'])->post_content === $before,
        'przerwanie ' . ($write ? 'po' : 'przed') . ' zapisie ' . $text . ' → ' . $expected);
}
$check((new ContentResource('replace'))->verify($target, $change) === null, 'bez dowodu wynik pozostaje nieznany');
$update = new ContentResource('update');
foreach (array('oferta-1', 'oferta-2', 'oferta-09') as $slug) {
    wp_update_post(array('ID' => $target['id'], 'post_name' => $slug));
    $check($update->verify($target, array('post_name' => 'oferta')) === false, 'szkic nie otrzymuje sufiksu ' . $slug);
}
foreach (array('oferta-0', 'oferta-1', 'oferta-02', 'oferta-10') as $slug) {
    $id = wp_insert_post(array('post_title' => wp_generate_uuid4(), 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug));
    $result = $update->verify(array('id' => $id), array('post_name' => 'oferta'));
    $check($result === ($slug === 'oferta-10' ? null : false), 'adres opublikowanej strony ' . $slug);
    wp_delete_post($id, true);
}
exit($failures ? 1 : 0);
