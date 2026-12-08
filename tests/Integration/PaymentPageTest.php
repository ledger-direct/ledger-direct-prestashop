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

declare(strict_types=1);

namespace LedgerDirect\Tests\Integration;

use GuzzleHttp\Psr7\Response;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use LedgerDirect\Chain\SupportedChains;
use LedgerDirect\Install\Installer;
use LedgerDirect\Port\PrestaShopConfigProvider;
use LedgerDirect\Service\PaymentSyncService;
use LedgerDirect\Service\ServiceFactory;
use LedgerDirect\Storage\OrderPaymentIntentRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The payment page as a customer's browser receives it — over HTTP, through
 * the real front controller, the real theme and the module's layout hook.
 *
 * What it proves is the markup contract of @ledger-direct/payment-ui: the
 * root attributes the script and the end-to-end harness read, the amount
 * exactly as the core states it, the package's assets, and that the page
 * stands on its own without the theme's header. Rendering through Smarty in
 * isolation would miss the last two.
 */
final class PaymentPageTest extends IntegrationTestCase
{
    private const DESTINATION = 'raXkRCAYkqaoFYCeVej93SzCTtiAbbRzAg';
    private const AMOUNT_XRP = 15.06378;
    private const PARTIAL_XRP = 5.0;

    private \Order $order;
    private \Cart $cart;
    private OrderPaymentIntentRepository $intents;
    private string $previousDestination;
    private string $previousNetwork;
    private ?string $seededRateKey = null;
    /** @var array<string, mixed> the factory's properties before a stub went in */
    private array $savedFactory = [];
    /** @var array<string, mixed>|null the request parameters before a test set its own */
    private ?array $savedGet = null;

    protected function setUp(): void
    {
        $this->intents = new OrderPaymentIntentRepository();

        $this->previousDestination = (string) \Configuration::get(PrestaShopConfigProvider::KEY_DESTINATION_ACCOUNT);
        \Configuration::updateValue(PrestaShopConfigProvider::KEY_DESTINATION_ACCOUNT, self::DESTINATION);

        // The seeded rate and the planted payments are the testnet's.
        $this->previousNetwork = (string) \Configuration::get(PrestaShopConfigProvider::KEY_NETWORK);
        \Configuration::updateValue(PrestaShopConfigProvider::KEY_NETWORK, 'testnet');

        $this->createAwaitingOrder();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedFactory as $property => $value) {
            (new \ReflectionProperty(ServiceFactory::class, $property))->setValue(ServiceFactory::getInstance(), $value);
        }

        if ($this->savedGet !== null) {
            $_GET = $this->savedGet;
        }

        self::removeUnpricedCurrency();

        if ($this->seededRateKey !== null) {
            ServiceFactory::getInstance()->getRateCache()->delete($this->seededRateKey);
        }

