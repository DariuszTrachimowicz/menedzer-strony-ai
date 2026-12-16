<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file trash-and-replace.php --user=1
// Regresje audytu 2026-12: kosz kończył się failed, a ponowienie kasowało trwale (P-01, P-02), content.replace omijał
// filtr HTML zakresów drafts i publish (A-01), verify porównywało surowe żądanie (P-06), pusty new dawał failed (P-07).
// Zmienia dane testowej instalacji (wpisy, komentarze, uprawnienie asm_full_control): nie uruchamiać na produkcji. Kod wyjścia 1 przy porażce.
if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "Tylko lokalny WordPress testowy.\n");
    exit(1);
}

use ASM\MCP\Policy;
use ASM\Operations\OperationFailure;
use ASM\Resources\CommentResource;
use ASM\Resources\ContentResource;

$failures = 0;
$check = static function (bool $ok, string $name) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $failures += $ok ? 0 : 1;
};
$code = static function (callable $call): string {
    try {
        $call();
    } catch (OperationFailure $error) {
        return $error->operationCode();
    }
    return '';
};
// Kolejność jak w silniku: podgląd, wykonanie, weryfikacja na świeżym odczycie.
$run = static function (object $resource, array $target, array $change) {
    $resource->snapshotWithChange($target, $change);
    $resource->apply($target, $change);
    clean_post_cache((int) $target['id']);
    clean_comment_cache((int) $target['id']);
    return $resource->verify($target, $change);
};

// 1. Kosz dla wpisu, strony i własnego typu wpisu.
register_post_type('asm_test_typ', array('public' => false, 'supports' => array('title', 'editor', 'comments')));
$delete = new ContentResource('delete');
foreach (array('post', 'page', 'asm_test_typ') as $type) {
    $postId = wp_insert_post(array('post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Do kosza ' . $type, 'post_content' => 'treść'));
    $commentId = wp_insert_comment(array('comment_post_ID' => $postId, 'comment_content' => 'Komentarz wpisu', 'comment_approved' => 1));
    $slug = get_post($postId)->post_name;
    $target = array('type' => 'posts', 'id' => $postId);
    $snapshot = $delete->snapshot($target);

    $check($run($delete, $target, array()) === true && get_post_status($postId) === 'trash', "$type: content.delete bez force przenosi do kosza, verified");
    $check($code(static fn () => $delete->snapshotWithChange($target, array())) === 'asm_already_trashed', "$type: ponowienie bez force odrzucone w podglądzie");
    $check($code(static fn () => $delete->apply($target, array())) === 'asm_already_trashed' && get_post($postId) !== null, "$type: ponowienie bez force nie kasuje wpisu");
    $check($code(static fn () => $delete->apply($target, array('force' => 'no'))) === 'asm_invalid_force' && get_post($postId) !== null, "$type: force \"no\" nie kasuje wpisu");

    $delete->rollback($target, $snapshot);
    clean_post_cache($postId);
    $restored = get_post($postId);
    $check($restored && $restored->post_status === 'publish' && $restored->post_name === $slug, "$type: cofnięcie z kosza przywraca status i slug");
    $check(get_post_meta($postId, '_wp_trash_meta_status', true) === '' && wp_get_comment_status($commentId) === 'approved', "$type: po cofnięciu brak meta kosza, komentarz znów zatwierdzony");

    $force = array('force' => true);
    $check($run($delete, $target, $force) === true && get_post($postId) === null, "$type: force true usuwa trwale, verified");
}

// 2. Kosz dla komentarza, także oznaczonego jako spam (wp_delete_comment kasowało spam od razu).
$postId = wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Wpis z komentarzami'));
$commentDelete = new CommentResource('delete');
foreach (array('approved' => 1, 'spam' => 'spam') as $status => $approved) {
    $commentId = wp_insert_comment(array('comment_post_ID' => $postId, 'comment_content' => 'Do kosza', 'comment_approved' => $approved));
    $target = array('type' => 'comments', 'id' => $commentId);
    $snapshot = $commentDelete->snapshot($target);

    $check($run($commentDelete, $target, array()) === true && wp_get_comment_status($commentId) === 'trash', "komentarz $status: comment.delete bez force przenosi do kosza, verified");
    $check($code(static fn () => $commentDelete->snapshotWithChange($target, array())) === 'asm_already_trashed', "komentarz $status: ponowienie bez force odrzucone w podglądzie");
    $check($code(static fn () => $commentDelete->apply($target, array())) === 'asm_already_trashed' && get_comment($commentId) !== null, "komentarz $status: ponowienie bez force nie kasuje");

    $commentDelete->rollback($target, $snapshot);
    clean_comment_cache($commentId);
    $check(wp_get_comment_status($commentId) === $status && get_comment_meta($commentId, '_wp_trash_meta_status', true) === '', "komentarz $status: cofnięcie z kosza przywraca status");

    $check($run($commentDelete, $target, array('force' => true)) === true && get_comment($commentId) === null, "komentarz $status: force true usuwa trwale, verified");
}

