<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Operations\OperationFailure;

final class MenuResource
{
    // Pola pozycji w nazwach wp_update_nav_menu_item z wartościami domyślnymi dla nowej pozycji.
    private const DEFAULTS = array(
        'menu-item-title' => '', 'menu-item-url' => '', 'menu-item-parent-id' => 0, 'menu-item-position' => 0,
        'menu-item-type' => 'custom', 'menu-item-object' => '', 'menu-item-object-id' => 0,
        'menu-item-description' => '', 'menu-item-attr-title' => '', 'menu-item-target' => '',
        'menu-item-classes' => '', 'menu-item-xfn' => '', 'menu-item-status' => 'publish',
    );

    // Nazwy zwracane przez odczyt (get, list) i krótkie odpowiedniki pozostałych pól.
    private const ALIASES = array(
        'title' => 'menu-item-title', 'url' => 'menu-item-url', 'parent' => 'menu-item-parent-id',
        'order' => 'menu-item-position', 'type' => 'menu-item-type', 'object' => 'menu-item-object',
        'object_id' => 'menu-item-object-id', 'description' => 'menu-item-description',
        'attr_title' => 'menu-item-attr-title', 'target' => 'menu-item-target',
        'classes' => 'menu-item-classes', 'xfn' => 'menu-item-xfn', 'status' => 'menu-item-status',
    );

    private string $mode;

    /** @var array<int,array> Stan sprzed zapisu: verify w tym samym żądaniu sprawdza nim pola niezmieniane. */
    private array $before = array();

    public function __construct(string $mode = 'update')
    {
        $this->mode = $mode;
    }

    public function list(array $params = array()): array
    {
        $menus = array();
        foreach (wp_get_nav_menus() as $menu) {
            $menus[] = array(
                'id' => (int) $menu->term_id,
                'name' => (string) $menu->name,
                'slug' => (string) $menu->slug,
                'count' => (int) $menu->count,
                'items' => $this->items((int) $menu->term_id),
            );
        }
        return $menus;
    }

    public function get(string $id)
    {
        $menu = wp_get_nav_menu_object((int) $id);
        if (! $menu) {
            return new \WP_Error('asm_resource_not_found', 'Nie znaleziono menu.', array('status' => 404));
        }
        return array(
            'id' => (int) $menu->term_id,
            'name' => (string) $menu->name,
            'slug' => (string) $menu->slug,
            'items' => $this->items((int) $menu->term_id),
        );
    }

    public function snapshot(array $target): array
    {
        $itemId = (int) ($target['id'] ?? 0);
        // get_post(0) zwraca bieżący wpis globalny, nie brak wpisu.
        $post = $itemId > 0 ? get_post($itemId) : null;
        if ($this->mode === 'create' && (! $post || $post->post_type !== 'nav_menu_item')) {
            return array('exists' => false);
        }
        if (! $post || $post->post_type !== 'nav_menu_item') {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono pozycji menu.');
        }
        return array(
            'exists' => true,
            'post' => get_object_vars($post),
            'meta' => get_post_meta($itemId),
            'terms' => wp_get_object_terms($itemId, 'nav_menu', array('fields' => 'ids')),
        );
    }

    /** Podgląd: nieznane pole, pusta zmiana albo brak menu to błąd przed zapisem. */
    public function snapshotWithChange(array $target, array $change): array
    {
        $snapshot = $this->snapshot($target);
        if ($this->mode !== 'delete') {
            $this->plan($target, $change);
        }
        return $snapshot;
    }

