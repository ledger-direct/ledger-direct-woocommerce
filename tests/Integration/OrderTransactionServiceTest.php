<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration;

use Hardcastle\LedgerDirect\Core\Payment\AssetNotAcceptedException;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Woocommerce\PaymentIncompleteStatus;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Port\WpConfigProvider;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\ServiceFactory;
use LedgerDirect;
use WC_Order;

/**
 * The core-backed payment flow against a real WooCommerce order and the
 * real database, with the network stubbed.
 */
class OrderTransactionServiceTest extends TestCase
{
    private XrplNetworkStub $network;

    private OrderTransactionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xrpl_tx");
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xrpl_destination_tag");
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xahau_tx");
        $wpdb->query("DELETE FROM {$wpdb->prefix}ledger_direct_xahau_destination_tag");
        delete_transient('ledger_direct_ledger-direct.rate.v1.testnet.XAH.EUR');
        delete_transient('ledger_direct_ledger-direct.rate.v1.testnet.XRP.EUR');
        delete_transient('ledger_direct_ledger-direct.rate.v1.testnet.RLUSD.EUR');

        update_option(WpConfigProvider::OPTION_NAME, [
            'enabled' => 'yes',
            WpConfigProvider::KEY_NETWORK => 'testnet',
            WpConfigProvider::KEY_TESTNET_ACCOUNT => XrplNetworkStub::ACCOUNT,
            WpConfigProvider::KEY_RLUSD_ENABLED => 'yes',
            WpConfigProvider::KEY_USDC_ENABLED => 'no',
            WpConfigProvider::KEY_QUOTE_EXPIRY => '15',
            // Xahau on the same address: the one case where a tag reused across chains could collide.
            WpConfigProvider::KEY_XAHAU_ENABLED => 'yes',
            WpConfigProvider::KEY_XAHAU_NETWORK => 'testnet',
            WpConfigProvider::KEY_XAHAU_TESTNET_ACCOUNT => XrplNetworkStub::ACCOUNT,
        ]);

        $this->network = new XrplNetworkStub(xrpRate: 0.5, stablecoinRate: 0.9);
        $this->network->install();

