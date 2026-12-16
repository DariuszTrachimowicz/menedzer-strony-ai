<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Operations\OperationFailure;

final class ContentResource
{
    /** @var array<string,string> Treść pola po content.replace, do weryfikacji w tym samym żądaniu. */
    private array $replaced = array();

    /** Czy apply zdążył zapisać wpis, zanim rzucił błąd (meta albo terminy po udanym wp_update_post). */
    private bool $wrote = false;

    public function wrote(): bool
    {
        return $this->wrote;
    }

    /**
     * Pola SEO, które mają w nazwie „key”, ale nie są sekretem (fraza kluczowa).
     * Tylko dokładne nazwy: reszta reguły redakcji zostaje bez zmian.
     */
    private const PUBLIC_META_KEYS = array(
        '_dxsm_seo_keyphrase',
        'rank_math_focus_keyword',
        '_yoast_wpseo_focuskeywords',
    );

    private const LIST_META_LIMIT = 20;

    /** Najwięcej kluczy meta w jednej operacji content.create albo content.update. */
    private const CHANGE_META_LIMIT = 50;

    private string $mode;

    public function __construct(string $mode = 'update')
    {
        $this->mode = $mode;
    }

    /** @return array<int,array<string,mixed>> */
    public function list(array $params = array()): array
    {
        $perPage = max(1, min(100, (int) ($params['per_page'] ?? 20)));
        $page = max(1, (int) ($params['page'] ?? 1));
        $query = new \WP_Query(array(
            'post_type' => $params['post_type'] ?? 'any',
            'post_status' => $params['post_status'] ?? 'any',
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'DESC',
        ));

        $metaKeys = $this->listMetaKeys($params['meta_keys'] ?? array());
        $items = array();
        foreach ($query->posts as $post) {
            $item = $this->publicPost($post);
            if ($metaKeys) {
                $meta = array();
                foreach ($metaKeys as $metaKey) {
                    $values = get_post_meta((int) $post->ID, $metaKey);
                    if ($values) {
                        $meta[$metaKey] = $values;
                    }
                }
                $item['meta'] = $this->redactedMeta($meta);
            }
            $items[] = $item;
        }
        return $items;
    }

    /** @return array<string,mixed>|\WP_Error */
    public function get(string $id)
    {
        $post = get_post((int) $id);
        if (! $post) {
            return new \WP_Error('asm_resource_not_found', 'Nie znaleziono wpisu.', array('status' => 404));
        }

        $data = $this->publicPost($post);
        $data['meta'] = $this->redactedMeta(get_post_meta((int) $post->ID));
        $data['terms'] = $this->terms((int) $post->ID, (string) $post->post_type);
        return $data;
    }

    /** @return array<string,mixed> */
    public function snapshot(array $target): array
    {
        $post = get_post((int) ($target['id'] ?? 0));
        if (! $post) {
            if ($this->mode === 'create') {
                return array('exists' => false);
            }
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono wpisu.');
        }

        $snapshot = array(
            'exists' => true,
            'post' => get_object_vars($post),
            'meta' => get_post_meta((int) $post->ID),
            'terms' => $this->terms((int) $post->ID, (string) $post->post_type),
            'modified_gmt' => (string) $post->post_modified_gmt,
        );
        if ($this->mode === 'delete') {
            $snapshot['comments'] = $this->comments((int) $post->ID);
        }
        return $snapshot;
    }

    /**
     * Podgląd i wykonanie: create i update nie przyjmują pól, których nie zapiszą.
     * Wcześniej pole meta w content.update znikało bez błędu, a weryfikacja zwracała verified.
     */
    /**
     * Rewizja i autozapis nie są celem zmian: WordPress kieruje część ich metadanych (np. przypisy) do wpisu nadrzędnego,
     * więc zapis i cofnięcie zmieniłyby opublikowany wpis poza kopią i strażnikiem.
     */
    private function assertNotRevision(int $postId): void
    {
        $post = $postId > 0 ? get_post($postId) : null;
        // Także kosz: czas przeniesienia do kosza trafiłby do wpisu nadrzędnego i skrócił jego pobyt w koszu.
        if ($this->mode !== 'create' && $post && $post->post_type === 'revision') {
            throw new OperationFailure('asm_unsupported_target', 'Rewizji ani autozapisu nie zmienia się i nie usuwa przez połączenie AI. Zmień wpis nadrzędny.');
        }
    }