    public function apply(array $target, array $change)
    {
        $itemId = (int) ($target['id'] ?? 0);
        if ($this->mode === 'delete') {
            if ($this->state($itemId) === null) {
                throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono pozycji menu.');
            }
            if (! wp_delete_post($itemId, true)) {
                throw new OperationFailure('asm_menu_delete_failed', 'Nie udało się usunąć pozycji menu.');
            }
            return;
        }
        list($menuId, $args, $state) = $this->plan($target, $change);
        if ($state !== null) {
            $this->before[$itemId] = $state;
        }
        // Pozycję 0 WordPress czyta jako „na koniec menu”: bez prośby o przeniesienie zapisane 0 zostaje, już w samym zapisie.
        $keepZero = $state !== null && $state['menu-item-position'] === 0 && ! array_key_exists('menu-item-position', $this->fields($change));
        $zero = static function (array $data, array $post) use ($itemId): array {
            if ((int) ($post['ID'] ?? 0) === $itemId) {
                $data['menu_order'] = 0;
            }
            return $data;
        };
        if ($keepZero) {
            add_filter('wp_insert_post_data', $zero, 10, 2);
        }
        try {
            $result = wp_update_nav_menu_item($menuId, $this->mode === 'create' ? 0 : $itemId, wp_slash($args));
        } finally {
            if ($keepZero) {
                remove_filter('wp_insert_post_data', $zero, 10);
            }
        }
        if (is_wp_error($result)) {
            throw new OperationFailure($result->get_error_code(), $result->get_error_message());
        }
        if (! $result) {
            throw new OperationFailure('asm_menu_write_failed', 'Nie udało się zapisać pozycji menu.');
        }
        return $this->mode === 'create' ? array('target' => array('id' => (int) $result)) : null;
    }

    public function verify(array $target, array $change): ?bool
    {
        $itemId = (int) ($target['id'] ?? 0);
        $state = $this->state($itemId);
        if ($this->mode === 'delete') {
            return $state === null;
        }
        if ($state === null) {
            return false;
        }
        $fields = $this->fields($change);
        $before = $this->mode === 'create' ? null : ($this->before[$itemId] ?? null);
        $base = $this->mode === 'create' ? self::DEFAULTS : ($before ?? $state);
        unset($base['menus']);
        $expected = $this->stored(array_merge($base, $fields), $itemId);
        // Bez stanu sprzed zapisu (osobne żądanie po wyniku unknown) da się sprawdzić tylko pola zmieniane.
        $keys = $this->mode === 'create' || $before !== null ? array_keys(self::DEFAULTS) : array_keys($fields);
        foreach ($keys as $key) {
            // Pozycję 0 WordPress zamienia na koniec menu.
            if ($key === 'menu-item-position' && $expected[$key] === 0 && ($this->mode === 'create' || array_key_exists($key, $fields))) {
                continue;
            }
            if (trim((string) $expected[$key]) !== trim((string) $state[$key])) {
                return false;
            }
        }
        $menuId = (int) ($target['menu_id'] ?? $change['menu_id'] ?? 0);
        if ($menuId > 0) {
            return in_array($menuId, $state['menus'], true);
        }
        return $this->mode !== 'create' && ($before === null || $state['menus'] === $before['menus']);
    }

    public function rollback(array $target, array $snapshot): void
    {
        if (empty($snapshot['exists'])) {
            $itemId = (int) ($target['id'] ?? 0);
            if ($this->state($itemId) !== null) {
                wp_delete_post($itemId, true);
            }
            return;
        }
        $post = (array) $snapshot['post'];
        $post['ID'] = (int) $post['ID'];
        $itemId = (int) $post['ID'];
        global $wpdb;
        if (get_post($itemId) === null) {
            $columns = array_map('strval', (array) $wpdb->get_col("DESCRIBE {$wpdb->posts}", 0));
            $record = array_intersect_key($post, array_flip($columns));
            if ($wpdb->insert($wpdb->posts, $record) === false) {
                throw new OperationFailure('asm_menu_rollback_failed', 'Nie udało się odtworzyć pozycji menu.');
            }
            clean_post_cache($itemId);
        } else {
            $result = wp_update_post(wp_slash($post), true);
            if (is_wp_error($result)) {
                throw new OperationFailure('asm_menu_rollback_failed', $result->get_error_message());
            }
        }
        $wpdb->update(
            $wpdb->posts,
            array(
                'post_modified' => (string) $post['post_modified'],
                'post_modified_gmt' => (string) $post['post_modified_gmt'],
            ),
            array('ID' => $itemId),
            array('%s', '%s'),
            array('%d')
        );
        foreach (array_keys(get_post_meta($itemId)) as $key) {
            delete_post_meta($itemId, (string) $key);
        }
        foreach ((array) $snapshot['meta'] as $key => $values) {
            foreach ((array) $values as $value) {
                add_post_meta($itemId, (string) $key, wp_slash(maybe_unserialize($value)));
            }
        }
        wp_set_object_terms($itemId, array_map('intval', (array) $snapshot['terms']), 'nav_menu', false);
        clean_post_cache($itemId);
    }