        ServiceFactory::setInstance(null);
        $this->service = ServiceFactory::getInstance()->getOrderTransactionService();
    }

    protected function tearDown(): void
    {
        $this->network->remove();
        ServiceFactory::setInstance(null);

        parent::tearDown();
    }

    private function order(string $currency = 'EUR', string $total = '100'): WC_Order
    {
        $order = wc_create_order();
        $order->set_currency($currency);
        $order->set_total($total);
        $order->set_payment_method('ledger-direct');
        $order->save();

        return $order;
    }

    public function testQuotesAnXrpOrderAndStoresASchemaV1Record(): void
    {
        $order = $this->order();
        $before = time();

        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $this->assertSame('xrp-payment', $intent->type);
        $this->assertSame('XRP', $intent->baseAsset);
        $this->assertSame('EUR', $intent->quoteCurrency);
        $this->assertSame('XRP/EUR', $intent->pairing);
        $this->assertSame(0.5, $intent->exchangeRate);
        $this->assertSame(200.0, $intent->amountRequested);
        $this->assertSame('testnet', $intent->network);
        $this->assertSame(XrplNetworkStub::ACCOUNT, $intent->destinationAccount);
        $this->assertGreaterThanOrEqual(10000, $intent->destinationTag);
        $this->assertGreaterThanOrEqual($before + 15 * 60, $intent->expiry);

        $stored = wc_get_order($order->get_id())->get_meta(LedgerDirect::META_KEY);
        $this->assertSame(1, $stored['schema_version']);
        $this->assertSame($intent->destinationTag, $stored['destination_tag']);
        $this->assertArrayNotHasKey('version', $stored);
    }

    public function testQuotesAStablecoinOrderWithTheRegistryIssuer(): void
    {
        $intent = $this->service->prepareOrderForXrpl($this->order(), 'rlusd');

        $this->assertSame('rlusd-payment', $intent->type);
        $this->assertSame('RLUSD', $intent->baseAsset);
        $this->assertIsArray($intent->amountRequested);
        $this->assertSame('rpcFL7MzZvGYFCihoUx9nrhhgAp4nSDdvG', $intent->amountRequested['issuer']);
        $this->assertSame('111.11', $intent->amountRequested['value']);
        $this->assertSame('111.11', $intent->amountRequestedValue());
    }

    public function testADisabledAssetIsRefused(): void
    {
        $this->expectException(AssetNotAcceptedException::class);

        $this->service->prepareOrderForXrpl($this->order(), 'usdc');
    }

    public function testTwoOrdersGetDifferentTagsAndARequoteKeepsItsTag(): void
    {
        $first = $this->service->prepareOrderForXrpl($this->order(), 'xrp');
        $secondOrder = $this->order();
        $second = $this->service->prepareOrderForXrpl($secondOrder, 'xrp');

        $this->assertNotSame($first->destinationTag, $second->destinationTag);

        $requoted = $this->service->prepareOrderForXrpl($secondOrder, 'xrp');
        $this->assertSame($second->destinationTag, $requoted->destinationTag);
    }

    /**
     * An order paid for again with another chain's asset starts over: a Xahau quote keeps nothing
     * of the XRPL intent, because the tag it would keep was reserved in the XRPL counter and the
     * same address receives on both chains here. The Xahau tag comes from Xahau's own counter.
     */
    public function testAQuoteOnAnotherChainDoesNotKeepTheStoredIntentsTag(): void
    {
        global $wpdb;
        $order = $this->order();
        $xrp = $this->service->prepareOrderForXrpl($order, 'xrp');

        $xah = $this->service->prepareOrderForXrpl($order, 'xah');

        $this->assertSame('XAHAU', $xah->chain);
        $this->assertSame('xahau-xah-payment', $xah->type);
        $this->assertSame(XrplNetworkStub::ACCOUNT, $xah->destinationAccount);
        $this->assertNotSame($xrp->destinationTag, $xah->destinationTag, 'a tag from the Xahau counter, not the XRPL one');
        $this->assertSame(1, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}ledger_direct_xahau_destination_tag"));
        $this->assertSame('XAHAU', $this->service->readPaymentIntent($order)->chain);

        // Back on the same chain the stored intent is continued, tag and all.
        $this->assertSame($xah->destinationTag, $this->service->prepareOrderForXrpl($order, 'xah')->destinationTag);
    }

    public function testReadsALegacyRecordWrittenBeforeTheRetrofit(): void
    {
        $order = $this->order();
        $order->update_meta_data(LedgerDirect::META_KEY, [
            'chain' => 'XRPL',
            'network' => 'testnet',
            'version' => 1.0,
            'destination_account' => XrplNetworkStub::ACCOUNT,
            'destination_tag' => 777777,
            'expiry' => time() + 600,
            'pairing' => 'XRP/EUR',
            'exchange_rate' => 0.5,
            'amount_requested' => 200.0,
            'type' => 'xrp',
        ]);
        $order->save();

        $intent = $this->service->readPaymentIntent($order);

        $this->assertInstanceOf(PaymentIntent::class, $intent);
        $this->assertSame(777777, $intent->destinationTag);
        $this->assertSame('XRP', $intent->baseAsset);

        // A requote of the legacy order keeps the tag the customer may have used.
        $requoted = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->assertSame(777777, $requoted->destinationTag);
        $this->assertSame(1, wc_get_order($order->get_id())->get_meta(LedgerDirect::META_KEY)['schema_version']);
    }

    public function testAnOrderWithoutARecordReadsAsNull(): void
    {
        $this->assertNull($this->service->readPaymentIntent($this->order()));
    }

    public function testSyncMatchesAnIncomingPaymentAndTheCoreSettlesIt(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $this->assertNull($this->service->syncOrderTransactionWithXrpl($order));

        $this->network->addXrpPayment($intent->destinationTag, '200000000', 'HASH-PAID');

        $fulfilled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $fulfilled);
        $this->assertSame('HASH-PAID', $fulfilled->hash);
        $this->assertSame(200.0, $fulfilled->amountPaid);
        $this->assertTrue($this->service->isSettled($fulfilled));
        $this->assertNull($this->service->shortfall($fulfilled));

        $stored = wc_get_order($order->get_id())->get_meta(LedgerDirect::META_KEY);
        $this->assertSame('HASH-PAID', $stored['hash']);
        $this->assertSame(200.0, $stored['amount_paid']);
    }

    public function testAnUnderpaymentIsRecordedButDoesNotSettle(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $this->network->addXrpPayment($intent->destinationTag, '150000000', 'HASH-SHORT');

        $fulfilled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $fulfilled);
        $this->assertFalse($this->service->isSettled($fulfilled));
        $this->assertSame('50', $this->service->shortfall($fulfilled));
    }

    public function testASlightUnderpaymentWithinToleranceSettles(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        // 0.1 % short: within the core's 0.15 % native-asset tolerance.
        $this->network->addXrpPayment($intent->destinationTag, '199800000', 'HASH-NEAR');

        $fulfilled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertTrue($this->service->isSettled($fulfilled));
    }

    public function testAPaymentFromTheWrongIssuerNeverSettlesAStablecoinOrder(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'rlusd');

        $this->network->addIssuedCurrencyPayment($intent->destinationTag, [
            'currency' => $intent->amountRequested['currency'],
            'value' => '999',
            'issuer' => 'rSomeOtherIssuerXXXXXXXXXXXXXXXXXX',
        ], 'HASH-WRONG-ISSUER');

        $fulfilled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $fulfilled);
        $this->assertFalse($this->service->isSettled($fulfilled));
        $this->assertSame('111.11', $this->service->shortfall($fulfilled));
    }

    /**
     * A token on an XRP order is a wrong-asset payment since core 0.8.1,
     * not noise: the customer paid and has to be told nothing was credited.
     * It must not crash the sync, and the XRP payment that follows must be
     * the one that counts.
     */
    public function testATokenOnAnXrpOrderIsTheWrongAssetUntilTheRealPaymentArrives(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $this->network->addIssuedCurrencyPayment($intent->destinationTag, [
            'currency' => '524C555344000000000000000000000000000000',
            'value' => '5',
            'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV',
        ], 'HASH-STRAY', 90000000);

        $wrong = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $wrong);
        $this->assertSame('HASH-STRAY', $wrong->hash);
        $this->assertFalse($this->service->isSettled($wrong));
        $this->assertSame(PaymentStatus::WRONG_ASSET, $this->service->paymentStatus($wrong)->state());
        $this->assertSame('200', $this->service->shortfall($wrong), 'nothing credited, the whole request still due');
        $this->assertSame(PaymentIncompleteStatus::STATUS, wc_get_order($order->get_id())->get_status());

        $this->network->addXrpPayment($intent->destinationTag, '200000000', 'HASH-REAL', 90000010);

        $fulfilled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $fulfilled);
        $this->assertSame('HASH-REAL', $fulfilled->hash);
        $this->assertTrue($this->service->isSettled($fulfilled));
    }

    public function testAnExpiredQuoteIsRefreshedInPlace(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $expired = $intent->toArray();
        $expired['expiry'] = time() - 10;
        $order->update_meta_data(LedgerDirect::META_KEY, $expired);
        $order->save();

        $refreshed = $this->service->refreshExpiredQuote($order, $this->service->readPaymentIntent($order));

        $this->assertGreaterThan(time(), $refreshed->expiry);
        $this->assertSame($intent->destinationTag, $refreshed->destinationTag);

        // A valid quote is left alone.
        $this->assertSame($refreshed, $this->service->refreshExpiredQuote($order, $refreshed));
    }

    public function testAPaymentIsBookedOnceEvenFromAnObjectLoadedBeforeTheBooking(): void
    {
        $paidIntent = $this->service->prepareOrderForXrpl($this->order(), 'xrp')->withFulfillment('HASH', 200.0, 'CTID');
        $order = $this->order();
        $loadedEarlier = wc_get_order($order->get_id());
        $before = did_action('woocommerce_payment_complete');

        $this->assertTrue($this->service->completePayment($order, $paidIntent));
        $this->assertFalse($this->service->completePayment($loadedEarlier, $paidIntent));

        $this->assertSame($before + 1, did_action('woocommerce_payment_complete'));
    }

    public function testAnOrderUnderAnotherRunsLockIsLeftToThatRun(): void
    {
        $paidIntent = $this->service->prepareOrderForXrpl($this->order(), 'xrp')->withFulfillment('HASH', 200.0, 'CTID');
        $order = $this->order();
        $lock = OrderTransactionService::paymentLockName($order->get_id());
        $otherConnection = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->assertSame('1', $otherConnection->get_var($otherConnection->prepare('SELECT GET_LOCK(%s, 0)', $lock)));
        $before = did_action('woocommerce_payment_complete');

        try {
            $this->assertFalse($this->service->completePayment($order, $paidIntent));
            $this->assertSame($before, did_action('woocommerce_payment_complete'));
        } finally {
            $otherConnection->get_var($otherConnection->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $otherConnection->close();
        }

        $this->assertTrue($this->service->completePayment($order, $paidIntent));
        $this->assertTrue(wc_get_order($order->get_id())->is_paid());
    }

    public function testACancelledOrderIsNotBooked(): void
    {
        $paidIntent = $this->service->prepareOrderForXrpl($this->order(), 'xrp')->withFulfillment('HASH', 200.0, 'CTID');
        $order = $this->order();
        $loadedEarlier = wc_get_order($order->get_id());
        $order->update_status('cancelled');

        $this->assertFalse($this->service->completePayment($loadedEarlier, $paidIntent));
        $this->assertTrue(wc_get_order($order->get_id())->has_status('cancelled'));
    }

    /**
     * The bug shipped in 1.1.0: a first, short payment was recorded and then
     * the guard "amountPaid !== null" returned that record for ever. Neither
     * the page nor the cron synced again, so the customer who sent the
     * shortfall never got their order. Payments in the quoted asset add up.
     */
    public function testTwoPartialPaymentsAddUpAndTheTopUpSettles(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $this->network->addXrpPayment($intent->destinationTag, '150000000', 'HASH-FIRST', 90000000);

        $partial = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $partial);
        $this->assertFalse($this->service->isSettled($partial));
        $this->assertSame('50', $this->service->shortfall($partial));

        $this->network->addXrpPayment($intent->destinationTag, '50000000', 'HASH-TOPUP', 90000010);

        $settled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $settled);
        $this->assertSame('HASH-TOPUP', $settled->hash);
        $this->assertSame(200.0, $settled->amountPaid);
        $this->assertTrue($this->service->isSettled($settled));

        $stored = wc_get_order($order->get_id())->get_meta(LedgerDirect::META_KEY);
        $this->assertSame('HASH-TOPUP', $stored['hash']);
        $this->assertSame(200.0, $stored['amount_paid']);
    }

    public function testAPaymentInTheRightAssetReplacesOneFromTheWrongIssuer(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'rlusd');

        $this->network->addIssuedCurrencyPayment($intent->destinationTag, [
            'currency' => $intent->amountRequested['currency'],
            'value' => '999',
            'issuer' => 'rSomeOtherIssuerXXXXXXXXXXXXXXXXXX',
        ], 'HASH-WRONG-ISSUER', 90000000);

        $wrong = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $wrong);
        $this->assertSame('HASH-WRONG-ISSUER', $wrong->hash);
        $this->assertFalse($this->service->isSettled($wrong));

        $this->network->addIssuedCurrencyPayment($intent->destinationTag, [
            'currency' => $intent->amountRequested['currency'],
            'value' => $intent->amountRequested['value'],
            'issuer' => $intent->amountRequested['issuer'],
        ], 'HASH-RIGHT-ISSUER', 90000010);

        $settled = $this->service->syncOrderTransactionWithXrpl($order);

        $this->assertInstanceOf(PaymentIntent::class, $settled);
        $this->assertSame('HASH-RIGHT-ISSUER', $settled->hash);
        $this->assertSame($intent->amountRequested['value'], $settled->amountPaid['value']);
        $this->assertTrue($this->service->isSettled($settled));
    }

    public function testASettledOrderIsNotSyncedAgain(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '200000000', 'HASH-PAID');
        $this->service->syncOrderTransactionWithXrpl($order);

        $requestsBefore = count($this->network->requests);

        $again = $this->service->syncOrderTransactionWithXrpl(wc_get_order($order->get_id()));

        $this->assertInstanceOf(PaymentIntent::class, $again);
        $this->assertSame('HASH-PAID', $again->hash);
        $this->assertCount($requestsBefore, $this->network->requests);
    }

    public function testAnUnchangedPartialPaymentIsNotSavedTwice(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '150000000', 'HASH-SHORT');
        $this->service->syncOrderTransactionWithXrpl($order);

        $order = wc_get_order($order->get_id());
        $modifiedBefore = $order->get_date_modified()?->getTimestamp();
        $saves = 0;
        $counter = static function (int $orderId) use ($order, &$saves): void {
            if ($orderId === $order->get_id()) {
                ++$saves;
            }
        };
        add_action('woocommerce_update_order', $counter);

        $again = $this->service->syncOrderTransactionWithXrpl($order);

        remove_action('woocommerce_update_order', $counter);

        $this->assertInstanceOf(PaymentIntent::class, $again);
        $this->assertFalse($this->service->isSettled($again));
        $this->assertSame(0, $saves);
        $this->assertSame($modifiedBefore, wc_get_order($order->get_id())->get_date_modified()?->getTimestamp());
    }

    /**
     * The background job, in another process: it takes the order's lock on a connection of its
     * own, reads the order fresh and books it. Returns false when the lock was taken, as the
     * job's completePayment() would.
     */
    private function bookInAnotherProcess(int $orderId, string $hash): bool
    {
        $lock = OrderTransactionService::paymentLockName($orderId);
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);

        try {
            if ($other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
                return false;
            }

            clean_post_cache($orderId);
            $order = wc_get_order($orderId);
            $fulfilled = $this->service->readPaymentIntent($order)->withFulfillment($hash, 200.0, 'CTID');
            $order->update_meta_data(LedgerDirect::META_KEY, $fulfilled->toArray());
            $order->payment_complete($hash);
            $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));

            return true;
        } finally {
            $other->close();
        }
    }

    /**
     * Runs $whileSaving once, at the moment this request, saving the order, is about to delete the
     * order's empty transaction id: WooCommerce has decided by then which rows to delete.
     */
    private static function onDeletingTheTransactionId(int $orderId, callable $whileSaving): void
    {
        $fired = false;
        add_filter('delete_post_metadata', static function ($check, $objectId, $metaKey) use ($orderId, $whileSaving, &$fired) {
            if (!$fired && (int) $objectId === $orderId && $metaKey === '_transaction_id') {
                $fired = true;
                $whileSaving();
            }

            return $check;
        }, 10, 3);
    }

    private function assertBooked(int $orderId, string $hash): void
    {
        clean_post_cache($orderId);
        $order = wc_get_order($orderId);

        $this->assertTrue($order->is_paid(), 'the order is paid');
        $this->assertSame($hash, $order->get_transaction_id(), 'the transaction id stays');
        $this->assertNotNull($order->get_date_paid(), 'the paid date stays');
    }

    /**
     * E2E on 1.8.3, PS-05 on Xahau: the order read paid without a transaction id. The status
     * poll stores what its sync found while the background job books the order.
     */
    public function testAPollSavingTheOrderWhileTheJobBooksItKeepsTheBooking(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '200000000', 'HASH-BOOKED');
        $polled = wc_get_order($order->get_id());

        $bookedMeanwhile = null;
        self::onDeletingTheTransactionId($order->get_id(), function () use ($order, &$bookedMeanwhile): void {
            $bookedMeanwhile = $this->bookInAnotherProcess($order->get_id(), 'HASH-BOOKED');
        });

        $this->service->syncOrderTransactionWithXrpl($polled);

        $this->assertNotNull($bookedMeanwhile, 'the job ran while the poll saved the order');
        if ($bookedMeanwhile === false) {
            // The poll held the order: the job books it on its next run.
            $this->assertTrue($this->bookInAnotherProcess($order->get_id(), 'HASH-BOOKED'));
        }
        $this->assertBooked($order->get_id(), 'HASH-BOOKED');
        $this->assertSame(1, self::recordRows($order->get_id()));
    }

    /**
     * A poll that found only a part of the payment, and stores that after the job booked the
     * order, must not move it back to "incomplete" or overwrite its payment record.
     */
    public function testAPollThatSawAPartOfThePaymentDoesNotMoveABookedOrderBack(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '100000000', 'HASH-HALF');

        $polled = wc_get_order($order->get_id());
        $this->service->readPaymentIntent($polled);
        $this->assertTrue($this->bookInAnotherProcess($order->get_id(), 'HASH-BOOKED'));

        $this->service->syncOrderTransactionWithXrpl($polled);

        $this->assertBooked($order->get_id(), 'HASH-BOOKED');
        $this->assertFalse(wc_get_order($order->get_id())->has_status(PaymentIncompleteStatus::STATUS));
        $this->assertSame('HASH-BOOKED', $this->service->readPaymentIntent(wc_get_order($order->get_id()))->hash);
        $this->assertSame(1, self::recordRows($order->get_id()));
    }

    /** The customer asks for a new amount on a page loaded before the job booked the order. */
    public function testARefreshFromAPageLoadedBeforeABookingQuotesNothingNew(): void
    {
        $order = $this->order();
        $expired = $this->service->prepareOrderForXrpl($order, 'xrp')->toArray();
        $expired['expiry'] = time() - 10;
        $order->update_meta_data(LedgerDirect::META_KEY, $expired);
        $order->save();

        $page = wc_get_order($order->get_id());
        $stale = $this->service->readPaymentIntent($page);
        $this->assertTrue($this->bookInAnotherProcess($order->get_id(), 'HASH-BOOKED'));

        $this->service->refreshExpiredQuote($page, $stale);

        $this->assertBooked($order->get_id(), 'HASH-BOOKED');
        $this->assertSame('HASH-BOOKED', $this->service->readPaymentIntent(wc_get_order($order->get_id()))->hash);
        $this->assertSame(1, self::recordRows($order->get_id()));
    }

    /** Runs $body while another process holds the order's lock. */
    private static function whileAnotherProcessHoldsTheOrder(int $orderId, callable $body): void
    {
        $lock = OrderTransactionService::paymentLockName($orderId);
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        self::assertSame('1', $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lock)));

        try {
            $body();
        } finally {
            $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $other->close();
        }
    }

    private static function recordRows(int $orderId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $orderId, LedgerDirect::META_KEY));
    }

    public function testASyncThatFindsTheOrderHeldAnswersWithoutStoringAndTheNextOneStores(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '100000000', 'HASH-HALF');

        self::whileAnotherProcessHoldsTheOrder($order->get_id(), function () use ($order): void {
            $found = $this->service->syncOrderTransactionWithXrpl(wc_get_order($order->get_id()));

            $this->assertSame('HASH-HALF', $found->hash, 'the poll answers from what it found');
            $this->assertNull($this->service->readPaymentIntent(wc_get_order($order->get_id()))->hash, 'nothing is stored');
            $this->assertTrue(wc_get_order($order->get_id())->has_status('pending'));
        });

        $this->service->syncOrderTransactionWithXrpl(wc_get_order($order->get_id()), false);

        $this->assertSame('HASH-HALF', $this->service->readPaymentIntent(wc_get_order($order->get_id()))->hash);
        $this->assertTrue(wc_get_order($order->get_id())->has_status(PaymentIncompleteStatus::STATUS));
        $this->assertSame(1, self::recordRows($order->get_id()));
    }

    public function testAQuoteForAnOrderAnotherRunHoldsIsRefusedAndStoresNothing(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');

        $refused = null;
        self::whileAnotherProcessHoldsTheOrder($order->get_id(), function () use ($order, &$refused): void {
            try {
                $this->service->prepareOrderForXrpl(wc_get_order($order->get_id()), 'rlusd');
            } catch (\RuntimeException $exception) {
                $refused = $exception;
            }
        });

        $this->assertInstanceOf(\RuntimeException::class, $refused);
        $this->assertSame($intent->toArray(), $this->service->readPaymentIntent(wc_get_order($order->get_id()))->toArray());
    }

    /**
     * A sync whose write found the order held has not stored its record; the booking stores it,
     * so the order's transaction id and its payment record name the same transaction.
     */
    public function testTheBookingStoresTheRecordItBooksWith(): void
    {
        $order = $this->order();
        $fulfilled = $this->service->prepareOrderForXrpl($order, 'xrp')->withFulfillment('HASH-BOOKED', 200.0, 'CTID');

        $this->assertTrue($this->service->completePayment(wc_get_order($order->get_id()), $fulfilled));

        $booked = wc_get_order($order->get_id());
        $this->assertSame('HASH-BOOKED', $booked->get_transaction_id());
        $this->assertSame($fulfilled->toArray(), $this->service->readPaymentIntent($booked)->toArray());
        $this->assertSame(1, self::recordRows($order->get_id()));
    }

    /** A record stored as settled stays, and the booking names its transaction. */
    public function testTheBookingKeepsARecordStoredAsSettled(): void
    {
        $order = $this->order();
        $stored = $this->service->prepareOrderForXrpl($order, 'xrp')->withFulfillment('HASH-STORED', 200.0, 'CTID');
        $order->update_meta_data(LedgerDirect::META_KEY, $stored->toArray());
        $order->save();

        $this->assertTrue($this->service->completePayment(wc_get_order($order->get_id()), $stored->withFulfillment('HASH-OTHER', 200.0, 'CTID')));

        $booked = wc_get_order($order->get_id());
        $this->assertSame('HASH-STORED', $booked->get_transaction_id());
        $this->assertSame('HASH-STORED', $this->service->readPaymentIntent($booked)->hash);
    }

    /**
     * The merchant closes the order while a poll is under way: a part of the payment the poll
     * found is stored, the order stays closed.
     */
    public function testAPartOfThePaymentStoredOnAClosedOrderLeavesItClosed(): void
    {
        $order = $this->order();
        $intent = $this->service->prepareOrderForXrpl($order, 'xrp');
        $this->network->addXrpPayment($intent->destinationTag, '100000000', 'HASH-HALF');

        $polled = wc_get_order($order->get_id());
        $this->service->readPaymentIntent($polled);
        wc_get_order($order->get_id())->update_status('cancelled');

        $this->service->syncOrderTransactionWithXrpl($polled);

        $this->assertTrue(wc_get_order($order->get_id())->has_status('cancelled'));
        $this->assertSame('HASH-HALF', $this->service->readPaymentIntent(wc_get_order($order->get_id()))->hash);
    }
}
