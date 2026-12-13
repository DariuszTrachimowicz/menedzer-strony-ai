<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Media\StagingService;
use ASM\Operations\OperationFailure;
use ASM\Storage\PrivateStorage;

final class MediaResource
{
    private string $mode;
    private StagingService $staging;
    private PrivateStorage $storage;

    public function __construct(string $mode, StagingService $staging, PrivateStorage $storage)
    {
        $this->mode = $mode;
        $this->staging = $staging;
        $this->storage = $storage;
    }

    public function list(array $params = array()): array
    {
        $query = new \WP_Query(array(
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_mime_type' => $params['mime_type'] ?? '',
            'posts_per_page' => max(1, min(100, (int) ($params['per_page'] ?? 20))),
            'paged' => max(1, (int) ($params['page'] ?? 1)),
            'orderby' => 'ID',
            'order' => 'DESC',
        ));
        return array_map(array($this, 'publicAttachment'), $query->posts);
    }

    public function get(string $id)
    {
        $post = get_post((int) $id);
        if (! $post || $post->post_type !== 'attachment') {
            return new \WP_Error('asm_resource_not_found', 'Nie znaleziono załącznika.', array('status' => 404));
        }
        $data = $this->publicAttachment($post);
        $data['metadata'] = wp_get_attachment_metadata((int) $post->ID);
        return $data;
    }

    public function snapshot(array $target): array
    {
        return $this->capture($target, array());
    }

    /** Podgląd: odmowa złych pól, zanim powstanie operacja, i kopia tylko tych plików, które akcja rusza. */
    public function snapshotWithChange(array $target, array $change): array
    {
        $this->textFields($change);
        return $this->capture($target, $change);
    }

    private function capture(array $target, array $change): array
    {
        $attachmentId = (int) ($target['id'] ?? 0);
        $post = get_post($attachmentId);
        if ($this->mode === 'create' && (! $post || $post->post_type !== 'attachment')) {
            return array('exists' => false);
        }
        if (! $post || $post->post_type !== 'attachment') {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono załącznika.');
        }
        $operationId = (string) ($target['_operation_id'] ?? 'snapshot-' . bin2hex(random_bytes(8)));
        $metadata = wp_get_attachment_metadata($attachmentId);
        // media.update zmienia tylko wiersz i meta, media.crop jeden wariant: reszty plików nie kopiujemy.
        $files = array();
        if ($this->mode === 'crop' && is_string($change['size'] ?? null)) {
            $files = array($this->sizeVariant($attachmentId, $change['size'])[0]);
        } elseif ($this->mode !== 'update') {
            // Trwałe usunięcie kasuje też oryginał sprzed skalowania i pliki sprzed edycji w bibliotece mediów.
            $all = is_array($metadata) ? $metadata : array();
            $all['sizes'] = array_merge((array) ($all['sizes'] ?? array()), array_values((array) get_post_meta($attachmentId, '_wp_attachment_backup_sizes', true)));
            if (! empty($all['original_image'])) {
                $all['sizes'][] = array('file' => $all['original_image']);
            }
            $files = $this->attachmentFiles((string) get_attached_file($attachmentId, true), $all);
        }
        $backups = array();
        foreach ($files as $path) {
            if (! is_file($path)) {
                continue;
            }
            $relative = 'media/' . hash('sha256', $path) . '-' . basename($path);
            $backupPath = $this->storage->storeFile($operationId, $relative, $path);
            $backups[] = array(
                'original_path' => $path,
                'backup_path' => $backupPath,
                'sha256' => hash_file('sha256', $path),
            );
        }

        return array(
            'exists' => true,
            'post' => get_object_vars($post),
            'meta' => get_post_meta($attachmentId),
            'metadata' => $metadata,
            'attached_file' => get_attached_file($attachmentId, true),
            'url' => wp_get_attachment_url($attachmentId),
            'backups' => $backups,
        );
    }

    public function apply(array $target, array $change)
    {
        return $this->applyWithSnapshot($target, $change, array());
    }

