<?php
// Uruchom w lokalnym, jednorazowym WordPressie z włączonym Menedżerem: wp eval-file files-options-users-media.php --user=1
// Sprawdza poprawki po audycie 2026-12-13 w plikach, opcjach, kontach i mediach na prawdziwym WordPressie.
// Zmienia dane testowej instalacji (opcje, konta, media, pliki w wp-content/uploads): nie uruchamiać na produkcji.
// Kod wyjścia 1 przy porażce.
if (wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "Tylko lokalny WordPress testowy.\n");
    exit(1);
}
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

use ASM\Operations\OperationFailure;
use ASM\Resources\FileResource;
use ASM\Resources\MediaResource;
use ASM\Resources\OptionResource;
use ASM\Resources\UserResource;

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
global $wpdb;
$storage = new ASM\Storage\PrivateStorage(sys_get_temp_dir() . '/asm-test-storage-' . bin2hex(random_bytes(4)), ABSPATH);
$suffix = strtolower(wp_generate_password(6, false));

// ---------- Pliki: wyłącznie w katalogu tymczasowym wewnątrz wp-content/uploads ----------
$upload = wp_upload_dir();
$dir = $upload['basedir'] . '/asm-test-' . $suffix;
wp_mkdir_p($dir);
$paths = new ASM\Filesystem\PathPolicy(array(ABSPATH));
$file = static fn(string $mode): FileResource => new FileResource($mode, $paths, $storage);
$t = static fn(string $name): array => array('type' => 'files', 'path' => $dir . '/' . $name, '_operation_id' => 'test-files-' . $suffix);

// 1. P-04: treść z odczytu z [REDACTED] nie wraca do pliku. Redakcja przy odczycie działa po nazwie pliku,
// więc plik testowy nazywa się wp-config.php, ale leży w katalogu testowym (prawdziwego nie ruszamy).
$config = "<?php\ndefine('DB_PASSWORD', 'tajne-haslo');\ndefine('AUTH_KEY', 'tajna-sol');\n";
file_put_contents($dir . '/wp-config.php', $config);
$shown = $file('read')->get($dir . '/wp-config.php');
$check($shown['redacted'] === true && ! str_contains($shown['content'], 'tajne-haslo') && substr_count($shown['content'], '[REDACTED]') === 2, 'odczyt wp-config.php ukrywa hasło i sól');
$back = array('content' => $shown['content'] . "define('WP_DEBUG', true);\n");
$check($code(static fn() => $file('write')->snapshotWithChange($t('wp-config.php'), $back)) === 'asm_file_redacted_value', 'file.write z treścią z odczytu: odmowa już w podglądzie');
$check($code(static fn() => $file('write')->apply($t('wp-config.php'), $back)) === 'asm_file_redacted_value', 'file.write z treścią z odczytu: odmowa przy zapisie');
$check($code(static fn() => $file('patch')->apply($t('wp-config.php'), array('old' => "'tajne-haslo'", 'new' => "'[REDACTED]'"))) === 'asm_file_redacted_value', 'file.patch wstawiający [REDACTED]: odmowa');
$check($code(static fn() => $file('create')->apply($t('.env'), array('content' => "DB_PASSWORD=[REDACTED]\n"))) === 'asm_file_redacted_value' && ! file_exists($dir . '/.env'), 'file.create z [REDACTED]: odmowa, plik nie powstał');
$check(file_get_contents($dir . '/wp-config.php') === $config, 'plik z hasłami bez zmian po odmowach');
$debug = array('old' => "define('AUTH_KEY'", 'new' => "define('WP_DEBUG', true);\ndefine('AUTH_KEY'");
$file('patch')->apply($t('wp-config.php'), $debug);
$check(str_contains((string) file_get_contents($dir . '/wp-config.php'), "'tajne-haslo'") && $file('patch')->verify($t('wp-config.php'), $debug) === true, 'file.patch dopisujący linię obok haseł działa');

