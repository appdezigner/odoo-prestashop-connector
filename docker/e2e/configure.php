<?php

/**
 * Configures the module from the JSON printed by docker/odoo/setup.py (standard input).
 */

declare(strict_types=1);

require '/var/www/html/config/config.inc.php';
Module::getInstanceByName('odooconnector');

$odoo = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$configuration = new OdooConnector\ModuleConfiguration();
$configuration->saveConnection('https://odoo.test', $odoo['database'], $odoo['login'], $odoo['api_key']);

// Tax rules come with a localisation pack, skipped when the shop was installed offline.
if ([] === TaxRulesGroup::getTaxRulesGroups(true)) {
    (new LocalizationPack())->loadLocalisationPack((string) file_get_contents(_PS_ROOT_DIR_ . '/localization/fr.xml'), ['taxes'], true, 'fr');
}

$taxRules = [];
foreach (TaxRulesGroup::getTaxRulesGroups(true) as $group) {
    foreach (['(20%)' => 'tax_20', '(10%)' => 'tax_10', '(5.5%)' => 'tax_5'] as $needle => $key) {
        if (str_contains((string) $group['name'], $needle)) {
            $taxRules[(int) $group['id_tax_rules_group']] = $odoo[$key];
        }
    }
}
$carriers = [];
foreach (Carrier::getCarriers((int) Configuration::get('PS_LANG_DEFAULT'), false, false, false, null, Carrier::ALL_CARRIERS) as $carrier) {
    $carriers[(int) $carrier['id_reference']] = $odoo['delivery_product'];
    // Taxed deliveries, as in a real shop.
    (new Carrier((int) $carrier['id_carrier']))->setTaxRulesGroup((int) array_search($odoo['tax_20'], $taxRules, true), true);
}
$configuration->saveMappings(
    $taxRules,
    [],
    0,
    $carriers,
    $odoo['discount_product'],
    $odoo['wrapping_product'],
    [(int) Configuration::get('PS_OS_PAYMENT'), (int) Configuration::get('PS_OS_WS_PAYMENT')],
    (int) Configuration::get('PS_OS_SHIPPING'),
);
printf("Module configured: %d tax rules, %d carriers\n", count($taxRules), count($carriers));
