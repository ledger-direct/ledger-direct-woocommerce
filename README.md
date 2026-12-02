# LedgerDirect for WooCommerce

[![CI](https://github.com/ledger-direct/ledger-direct-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/ledger-direct/ledger-direct-woocommerce/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE.md)
[![WordPress Plugin Version](https://img.shields.io/wordpress/plugin/v/ledger-direct.svg)](https://wordpress.org/plugins/ledger-direct/)
[![WordPress Plugin Downloads](https://img.shields.io/wordpress/plugin/dt/ledger-direct.svg)](https://wordpress.org/plugins/ledger-direct/)
[![WordPress Plugin Rating](https://img.shields.io/wordpress/plugin/stars/ledger-direct.svg)](https://wordpress.org/plugins/ledger-direct/#reviews)
[![Tested up to WordPress](https://img.shields.io/wordpress/plugin/tested/ledger-direct.svg)](https://wordpress.org/plugins/ledger-direct/)
[![Requires PHP](https://img.shields.io/wordpress/plugin/required-php/ledger-direct.svg)](https://wordpress.org/plugins/ledger-direct/)

Accept XRP, RLUSD and USDC directly on the XRP Ledger, and XAH on [Xahau](https://xahau.network) — no
payment processor, no custody, funds land in the merchant's own wallet.

The plugin is the WooCommerce adapter over
[`hardcastle/ledger-direct-core`](https://packagist.org/packages/hardcastle/ledger-direct-core), the
shared package that holds the XRPL and pricing logic. Everything platform-specific — the payment
gateway, order storage, the payment page, the settings screen, the background job — lives here;
price conversion, the oracle set, the stablecoin registry and ledger sync live in the core and are
not reimplemented.

Project website: https://www.ledger-direct.com · Plugin directory: https://wordpress.org/plugins/ledger-direct/

![Payment Page](payment_page.png)

## Try it in five minutes

A complete WooCommerce shop with the plugin, on the XRP Ledger and Xahau **testnets** — no WordPress
setup, no real money. You need Docker and about 1.5 GB of disk.

```
git clone https://github.com/ledger-direct/ledger-direct-woocommerce.git
cd ledger-direct-woocommerce/dev/try
docker compose up -d --wait        # first start installs the shop: well under a minute
```

1. Open http://localhost:8092/: the home page explains the demo and offers three hand-painted
   **miniatures** (2–4 EUR). They are demo articles: nothing is sold or shipped, and their pictures
   and texts are not under the MIT licence; see [`dev/try/catalog/NOTICE.md`](dev/try/catalog/NOTICE.md).
   Put one in the cart and check out as a guest with *LedgerDirect*, then XRP, RLUSD, USDC or XAH.
2. The payment page shows the amount, the receiving account and the destination tag. Pay it from a
   testnet wallet — [Xaman](https://xaman.app/) in testnet mode or [Crossmark](https://crossmark.io/)
   — funded from the [XRP Testnet faucet](https://xrpl.org/xrp-testnet-faucet.html); RLUSD and USDC
   come from the [RLUSD faucet](https://tryrlusd.com/) and the [Circle faucet](https://faucet.circle.com/),
   XAH from the [Xahau testnet faucet](https://xahau-test.net/) (Xaman on the Xahau testnet).
   Send the amount exactly as shown, **with the destination tag**, or connect the wallet with the
   buttons on the page.
3. The page notices the payment within seconds and moves on to the order confirmation; the order is
   *Processing* in the admin at http://localhost:8092/wp-admin/ (demo login `demo` /
   `demo-ledgerdirect-1` — a local demo login, never reuse it).

On its first start the shop creates its own testnet wallet from the faucet and sets the trust lines
to the RLUSD and USDC issuers on it, so all three assets can be paid right away (`docker compose logs
wp` names the address). A stablecoin whose issuer is not on the testnet, as
happens for a while after a testnet reset, stays off by itself: the log names it, the other one is
offered, and the next start tries again. For XAH it creates a Xahau testnet account of its own and has the Xahau
faucet fund it: one account per chain, since the same address is a different account on each. The
wallets' seeds stay in the stack's volume, testnet only. When the testnet
has been reset, the next start notices and creates a new wallet. To receive into an address of your
own instead — it then needs the trust lines itself:

```
LD_TESTNET_ACCOUNT=r... docker compose up -d --wait
```

Setting `LD_TESTNET_ACCOUNT` later works too: the next `up` applies it to the existing shop.
It sets the XRP Ledger account only; XAH keeps going to the shop's own Xahau account, and every start
sets it again. If the Xahau testnet or its faucet does not answer, the XAH settings stay as they were
(on a fresh shop: XAH off) and the next `up` tries again.
`LD_TRY_PORT` moves the shop off port 8092. `docker compose down` stops the stack and keeps the shop
and its orders; `docker compose down -v` resets everything, and the next `up` installs a fresh shop.
`docker compose up --build` builds the image from your checkout instead of pulling the published one.
WordPress and WooCommerce come unmodified from wordpress.org; the image is not an official image of
either, and the shop is for trying the plugin, not for production.

## How it works

A customer picks XRP, RLUSD or USDC at checkout — in the classic checkout or the block checkout,
both are supported. The order is placed straight away as **Pending payment** and the customer gets
a payment page: the exact amount, the shop's receiving address, and a **destination tag** unique to
that order. The tag is what ties an incoming ledger transaction back to the order, so one wallet
address serves every customer.

The quote is fixed for a configurable window (fifteen minutes by default). Reloading the page never
changes the amount; once the quote lapses the customer can ask for an updated one, and the
destination tag stays the same so a payment already in flight is not orphaned.

Payments are confirmed three ways, which is deliberate redundancy:

- the payment page polls while the customer is watching,
- a **check now** button for anyone who would rather not wait (and for browsers without JavaScript),
- a background job on WooCommerce's Action Scheduler that settles orders for customers who closed
  the page.

An order is credited only from the ledger's `delivered_amount`, only when what arrived covers the
requested amount, and — for stablecoins — only when the currency and issuer match. Several payments
in the quoted asset add up, so a customer who sent too little can send the rest. Anything else stays
open, and the payment page says why: it shows one of five states — waiting, expired, partial payment
(with the outstanding amount), wrong token (with the full amount still due), or paid — and updates
in place while the customer watches, without reloading.

Once a payment settles the order, WooCommerce's usual `payment_complete()` runs with the transaction
hash as the transaction id: the order moves to *Processing* (or *Completed* for virtual goods), stock
is reduced, and the order emails go out.

The merchant sees the same thing from the other side. A payment that arrives but does not pay the
order moves it to its own status, **XRPL payment incomplete**, visible in the order list, filterable,
with a note in the order history saying what arrived, what was requested and what is still due. The
order page carries a LedgerDirect panel with the state, what was quoted, what arrived, what is still
outstanding, and every transaction on the order's destination tag linked to the explorer. Nothing on
that panel changes the order; settling remains the sync's job. The status is still an open one: the
page keeps polling, the background job keeps matching, and a top-up settles the order. Being its own
status, WooCommerce's *Hold stock* cancellation, which only cancels *Pending payment* orders, leaves
it alone: there is real money on the ledger for it.

The page asks the server every 8 seconds. That endpoint syncs with the XRPL node at most once every
5 seconds per receiving account, whatever the number of customers waiting; in between it answers
from what is already stored. A guest order can poll too — the link carries the order key, and no
login is required.

## Requirements

- WordPress 6.7 or newer, WooCommerce 8.6 or newer
- PHP 8.2 or newer
- An XRP Ledger account. Accepting RLUSD or USDC additionally requires a **trustline** to the
  respective issuer on that account, or payments will fail on the ledger.
- For XAH, an account on Xahau. Use one that receives on Xahau alone: the same address is a different
  account on each chain, and the plugin keeps the two apart.

## Installation

Install the plugin from the WordPress plugin directory (Plugins → Add New → search "LedgerDirect"),
or upload the release zip from the [plugin directory](https://wordpress.org/plugins/ledger-direct/)
there. Activate it through the Plugins menu.

Activating creates two tables for ledger data (synced transactions and the destination-tag counter)
and schedules the settlement job. Deactivating removes the job; uninstalling drops the transaction
table — a re-syncable cache — but deliberately **keeps** the destination-tag counter: it cannot be
reconstructed, and reusing tags would match new orders against old payments.

Upgrading runs the plugin's schema migrations on the next request after the update; WordPress does
not re-fire the activation hook, so nothing has to be clicked.

A checkout of this repository is not installable as it is: the release build bundles and prefixes
the Composer dependencies (see Development). For a development shop, run `composer install` in the
plugin directory first.

## Configuration

WooCommerce → Settings → Payments → LedgerDirect → Manage:

| Setting | |
|---|---|
| XRPL network | `testnet` or `mainnet`. |
| Merchant account, mainnet and testnet | The shop's receiving address on each network; the one for the selected network is used. Validated as an XRPL address when saved; another chain's address or a destination tag in the field is refused and the previous value kept. |
| Enable RLUSD payments, Enable USDC payments | Stablecoins are off by default — they need a trustline first. LedgerDirect is one payment method at checkout; the customer picks the asset inside it. |
| Xahau: Accept XAH on Xahau, Xahau network, Xahau account mainnet and testnet | Off by default. Xahau speaks the XRP Ledger's protocol on a network of its own: payments in XAH by destination tag, priced from Coingecko and Bitrue (XAH trades on Bitrue alone; a euro price rests on Coingecko). The accounts are validated like the XRPL ones. XAH appears in the checkout once the switch is on and the account for the selected network is set. |
| Payment page title | The page title shown in the browser tab. |
| XRP quote expiry | How long a quoted amount stays fixed, in minutes. Default 15. |
| Payment page: logo | What the payment page shows in its header: the site logo, a picture from the media library (its attachment ID or URL in the field below), or the first letter of the site name. |
| Payment page: accent colour | The one colour of the payment page — buttons, countdown bar, destination tag — with white text on it, so it must be dark enough (contrast 4.5:1). Default `#1f5eff`; a lighter colour is refused on save. |
| Payment page: Xaman API key, WalletConnect project id | Public identifiers, optional. With the Xaman key, customers on a phone get an "Open in wallet app" button. With the WalletConnect project id, every customer paying on the XRP Ledger gets a "Pay with a wallet app (WalletConnect)" button (the wallet section is the XRP Ledger's: none on Xahau, and none once the amount has expired): it shows a code to scan with a wallet app such as Joey Wallet, and the app is told the shop's name and site icon. Restrict them to your shop domain in the respective dashboard. Setup: [Setting up WalletConnect](#setting-up-walletconnect). |

Issuer addresses are not configurable. They are fixed in the core: a wrong issuer would send
customer funds to a dead trustline.

On a Xahau payment page the payment request behind the QR code names the Xahau network, so Xaman
offers to switch if it is set to another one; the browser-wallet buttons stay off there. Xahau's
transactions and tag counter live in tables of their own (`ledger_direct_xahau_tx`,
`ledger_direct_xahau_destination_tag`), shared with the XRP Ledger's in nothing.

The settlement job runs every five minutes on the Action Scheduler, which WooCommerce drives from
WP-Cron. On a site where WP-Cron is disabled in favour of a system cron, make sure that cron calls
`wp-cron.php` every few minutes. Without the job, a customer who closes the payment page before
their transaction confirms is only settled the next time someone visits their payment page.

### Setting up WalletConnect

With a WalletConnect project ID, XRP Ledger payment pages show "Pay with a wallet app (WalletConnect)" above the
browser wallets. The customer scans the code in WalletConnect's dialog with a wallet app on the phone, and the app
signs the payment. The project ID is your shop's own: LedgerDirect does not ship one, and every shop needs its own.
It comes from Reown, the company behind WalletConnect.

1. Sign in at [dashboard.reown.com](https://dashboard.reown.com), or create an account there.
2. Create a project with **New Project** and give it your shop's name.
3. Copy the project's **Project ID**, paste it into **Payment page: WalletConnect project id** in WooCommerce →
   Settings → Payments → LedgerDirect → Manage and click **Save changes**.
4. In the project, open **Configuration**, go to **Domain**, click **+ Domain**, enter your shop's address as scheme
   and host (`https://shop.example.com`, a port only if the shop uses one) and click **Allowlist**. Add every other
   address the payment page is served from, such as a staging shop. Reown then refuses requests from other origins
   ("Invalid App Configuration"), so other sites cannot use your project ID; only `localhost` is always allowed, and
   while the list is empty, every origin is. A change to the list takes up to 15 minutes to apply.
5. Check it, at least 15 minutes after the last change to the allowlist: place an order, open the payment page and
   click **Pay with a wallet app (WalletConnect)**. A dialog with a code opens; scan it with a wallet app that
   supports the XRP Ledger over WalletConnect, such as Joey Wallet. The app shows your shop's name and your site
   icon, if one is set.

The project ID is public, like the Xaman API key: it is in the page source of every payment page. Without one, the
WalletConnect button is not shown; the Xaman code, the address and destination tag, and the browser wallets work as
before.

## Test payments

Set the network to `testnet` and enter a testnet account as the testnet merchant account. Test
accounts come from the [XRP Testnet faucet](https://xrpl.org/xrp-testnet-faucet.html) for XRP, the
[RLUSD faucet](https://tryrlusd.com/) for RLUSD and the [Circle faucet](https://faucet.circle.com/)
for USDC; the receiving account needs the trustlines, the paying wallet needs the tokens.

## The payment page

After checkout the customer lands on `/ledger-direct-payment/<order key>/`, the same key WooCommerce
uses for its own "Order received" page, so a guest can return to it. A wrong key gets a 404 without
a hint whether the order exists. The page is a document of its own: the theme's layout, header and
footer are not loaded, only WordPress's head and footer hooks run.

Behaviour and design come from [`@ledger-direct/payment-ui`](https://github.com/ledger-direct/ledger-direct-payment-ui),
the package every LedgerDirect plugin shares: the five payment states, the countdown, polling,
copy buttons, the QR code with address, destination tag and amount, the address and the tag as QR codes of their own, and browser wallets over
XRPL Connect (Crossmark, GemWallet, MetaMask Snap, Ledger, Otsu, Xyra, and Joey through the package's own adapter; Xaman and WalletConnect
with the identifiers above). The plugin has no build step for it: it ships the package's built
files under `public/`.

| File | From the package | Loaded |
|---|---|---|
| `public/css/payment-page.css` | `dist/payment-page.css` | with the page |
| `public/js/ledger-direct-payment-ui/payment-page.js` | `dist/payment-page.js` | with the page, enqueued only there |
| `public/js/ledger-direct-payment-ui/wallets.js` | `dist/wallets.js` | only when the customer opens the wallet list, by a native `import()` — never enqueued |

`public/js/ledger-direct-payment-ui/VERSION` names the package tag the files were copied from. To
update: copy the three files from the package's `dist/` at the new tag and write the tag into
`VERSION`. The view renders the package's markup contract (`src/README.md` there) from an array of
scalars built by the presenter in `src/Presentation/` — the view must not name a core class, because
the release build prefixes the core's namespace. Every sentence a customer reads is in
`includes/views/ledger-direct_html.php` and the translation catalogue; nothing is rounded or
reformatted in the browser.

The page polls `/wp-json/ledger-direct/v1/payment-status/<order key>`, which returns the same payload
as every other LedgerDirect plugin (`INVARIANTS.md` in the core, "Payment status"), plus a
`redirect` URL once the order no longer waits for payment; a wrong key is refused with 403.

Without JavaScript the page still works: the amount, address and tag are server-rendered, the QR
code is drawn on the server from the same payment request, and the "Check payment now" button is a
plain form that syncs and settles on reload.

## External services

Exchange rates come from the public APIs of Coingecko, Binance and Kraken, and for XAH from Coingecko and
Bitrue, through the core. No
personal or payment data is sent to them; only the current rate is requested when a payment is
quoted or displayed, and rates are cached briefly so a short outage of one source does not
interrupt checkout.

- Coingecko API: [Terms of Service](https://www.coingecko.com/en/terms), [Privacy Policy](https://www.coingecko.com/en/privacy)
- Binance API: [Terms of Use](https://www.binance.com/en/terms), [Privacy Policy](https://www.binance.com/en/privacy)
- Kraken API: [Terms of Service](https://www.kraken.com/legal), [Privacy Policy](https://www.kraken.com/privacy)
- Bitrue API: [Terms of Use](https://support.bitrue.com/hc/en-001/articles/4405473110681-Bitrue-Terms-of-Use), [Privacy Policy](https://support.bitrue.com/hc/en-001/articles/4405473185945-Bitrue-Privacy-Policy)

## Development

How the whole of LedgerDirect is tested across the core, the shared page package and the four
plugins — the layers, what each catches, the nightly end-to-end runs and the manual cases — is in
[`docs/testing.md` of the core](https://github.com/ledger-direct/ledger-direct-core-php/blob/master/docs/testing.md).
The manual cases for this plugin, by the core's case IDs, are in `docs/manual-tests/payment-status.md`.

```
composer install                # runtime and test dependencies
composer phpcs                  # WordPress coding standards
composer phpstan                # static analysis
```

The test suite runs inside the WordPress test suite with WooCommerce present. `bin/install-wp-tests.sh`
fetches both into `/tmp` (or `bin/install-wp-tests-local.sh` against a database you already have):

```
bash bin/install-wp-tests.sh wordpress_test root '' 127.0.0.1 latest
WP_TESTS_DIR=/tmp/wordpress-tests-lib composer test
```

The suite is offline by design — it builds payment records directly rather than calling live price
oracles or the ledger. To work against a local core checkout instead of the released version, add a
path repository to the plugin's `composer.json` and require the branch; keep the committed constraint
on the released version.

Translations: `npm run i18n` regenerates `languages/ledger-direct.pot` and the JSON catalogues the
block checkout needs; the `.po`/`.mo` files are maintained from the `.pot`. German is included.

### Continuous integration and release

Every push and pull request runs `.github/workflows/ci.yml`: PHP syntax, WordPress Coding Standards
(phpcs), PHPStan, the PHPUnit suite on PHP 8.2–8.4 against the current WordPress and WooCommerce,
and the [WordPress Plugin Check](https://github.com/WordPress/plugin-check-action) on a copy of the
plugin built the way the release is.

`.github/workflows/try.yml` builds the try stack of `dev/try` from the checkout, starts it, places a
guest order through WooCommerce's checkout and checks the payment page and the status endpoint
(`dev/try/smoke.sh`), then walks the storefront in a real browser with XRP, RLUSD, USDC and XAH
(`dev/try/browser/visitor.mjs`). `dev/try` is not part of the release (`.distignore`). The stack also
serves the end-to-end harness: its shop service is `wp`, with WP-CLI inside.

The release goes to the WordPress.org plugin directory over SVN: `make release-dry-run` builds
everything the release would ship without touching SVN, `make release` publishes it. The build
installs the Composer dependencies without dev packages, prefixes them with
[PHP-Scoper](https://github.com/humbug/php-scoper) (`scoper.inc.php`) so that another plugin's copy
of the same package cannot clash with ours, and leaves out everything in `.distignore`. The
`readme.txt` next to this file is the plugin directory's page; this README is not shipped.

`ci.yml` and `try.yml` each end in one job that sums up the others, *CI passed* and *Try passed*.
These two are the checks a merge into `main` requires. A job skipped on purpose (a pull request that
changes only documentation) counts as passed, a failed or cancelled one does not. `ci.yml` also runs
the whole suite every Monday.

The rules for `main` are a GitHub ruleset, kept in `.github/rulesets/main.json`: changes only
through a pull request, no approval needed, *CI passed* and *Try passed* green on its last commit,
merged as a squash or a merge commit; no force push, no deletion. Repository admins may merge a pull
request without the checks, never push to `main` directly. A change to the rules is a pull request
that changes the file; after the merge it is applied on GitHub (`gh api -X PUT
repos/<owner>/<repo>/rulesets/<id> --input .github/rulesets/main.json`, the first time `-X POST
repos/<owner>/<repo>/rulesets`). Every Monday, and on demand, `ci.yml` checks that the ruleset on
GitHub matches the file (`.github/rulesets/check.sh`). Who may bypass the rules is not part of that
check: GitHub shows the bypass list only to admins of the repository.

Tags have a ruleset of their own, `.github/rulesets/tags.json`: a tag can be created, never moved
or deleted, so a version on Packagist always stands for the same commit. It is applied and checked
the same way.

## License

MIT — see [LICENSE.md](LICENSE.md).