// 2. P-12, C-11, P-24: brak content to błąd, file.create nie nadpisuje.
file_put_contents($dir . '/styl.css', 'a{color:red}');
$check($code(static fn() => $file('write')->snapshotWithChange($t('styl.css'), array())) === 'asm_missing_field', 'file.write bez content: błąd w podglądzie');
$check($code(static fn() => $file('write')->apply($t('styl.css'), array('contents' => 'x'))) === 'asm_unsupported_field', 'file.write z polem contents: asm_unsupported_field');
$check($code(static fn() => $file('create')->apply($t('nowy.txt'), array())) === 'asm_missing_field' && ! file_exists($dir . '/nowy.txt'), 'file.create bez content: błąd, plik nie powstał');
$check(file_get_contents($dir . '/styl.css') === 'a{color:red}', 'plik bez zmian po odmowach');
$file('write')->apply($t('styl.css'), array('content' => ''));
$check(file_get_contents($dir . '/styl.css') === '' && $file('write')->verify($t('styl.css'), array('content' => '')) === true, 'jawny pusty content zapisuje pusty plik');
$check($code(static fn() => $file('create')->snapshotWithChange($t('styl.css'), array('content' => 'x'))) === 'asm_file_exists', 'file.create na istniejącym pliku: asm_file_exists w podglądzie');
$check($code(static fn() => $file('create')->apply($t('styl.css'), array('content' => 'x'))) === 'asm_file_exists' && file_get_contents($dir . '/styl.css') === '', 'file.create na istniejącym pliku: odmowa przy zapisie');
$file('create')->apply($t('nowy.txt'), array('content' => 'nowy'));
$check($file('create')->verify($t('nowy.txt'), array('content' => 'nowy')) === true, 'file.create nowego pliku: verified');

// 3. P-07: pusty new usuwa fragment, pusty old to błąd przed zapisem.
file_put_contents($dir . '/tekst.txt', "raz\ndwa\ntrzy\n");
$remove = array('old' => "dwa\n", 'new' => '');
$file('patch')->apply($t('tekst.txt'), $remove);
$check(file_get_contents($dir . '/tekst.txt') === "raz\ntrzy\n" && $file('patch')->verify($t('tekst.txt'), $remove) === true, 'file.patch z pustym new: fragment usunięty, verified');
$check($code(static fn() => $file('patch')->apply($t('tekst.txt'), array('old' => '', 'new' => 'x'))) === 'asm_invalid_search_value' && file_get_contents($dir . '/tekst.txt') === "raz\ntrzy\n", 'file.patch z pustym old: błąd, plik bez zmian');
$check($code(static fn() => $file('patch')->apply($t('tekst.txt'), array('old' => 'raz'))) === 'asm_missing_field', 'file.patch bez new: błąd');

// 4. C-01: cofnięcie nieudanego file.move nie usuwa niezależnego pliku.
file_put_contents($dir . '/a.txt', 'zrodlo');
file_put_contents($dir . '/b.txt', 'niezalezny');
$move = $file('move');
$toB = array('destination' => $dir . '/b.txt');
$moveSnapshot = $move->snapshotWithChange($t('a.txt'), $toB);
$check($code(static fn() => $move->applyWithSnapshot($t('a.txt'), $toB, $moveSnapshot)) === 'asm_file_move_target_invalid', 'file.move na zajęty adres: odmowa');
$check($code(static fn() => $move->rollback($t('a.txt'), $moveSnapshot)) === 'asm_file_move_rollback_refused' && file_get_contents($dir . '/b.txt') === 'niezalezny' && file_get_contents($dir . '/a.txt') === 'zrodlo', 'cofnięcie nieudanego file.move: odmowa, oba pliki nietknięte');
$toC = array('destination' => $dir . '/c.txt');
$moveSnapshot = $move->snapshotWithChange($t('a.txt'), $toC);
$move->applyWithSnapshot($t('a.txt'), $toC, $moveSnapshot);
$check($move->verify($t('a.txt'), $toC) === true && ! file_exists($dir . '/a.txt'), 'file.move na wolny adres: verified');
$move->rollback($t('a.txt'), $moveSnapshot);
$check($move->verifyRollback($t('a.txt'), $moveSnapshot) === true && file_get_contents($dir . '/a.txt') === 'zrodlo' && ! file_exists($dir . '/c.txt'), 'cofnięcie udanego file.move przywraca źródło');

