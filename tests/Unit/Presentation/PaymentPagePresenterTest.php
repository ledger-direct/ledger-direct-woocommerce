<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Presentation;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Presentation\PaymentPagePresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the view gets to see, per payment state: the numbers a customer types into a
 * wallet come out exactly as the core states them, and the payment request behind the
 * QR code follows the amount to send.
 */
class PaymentPagePresenterTest extends TestCase
{
    private const ACCOUNT = 'raXkRCAYkqaoFYCeVej93SzCTtiAbbRzAg';
    private const NOW = 1_700_000_000;
    private const SCRIPT = __DIR__ . '/../../../public/js/ledger-direct-payment-ui/payment-page.js';

    public function testAWaitingXrpOrderShowsTheRequestInDropsAndInTheQrRequest(): void
    {
        $view = $this->present($this->xrpIntent(0.83211, self::NOW + 200));

        self::assertSame('waiting', $view['state']);
        self::assertSame(200, $view['seconds_left']);
        self::assertSame('3:20', $view['countdown']);
        self::assertSame('0.83211', $view['amount']);
        self::assertSame('0.83211', $view['amount_due']);
        self::assertSame('832110', $view['amount_drops']);
        self::assertNull($view['currency']);
        self::assertSame('EUR', $view['shop_currency']);
        self::assertSame('https://xrplf.org//send?to=' . self::ACCOUNT . '&dt=123456&amount=0.83211&network=TESTNET', $view['payment_uri']);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $view['qr_data_uri']);
        self::assertSame('XRP', $view['asset']);
        self::assertSame(900, $view['quote_seconds']);
        self::assertSame('https://testnet.xrpl.org/transactions/', $view['explorer_base']);
        self::assertSame('XRPL', $view['chain']);
        self::assertSame(0, $view['paid_share']);
        self::assertSame('#1f5eff', $view['accent']);
    }

    /**
     * A Xahau order is native like XRP (drops, no issuer), named by its chain, with Xahau's
     * explorer and a payment request that names the network so Xaman offers to switch.
     */
    public function testAXahauOrderIsNamedByItsChain(): void
    {
        $intent = PaymentIntent::quote(
            type: 'xahau-xah-payment', chain: 'XAHAU', network: 'testnet', baseAsset: 'XAH', quoteCurrency: 'EUR',
            pairing: 'XAH/EUR', exchangeRate: 0.0091, amountRequested: 109.89011,
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: self::NOW + 200,
        );

        $view = $this->present($intent);

        self::assertSame('XAHAU', $view['chain']);
        self::assertSame('XAH', $view['asset']);
        self::assertSame('109890110', $view['amount_drops']);
        self::assertNull($view['issuer']);
        self::assertSame('https://explorer.xahau-test.net/tx/', $view['explorer_base']);
        self::assertStringContainsString('network=XAHAUTESTNET', $view['payment_uri']);
    }

    public function testAPartialPaymentAsksForTheShortfall(): void
    {
        $intent = $this->xrpIntent(15.06378, self::NOW + 200)->withFulfillment('AA', 5.0, 'C1');
        $view = $this->present($intent);

        self::assertSame('partial', $view['state']);
        self::assertSame('5', $view['amount_paid']);
        self::assertSame('10.06378', $view['shortfall']);
        self::assertSame('10.06378', $view['amount_due']);
        self::assertSame('10063780', $view['amount_drops']);
        self::assertStringContainsString('&amount=10.06378', $view['payment_uri']);
        self::assertSame(33, $view['paid_share']);
    }

    public function testATokenOrderCarriesCurrencyAndIssuerAndTheQuotedValue(): void
    {
        $intent = PaymentIntent::quote(
            type: 'usdc-payment', chain: 'XRPL', network: 'mainnet', baseAsset: 'USDC', quoteCurrency: 'EUR',
            pairing: 'USDC/EUR', exchangeRate: 0.92,
            amountRequested: ['currency' => '5553444300000000000000000000000000000000', 'value' => '12.50', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt'],
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: self::NOW + 200,
        );
        $view = $this->present($intent);

        self::assertSame('USDC', $view['asset']);
        self::assertSame('12.50', $view['amount']);
        self::assertNull($view['amount_drops']);
        self::assertSame('5553444300000000000000000000000000000000', $view['currency']);
        self::assertSame('rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', $view['issuer']);
        self::assertStringContainsString('&amount=12.50&currency=5553444300000000000000000000000000000000&issuer=rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', $view['payment_uri']);
        self::assertSame('https://livenet.xrpl.org/transactions/', $view['explorer_base']);
        self::assertFalse($view['is_testnet']);
    }

    public function testAnAccentColourTooLightForWhiteTextFallsBackToTheDefault(): void
    {
        $view = $this->present($this->xrpIntent(1.0, self::NOW + 200), ['accent' => '#fff59d']);

        self::assertSame('#1f5eff', $view['accent']);
    }

    public function testTheRateIsAPlainDecimalAndTheOnlyFormattedNumber(): void
    {
        self::assertSame('1.201763', PaymentPagePresenter::rate(1.2017633333333));
        self::assertSame('0.00001', PaymentPagePresenter::rate(0.00001));
        self::assertSame('2', PaymentPagePresenter::rate(2.0));
    }

    /**
     * The number in front of "minutes" on a page without the script: minutes and
     * seconds, the form the script writes into the same place every second.
     */
    #[DataProvider('times')]
    public function testTheCountdownReadsInMinutesAndSeconds(?int $secondsLeft, string $shown): void
    {
        self::assertSame($shown, PaymentPagePresenter::countdown($secondsLeft));
    }

    /**
     * @return array<string, array{0: int|null, 1: string}>
     */
    public static function times(): array
    {
        return [
            '260 seconds' => [260, '4:20'],
            'a quarter of an hour' => [900, '15:00'],
            'exactly a minute' => [60, '1:00'],
            'one second past a minute' => [61, '1:01'],
            'under a minute' => [59, '0:59'],
            'one second' => [1, '0:01'],
            'an hour' => [3600, '60:00'],
            'none left' => [0, '0:00'],
            'past' => [-5, '0:00'],
            'not known' => [null, '0:00'],
        ];
    }

    /**
     * What the shipped script writes into [data-ld-countdown]: whole minutes, a colon,
     * the seconds with two digits. The presenter's value has to be in the same form.
     */
    public function testTheScriptWritesMinutesAndSecondsIntoTheSamePlace(): void
    {
        self::assertMatchesRegularExpression(
            '/"\[data-ld-countdown\]".{0,200}?(\w+)=Math\.floor\((\w+)\/60\),(\w+)=\2%60;\w+\.textContent=\1\+":"\+\(\3<10\?"0":""\)\+\3/',
            (string) file_get_contents(self::SCRIPT),
            'payment-ui writes the countdown in another form now: change PaymentPagePresenter::countdown() and this test with it'
        );
    }

    public function testTheMonogramIsTheFirstLetterUpperCased(): void
    {
        self::assertSame('Ö', PaymentPagePresenter::monogram('  öko-laden'));
        self::assertSame('·', PaymentPagePresenter::monogram('   '));
    }

    private function xrpIntent(float $amount, ?int $expiry): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 1.27, amountRequested: $amount,
            destinationAccount: self::ACCOUNT, destinationTag: 123456, expiry: $expiry,
        );
    }

    /**
     * @param array<string, mixed> $platform overrides of what the platform supplies
     * @return array<string, mixed>
     */
    private function present(PaymentIntent $intent, array $platform = []): array
    {
        $policy = new SettlementPolicy();
        $status = PaymentStatus::fromIntent($intent, $policy, self::NOW);

        return PaymentPagePresenter::present($intent, $status, $policy->shortfall($intent), $platform + [
            'order_number' => '77', 'order_key' => 'wc_order_k', 'total' => '1.00', 'shop_currency' => 'EUR', 'fiat_display' => '€1.00',
            'quote_minutes' => 15, 'poll_url' => 'https://shop.test/wp-json/ledger-direct/v1/payment-status/wc_order_k',
            'page_url' => 'https://shop.test/ledger-direct-payment/wc_order_k/', 'redirect_url' => 'https://shop.test/checkout/order-received/77/',
            'cart_url' => 'https://shop.test/cart/', 'home_url' => 'https://shop.test/', 'store_name' => 'Fixture Shop', 'page_title' => 'Pay',
            'accent' => '#1f5eff', 'logo' => ['mode' => 'none', 'url' => null, 'monogram' => 'F'], 'xaman_key' => '', 'wc_project' => '',
            'wallets_src' => 'https://shop.test/wp-content/plugins/ledger-direct/public/js/ledger-direct-payment-ui/wallets.js', 'refresh_nonce' => 'n',
        ]);
    }
}
