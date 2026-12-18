<?php
/**
 * Odoo Connector for PrestaShop.
 *
 * @author    AppDezigner <https://appdezigner.com>
 * @copyright AppDezigner
 * @license   https://opensource.org/licenses/MIT MIT
 */

declare(strict_types=1);

namespace OdooConnector\Adapter;

use AppDezigner\ConnectorCore\Dto\AddressData;
use AppDezigner\ConnectorCore\Dto\AppliedTax;
use AppDezigner\ConnectorCore\Dto\Charge;
use AppDezigner\ConnectorCore\Dto\CustomerData;
use AppDezigner\ConnectorCore\Dto\Discount;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\OrderLine;
use AppDezigner\ConnectorCore\Exception\FunctionalException;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * PrestaShop order -> OrderData.
 */
final class OrderReader
{
    public function __construct(private readonly Database $database)
    {
    }

    public function read(int $orderId): OrderData
    {
        $order = new \Order($orderId);
        $customer = new \Customer((int) $order->id_customer);
        if (!\Validate::isLoadedObject($order) || !\Validate::isLoadedObject($customer)) {
            throw new FunctionalException(sprintf('Order #%d or its customer no longer exists in PrestaShop.', $orderId));
        }
        $carrier = new \Carrier((int) $order->id_carrier, (int) $order->id_lang);
        $shippingExcl = (float) $order->total_shipping_tax_excl;
        $wrappingExcl = (float) $order->total_wrapping_tax_excl;

        return new OrderData(
            id: $orderId,
            reference: $this->uniqueReference($order),
            currency: (string) (new \Currency((int) $order->id_currency))->iso_code,
            createdAt: new \DateTimeImmutable((string) $order->date_add),
            customer: new CustomerData(
                id: (int) $customer->id,
                email: trim((string) $customer->email),
                firstName: trim((string) $customer->firstname),
                lastName: trim((string) $customer->lastname),
                company: trim((string) $customer->company),
                locale: $this->locale((int) $order->id_lang),
                isGuest: (bool) $customer->is_guest,
            ),
            invoiceAddress: $this->address((int) $order->id_address_invoice),
            deliveryAddress: $this->address((int) $order->id_address_delivery),
            lines: $this->lines($orderId),
            carrierReferenceId: (int) $carrier->id_reference,
            shipping: new Charge(
                (string) ($carrier->name ?: 'Shipping'),
                $shippingExcl,
                (float) $order->total_shipping_tax_incl,
                $this->chargeTax($order, (int) $carrier->getIdTaxRulesGroup(), (float) $order->carrier_tax_rate),
            ),
            wrapping: new Charge(
                'Gift wrapping',
                $wrappingExcl,
                (float) $order->total_wrapping_tax_incl,
                $this->chargeTax(
                    $order,
                    (int) \Configuration::get('PS_GIFT_WRAPPING_TAX_RULES_GROUP'),
                    $wrappingExcl > 0 ? round(((float) $order->total_wrapping_tax_incl / $wrappingExcl - 1) * 100, 1) : 0.0,
                ),
            ),
            discounts: $this->discounts($order),
            totalIncl: (float) $order->total_paid_tax_incl,
        );
    }

    /**
     * A cart split between carriers or warehouses gives several orders with one reference.
     * The first keeps it as is; the rank only depends on older orders, so it never changes.
     */
    private function uniqueReference(\Order $order): string
    {
        $older = (int) $this->database->value(sprintf(
            'SELECT COUNT(*) FROM `%sorders` WHERE `reference` = %s AND `id_order` < %d',
            _DB_PREFIX_,
            $this->database->quote((string) $order->reference),
            (int) $order->id,
        ));

        return $order->reference . (0 === $older ? '' : '#' . ($older + 1));
    }

