<?php

/**
 * LedgerDirect for PrestaShop
 *
 * Copyright (c) 2026 Hardcastle
 * This source file is subject to the MIT license that is bundled with this module in LICENSE.md
 * and available at https://opensource.org/licenses/MIT.
 *
 * @author    Hardcastle <https://www.ledger-direct.com>
 * @copyright 2026 Hardcastle
 * @license   https://opensource.org/licenses/MIT MIT License
 */

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Presentation\AccentColor;
use Hardcastle\LedgerDirect\Core\Price\PriceUnavailableException;
use LedgerDirect\Chain\SupportedChains;
use LedgerDirect\Presentation\GetForm;
use LedgerDirect\Presentation\PageLogo;
use LedgerDirect\Presentation\PaymentIntentPresenter;
use LedgerDirect\Presentation\WalletLibrary;
use LedgerDirect\Service\PaymentSyncService;
use LedgerDirect\Service\ServiceFactory;
use LedgerDirect\Storage\OrderPaymentIntentRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The payment instructions page: what to send, where, and with which
 * destination tag.
 *
 * The quote shown here is the stored one and stays fixed until its expiry
 * passes. Reloading the page never recomputes it — a customer who is mid-way
 * through a wallet transfer must not have the amount change underneath them.
 * Once expired, refreshing is an explicit action, a POST of the page's form,
 * and it updates the stored record in place so the destination account and
 * tag stay the same.
 */
class LedgerdirectPaymentModuleFrontController extends ModuleFrontController
{
    private const REFRESH_MATCH_WAIT_SECONDS = 5;

    public $ssl = true;

    private ?Order $order = null;
    private bool $orderResolved = false;

    /** Set when the customer asked us to check and nothing had arrived yet. */
    private bool $checkedWithoutResult = false;