// 3. A-01 na prawdziwym wp_kses_post: podmiana wewnątrz znacznika odrzucona w zakresie ograniczonym.
$owner = get_current_user_id();
get_userdata($owner)->add_cap('asm_full_control');
$connection = array('scope' => 'drafts', 'owner_id' => $owner);
$link = '<p><a href="https://example.com/a">link</a></p>';
$draft = wp_insert_post(array('post_status' => 'draft', 'post_title' => 'Szkic A-01', 'post_content' => $link));
$check(get_post($draft)->post_content === $link, 'szkic testowy ma treść bez zmian (konto z unfiltered_html)');
$plan = static function (string $old, string $new) use ($draft): array {
    return array('action' => 'content.replace', 'target' => array('type' => 'posts', 'id' => $draft), 'change' => array(
        'field' => 'post_content', 'old' => $old, 'new' => $new,
        'content_hash' => hash('sha256', get_post($draft)->post_content), 'expected_occurrences' => 1,
    ));
};
$attack = Policy::plan($connection, $plan('href="https://example.com/a"', 'href="https://example.com/a" onmouseover="alert(1)"'));
$check(is_wp_error($attack) && $attack->get_error_code() === 'asm_mcp_invalid' && str_contains($attack->get_error_message(), 'Podmiana wprowadza niedozwolony kod.'), 'A-01: onmouseover wstawiony wewnątrz znacznika odrzucony');
$attack = Policy::plan($connection, $plan('https://example.com/a', 'javascript:alert(1)'));
$check(is_wp_error($attack) && $attack->get_error_code() === 'asm_mcp_invalid', 'A-01: javascript: w odnośniku odrzucone');
$attack = Policy::plan(array('scope' => 'publish', 'owner_id' => $owner), $plan('href="https://example.com/a"', 'href="https://example.com/a" onclick="x()"'));
$check(is_wp_error($attack) && $attack->get_error_code() === 'asm_mcp_invalid', 'A-01: zakres publish odrzuca tak samo');
$check(get_post($draft)->post_content === $link, 'A-01: treść szkicu bez zmian po odmowach');

$replace = new ContentResource('replace');
$target = array('type' => 'posts', 'id' => $draft);
$allowed = $plan('link', 'odnośnik');
$accepted = Policy::plan($connection, $allowed);
$check($accepted === $allowed, 'zwykła podmiana tekstu przyjęta w zakresie drafts');
$check($run($replace, $target, $allowed['change']) === true && get_post($draft)->post_content === '<p><a href="https://example.com/a">odnośnik</a></p>', 'zwykła podmiana zapisana, verified');

$dirty = wp_insert_post(array('post_status' => 'draft', 'post_title' => 'Szkic ze skryptem', 'post_content' => '<p>tekst</p><script>alert(1)</script>'));
$refused = Policy::plan($connection, array('action' => 'content.replace', 'target' => array('type' => 'posts', 'id' => $dirty), 'change' => array(
    'field' => 'post_content', 'old' => 'tekst', 'new' => 'inny tekst',
    'content_hash' => hash('sha256', get_post($dirty)->post_content), 'expected_occurrences' => 1,
)));
$check(is_wp_error($refused) && str_contains($refused->get_error_message(), 'Wpis zawiera kod, którego to połączenie nie może edytować.'), 'wpis z kodem spoza filtra: odmowa z osobnym komunikatem');

