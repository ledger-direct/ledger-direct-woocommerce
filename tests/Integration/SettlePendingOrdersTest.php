<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration;

use Hardcastle\LedgerDirect\Cron\SettlePendingOrders;
use Hardcastle\LedgerDirect\Port\WpConfigProvider;
use Hardcastle\LedgerDirect\Service\ServiceFactory;
use Hardcastle\LedgerDirect\Woocommerce\PaymentIncompleteStatus;
use LedgerDirect;
use WC_Order;

class SettlePendingOrdersTest extends TestCase
{
    private XrplNetworkStub $network;

    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xrpl_tx");
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xrpl_destination_tag");

        update_option(WpConfigProvider::OPTION_NAME, [
            'enabled' => 'yes',
            WpConfigProvider::KEY_NETWORK => 'testnet',
            WpConfigProvider::KEY_TESTNET_ACCOUNT => XrplNetworkStub::ACCOUNT,
            WpConfigProvider::KEY_QUOTE_EXPIRY => '15',
        ]);

        $this->network = new XrplNetworkStub();
        $this->network->install();
        ServiceFactory::setInstance(null);
        delete_option(SettlePendingOrders::POSITION_OPTION);
    }

    /** The id the next run carries on after, or null when no position is stored. */
    private static function position(): ?int
    {
        $state = get_option(SettlePendingOrders::POSITION_OPTION);

        return is_array($state) ? (int) $state['after'] : null;
    }

    /** A clock that moves on one second each time it is read. */
    private static function steppingClock(): \Closure
    {
        $seconds = 0.0;

        return static function () use (&$seconds): float {
            return $seconds += 1.0;
        };
    }

    protected function tearDown(): void
    {
        $this->network->remove();
        ServiceFactory::setInstance(null);

        parent::tearDown();
    }

    private function pendingOrder(): WC_Order
    {
        $order = wc_create_order();
        $order->set_currency('EUR');
        $order->set_total('100');
        $order->set_payment_method('ledger-direct');
        $order->set_status('pending');
        $order->save();

        return $order;
    }

    public function testSettlesAPaidPendingOrderWithoutAPageVisit(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $paidOrder = $this->pendingOrder();
        $paidIntent = $service->prepareOrderForXrpl($paidOrder, 'xrp');

        $unpaidOrder = $this->pendingOrder();
        $service->prepareOrderForXrpl($unpaidOrder, 'xrp');

        $this->network->addXrpPayment($paidIntent->destinationTag, '200000000', 'HASH-CRON');
        $requestsBefore = count($this->network->requests);

        SettlePendingOrders::run();

        $paidOrder = wc_get_order($paidOrder->get_id());
        $this->assertTrue($paidOrder->is_paid());
        $this->assertSame('HASH-CRON', $paidOrder->get_transaction_id());

        $unpaidOrder = wc_get_order($unpaidOrder->get_id());
        $this->assertFalse($unpaidOrder->is_paid());
        $this->assertSame('pending', $unpaidOrder->get_status());

        // One account_tx sync for both orders on the same account.
        $rpcCalls = array_filter(
            array_slice($this->network->requests, $requestsBefore),
            static fn (string $url): bool => str_contains($url, 'rippletest.net')
        );
        $this->assertCount(1, $rpcCalls);
    }

    /**
     * The merchant cancelled, the customer paid anyway, and no other order is
     * waiting: nothing would ever have looked at the account. The job syncs the
     * configured account on every run, so the payment is on record - in the
     * transaction table and on the order's panel - while the order stays as the
     * merchant left it.
     */
    public function testAPaymentOnACancelledOrderReachesTheTableWithoutAnyOpenOrder(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $order = $this->pendingOrder();
        $intent = $service->prepareOrderForXrpl($order, 'xrp');
        $order->update_status('cancelled', 'closed by the merchant');

        $this->network->addXrpPayment($intent->destinationTag, '200000000', 'HASH-LATE');
        $requestsBefore = count($this->network->requests);

        SettlePendingOrders::run();

        global $wpdb;
        $this->assertSame(
            'HASH-LATE',
            $wpdb->get_var($wpdb->prepare("SELECT hash FROM {$wpdb->prefix}ledger_direct_xrpl_tx WHERE destination_tag = %d", $intent->destinationTag))
        );
        $order = wc_get_order($order->get_id());
        $this->assertSame('cancelled', $order->get_status());
        $this->assertFalse($order->is_paid());
        $rpcCalls = array_filter(
            array_slice($this->network->requests, $requestsBefore),
            static fn (string $url): bool => str_contains($url, 'rippletest.net')
        );
        $this->assertCount(1, $rpcCalls, 'one sync of the configured account');
    }

    /**
     * A shop that cancels no unpaid order keeps every one of them pending. Thirty such orders,
     * all older than the paid one, must not keep the job from reaching it.
     */
    public function testSettlesAPaidOrderBehindManyOlderUnpaidOnes(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        for ($i = 0; $i < 30; $i++) {
            $unpaidOrder = $this->pendingOrder();
            $service->prepareOrderForXrpl($unpaidOrder, 'xrp');
            $unpaidOrder->set_date_created(time() - (60 - $i) * DAY_IN_SECONDS);
            $unpaidOrder->save();
        }

        $paidOrder = $this->pendingOrder();
        $paidIntent = $service->prepareOrderForXrpl($paidOrder, 'xrp');
        $this->network->addXrpPayment($paidIntent->destinationTag, '200000000', 'HASH-BEHIND');

        SettlePendingOrders::run();

        $paidOrder = wc_get_order($paidOrder->get_id());
        $this->assertTrue($paidOrder->is_paid());
        $this->assertSame('HASH-BEHIND', $paidOrder->get_transaction_id());
    }

    /**
     * A run whose time is up at once still checks the newest order, the one a customer has most
     * likely just paid, and one order from its position. The others wait for the next run.
     */
    public function testTheNewestOrderIsCheckedFirstWhenTheBudgetIsShort(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $unpaidOrders = [];
        for ($i = 0; $i < 5; $i++) {
            $unpaidOrders[] = $order = $this->pendingOrder();
            $service->prepareOrderForXrpl($order, 'xrp');
        }
        $paidOrder = $this->pendingOrder();
        $paidIntent = $service->prepareOrderForXrpl($paidOrder, 'xrp');
        $this->network->addXrpPayment($paidIntent->destinationTag, '200000000', 'HASH-NEWEST');

        // The clock reads 1 at the start: 1.75 is the newest orders' deadline, 2.5 the run's. Each
        // part checks one order before it reads the clock: the newest, then the oldest.
        SettlePendingOrders::settle(1.5, self::steppingClock());

        $this->assertTrue(wc_get_order($paidOrder->get_id())->is_paid());
        $this->assertSame($unpaidOrders[0]->get_id(), self::position());
        $this->assertSame('pending', wc_get_order($unpaidOrders[1]->get_id())->get_status());
    }

    /**
     * Newest orders that would fill the whole budget get half of it: the other half reaches the
     * orders from the position, here a paid one that is the second oldest.
     */
    public function testTheNewestOrdersCannotTakeTheWholeBudget(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $service->prepareOrderForXrpl($this->pendingOrder(), 'xrp');
        $paidOrder = $this->pendingOrder();
        $paidIntent = $service->prepareOrderForXrpl($paidOrder, 'xrp');
        for ($i = 0; $i < 6; $i++) {
            $service->prepareOrderForXrpl($this->pendingOrder(), 'xrp');
        }
        $this->network->addXrpPayment($paidIntent->destinationTag, '200000000', 'HASH-SECOND');

        // Six newest first; deadlines 3.75 for them and 6.5 for the run. The newest part checks
        // three of its six, the second part the oldest and then the paid one. Given the whole
        // budget, the newest part would check all six and leave no time for the paid one.
        SettlePendingOrders::settle(5.5, self::steppingClock(), 6);

        $paidOrder = wc_get_order($paidOrder->get_id());
        $this->assertTrue($paidOrder->is_paid());
        $this->assertSame('HASH-SECOND', $paidOrder->get_transaction_id());
    }

    /**
     * More older orders than a run has time for: each run carries on after the last older order
     * the previous run checked, so a paid order deep in the backlog is reached a run or two later,
     * not never. Once every order is checked, the next run starts with the oldest again.
     */
    public function testOlderOrdersAreWorkedThroughFromRunToRun(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $orders = [];
        $intents = [];
        for ($i = 0; $i < 6; $i++) {
            $orders[$i] = $this->pendingOrder();
            $intents[$i] = $service->prepareOrderForXrpl($orders[$i], 'xrp');
        }
        // The fourth oldest is paid. Two newest first; deadlines 2.75 for them and 4.5 for the run:
        // the first run checks the 6th and 5th, then the 1st, 2nd and 3rd order.
        $this->network->addXrpPayment($intents[3]->destinationTag, '200000000', 'HASH-BACKLOG');

        SettlePendingOrders::settle(3.5, self::steppingClock(), 2);

        $this->assertFalse(wc_get_order($orders[3]->get_id())->is_paid(), 'not reached by the first run');
        $this->assertSame($orders[2]->get_id(), self::position());

        // The second run: the 6th and 5th, then after the position the 4th, and the 1st and 2nd.
        SettlePendingOrders::settle(3.5, self::steppingClock(), 2);

        $paidOrder = wc_get_order($orders[3]->get_id());
        $this->assertTrue($paidOrder->is_paid(), 'reached by the second run');
        $this->assertSame('HASH-BACKLOG', $paidOrder->get_transaction_id());
        $this->assertSame($orders[1]->get_id(), self::position());

        // Time for all of them: every order checked, the position is cleared.
        SettlePendingOrders::settle(100.0, self::steppingClock(), 2);

        $this->assertFalse(get_option(SettlePendingOrders::POSITION_OPTION));
    }

    /**
     * New unpaid orders arrive faster than a run gets through the older ones. A cycle still ends at
     * the highest id open when it began and the next one starts with the oldest, so an old order
     * paid after the first run passed it is reached again, here on the third run.
     */
    public function testNewOrdersArrivingFasterThanARunCannotHoldBackACycle(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();
        $newOrders = function (int $count) use ($service): void {
            for ($i = 0; $i < $count; $i++) {
                $service->prepareOrderForXrpl($this->pendingOrder(), 'xrp');
            }
        };

        $oldOrder = $this->pendingOrder();
        $oldIntent = $service->prepareOrderForXrpl($oldOrder, 'xrp');
        $newOrders(3);

        // No newest part, time for two orders a run (deadline 2.5: the first order without a
        // reading, the second at 2, the clock reads 3 before a third).
        SettlePendingOrders::settle(1.5, self::steppingClock(), 0);

        // Paid after the first run checked it; three new orders before each later run.
        $this->network->addXrpPayment($oldIntent->destinationTag, '200000000', 'HASH-OLD');
        $newOrders(3);
        SettlePendingOrders::settle(1.5, self::steppingClock(), 0);
        $this->assertFalse(wc_get_order($oldOrder->get_id())->is_paid(), 'the second run ends the first cycle');

        $newOrders(3);
        SettlePendingOrders::settle(1.5, self::steppingClock(), 0);

        $oldOrder = wc_get_order($oldOrder->get_id());
        $this->assertTrue($oldOrder->is_paid(), 'the third run starts the next cycle with the oldest');
        $this->assertSame('HASH-OLD', $oldOrder->get_transaction_id());
    }

    /**
     * The node does not answer. The account is asked once in the run, not once per open order,
     * and an order whose payment the table already holds settles all the same.
     */
    public function testAnUnreachableNodeIsAskedOncePerRunAndTheTableStillSettles(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $paidOrder = $this->pendingOrder();
        $paidIntent = $service->prepareOrderForXrpl($paidOrder, 'xrp');
        for ($i = 0; $i < 3; $i++) {
            $service->prepareOrderForXrpl($this->pendingOrder(), 'xrp');
        }

        // The payment reached the table earlier, from a payment page's poll.
        $this->network->addXrpPayment($paidIntent->destinationTag, '200000000', 'HASH-STORED');
        ServiceFactory::getInstance()->getSyncService('XRPL')->syncTransactions(XrplNetworkStub::ACCOUNT, 'testnet');

        // After the stub (priority 10), so its answer is replaced; the stub still counts the request.
        $down = static fn ($preempt, array $args, string $url) => str_contains($url, 'rippletest.net')
            ? new \WP_Error('http_request_failed', 'connection timed out')
            : $preempt;
        add_filter('pre_http_request', $down, 20, 3);
        $requestsBefore = count($this->network->requests);

        try {
            SettlePendingOrders::run();
        } finally {
            remove_filter('pre_http_request', $down, 20);
        }

        $rpcCalls = array_filter(
            array_slice($this->network->requests, $requestsBefore),
            static fn (string $url): bool => str_contains($url, 'rippletest.net')
        );
        $this->assertCount(1, $rpcCalls, 'one attempt for the account, not one per order');

        $paidOrder = wc_get_order($paidOrder->get_id());
        $this->assertTrue($paidOrder->is_paid());
        $this->assertSame('HASH-STORED', $paidOrder->get_transaction_id());
    }

    public function testIgnoresOrdersOfOtherGateways(): void
    {
        $order = $this->pendingOrder();
        $order->set_payment_method('cod');
        $order->save();

        SettlePendingOrders::run();

        $this->assertSame('pending', wc_get_order($order->get_id())->get_status());
    }

    /**
     * The safety net must not give up on an order after a short first
     * payment: the top-up that arrives later settles it on a later run.
     */
    public function testATopUpAfterAPartialPaymentSettlesOnALaterRun(): void
    {
        $service = ServiceFactory::getInstance()->getOrderTransactionService();

        $order = $this->pendingOrder();
        $intent = $service->prepareOrderForXrpl($order, 'xrp');

        $this->network->addXrpPayment($intent->destinationTag, '150000000', 'HASH-FIRST', 90000000);
        SettlePendingOrders::run();

        $order = wc_get_order($order->get_id());
        $this->assertFalse($order->is_paid());
        $this->assertSame(PaymentIncompleteStatus::STATUS, $order->get_status());
        $this->assertSame('HASH-FIRST', $order->get_meta(LedgerDirect::META_KEY)['hash']);

        $this->network->addXrpPayment($intent->destinationTag, '50000000', 'HASH-TOPUP', 90000010);
        SettlePendingOrders::run();

        $order = wc_get_order($order->get_id());
        $this->assertTrue($order->is_paid());
        $this->assertSame('HASH-TOPUP', $order->get_transaction_id());
    }
}