    public function applyWithSnapshot(array $target, array $change, array $snapshot)
    {
        $attachmentId = (int) ($target['id'] ?? 0);
        $fields = $this->textFields($change);
        if ($this->mode === 'delete') {
            if (! wp_delete_attachment($attachmentId, true)) {
                throw new OperationFailure('asm_media_delete_failed', 'Nie udało się usunąć załącznika.');
            }
            return;
        }
        if ($this->mode === 'update') {
            $this->applyTextFields($attachmentId, $fields);
            return;
        }

        if ($this->mode === 'crop') {
            $this->cropSize($attachmentId, $change);
            return null;
        }

        $resolved = $this->staging->resolve((string) ($change['staging_token'] ?? ''));
        if ($resolved instanceof \WP_Error) {
            throw new OperationFailure($resolved->get_error_code(), $resolved->get_error_message());
        }
        if ($this->mode === 'create') {
            $createdId = $this->createAttachment($resolved, $change, $fields);
            return array('target' => array('id' => $createdId));
        }
        if ($this->mode !== 'replace') {
            throw new OperationFailure('asm_unknown_media_action', 'Nieznana operacja na mediach.');
        }

        try {
            $this->replaceFile($attachmentId, $resolved, $snapshot);
            $this->applyTextFields($attachmentId, $fields);
        } catch (\Throwable $error) {
            if ($snapshot !== array()) {
                $this->rollback($target, $snapshot);
            }
            if ($error instanceof OperationFailure) {
                throw $error;
            }
            throw new OperationFailure('asm_media_replace_failed', $error->getMessage());
        }
        return null;
    }

    public function verify(array $target, array $change): ?bool
    {
        $attachmentId = (int) ($target['id'] ?? 0);
        if ($this->mode === 'create' || $this->mode === 'update') {
            return $this->textFieldsSaved($attachmentId, $change);
        }
        if ($this->mode === 'delete') {
            return get_post($attachmentId) === null;
        }
        if ($this->mode === 'crop') {
            [$path, $variant] = $this->sizeVariant($attachmentId, (string) ($change['size'] ?? ''));
            $dimensions = is_file($path) ? getimagesize($path) : false;
            return is_array($dimensions) && $dimensions[0] === (int) $variant['width'] && $dimensions[1] === (int) $variant['height'];
        }
        $resolved = $this->staging->resolve((string) ($change['staging_token'] ?? ''));
        $file = get_attached_file($attachmentId, true);
        return is_array($resolved) && is_string($file) && is_file($file)
            && hash_equals((string) $resolved['sha256'], (string) hash_file('sha256', $file))
            && $this->textFieldsSaved($attachmentId, $change);
    }

    /** Zapisane pola tekstowe kontra żądanie, po tej samej normalizacji, którą WordPress robi przy zapisie. */
    private function textFieldsSaved(int $attachmentId, array $change): bool
    {
        $post = get_post($attachmentId);
        if (! $post || $post->post_type !== 'attachment') {
            return false;
        }
        foreach ($this->textFields($change) as $field => $value) {
            $saved = $field === 'alt' ? get_post_meta($attachmentId, '_wp_attachment_image_alt', true) : $post->{$field};
            $expected = $field === 'alt' ? $value : wp_unslash(sanitize_post_field($field, wp_slash($value), $attachmentId, 'db'));
            // Baza bez utf8mb4 zapisuje emoji jako encje.
            if (wp_encode_emoji((string) $saved) !== wp_encode_emoji((string) $expected)) {
                return false;
            }
        }
        return true;
    }

