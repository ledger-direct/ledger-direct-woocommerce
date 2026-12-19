<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration;

/**
 * WooCommerce can be loaded before the plugin: network-activated on a multisite, as an mu-plugin,
 * or in this suite's bootstrap. The gateway's constructor translates, so nothing may build it
 * before init, or WordPress loads the catalogue too early on every request.
 */
class PluginLoadTest extends TestCase
{
    public function testNoGatewayIsBuiltBeforeInit(): void
    {
        self::assertTrue($GLOBALS['ledger_direct_tests_woocommerce_first'] ?? null, 'WooCommerce is loaded before the plugin');

        $beforeInit = $GLOBALS['ledger_direct_tests_before_init'] ?? null;
        self::assertIsArray($beforeInit, 'the bootstrap records the state at init');
        self::assertFalse($beforeInit['gateway'], 'no gateway instance');
        // The constructor registers the settings hook: also catches an instance WooCommerce builds
        // from the class name.
        self::assertFalse($beforeInit['save_hook'], 'no gateway constructor ran');
    }
}
