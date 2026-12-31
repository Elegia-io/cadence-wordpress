<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Harm: data loss. Deleting the plugin must take no row this plugin did not write. */
final class UninstallTest extends TestCase {

    public function test_uninstall_removes_only_what_this_plugin_wrote(): void {
        WpStub::reset();
        $ours = ['cadence_connector_keys', 'cadence_connector_category', 'cadence_adopt_post_12',
                 'cadence_adopt_piece_' . str_repeat('a', 32), 'cadence_spent_' . str_repeat('b', 64),
                 '_transient_cadence_connector_issued_3', '_transient_timeout_cadence_connector_released_3'];
        $theirs = ['cadence_theme_color', 'cadence_connector_keys_backup', 'cadence_adopt_post_notes',
                   'cadence_spent_total', '_transient_cadence_connector_feed', 'blogname'];
        WpStub::$options = array_fill_keys([...$ours, ...$theirs], '1');
        // The offer is a live permission: left behind, a later key could use it.
        WpStub::$meta = [12 => [CadenceContentRequest::META => 'piece-1', CadenceAdoptRequest::OFFERED_META => '12']];

        define('WP_UNINSTALL_PLUGIN', 'cadence-connector/cadence-connector.php');
        require __DIR__ . '/../uninstall.php';

        $this->assertSame($theirs, array_keys(WpStub::$options));
        $this->assertSame([12 => [CadenceContentRequest::META => 'piece-1']], WpStub::$meta);
    }
}
