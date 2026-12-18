<?php

/**
 * End-to-end scenarios, run inside the PrestaShop container. Reads the Odoo setup JSON on standard input.
 */

declare(strict_types=1);

require '/var/www/html/config/config.inc.php';
require __DIR__ . '/OdooAdmin.php';
require __DIR__ . '/BackOffice.php';
Module::getInstanceByName('odooconnector');

$setup = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$odoo = new OdooAdmin($setup['database']);
$configuration = new OdooConnector\ModuleConfiguration();
$tag = 'E' . dechex(time());
$languageId = (int) Configuration::get('PS_LANG_DEFAULT');
$failures = 0;

function check(string $label, bool $ok, mixed $detail = null): void
{
    global $failures;
    $failures += $ok ? 0 : 1;
    echo $ok ? "  ok    $label\n" : "  FAIL  $label" . (null === $detail ? '' : ' -- got ' . json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** @return array{int, string} exit code, output */
function console(string $command): array
{
    exec('php -d memory_limit=1G /var/www/html/bin/console ' . $command . ' --env=prod --no-debug 2>&1', $lines, $code);

    return [$code, implode("\n", $lines)];
}

/** @return array<string, mixed> */
function row(string $sql): array
{
    return Db::getInstance()->executeS(str_replace('ps_', _DB_PREFIX_, $sql), true, false)[0] ?? [];
}

function productId(string $reference): int
{
    return (int) (row("SELECT id_product FROM ps_product WHERE reference = '" . pSQL($reference) . "'")['id_product'] ?? 0);
}

function stock(int $productId): int
{
    return (int) (row("SELECT quantity FROM ps_stock_available WHERE id_product = $productId AND id_product_attribute = 0")['quantity'] ?? -1);
}

function job(int $orderId): array
{
    return row("SELECT * FROM ps_odooconn_job WHERE idempotency_key = 'order:$orderId'");
}

function customer(string $email, bool $guest = false): Customer
{
    $customer = new Customer();
    $customer->firstname = 'Ana';
    $customer->lastname = 'Petit';
    $customer->email = $email;
    $customer->passwd = Tools::hash('secret-password');
    $customer->is_guest = $guest;
    $customer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
    $customer->add();

    return $customer;
}

function address(Customer $customer, string $company = '', string $country = 'FR', string $state = ''): Address
{
    $address = new Address();
    $address->id_customer = (int) $customer->id;
    $address->alias = 'Home';
    $address->firstname = 'Ana';
    $address->lastname = 'Petit';
    $address->company = $company;
    $address->address1 = '12 rue des Lilas';
    $address->postcode = '75011';
    $address->city = 'Paris';
    $address->id_country = (int) Country::getByIso($country);
    $address->id_state = '' === $state ? 0 : (int) State::getIdByIso($state, (int) $address->id_country);
    $address->phone = '0102030405';
    $address->add();

    return $address;
}

/**
 * @param array<int, int> $products product id => quantity
 */
function placeOrder(Customer $customer, Address $address, array $products, int $stateId, ?CartRule $voucher = null, bool $gift = false, ?Currency $currency = null): Order
{
    $context = Context::getContext();
    $context->customer = $customer;
    $context->currency = $currency ?? new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
    $context->country = new Country((int) $address->id_country);
    $cart = new Cart();
    $cart->id_customer = (int) $customer->id;
    $cart->id_address_delivery = (int) $address->id;
    $cart->id_address_invoice = (int) $address->id;
    $cart->id_lang = (int) Configuration::get('PS_LANG_DEFAULT');
    $cart->id_currency = (int) $context->currency->id;
    $cart->id_shop = (int) $context->shop->id;
    $cart->id_shop_group = (int) $context->shop->id_shop_group;
    $cart->secure_key = $customer->secure_key;
    $cart->gift = $gift;
    $cart->add();
    $context->cart = $cart;
    foreach ($products as $productId => $quantity) {
        $cart->updateQty($quantity, $productId);
    }
    // The paid carrier, to exercise shipping lines.
    $carrier = (int) row('SELECT id_carrier FROM ps_carrier WHERE deleted = 0 AND active = 1 AND is_free = 0 ORDER BY id_carrier')['id_carrier'];
    $cart->setDeliveryOption([(int) $address->id => $carrier . ',']);
    $cart->update();
    if (null !== $voucher) {
        $cart->addCartRule((int) $voucher->id);
    }
    $cart = new Cart((int) $cart->id);
    $context->cart = $cart;

    $payment = Module::getInstanceByName('ps_wirepayment') ?: Module::getInstanceByName('ps_checkpayment');
    $payment->validateOrder((int) $cart->id, $stateId, (float) $cart->getOrderTotal(), 'Test', null, [], null, false, $customer->secure_key);

    return new Order((int) $payment->currentOrder);
}

/** Read in SQL: PrestaShop would return the copy of the order kept in memory by this process. */
function orderState(Order $order): int
{
    return (int) row('SELECT current_state FROM ps_orders WHERE id_order = ' . (int) $order->id)['current_state'];
}

/** @return list<array<string, mixed>> */
function saleOrders(string $reference): array
{
    global $odoo;

    return $odoo->read('sale.order', [['client_order_ref', '=', $reference]], ['id', 'name', 'state', 'amount_total', 'amount_untaxed', 'partner_id', 'partner_shipping_id', 'order_line']);
}

function voucher(string $code, float $percent, float $amountIncl, bool $freeShipping = false): CartRule
{
    $voucher = new CartRule();
    $voucher->name = [(int) Configuration::get('PS_LANG_DEFAULT') => "Promo $code"];
    $voucher->code = $code;
    $voucher->quantity = 1000;
    $voucher->quantity_per_user = 1000;
    $voucher->date_from = date('Y-m-d H:i:s', time() - 3600);
    $voucher->date_to = date('Y-m-d H:i:s', time() + 86400);
    $voucher->reduction_percent = $percent;
    $voucher->reduction_amount = $amountIncl;
    $voucher->reduction_tax = true;
    $voucher->reduction_currency = (int) Configuration::get('PS_CURRENCY_DEFAULT');
    $voucher->free_shipping = $freeShipping;
    $voucher->active = true;
    $voucher->add();

    return $voucher;
}

$paid = (int) Configuration::get('PS_OS_PAYMENT');
$kernel = class_exists('AdminKernel') ? 'AdminKernel' : 'AppKernel';
if (class_exists($kernel)) {
    global $kernel_;
    $kernel_ = new $kernel('prod', false);
    $kernel_->boot();
    $GLOBALS['kernel'] = $kernel_;
}
echo 'PrestaShop ', _PS_VERSION_, ', PHP ', PHP_VERSION, "\n";

// ---------------------------------------------------------------------------------------------
section('1. Connection');
[$code, $output] = console('odooconnector:test');
check('odooconnector:test succeeds', 0 === $code, $output);
echo '        ', strtok($output, "\n"), "\n";
$stored = (string) Configuration::getGlobalValue('ODOOCONN_API_KEY');
check('the API key is encrypted in database', '' !== $stored && !str_contains($stored, $setup['api_key']));

// ---------------------------------------------------------------------------------------------
section('2. Catalogue and stock');
$categoryId = $odoo->call('product.category', 'create', [['name' => "Lampes $tag"]]);
$categoryId = is_array($categoryId) ? $categoryId[0] : $categoryId;
$base = ['categ_id' => $categoryId, 'taxes_id' => [[6, 0, [$setup['tax_20']]]]];
[$lampId, $bulbId] = $odoo->createStorable([
    ['name' => "Lampe $tag", 'default_code' => "$tag-LAMP", 'list_price' => 41.658333, 'description_sale' => "Ligne 1\nLigne <2>", 'barcode' => '376' . random_int(1000000000, 9999999999), 'weight' => 1.25] + $base,
    ['name' => "Ampoule $tag", 'default_code' => "$tag-BULB", 'list_price' => 5] + $base,
]);
$odoo->setStock($lampId, 20);
$odoo->setStock($bulbId, 50);

// Already in the shop, under the same reference.
$existing = new Product();
$existing->name = [$languageId => 'Ancien nom'];
$existing->link_rewrite = [$languageId => 'ancien-nom'];
$existing->reference = "$tag-BULB";
$existing->price = 1;
$existing->id_category_default = (int) Configuration::get('PS_HOME_CATEGORY');
$existing->add();

[$code, $output] = console('odooconnector:sync products --full');
check('odooconnector:sync products --full succeeds', 0 === $code, $output);
$lamp = new Product(productId("$tag-LAMP"), false, $languageId);
check('product created with its name and price', "Lampe $tag" === $lamp->name && abs((float) $lamp->price - 41.658333) < 0.00001, [$lamp->name, $lamp->price]);
check('tax rule, weight and activation', $lamp->id_tax_rules_group > 0 && 1.25 === (float) $lamp->weight && (bool) $lamp->active, [$lamp->id_tax_rules_group, $lamp->weight, $lamp->active]);
check('description is escaped', str_contains((string) $lamp->description, '&lt;2&gt;') && str_contains((string) $lamp->description, '<br'), $lamp->description);
$category = new Category((int) $lamp->id_category_default, $languageId);
check('category created and linked', "Lampes $tag" === $category->name, $category->name);
check('stock available at once', 20 === stock((int) $lamp->id), stock((int) $lamp->id));
$count = (int) row("SELECT COUNT(*) AS n FROM ps_product WHERE reference = '$tag-BULB'")['n'];
$bulb = new Product((int) $existing->id, false, $languageId);
check('existing product matched by reference, not duplicated', 1 === $count && "Ampoule $tag" === $bulb->name, [$count, $bulb->name]);
check('its URL is unchanged', 'ancien-nom' === $bulb->link_rewrite, $bulb->link_rewrite);

$before = row('SELECT date_upd FROM ps_product WHERE id_product = ' . (int) $lamp->id)['date_upd'];
sleep(1);
[, $output] = console('odooconnector:sync products --full');
check('unchanged product is not rewritten', $before === row('SELECT date_upd FROM ps_product WHERE id_product = ' . (int) $lamp->id)['date_upd'], $output);
$odoo->call('product.template', 'write', [[$lampId], ['list_price' => 50]]);
[$oldId] = $odoo->createStorable([['name' => "Ancien $tag", 'default_code' => "$tag-OLD", 'list_price' => 9] + $base]);
console('odooconnector:sync products');
$isActive = static fn (): int => (int) row("SELECT active FROM ps_product WHERE reference = '$tag-OLD'")['active'];
$published = $isActive();
$odoo->call('product.template', 'action_archive', [[$oldId]]);
console('odooconnector:sync products');
check('a product archived in Odoo is hidden', 1 === $published && 0 === $isActive(), [$published, $isActive()]);
check('incremental price update', 50.0 === (float) row('SELECT price FROM ps_product_shop WHERE id_product = ' . (int) $lamp->id)['price']);

// ---------------------------------------------------------------------------------------------
section('3. Orders');
$ana = customer("ana_$tag@example.com");
$home = address($ana);
$order = placeOrder($ana, $home, [(int) $lamp->id => 2, (int) $bulb->id => 3], $paid);
check('the hook queues one job and does not call Odoo', 'pending' === (job((int) $order->id)['status'] ?? null) && [] === saleOrders($order->reference), job((int) $order->id));
console('odooconnector:sync stock');
check('stock sync does not give back units Odoo does not know are sold', 18 === stock((int) $lamp->id), stock((int) $lamp->id));
[$code, $output] = console('odooconnector:sync orders');
check('odooconnector:sync orders succeeds', 0 === $code && 'done' === job((int) $order->id)['status'], [$output, job((int) $order->id)]);
$sales = saleOrders($order->reference);
check('one confirmed sale order', 1 === count($sales) && 'sale' === $sales[0]['state'], $sales);
$sale = $sales[0];
check('same total as PrestaShop', abs($sale['amount_total'] - (float) $order->total_paid_tax_incl) < 0.005, [$sale['amount_total'], $order->total_paid_tax_incl]);
check('two products and the delivery', 3 === count($sale['order_line']), $sale['order_line']);
$partner = $odoo->read('res.partner', [['id', '=', $sale['partner_id'][0]]], ['ref', 'email'])[0];
check('customer created with its reference', "PS-{$ana->id}" === $partner['ref'], $partner);

for ($i = 0; $i < 3; ++$i) {
    Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . "odooconn_job SET status = 'pending', next_run_at = '2020-01-01' WHERE idempotency_key = 'order:" . (int) $order->id . "'");
    Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . "odooconn_mapping WHERE entity = 'order' AND ps_id = " . (int) $order->id);
    console('odooconnector:sync orders');
}
check('job replayed three times: still one sale order', 1 === count(saleOrders($order->reference)));
console('odooconnector:sync stock');
check('stock agrees once the order is in Odoo', 18 === stock((int) $lamp->id) && 47 === stock((int) $bulb->id), [stock((int) $lamp->id), stock((int) $bulb->id)]);

