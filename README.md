# LedgerDirect for PrestaShop

[![CI](https://github.com/ledger-direct/ledger-direct-prestashop/actions/workflows/ci.yml/badge.svg)](https://github.com/ledger-direct/ledger-direct-prestashop/actions/workflows/ci.yml)

Accept XRP, RLUSD and USDC directly on the XRP Ledger, and XAH on [Xahau](https://xahau.network) — no
payment processor, no custody, funds
land in the merchant's own wallet.

The module is the PrestaShop 9 adapter over
[`hardcastle/ledger-direct-core`](https://packagist.org/packages/hardcastle/ledger-direct-core), the
shared package that holds the XRPL and pricing logic. Everything platform-specific — persistence,
checkout, order states, the settings screen — lives here; price conversion, the oracle set, the
stablecoin registry and ledger sync live in the core and are not reimplemented.

## Try it in five minutes

A complete PrestaShop 9 shop with the module, on the XRP Ledger and Xahau **testnets** — no account,
no real money. You need Docker and about 2 GB of disk.

```
git clone https://github.com/ledger-direct/ledger-direct-prestashop.git
cd ledger-direct-prestashop/dev/try
docker compose up -d --wait        # first start builds and sets up the shop: about two minutes
```

1. Open http://localhost:8089/ (German at http://localhost:8089/de/): the home page explains the
   demo and offers three hand-painted **miniatures** (2–4 EUR). They are demo articles: their
   pictures and texts are not under the MIT licence; see
   [`dev/try/catalog/NOTICE.md`](dev/try/catalog/NOTICE.md). Put one in the cart and check out as a
   guest with *Pay with XRP*, *RLUSD*, *USDC* or *XAH*.
2. The payment page shows the amount, the receiving account and the destination tag. Pay it from a
   testnet wallet — [Xaman](https://xaman.app/) in testnet mode or [Crossmark](https://crossmark.io/)
   — funded from the [XRP Testnet faucet](https://xrpl.org/resources/dev-tools/xrp-faucets); RLUSD
   and USDC come from the [RLUSD faucet](https://tryrlusd.com/) and the
   [Circle faucet](https://faucet.circle.com/); XAH from the Xahau testnet faucet at
   [xahau-test.net](https://xahau-test.net/), with the wallet switched to the Xahau testnet. Send
   the amount exactly as shown, **with the destination tag**, or connect the wallet with the
   buttons on the page.
3. The page notices the payment within seconds and moves on to the order confirmation; the order is
   *Payment accepted* in the Back Office at http://localhost:8089/admin-dev/ (demo login
   `demo@example.com` / `demo-ledgerdirect-1` — a local demo login, never reuse it).

On its first start the shop creates its own testnet wallet from the faucet and sets the trust lines
to the RLUSD and USDC issuers on it, so all three assets can be paid right away (`docker compose logs
prestashop` names the address). A stablecoin whose issuer is not on the testnet, as
happens for a while after a testnet reset, stays off by itself: the log names it, the other one is
offered, and the next start tries again. XAH goes to a second account that the shop makes and funds on the
Xahau testnet: one account per chain, because the same address is a different account there. The
seeds stay in the stack's volume, testnet only. When the testnet has been reset, the next start
notices and creates a new wallet. To receive into an address of your own instead — it then needs
the trust lines itself:

```
LD_TESTNET_ACCOUNT=r... docker compose up -d --wait
```

Setting `LD_TESTNET_ACCOUNT` later works too: the next `up` applies it to the existing shop.
It sets the XRP Ledger account only; XAH keeps going to the shop's own Xahau account, and every start
sets it again. If the Xahau testnet or its faucet does not answer, the XAH settings stay as they were
(on a fresh shop: XAH off) and the next `up` tries again.
`LD_TRY_PORT` moves the shop off port 8089. `docker compose down` stops the stack and keeps the shop
and its orders; `docker compose down -v` resets everything, and the next `up` sets up a fresh shop.
The shop image is always built from your checkout; none is published, because the PrestaShop base
image bundles PrestaShop SA's modules under licences of their own. After a `git pull`,
`docker compose up -d --wait` builds the new state and updates the existing shop. The shop is [PrestaShop Flashlight](https://github.com/PrestaShop/prestashop-flashlight),
PrestaShop's own pre-installed image; this is not an official PrestaShop image, and the shop is for
trying the module, not for production. The folder also works as `LD_E2E_PRESTASHOP_COMPOSE_DIR` for
the [end-to-end harness](https://github.com/ledger-direct/ledger-direct-e2e) (base URL
`http://localhost:8089`).

## How it works

A customer picks XRP, RLUSD or USDC at checkout. The order is placed straight away in a
**Awaiting XRPL payment** state and the customer gets a payment page: the exact amount, the shop's
receiving address, and a **destination tag** unique to that order. The tag is what ties an incoming
ledger transaction back to the order, so one wallet address serves every customer.

The quote is fixed for a configurable window (five minutes by default). Reloading the page never
changes the amount; once the quote lapses the customer can ask for an updated one, and the
destination tag stays the same so a payment already in flight is not orphaned.

Payments are confirmed three ways, which is deliberate redundancy:

- the payment page polls while the customer is watching,
- a **check now** button for anyone who would rather not wait (and for browsers without JavaScript),
- a cron endpoint that settles orders for customers who closed the page.

An order is credited only from the ledger's `delivered_amount`, only when what arrived covers the
requested amount, and — for stablecoins — only when the currency and issuer match. Several payments
in the quoted asset add up, so a customer who sent too little can send the rest. Anything else stays
open, and the payment page says why: it shows one of five states — waiting, expired, partial payment
(with the outstanding amount), wrong token (with the full amount still due), or paid — and updates
in place while the customer watches, without reloading.

The merchant sees the same thing from the other side. A payment that arrives but does not pay the
order moves it to its own state, **XRPL payment incomplete** — visible in the order list, filterable,
and dated in the order history — and the order page carries a LedgerDirect panel with the state,
what was requested, what arrived, what is still outstanding, and every transaction on the order's
destination tag linked to the explorer. Nothing on that panel changes the order; settling remains
the sync's job.

The page asks the server every 8 seconds. That endpoint syncs with the XRPL node at most once every
5 seconds per receiving account, whatever the number of customers waiting; in between it answers
from what is already stored. A guest order can poll too — the link carries the order's secret, and
no login is required.

## Requirements

- PrestaShop 9
- PHP 8.2 or newer
- An XRP Ledger account. Accepting RLUSD or USDC additionally requires a **trustline** to the
  respective issuer on that account, or payments will fail on the ledger.
- For XAH, an account on Xahau. Use one that receives on Xahau alone: the same address is a different
  account on each chain, and the module keeps the two apart.

## Installation

Download
[`ledgerdirect.zip`](https://github.com/ledger-direct/ledger-direct-prestashop/releases/latest/download/ledgerdirect.zip),
the module with its dependencies, and upload it in the Back Office (Modules → Module Manager → Upload
a module). The link always points to the newest version; every version is on the
[releases page](https://github.com/ledger-direct/ledger-direct-prestashop/releases).

A checkout of this repository works too, as `modules/ledgerdirect`. It carries no dependencies:
run `composer install --no-dev` in it first.

Installing creates two tables for ledger data plus one for payment records, and registers the
"Awaiting XRPL payment" order state. Uninstalling deliberately **keeps** the tables: the
destination-tag counter cannot be reconstructed, and reusing tags would match new orders against
old payments.

Upgrading from an earlier version runs the module's migrations (`upgrade/`) through PrestaShop's
usual upgrade step in the Module Manager. Version 0.2.0 adds a `network` column to the synced
transactions; existing rows are backfilled from their CTID. Version 0.5.2 renames the CTID column
to `tx_ctid`, the name core 0.9 uses on every platform.

PrestaShop does not run that step by itself when newer files arrive. Until it has run, the
module's configuration page and the LedgerDirect panel on each order name both versions, and a
failed sync says in the log (Advanced Parameters → Logs) that the upgrade is pending — payments may
not be confirmed while the database is behind the files.

## Configuration

Modules → LedgerDirect → Configure:

| Setting | |
|---|---|
| Receiving address | The shop's XRPL account. Validated as an XRPL address before it is saved. |
| Network | `testnet` or `mainnet`. The address must belong to the selected one. |
| Payment methods | XRP, RLUSD, USDC. Stablecoins are off by default — they need a trustline first. |
| Quote validity | How long a quoted amount stays fixed, 60–3600 seconds. |
| Logo | What the payment page shows in its header: the shop logo, a picture from the shop's `img/` directory (a path relative to it, e.g. `brand/logo.png`), or the first letter of the shop name. |
| Accent colour | The one colour of the payment page — buttons, countdown bar, destination tag — with white text on it, so it must be dark enough (contrast 4.5:1). Default `#1f5eff`. |
| Xaman API key, WalletConnect project id | Public identifiers, optional. With the Xaman key, customers on a phone get an "Open in wallet app" button. With the WalletConnect project id, every customer paying on the XRP Ledger gets a "Pay with a wallet app (WalletConnect)" button (the wallet section is the XRP Ledger's: none on Xahau, and none once the amount has expired): it shows a code to scan with a wallet app such as Joey Wallet, and the app is told the shop's name and favicon. Setup: [Setting up WalletConnect](#setting-up-walletconnect). |

Issuer addresses are shown on that screen but cannot be edited. They are fixed in the core: a wrong
issuer would send customer funds to a dead trustline.

**Xahau settings** is the fieldset below: the network, one receiving address per network, and the
switch *Accept XAH*, off by default. Xahau speaks the XRP Ledger's protocol on a network of its own:
payments in XAH by destination tag, priced from Coingecko and Bitrue (XAH trades on Bitrue alone; a
euro price rests on Coingecko). The payment request behind the QR code names the Xahau network, so
Xaman offers to switch if it is set to another one; the browser-wallet buttons stay off on a Xahau
page. Xahau's transactions and tag counter live in tables of their own (`ledger_direct_xahau_tx`,
`ledger_direct_xahau_destination_tag`), shared with the XRP Ledger's in nothing.

The same screen shows the cron URL, including its token:

```
https://<shop>/module/ledgerdirect/cron?token=<token>
```

Call it every few minutes. Without it, a customer who closes the payment page before their
transaction confirms is only settled the next time someone visits their payment page.

### Setting up WalletConnect

With a WalletConnect project ID, XRP Ledger payment pages show "Pay with a wallet app (WalletConnect)" above the
browser wallets. The customer scans the code in WalletConnect's dialog with a wallet app on the phone, and the app
signs the payment. The project ID is your shop's own: LedgerDirect does not ship one, and every shop needs its own.
It comes from Reown, the company behind WalletConnect.

1. Sign in at [dashboard.reown.com](https://dashboard.reown.com), or create an account there.
2. Create a project with **New Project** and give it your shop's name.
3. Copy the project's **Project ID**, paste it into **WalletConnect project id** in Modules → LedgerDirect →
   Configure and click **Save**. With several shops on different domains (multistore), either put every domain on the
   project's allowlist (step 4), or select a shop in the multistore context at the top of the back office and enter
   its own project ID there.
4. In the project, open **Configuration**, go to **Domain**, click **+ Domain**, enter your shop's address as scheme
   and host (`https://shop.example.com`, a port only if the shop uses one) and click **Allowlist**. Add every other
   address the payment page is served from, such as a staging shop. Reown then refuses requests from other origins
   ("Invalid App Configuration"), so other sites cannot use your project ID; only `localhost` is always allowed, and
   while the list is empty, every origin is. A change to the list takes up to 15 minutes to apply.
5. Check it, at least 15 minutes after the last change to the allowlist: place an order, open the payment page and
   click **Pay with a wallet app (WalletConnect)**. A dialog with a code opens; scan it with a wallet app that
   supports the XRP Ledger over WalletConnect, such as Joey Wallet. The app shows your shop's name and your shop's
   favicon.

The project ID is public, like the Xaman API key: it is in the page source of every payment page. Without one, the
WalletConnect button is not shown; the Xaman code, the address and destination tag, and the browser wallets work as
before.

## The payment page

After checkout the customer lands on `/module/ledgerdirect/payment`, reachable by the order's
`secure_key`, so a guest can return to it. The page stands on its own — the module answers
PrestaShop's `overrideLayoutTemplate` hook with the theme's content-only layout for this one
page, so the theme's `<head>` and stylesheets stay and its header, footer and columns go.

Behaviour and design come from [`@ledger-direct/payment-ui`](https://github.com/ledger-direct/ledger-direct-payment-ui),
the package every LedgerDirect plugin shares: the five payment states, the countdown, polling,
copy buttons, the QR code with address, destination tag and amount, the address and the tag as QR codes of their own, and browser wallets over
XRPL Connect (Crossmark, GemWallet, MetaMask Snap, Ledger, Otsu, Xyra, and Joey through the package's own adapter; Xaman and WalletConnect
with the identifiers above). The module has no build step: it copies the package's built files
into `views/`.

| File | From the package | Loaded |
|---|---|---|
| `views/css/payment-page.css` | `dist/payment-page.css` | with the page |
| `views/js/ledger-direct-payment-ui/payment-page.js` | `dist/payment-page.js` | with the page |
| `views/js/ledger-direct-payment-ui/wallets.js` | `dist/wallets.js` | only when the customer opens the wallet list, by a native `import()` |

`views/js/ledger-direct-payment-ui/VERSION` names the package tag the files were copied from; the URL
of `wallets.js` carries it, so a browser does not keep a copy cached before an update. To
update: copy the three files from the package's `dist/` at the new tag and write the tag into
`VERSION`. The markup the template renders is the package's contract (`src/README.md` there);
every sentence a customer reads is in `views/templates/front/payment.tpl` and the XLIFF catalogues,
nothing is rounded or reformatted in the browser.

Without JavaScript the page still works: the amount, address and tag are server-rendered, the QR
code is drawn on the server from the same payment request, and the "Check payment now" button is a
plain form.

## Development

How the whole of LedgerDirect is tested across the core, the shared page package and the four plugins — the layers, what each catches, the nightly end-to-end runs and the manual cases — is in [`docs/testing.md` of the core](https://github.com/ledger-direct/ledger-direct-core-php/blob/master/docs/testing.md).

Development tooling lives in `dev/`, as a Composer project of its own. That separation is
load-bearing: PrestaShop autoloads the module's `vendor/` on every request, so a dev dependency
installed there can shadow the shop's own copy of the same package. `dev/vendor/` is never
autoloaded.

The shop runs from a Docker Compose harness that sits one level above this repository and mounts
this directory into `modules/ledgerdirect`.

```
composer install                # the module's runtime dependencies
composer install -d dev         # test tooling

docker compose up -d            # from the harness directory; :8080, Back Office at /admin-dev
```

```
composer test -d dev            # unit suite, no PrestaShop needed

docker compose exec -u www-data -w /var/www/html/modules/ledgerdirect prestashop \
  php dev/vendor/bin/phpunit -c dev/phpunit.xml.dist --testsuite integration

docker compose exec -u www-data -w /var/www/html/modules/ledgerdirect prestashop \
  php dev/vendor/bin/phpstan analyse -c dev/phpstan.neon.dist
```

The unit suite runs anywhere. The integration suite needs a booted PrestaShop and its database, and
is offline by design — it builds payment records directly rather than calling live price oracles.

The code follows the [PrestaShop coding standard](https://github.com/PrestaShop/php-dev-tools):

```
composer cs-check -d dev        # report violations
composer cs-fix -d dev          # fix them
```

### Continuous integration

Every push and pull request runs `.github/workflows/ci.yml`, modelled on the checks PrestaShop
applies to its own modules: PHP syntax on 8.2–8.4, PHP-CS-Fixer, PHPStan against PrestaShop 9.0 and
9.1, both PHPUnit suites, and a release archive. The integration suite runs in
[PrestaShop Flashlight](https://github.com/PrestaShop/prestashop-flashlight), a pre-installed shop
that boots from a dump; the same stack can be started locally with
`docker compose -f dev/ci/docker-compose.yml up -d --wait` (shop on :8000).

The release job builds the zip a merchant uploads: `git archive` applies the `export-ignore` rules
in `.gitattributes`, runtime dependencies are bundled with `composer install --no-dev`, and every
directory gets an `index.php`. The zip is attached to the workflow run as an artifact. Its steps
are an action of this repository, `.github/actions/release-archive`.

A version tag runs `.github/workflows/release.yml`: the same action builds the zip from the tagged
commit, and a GitHub release is published with `ledgerdirect.zip` as its asset and the tag's section
of `CHANGELOG.md` as its notes. A tag that is not the version in `ledgerdirect.php` gets no release.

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

## Translations

English, German, French, Dutch, Spanish and European Portuguese (pt-PT), as XLIFF catalogues under
`translations/<locale>/`, in two domains: `Modules.Ledgerdirect.Shop` for what a customer reads and
`Modules.Ledgerdirect.Admin` for the Back Office. PrestaShop loads a catalogue only for a language
installed in the shop. The two order states are named at install time from
`Installer::ORDER_STATE_NAMES`; a language installed later gets the names of the shop's default
language, which PrestaShop copies (`Language::loadUpdateSQL()`). Rename them under Orders → Statuses.

`tests/Unit/TranslationCatalogueTest.php` checks every text the code passes to `trans()` or `{l}`
against every catalogue: present, not empty, the same placeholders and tags, and not left in English.

## License

MIT — see [LICENSE.md](LICENSE.md).