    public function snapshotWithChange(array $target, array $change): array
    {
        $this->assertNotRevision((int) ($target['id'] ?? 0));
        if ($this->mode === 'create' || $this->mode === 'update') {
            $this->assertSupportedChange($change);
        }
        if ($this->mode === 'delete') {
            $this->deleteForce((int) ($target['id'] ?? 0), $change);
        }
        if ($this->mode === 'meta') {
            $this->metaKey($change);
        }
        if ($this->mode === 'replace' && (string) ($change['old'] ?? '') === '') {
            throw new OperationFailure('asm_invalid_search_value', 'Szukana wartość nie może być pusta.');
        }
        return $this->snapshot($target);
    }

    /**
     * Bez force: true wpis idzie do kosza. Wpis już w koszu albo bez kosza wymaga jawnego force,
     * bo wp_trash_post i wp_delete_post kasują wtedy trwale.
     */
    private function deleteForce(int $postId, array $change): bool
    {
        $force = $change['force'] ?? false;
        if (! is_bool($force)) {
            throw new OperationFailure('asm_invalid_force', 'Pole force musi być wartością logiczną true albo false.');
        }
        $post = get_post($postId);
        if ($force || ! $post) {
            return $force;
        }
        if ($post->post_status === 'trash') {
            throw new OperationFailure('asm_already_trashed', 'Wpis jest już w koszu. Trwałe usunięcie wymaga force: true.');
        }
        if (! EMPTY_TRASH_DAYS || ($post->post_type === 'attachment' && ! MEDIA_TRASH)) {
            throw new OperationFailure('asm_trash_disabled', 'Kosz jest wyłączony dla tego wpisu. Trwałe usunięcie wymaga force: true.');
        }
        return false;
    }

    private function metaKey(array $change): string
    {
        $key = (string) ($change['meta_key'] ?? '');
        if ($key === '') {
            throw new OperationFailure('asm_invalid_meta_key', 'Brak klucza metadanych.');
        }
        if (empty($change['delete']) && ! array_key_exists('value', $change)) {
            throw new OperationFailure('asm_invalid_meta', 'Brak pola value. Usunięcie klucza wymaga delete: true.');
        }
        return $key;
    }

    public function apply(array $target, array $change)
    {
        $this->wrote = false;
        if ($this->mode === 'create' || $this->mode === 'update') {
            $this->assertSupportedChange($change);
        }
        if ($this->mode === 'create') {
            // Terminy sprawdzone przed zapisem: błędny identyfikator nie zostawia wpisu bez śladu w operacji.
            $terms = $this->resolveTerms((string) ($change['post_type'] ?? 'post'), $change, true);
            $result = $this->savePost($this->allowedPostFields($change));
            $this->assertWordPressResult($result, 'asm_content_create_failed');
            try {
                $this->applyChangeMeta((int) $result, $change);
                $this->assignTerms((int) $result, $terms);
            } catch (\Throwable $error) {
                // Operacja nie dostanie identyfikatora: bez sprzątania zostaje wpis sierota, a ponowienie tworzy duplikat.
                // Załącznika nie kasujemy nigdy: jego usunięcie skasowałoby plik z dysku.
                if (get_post_type((int) $result) !== 'attachment') {
                    wp_delete_post((int) $result, true);
                }
                throw $error;
            }
            return array('target' => array('id' => (int) $result));
        }

        $postId = (int) ($target['id'] ?? 0);
        $this->assertNotRevision($postId);
        if ($this->mode === 'delete') {
            if (! ($this->deleteForce($postId, $change) ? wp_delete_post($postId, true) : wp_trash_post($postId))) {
                throw new OperationFailure('asm_content_delete_failed', 'Nie udało się usunąć wpisu.');
            }
            return;
        }

        if ($this->mode === 'replace') {
            $this->applyExactReplacement($postId, $change);
            return;
        }

        if ($this->mode === 'meta') {
            $key = $this->metaKey($change);
            if (! empty($change['delete'])) {
                delete_post_meta($postId, $key);
            } else {
                update_post_meta($postId, $key, wp_slash($change['value'] ?? null));
            }
            return;
        }

        $terms = array_key_exists('terms', $change) ? $this->resolveTerms((string) get_post_type($postId), $change, true) : array();
        $fields = $this->allowedPostFields($change);
        if ($fields) {
            if (($fields['post_status'] ?? '') !== 'future' && isset($fields['post_date']) && ! isset($fields['post_date_gmt'])) {
                $fields['post_date_gmt'] = get_gmt_from_date((string) $fields['post_date']);
            }
            // Bez edit_date WordPress kasuje datę szkicu: zaplanowany wpis publikował się od razu.
            if (isset($fields['post_date']) || isset($fields['post_date_gmt'])) {
                $fields['edit_date'] = true;
            }
            $fields['ID'] = $postId;
            $result = $this->savePost($fields);
            $this->assertWordPressResult($result, 'asm_content_update_failed');
        } elseif (! get_post($postId)) {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono wpisu.');
        }
        // Flaga dopiero po wykonanym zapisie: sam odczyt wpisu niczego nie zmienił.
        $this->wrote = (bool) $fields;
        $this->applyChangeMeta($postId, $change);
        $this->assignTerms($postId, $terms);
        return null;
    }