    public function rollback(array $target, array $snapshot): void
    {
        if (empty($snapshot['exists'])) {
            $attachmentId = (int) ($target['id'] ?? 0);
            if ($attachmentId > 0) {
                wp_delete_attachment($attachmentId, true);
            }
            return;
        }
        $attachmentId = (int) ($target['id'] ?? $snapshot['post']['ID'] ?? 0);
        // Lista plików sprzed zmiany pochodzi z kopii stanu: kopia plików obejmuje tylko te, które akcja ruszała.
        $originalPaths = $this->attachmentFiles((string) ($snapshot['attached_file'] ?? ''), is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : array());
        foreach ((array) $snapshot['backups'] as $backup) {
            $originalPaths[] = (string) ($backup['original_path'] ?? '');
        }
        $currentMetadata = wp_get_attachment_metadata($attachmentId);
        foreach ($this->attachmentFiles((string) get_attached_file($attachmentId, true), is_array($currentMetadata) ? $currentMetadata : array()) as $currentPath) {
            if (! in_array($currentPath, $originalPaths, true) && is_file($currentPath)) {
                unlink($currentPath);
            }
        }
        foreach ((array) $snapshot['backups'] as $backup) {
            if (! is_file((string) $backup['backup_path'])) {
                throw new OperationFailure('asm_media_backup_missing', 'Brakuje pliku kopii załącznika.');
            }
            $targetPath = (string) $backup['original_path'];
            if (! is_dir(dirname($targetPath)) && ! mkdir(dirname($targetPath), 0755, true) && ! is_dir(dirname($targetPath))) {
                throw new OperationFailure('asm_media_rollback_failed', 'Nie udało się odtworzyć katalogu załącznika.');
            }
            $temporary = tempnam(dirname($targetPath), '.asm-restore-');
            if ($temporary === false || ! copy((string) $backup['backup_path'], $temporary) || ! rename($temporary, $targetPath)) {
                throw new OperationFailure('asm_media_rollback_failed', 'Nie udało się przywrócić pliku załącznika.');
            }
        }
        $post = (array) $snapshot['post'];
        $post['ID'] = (int) $post['ID'];
        global $wpdb;
        if (get_post($attachmentId) === null) {
            $columns = array_map('strval', (array) $wpdb->get_col("DESCRIBE {$wpdb->posts}", 0));
            $record = array_intersect_key($post, array_flip($columns));
            if ($wpdb->insert($wpdb->posts, $record) === false) {
                throw new OperationFailure('asm_media_rollback_failed', 'Nie udało się odtworzyć rekordu załącznika.');
            }
            clean_post_cache($attachmentId);
        } else {
            $result = wp_update_post(wp_slash($post), true);
            if (is_wp_error($result)) {
                throw new OperationFailure('asm_media_rollback_failed', $result->get_error_message());
            }
        }
        $wpdb->update(
            $wpdb->posts,
            array(
                'post_modified' => (string) $post['post_modified'],
                'post_modified_gmt' => (string) $post['post_modified_gmt'],
            ),
            array('ID' => $attachmentId),
            array('%s', '%s'),
            array('%d')
        );
        foreach (array_keys(get_post_meta($attachmentId)) as $key) {
            delete_post_meta($attachmentId, (string) $key);
        }
        foreach ((array) $snapshot['meta'] as $key => $values) {
            foreach ((array) $values as $value) {
                add_post_meta($attachmentId, (string) $key, wp_slash(maybe_unserialize($value)));
            }
        }
        clean_post_cache($attachmentId);
    }

    public function verifyRollback(array $target, array $snapshot): bool
    {
        $attachmentId = (int) ($target['id'] ?? $snapshot['post']['ID'] ?? 0);
        if (empty($snapshot['exists'])) {
            return get_post($attachmentId) === null;
        }
        $post = get_post($attachmentId);
        if (! $post || $post->post_type !== 'attachment') {
            return false;
        }
        foreach ((array) ($snapshot['backups'] ?? array()) as $backup) {
            $path = (string) ($backup['original_path'] ?? '');
            if (
                ! is_file($path)
                || ! hash_equals((string) ($backup['sha256'] ?? ''), (string) hash_file('sha256', $path))
            ) {
                return false;
            }
        }
        return (string) get_attached_file($attachmentId, true) === (string) ($snapshot['attached_file'] ?? '')
            && (string) $post->post_modified_gmt === (string) ($snapshot['post']['post_modified_gmt'] ?? '');
    }

    /** @return array{0:string,1:array<string,mixed>} Ścieżka pliku wariantu i jego wpis w metadanych. */
    private function sizeVariant(int $attachmentId, string $size): array
    {
        $metadata = wp_get_attachment_metadata($attachmentId);
        $main = get_attached_file($attachmentId, true);
        $sizes = is_array($metadata) ? (array) ($metadata['sizes'] ?? array()) : array();
        if (! is_string($main) || ! is_file($main) || ! isset($sizes[$size]['file'], $sizes[$size]['width'], $sizes[$size]['height'])) {
            throw new OperationFailure('asm_media_size_missing', 'Załącznik nie ma takiego wariantu. Dostępne: ' . implode(', ', array_keys($sizes)) . '.');
        }
        return array(dirname($main) . '/' . basename((string) $sizes[$size]['file']), $sizes[$size] + array('source' => $main, 'source_width' => (int) ($metadata['width'] ?? 0), 'source_height' => (int) ($metadata['height'] ?? 0)));
    }