    /**
     * Sprawdza zmianę i zwraca [menu, pełny zestaw pól menu-item-*, stan sprzed zapisu].
     * wp_update_nav_menu_item nadpisuje pominięte pola wartościami domyślnymi, więc update dostaje bieżący stan z nałożoną zmianą.
     */
    private function plan(array $target, array $change): array
    {
        $state = $this->mode === 'create' ? null : $this->state((int) ($target['id'] ?? 0));
        if ($this->mode !== 'create' && $state === null) {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono pozycji menu.');
        }
        $fields = $this->fields($change);
        if (! $fields && ($state === null || ! isset($change['menu_id']))) {
            throw new OperationFailure('asm_empty_change', 'Zmiana nie zawiera żadnego pola do zapisu.');
        }
        $menuId = (int) ($target['menu_id'] ?? $change['menu_id'] ?? $state['menus'][0] ?? 0);
        $menu = $menuId > 0 ? get_term($menuId, 'nav_menu') : null;
        if (! $menu || is_wp_error($menu)) {
            throw new OperationFailure('asm_menu_not_found', 'Podaj w polu menu_id identyfikator istniejącego menu (zwraca go odczyt zasobu menus).');
        }
        $base = $state ?? self::DEFAULTS;
        unset($base['menus']);
        $args = array_merge($base, $fields);
        // Adres pozycji prowadzącej do wpisu albo kategorii WordPress wylicza sam i podany by pominął.
        if (($fields['menu-item-url'] ?? '') !== '' && sanitize_key($args['menu-item-type']) !== 'custom') {
            throw new OperationFailure('asm_invalid_field', 'Pole url działa tylko dla pozycji typu custom. Dla wpisu albo kategorii zmień object_id albo ustaw type na custom.');
        }
        return array($menuId, $args, $state);
    }

    /** Pola zmiany w nazwach menu-item-*. Nieznane pole to błąd, nie ciche pominięcie. */
    private function fields(array $change): array
    {
        $fields = array();
        $unknown = array();
        foreach ($change as $key => $value) {
            $name = self::ALIASES[$key] ?? (string) $key;
            if ($name === 'menu_id') {
                continue;
            }
            if (! array_key_exists($name, self::DEFAULTS)) {
                $unknown[] = (string) $key;
                continue;
            }
            if ($name === 'menu-item-classes' && is_array($value) && $value === array_filter($value, 'is_string')) {
                $value = implode(' ', $value);
            }
            $number = is_int(self::DEFAULTS[$name]);
            if (! is_scalar($value) || is_bool($value)
                || ($number && (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0))
                || ($name === 'menu-item-status' && ! in_array($value, array('publish', 'draft'), true))) {
                throw new OperationFailure('asm_invalid_field', 'Nieprawidłowa wartość pola ' . (string) $key . '.');
            }
            $fields[$name] = $number ? (int) $value : (string) $value;
        }
        if ($unknown) {
            throw new OperationFailure(
                'asm_unsupported_field',
                'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Dozwolone: menu_id, ' . implode(', ', array_keys(self::ALIASES)) . ' albo te same pola w nazwach menu-item-*.'
            );
        }
        return $fields;
    }