    /**
     * @return list<OrderLine>
     */
    private function lines(int $orderId): array
    {
        $taxes = [];
        foreach ($this->database->rows(sprintf(
            'SELECT odt.`id_order_detail`, odt.`id_tax`, t.`rate`
             FROM `%1$sorder_detail_tax` odt
             INNER JOIN `%1$sorder_detail` od ON od.`id_order_detail` = odt.`id_order_detail`
             INNER JOIN `%1$stax` t ON t.`id_tax` = odt.`id_tax`
             WHERE od.`id_order` = %2$d',
            _DB_PREFIX_,
            $orderId,
        )) as $row) {
            $taxes[(int) $row['id_order_detail']][(int) $row['id_tax']] = (float) $row['rate'];
        }

        $lines = [];
        foreach ($this->database->rows(sprintf(
            'SELECT * FROM `%sorder_detail` WHERE `id_order` = %d ORDER BY `id_order_detail`',
            _DB_PREFIX_,
            $orderId,
        )) as $row) {
            $lineTaxes = $taxes[(int) $row['id_order_detail']] ?? [];
            $groupId = (int) $row['id_tax_rules_group'];
            $lines[] = new OrderLine(
                productId: (int) $row['product_id'],
                combinationId: (int) $row['product_attribute_id'],
                reference: trim((string) $row['product_reference']),
                name: (string) $row['product_name'],
                quantity: (float) $row['product_quantity'],
                unitPriceExcl: (float) $row['unit_price_tax_excl'],
                unitPriceIncl: (float) $row['unit_price_tax_incl'],
                tax: new AppliedTax($groupId, array_keys($lineTaxes), array_sum($lineTaxes), $this->taxLabel($groupId)),
            );
        }

        return $lines;
    }

    private function chargeTax(\Order $order, int $groupId, float $chargedRate): AppliedTax
    {
        $taxIds = [];
        if ($groupId > 0 && $chargedRate > 0) {
            $address = new \Address((int) $order->{\Configuration::get('PS_TAX_ADDRESS_TYPE') ?: 'id_address_delivery'});
            $calculator = \TaxManagerFactory::getManager($address, $groupId)->getTaxCalculator();
            $taxIds = array_map(static fn (\Tax $tax): int => (int) $tax->id, array_values($calculator->taxes));
            // The amounts are rounded to the cent: prefer the exact rate when it is the same one.
            if (abs($calculator->getTotalRate() - $chargedRate) < 0.5) {
                $chargedRate = (float) $calculator->getTotalRate();
            }
        }

        return new AppliedTax($groupId, $taxIds, $chargedRate, $this->taxLabel($groupId));
    }

    private function taxLabel(int $groupId): string
    {
        $name = 0 === $groupId ? null : $this->database->value(sprintf(
            'SELECT `name` FROM `%stax_rules_group` WHERE `id_tax_rules_group` = %d',
            _DB_PREFIX_,
            $groupId,
        ));

        return $name ?? 'No tax rule';
    }

    /**
     * @return list<Discount>
     */
    private function discounts(\Order $order): array
    {
        $total = (float) $order->total_discounts_tax_excl;
        if ($total <= 0) {
            return [];
        }
        $discounts = [];
        $sum = 0.0;
        $freeShipping = false;
        foreach ($order->getCartRules() as $rule) {
            $amount = (float) $rule['value_tax_excl'];
            $discounts[] = new Discount((string) $rule['name'], $amount, (bool) $rule['free_shipping']);
            $sum += $amount;
            $freeShipping = $freeShipping || $rule['free_shipping'];
        }
        // Split orders and edited orders can disagree with their vouchers: the order total wins.
        if (abs($sum - $total) > 0.01) {
            return [new Discount('Discount', $total, $freeShipping)];
        }

        return $discounts;
    }

    private function address(int $addressId): AddressData
    {
        $address = new \Address($addressId);
        if (!\Validate::isLoadedObject($address)) {
            throw new FunctionalException(sprintf('Address #%d no longer exists in PrestaShop.', $addressId));
        }

        return new AddressData(
            id: $addressId,
            firstName: trim((string) $address->firstname),
            lastName: trim((string) $address->lastname),
            company: trim((string) $address->company),
            vatNumber: trim((string) $address->vat_number),
            street: trim((string) $address->address1),
            street2: trim((string) $address->address2),
            zip: trim((string) $address->postcode),
            city: trim((string) $address->city),
            countryIso: (string) \Country::getIsoById((int) $address->id_country),
            stateIso: $address->id_state ? (string) (new \State((int) $address->id_state))->iso_code : '',
            phone: trim((string) ($address->phone ?: $address->phone_mobile)),
        );
    }

    private function locale(int $languageId): string
    {
        return str_replace('-', '_', (string) \Language::getLocaleById($languageId));
    }
}
