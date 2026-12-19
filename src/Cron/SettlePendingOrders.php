<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Cron;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Chain\SupportedChains;
use Hardcastle\LedgerDirect\Service\ServiceFactory;
use Hardcastle\LedgerDirect\Woocommerce\LedgerDirectPaymentGateway;
use Hardcastle\LedgerDirect\Woocommerce\PaymentIncompleteStatus;
use Psr\Log\LoggerInterface;
use Throwable;
use WC_Order;

/**
 * Settles LedgerDirect orders in the background, so a customer who closes
 * the payment page after sending funds still gets their order marked paid.
 * Runs on WooCommerce's Action Scheduler every five minutes, like the
 * Magento and PrestaShop plugins' cron jobs. Syncs the configured receiving
 * account on every run and the accounts of open orders besides, so a
 * payment on a cancelled order is on record too.
 */
final class SettlePendingOrders
{
    public const HOOK = 'ledger_direct_settle_pending_orders';

    public const GROUP = 'ledger-direct';

    public const INTERVAL_SECONDS = 5 * MINUTE_IN_SECONDS;

    /**
     * How long one run may spend on the open orders. Action Scheduler gives an action about 30
     * seconds; a run that reaches its budget leaves the rest to the next run.
     */
    public const TIME_BUDGET_SECONDS = 20;

    /**
     * The newest open orders, checked first on every run, in at most half the budget: a customer is
     * likeliest to have just paid one of them.
     */
    public const NEWEST_FIRST = 50;

    /**
     * Where the last run stopped: 'after', the id of the last order it checked in its cycle, and
     * 'upTo', the highest id open when that cycle began. The next run carries on after 'after'.
     */
    public const POSITION_OPTION = 'ledger_direct_settlement_position';