        if (isset($this->order) && \Validate::isLoadedObject($this->order)) {
            \Db::getInstance()->execute(
                'DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_ORDER_PAYMENT_INTENT . '`
                 WHERE `id_order` = ' . (int) $this->order->id
            );
            $this->order->delete();
        }

        if (isset($this->cart) && \Validate::isLoadedObject($this->cart)) {
            $this->cart->delete();
        }

        \Configuration::updateValue(PrestaShopConfigProvider::KEY_DESTINATION_ACCOUNT, $this->previousDestination);
        \Configuration::updateValue(PrestaShopConfigProvider::KEY_NETWORK, $this->previousNetwork);
    }

    public function testThePageRendersTheMarkupContractForAWaitingOrder(): void
    {
        [$status, $html] = $this->fetchPage();

        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="waiting"', $html);
        self::assertStringContainsString('data-ld-amount-requested="15.06378"', $html);
        self::assertStringContainsString('data-ld-asset="XRP"', $html);
        self::assertStringContainsString('data-ld-amount-drops="15063780"', $html);
        self::assertStringContainsString('data-ld-account data-value="' . self::DESTINATION . '"', $html);
        self::assertStringContainsString('data-ld-tag data-value="' . $this->destinationTag() . '"', $html);
        self::assertStringContainsString('data-ld-payment-uri="https://xrplf.org//send?to=' . self::DESTINATION . '&amp;dt=' . $this->destinationTag() . '&amp;amount=15.06378&amp;network=TESTNET"', $html);
        self::assertMatchesRegularExpression('~data-ld-poll-url="[^"]*module/ledgerdirect/poll[^"]*"~', $html);
        $version = trim((string) file_get_contents(_PS_MODULE_DIR_ . 'ledgerdirect/views/js/ledger-direct-payment-ui/VERSION'));
        self::assertStringContainsString('data-ld-wallets-src="/modules/ledgerdirect/views/js/ledger-direct-payment-ui/wallets.js?v=' . $version . '"', $html);
    }

    /**
     * The page script and the stylesheet carry the package tag, so a browser
     * that cached them before an update fetches the new files - with the
     * theme's "combine, compress and cache" on as well as off. Combined into a
     * theme bundle, whose name does not change with their content, an update
     * would not reach the page until the cache was cleared by hand.
     */
    public function testThePageScriptAndStylesheetCarryThePackageVersionWithOrWithoutCcc(): void
    {
        $version = trim((string) file_get_contents(_PS_MODULE_DIR_ . 'ledgerdirect/views/js/ledger-direct-payment-ui/VERSION'));
        $previous = [
            'PS_JS_THEME_CACHE' => \Configuration::get('PS_JS_THEME_CACHE'),
            'PS_CSS_THEME_CACHE' => \Configuration::get('PS_CSS_THEME_CACHE'),
        ];

        try {
            foreach (['1', '0'] as $ccc) {
                \Configuration::updateValue('PS_JS_THEME_CACHE', $ccc);
                \Configuration::updateValue('PS_CSS_THEME_CACHE', $ccc);

                [, $html] = $this->fetchPage();

                self::assertMatchesRegularExpression(
                    '~<script[^>]+src="[^"]*views/js/ledger-direct-payment-ui/payment-page\.js\?' . preg_quote($version, '~') . '"~',
                    $html,
                    'the page script, CCC ' . $ccc
                );
                self::assertMatchesRegularExpression(
                    '~<link[^>]+href="[^"]*views/css/payment-page\.css\?' . preg_quote($version, '~') . '"~',
                    $html,
                    'the stylesheet, CCC ' . $ccc
                );
            }
        } finally {
            foreach ($previous as $key => $value) {
                \Configuration::updateValue($key, $value);
            }
        }
    }

    public function testThePageShowsTheAmountExactlyAsTheCoreStatesIt(): void
    {
        [, $html] = $this->fetchPage();

        // The visible amount, unrounded and unpadded — the number a customer copies.
        self::assertMatchesRegularExpression('~data-ld-amount>15\.06378<~', $html);
        self::assertStringNotContainsString('15.063780', $html);
    }

    /**
     * With the theme's "combine, compress and cache" on, the module's files
     * are merged into the theme bundles, so the test follows the tags and
     * looks inside: the package CSS scopes everything under .ld-page, the
     * package script looks for [data-ld-page].
     */
    public function testThePageLoadsThePackageAssetsButNotTheWalletLibrary(): void
    {
        [, $html] = $this->fetchPage();

        preg_match_all('~<link[^>]+rel="stylesheet"[^>]+href="([^"]+)"~', $html, $css);
        preg_match_all('~<script[^>]+src="([^"]+)"~', $html, $js);

        self::assertTrue($this->anyAssetContains($css[1], 'payment-page.css', '.ld-page'), 'the package stylesheet is not on the page');
        self::assertTrue($this->anyAssetContains($js[1], 'payment-page.js', 'data-ld-page'), 'the package script is not on the page');
        self::assertDoesNotMatchRegularExpression('~<script[^>]+wallets\.js~', $html);
    }

    /**
     * @param string[] $urls
     */
    private function anyAssetContains(array $urls, string $fileName, string $needle): bool
    {
        foreach ($urls as $url) {
            if (str_contains($url, $fileName)) {
                return true;
            }
        }

        foreach ($urls as $url) {
            if (str_contains($this->fetch($url)[1], $needle)) {
                return true;
            }
        }

        return false;
    }

    public function testThePageStandsOnItsOwnWithoutTheThemesHeader(): void
    {
        [, $html] = $this->fetchPage();

        self::assertStringContainsString('class="ld-page"', $html);
        // The theme's content-only layout keeps empty <header>/<footer> shells;
        // what must be gone is their content — the logo, the cart, the footer blocks.
        self::assertStringContainsString('layout-content-only', $html);
        self::assertStringNotContainsString('_desktop_logo', $html);
        self::assertStringNotContainsString('_desktop_cart', $html);
        self::assertStringNotContainsString('footer-container', $html);
    }

    public function testEverySentenceOfTheStatesIsRenderedWhateverTheState(): void
    {
        [, $html] = $this->fetchPage();

        foreach (['partial', 'wrong_asset', 'expired'] as $state) {
            self::assertStringContainsString('data-ld-block="' . $state . '"', $html);
            self::assertStringContainsString('data-ld-status-for="' . $state . '"', $html);
        }
        self::assertStringContainsString('data-ld-success', $html);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function friendlyUrls(): array
    {
        return ['with friendly URLs' => [true], 'without friendly URLs' => [false]];
    }

    /**
     * "Check payment now" without JavaScript: a GET form to the page itself.
     * A browser drops the query of a GET form's action, so the page's own
     * parameters are hidden fields: the order and its key, and without
     * friendly URLs also fc, module and controller. The form is submitted as
     * a browser does it, twice: each time the page again, with the hint that
     * nothing has arrived, and no new quote. Getting a new amount stays a POST.
     */
    #[DataProvider('friendlyUrls')]
    public function testCheckingWithoutJavaScriptIsAGetFormThatReloadsThePage(bool $friendly): void
    {
        $orderId = (int) $this->order->id;
        $before = $this->intents->find($orderId);
        $previous = \Configuration::get('PS_REWRITING_SETTINGS');
        \Configuration::updateValue('PS_REWRITING_SETTINGS', $friendly ? 1 : 0);

        try {
            [$status, $html] = $this->fetch($friendly ? $this->pageUrl() : $this->pageUrlWithoutFriendlyUrls());
            self::assertSame(200, $status);

            $page = self::dom($html);
            $form = self::single($page, '//form[@data-ld-check-form]');
            self::assertSame('get', strtolower($form->getAttribute('method')));
            self::assertSame('post', strtolower(self::single($page, '//form[.//button[@name="ld_refresh"]]')->getAttribute('method')), 'a new amount changes the order');

            $action = $form->getAttribute('action');
            self::assertNull(parse_url($action, PHP_URL_QUERY), 'a browser drops the query of a GET form\'s action');
            $fields = self::submitted($page, $form);
            self::assertSame((string) $orderId, $fields['id_order'] ?? null);
            self::assertSame($this->order->secure_key, $fields['key'] ?? null);
            self::assertSame('1', $fields['ld_check'] ?? null);
            if ($friendly) {
                self::assertStringEndsWith('/module/ledgerdirect/payment', (string) parse_url($action, PHP_URL_PATH));
                self::assertArrayNotHasKey('fc', $fields);
            } else {
                self::assertStringEndsWith('/index.php', (string) parse_url($action, PHP_URL_PATH));
                self::assertSame('module', $fields['fc'] ?? null);
                self::assertSame('ledgerdirect', $fields['module'] ?? null);
                self::assertSame('payment', $fields['controller'] ?? null);
            }

            foreach ([1, 2] as $press) {
                [$status, $html] = $this->fetch($action . '?' . http_build_query($fields));
                self::assertSame(200, $status, "press {$press}: the page again, not a redirect");

                $checked = self::dom($html);
                self::assertSame('waiting', self::single($checked, '//*[@data-ld-page]')->getAttribute('data-ld-state'), "press {$press}");
                self::assertFalse(self::single($checked, '//*[@data-ld-toast]')->hasAttribute('hidden'), "press {$press}: the check ran and found nothing");
                self::assertSame($fields, self::submitted($checked, self::single($checked, '//form[@data-ld-check-form]')), "press {$press}: the same form again");
            }
        } finally {
            \Configuration::updateValue('PS_REWRITING_SETTINGS', $previous);
        }

        self::assertSame($before->toArray(), $this->intents->find($orderId)?->toArray(), 'no new quote, nothing written');
        self::assertTrue(PaymentSyncService::isAwaitingPaymentById($orderId));
    }

    /**
     * The time the amount is guaranteed, as a browser without JavaScript
     * shows it: minutes and seconds, the form the script writes into the same
     * place, in front of "minutes".
     */
    public function testTheGuaranteedTimeReadsInMinutesAndSeconds(): void
    {
        $orderId = (int) $this->order->id;
        $this->intents->save($orderId, PaymentIntent::fromArray(['expiry' => time() + 260] + $this->intents->find($orderId)->toArray()));

        [$status, $html] = $this->fetchPage();
        $page = self::dom($html);
        $countdown = trim(self::single($page, '//*[@data-ld-countdown]')->textContent);
        $timer = (string) preg_replace('/\s+/', ' ', trim(self::single($page, '//*[@data-ld-timer]')->textContent));

        self::assertSame(200, $status);
        // 260 seconds are 4:20; a slow run may have used a few of them.
        self::assertMatchesRegularExpression('/^4:(1[0-9]|20)$/', $countdown, 'minutes and seconds, not 260');
        self::assertSame('Amount guaranteed for ' . $countdown . ' minutes', $timer);
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function reloads(): array
    {
        return ['"Check payment now"' => [['ld_check' => '1']], 'a plain reload' => [[]]];
    }

    /**
     * Every render of the page looks at the ledger, the check as well as a
     * plain reload, and both are GETs that a browser may repeat or keep as a
     * bookmark. They reach the ledger node no more often than the poll: once
     * per throttle window and receiving account, however often they are sent.
     *
     * In this process, as the front controller handles the request, with a
     * node stub that counts: the web server's process cannot be given a stub.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('reloads')]
    public function testRepeatedReloadsAskTheNodeOncePerThrottleWindow(array $parameters): void
    {
        // An account no throttle mark exists for yet, so the first render syncs.
        $account = 'rCheckThrottle' . bin2hex(random_bytes(8));
        \Configuration::updateValue(PrestaShopConfigProvider::KEY_DESTINATION_ACCOUNT, $account);

        $requests = [];
        $this->replaceInFactory('httpClient', new class($requests) implements ClientInterface {
            /** @param list<array<string, mixed>> $requests */
            public function __construct(private array &$requests)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = json_decode((string) $request->getBody(), true)['params'][0] ?? [];

                return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['result' => ['status' => 'success', 'transactions' => []]]));
            }
        });
        $this->replaceInFactory('syncServices', []);

        require_once _PS_MODULE_DIR_ . 'ledgerdirect/controllers/front/payment.php';
        $this->savedGet = $_GET;
        $_GET = [
            'module' => 'ledgerdirect',
            'controller' => 'payment',
            'id_order' => (string) $this->order->id,
            'key' => $this->order->secure_key,
        ] + $parameters;
        $controller = \Context::getContext()->controller;

        try {
            for ($press = 1; $press <= 3; ++$press) {
                (new \LedgerdirectPaymentModuleFrontController())->postProcess();
            }
        } finally {
            \Context::getContext()->controller = $controller;
            \Db::getInstance()->execute(
                'DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_RATE_CACHE . '`
                 WHERE `cache_key` LIKE "%' . pSQL(substr(hash('sha256', $account), 0, 16)) . '%"'
            );
        }

