<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration;

use Hardcastle\LedgerDirect\Woocommerce\LedgerDirectPaymentGateway;

/**
 * Base class for all integration tests
 */
abstract class TestCase extends \WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        // A shop builds the gateway once per request, and it reads its settings when built: each
        // test gets its own, with the settings the test stores.
        LedgerDirectPaymentGateway::$_instance = null;
    }

    /**
     * @internal Workaround to allow the tests to run on PHPUnit 10.
     *
     * @link https://core.trac.wordpress.org/ticket/59486
     */
    public function expectDeprecated(): void
    {
        return;
    }
}