$voucher = voucher("P$tag", 10, 0, true);
$discounted = placeOrder($ana, $home, [(int) $lamp->id => 1, (int) $bulb->id => 1], (int) Configuration::get('PS_OS_BANKWIRE'), $voucher);
check('an unpaid order is not queued', [] === job((int) $discounted->id));
$history = new OrderHistory();
$history->id_order = (int) $discounted->id;
$history->changeIdOrderState($paid, $discounted);
$history->addWithemail();
check('it is queued when the payment is accepted', 'pending' === (job((int) $discounted->id)['status'] ?? null), job((int) $discounted->id));
console('odooconnector:sync orders');
$sales = saleOrders($discounted->reference);
check('voucher with free delivery: same total', 1 === count($sales) && abs($sales[0]['amount_total'] - (float) $discounted->total_paid_tax_incl) < 0.011, [$sales, $discounted->total_paid_tax_incl, job((int) $discounted->id)['last_error'] ?? null]);

Configuration::updateGlobalValue('ODOOCONN_CONFIRM_ORDERS', '0');
Configuration::updateValue('PS_GIFT_WRAPPING', 1);
Configuration::updateValue('PS_GIFT_WRAPPING_PRICE', 2.5);
Configuration::updateValue('PS_GIFT_WRAPPING_TAX_RULES_GROUP', (int) $lamp->id_tax_rules_group);
$gift = placeOrder($ana, $home, [(int) $bulb->id => 1], $paid, null, true);
console('odooconnector:sync orders');
Configuration::updateGlobalValue('ODOOCONN_CONFIRM_ORDERS', '1');
$sales = saleOrders($gift->reference);
check('quotation mode', 'draft' === ($sales[0]['state'] ?? null), [$sales, job((int) $gift->id)['last_error'] ?? null]);
check('gift wrapping: same total', (float) $gift->total_wrapping_tax_excl > 0 && abs(($sales[0]['amount_total'] ?? 0) - (float) $gift->total_paid_tax_incl) < 0.011, [$sales, $gift->total_paid_tax_incl, $gift->total_wrapping_tax_excl]);

