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

namespace LedgerDirect\Tests\Unit;

use LedgerDirect\Presentation\GetForm;
use PHPUnit\Framework\TestCase;

/**
 * The payment page's link as the "Check payment now" form: a browser drops
 * the query of a GET form's action, so every parameter of the link has to be
 * a hidden field, with and without friendly URLs.
 */
final class GetFormTest extends TestCase
{
    public function testWithFriendlyUrlsTheOrderAndItsKeyAreFields(): void
    {
        $form = GetForm::fromUrl('https://shop.example/en/module/ledgerdirect/payment?id_order=42&key=0123456789abcdef0123456789abcdef');

        self::assertSame('https://shop.example/en/module/ledgerdirect/payment', $form['action']);
        self::assertSame([
            ['name' => 'id_order', 'value' => '42'],
            ['name' => 'key', 'value' => '0123456789abcdef0123456789abcdef'],
        ], $form['fields']);
    }

    /**
     * Without friendly URLs the action is index.php, and fc, module and
     * controller are what routes the request to the page at all.
     */
    public function testWithoutFriendlyUrlsTheRoutingParametersAreFieldsToo(): void
    {
        $form = GetForm::fromUrl('http://shop.example/index.php?fc=module&module=ledgerdirect&controller=payment&id_lang=2&id_order=42&key=abc');

        self::assertSame('http://shop.example/index.php', $form['action']);
        self::assertSame([
            ['name' => 'fc', 'value' => 'module'],
            ['name' => 'module', 'value' => 'ledgerdirect'],
            ['name' => 'controller', 'value' => 'payment'],
            ['name' => 'id_lang', 'value' => '2'],
            ['name' => 'id_order', 'value' => '42'],
            ['name' => 'key', 'value' => 'abc'],
        ], $form['fields']);
    }

    /**
     * What a browser sends for the fields is what PHP read from the link:
     * values are decoded once, a fragment is not part of the request.
     */
    public function testTheFieldsCarryTheDecodedValuesAndTheFragmentIsDropped(): void
    {
        $url = 'https://shop.example/module/ledgerdirect/payment?a=x%2By&b=two+words&c=&d#top';
        $form = GetForm::fromUrl($url);

        self::assertSame('https://shop.example/module/ledgerdirect/payment', $form['action']);
        self::assertSame([
            ['name' => 'a', 'value' => 'x+y'],
            ['name' => 'b', 'value' => 'two words'],
            ['name' => 'c', 'value' => ''],
            ['name' => 'd', 'value' => ''],
        ], $form['fields']);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $fromLink);
        parse_str(http_build_query(array_column($form['fields'], 'value', 'name')), $fromForm);
        self::assertSame($fromLink, $fromForm);
    }

    public function testALinkWithoutAQueryHasNoFields(): void
    {
        self::assertSame(['action' => 'https://shop.example/pay', 'fields' => []], GetForm::fromUrl('https://shop.example/pay'));
        self::assertSame(['action' => 'https://shop.example/pay', 'fields' => []], GetForm::fromUrl('https://shop.example/pay?'));
        self::assertSame(['action' => 'https://shop.example/pay', 'fields' => []], GetForm::fromUrl('https://shop.example/pay#x?y=1'));
    }
}
