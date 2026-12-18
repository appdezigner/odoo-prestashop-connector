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

use AppDezigner\ConnectorCore\Contract\Clock;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Dto\Mapping;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class DbMappingRepository implements MappingRepository
{
    private const TABLE = _DB_PREFIX_ . 'odooconn_mapping';

    public function __construct(
        private readonly Database $database,
        private readonly Clock $clock,
    ) {
    }

    public function findByShopId(string $entity, int $shopId): ?Mapping
    {
        return $this->find($entity, '`ps_id` = ' . $shopId);
    }

    public function findByOdooId(string $entity, int $odooId): ?Mapping
    {
        return $this->find($entity, '`odoo_id` = ' . $odooId);
    }

    public function page(string $entity, int $afterShopId, int $limit): array
    {
        return array_map($this->hydrate(...), $this->database->rows(sprintf(
            'SELECT * FROM `%s` WHERE `entity` = %s AND `ps_id` > %d ORDER BY `ps_id` LIMIT %d',
            self::TABLE,
            $this->database->quote($entity),
            $afterShopId,
            $limit,
        )));
    }

    public function save(Mapping $mapping): void
    {
        $values = sprintf(
            '`odoo_id` = %d, `odoo_model` = %s, `hash` = %s, `synced_at` = %s',
            $mapping->odooId,
            $this->database->quote($mapping->odooModel),
            $this->database->quote($mapping->hash),
            $this->database->quote($this->clock->now()->format('Y-m-d H:i:s')),
        );
        // Not ON DUPLICATE KEY UPDATE: with two unique keys it could silently rewrite the wrong row.
        $sql = null === $this->findByShopId($mapping->entity, $mapping->shopId)
            ? 'INSERT INTO `%s` SET `entity` = %s, `ps_id` = %d, ' . str_replace('%', '%%', $values)
            : 'UPDATE `%s` SET ' . str_replace('%', '%%', $values) . ' WHERE `entity` = %s AND `ps_id` = %d';
        $this->database->execute(sprintf($sql, self::TABLE, $this->database->quote($mapping->entity), $mapping->shopId));
    }

    public function delete(Mapping $mapping): void
    {
        $this->database->execute(sprintf(
            'DELETE FROM `%s` WHERE `entity` = %s AND `ps_id` = %d',
            self::TABLE,
            $this->database->quote($mapping->entity),
            $mapping->shopId,
        ));
    }

    /**
     * @return array<string, int> entity => number of linked records
     */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->database->rows('SELECT `entity`, COUNT(*) AS total FROM `' . self::TABLE . '` GROUP BY `entity`') as $row) {
            $counts[(string) $row['entity']] = (int) $row['total'];
        }

        return $counts;
    }

    public function deleteAll(): void
    {
        $this->database->execute('DELETE FROM `' . self::TABLE . '`');
    }

    private function find(string $entity, string $condition): ?Mapping
    {
        $row = $this->database->row(sprintf(
            'SELECT * FROM `%s` WHERE `entity` = %s AND %s',
            self::TABLE,
            $this->database->quote($entity),
            $condition,
        ));

        return null === $row ? null : $this->hydrate($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Mapping
    {
        return new Mapping((string) $row['entity'], (int) $row['ps_id'], (int) $row['odoo_id'], (string) $row['odoo_model'], (string) $row['hash']);
    }
}