    /**
     * Every render of the page looks at the ledger first, so a reload shows
     * the current state: the first page after the checkout, a reload, and
     * "Check payment now", which without JavaScript is a reload of this page
     * (a GET form, ld_check=1 next to the page's own parameters).
     *
     * The sync goes through syncAndMatchOrder(), throttled per receiving
     * account like the poll's: a reload inside the window, repeated or from a
     * bookmark, asks no node and matches against what is stored.
     *
     * Runs before initContent(), so what the match finds decides the page as
     * the poll would: a payment that settles the order redirects to the order
     * confirmation instead of rendering instructions the customer no longer
     * needs; a partial or wrong-asset payment is stored and the page shows it.
     * Only the check button adds the notice that nothing has arrived yet.
     *
     * A failing sync or match must not take the page with it: it is logged,
     * and the page shows the payment as stored.
     */
    public function postProcess()
    {
        $order = $this->loadAuthorisedOrder();
        if ($order === null || !PaymentSyncService::isAwaitingPayment($order)) {
            return;
        }

        try {
            $settled = PaymentSyncService::create()->syncAndMatchOrder((int) $order->id);
        } catch (Throwable $exception) {
            ServiceFactory::getInstance()->getLogger()->error('Could not look for the payment on the payment page', [
                'id_order' => (int) $order->id,
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        if ($settled) {
            Tools::redirect($this->confirmationUrl($order));

            return;
        }

        $this->checkedWithoutResult = Tools::isSubmit('ld_check');
    }

    /**
     * Asset registration belongs here, not in initContent(): by the time the
     * latter runs, PrestaShop has already collected the page's media.
     *
     * The page's behaviour and design come from the shared package
     *
     * @ledger-direct/payment-ui, copied into views/ as built files (the
     * version is in views/js/ledger-direct-payment-ui/VERSION). The wallet
     * library is deliberately *not* registered: the page fetches it with a
     * native import() only when a customer opens the wallet list, from the
     * URL the template puts into data-ld-wallets-src. Registering it here
     * would load 1.8 MB on every visit.
     */
    public function setMedia()
    {
        $result = parent::setMedia();
        // The package tag versions both URLs, so an update reaches a browser that cached the old files.
        $version = WalletLibrary::version($this->module->getLocalPath());

        // Both stay out of the theme's "combine, compress and cache" bundles (CccReducer takes only
        // media "all" and scripts without an attribute). A bundle is named after its files' paths,
        // not their content or this version, and a module upgrade does not clear it (only
        // Media::clearCache() does): combined, the page would keep running the old package after an
        // update until the merchant clears the cache by hand.
        $this->registerStylesheet(
            'ledgerdirect-payment-ui',
            'modules/' . $this->module->name . '/views/css/payment-page.css',
            ['media' => 'screen', 'priority' => 200, 'version' => $version]
        );
        $this->registerJavascript(
            'ledgerdirect-payment-ui',
            'modules/' . $this->module->name . '/views/js/ledger-direct-payment-ui/payment-page.js',
            ['position' => 'bottom', 'priority' => 200, 'attributes' => 'defer', 'version' => $version]
        );

        return $result;
    }

    public function initContent()
    {
        parent::initContent();

        if (!$this->module instanceof Ledgerdirect) {
            Tools::redirect('index.php?controller=history');

            return;
        }

        $order = $this->loadAuthorisedOrder();
        if ($order === null) {
            // Deliberately vague and pointed at the customer's own order list:
            // distinguishing "no such order" from "not your order" here would
            // let anyone probe for valid order ids.
            Tools::redirect('index.php?controller=history');

            return;
        }

        // A finished order has no payment page. Whatever happened — settled,
        // cancelled, refunded — the instructions are stale and showing them
        // would invite a second payment.
        if (!PaymentSyncService::isAwaitingPayment($order)) {
            Tools::redirect($this->confirmationUrl($order));

            return;
        }

        $repository = new OrderPaymentIntentRepository();
        $storedIntent = null;
        $priceUnavailable = false;

        try {
            $storedIntent = $repository->find((int) $order->id);
            $paymentIntent = $this->resolvePaymentIntent($order, $repository, $storedIntent);
        } catch (PriceUnavailableException $exception) {
            // No price right now (the oracles failed or disagree) is temporary, and no older
            // rate stands in for it. The quote on record stays as it was: an expired one keeps
            // its refresh button, a missing one is not stored, and the customer tries again.
            ServiceFactory::getInstance()->getLogger()->warning('No price for the payment page, the quote on record stays', [
                'id_order' => (int) $order->id,
                'exception' => $exception->getMessage(),
            ]);
            $paymentIntent = $storedIntent;
            $priceUnavailable = true;
        } catch (Throwable $exception) {
            ServiceFactory::getInstance()->getLogger()->error('Could not present the payment page', [
                'id_order' => (int) $order->id,
                'exception' => $exception->getMessage(),
            ]);
            $paymentIntent = null;
        }

        // A refresh re-matches (see resolvePaymentIntent()); if the new rate
        // turned an earlier partial payment into a full one, the order is paid
        // now and this page is as stale as for any other finished order.
        if (!PaymentSyncService::isAwaitingPaymentById((int) $order->id)) {
            Tools::redirect($this->confirmationUrl($order));

            return;
        }

        $orderCurrency = new Currency((int) $order->id_currency);
        $configProvider = ServiceFactory::getInstance()->getConfigProvider();
        $shopName = (string) $this->context->shop->name;
        $selfUrl = $this->selfUrl($order);

        $this->context->smarty->assign([
            'ld_order_reference' => $order->reference,
            // Tools::displayPrice() is gone in PrestaShop 9; the locale is the
            // supported way to format a price now.
            'ld_order_total' => $this->context->getCurrentLocale()
                ->formatPrice((float) $order->total_paid, $orderCurrency->iso_code),
            'ld_history_url' => $this->context->link->getPageLink('history', true),
            'ld_home_url' => $this->context->link->getPageLink('index', true),
            'ld_cart_url' => $this->context->link->getPageLink('cart', true, null, ['action' => 'show']),
            'ld_confirmation_url' => $this->confirmationUrl($order),
            'ld_self_url' => $selfUrl,
            // "Check payment now": a GET form, whose action loses its query; see GetForm.
            'ld_check_form' => GetForm::fromUrl($selfUrl),
            'ld_checked_no_payment' => $this->checkedWithoutResult,
            'ld_price_unavailable' => $priceUnavailable,
            'ld_poll_url' => $this->context->link->getModuleLink(
                $this->module->name,
                'poll',
                ['id_order' => (int) $order->id, 'key' => $order->secure_key],
                true
            ),
            'ld_quote_seconds' => $configProvider->getQuoteExpirySeconds(),
            // The merchant's part of the design: one accent colour and the logo.
            'ld_shop_name' => $shopName,
            'ld_accent' => AccentColor::sanitize($configProvider->getPageAccentColor()),
            'ld_logo' => PageLogo::resolve(
                $configProvider->getPageLogoMode(),
                $configProvider->getPageLogoPath(),
                $shopName,
                static fn (string $path): bool => is_file(_PS_IMG_DIR_ . $path),
                fn (string $path): string => $this->context->link->getMediaLink(_PS_IMG_ . $path)
            ),
            // Public identifiers of the wallet apps; the page offers those only when set.
            'ld_xaman_key' => $configProvider->getXamanApiKey(),
            'ld_wc_project' => $configProvider->getWalletConnectProjectId(),
            // The wallet library, fetched by the page on demand (see setMedia()).
            'ld_wallets_src' => WalletLibrary::url($this->module->getPathUri(), $this->module->getLocalPath()),
            'ld_intent' => $paymentIntent === null
                ? null
                : PaymentIntentPresenter::present($paymentIntent, ServiceFactory::getInstance()->getSettlementPolicy()),
        ]);

        $this->setTemplate('module:ledgerdirect/views/templates/front/payment.tpl');
    }

    /**
     * Returns the quote to display.
     *
     * Only two things produce a new quote: an order that somehow has none
     * (the intent failed to store at checkout), and an explicit refresh of an
     * expired one, which only the form's POST asks for: a GET carrying
     * ld_refresh, from a bookmark or a link, renders the page as it is. Both
     * go through quoteForOrder($existing), which keeps the
     * destination account and tag — the tag is what ties an incoming ledger
     * transaction back to this order, so reallocating it would orphan a
     * payment already in flight.
     *
     * A refreshed quote starts without a fulfillment: quoteForOrder() carries
     * over the destination, not what already arrived on it. For an order with
     * a partial or wrong-asset payment that would wipe the trace the page is
     * about to show, so the refresh stores the quote and re-runs the local
     * match as one step under the order's lock — no node request, the
     * transactions are already synced — which records the fulfillment against
     * the new amount, or settles the order if the new rate turned the partial
     * payment into a full one.
     *
     * Without a price the core throws PriceUnavailableException before
     * anything is stored or a destination tag is drawn; initContent() then
     * keeps $paymentIntent, the quote on record.
     */
    private function resolvePaymentIntent(Order $order, OrderPaymentIntentRepository $repository, ?PaymentIntent $paymentIntent): ?PaymentIntent
    {
        $expired = $paymentIntent !== null && PaymentIntentPresenter::isExpired($paymentIntent);
        $refreshRequested = self::refreshRequested();

        if ($paymentIntent !== null && !($expired && $refreshRequested)) {
            return $paymentIntent;
        }

        [$chain, $asset] = $paymentIntent !== null
            ? [$paymentIntent->chain, $paymentIntent->baseAsset]
            : (self::chainAndAssetFromOrder($order) ?? [null, null]);
        if ($asset === null) {
            return $paymentIntent;
        }

        $currency = new Currency((int) $order->id_currency);
        $refreshed = ServiceFactory::getInstance()->getPaymentIntentService($chain)->quoteForOrder(
            (float) $order->total_paid,
            $currency->iso_code,
            $asset,
            $paymentIntent
        );

        if ($paymentIntent === null) {
            $repository->save((int) $order->id, $refreshed);

            return $refreshed;
        }

        // Waits for a run holding this order. If it still holds it, the expired quote stays:
        // the page then shows the payment on record and offers the refresh again.
        PaymentSyncService::create()->storeRefreshedQuote((int) $order->id, $refreshed, self::REFRESH_MATCH_WAIT_SECONDS);

        return $repository->find((int) $order->id) ?? $paymentIntent;
    }

    /** A new quote changes the order, so only a POST asks for one. */
    private static function refreshRequested(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ld_refresh']);
    }

    /**
     * Loads the order only if the request proves it belongs to the requester.
     *
     * `secure_key` is what makes the page reachable for a guest checkout too,
     * so it is compared in constant time — it is the only secret guarding the
     * page.
     */
    private function loadAuthorisedOrder(): ?Order
    {
        // Memoised: postProcess() and initContent() both need it, and the
        // second load would come back from PrestaShop's query cache anyway —
        // stale, if postProcess() just settled the order.
        if ($this->orderResolved) {
            return $this->order;
        }

        $this->orderResolved = true;
        $this->order = $this->resolveAuthorisedOrder();

        return $this->order;
    }

    private function resolveAuthorisedOrder(): ?Order
    {
        $orderId = (int) Tools::getValue('id_order');
        if ($orderId <= 0) {
            return null;
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order) || $order->module !== $this->module->name) {
            return null;
        }

        $key = (string) Tools::getValue('key');
        if ($key !== '' && hash_equals((string) $order->secure_key, $key)) {
            return $order;
        }

        // Fallback for a logged-in customer arriving without the key, e.g. from
        // their order history.
        $customerId = (int) $this->context->customer->id;
        if ($customerId > 0 && $customerId === (int) $order->id_customer) {
            return $order;
        }

        return null;
    }

    /**
     * Recovers the chain and asset from the order's payment label for the one case where
     * the intent is missing entirely: the order was created but storing the
     * intent failed. The label is written by this module in the validation
     * controller, so its shape is ours, not free text.
     */
    private static function chainAndAssetFromOrder(Order $order): ?array
    {
        foreach (SupportedChains::chains() as $chain) {
            foreach (SupportedChains::descriptor($chain)->assetCodes() as $asset) {
                if (str_contains((string) $order->payment, '(' . $asset . ')')) {
                    return [$chain, $asset];
                }
            }
        }

        return null;
    }

    private function selfUrl(Order $order): string
    {
        return $this->context->link->getModuleLink(
            $this->module->name,
            'payment',
            ['id_order' => (int) $order->id, 'key' => $order->secure_key],
            true
        );
    }

    private function confirmationUrl(Order $order): string
    {
        return $this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => (int) $order->id_cart,
            'id_module' => (int) $this->module->id,
            'id_order' => (int) $order->id,
            'key' => $order->secure_key,
        ]);
    }
}