    /**
     * Kadruje jeden wariant (np. thumbnail) z wycinka głównego pliku. Wymiary i nazwa pliku wariantu
     * zostają, więc adresy w treści się nie zmieniają. Pozostałe warianty są nietknięte.
     * shortcut: kopie wariantu w innym formacie (WebP, AVIF z wtyczek optymalizujących) nie są odświeżane; dodać, gdy strona je serwuje.
     */
    private function cropSize(int $attachmentId, array $change): void
    {
        $fields = array('size', 'x', 'y', 'width', 'height');
        $valid = ! array_diff(array_keys($change), $fields) && is_string($change['size'] ?? null);
        foreach (array('x', 'y', 'width', 'height') as $field) {
            $valid = $valid && is_int($change[$field] ?? null) && $change[$field] >= 0;
        }
        if (! $valid) {
            throw new OperationFailure('asm_media_crop_invalid', 'Podaj size oraz liczby całkowite x, y, width, height w pikselach głównego pliku.');
        }
        [$path, $variant] = $this->sizeVariant($attachmentId, $change['size']);
        $width = $change['width'];
        $height = $change['height'];
        if ($width < 1 || $height < 1 || $change['x'] + $width > $variant['source_width'] || $change['y'] + $height > $variant['source_height']) {
            throw new OperationFailure('asm_media_crop_invalid', 'Wycinek musi mieścić się w obrazie ' . $variant['source_width'] . ' x ' . $variant['source_height'] . ' px.');
        }
        // Inne proporcje wycinka rozciągnęłyby obraz, bo wymiary wariantu zostają.
        if (abs($width * (int) $variant['height'] - $height * (int) $variant['width']) > 0.02 * $width * (int) $variant['height']) {
            throw new OperationFailure('asm_media_crop_ratio', 'Wycinek musi mieć proporcje wariantu: ' . (int) $variant['width'] . ' x ' . (int) $variant['height'] . '.');
        }
        $editor = wp_get_image_editor($variant['source']);
        $result = is_wp_error($editor) ? $editor : $editor->crop($change['x'], $change['y'], $width, $height, (int) $variant['width'], (int) $variant['height']);
        if (! is_wp_error($result)) {
            $temporary = dirname($path) . '/.asm-crop-' . bin2hex(random_bytes(6)) . '-' . basename($path);
            $result = $editor->save($temporary, (string) ($variant['mime-type'] ?? '') ?: null);
            if (! is_wp_error($result)) {
                $saved = (string) ($result['path'] ?? '');
                // Filtr formatu wyjściowego może zmienić rozszerzenie: wtedy nazwa wariantu by się nie zgadzała.
                if (pathinfo($saved, PATHINFO_EXTENSION) !== pathinfo($path, PATHINFO_EXTENSION) || ! rename($saved, $path)) {
                    @unlink($saved);
                    throw new OperationFailure('asm_media_crop_failed', 'Nie udało się zapisać wariantu w jego formacie.');
                }
                $metadata = wp_get_attachment_metadata($attachmentId);
                $metadata['sizes'][$change['size']]['filesize'] = (int) filesize($path);
                wp_update_attachment_metadata($attachmentId, $metadata);
                return;
            }
        }
        throw new OperationFailure('asm_media_crop_failed', $result->get_error_message());
    }

