<?php

/**
 * php-scoper: prefixes the module's vendor/ so that its PSR interfaces never clash with PrestaShop's.
 */

use Isolated\Symfony\Component\Finder\Finder;

return [
    'prefix' => 'OdooConnectorVendor',
    'finders' => [
        Finder::create()->files()->ignoreVCS(true)->in('.'),
    ],
    'exclude-namespaces' => [
        // The module itself and what PrestaShop provides.
        'OdooConnector',
        'PrestaShop',
        'PrestaShopBundle',
        'Symfony',
        '~^$~',
    ],
    // PrestaShop loads these by name, outside any namespace. They use no prefixed class.
    'exclude-files' => [
        __DIR__ . '/build/work/odooconnector.php',
        __DIR__ . '/build/work/controllers/front/cron.php',
    ],
    'expose-global-constants' => false,
    'expose-global-classes' => false,
    'expose-global-functions' => false,
];
