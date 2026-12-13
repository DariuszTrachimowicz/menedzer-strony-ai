<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Operations\OperationFailure;

final class CommentResource
{
    private string $mode;

    public function __construct(string $mode = 'update')
    {
        $this->mode = $mode;
    }

    public function list(array $params = array()): array
    {
        return array_map('get_object_vars', get_comments(array(
            'number' => max(1, min(100, (int) ($params['per_page'] ?? 20))),
            'offset' => (max(1, (int) ($params['page'] ?? 1)) - 1) * max(1, (int) ($params['per_page'] ?? 20)),
            'status' => $params['status'] ?? 'all',
        )));
    }

    /** @return array<string,mixed>|\WP_Error */
    public function get(string $id)
    {
        $comment = get_comment((int) $id);
        return $comment ? get_object_vars($comment) : new \WP_Error(
            'asm_resource_not_found',
            'Nie znaleziono komentarza.',
            array('status' => 404)
        );
    }

    public function snapshot(array $target): array
    {
        $comment = get_comment((int) ($target['id'] ?? 0));
        if (! $comment) {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono komentarza.');
        }
        return array('comment' => get_object_vars($comment), 'meta' => get_comment_meta((int) $comment->comment_ID));
    }

    /** Podgląd i wykonanie: błędna zmiana daje błąd przed zapisem, nie ciche pominięcie pola. */
    public function snapshotWithChange(array $target, array $change): array
    {
        $snapshot = $this->snapshot($target);
        if ($this->mode === 'delete') {
            $this->deleteForce((int) ($target['id'] ?? 0), $change);
        } else {
            $this->updateFields($change);
        }
        return $snapshot;
    }

    /**
     * Bez force: true komentarz idzie do kosza. Komentarz już w koszu albo wyłączony kosz wymaga jawnego force,
     * bo wp_trash_comment i wp_delete_comment kasują wtedy trwale.
     */
    private function deleteForce(int $commentId, array $change): bool
    {
        $force = $change['force'] ?? false;
        if (! is_bool($force)) {
            throw new OperationFailure('asm_invalid_force', 'Pole force musi być wartością logiczną true albo false.');
        }
        $comment = get_comment($commentId);
        if ($force || ! $comment) {
            return $force;
        }
        if ($comment->comment_approved === 'trash') {
            throw new OperationFailure('asm_already_trashed', 'Komentarz jest już w koszu. Trwałe usunięcie wymaga force: true.');
        }
        if (! EMPTY_TRASH_DAYS) {
            throw new OperationFailure('asm_trash_disabled', 'Kosz jest wyłączony. Trwałe usunięcie wymaga force: true.');
        }
        return false;
    }

    /** @return array<string,mixed> */
    private function updateFields(array $change): array
    {
        $allowed = array(
            'comment_content', 'comment_approved', 'comment_author', 'comment_author_email',
            'comment_author_url', 'comment_parent', 'comment_post_ID',
        );
        $unknown = array_values(array_diff(array_map('strval', array_keys($change)), $allowed));
        if ($unknown) {
            throw new OperationFailure('asm_unsupported_field', 'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Dozwolone: ' . implode(', ', $allowed) . '.');
        }
        if (! $change) {
            throw new OperationFailure('asm_empty_change', 'Zmiana nie zawiera żadnego pola do zapisu.');
        }
        return $change;
    }

    public function apply(array $target, array $change): void
    {
        $commentId = (int) ($target['id'] ?? 0);
        if ($this->mode === 'delete') {
            if (! ($this->deleteForce($commentId, $change) ? wp_delete_comment($commentId, true) : wp_trash_comment($commentId))) {
                throw new OperationFailure('asm_comment_delete_failed', 'Nie udało się usunąć komentarza.');
            }
            return;
        }
        $fields = $this->updateFields($change);
        $fields['comment_ID'] = $commentId;
        // Wynik 0 to brak zmienionych wierszy (wartości już takie były), nie błąd: rozstrzyga verify.
        $result = wp_update_comment(wp_slash($fields), true);
        if (is_wp_error($result) || $result === false) {
            throw new OperationFailure('asm_comment_update_failed', 'Nie udało się zmienić komentarza.');
        }
    }