// 4. P-07: pusty new usuwa fragment i daje verified, pusty old to błąd przed zapisem.
$removal = $plan('odnośnik', '');
$check(Policy::plan($connection, $removal) === $removal, 'P-07: pusty new przyjęty w zakresie drafts');
$check($run($replace, $target, $removal['change']) === true && get_post($draft)->post_content === '<p><a href="https://example.com/a"></a></p>', 'P-07: fragment usunięty, verified');
$emptyOld = array('field' => 'post_content', 'old' => '', 'new' => 'x', 'expected_occurrences' => 1);
$before = get_post($draft)->post_content;
$check($code(static fn () => $replace->snapshotWithChange($target, $emptyOld)) === 'asm_invalid_search_value', 'P-07: pusty old odrzucony w podglądzie');
$check($code(static fn () => $replace->apply($target, $emptyOld)) === 'asm_invalid_search_value' && get_post($draft)->post_content === $before, 'P-07: pusty old nie zmienia treści');

// 5. P-06: slug, data ISO i tytuł ze spacjami po zapisie dają verified.
$update = new ContentResource('update');
$isoDate = wp_date('Y-m-d\TH:i:s', time() + 3 * DAY_IN_SECONDS);
$change = array('post_name' => 'Mój Wpis Testowy', 'post_date' => $isoDate, 'post_title' => '  Tytuł ze spacjami  ');
$verified = $run($update, $target, $change);
$post = get_post($draft);
$check($post->post_name === 'moj-wpis-testowy' && $post->post_date === str_replace('T', ' ', $isoDate) && $post->post_title === 'Tytuł ze spacjami', 'P-06: WordPress znormalizował slug, datę i tytuł');
$check($verified === true, 'P-06: zapis po normalizacji to verified');
$check($update->verify($target, array('post_name' => 'zupelnie-inny')) === false && $update->verify($target, array('post_title' => 'Inny tytuł')) === false, 'P-06: faktyczna różnica to nadal failed');
foreach ($change as $field => $value) {
    $check(ContentResource::fieldMatches($post, $field, $value), "P-06: fieldMatches dla $field (kontrola w zakresach ograniczonych)");
}
$takenSlug = 'zajety-slug-' . bin2hex(random_bytes(5));
$published = wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Zajęty slug', 'post_name' => $takenSlug));
$second = wp_insert_post(array('post_status' => 'publish', 'post_title' => 'Drugi wpis'));
$check($run($update, array('type' => 'posts', 'id' => $second), array('post_name' => $takenSlug)) === true && get_post($second)->post_name === $takenSlug . '-2', 'P-06: zajęty slug z sufiksem to verified');
$suffixed = clone get_post($second);
$suffixed->post_name = 'wolny-slug-testowy-2';
$check(! ContentResource::fieldMatches($suffixed, 'post_name', 'wolny-slug-testowy'), '2.10.1: sufiks liczbowy przy wolnym slugu to failed');
$suffixed->post_name = $takenSlug . '-9';
$check(! ContentResource::fieldMatches($suffixed, 'post_name', $takenSlug), '2.10.1: inny sufiks niż nadany przez WordPress to failed');
wp_delete_post($second, true);
wp_delete_post($published, true);

$commentUpdate = new CommentResource('update');
$commentId = wp_insert_comment(array('comment_post_ID' => $postId, 'comment_content' => 'Stara treść', 'comment_approved' => 1));
$target = array('type' => 'comments', 'id' => $commentId);
$change = array('comment_approved' => 'hold', 'comment_content' => 'Zobacz <a href="https://example.com/">stronę</a>', 'comment_author_url' => 'example.com');
$check($run($commentUpdate, $target, $change) === true && get_comment($commentId)->comment_approved === '0', 'P-06: comment.update ze statusem hold i odnośnikiem to verified');
$check($run($commentUpdate, $target, $change) === true, 'comment.update z tymi samymi wartościami to verified, nie błąd');
$check($commentUpdate->verify($target, array('comment_content' => 'Inna treść')) === false, 'comment.update: faktyczna różnica to nadal failed');
$check($code(static fn () => $commentUpdate->snapshotWithChange($target, array('content' => 'x'))) === 'asm_unsupported_field', 'comment.update: nieznane pole odrzucone w podglądzie');

// 6. content.meta bez value nie nadpisuje wartości pustym tekstem.
$meta = new ContentResource('meta');
$target = array('type' => 'posts', 'id' => $draft);
update_post_meta($draft, '_asm_test_meta', 'ważne');
$check($code(static fn () => $meta->snapshotWithChange($target, array('meta_key' => '_asm_test_meta'))) === 'asm_invalid_meta' && get_post_meta($draft, '_asm_test_meta', true) === 'ważne', 'content.meta bez value: błąd, wartość bez zmian');

exit($failures > 0 ? 1 : 0);