// ---------------------------------------------------------------------------------------------
section('3b. Amounts');
// PrestaShop cannot always build its PDF invoice outside of a web page, where this script places the orders.
Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . "order_state SET pdf_invoice = 0 WHERE id_order_state = $paid");
mt_srand(7);
$catalogue = [];
// Prices that are round with tax are not without it: 39.99 at 20% is 33.325.
foreach (['tax_20' => 20, 'tax_10' => 10, 'tax_5' => 5.5] as $taxKey => $rate) {
    foreach ([39.99, 9.90, 0.99, 1249.95, 4.45] as $i => $incl) {
        $catalogue[] = ['name' => "Prix $tag $taxKey $i", 'default_code' => "$tag-$taxKey-$i", 'list_price' => round($incl / (1 + $rate / 100), 6), 'categ_id' => $categoryId, 'taxes_id' => [[6, 0, [$setup[$taxKey]]]]];
    }
}
foreach ($odoo->createStorable($catalogue) as $templateId) {
    $odoo->setStock($templateId, 100000);
}
console('odooconnector:sync products');
$priced = array_map(static fn (array $product): int => productId($product['default_code']), $catalogue);
// A shop promotion on one of them: 15% off.
$promotion = new SpecificPrice();
$promotion->id_product = $priced[0];
$promotion->id_shop = $promotion->id_currency = $promotion->id_country = $promotion->id_group = $promotion->id_customer = 0;
$promotion->price = -1;
$promotion->from_quantity = 1;
$promotion->reduction = 0.15;
$promotion->reduction_tax = 1;
$promotion->reduction_type = 'percentage';
$promotion->from = $promotion->to = '0000-00-00 00:00:00';
$promotion->add();
$vouchers = [null, null, voucher("A$tag", 7, 0), voucher("B$tag", 0, 5), voucher("C$tag", 12.5, 0, true)];