// 5. C-13: błąd składni PHP zatrzymuje zapis przed zmianą pliku, także przy zmianie rozszerzenia.
file_put_contents($dir . '/dobry.php', "<?php\necho 1;\n");
$check($code(static fn() => $file('write')->apply($t('dobry.php'), array('content' => "<?php\necho 1\n}"))) === 'asm_php_syntax_error' && file_get_contents($dir . '/dobry.php') === "<?php\necho 1;\n", 'file.write z błędem składni PHP: odmowa, plik bez zmian');
file_put_contents($dir . '/zly.txt', "<?php\nfunction (");
$check($code(static fn() => $move->apply($t('zly.txt'), array('destination' => $dir . '/zly.php'))) === 'asm_php_syntax_error' && ! file_exists($dir . '/zly.php'), 'file.move na .php z błędem składni: odmowa');

// ---------- Opcje ----------
$update = new OptionResource('update');
$o = static fn(string $name): array => array('type' => 'options', 'id' => $name);
$raw = static fn(string $name): ?array => $wpdb->get_row($wpdb->prepare("SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name), ARRAY_A);

// 6. P-11: sama zmiana autoload nie rusza wartości; pusta zmiana to błąd.
$optionName = 'test_asm_duza_' . $suffix;
add_option($optionName, array('a' => 1, 'b' => array('x')), '', true);
$valueBefore = $raw($optionName)['option_value'];
$update->snapshotWithChange($o($optionName), array('autoload' => false));
$update->apply($o($optionName), array('autoload' => false));
$row = $raw($optionName);
$check($row['option_value'] === $valueBefore && in_array($row['autoload'], array('off', 'no'), true) && $update->verify($o($optionName), array('autoload' => false)) === true, 'option.update z samym autoload: wartość bez zmian, autoload wyłączony, verified');
$update->apply($o($optionName), array('value' => array('a' => 1, 'b' => array('x')), 'autoload' => true));
$check(in_array($raw($optionName)['autoload'], array('on', 'yes'), true) && $update->verify($o($optionName), array('value' => array('a' => 1, 'b' => array('x')), 'autoload' => true)) === true, 'option.update z tą samą wartością i autoload: autoload zmieniony');
$check($code(static fn() => $update->snapshotWithChange($o($optionName), array())) === 'asm_empty_change', 'option.update bez pól: asm_empty_change w podglądzie');
$check($code(static fn() => $update->apply($o($optionName), array('autoload' => 'no'))) === 'asm_invalid_autoload', 'autoload "no": odmowa zamiast włączenia');
$check($code(static fn() => $update->apply($o($optionName), array('val' => 'x'))) === 'asm_unsupported_field', 'option.update z nieznanym polem: asm_unsupported_field');
$check($code(static fn() => (new OptionResource('replace_secret'))->apply($o($optionName), array())) === 'asm_missing_field', 'option.replace_secret bez value: błąd');
$check($raw($optionName)['option_value'] === $valueBefore, 'wartość opcji bez zmian po odmowach');
delete_option($optionName);

// 7. B-01, S-05: opcje dające przejęcie albo odcięcie strony.
$optionsBefore = array();
$protected = array('siteurl', 'home', 'active_plugins', 'template', 'stylesheet', 'admin_email', 'new_admin_email', $wpdb->prefix . 'user_roles', 'asm_mcp_install_id', 'asm_schema_version', '_site_transient_asm_update_release', 'SiteURL', 'Home');
foreach ($protected as $name) {
    $optionsBefore[$name] = $raw($name);
}
$refused = true;
foreach ($protected as $name) {
    foreach (array('update', 'replace_secret', 'delete') as $mode) {
        $change = $mode === 'delete' ? array() : array('value' => 'https://przejete.example.test');
        $resource = new OptionResource($mode);
        $refused = $refused
            && $code(static fn() => $resource->snapshotWithChange($o($name), $change)) === 'asm_option_protected'
            && $code(static fn() => $resource->apply($o($name), $change)) === 'asm_option_protected';
    }
}
$unchanged = true;
foreach ($protected as $name) {
    $unchanged = $unchanged && $raw($name) === $optionsBefore[$name];
}
$check($refused, 'opcje chronione: odmowa dla zmiany, podmiany hasła i usunięcia, w podglądzie i przy zapisie');
$check($unchanged, 'opcje chronione: wiersze w bazie bez zmian');
$roleBefore = (string) get_option('default_role');
$check($code(static fn() => $update->apply($o('default_role'), array('value' => 'administrator'))) === 'asm_option_protected', 'default_role = administrator: odmowa');
$check($code(static fn() => $update->apply($o('default_role'), array('value' => 'author'))) === 'asm_option_protected', 'default_role = author (edit_posts): odmowa');
$check($code(static fn() => $update->apply($o('Default_Role'), array('value' => 'editor'))) === 'asm_option_protected', 'Default_Role inną wielkością liter: odmowa');
$check($code(static fn() => $update->apply($o('default_role'), array('value' => 'nie-ma-takiej-roli'))) === 'asm_option_protected', 'default_role = nieistniejąca rola: odmowa');
$check(get_option('default_role') === $roleBefore, 'default_role bez zmian po odmowach');
$update->apply($o('default_role'), array('value' => 'subscriber'));
$check(get_option('default_role') === 'subscriber' && $update->verify($o('default_role'), array('value' => 'subscriber')) === true, 'default_role = subscriber: dozwolone');
update_option('default_role', $roleBefore);
$plain = 'test_asm_zwykla_' . $suffix;
$update->apply($o($plain), array('value' => 'tekst'));
$check(get_option($plain) === 'tekst' && $update->verify($o($plain), array('value' => 'tekst')) === true, 'zwykła opcja: zapis działa');
delete_option($plain);

// ---------- Użytkownicy ----------
// 8. P-15: złe pole to błąd, weryfikacja sprawdza skutek.
$login = 'asmtest' . $suffix;
$userId = (int) wp_insert_user(array('user_login' => $login, 'user_email' => $login . '@example.test', 'user_pass' => 'Stare-Haslo-1', 'role' => 'subscriber'));
$u = array('type' => 'users', 'id' => $userId);
$password = new UserResource('password');
$hashBefore = (string) get_userdata($userId)->user_pass;
$check($code(static fn() => $password->snapshotWithChange($u, array('password' => 'Nowe-Haslo-1'))) === 'asm_unsupported_field', 'user.change_password z polem password: błąd w podglądzie');
$check($code(static fn() => $password->apply($u, array('password' => 'Nowe-Haslo-1'))) === 'asm_unsupported_field', 'user.change_password z polem password: błąd przy zapisie');
$check($code(static fn() => $password->apply($u, array())) === 'asm_empty_change', 'user.change_password bez pól: błąd');
$check($code(static fn() => $password->apply($u, array('user_pass' => ''))) === 'asm_missing_field', 'user.change_password z pustym hasłem: błąd');
clean_user_cache($userId);
$check((string) get_userdata($userId)->user_pass === $hashBefore, 'hasło bez zmian po odmowach');
$newPass = 'Nowe "Haslo" \\ z ukosnikiem 1';
$password->apply($u, array('user_pass' => $newPass));
$check($password->verify($u, array('user_pass' => $newPass)) === true && $password->verify($u, array('user_pass' => 'Inne-Haslo-9')) === false, 'user.change_password: verify sprawdza nowe hasło');
$signed = wp_authenticate($login, wp_slash($newPass));
$check(! is_wp_error($signed) && (int) $signed->ID === $userId, 'nowe hasło działa przy logowaniu (formularz przysyła je z ukośnikami)');
$updateUser = new UserResource('update');
$check($code(static fn() => $updateUser->snapshotWithChange($u, array('user_login' => 'innylogin'))) === 'asm_unsupported_field', 'user.update z user_login: asm_unsupported_field');
$check($code(static fn() => $updateUser->apply($u, array('user_pass' => 'Haslo-Bokiem-1'))) === 'asm_unsupported_field', 'user.update z user_pass: asm_unsupported_field');
$check($code(static fn() => $updateUser->apply($u, array())) === 'asm_empty_change', 'user.update bez pól: błąd');
$check((string) get_userdata($userId)->user_login === $login, 'login bez zmian');
$names = array('first_name' => 'Jan', 'last_name' => 'Kowalski', 'nickname' => 'janek', 'description' => 'Opis konta');
$updateUser->apply($u, $names);
$check($updateUser->verify($u, $names) === true && $updateUser->verify($u, array('first_name' => 'Adam')) === false, 'user.update: verify sprawdza imię, nazwisko, pseudonim i opis');
$check($code(static fn() => (new UserResource('create'))->apply(array('type' => 'users'), array('user_login' => 'bezhasla' . $suffix, 'user_email' => 'bezhasla' . $suffix . '@example.test'))) === 'asm_missing_field' && username_exists('bezhasla' . $suffix) === false, 'user.create bez hasła: błąd, konto nie powstało');
$check($code(static fn() => (new UserResource('create'))->apply(array('type' => 'users'), array('user_login' => 'Zły Login!' . $suffix, 'user_pass' => 'Haslo-Testowe-8'))) === 'asm_user_invalid_login', 'user.create z loginem, który WordPress by zmienił: błąd');
$check($code(static fn() => (new UserResource('delete'))->apply($u, array('reassign' => 999999999))) === 'asm_user_reassign_required' && get_userdata($userId) !== false, 'user.delete z nieistniejącym kontem do przypisania treści: odmowa');

// 9. P-06: verify porównuje po normalizacji WordPressa.
$normalized = array('user_url' => 'example.test/strona', 'user_email' => ' Jan.' . $suffix . '@Example.test ', 'display_name' => '  Jan   Kowalski ');
$updateUser->apply($u, $normalized);
clean_user_cache($userId);
$saved = get_userdata($userId);
$check($saved->user_url === 'http://example.test/strona' && $saved->display_name === 'Jan Kowalski', 'WordPress znormalizował adres i nazwę wyświetlaną');
$check($updateUser->verify($u, $normalized) === true, 'user.update: verified mimo normalizacji adresu, e-maila i nazwy');
$check($updateUser->verify($u, array('user_url' => 'https://inny.example.test')) === false, 'user.update: inny adres nie przechodzi weryfikacji');
$updateUser->apply($u, array('role' => ''));
$check($updateUser->verify($u, array('role' => '')) === true, 'user.update z pustą rolą: role zdjęte, verified');
wp_delete_user($userId);

// ---------- Media ----------
$staging = new ASM\Media\StagingService($storage, new ASM\Media\UploadValidator(), 'test');
$media = static fn(string $mode): MediaResource => new MediaResource($mode, $staging, $storage);
$png = static function (string $path, int $red, int $green, int $blue): void {
    $image = imagecreatetruecolor(1200, 800);
    imagefilledrectangle($image, 0, 0, 1199, 799, imagecolorallocate($image, $red, $green, $blue));
    imagepng($image, $path);
};
$source = $dir . '/obraz.png';
$png($source, 255, 0, 0);
$staged = $staging->stageFile($source, 'asm-test-' . $suffix . '.png');

// 10. P-13: media.create przyjmuje alt i tytuł, media.update przyjmuje nazwy z odczytu i sprawdza skutek.
$create = $media('create');
$createChange = array('staging_token' => $staged['token'], 'title' => 'Tytuł testowy', 'alt' => 'Tekst alternatywny', 'caption' => 'Podpis');
$check($code(static fn() => $create->snapshotWithChange(array('type' => 'media'), array('staging_token' => $staged['token'], 'alt_text' => 'x'))) === 'asm_unsupported_field', 'media.create z nieznanym polem: błąd w podglądzie');
$created = $create->apply(array('type' => 'media'), $createChange);
$attachmentId = (int) $created['target']['id'];
$m = array('type' => 'media', 'id' => $attachmentId);
$read = $media('update')->get((string) $attachmentId);
$check($read['title'] === 'Tytuł testowy' && $read['alt'] === 'Tekst alternatywny' && $read['caption'] === 'Podpis', 'media.create zapisuje tytuł, alt i podpis');
$check($create->verify($m, $createChange) === true && $create->verify($m, array_merge($createChange, array('alt' => 'Inny'))) === false, 'media.create: verify sprawdza pola');
$updateMedia = $media('update');
$mediaChange = array('title' => ' Nowy tytuł ', 'caption' => 'Nowy podpis', 'description' => 'Nowy opis', 'alt' => 'Nowy alt');
$updateSnapshot = $updateMedia->snapshotWithChange($m + array('_operation_id' => 'test-media-update-' . $suffix), $mediaChange);
$updateMedia->applyWithSnapshot($m, $mediaChange, $updateSnapshot);
$read = $updateMedia->get((string) $attachmentId);
$check($read['title'] === 'Nowy tytuł' && $read['caption'] === 'Nowy podpis' && $read['description'] === 'Nowy opis' && $read['alt'] === 'Nowy alt', 'media.update przyjmuje nazwy pól z odczytu');
$check($updateMedia->verify($m, $mediaChange) === true, 'media.update: verified mimo przycięcia spacji w tytule');
$check($updateMedia->verify($m, array('alt' => 'Czego nie zapisano')) === false && $updateMedia->verify($m, array('post_title' => 'Inny tytuł')) === false, 'media.update: verify wykrywa niezapisane pole');
$check($code(static fn() => $updateMedia->snapshotWithChange($m, array('alt_text' => 'x'))) === 'asm_unsupported_field', 'media.update z nieznanym polem: asm_unsupported_field');
$check($code(static fn() => $updateMedia->apply($m, array('title' => 'A', 'post_title' => 'B'))) === 'asm_invalid_field', 'media.update z tym samym polem pod dwiema nazwami: błąd');
$check($code(static fn() => $updateMedia->apply($m, array())) === 'asm_empty_change', 'media.update bez pól: błąd');
$native = array('post_title' => 'Natywny tytuł', 'post_excerpt' => 'Natywny podpis');
$updateMedia->apply($m, $native);
$check($updateMedia->verify($m, $native) === true, 'media.update przyjmuje też nazwy natywne');

// 11. N-01, P-16: kopia plików tylko dla akcji, które je ruszają.
$sizes = (array) (wp_get_attachment_metadata($attachmentId)['sizes'] ?? array());
$mainFile = (string) get_attached_file($attachmentId, true);
$check(count($sizes) >= 2, 'załącznik testowy ma warianty');
$check($updateSnapshot['backups'] === array(), 'media.update: bez kopii plików');
$updateMedia->rollback($m, $updateSnapshot);
$stillThere = is_file($mainFile);
foreach ($sizes as $size) {
    $stillThere = $stillThere && is_file(dirname($mainFile) . '/' . $size['file']);
}
$read = $updateMedia->get((string) $attachmentId);
$check($stillThere && $read['title'] === 'Tytuł testowy' && $read['alt'] === 'Tekst alternatywny', 'cofnięcie media.update: dane wracają, pliki zostają na miejscu');
$crop = $media('crop');
$cropChange = array('size' => 'thumbnail', 'x' => 0, 'y' => 0, 'width' => 400, 'height' => 400);
$cropSnapshot = $crop->snapshotWithChange($m + array('_operation_id' => 'test-media-crop-' . $suffix), $cropChange);
$thumb = dirname($mainFile) . '/' . $sizes['thumbnail']['file'];
$check(count($cropSnapshot['backups']) === 1 && wp_normalize_path($cropSnapshot['backups'][0]['original_path']) === wp_normalize_path($thumb), 'media.crop: kopia tylko kadrowanego wariantu');
$thumbBefore = hash_file('sha256', $thumb);
$check(hash_file('sha256', $cropSnapshot['backups'][0]['backup_path']) === $thumbBefore, 'kopia wariantu zgodna bajt w bajt');
$crop->applyWithSnapshot($m, $cropChange, $cropSnapshot);
$crop->rollback($m, $cropSnapshot);
$check($crop->verifyRollback($m, $cropSnapshot) === true && hash_file('sha256', $thumb) === $thumbBefore && is_file($mainFile), 'cofnięcie media.crop przywraca wariant, reszta plików zostaje');
$check($code(static fn() => $crop->snapshotWithChange($m, array('size' => 'nie-ma', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10))) === 'asm_media_size_missing', 'media.crop nieznanego wariantu: błąd w podglądzie');
$mainBefore = hash_file('sha256', $mainFile);
$png($source, 0, 0, 255);
$stagedBlue = $staging->stageFile($source, 'asm-test-' . $suffix . '.png');
$replace = $media('replace');
$replaceChange = array('staging_token' => $stagedBlue['token'], 'alt' => 'Alt po podmianie');
$replaceSnapshot = $replace->snapshotWithChange($m + array('_operation_id' => 'test-media-replace-' . $suffix), $replaceChange);
$check(count($replaceSnapshot['backups']) === count($sizes) + 1, 'media.replace: kopia pliku głównego i wszystkich wariantów');
$replace->applyWithSnapshot($m, $replaceChange, $replaceSnapshot);
$check($replace->verify($m, $replaceChange) === true && hash_file('sha256', $mainFile) !== $mainBefore, 'media.replace: plik podmieniony, alt zapisany, verified');
$replace->rollback($m, $replaceSnapshot);
$check($replace->verifyRollback($m, $replaceSnapshot) === true && hash_file('sha256', $mainFile) === $mainBefore, 'cofnięcie media.replace przywraca pliki');
$delete = $media('delete');
$deleteSnapshot = $delete->snapshotWithChange($m + array('_operation_id' => 'test-media-delete-' . $suffix), array());
$check(count($deleteSnapshot['backups']) === count($sizes) + 1, 'media.delete: kopia pliku głównego i wszystkich wariantów');
$check($code(static fn() => $delete->apply($m, array('force' => true))) === 'asm_unsupported_field' && get_post($attachmentId) !== null, 'media.delete z nieznanym polem: błąd, załącznik zostaje');
$delete->applyWithSnapshot($m, array(), $deleteSnapshot);
$check($delete->verify($m, array()) === true && ! is_file($mainFile), 'media.delete: załącznik i pliki usunięte');
$delete->rollback($m, $deleteSnapshot);
$check($delete->verifyRollback($m, $deleteSnapshot) === true && hash_file('sha256', $mainFile) === $mainBefore, 'cofnięcie media.delete odtwarza załącznik i pliki');

// Sprzątanie.
wp_delete_attachment($attachmentId, true);
foreach (new DirectoryIterator($dir) as $leftover) {
    if (! $leftover->isDot() && $leftover->isFile()) {
        unlink($leftover->getPathname());
    }
}
@rmdir($dir);

echo $failures === 0 ? "WSZYSTKO OK\n" : "BLEDY: {$failures}\n";
exit($failures === 0 ? 0 : 1);
