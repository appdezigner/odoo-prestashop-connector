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

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Thin layer over PrestaShop's Db, which returns false on error: here an error is an exception,
 * and reads are never served from the SQL cache.
 */
final class Database
{
    public function execute(string $sql): int
    {
        $db = $this->db();
        if (!$db->execute($sql, false)) {
            throw new \RuntimeException('Database error: ' . $db->getMsgError());
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rows(string $sql): array
    {
        $db = $this->db();
        $rows = $db->executeS($sql, true, false);
        if (!is_array($rows)) {
            throw new \RuntimeException('Database error: ' . $db->getMsgError());
        }

        return array_values($rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function row(string $sql): ?array
    {
        return $this->rows($sql)[0] ?? null;
    }

    public function value(string $sql): ?string
    {
        $row = $this->row($sql);
        $value = null === $row ? null : reset($row);

        return null === $value || false === $value ? null : (string) $value;
    }

    public function quote(?string $value): string
    {
        return null === $value ? 'NULL' : "'" . $this->db()->escape($value, true) . "'";
    }

    /**
     * @param int[] $ids
     */
    public static function idList(array $ids): string
    {
        return implode(',', array_map('intval', $ids ?: [0]));
    }

    private function db(): \Db
    {
        return \Db::getInstance();
    }
}
