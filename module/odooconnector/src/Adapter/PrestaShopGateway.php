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

use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Contract\ShopGateway;
use AppDezigner\ConnectorCore\Dto\CategoryData;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Dto\ProductData;
use AppDezigner\ConnectorCore\Exception\FunctionalException;
use OdooConnector\ModuleConfiguration;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class PrestaShopGateway implements ShopGateway
{
    /** @var array<string, int>|null locale => id_lang, default language first */
    private ?array $languages = null;
    private readonly int $shopId;

    public function __construct(
        private readonly Database $database,
        private readonly ModuleConfiguration $configuration,
        private readonly MappingRepository $mappings,
        private readonly OrderReader $orders,
    ) {
        $this->shopId = (int) \Configuration::get('PS_SHOP_DEFAULT');
    }

    public function locales(): array
    {
        return array_keys($this->languages()) ?: throw new \LogicException('The shop has no active language.');
    }

    public function defaultCurrency(): string
    {
        return (string) (new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT')))->iso_code;
    }

    // --- Categories ---

    public function categoryExists(int $categoryId): bool
    {
        return null !== $this->database->value(sprintf('SELECT `id_category` FROM `%scategory` WHERE `id_category` = %d', _DB_PREFIX_, $categoryId));
    }

    public function saveCategory(?int $categoryId, CategoryData $category): int
    {
        $object = new \Category($categoryId);
        $size = (int) (\Category::$definition['fields']['name']['size'] ?? 128);
        foreach ($this->languages() as $locale => $languageId) {
            $name = $this->catalogName($category->names[$locale] ?? array_values($category->names)[0] ?? '', $size);
            $object->name[$languageId] = $name;
            if (null === $categoryId) {
                $object->link_rewrite[$languageId] = $this->slug($name, 'category');
            }
        }
        $object->id_parent = $category->parentId ?? $this->rootCategory();
        if (null === $categoryId) {
            $object->active = true;
        } else {
            // Category::update() resets the customer groups unless they are given back.
            $object->groupBox = $object->getGroups();
        }
        $this->save($object, 'category');

        return (int) $object->id;
    }

    // --- Products ---

    public function productExists(int $productId): bool
    {
        return null !== $this->database->value(sprintf('SELECT `id_product` FROM `%sproduct` WHERE `id_product` = %d', _DB_PREFIX_, $productId));
    }

    public function findProductByReference(string $reference): ?int
    {
        $rows = $this->database->rows(sprintf(
            'SELECT `id_product` FROM `%sproduct` WHERE `reference` = %s AND `state` = 1 LIMIT 2',
            _DB_PREFIX_,
            $this->database->quote($reference),
        ));
        if (count($rows) > 1) {
            throw new FunctionalException(sprintf('Several PrestaShop products share the reference "%s".', $reference));
        }

        return isset($rows[0]) ? (int) $rows[0]['id_product'] : null;
    }

    public function saveProduct(?int $productId, ProductData $product): int
    {
        $object = new \Product($productId);
        if (null !== $productId && $object->hasCombinations()) {
            throw new FunctionalException(sprintf('Product "%s" has combinations in PrestaShop but is a simple product in Odoo.', $product->reference));
        }
        $fields = \Product::$definition['fields'];
        if (!\Validate::isReference($product->reference) || mb_strlen($product->reference) > (int) ($fields['reference']['size'] ?? 64)) {
            throw new FunctionalException(sprintf('"%s" is not a valid PrestaShop reference.', $product->reference));
        }

        $object->reference = $product->reference;
        $object->price = $product->price;
        $groups = $product->taxRulesGroupIds;
        if (!in_array((int) $object->id_tax_rules_group, $groups, true)) {
            $object->id_tax_rules_group = $groups[0] ?? 0;
        }
        if (null !== $product->barcode && 1 === preg_match('/^\d{8,13}$/', $product->barcode)) {
            $object->ean13 = $product->barcode;
        }
        if (null !== $product->weight) {
            $object->weight = $product->weight;
        }
        foreach ($this->languages() as $locale => $languageId) {
            $name = $this->catalogName($product->names[$locale] ?? array_values($product->names)[0] ?? '', (int) ($fields['name']['size'] ?? 128));
            $object->name[$languageId] = $name;
            if (null === $productId) {
                // The URL is set once: changing it later would break links and search rankings.
                $object->link_rewrite[$languageId] = $this->slug($name, 'product');
            }
            if (isset($product->descriptions[$locale])) {
                $object->description[$languageId] = '<p>' . nl2br(htmlspecialchars($product->descriptions[$locale], ENT_NOQUOTES)) . '</p>';
            }
        }
        if (null !== $product->active) {
            $object->active = $product->active;
        }
        $previousCategory = (int) $object->id_category_default;
        $category = $product->categoryId ?? $this->rootCategory();
        $object->id_category_default = $category;
        if (null === $productId) {
            $object->id_shop_default = $this->shopId;
            $object->state = \Product::STATE_SAVED;
        }

        $this->save($object, 'product');

        $object->addToCategories([$category]);
        if (null !== $productId && $previousCategory !== $category
            && null !== $this->mappings->findByShopId(MappingRepository::CATEGORY, $previousCategory)
        ) {
            // Moved to another category in Odoo. Categories chosen by the merchant are kept.
            $object->deleteCategory($previousCategory);
        }
        if ($object->active && \Configuration::get('PS_SEARCH_INDEXATION')) {
            \Search::indexation(false, (int) $object->id);
        }

        return (int) $object->id;
    }

    public function disableProduct(int $productId): void
    {
        $product = new \Product($productId);
        $product->active = false;
        $this->save($product, 'product');
    }

    // --- Stock ---

    public function setStock(int $productId, int $quantity): bool
    {
        $stock = $this->stock($productId);
        if (null !== $stock && (int) $stock['quantity'] === $quantity) {
            return false;
        }
        \StockAvailable::setQuantity($productId, 0, $quantity, $this->shopId);

        return true;
    }

    public function sellWithoutStock(int $productId): void
    {
        if (1 !== (int) ($this->stock($productId)['out_of_stock'] ?? 0)) {
            \StockAvailable::setProductOutOfStock($productId, 1, $this->shopId);
        }
    }

    public function unexportedQuantities(): array
    {
        $ignored = [
            (int) \Configuration::get('PS_OS_CANCELED'),
            (int) \Configuration::get('PS_OS_ERROR'),
            (int) \Configuration::get('PS_OS_REFUND'),
        ];
        $quantities = [];
        foreach ($this->database->rows(sprintf(
            'SELECT od.`product_id`, SUM(od.`product_quantity`) AS quantity
             FROM `%1$sorders` o
             INNER JOIN `%1$sorder_detail` od ON od.`id_order` = o.`id_order`
             LEFT JOIN `%1$sodooconn_mapping` m ON m.`entity` = %2$s AND m.`ps_id` = o.`id_order`
             WHERE m.`id_mapping` IS NULL AND o.`date_add` >= %3$s AND o.`current_state` NOT IN (%4$s)
             GROUP BY od.`product_id`',
            _DB_PREFIX_,
            $this->database->quote(MappingRepository::ORDER),
            $this->database->quote($this->configuration->activeSince()),
            Database::idList($ignored),
        )) as $row) {
            $quantities[(int) $row['product_id']] = (int) $row['quantity'];
        }

        return $quantities;
    }

    // --- Orders ---

    public function getOrder(int $orderId): OrderData
    {
        return $this->orders->read($orderId);
    }

    public function ordersMissingFromQueue(): array
    {
        return array_map(static fn (array $row): int => (int) $row['id_order'], $this->database->rows(sprintf(
            'SELECT o.`id_order`
             FROM `%1$sorders` o
             LEFT JOIN `%1$sodooconn_mapping` m ON m.`entity` = %2$s AND m.`ps_id` = o.`id_order`
             LEFT JOIN `%1$sodooconn_job` j ON j.`idempotency_key` = CONCAT(%3$s, o.`id_order`)
             WHERE m.`id_mapping` IS NULL AND j.`id_job` IS NULL AND o.`date_add` >= %4$s
               AND EXISTS (
                   SELECT 1 FROM `%1$sorder_history` h WHERE h.`id_order` = o.`id_order` AND h.`id_order_state` IN (%5$s)
               )
             ORDER BY o.`id_order` LIMIT 200',
            _DB_PREFIX_,
            $this->database->quote(MappingRepository::ORDER),
            $this->database->quote('order:'),
            $this->database->quote($this->configuration->activeSince()),
            Database::idList($this->configuration->exportStates()),
        )));
    }

    public function applyShipment(int $orderId, ?string $trackingNumber): bool
    {
        $order = new \Order($orderId);
        if (!\Validate::isLoadedObject($order)) {
            throw new FunctionalException(sprintf('Order #%d no longer exists in PrestaShop.', $orderId));
        }
        $shippedState = $this->configuration->shippedState() ?: (int) \Configuration::get('PS_OS_SHIPPING');
        $isShipped = null !== $this->database->value(sprintf(
            'SELECT `id_order_history` FROM `%sorder_history` WHERE `id_order` = %d AND `id_order_state` IN (%s) LIMIT 1',
            _DB_PREFIX_,
            $orderId,
            Database::idList([$shippedState, (int) \Configuration::get('PS_OS_DELIVERED')]),
        ));
        if (!$isShipped && in_array((int) $order->current_state, [(int) \Configuration::get('PS_OS_CANCELED'), (int) \Configuration::get('PS_OS_REFUND')], true)) {
            throw new FunctionalException(sprintf('Order %s was delivered by Odoo but is cancelled or refunded in PrestaShop.', $order->reference));
        }

        $carrier = new \Carrier((int) $order->id_carrier);
        $trackingChanged = null !== $trackingNumber && $this->saveTracking($order, $carrier, $trackingNumber, $isShipped);
        if ($isShipped) {
            return $trackingChanged;
        }

        $history = new \OrderHistory();
        $history->id_order = $orderId;
        $history->changeIdOrderState($shippedState, $order);
        $followup = null !== $trackingNumber && $carrier->url ? str_replace('@', $trackingNumber, $carrier->url) : '';
        // addWithemail() also returns false when only the e-mail failed: check the status itself.
        $history->addWithemail(true, ['{followup}' => $followup]);
        if (!$history->id) {
            throw new \RuntimeException(sprintf('The status of order %s could not be changed.', $order->reference));
        }

        return true;
    }

    /**
     * @param bool $notify the "shipped" e-mail already carries the number: a second one is only sent when it comes later
     */
    private function saveTracking(\Order $order, \Carrier $carrier, string $trackingNumber, bool $notify): bool
    {
        $orderCarrier = new \OrderCarrier((int) $order->getIdOrderCarrier());
        if (!\Validate::isLoadedObject($orderCarrier) || $orderCarrier->tracking_number === $trackingNumber) {
            return false;
        }
        if (!\Validate::isTrackingNumber($trackingNumber)) {
            throw new FunctionalException(sprintf('"%s" is not a valid tracking number for PrestaShop.', $trackingNumber));
        }
        $orderCarrier->tracking_number = $trackingNumber;
        $this->save($orderCarrier, 'tracking number');
        if ($notify) {
            $orderCarrier->sendInTransitEmail($order);
        }
        \Hook::exec('actionAdminOrdersTrackingNumberUpdate', [
            'order' => $order,
            'customer' => new \Customer((int) $order->id_customer),
            'carrier' => $carrier,
        ], null, false, true, false, (int) $order->id_shop);

        return true;
    }

    // --- Helpers ---

    private function save(\ObjectModel $object, string $type): void
    {
        $errors = [$object->validateFields(false, true), $object->validateFieldsLang(false, true)];
        foreach ($errors as $error) {
            if (true !== $error) {
                throw new FunctionalException(sprintf('PrestaShop refused the %s: %s', $type, is_string($error) ? strip_tags($error) : 'invalid data'));
            }
        }
        if (!$object->save()) {
            throw new \RuntimeException(sprintf('PrestaShop could not save the %s.', $type));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stock(int $productId): ?array
    {
        return $this->database->row(
            sprintf('SELECT `quantity`, `out_of_stock` FROM `%sstock_available` WHERE `id_product` = %d AND `id_product_attribute` = 0', _DB_PREFIX_, $productId)
            . \StockAvailable::addSqlShopRestriction(null, $this->shopId),
        );
    }

    /**
     * @return array<string, int>
     */
    private function languages(): array
    {
        if (null === $this->languages) {
            $this->languages = [];
            $default = (int) \Configuration::get('PS_LANG_DEFAULT');
            $rows = \Language::getLanguages(true);
            usort($rows, static fn (array $a, array $b): int => ((int) $b['id_lang'] === $default) <=> ((int) $a['id_lang'] === $default));
            foreach ($rows as $row) {
                $this->languages[str_replace('-', '_', (string) $row['locale'])] = (int) $row['id_lang'];
            }
        }

        return $this->languages;
    }

    private function rootCategory(): int
    {
        return (int) \Configuration::get('PS_HOME_CATEGORY');
    }

    /** Characters PrestaShop forbids in names become spaces. */
    private function catalogName(string $name, int $size): string
    {
        $name = trim((string) preg_replace('/[<>;=#{}\s]+/u', ' ', $name));

        return mb_substr('' === $name ? '-' : $name, 0, $size);
    }

    private function slug(string $name, string $fallback): string
    {
        $slug = trim(mb_substr((string) \Tools::str2url($name), 0, 128), '-');

        return '' === $slug ? $fallback : $slug;
    }
}