/** Places varied orders, sends them, and compares every total. */
$compare = static function (string $label, int $count) use ($priced, $vouchers, $ana, $home, $paid, $odoo): void {
    $orders = [];
    for ($i = 0; $i < $count; ++$i) {
        $basket = [];
        foreach ((array) array_rand($priced, mt_rand(1, 5)) as $key) {
            $basket[$priced[$key]] = mt_rand(1, 12);
        }
        $orders[] = placeOrder($ana, $home, $basket, $paid, $vouchers[$i % count($vouchers)], 3 === $i % 7);
    }
    $output = console('odooconnector:sync orders')[1];
    $wrong = [];
    $aligned = 0;
    $taxGap = 0.0;
    foreach ($orders as $order) {
        $sale = saleOrders($order->reference)[0] ?? null;
        if (null === $sale || 'sale' !== $sale['state'] || abs($sale['amount_total'] - (float) $order->total_paid_tax_incl) >= 0.005) {
            $wrong[] = [(int) $order->id, (float) $order->total_paid_tax_incl, $sale['amount_total'] ?? null, $sale['state'] ?? null, job((int) $order->id)['last_error'] ?? null];
            continue;
        }
        $lines = $odoo->read('sale.order.line', [['order_id', '=', $sale['id']], ['name', 'in', ['Rounding', 'Arrondi']]], ['price_unit']);
        $aligned += count($lines);
        $taxGap = max($taxGap, abs(($sale['amount_total'] - $sale['amount_untaxed']) - ((float) $order->total_paid_tax_incl - (float) $order->total_paid_tax_excl)));
    }
    check(sprintf('%s: %d totals identical (%d with a rounding line, VAT within %.2f)', $label, $count, $aligned, $taxGap), [] === $wrong, [$wrong, [] === $wrong ? null : $output]);
};
$roundType = Configuration::get('PS_ROUND_TYPE');
foreach ([1 => 'rounding per unit', 2 => 'rounding per line', 3 => 'rounding of the total'] as $type => $label) {
    Configuration::updateValue('PS_ROUND_TYPE', $type);
    $compare("shop $label", 15);
}
Configuration::updateValue('PS_ROUND_TYPE', $roundType);
$precision = $odoo->read('decimal.precision', [['name', '=', 'Product Price']], ['id', 'digits'])[0];
$odoo->call('decimal.precision', 'write', [[$precision['id']], ['digits' => 2]]);
$compare('Odoo default price precision (2 decimals)', 15);
$odoo->call('decimal.precision', 'write', [[$precision['id']], ['digits' => $precision['digits']]]);
$company = $odoo->read('res.company', [], ['tax_calculation_rounding_method'])[0];
$odoo->call('res.company', 'write', [[$company['id']], ['tax_calculation_rounding_method' => 'round_globally']]);
$compare('Odoo global tax rounding', 15);
$odoo->call('res.company', 'write', [[$company['id']], ['tax_calculation_rounding_method' => $company['tax_calculation_rounding_method']]]);

