<?php

declare(strict_types=1);

/**
 * Plays the Odoo user: creates products, validates deliveries. Independent from the connector's own client.
 */
final class OdooAdmin
{
    public function __construct(private readonly string $database)
    {
    }

    /**
     * @param list<mixed>          $args
     * @param array<string, mixed> $kwargs
     */
    public function call(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        $curl = curl_init('https://odoo.test/jsonrpc');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'jsonrpc' => '2.0',
                'method' => 'call',
                'params' => [
                    'service' => 'object',
                    'method' => 'execute_kw',
                    'args' => [$this->database, 2, 'admin', $model, $method, $args, (object) $kwargs],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        $response = json_decode((string) curl_exec($curl), true);
        if (!is_array($response) || isset($response['error'])) {
            throw new RuntimeException("Odoo $model.$method: " . ($response['error']['data']['message'] ?? curl_error($curl) ?: 'no answer'));
        }

        return $response['result'] ?? null;
    }

    /**
     * @param list<mixed> $domain
     * @param string[]    $fields
     *
     * @return list<array<string, mixed>>
     */
    public function read(string $model, array $domain, array $fields): array
    {
        return $this->call($model, 'search_read', [$domain], ['fields' => $fields]);
    }

    public function hasField(string $model, string $field): bool
    {
        return isset($this->call($model, 'fields_get', [[$field]], ['attributes' => ['type']])[$field]);
    }

    /**
     * @param list<array<string, mixed>> $products
     *
     * @return list<int> product.template ids
     */
    public function createStorable(array $products): array
    {
        $type = $this->hasField('product.template', 'is_storable') ? ['is_storable' => true] : ['detailed_type' => 'product'];

        return $this->call('product.template', 'create', [array_map(static fn (array $p): array => $p + $type, $products)]);
    }

    public function setStock(int $templateId, float $quantity): void
    {
        $variant = $this->read('product.product', [['product_tmpl_id', '=', $templateId]], ['id'])[0]['id'];
        $warehouse = $this->read('stock.warehouse', [], ['lot_stock_id'])[0];
        $quant = $this->call('stock.quant', 'create', [[
            'product_id' => $variant,
            'location_id' => $warehouse['lot_stock_id'][0],
            'inventory_quantity' => $quantity,
        ]], ['context' => ['inventory_mode' => true]]);
        $this->call('stock.quant', 'action_apply_inventory', [[is_array($quant) ? $quant[0] : $quant]]);
    }

    public function deliver(int $saleId, ?string $tracking): void
    {
        $doneField = $this->hasField('stock.move', 'quantity_done') ? 'quantity_done' : 'quantity';
        foreach ($this->read('stock.picking', [['sale_id', '=', $saleId], ['state', 'not in', ['done', 'cancel']]], ['id']) as $picking) {
            if (null !== $tracking) {
                $this->call('stock.picking', 'write', [[$picking['id']], ['carrier_tracking_ref' => $tracking]]);
            }
            foreach ($this->read('stock.move', [['picking_id', '=', $picking['id']]], ['product_uom_qty']) as $move) {
                $this->call('stock.move', 'write', [
                    [$move['id']],
                    [$doneField => $move['product_uom_qty']] + ($this->hasField('stock.move', 'picked') ? ['picked' => true] : []),
                ]);
            }
            $this->call('stock.picking', 'button_validate', [[$picking['id']]], ['context' => ['skip_sms' => true, 'skip_backorder' => true, 'skip_immediate' => true]]);
            $state = $this->read('stock.picking', [['id', '=', $picking['id']]], ['state'])[0]['state'];
            if ('done' !== $state) {
                throw new RuntimeException("The delivery could not be validated (state: $state).");
            }
        }
    }
}