    /** WordPress zamienia future na publish, gdy do terminu pozostało mniej niż 60 sekund. */
    private static function scheduleFields(array $fields): array
    {
        if (($fields['post_status'] ?? '') !== 'future') {
            return $fields;
        }
        $utc = new \DateTimeZone('UTC');
        $zone = wp_timezone();
        $format = 'Y-m-d H:i:s';
        $dates = array();
        foreach (array('post_date' => $zone, 'post_date_gmt' => $utc) as $key => $tz) {
            if (! array_key_exists($key, $fields)) {
                continue;
            }
            $raw = is_string($fields[$key]) ? str_replace('T', ' ', $fields[$key]) : '';
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $raw, $tz);
            if (! $date || $date->format($format) !== $raw) {
                throw new OperationFailure('asm_invalid_schedule', 'Nieprawidłowa data publikacji. Użyj formatu RRRR-MM-DD GG:MM:SS.');
            }
            $dates[$key] = $date;
        }
        $when = $dates['post_date_gmt'] ?? $dates['post_date'] ?? null;
        if (! $when || $when->getTimestamp() - time() < MINUTE_IN_SECONDS) {
            throw new OperationFailure('asm_invalid_schedule', 'Podaj termin publikacji odległy o co najmniej minutę. Przygotuj nowy podgląd z późniejszą datą.');
        }
        $local = $when->setTimezone($zone)->format($format);
        if (isset($dates['post_date']) && $dates['post_date']->format($format) !== $local) {
            throw new OperationFailure('asm_invalid_schedule', 'Lokalna data publikacji i data UTC nie wskazują tego samego terminu.');
        }
        $fields['post_date'] = $local;
        $fields['post_date_gmt'] = $when->setTimezone($utc)->format($format);
        return $fields;
    }

    /** @return int|\WP_Error */
    private function savePost(array $fields)
    {
        // Ponowna kontrola po podglądzie i rozwiązaniu terminów taksonomii.
        $fields = self::scheduleFields($fields);
        $scheduled = ($fields['post_status'] ?? '') === 'future';
        if ($scheduled) {
            // Także gdy w trakcie zapisu upłynie graniczna sekunda, nie publikuj przed terminem.
            $guard = static function (array $data, array $postarr, array $raw) use ($fields): array {
                if (($raw['post_status'] ?? '') === 'future'
                    && (int) ($raw['ID'] ?? 0) === (int) ($fields['ID'] ?? 0)
                    && ($data['post_status'] !== 'future' || $data['post_date_gmt'] !== $fields['post_date_gmt'])) {
                    throw new OperationFailure('asm_invalid_schedule', 'WordPress zmienił termin lub status publikacji. Wybierz późniejszy termin.');
                }
                return $data;
            };
            add_filter('wp_insert_post_data', $guard, PHP_INT_MAX, 3);
        }
        try {
            return $this->mode === 'create'
                ? wp_insert_post(wp_slash($fields), true)
                : wp_update_post(wp_slash($fields), true);
        } finally {
            if ($scheduled) {
                remove_filter('wp_insert_post_data', $guard, PHP_INT_MAX);
            }
        }
    }

    /** @param mixed $value */
    public static function fieldMatches(object $post, string $key, $value): bool
    {
        // Slug ma własne reguły (pusty, wyliczany z tytułu, sufiks): porównanie dosłowne by je ominęło.
        if (($key !== 'post_name' && (string) $post->{$key} === (string) $value) || self::matchesAsSaved($post, $key, (string) $value)) {
            return true;
        }
        // WordPress planuje publish z odległą datą. Nie traktuj wcześniejszej publikacji jako udanego planu.
        return $key === 'post_status' && $value === 'publish' && $post->post_status === 'future';
    }

    /** Porównanie po normalizacji, którą wp_insert_post robi przy zapisie: slug, data, filtry pola, emoji. */
    private static function matchesAsSaved(object $post, string $key, string $value): bool
    {
        $stored = (string) $post->{$key};
        if ($key === 'post_name') {
            $slug = sanitize_title($value);
            // Pusty slug WordPress wylicza z tytułu (szkic zostaje z pustym: to łapie porównanie dosłowne), zajęty dostaje sufiks liczbowy.
            if ($slug === '') {
                if (in_array((string) $post->post_status, array('draft', 'pending', 'auto-draft'), true)) {
                    return $stored === '';
                }
                // Bez tytułu dającego slug rdzeń bierze identyfikator wpisu.
                $slug = (string) sanitize_title((string) $post->post_title, (string) $post->ID);
            }
            // Sufiks liczbowy tylko wtedy, gdy WordPress naprawdę by go nadał (slug zajęty przez inny wpis).
            return $slug !== '' && ($stored === $slug
                || $stored === wp_unique_post_slug($slug, (int) $post->ID, (string) $post->post_status, (string) $post->post_type, (int) ($post->post_parent ?? 0)));
        }
        if ($key === 'post_date' || $key === 'post_date_gmt') {
            $date = $value === '' ? false : date_create($value);
            return $date !== false && $stored === $date->format('Y-m-d H:i:s');
        }
        $saved = (string) wp_unslash(sanitize_post_field($key, wp_slash($value), (int) $post->ID, 'db'));
        return $stored === $saved || $stored === wp_encode_emoji($saved);
    }

    public function verify(array $target, array $change): ?bool
    {
        $postId = (int) ($target['id'] ?? 0);
        $post = get_post($postId);
        if ($this->mode === 'delete') {
            return ($change['force'] ?? false) === true ? $post === null : $post !== null && $post->post_status === 'trash';
        }
        if ($this->mode === 'create') {
            if (! $post) {
                return false;
            }
            return $this->changeVerdict($post, $change);
        }
        if (! $post) {
            return false;
        }
        if ($this->mode === 'meta') {
            $key = (string) ($change['meta_key'] ?? '');
            if (! empty($change['delete'])) {
                return ! metadata_exists('post', $postId, $key);
            }
            return $this->storedMetaMatches($postId, $key, $change['value'] ?? null);
        }
        if ($this->mode === 'replace') {
            $field = $this->fieldName((string) ($change['field'] ?? 'post_content'));
            $done = $this->replaced[$postId . '|' . md5(serialize($change))] ?? null;
            return $done === null ? null : self::matchesAsSaved($post, $field, $done);
        }

        return $this->changeVerdict($post, $change);
    }

    /** Po przerwaniu żądania dowodem jest całe pole z kopii, nie liczba wystąpień nowego fragmentu. */
    public function verifyReplacementFromSnapshot(array $target, array $change, array $snapshot): ?bool
    {
        $id = (int) ($target['id'] ?? 0);
        $field = $this->fieldName((string) ($change['field'] ?? 'post_content'));
        $before = $snapshot['post'][$field] ?? null;
        if ($id <= 0 || (int) ($snapshot['post']['ID'] ?? 0) !== $id || ! is_string($before)) {
            return null;
        }
        $expected = self::replacement($before, $change);
        if ($expected === $before) {
            return null;
        }
        clean_post_cache($id);
        $post = get_post($id);
        if (! $post) {
            return null;
        }
        if ((string) $post->{$field} === $before) {
            return false;
        }
        return self::matchesAsSaved($post, $field, $expected) ? true : null;
    }

    /**
     * Pola, metadane i terminy po zapisie. Slug z innym sufiksem liczbowym niż nadałby teraz WordPress daje null:
     * przy ponownej weryfikacji przerwanej operacji zajętość sluga mogła się zmienić i poprawny zapis wyglądałby na błąd.
     */
    private function changeVerdict(object $post, array $change): ?bool
    {
        $ambiguous = false;
        foreach ($this->allowedPostFields($change) as $key => $value) {
            if (self::fieldMatches($post, $key, $value)) {
                continue;
            }
            if ($key !== 'post_name' || ! self::slugWithSuffix($post, (string) $value)) {
                return false;
            }
            $ambiguous = true;
        }
        if (! $this->changeMetaMatches((int) $post->ID, $change) || ! $this->changeTermsMatch($post, $change)) {
            return false;
        }
        return $ambiguous ? null : true;
    }

    private static function slugWithSuffix(object $post, string $value): bool
    {
        $slug = sanitize_title($value);
        if ($slug === '') {
            $slug = (string) sanitize_title((string) $post->post_title, (string) $post->ID);
        }
        if (in_array($post->post_status, array('draft', 'pending', 'auto-draft'), true)
            || $slug === '' || preg_match('/^(.+)-([2-9]|[1-9][0-9]+)$/D', (string) $post->post_name, $parts) !== 1) {
            return false;
        }
        // Długi slug WordPress skraca tak, żeby z sufiksem mieścił się w 200 znakach.
        return $parts[1] === $slug || (function_exists('_truncate_post_slug') && $parts[1] === _truncate_post_slug($slug, 200 - strlen($parts[2]) - 1));
    }

    public function rollback(array $target, array $snapshot): void
    {
        $postId = (int) ($target['id'] ?? 0);
        if (empty($snapshot['exists'])) {
            if ($postId > 0) {
                wp_delete_post($postId, true);
            }
            return;
        }

        $post = (array) $snapshot['post'];
        $post['ID'] = (int) $post['ID'];
        global $wpdb;
        if (get_post($postId) === null) {
            $columns = array_map('strval', (array) $wpdb->get_col("DESCRIBE {$wpdb->posts}", 0));
            $record = array_intersect_key($post, array_flip($columns));
            if ($wpdb->insert($wpdb->posts, $record) === false) {
                throw new OperationFailure('asm_content_rollback_failed', 'Nie udało się odtworzyć wpisu.');
            }
        } else {
            // Wyjście z kosza przywraca też komentarze wpisu; poprzedni status wraca niżej z kopii.
            if (get_post_status($postId) === 'trash' && (string) $post['post_status'] !== 'trash') {
                wp_untrash_post($postId);
            }
            $result = wp_update_post(wp_slash($post), true);
            $this->assertWordPressResult($result, 'asm_content_rollback_failed');
        }
        $wpdb->update(
            $wpdb->posts,
            array(
                'post_modified' => (string) $post['post_modified'],
                'post_modified_gmt' => (string) $post['post_modified_gmt'],
            ),
            array('ID' => $postId),
            array('%s', '%s'),
            array('%d')
        );

        $currentMeta = get_post_meta($postId);
        foreach (array_keys($currentMeta) as $key) {
            delete_post_meta($postId, (string) $key);
        }
        foreach ((array) $snapshot['meta'] as $key => $values) {
            foreach ((array) $values as $value) {
                add_post_meta($postId, (string) $key, wp_slash(maybe_unserialize($value)));
            }
        }
        foreach ((array) $snapshot['terms'] as $taxonomy => $termIds) {
            wp_set_object_terms($postId, array_map('intval', (array) $termIds), (string) $taxonomy, false);
        }
        foreach ((array) ($snapshot['comments'] ?? array()) as $commentSnapshot) {
            $comment = (array) ($commentSnapshot['data'] ?? array());
            $commentId = (int) ($comment['comment_ID'] ?? 0);
            if ($commentId <= 0) {
                continue;
            }
            $restoredComment = get_comment($commentId) === null;
            if ($restoredComment) {
                $columns = array_map('strval', (array) $wpdb->get_col("DESCRIBE {$wpdb->comments}", 0));
                $record = array_intersect_key($comment, array_flip($columns));
                if ($wpdb->insert($wpdb->comments, $record) === false) {
                    throw new OperationFailure('asm_content_rollback_failed', 'Nie udało się odtworzyć komentarza wpisu.');
                }
            }
            if ($restoredComment) {
                foreach ((array) ($commentSnapshot['meta'] ?? array()) as $key => $values) {
                    foreach ((array) $values as $value) {
                        add_comment_meta($commentId, (string) $key, wp_slash(maybe_unserialize($value)));
                    }
                }
            }
            clean_comment_cache($commentId);
        }
        wp_update_comment_count_now($postId);
        clean_post_cache($postId);
    }

    /** @return array<int,array<string,mixed>> */
    private function comments(int $postId): array
    {
        $snapshots = array();
        $comments = get_comments(array(
            'post_id' => $postId,
            'status' => 'all',
            'orderby' => 'comment_ID',
            'order' => 'ASC',
        ));
        foreach ($comments as $comment) {
            $snapshots[] = array(
                'data' => get_object_vars($comment),
                'meta' => get_comment_meta((int) $comment->comment_ID),
            );
        }
        return $snapshots;
    }

    /** @param object $post
     *  @return array<string,mixed>
     */
    private function publicPost(object $post): array
    {
        return array(
            'id' => (int) $post->ID,
            'type' => (string) $post->post_type,
            'status' => (string) $post->post_status,
            'title' => (string) $post->post_title,
            'content' => (string) $post->post_content,
            'excerpt' => (string) $post->post_excerpt,
            'slug' => (string) $post->post_name,
            'author' => (int) $post->post_author,
            'date' => (string) $post->post_date,
            'date_gmt' => (string) $post->post_date_gmt,
            'modified_gmt' => (string) $post->post_modified_gmt,
        );
    }

    /** @return array<string,mixed> */
    private function allowedPostFields(array $change): array
    {
        return array_intersect_key($change, array_flip($this->postFieldNames()));
    }

    /**
     * Pola create i update: pola wpisu, meta {klucz: wartość} (null usuwa klucz)
     * oraz terms {taksonomia: [identyfikator albo nazwa]}. Nieznane pole to błąd, nie ciche pominięcie.
     */
    private function assertSupportedChange(array $change): void
    {
        self::scheduleFields($change);
        // Załącznik ma własne akcje media.* (usunięcie wpisu-załącznika kasuje plik z dysku), rewizje tworzy sam WordPress.
        if (array_key_exists('post_type', $change)) {
            $type = $change['post_type'];
            // WordPress sam normalizuje nazwę typu (sanitize_key): „Attachment” stałby się załącznikiem. Przyjmujemy tylko zapis kanoniczny.
            if (! is_string($type) || $type === '' || $type === '0' || $type !== preg_replace('/[^a-z0-9_\-]/', '', strtolower($type))) {
                throw new OperationFailure('asm_invalid_field', 'Pole post_type musi być nazwą typu zapisaną małymi literami, bez spacji i znaków specjalnych.');
            }
            if ($type === 'attachment' || $type === 'revision') {
                throw new OperationFailure('asm_unsupported_target', 'Typu attachment ani revision nie ustawia się akcjami content.*. Pliki obsługują akcje media.*.');
            }
        }
        $allowed = array_merge($this->postFieldNames(), array('meta', 'terms'));
        $unknown = array_values(array_diff(array_map('strval', array_keys($change)), $allowed));
        if ($unknown) {
            throw new OperationFailure(
                'asm_unsupported_field',
                'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Metadane podaj w polu meta jako {klucz: wartość}, kategorie i tagi w polu terms jako {category: [...], post_tag: [...]}.'
            );
        }
        $this->requestedTerms($change);
        if (! array_key_exists('meta', $change)) {
            if ($this->mode === 'update' && ! $this->allowedPostFields($change) && ! array_key_exists('terms', $change)) {
                throw new OperationFailure('asm_empty_change', 'Zmiana nie zawiera żadnego pola do zapisu.');
            }
            return;
        }
        $meta = $change['meta'];
        if (! is_array($meta) || $meta === array() || array_is_list($meta)) {
            throw new OperationFailure('asm_invalid_meta', 'Pole meta musi być niepustym obiektem {klucz: wartość}.');
        }
        if (count($meta) > self::CHANGE_META_LIMIT) {
            throw new OperationFailure('asm_invalid_meta', 'Najwyżej ' . self::CHANGE_META_LIMIT . ' kluczy meta w jednej operacji.');
        }
        foreach (array_keys($meta) as $key) {
            if (preg_match('/^[A-Za-z0-9_\-]{1,191}$/', (string) $key) !== 1) {
                throw new OperationFailure('asm_invalid_meta_key', 'Nieprawidłowy klucz metadanych: ' . (string) $key . '.');
            }
        }
    }

    /** @return array<int,string> */
    private function postFieldNames(): array
    {
        return array(
            'post_type', 'post_status', 'post_title', 'post_content', 'post_excerpt',
            'post_name', 'post_author', 'post_parent', 'menu_order', 'comment_status',
            'ping_status', 'post_date', 'post_date_gmt',
        );
    }

    private function applyChangeMeta(int $postId, array $change): void
    {
        if (! isset($change['meta']) || ! is_array($change['meta'])) {
            return;
        }
        foreach ($change['meta'] as $key => $value) {
            // false to brak zmiany albo błąd: wtedy nic nie zapisano.
            $done = $value === null
                ? delete_post_meta($postId, (string) $key)
                : update_post_meta($postId, (string) $key, wp_slash($value));
            $this->wrote = $this->wrote || $done !== false;
        }
    }

    /**
     * Pole terms: {taksonomia: [identyfikator albo nazwa]}. Lista zastępuje przypisania w tej taksonomii.
     *
     * @return array<string,array<int,int|string>>
     */
    private function requestedTerms(array $change): array
    {
        if (! array_key_exists('terms', $change)) {
            return array();
        }
        $terms = $change['terms'];
        $valid = is_array($terms) && $terms !== array() && ! array_is_list($terms);
        foreach ($valid ? $terms : array() as $items) {
            $valid = $valid && is_array($items) && array_is_list($items) && count($items) <= 100;
            foreach ($valid ? $items : array() as $item) {
                $valid = $valid && ((is_int($item) && $item > 0) || (is_string($item) && trim($item) !== '' && strlen($item) <= 200));
            }
        }
        if (! $valid) {
            throw new OperationFailure('asm_invalid_terms', 'Pole terms musi być obiektem {taksonomia: [identyfikator albo nazwa]}, najwyżej 100 pozycji w taksonomii.');
        }
        return $terms;
    }

    /**
     * Zamienia terms na identyfikatory. Nazwa bez terminu tworzy go tylko przy $create.
     * shortcut: cofnięcie operacji nie usuwa terminów utworzonych po nazwie; zmienić, gdy puste terminy zaczną przeszkadzać.
     *
     * @return array<string,array<int,int>>
     */
    private function resolveTerms(string $postType, array $change, bool $create): array
    {
        $resolved = array();
        foreach ($this->requestedTerms($change) as $taxonomy => $items) {
            $taxonomy = (string) $taxonomy;
            $object = get_taxonomy($taxonomy);
            if (! $object || ! is_object_in_taxonomy($postType, $taxonomy) || ! current_user_can($object->cap->assign_terms)) {
                throw new OperationFailure('asm_term_forbidden', 'Taksonomia ' . $taxonomy . ' nie należy do tego typu wpisu albo brak uprawnienia do przypisywania.');
            }
            $ids = array();
            foreach ($items as $item) {
                $term = is_int($item)
                    ? get_term($item, $taxonomy)
                    : (get_term_by('name', $item, $taxonomy) ?: get_term_by('slug', $item, $taxonomy));
                if (! $term instanceof \WP_Term && is_string($item) && $create && current_user_can($object->cap->manage_terms)) {
                    $created = wp_insert_term(wp_slash($item), $taxonomy);
                    $this->assertWordPressResult($created, 'asm_term_create_failed');
                    $term = get_term((int) $created['term_id'], $taxonomy);
                }
                if (! $term instanceof \WP_Term) {
                    throw new OperationFailure('asm_term_missing', 'Nie ma takiego terminu w taksonomii ' . $taxonomy . ': ' . $item . '.');
                }
                $ids[] = (int) $term->term_id;
            }
            $ids = array_values(array_unique($ids));
            sort($ids);
            $resolved[$taxonomy] = $ids;
        }
        return $resolved;
    }

    /** @param array<string,array<int,int>> $terms */
    private function assignTerms(int $postId, array $terms): void
    {
        foreach ($terms as $taxonomy => $ids) {
            $result = wp_set_object_terms($postId, $ids, $taxonomy, false);
            if (is_wp_error($result)) {
                throw new OperationFailure('asm_term_write_failed', $result->get_error_message());
            }
            $this->wrote = true;
        }
    }

    private function changeTermsMatch(object $post, array $change): bool
    {
        try {
            $expected = $this->resolveTerms((string) $post->post_type, $change, false);
        } catch (OperationFailure $error) {
            return false;
        }
        foreach ($expected as $taxonomy => $ids) {
            $assigned = wp_get_object_terms((int) $post->ID, $taxonomy, array('fields' => 'ids'));
            if (is_wp_error($assigned)) {
                return false;
            }
            $assigned = array_map('intval', (array) $assigned);
            sort($assigned);
            if ($assigned !== $ids) {
                return false;
            }
        }
        return true;
    }

    private function changeMetaMatches(int $postId, array $change): bool
    {
        if (! isset($change['meta']) || ! is_array($change['meta'])) {
            return true;
        }
        foreach ($change['meta'] as $key => $value) {
            if ($value === null) {
                if (metadata_exists('post', $postId, (string) $key)) {
                    return false;
                }
            } elseif (! $this->storedMetaMatches($postId, (string) $key, $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Ścisłe porównanie z tym, co WordPress oddaje z bazy: klucz musi istnieć, a wartość
     * po zapisie (skalary jako tekst, tablice i obiekty po serializacji) musi być identyczna.
     * Luźne == uznawało "01" za "1", a brak klucza za zapisany pusty tekst.
     *
     * @param mixed $expected
     */
    private function storedMetaMatches(int $postId, string $key, $expected): bool
    {
        if (! metadata_exists('post', $postId, $key)) {
            return false;
        }
        $stored = get_post_meta($postId, $key, true);
        if (is_array($expected) || is_object($expected)) {
            return (is_array($stored) || is_object($stored)) && serialize($stored) === serialize($expected);
        }
        return is_string($stored) && $stored === self::scalarAsStored($expected);
    }

    /**
     * Postać tekstowa skalara po zapisie w postmeta i odczycie z bazy.
     *
     * @param mixed $value
     */
    private static function scalarAsStored($value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }
        return (string) $value;
    }

    private function applyExactReplacement(int $postId, array $change): void
    {
        $post = get_post($postId);
        if (! $post) {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono wpisu.');
        }
        $field = $this->fieldName((string) ($change['field'] ?? 'post_content'));
        $content = (string) $post->{$field};
        $result = self::replacement($content, $change);
        $update = array('ID' => $postId, $field => $result);
        $this->assertWordPressResult(wp_update_post(wp_slash($update), true), 'asm_content_update_failed');
        $this->replaced[$postId . '|' . md5(serialize($change))] = $result;
    }

    private static function replacement(string $content, array $change): string
    {
        if (! empty($change['content_hash']) && ! hash_equals((string) $change['content_hash'], hash('sha256', $content))) {
            throw new OperationFailure('asm_conflict', 'Treść zmieniła się od czasu podglądu.');
        }
        $result = ExactReplacement::apply(
            $content,
            (string) ($change['old'] ?? ''),
            (string) ($change['new'] ?? ''),
            (int) ($change['expected_occurrences'] ?? 1)
        );
        if ($result instanceof \WP_Error) {
            throw new OperationFailure($result->get_error_code(), $result->get_error_message());
        }
        return $result;
    }

    private function fieldName(string $field): string
    {
        $map = array(
            'title' => 'post_title',
            'content' => 'post_content',
            'excerpt' => 'post_excerpt',
            'post_title' => 'post_title',
            'post_content' => 'post_content',
            'post_excerpt' => 'post_excerpt',
        );
        if (! isset($map[$field])) {
            throw new OperationFailure('asm_invalid_content_field', 'Pole nie obsługuje dokładnej podmiany.');
        }
        return $map[$field];
    }

    /** @return array<string,array<int,int>> */
    private function terms(int $postId, string $postType): array
    {
        $result = array();
        foreach (get_object_taxonomies($postType) as $taxonomy) {
            $ids = wp_get_object_terms($postId, $taxonomy, array('fields' => 'ids'));
            if (! is_wp_error($ids)) {
                $result[(string) $taxonomy] = array_map('intval', (array) $ids);
            }
        }
        return $result;
    }

    /** @return array<string,mixed> */
    private function redactedMeta(array $meta): array
    {
        foreach ($meta as $key => $value) {
            if (self::isRedactedMetaKey((string) $key)) {
                $meta[$key] = '[REDACTED]';
            }
        }
        return $meta;
    }

    public static function isRedactedMetaKey(string $key): bool
    {
        if (in_array($key, self::PUBLIC_META_KEYS, true)) {
            return false;
        }
        return preg_match('/pass|password|secret|token|key|salt|session/i', $key) === 1;
    }

    /**
     * Lista meta do dołączenia w list(): dokładne nazwy, bez wzorców, najwyżej LIST_META_LIMIT.
     *
     * @param mixed $raw
     * @return array<int,string>
     */
    private function listMetaKeys($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (! is_array($raw)) {
            return array();
        }
        $keys = array();
        foreach ($raw as $key) {
            $key = trim((string) $key);
            if ($key !== '' && preg_match('/^[A-Za-z0-9_\-]{1,191}$/', $key) === 1) {
                $keys[$key] = $key;
            }
        }
        return array_slice(array_values($keys), 0, self::LIST_META_LIMIT);
    }

    /** @param mixed $result */
    private function assertWordPressResult($result, string $fallbackCode): void
    {
        if (is_wp_error($result)) {
            throw new OperationFailure($result->get_error_code() ?: $fallbackCode, $result->get_error_message());
        }
        if (! $result) {
            throw new OperationFailure($fallbackCode, 'Operacja WordPressa nie powiodła się.');
        }
    }
}