$free = placeOrder($ana, $home, [$priced[1] => 2], $paid, voucher("F$tag", 100, 0, true));
$american = placeOrder($ana, address($ana, '', 'US', 'NY'), [$priced[2] => 3], $paid);
$business = placeOrder($ana, address($ana, 'ACME'), [$priced[3] => 1], $paid);
$usd = new Currency((int) Currency::getIdByIsoCode('USD'));
if (!$usd->id) {
    $usd->iso_code = 'USD';
    $usd->name = 'US Dollar';
}
$usd->conversion_rate = 1.0837;
$usd->active = true;
$usd->save();
// Left by a previous run on the same Odoo.
$dollarLists = array_column($odoo->read('product.pricelist', [['currency_id.name', '=', 'USD']], ['id']), 'id');
if ([] !== $dollarLists) {
    $odoo->call('product.pricelist', 'write', [$dollarLists, ['active' => false]]);
}
$dollars = placeOrder($ana, $home, [$priced[0] => 2, $priced[6] => 1], $paid, null, false, $usd);
console('odooconnector:sync orders');
foreach (['100% voucher' => $free, 'export order without VAT, with a state' => $american, 'company' => $business] as $label => $special) {
    $sent = saleOrders($special->reference)[0] ?? null;
    check("$label: same total", null !== $sent && 'sale' === $sent['state'] && abs($sent['amount_total'] - (float) $special->total_paid_tax_incl) < 0.005, [$sent, $special->total_paid_tax_incl, job((int) $special->id)['last_error'] ?? null]);
}
check('an order in a currency unknown to Odoo is stopped', 'failed' === job((int) $dollars->id)['status'] && str_contains((string) job((int) $dollars->id)['last_error'], 'USD') && [] === saleOrders($dollars->reference), job((int) $dollars->id));
$usdId = $odoo->call('res.currency', 'search', [[['name', '=', 'USD']]], ['context' => ['active_test' => false]])[0];
$odoo->call('res.currency', 'write', [[$usdId], ['active' => true]]);
$odoo->call('product.pricelist', 'create', [['name' => "USD $tag", 'currency_id' => $usdId]]);
(new OdooConnector\ConnectorFactory())->jobs()->relaunch((int) job((int) $dollars->id)['id_job']);
console('odooconnector:sync orders');
$sent = saleOrders($dollars->reference)[0] ?? null;
check('it goes through with a pricelist in that currency', null !== $sent && 'sale' === $sent['state'] && abs($sent['amount_total'] - (float) $dollars->total_paid_tax_incl) < 0.005, [$sent, $dollars->total_paid_tax_incl, job((int) $dollars->id)['last_error'] ?? null]);