    /** Rechecking the schedule on every request would be a query per request. */
    private const SCHEDULED_TRANSIENT = 'ledger_direct_settlement_scheduled';

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', [self::class, 'schedule']);
    }

    public static function schedule(): void
    {
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }

        if (get_transient(self::SCHEDULED_TRANSIENT)) {
            return;
        }

        if (!as_has_scheduled_action(self::HOOK, [], self::GROUP)) {
            as_schedule_recurring_action(time() + self::INTERVAL_SECONDS, self::INTERVAL_SECONDS, self::HOOK, [], self::GROUP);
        }

        set_transient(self::SCHEDULED_TRANSIENT, 1, HOUR_IN_SECONDS);
    }

    public static function unschedule(): void
    {
        delete_transient(self::SCHEDULED_TRANSIENT);

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, [], self::GROUP);
        }
    }

    public static function run(): void
    {
        self::settle(self::TIME_BUDGET_SECONDS, static fn (): float => microtime(true));
    }

    /**
     * One run with the given budget and clock; run() is this with the real ones.
     *
     * @internal
     * @param callable(): float $now Seconds, as microtime(true) gives them.
     */
    public static function settle(float $budgetSeconds, callable $now, int $newestFirst = self::NEWEST_FIRST): void
    {
        $startedAt = $now();
        $deadline = $startedAt + $budgetSeconds;
        $newestDeadline = $startedAt + $budgetSeconds / 2;
        $factory = ServiceFactory::getInstance();
        $service = $factory->getOrderTransactionService();
        $logger = $factory->getLogger();

        // Every open order, not the oldest few: a shop that cancels no unpaid order keeps them all
        // pending, and a paid order behind them must still be reached. Matching an order reads the
        // local transaction table only; the node is asked once per account, below. The ids are read
        // up front, so an order that settles during the run does not shift the ones after it.
        $found = wc_get_orders([
            // Pending, and the orders a short or wrong payment already moved on.
            'status' => ['pending', PaymentIncompleteStatus::STATUS],
            'payment_method' => LedgerDirectPaymentGateway::ID,
            'limit' => -1,
            'return' => 'ids',
        ]);
        $orderIds = is_array($found) ? array_map('intval', $found) : [];
        sort($orderIds);

        // The newest orders first, in at most half the budget; then every open order from where the
        // last run ran out of time, those the first part checked aside. A backlog of unpaid orders
        // larger than one run can check delays an order by a run or more; it keeps none of them
        // from being reached.
        $newest = $newestFirst > 0 ? array_reverse(array_slice($orderIds, -$newestFirst)) : [];

        // The second part goes in cycles: a cycle runs up to the highest id open when it began, then
        // the next starts with the oldest. Orders newer than that wait for the next cycle (the first
        // part checks them meanwhile), so orders arriving faster than a run gets through cannot keep
        // a cycle from ending.
        $state = get_option(self::POSITION_OPTION);
        $position = is_array($state) ? (int) ($state['after'] ?? 0) : 0;
        $cycleEnd = is_array($state) ? (int) ($state['upTo'] ?? 0) : 0;
        $highest = $orderIds === [] ? 0 : $orderIds[count($orderIds) - 1];
        $restOfCycle = array_values(array_filter(
            $orderIds,
            static fn (int $orderId): bool => $orderId > $position && $orderId <= $cycleEnd
        ));

        // The accounts asked in this run, answered or not: with the node down, every open order
        // on an account would otherwise ask again, one failing request per order.
        $asked = [];

        // The configured receiving account of every carried chain is synced on every run,
        // open orders or not: a payment on an order the merchant has already cancelled would
        // otherwise never reach the transaction table - and the LedgerDirect panel of that
        // order - until some other order on the account happened to trigger a sync. One node
        // request per account.
        $config = $factory->getConfigProvider();
        foreach (SupportedChains::chains() as $chain) {
            if (!$config->hasDestinationAccount($chain)) {
                continue;
            }
            $network = $config->getNetwork($chain);
            $account = $config->getDestinationAccount($chain);
            $asked[$chain . ':' . $network . ':' . $account] = true;
            try {
                $factory->getSyncService($chain)->syncTransactions($account, $network);
            } catch (Throwable $exception) {
                $logger->warning('LedgerDirect: could not sync the configured receiving account', [
                    'chain' => $chain,
                    'account' => $account,
                    'network' => $network,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }

        $settleOrder = static function (int $orderId) use ($factory, $service, $logger, &$asked): void {
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                return;
            }

            try {
                $intent = $service->readPaymentIntent($order);

                if ($intent === null) {
                    return;
                }

                // One sync per destination account per run, however many orders are waiting
                // on it. A sync that fails leaves the order to be matched against what the
                // table already holds.
                $syncKey = $intent->chain . ':' . $intent->network . ':' . $intent->destinationAccount;
                if (!isset($asked[$syncKey])) {
                    $asked[$syncKey] = true;
                    try {
                        $factory->getSyncService($intent->chain)->syncTransactions($intent->destinationAccount, $intent->network);
                    } catch (Throwable $exception) {
                        $logger->warning('LedgerDirect: could not sync the receiving account of open orders', [
                            'chain' => $intent->chain,
                            'account' => $intent->destinationAccount,
                            'network' => $intent->network,
                            'exception' => $exception->getMessage(),
                        ]);
                    }
                }

                $fulfilled = $service->syncOrderTransactionWithXrpl($order, false);

                if ($fulfilled instanceof PaymentIntent && $service->isSettled($fulfilled)) {
                    $service->completePayment($order, $fulfilled);
                }
            } catch (Throwable $exception) {
                $logger->warning('Background settlement failed for an order', [
                    'order_id' => $order->get_id(),
                    'exception' => $exception->getMessage(),
                ]);
            }
        };

        // Each part checks at least one order, however short the budget: the position moves on
        // every run.
        $checked = [];
        foreach ($newest as $index => $orderId) {
            if ($index > 0 && $now() >= $newestDeadline) {
                break;
            }
            $settleOrder($orderId);
            $checked[$orderId] = true;
        }

        // The rest of the current cycle, then a new cycle from the oldest, up to the highest id open now.
        $first = true;
        foreach ([$restOfCycle, $orderIds] as $part => $ids) {
            if ($part === 1) {
                $position = 0;
                $cycleEnd = $highest;
            }
            foreach ($ids as $orderId) {
                if (isset($checked[$orderId])) {
                    continue;
                }
                if (!$first && $now() >= $deadline) {
                    update_option(self::POSITION_OPTION, ['after' => $position, 'upTo' => $cycleEnd], false);
                    self::stopAtBudget($logger, count($orderIds), $position, $cycleEnd);
                    return;
                }
                $first = false;
                $settleOrder($orderId);
                $checked[$orderId] = true;
                $position = $orderId;
            }
        }

        // Every open order checked: the next run starts a new cycle with the oldest.
        delete_option(self::POSITION_OPTION);
    }

    private static function stopAtBudget(LoggerInterface $logger, int $openOrders, int $position, int $cycleEnd): void
    {
        $logger->info('LedgerDirect: the settlement run reached its time budget; the next run carries on', [
            'open_orders' => $openOrders,
            'next_run_from_after' => $position,
            'cycle_up_to' => $cycleEnd,
        ]);
    }
}