    /** Surowy stan pozycji z bazy w nazwach menu-item-* (bez filtrów wyświetlania) albo null, gdy to nie pozycja menu. */
    private function state(int $itemId): ?array
    {
        $post = $itemId > 0 ? get_post($itemId) : null;
        if (! $post || $post->post_type !== 'nav_menu_item') {
            return null;
        }
        $meta = static fn(string $key) => get_post_meta($itemId, '_menu_item_' . $key, true);
        $menus = wp_get_object_terms($itemId, 'nav_menu', array('fields' => 'ids'));
        return array(
            'menu-item-title' => (string) $post->post_title,
            'menu-item-url' => (string) $meta('url'),
            'menu-item-parent-id' => (int) $meta('menu_item_parent'),
            'menu-item-position' => (int) $post->menu_order,
            'menu-item-type' => (string) $meta('type'),
            'menu-item-object' => (string) $meta('object'),
            'menu-item-object-id' => (int) $meta('object_id'),
            'menu-item-description' => (string) $post->post_content,
            'menu-item-attr-title' => (string) $post->post_excerpt,
            'menu-item-target' => (string) $meta('target'),
            'menu-item-classes' => implode(' ', array_filter((array) $meta('classes'), 'is_string')),
            'menu-item-xfn' => (string) $meta('xfn'),
            'menu-item-status' => (string) $post->post_status,
            'menus' => is_wp_error($menus) ? array() : array_map('intval', (array) $menus),
        );
    }

    /** Wartości, które wp_update_nav_menu_item zapisze dla pełnego zestawu pól (te same reguły normalizacji). */
    private function stored(array $args, int $itemId): array
    {
        $args['menu-item-type'] = sanitize_key($args['menu-item-type']);
        if ($args['menu-item-type'] === 'custom') {
            $args['menu-item-url'] = sanitize_url(trim($args['menu-item-url']));
            $args['menu-item-object'] = 'custom';
            $args['menu-item-object-id'] = $itemId;
        } else {
            $args['menu-item-url'] = '';
            $args['menu-item-object'] = sanitize_key($args['menu-item-object']);
            // Tytuł równy tytułowi obiektu WordPress zapisuje jako pusty, żeby podążał za obiektem.
            if ($args['menu-item-title'] === $this->originalTitle($args)) {
                $args['menu-item-title'] = '';
            }
        }
        if ($args['menu-item-parent-id'] === $itemId) {
            $args['menu-item-parent-id'] = 0;
        }
        $args['menu-item-target'] = sanitize_key($args['menu-item-target']);
        foreach (array('menu-item-classes', 'menu-item-xfn') as $key) {
            $args[$key] = implode(' ', array_map('sanitize_html_class', explode(' ', $args[$key])));
        }
        $args['menu-item-status'] = $args['menu-item-status'] === 'draft' ? 'draft' : 'publish';
        return $args;
    }

    private function originalTitle(array $args): string
    {
        $id = (int) $args['menu-item-object-id'];
        $object = (string) $args['menu-item-object'];
        if ($args['menu-item-type'] === 'taxonomy') {
            $term = get_term($id, $object);
            return is_object($term) && ! is_wp_error($term) ? (string) $term->name : '';
        }
        if ($args['menu-item-type'] === 'post_type') {
            $post = $id > 0 ? get_post($id) : null;
            return $post ? (string) $post->post_title : '';
        }
        if ($args['menu-item-type'] === 'post_type_archive') {
            $type = get_post_type_object($object);
            return $type ? (string) $type->labels->archives : '';
        }
        return '';
    }

    private function items(int $menuId): array
    {
        $items = array();
        foreach ((array) wp_get_nav_menu_items($menuId) as $item) {
            $items[] = array(
                'id' => (int) $item->ID,
                'title' => (string) $item->title,
                'url' => (string) $item->url,
                'parent' => (int) $item->menu_item_parent,
                'order' => (int) $item->menu_order,
                'type' => (string) $item->type,
                'object' => (string) $item->object,
                'object_id' => (int) $item->object_id,
            );
        }
        return $items;
    }
}
