<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file schedule-and-terms.php --user=1
// Regresje 2.9.5: planowanie szkicu publikowało go od razu, kategorii i tagów nie dało się podać we wpisie.
// Zmienia dane testowej instalacji: nie uruchamiać na produkcji. Kod wyjścia 1 przy porażce.
if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "Tylko lokalny WordPress testowy.\n");
    exit(1);
}

use ASM\Resources\ContentResource;
use ASM\Operations\OperationFailure;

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
$run = static function (string $mode, array $target, array $change): array {
    $resource = new ContentResource($mode);
    $resource->snapshotWithChange($target, $change);
    $result = $resource->apply($target, $change);
    $target = array_merge($target, (array) ($result['target'] ?? array()));
    clean_post_cache((int) $target['id']);
    return array($target, $resource->verify($target, $change));
};
$termIds = static function (int $postId, string $taxonomy): array {
    $ids = array_map('intval', wp_get_object_terms($postId, $taxonomy, array('fields' => 'ids')));
    sort($ids);
    return $ids;
};
$future = wp_date('Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS);
$existingTag = (int) wp_insert_term('Istniejący tag ' . wp_generate_password(6, false), 'post_tag')['term_id'];

// 1. Szkic z kategorią i tagami w jednej operacji.
$change = array(
    'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Test terminów',
    'terms' => array('category' => array('Kategoria testowa'), 'post_tag' => array('nowy tag', $existingTag)),
);
[$target, $verified] = $run('create', array('type' => 'posts'), $change);
$postId = (int) $target['id'];
$category = get_term_by('name', 'Kategoria testowa', 'category');
$newTag = get_term_by('name', 'nowy tag', 'post_tag');
$expectedTags = array($existingTag, (int) $newTag->term_id);
sort($expectedTags);
$check($verified === true, 'content.create z terms: verified');
$check($category && $termIds($postId, 'category') === array((int) $category->term_id), 'kategoria utworzona po nazwie i przypisana');
$check($termIds($postId, 'post_tag') === $expectedTags, 'tag po nazwie i tag po identyfikatorze przypisane');

// 2. Data szkicu zostaje szkicem z tą datą.
[, $verified] = $run('update', $target, array('post_date' => $future));
$post = get_post($postId);
$check($verified === true && $post->post_status === 'draft' && $post->post_date === $future, 'post_date na szkicu zapisany, szkic zostaje szkicem');
$check($post->post_date_gmt === get_gmt_from_date($future), 'post_date_gmt wyliczony z post_date');

// 3. Planowanie świeżego szkicu: status future, data z żądania, nic nie publikuje się od razu.
$draft = wp_insert_post(array('post_title' => 'Do zaplanowania', 'post_status' => 'draft'));
$published = 0;
$count = static function () use (&$published): void { $published++; };
add_action('publish_post', $count);
[, $verified] = $run('update', array('type' => 'posts', 'id' => $draft), array('post_status' => 'future', 'post_date' => $future));
$post = get_post($draft);
$check($verified === true && $post->post_status === 'future' && $post->post_date === $future, 'szkic zaplanowany na datę z żądania');
$check($published === 0, 'planowanie nie publikuje wpisu');

// 4. Żądanie publish z datą w przyszłości: WordPress planuje wpis, weryfikacja to przyjmuje.
$draft2 = wp_insert_post(array('post_title' => 'Publish w przyszłości', 'post_status' => 'draft'));
[, $verified] = $run('update', array('type' => 'posts', 'id' => $draft2), array('post_status' => 'publish', 'post_date' => $future));
$check($verified === true && get_post($draft2)->post_status === 'future' && $published === 0, 'publish z przyszłą datą daje future i verified');

// 5. Zwykła publikacja szkicu.
$draft3 = wp_insert_post(array('post_title' => 'Publikacja', 'post_status' => 'draft'));
[, $verified] = $run('update', array('type' => 'posts', 'id' => $draft3), array('post_status' => 'publish'));
$check($verified === true && get_post($draft3)->post_status === 'publish' && $published === 1, 'publikacja szkicu: verified');
remove_action('publish_post', $count);

// 6. Lista terms zastępuje przypisania; pusta lista je zdejmuje.
[, $verified] = $run('update', $target, array('terms' => array('post_tag' => array($existingTag))));
$check($verified === true && $termIds($postId, 'post_tag') === array($existingTag), 'terms w content.update zastępuje tagi');
[, $verified] = $run('update', $target, array('terms' => array('post_tag' => array())));
$check($verified === true && $termIds($postId, 'post_tag') === array(), 'pusta lista zdejmuje tagi');

// 7. Błędny identyfikator: błąd przed zapisem, wpis nie powstaje.
$before = (int) wp_count_posts('post')->draft;
$bad = array('post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Nie powinien powstać', 'terms' => array('category' => array(99999999)));
$check($code(static fn () => (new ContentResource('create'))->apply(array('type' => 'posts'), $bad)) === 'asm_term_missing', 'nieistniejący identyfikator kategorii: asm_term_missing');
$check((int) wp_count_posts('post')->draft === $before, 'po błędzie terminu wpis nie powstał');
$check($code(static fn () => (new ContentResource('update'))->snapshotWithChange($target, array('terms' => array('nie_ma_takiej' => array(1))))) === ''
    && $code(static fn () => (new ContentResource('update'))->apply($target, array('terms' => array('nie_ma_takiej' => array(1))))) === 'asm_term_forbidden', 'nieznana taksonomia: asm_term_forbidden');
$check($code(static fn () => (new ContentResource('update'))->snapshotWithChange($target, array('terms' => array('tag')))) === 'asm_invalid_terms', 'terms jako lista: asm_invalid_terms');
$check($code(static fn () => (new ContentResource('update'))->snapshotWithChange($target, array('tags_input' => array('x')))) === 'asm_unsupported_field', 'nieznane pole nadal daje błąd');

// 8. Cofnięcie przywraca terminy sprzed zmiany.
$update = new ContentResource('update');
$snapshot = $update->snapshot($target);
$update->apply($target, array('terms' => array('post_tag' => array('nowy tag'))));
$update->rollback($target, $snapshot);
$check($termIds($postId, 'post_tag') === array(), 'rollback przywraca tagi sprzed zmiany');

// 9. user.create: weryfikacja sprawdza rolę i e-mail, nie samo istnienie konta.
$users = new ASM\Resources\UserResource('create');
$login = 'asm_test_' . strtolower(wp_generate_password(6, false));
$userChange = array('user_login' => $login, 'user_email' => $login . '@example.test', 'user_pass' => wp_generate_password(24), 'role' => 'author', 'display_name' => 'Autor testowy');
$created = $users->apply(array('type' => 'users'), $userChange);
$userTarget = array('type' => 'users', 'id' => (int) $created['target']['id']);
$check($users->verify($userTarget, $userChange) === true, 'user.create: verified dla zgodnej roli i e-maila');
$check($users->verify($userTarget, array_merge($userChange, array('role' => 'editor'))) === false, 'user.create: inna rola nie przechodzi weryfikacji');

// 10. media.crop: kadruje jeden wariant, reszta plików i adresy zostają, cofnięcie przywraca plik.
require_once ABSPATH . 'wp-admin/includes/image.php';
$upload = wp_upload_dir();
$file = $upload['path'] . '/asm-crop-' . strtolower(wp_generate_password(6, false)) . '.png';
$image = imagecreatetruecolor(1200, 800);
imagefilledrectangle($image, 0, 0, 599, 799, imagecolorallocate($image, 255, 0, 0));
imagefilledrectangle($image, 600, 0, 1199, 799, imagecolorallocate($image, 0, 0, 255));
imagepng($image, $file);
$attachmentId = wp_insert_attachment(array('post_mime_type' => 'image/png', 'post_title' => 'Test kadru', 'post_status' => 'inherit'), $file);
wp_update_attachment_metadata($attachmentId, wp_generate_attachment_metadata($attachmentId, $file));
$sizes = wp_get_attachment_metadata($attachmentId)['sizes'];
$thumb = dirname($file) . '/' . $sizes['thumbnail']['file'];
$medium = dirname($file) . '/' . $sizes['medium']['file'];
$isBlue = static function (string $path): bool {
    // Lewa strona miniaturki: przed kadrowaniem czerwona połowa obrazu. Wariant bywa PNG z paletą.
    $image = imagecreatefrompng($path);
    $color = imagecolorsforindex($image, imagecolorat($image, 20, 75));
    return $color['blue'] > 200 && $color['red'] < 50;
};
$storage = new ASM\Storage\PrivateStorage(sys_get_temp_dir() . '/asm-test-storage-' . bin2hex(random_bytes(4)), ABSPATH);
$crop = new ASM\Resources\MediaResource('crop', new ASM\Media\StagingService($storage, new ASM\Media\UploadValidator(), 'test'), $storage);
$mediaTarget = array('type' => 'media', 'id' => $attachmentId);
$mediaSnapshot = $crop->snapshot($mediaTarget);
$thumbBefore = hash_file('sha256', $thumb);
$mediumBefore = hash_file('sha256', $medium);
$check(! $isBlue($thumb), 'przed kadrowaniem lewa strona miniaturki nie jest niebieska');
$cropChange = array('size' => 'thumbnail', 'x' => 700, 'y' => 100, 'width' => 400, 'height' => 400);
$crop->applyWithSnapshot($mediaTarget, $cropChange, $mediaSnapshot);
$check($crop->verify($mediaTarget, $cropChange) === true && $isBlue($thumb), 'media.crop: miniaturka z wybranego wycinka, verified');
$check(hash_file('sha256', $medium) === $mediumBefore && wp_get_attachment_metadata($attachmentId)['sizes']['thumbnail']['file'] === $sizes['thumbnail']['file'], 'inne warianty i nazwa pliku bez zmian');
$check(glob(dirname($file) . '/.asm-crop-*') === array(), 'brak plików tymczasowych po kadrowaniu');
$check($code(static fn () => $crop->applyWithSnapshot($mediaTarget, array('size' => 'thumbnail', 'x' => 0, 'y' => 0, 'width' => 800, 'height' => 400), array())) === 'asm_media_crop_ratio', 'złe proporcje wycinka: asm_media_crop_ratio');
$check($code(static fn () => $crop->applyWithSnapshot($mediaTarget, array('size' => 'thumbnail', 'x' => 1000, 'y' => 0, 'width' => 400, 'height' => 400), array())) === 'asm_media_crop_invalid', 'wycinek poza obrazem: asm_media_crop_invalid');
$check($code(static fn () => $crop->applyWithSnapshot($mediaTarget, array('size' => 'nie-ma', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), array())) === 'asm_media_size_missing', 'nieznany wariant: asm_media_size_missing');
$crop->rollback($mediaTarget, $mediaSnapshot);
$check(hash_file('sha256', $thumb) === $thumbBefore, 'rollback przywraca miniaturkę bajt w bajt');

exit($failures > 0 ? 1 : 0);
