<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Operations\OperationFailure;

final class OptionResource
{
    private string $mode;

    public function __construct(string $mode = 'update')
    {
        $this->mode = $mode;
    }

    /** @return array<int,array<string,mixed>> */
    public function list(array $params = array()): array
    {
        global $wpdb;
        $limit = max(1, min(200, (int) ($params['per_page'] ?? 50)));
        $offset = (max(1, (int) ($params['page'] ?? 1)) - 1) * $limit;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value, autoload FROM {$wpdb->options} ORDER BY option_id ASC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ),
            ARRAY_A
        );

        $items = array();
        foreach ((array) $rows as $row) {
            $name = (string) $row['option_name'];
            $value = maybe_unserialize($row['option_value']);
            $items[] = array(
                'id' => $name,
                'value' => SecretDetector::publicValue($name, $value),
                'redacted' => SecretDetector::isSecretName($name),
                'autoload' => (string) $row['autoload'],
            );
        }
        return $items;
    }

    /** @return array<string,mixed>|\WP_Error */
    public function get(string $id)
    {
        $snapshot = $this->snapshot(array('id' => $id));
        if (! $snapshot['exists']) {
            return new \WP_Error('asm_resource_not_found', 'Nie znaleziono opcji.', array('status' => 404));
        }
        return array(
            'id' => $id,
            'value' => SecretDetector::publicValue($id, $snapshot['value']),
            'redacted' => SecretDetector::isSecretName($id),
            'autoload' => $snapshot['autoload'],
        );
    }

    /** @return array<string,mixed> */
    public function snapshot(array $target): array
    {
        global $wpdb;
        $name = (string) ($target['id'] ?? '');
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ),
            ARRAY_A
        );
        if (! is_array($row)) {
            return array('exists' => false, 'value' => null, 'autoload' => 'no');
        }
        return array(
            'exists' => true,
            'value' => maybe_unserialize($row['option_value']),
            'autoload' => (string) $row['autoload'],
        );
    }

    /** Podgląd: te same odmowy co przy zapisie, zanim powstanie operacja. */
    public function snapshotWithChange(array $target, array $change): array
    {
        $this->assertChange((string) ($target['id'] ?? ''), $change);
        return $this->snapshot($target);
    }

    /** Brak value nie może nadpisać opcji pustą wartością, a nieznane pole nie może zostać cicho pominięte. */
    private function assertChange(string $name, array $change): void
    {
        // WordPress przycina nazwę opcji, kopia czyta ją dosłownie: inna nazwa w kopii niż w zapisie skasowałaby opcję przy cofnięciu.
        if ($name === '' || $name !== trim($name)) {
            throw new OperationFailure('asm_invalid_option', 'Nazwa opcji jest pusta albo ma spacje na początku lub końcu.');
        }
        $fields = $this->mode === 'delete' ? array() : array('value', 'autoload');
        $unknown = array_values(array_diff(array_map('strval', array_keys($change)), $fields));
        if ($unknown) {
            throw new OperationFailure('asm_unsupported_field', 'Nieobsługiwane pola: ' . implode(', ', $unknown) . '. Dozwolone: ' . implode(', ', $fields) . '.');
        }
        if ($this->mode !== 'delete' && ! array_key_exists('value', $change)) {
            if ($this->mode !== 'update') {
                throw new OperationFailure('asm_missing_field', 'Pole value jest wymagane.');
            }
            if (! array_key_exists('autoload', $change)) {
                throw new OperationFailure('asm_empty_change', 'Zmiana nie zawiera żadnego pola do zapisu. Podaj value albo autoload.');
            }
        }
        // rest_sanitize_boolean uznałby "no" i "off" za prawdę.
        if (array_key_exists('autoload', $change) && ! is_bool($change['autoload'])) {
            throw new OperationFailure('asm_invalid_autoload', 'Pole autoload przyjmuje wyłącznie true albo false.');
        }
        $this->guardProtected($name, $change);
    }

    /**
     * Opcje dające przejęcie albo odcięcie strony zostają poza zasięgiem AI, tak jak konta administratorów.
     * To obrona w głąb przed pomyłką i wstrzykniętym poleceniem: pełny dostęp obejmuje też pliki i SQL.
     */
    private function guardProtected(string $name, array $change): void
    {
        global $wpdb;
        // Baza porównuje nazwy opcji bez rozróżniania wielkości liter i akcentów, więc liczy się też nazwa z bazy.
        $stored = (string) $wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $name));
        if (! empty($wpdb->last_error)) {
            throw new OperationFailure('asm_storage_failed', 'Nie można odczytać nazwy opcji z bazy.');
        }
        foreach (array_unique(array(strtolower(trim($name)), strtolower($stored))) as $key) {
            if ($key === 'default_role') {
                if ($this->mode === 'delete' || ! array_key_exists('value', $change)) {
                    continue;
                }
                $role = is_string($change['value']) ? get_role($change['value']) : null;
                $caps = array('edit_posts', 'upload_files', 'manage_options', 'list_users', 'edit_users', 'promote_users', 'create_users', 'activate_plugins', 'install_plugins', 'edit_plugins', 'edit_themes', 'edit_files', 'unfiltered_html');
                if ($role === null || array_filter($caps, array($role, 'has_cap'))) {
                    throw new OperationFailure('asm_option_protected', 'Domyślną rolą nowych kont może być tylko istniejąca rola bez uprawnień redakcyjnych (np. subscriber, customer). Inną ustawia się w panelu WordPressa.');
                }
            } elseif (in_array($key, array('active_plugins', 'active_sitewide_plugins'), true)) {
                throw new OperationFailure('asm_option_protected', 'Listy aktywnych wtyczek nie zmienia się przez opcję. Służą do tego akcje plugin.activate i plugin.deactivate.');
            } elseif (in_array($key, array('template', 'stylesheet'), true)) {
                throw new OperationFailure('asm_option_protected', 'Motywu nie zmienia się przez opcję. Służy do tego akcja theme.activate.');
            } elseif (
                in_array($key, array('siteurl', 'home', 'admin_email', 'new_admin_email', 'users_can_register', 'upload_path', 'upload_url_path', 'auto_update_plugins', 'auto_update_themes', 'auto_update_core_major', 'auto_update_core_minor', 'auto_update_core_dev', '_site_transient_update_plugins', '_site_transient_update_themes', '_site_transient_update_core'), true)
                || substr($key, -10) === 'user_roles'
                || preg_match('/^(?:_(?:site_)?transient_(?:timeout_)?)?asm_/', $key) === 1
            ) {
                throw new OperationFailure('asm_option_protected', 'Opcję ' . $key . ' zmienia się w panelu WordPressa, nie przez połączenie AI.');
            }
        }
    }

    public function apply(array $target, array $change): void
    {
        $name = (string) ($target['id'] ?? '');
        if ($name === '') {
            throw new OperationFailure('asm_invalid_option', 'Brak nazwy opcji.');
        }
        $this->assertChange($name, $change);
        if ($this->mode === 'delete') {
            // Usunięcie opcji, której nie ma, nie jest zmianą: cofnięcie takiej operacji skasowałoby opcję założoną później.
            if (! $this->snapshot($target)['exists']) {
                throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono opcji.');
            }
            if (! delete_option($name)) {
                throw new OperationFailure('asm_option_delete_failed', 'Nie udało się usunąć opcji.');
            }
            return;
        }
        // Odczyt ukrywa hasła jako [REDACTED]; zapis takiej wartości z powrotem skasowałby prawdziwe hasło.
        if ($this->mode === 'update' && self::containsRedacted($change['value'] ?? null)) {
            throw new OperationFailure('asm_option_redacted_value', 'Wartość zawiera [REDACTED]. Hasła w opcjach zmienia się akcją option.replace_secret.');
        }
        if (array_key_exists('value', $change)) {
            if (! update_option($name, $change['value']) && get_option($name, new \stdClass()) != $change['value']) {
                throw new OperationFailure('asm_option_update_failed', 'Nie udało się zmienić opcji.');
            }
        } elseif (! $this->snapshot($target)['exists']) {
            throw new OperationFailure('asm_resource_not_found', 'Nie znaleziono opcji.');
        }
        // Osobno od wartości: update_option pomija autoload, gdy wartość się nie zmienia.
        if (array_key_exists('autoload', $change)) {
            wp_set_option_autoload($name, $change['autoload']);
        }
    }

    /** @param mixed $value */
    private static function containsRedacted($value): bool
    {
        if (is_array($value) || is_object($value)) {
            foreach ((array) $value as $item) {
                if (self::containsRedacted($item)) {
                    return true;
                }
            }
            return false;
        }
        return $value === '[REDACTED]';
    }

    public function verify(array $target, array $change): ?bool
    {
        $snapshot = $this->snapshot($target);
        if ($this->mode === 'delete') {
            return ! $snapshot['exists'];
        }
        if (! $snapshot['exists'] || (array_key_exists('value', $change) && $snapshot['value'] != $change['value'])) {
            return false;
        }
        // WordPress 6.6+ zapisuje on/off, starsze wiersze mają yes/no.
        return ! array_key_exists('autoload', $change)
            || in_array($snapshot['autoload'], $change['autoload'] ? array('on', 'yes') : array('off', 'no'), true);
    }

    public function rollback(array $target, array $snapshot): void
    {
        $name = (string) ($target['id'] ?? '');
        if (empty($snapshot['exists'])) {
            delete_option($name);
            return;
        }
        update_option($name, $snapshot['value']);
        // WordPress 6.6+ zapisuje autoload jako on/off/auto: przywracamy dokładnie wartość z kopii, nie wartość logiczną.
        global $wpdb;
        $wpdb->update($wpdb->options, array('autoload' => (string) $snapshot['autoload']), array('option_name' => $name));
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($name, 'options');
    }
}