    public function verify(array $target, array $change): ?bool
    {
        $comment = get_comment((int) ($target['id'] ?? 0));
        if ($this->mode === 'delete') {
            return ($change['force'] ?? false) === true ? $comment === null : $comment !== null && $comment->comment_approved === 'trash';
        }
        if (! $comment) {
            return false;
        }
        foreach ($change as $key => $value) {
            if (! property_exists($comment, (string) $key)) {
                continue;
            }
            $stored = (string) $comment->{$key};
            $saved = $this->asSaved($comment, (string) $key, (string) $value);
            if ($stored !== (string) $value && $stored !== $saved && $stored !== wp_encode_emoji($saved)) {
                return false;
            }
        }
        return true;
    }

    /** Wartość pola po normalizacji, którą wp_update_comment robi przy zapisie (status, filtry pól). */
    private function asSaved(object $comment, string $key, string $value): string
    {
        if ($key === 'comment_approved') {
            return array('approve' => '1', 'hold' => '0')[$value] ?? $value;
        }
        $filters = array(
            'comment_author' => 'pre_comment_author_name', 'comment_content' => 'pre_comment_content',
            'comment_author_url' => 'pre_comment_author_url', 'comment_author_email' => 'pre_comment_author_email',
        );
        if (! isset($filters[$key])) {
            return $value;
        }
        // Jak w wp_update_comment: treść autora bez unfiltered_html przechodzi dodatkowo przez kses.
        $kses = $key === 'comment_content' && ! has_filter('pre_comment_content', 'wp_filter_kses')
            && ! user_can((int) $comment->user_id, 'unfiltered_html');
        if ($kses) {
            add_filter('pre_comment_content', 'wp_filter_kses');
        }
        $saved = (string) wp_unslash(apply_filters($filters[$key], wp_slash($value)));
        if ($kses) {
            remove_filter('pre_comment_content', 'wp_filter_kses');
        }
        return $key === 'comment_content' ? (string) apply_filters('comment_save_pre', $saved) : $saved;
    }

    public function rollback(array $target, array $snapshot): void
    {
        $data = (array) $snapshot['comment'];
        $data['comment_ID'] = (int) $data['comment_ID'];
        $commentId = (int) $data['comment_ID'];
        // Wyjście z kosza własną drogą WordPressa; status i meta z kopii wracają niżej.
        if (wp_get_comment_status($commentId) === 'trash' && (string) $data['comment_approved'] !== 'trash') {
            wp_untrash_comment($commentId);
        }
        if (get_comment($commentId) === null) {
            global $wpdb;
            $columns = array_map('strval', (array) $wpdb->get_col("DESCRIBE {$wpdb->comments}", 0));
            $record = array_intersect_key($data, array_flip($columns));
            if ($wpdb->insert($wpdb->comments, $record) === false) {
                throw new OperationFailure('asm_comment_rollback_failed', 'Nie udało się odtworzyć komentarza.');
            }
        } else {
            $result = wp_update_comment(wp_slash($data), true);
            if (is_wp_error($result)) {
                throw new OperationFailure('asm_comment_rollback_failed', $result->get_error_message());
            }
        }
        foreach (array_keys(get_comment_meta($commentId)) as $key) {
            delete_comment_meta($commentId, (string) $key);
        }
        foreach ((array) ($snapshot['meta'] ?? array()) as $key => $values) {
            foreach ((array) $values as $value) {
                add_comment_meta($commentId, (string) $key, wp_slash(maybe_unserialize($value)));
            }
        }
        clean_comment_cache($commentId);
        wp_update_comment_count_now((int) ($data['comment_post_ID'] ?? 0));
    }
}