// Ecotax: allowed with the tax of the product, refused with another one.
Configuration::updateValue('PS_USE_ECOTAX', 1);
foreach (['product', 'product_shop'] as $table) {
    Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . $table . ' SET ecotax = 0.5 WHERE id_product = ' . $priced[1]);
}
Product::flushPriceCache();
Configuration::updateValue('PS_ECOTAX_TAX_RULES_GROUP_ID', 0);
$ecoOther = placeOrder($ana, $home, [$priced[1] => 2], $paid);
console('odooconnector:sync orders');
$charged = (float) row('SELECT ecotax FROM ps_order_detail WHERE id_order = ' . (int) $ecoOther->id)['ecotax'];
check('untaxed ecotax on a taxed product: stopped with a clear message', $charged > 0 && 'failed' === job((int) $ecoOther->id)['status'] && str_contains((string) job((int) $ecoOther->id)['last_error'], 'ecotax'), [$charged, job((int) $ecoOther->id)]);
Configuration::updateValue('PS_USE_ECOTAX', 0);
Product::flushPriceCache();

// ---------------------------------------------------------------------------------------------
section('4. Errors');
$rules = $configuration->settings()->taxRules;
Configuration::updateGlobalValue('ODOOCONN_TAX_RULES', '{}');
$guest = customer("guest_$tag@example.com", true);
$blocked = placeOrder($guest, address($guest, 'ACME'), [(int) $bulb->id => 1], $paid);
console('odooconnector:sync orders');
$job = job((int) $blocked->id);
check('unmapped tax: failed at once with a clear message', 'failed' === $job['status'] && str_contains((string) $job['last_error'], 'No Odoo tax is mapped'), $job);
Configuration::updateGlobalValue('ODOOCONN_TAX_RULES', json_encode($rules));
check('relaunched after the fix', 1 === (new OdooConnector\ConnectorFactory())->jobs()->relaunch((int) $job['id_job']));

Configuration::updateGlobalValue('ODOOCONN_URL', 'https://odoo.test:444');
[$code] = console('odooconnector:sync orders');
$job = job((int) $blocked->id);
check('Odoo unreachable: the job waits for its next attempt', 1 === $code && 'pending' === $job['status'] && 1 === (int) $job['attempts'], $job);
Configuration::updateGlobalValue('ODOOCONN_URL', 'https://odoo.test');
Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . "odooconn_job SET next_run_at = '2020-01-01' WHERE status = 'pending'");

$lockName = 'odooconn_' . substr(hash('sha256', _DB_NAME_ . '/' . _DB_PREFIX_), 0, 16) . '_orders';
Db::getInstance()->getValue("SELECT GET_LOCK('$lockName', 0)");
[, $output] = console('odooconnector:sync orders');
check('a second cron is locked out', str_contains($output, 'already running') && 'pending' === job((int) $blocked->id)['status'], $output);
Db::getInstance()->getValue("SELECT RELEASE_LOCK('$lockName')");
console('odooconnector:sync orders');
check('the order goes through afterwards', 'done' === job((int) $blocked->id)['status'] && 1 === count(saleOrders($blocked->reference)), job((int) $blocked->id));