    private function replaceFile(int $attachmentId, array $resolved, array $snapshot): void
    {
        $destination = get_attached_file($attachmentId, true);
        if (! is_string($destination) || ! is_file($destination)) {
            throw new OperationFailure('asm_media_file_missing', 'Brakuje głównego pliku załącznika.');
        }
        $expectedExtension = strtolower((string) pathinfo($destination, PATHINFO_EXTENSION));
        if ($expectedExtension !== (string) $resolved['extension']) {
            throw new OperationFailure(
                'asm_media_extension_mismatch',
                'Zachowanie adresu wymaga tego samego formatu i rozszerzenia pliku.'
            );
        }
        $temporary = tempnam(dirname($destination), '.asm-replace-');
        if ($temporary === false || ! copy((string) $resolved['path'], $temporary)) {
            throw new OperationFailure('asm_media_copy_failed', 'Nie udało się przygotować nowego pliku.');
        }
        chmod($temporary, fileperms($destination) & 0777);
        if (! rename($temporary, $destination)) {
            @unlink($temporary);
            throw new OperationFailure('asm_media_replace_failed', 'Nie udało się atomowo podmienić pliku.');
        }

        if (! function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $metadata = wp_generate_attachment_metadata($attachmentId, $destination);
        if (! is_array($metadata) || $metadata === array()) {
            throw new OperationFailure('asm_media_metadata_failed', 'Nie udało się wygenerować wariantów obrazu.');
        }
        wp_update_attachment_metadata($attachmentId, $metadata);
        clean_post_cache($attachmentId);
    }

    private function createAttachment(array $resolved, array $change, array $fields): int
    {
        if (! function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
        $temporary = wp_tempnam((string) $resolved['name']);
        if (! is_string($temporary) || ! copy((string) $resolved['path'], $temporary)) {
            throw new OperationFailure('asm_media_copy_failed', 'Nie udało się przygotować uploadu.');
        }
        $result = media_handle_sideload(
            array('name' => (string) $resolved['name'], 'tmp_name' => $temporary),
            (int) ($change['parent_id'] ?? 0),
            // Trzeci argument rdzenia to tytuł, nie opis: pola tekstowe idą razem z wierszem załącznika.
            null,
            wp_slash(array_diff_key($fields, array('alt' => true)))
        );
        if (is_wp_error($result)) {
            @unlink($temporary);
            throw new OperationFailure($result->get_error_code(), $result->get_error_message());
        }
        if (isset($fields['alt'])) {
            update_post_meta((int) $result, '_wp_attachment_image_alt', wp_slash($fields['alt']));
        }
        return (int) $result;
    }

    /**
     * Pola tekstowe pod nazwami z odczytu (title, caption, description) albo natywnymi, jako pola wpisu i alt.
     * Nieznane pole to błąd, nie ciche pominięcie z wynikiem verified.
     * @return array<string,string>
     */
    private function textFields(array $change): array
    {
        // media.crop sprawdza swoje pola w cropSize.
        if ($this->mode === 'crop') {
            return array();
        }
        $names = array(
            'title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content',
            'post_title' => 'post_title', 'post_excerpt' => 'post_excerpt', 'post_content' => 'post_content', 'alt' => 'alt',
        );
        $other = array('create' => array('staging_token', 'parent_id'), 'replace' => array('staging_token'))[$this->mode] ?? array();
        $allowed = $this->mode === 'delete' ? array() : array_merge($other, array_keys($names));
        $unknown = array_values(array_diff(array_map('strval', array_keys($change)), $allowed));
        if ($unknown) {
            throw new OperationFailure('asm_unsupported_field', 'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Dozwolone: ' . implode(', ', $allowed) . '.');
        }
        $fields = array();
        foreach (array_intersect_key($names, $change) as $name => $native) {
            if (! is_string($change[$name]) || isset($fields[$native])) {
                throw new OperationFailure('asm_invalid_field', 'Pole ' . $name . ' musi być tekstem i nie może powtarzać tego samego pola pod drugą nazwą.');
            }
            $fields[$native] = $change[$name];
        }
        if ($this->mode === 'update' && $fields === array()) {
            throw new OperationFailure('asm_empty_change', 'Zmiana nie zawiera żadnego pola do zapisu.');
        }
        return $fields;
    }

    /** @param array<string,string> $fields Wynik textFields(). */
    private function applyTextFields(int $attachmentId, array $fields): void
    {
        $post = array_diff_key($fields, array('alt' => true));
        if ($post !== array()) {
            $post['ID'] = $attachmentId;
            $updated = wp_update_post(wp_slash($post), true);
            if (is_wp_error($updated)) {
                throw new OperationFailure($updated->get_error_code(), $updated->get_error_message());
            }
        }
        if (isset($fields['alt'])) {
            update_post_meta($attachmentId, '_wp_attachment_image_alt', wp_slash($fields['alt']));
        }
    }

    private function attachmentFiles(string $main, array $metadata): array
    {
        if ($main === '') {
            return array();
        }
        $files = array($main);
        $directory = dirname($main);
        foreach ((array) ($metadata['sizes'] ?? array()) as $size) {
            if (! empty($size['file'])) {
                $files[] = $directory . DIRECTORY_SEPARATOR . basename((string) $size['file']);
            }
        }
        return array_values(array_unique($files));
    }

    /** @param object $post */
    public function publicAttachment(object $post): array
    {
        return array(
            'id' => (int) $post->ID,
            'title' => (string) $post->post_title,
            'caption' => (string) $post->post_excerpt,
            'description' => (string) $post->post_content,
            'alt' => (string) get_post_meta((int) $post->ID, '_wp_attachment_image_alt', true),
            'mime' => (string) $post->post_mime_type,
            'url' => (string) wp_get_attachment_url((int) $post->ID),
            'parent' => (int) $post->post_parent,
        );
    }
}