        $toTheAccount = array_filter($requests, static fn (array $params): bool => ($params['account'] ?? null) === $account);
        self::assertCount(1, $toTheAccount, 'three renders inside the window, one sync');
        self::assertTrue(PaymentSyncService::isAwaitingPaymentById((int) $this->order->id));
    }

    /**
     * A plain reload shows what the poll would: a payment that settles the
     * order moves the page on to the order confirmation, as on the other
     * platforms; the customer has nothing left to do here.
     */
    public function testAPlainReloadThatFindsThePaymentMovesOnToTheOrder(): void
    {
        $orderId = (int) $this->order->id;
        $hash = $this->plantPayment('15063780');

        try {
            [$status, , $location] = $this->fetchPage();
        } finally {
            \Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_TX . '` WHERE `hash` = "' . pSQL($hash) . '"');
        }

        self::assertSame(302, $status);
        self::assertStringContainsString('order-confirmation', $location);
        self::assertStringContainsString('id_order=' . $orderId, $location);
        self::assertFalse(PaymentSyncService::isAwaitingPaymentById($orderId), 'the order is paid');
        self::assertSame($hash, $this->intents->find($orderId)?->hash);
    }

    /**
     * A payment that does not cover the amount is shown on a plain reload,
     * with what is still missing; the page stays.
     */
    public function testAPlainReloadShowsAPartialPayment(): void
    {
        $orderId = (int) $this->order->id;
        $hash = $this->plantPayment((string) (self::PARTIAL_XRP * 1000000));

        try {
            [$status, $html] = $this->fetchPage();
        } finally {
            \Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_TX . '` WHERE `hash` = "' . pSQL($hash) . '"');
        }

        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="partial"', $html);
        self::assertSame($hash, $this->intents->find($orderId)?->hash);
        self::assertTrue(PaymentSyncService::isAwaitingPaymentById($orderId));
    }

    /**
     * A new amount changes the order, so only the form's POST asks for one.
     * The same parameter in a GET, from a bookmark or a link, renders the
     * page as it is: the expired quote with its button, no new quote and no
     * destination tag drawn.
     */
    public function testAGetWithTheRefreshParameterDoesNotRequestANewAmount(): void
    {
        $orderId = (int) $this->order->id;
        $expired = PaymentIntent::fromArray(['expiry' => time() - 60] + $this->intents->find($orderId)->toArray());
        $this->intents->save($orderId, $expired);
        $this->seedExchangeRate();
        $tagsBefore = $this->tagCounter();

        [$status, $html] = $this->fetch(\Context::getContext()->link->getModuleLink(
            'ledgerdirect',
            'payment',
            ['id_order' => $orderId, 'key' => $this->order->secure_key, 'ld_refresh' => 1],
            true
        ));

        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="expired"', $html);
        self::assertStringContainsString('name="ld_refresh"', $html, 'the refresh stays on offer');
        self::assertSame($expired->toArray(), $this->intents->find($orderId)?->toArray(), 'no new quote');
        self::assertSame($tagsBefore, $this->tagCounter());
    }

    /**
     * The throttle mark for every receiving account the shop syncs, so that a
     * render over HTTP asks no ledger node. The mark lasts a few seconds:
     * fetch() sets it right before each request.
     */
    private function markEveryAccountSynced(): void
    {
        $config = ServiceFactory::getInstance()->getConfigProvider();
        foreach (SupportedChains::chains() as $chain) {
            $account = $config->getDestinationAccount($chain);
            if ($account !== '') {
                ServiceFactory::getInstance()->getSyncThrottle($chain)->markSynced($config->getNetwork($chain), $account);
            }
        }
    }

    private function replaceInFactory(string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty(ServiceFactory::class, $property);
        $this->savedFactory[$property] ??= $reflection->getValue(ServiceFactory::getInstance());
        $reflection->setValue(ServiceFactory::getInstance(), $value);
    }

    private function pageUrl(): string
    {
        return \Context::getContext()->link->getModuleLink(
            'ledgerdirect',
            'payment',
            ['id_order' => (int) $this->order->id, 'key' => $this->order->secure_key],
            true
        );
    }

    /** The page as PrestaShop links it without friendly URLs: index.php and the routing parameters. */
    private function pageUrlWithoutFriendlyUrls(): string
    {
        $parts = parse_url($this->pageUrl());

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . __PS_BASE_URI__ . 'index.php?' . http_build_query([
                'fc' => 'module',
                'module' => 'ledgerdirect',
                'controller' => 'payment',
                'id_order' => (int) $this->order->id,
                'key' => $this->order->secure_key,
            ]);
    }

    private static function dom(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        @$document->loadHTML($html);

        return new \DOMXPath($document);
    }

    private static function single(\DOMXPath $page, string $query): \DOMElement
    {
        $nodes = $page->query($query);
        self::assertNotFalse($nodes);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $node);

        return $node;
    }

    /**
     * What a browser sends for the form when its button is pressed: the named
     * inputs and the button's own name and value.
     *
     * @return array<string, string>
     */
    private static function submitted(\DOMXPath $page, \DOMElement $form): array
    {
        $fields = [];
        $nodes = $page->query('.//input[@name] | .//button[@type="submit"][@name]', $form);
        self::assertNotFalse($nodes);

        foreach ($nodes as $node) {
            self::assertInstanceOf(\DOMElement::class, $node);
            $fields[$node->getAttribute('name')] = $node->getAttribute('value');
        }

        return $fields;
    }

    public function testAPollThatFindsAnotherRunBookingStillMovesThePageOn(): void
    {
        $this->intents->save((int) $this->order->id, $this->intents->find((int) $this->order->id)->withFulfillment('HASH', self::AMOUNT_XRP, 'CTID'));
        $lock = PaymentSyncService::paymentLockName((int) $this->order->id);
        $otherConnection = new \PDO('mysql:host=' . _DB_SERVER_ . ';dbname=' . _DB_NAME_, _DB_USER_, _DB_PASSWD_);
        $otherConnection->query("SELECT GET_LOCK('{$lock}', 0)");

        try {
            [$status, $body] = $this->fetch(\Context::getContext()->link->getModuleLink(
                'ledgerdirect',
                'poll',
                ['id_order' => (int) $this->order->id, 'key' => $this->order->secure_key],
                true
            ));
        } finally {
            $otherConnection->query("SELECT RELEASE_LOCK('{$lock}')");
        }

        $payload = json_decode($body, true);
        self::assertSame(200, $status);
        self::assertSame('settled', $payload['state']);
        self::assertArrayHasKey('redirect', $payload);
        self::assertTrue(PaymentSyncService::isAwaitingPaymentById((int) $this->order->id), 'the booking is left to the other run');
    }

    /**
     * @return array{int, string, string} HTTP status, body and the Location header
     */
    private function fetchPage(): array
    {
        return $this->fetch($this->pageUrl());
    }

    public function testARefreshBlockedByAnotherRunKeepsThePaymentOnThePage(): void
    {
        $orderId = (int) $this->order->id;
        $this->expireQuoteWithPartialPayment(self::PARTIAL_XRP);
        $before = $this->intents->find($orderId);
        $this->seedExchangeRate();

        $lock = PaymentSyncService::paymentLockName($orderId);
        $otherConnection = new \PDO('mysql:host=' . _DB_SERVER_ . ';dbname=' . _DB_NAME_, _DB_USER_, _DB_PASSWD_);
        $otherConnection->query("SELECT GET_LOCK('{$lock}', 0)");
        $started = microtime(true);

        try {
            [$status, $html] = $this->fetchRefresh();
        } finally {
            $otherConnection->query("SELECT RELEASE_LOCK('{$lock}')");
        }

        self::assertGreaterThanOrEqual(4.9, microtime(true) - $started, 'the refresh waits before giving up');
        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="partial"', $html);
        self::assertSame($before->expiry, $this->intents->find($orderId)?->expiry, 'the quote is unchanged');
        self::assertSame($before->amountPaid, $this->intents->find($orderId)?->amountPaid, 'the payment stays on record');
    }

    public function testARefreshBlockedByAnotherRunLeavesAnUnpaidQuoteExpired(): void
    {
        $orderId = (int) $this->order->id;
        $expired = PaymentIntent::fromArray(['expiry' => time() - 60] + $this->intents->find($orderId)->toArray());
        $this->intents->save($orderId, $expired);
        $this->seedExchangeRate();

        $lock = PaymentSyncService::paymentLockName($orderId);
        $otherConnection = new \PDO('mysql:host=' . _DB_SERVER_ . ';dbname=' . _DB_NAME_, _DB_USER_, _DB_PASSWD_);
        $otherConnection->query("SELECT GET_LOCK('{$lock}', 0)");

        try {
            [, $html] = $this->fetchRefresh();
        } finally {
            $otherConnection->query("SELECT RELEASE_LOCK('{$lock}')");
        }

        self::assertStringContainsString('data-ld-state="expired"', $html);
        self::assertSame($expired->expiry, $this->intents->find($orderId)?->expiry, 'the run holding the order must not be overwritten');
    }

    public function testARefreshCarriesThePaymentOverToTheNewQuote(): void
    {
        $orderId = (int) $this->order->id;
        $this->expireQuoteWithPartialPayment(self::PARTIAL_XRP);
        $this->seedExchangeRate();
        $hash = $this->plantPayment((string) (self::PARTIAL_XRP * 1000000));

        try {
            [$status, $html] = $this->fetchRefresh();
        } finally {
            \Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_TX . '` WHERE `hash` = "' . pSQL($hash) . '"');
        }

        $after = $this->intents->find($orderId);
        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="partial"', $html);
        self::assertGreaterThan(time(), $after->expiry, 'the quote is new');
        self::assertSame($hash, $after->hash);
    }

    public function testARefreshedQuoteIsShownWhenTheMatchAfterItFails(): void
    {
        $orderId = (int) $this->order->id;
        $expired = PaymentIntent::fromArray(['expiry' => time() - 60] + $this->intents->find($orderId)->toArray());
        $this->intents->save($orderId, $expired);
        $this->seedExchangeRate();
        $table = _DB_PREFIX_ . Installer::TABLE_TX;
        \Db::getInstance()->execute("RENAME TABLE `{$table}` TO `{$table}_away`");

        try {
            [$status, $html] = $this->fetchRefresh();
        } finally {
            \Db::getInstance()->execute("RENAME TABLE `{$table}_away` TO `{$table}`");
        }

        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="waiting"', $html);
        self::assertGreaterThan(time(), $this->intents->find($orderId)?->expiry, 'the quote is new');
    }

    public function testARecordedPaymentStaysWhenTheMatchAfterARefreshFails(): void
    {
        $orderId = (int) $this->order->id;
        $this->expireQuoteWithPartialPayment(self::PARTIAL_XRP);
        $expired = $this->intents->find($orderId);
        $this->seedExchangeRate();
        $table = _DB_PREFIX_ . Installer::TABLE_TX;
        \Db::getInstance()->execute("RENAME TABLE `{$table}` TO `{$table}_away`");

        try {
            [$status, $html] = $this->fetchRefresh();
        } finally {
            \Db::getInstance()->execute("RENAME TABLE `{$table}_away` TO `{$table}`");
        }

        $after = $this->intents->find($orderId);
        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="partial"', $html);
        self::assertSame($expired->expiry, $after?->expiry, 'the record with the payment stays');
        self::assertSame('PARTIALHASH', $after?->hash);
    }

    public function testARefreshWithoutAPriceKeepsTheExpiredQuote(): void
    {
        $orderId = (int) $this->order->id;
        $expired = PaymentIntent::fromArray(['expiry' => time() - 60] + $this->intents->find($orderId)->toArray());
        $this->intents->save($orderId, $expired);
        $this->withoutPrice();

        [$status, $html] = $this->fetchRefresh();

        $after = $this->intents->find($orderId);
        self::assertSame(200, $status);
        self::assertStringContainsString('data-ld-state="expired"', $html);
        self::assertStringContainsString('name="ld_refresh"', $html, 'the refresh stays on offer');
        self::assertStringContainsString('the price is temporarily unavailable. Please try again in a moment.', $html);
        self::assertStringNotContainsString('Please contact us', $html);
        self::assertSame($expired->expiry, $after?->expiry, 'the expired quote stays, no stale rate replaces it');
        self::assertSame($expired->amountRequested, $after?->amountRequested);
        self::assertSame($expired->destinationTag, $after?->destinationTag);
        self::assertStringContainsString('data-ld-amount-requested="15.06378"', $html, 'the page shows the expired amount');
    }

    public function testAFirstQuoteWithoutAPriceStoresNothingAndOffersToTryAgain(): void
    {
        $this->deleteIntent();
        $this->withoutPrice();
        $tagsBefore = $this->tagCounter();

        [$status, $html] = $this->fetchPage();

        self::assertSame(200, $status);
        self::assertStringContainsString('The payment details are temporarily unavailable.', $html);
        self::assertMatchesRegularExpression('~<a [^>]*href="[^"]*module/ledgerdirect/payment[^"]*"[^>]*>Try again</a>~', $html, 'a reload asks again');
        self::assertStringNotContainsString('Please contact us', $html);
        self::assertStringNotContainsString('data-ld-state', $html);
        self::assertStringNotContainsString('data-ld-page', $html, 'the script must not start on a page without a payment');
        self::assertNull($this->intents->find((int) $this->order->id), 'nothing is stored');
        self::assertSame($tagsBefore, $this->tagCounter(), 'no destination tag is drawn');
    }

    public function testAnOrderThatCannotBeQuotedAsksToContactUs(): void
    {
        $this->deleteIntent();
        // A payment label that names no asset: there is nothing to quote, which is no price problem.
        \Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'orders` SET `payment` = "LedgerDirect" WHERE `id_order` = ' . (int) $this->order->id);

        [$status, $html] = $this->fetchPage();

        self::assertSame(200, $status);
        self::assertStringContainsString('Please contact us so we can send you the payment details.', $html);
        self::assertStringNotContainsString('Try again', $html);
        self::assertStringNotContainsString('data-ld-page', $html, 'the script must not start on a page without a payment');
    }

    /**
     * Moves the order to a currency no oracle prices; see unpricedCurrency().
     */
    private function withoutPrice(): void
    {
        \Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'orders` SET `id_currency` = ' . (int) self::unpricedCurrency()->id
            . ' WHERE `id_order` = ' . (int) $this->order->id
        );
    }

    private function deleteIntent(): void
    {
        \Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . Installer::TABLE_ORDER_PAYMENT_INTENT . '` WHERE `id_order` = ' . (int) $this->order->id
        );
    }

    private function tagCounter(): string
    {
        return (string) \Db::getInstance()->getValue(
            'SELECT GROUP_CONCAT(CONCAT(`destination_account`, ":", `sequence`) ORDER BY `destination_account`) FROM `' . _DB_PREFIX_ . Installer::TABLE_DESTINATION_TAG . '`',
            false
        );
    }

    private function expireQuoteWithPartialPayment(float $paid): void
    {
        $orderId = (int) $this->order->id;
        $expired = PaymentIntent::fromArray(['expiry' => time() - 60] + $this->intents->find($orderId)->toArray());
        $this->intents->save($orderId, $expired->withFulfillment('PARTIALHASH', $paid, 'C133E44700020001'));
    }

    /**
     * The refresh prices the order through the core; a fresh cached rate keeps the test offline.
     */
    private function seedExchangeRate(): void
    {
        $key = 'ledger-direct.rate.v1.testnet.XRP.' . strtoupper((new \Currency((int) $this->order->id_currency))->iso_code);
        ServiceFactory::getInstance()->getRateCache()->set($key, ['rate' => 2.0, 'fetched_at' => time()], 300);
        $this->seededRateKey = $key;
    }

    private function plantPayment(string $drops): string
    {
        $hash = strtoupper(bin2hex(random_bytes(32)));
        ServiceFactory::getInstance()->getTransactionRepository()->saveTransactions([
            new XrplTransaction(
                network: 'testnet',
                ledgerIndex: '20180000',
                hash: $hash,
                ctid: 'C133E44700020001',
                account: 'rSenderTest',
                destination: self::DESTINATION,
                destinationTag: $this->destinationTag(),
                date: 800000000,
                meta: ['delivered_amount' => $drops],
                tx: ['TransactionType' => 'Payment'],
            ),
        ]);

        return $hash;
    }

    /**
     * @return array{int, string, string} HTTP status, body and the Location header
     */
    private function fetchRefresh(): array
    {
        // As the expired block's form sends it: a POST to the page.
        return $this->fetch($this->pageUrl(), ['ld_refresh' => '1']);
    }

    /**
     * Every render of the payment page syncs through the throttle; the mark
     * set here keeps the request off the ledger node.
     *
     * @param array<string, string>|null $post a form to POST; a GET without
     *
     * @return array{int, string, string} HTTP status, body and the Location header
     */
    private function fetch(string $url, ?array $post = null): array
    {
        $this->markEveryAccountSynced();

        // The shop is reached on its own port inside the container, with the
        // Host header of the configured domain so PrestaShop does not
        // redirect to its canonical URL.
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? 'localhost') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $local = 'http://127.0.0.1' . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $options = [
            'method' => 'GET',
            'header' => "Host: {$host}\r\nAccept: text/html\r\n",
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 30,
        ];
        if ($post !== null) {
            $options['method'] = 'POST';
            $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
            $options['content'] = http_build_query($post);
        }

        $body = (string) file_get_contents($local, false, stream_context_create(['http' => $options]));
        $status = 0;
        $location = '';
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $header, $m) === 1) {
                $status = (int) $m[1];
            } elseif (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }

        return [$status, $body, $location];
    }

    private function destinationTag(): int
    {
        return (int) $this->intents->find((int) $this->order->id)?->destinationTag;
    }

    private function createAwaitingOrder(): void
    {
        $context = \Context::getContext();

        $this->cart = new \Cart();
        $this->cart->id_customer = self::customerId();
        $this->cart->id_address_delivery = self::addressId();
        $this->cart->id_address_invoice = self::addressId();
        $this->cart->id_lang = (int) $context->language->id;
        $this->cart->id_currency = (int) $context->currency->id;
        $this->cart->id_carrier = 2;
        $this->cart->add();

        $context->cart = $this->cart;
        $this->cart->updateQty(1, (int) \Db::getInstance()->getValue('SELECT id_product FROM ' . _DB_PREFIX_ . 'product WHERE active = 1 ORDER BY id_product ASC'));
        $this->cart = new \Cart((int) $this->cart->id);
        $context->cart = $this->cart;

        $customer = new \Customer(self::customerId());
        $module = \Module::getInstanceByName('ledgerdirect');
        $total = (float) $this->cart->getOrderTotal(true, \Cart::BOTH);

        $module->validateOrder(
            (int) $this->cart->id,
            Installer::getOrderStateId(),
            $total,
            $module->displayName . ' (XRP)',
            null,
            [],
            (int) $context->currency->id,
            false,
            $customer->secure_key
        );

        $this->order = new \Order((int) $module->currentOrder);

        $this->intents->save((int) $this->order->id, PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 1.27,
            amountRequested: self::AMOUNT_XRP,
            destinationAccount: self::DESTINATION,
            destinationTag: random_int(1000000, 4294967295),
            expiry: time() + 300,
        ));
    }
}