// ---------------------------------------------------------------------------------------------
section('5. Shipments');
$odoo->deliver($sale['id'], "TRACK$tag");
[$code, $output] = console('odooconnector:sync shipments');
$tracking = row('SELECT tracking_number FROM ps_order_carrier WHERE id_order = ' . (int) $order->id)['tracking_number'];
check('order is "shipped"', (int) Configuration::get('PS_OS_SHIPPING') === orderState($order), [orderState($order), $output]);
check('tracking number visible', "TRACK$tag" === $tracking, $tracking);
console('odooconnector:sync shipments --full');
$times = (int) row('SELECT COUNT(*) AS n FROM ps_order_history WHERE id_order = ' . (int) $order->id . ' AND id_order_state = ' . (int) Configuration::get('PS_OS_SHIPPING'))['n'];
check('the status is set only once', 1 === $times, $times);

// Some shops attach the invoice and the delivery slip to the "shipped" e-mail.
$shippedState = (int) Configuration::get('PS_OS_SHIPPING');
Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . "order_state SET pdf_invoice = 1, pdf_delivery = 1 WHERE id_order_state = $shippedState");
Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . 'mail');
Configuration::updateValue('PS_LOG_EMAILS', 1);
$mixed = placeOrder($ana, $home, [$priced[0] => 2, $priced[6] => 3, $priced[12] => 1], $paid, $vouchers[2]);
console('odooconnector:sync orders');
$odoo->deliver(saleOrders($mixed->reference)[0]['id'], "PDF$tag");
[, $output] = console('odooconnector:sync shipments');
check('shipped with PDF documents attached to the e-mail', $shippedState === orderState($mixed) && str_contains($output, '1 updated') && str_contains($output, '0 failed'), [orderState($mixed), $output]);
Db::getInstance()->execute('UPDATE ' . _DB_PREFIX_ . "order_state SET pdf_invoice = 0, pdf_delivery = 0 WHERE id_order_state = $shippedState");

// ---------------------------------------------------------------------------------------------
section('6. Cron URL');
$cron = static function (string $token): array {
    $curl = curl_init('http://localhost/index.php?fc=module&module=odooconnector&controller=cron&token=' . $token);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Host: ' . Configuration::get('PS_SHOP_DOMAIN')]]);
    $body = (string) curl_exec($curl);

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
};
[$status, $body] = $cron('wrong');
check('wrong token refused', 403 === $status, [$status, substr($body, 0, 300)]);
Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . "odooconn_state WHERE `key` LIKE '%.last_run'");
$webOrder = placeOrder($ana, $home, [(int) $bulb->id => 1], $paid);
Configuration::updateValue('PS_SHOP_ENABLE', 0);
[$status, $body] = $cron($configuration->cronToken());
Configuration::updateValue('PS_SHOP_ENABLE', 1);
check('every channel runs, even in maintenance mode', 200 === $status && 5 === count((array) (json_decode($body, true)['channels'] ?? [])), [$status, substr($body, 0, 600)]);
check('the order is sent by the cron URL', 1 === count(saleOrders($webOrder->reference)), job((int) $webOrder->id));
$odoo->deliver(saleOrders($webOrder->reference)[0]['id'], null);
Db::getInstance()->execute('DELETE FROM ' . _DB_PREFIX_ . "odooconn_state WHERE `key` LIKE '%.last_run'");
[$status, $body] = $cron($configuration->cronToken());
check('a delivery is applied by the cron URL', (int) Configuration::get('PS_OS_SHIPPING') === orderState($webOrder), [$status, substr($body, 0, 600)]);

