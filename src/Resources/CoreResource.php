<?php

declare(strict_types=1);

namespace ASM\Resources;

use ASM\Operations\OperationFailure;

final class CoreResource
{
    public function list(array $params = array()): array
    {
        require_once ABSPATH . 'wp-admin/includes/update.php';
        $updates = get_core_updates(array('dismissed' => false));
        return array(array(
            'id' => 'wordpress',
            'version' => get_bloginfo('version'),
            'locale' => get_locale(),
            'updates' => is_wp_error($updates) ? array() : $updates,
        ));
    }

    public function get(string $id)
    {
        return $id === 'wordpress'
            ? $this->list()[0]
            : new \WP_Error('asm_resource_not_found', 'Nie znaleziono rdzenia WordPressa.', array('status' => 404));
    }

    public function snapshot(array $target): array
    {
        return array('version' => get_bloginfo('version'), 'locale' => get_locale());
    }

    public function apply(array $target, array $change): void
    {
        // W żądaniu REST API administracyjne nie jest wczytane: aktualizator potrzebuje WP_Filesystem.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/update.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $version = (string) ($change['version'] ?? '');
        $locale = (string) ($change['locale'] ?? get_locale());
        $update = find_core_update($version, $locale);
        if (! is_object($update)) {
            throw new OperationFailure('asm_core_update_not_found', 'Nie znaleziono wskazanej aktualizacji WordPressa.');
        }
        $result = (new \Core_Upgrader(new \Automatic_Upgrader_Skin()))->upgrade($update, array('pre_check_md5' => true));
        // Sukces to tekst nowej wersji, nie true.
        if (is_wp_error($result) || ! $result) {
            throw new OperationFailure('asm_core_update_failed', 'Aktualizacja WordPressa nie powiodła się.');
        }
    }

    public function verify(array $target, array $change): ?bool
    {
        return ! empty($change['version'])
            && version_compare($this->installedVersion(), (string) $change['version'], '>=');
    }

    // W procesie, który robił aktualizację, $wp_version jest stare: jak rdzeń, czytamy plik wersji.
    private function installedVersion(): string
    {
        $wp_version = '';
        require ABSPATH . WPINC . '/version.php';
        return (string) $wp_version;
    }

    public function rollback(array $target, array $snapshot): void
    {
        throw new OperationFailure(
            'asm_core_rollback_requires_recovery_package',
            'Rollback rdzenia wymaga przygotowanej paczki odzyskiwania serwera.'
        );
    }
}
