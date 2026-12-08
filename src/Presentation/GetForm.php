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

namespace LedgerDirect\Presentation;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * A link as a GET form that requests the same page.
 *
 * A browser replaces the query of a GET form's action with the form's fields,
 * so a page link cannot be used as the action as it is: the order id and its
 * key would be lost, and without friendly URLs also fc, module and controller,
 * which route the request to the module. The link is split instead: the
 * action is the link without its query, and every parameter of the query
 * becomes a hidden field, in order and with its name as it stands.
 */
final class GetForm
{
    /**
     * @return array{action: string, fields: list<array{name: string, value: string}>}
     */
    public static function fromUrl(string $url): array
    {
        $end = strcspn($url, '?#');
        $action = substr($url, 0, $end);

        $query = '';
        if (($url[$end] ?? '') === '?') {
            $query = substr($url, $end + 1, strcspn($url, '#', $end + 1));
        }

        $fields = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if ($name === '') {
                continue;
            }

            $fields[] = ['name' => $name, 'value' => urldecode($value)];
        }

        return ['action' => $action, 'fields' => $fields];
    }
}