// ---------------------------------------------------------------------------------------------
section('7. Back office');
$direct = static function (string $file): int {
    $curl = curl_init('http://localhost/modules/odooconnector/' . $file);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Host: ' . Configuration::get('PS_SHOP_DOMAIN')]]);
    curl_exec($curl);

    return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
};
$codes = array_map($direct, ['sql/install.sql', 'composer.json', 'src/ModuleConfiguration.php', 'logo.png']);
check('module files cannot be opened directly, except the logo', [403, 403, 403, 200] === $codes, $codes);
try {
    $browser = new BackOffice((string) Configuration::get('PS_SHOP_DOMAIN'));
    $page = $browser->login('admin@example.com', 'Connector-Dev-2026!');
    check('configuration page', str_contains($page, 'connection[url]') && str_contains($page, 'odooconnector-cron-url'));
    check('the API key is never displayed', !str_contains($page, $setup['api_key']));
    $tested = $browser->press($page, 'odooconnector/test');
    check('connection test button', str_contains($tested, 'odooconnector-checks') && str_contains($tested, 'JSON'), substr(strip_tags($tested), 0, 300));
    $saved = $browser->submit($page, 'options[stock_field]', ['options[interval_stock]' => '7']);
    Configuration::clearConfigurationCacheForTesting();
    Configuration::loadConfiguration();
    check('options are saved', 7 === $configuration->intervals()['stock'], $configuration->intervals());
    $browser->submit($saved, 'connection[url]', ['connection[url]' => 'http://insecure.test']);
    Configuration::clearConfigurationCacheForTesting();
    Configuration::loadConfiguration();
    check('an http:// address is refused', 'https://odoo.test' === $configuration->url(), $configuration->url());
    $mappingsPage = $browser->follow($page, 'odooconnector/mappings');
    $beforeSave = $configuration->settings();
    $browser->submit($mappingsPage, 'mappings[discount_product]');
    Configuration::clearConfigurationCacheForTesting();
    Configuration::loadConfiguration();
    check('mappings page saves what it shows', $beforeSave == $configuration->settings() && [] !== $configuration->exportStates(), [$beforeSave, $configuration->settings()]);
    $activity = $browser->follow($page, 'odooconnector/activity');
    check('activity page lists the jobs', str_contains($activity, '#' . $webOrder->id . '</a>'));
    $ran = $browser->press($activity, 'odooconnector/run', ['channel' => 'stock']);
    check('"Run now" button', str_contains($ran, 'unchanged'), substr(strip_tags($ran), 0, 300));
    check('log page', str_contains($browser->follow($page, 'odooconnector/logs'), 'Order sent to Odoo'));
    try {
        $browser->press($activity, 'odooconnector/relaunch', ['_csrf_token' => 'forged']);
        check('forged form refused', false);
    } catch (RuntimeException $e) {
        $noButton = str_contains($e->getMessage(), 'No button');
        if ($noButton) {
            try {
                $browser->press($activity, 'odooconnector/run', ['_csrf_token' => 'forged']);
                check('forged form refused', false);
            } catch (RuntimeException $e) {
                check('forged form refused', str_contains($e->getMessage(), 'HTTP 403'), $e->getMessage());
            }
        } else {
            check('forged form refused', str_contains($e->getMessage(), 'HTTP 403'), $e->getMessage());
        }
    }
} catch (RuntimeException $e) {
    check('back office', false, $e->getMessage());
}

// ---------------------------------------------------------------------------------------------
section('8. Volume and privacy');
$odoo->createStorable(array_map(static fn (int $i): array => [
    'name' => "Série $tag $i", 'default_code' => "$tag-S$i", 'list_price' => $i,
] + $base, range(1, 1000)));
$start = microtime(true);
[$code, $output] = console('odooconnector:sync products');
$imported = (int) row("SELECT COUNT(*) AS n FROM ps_product WHERE reference LIKE '$tag-S%'")['n'];
check(sprintf('1000 products imported in %d s', microtime(true) - $start), 0 === $code && 1000 === $imported, [$imported, $output]);

$logs = json_encode(Db::getInstance()->executeS('SELECT message, context FROM ' . _DB_PREFIX_ . 'odooconn_log', true, false));
$errors = json_encode(Db::getInstance()->executeS('SELECT last_error FROM ' . _DB_PREFIX_ . 'odooconn_job', true, false));
check('no key, e-mail or address in the logs', !preg_match('/example\.com|Lilas|' . preg_quote($setup['api_key'], '/') . '/', $logs . $errors));

// ---------------------------------------------------------------------------------------------
if ($failures > 0) {
    echo "\nConnector log:\n";
    foreach (Db::getInstance()->executeS('SELECT * FROM ' . _DB_PREFIX_ . "odooconn_log WHERE level IN ('error', 'warning')", true, false) as $log) {
        echo "  [{$log['level']}] {$log['message']} {$log['context']}\n";
    }
}
section('9. Uninstallation');
[$code, $output] = console('prestashop:module uninstall odooconnector');
$tables = Db::getInstance()->executeS("SHOW TABLES LIKE '" . _DB_PREFIX_ . "odooconn%'", true, false);
$left = (int) row("SELECT COUNT(*) AS n FROM ps_configuration WHERE name LIKE 'ODOOCONN%'")['n'];
check('tables and settings removed', [] === $tables && 0 === $left, [$code, $output, $tables, $left]);

echo "\n", 0 === $failures ? 'ALL GREEN' : "$failures FAILURE(S)", "\n";
exit(0 === $failures ? 0 : 1);
