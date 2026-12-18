<?php

declare(strict_types=1);

namespace AppDezigner\ConnectorCore\Sync;

use AppDezigner\ConnectorCore\Contract\ErpGateway;
use AppDezigner\ConnectorCore\Contract\MappingRepository;
use AppDezigner\ConnectorCore\Dto\AddressData;
use AppDezigner\ConnectorCore\Dto\CustomerData;
use AppDezigner\ConnectorCore\Dto\Mapping;
use AppDezigner\ConnectorCore\Dto\OrderData;
use AppDezigner\ConnectorCore\Mapper\Hasher;
use AppDezigner\ConnectorCore\Mapper\PartnerMapper;
use AppDezigner\OdooClient\Exception\ValidationException;
use Psr\Log\LoggerInterface;

/**
 * Customer of an order -> res.partner, with its invoice and delivery addresses as children.
 */
final class PartnerSync
{
    private const MODEL = 'res.partner';

    public function __construct(
        private readonly ErpGateway $erp,
        private readonly MappingRepository $mappings,
        private readonly PartnerMapper $mapper,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{partner: int, invoice: int, delivery: int} res.partner ids
     */
    public function sync(OrderData $order): array
    {
        $partnerId = $this->customer($order->customer, $order->invoiceAddress);

        return [
            'partner' => $partnerId,
            'invoice' => $this->address($order->invoiceAddress, 'invoice', MappingRepository::ADDRESS_INVOICE, $partnerId),
            'delivery' => $this->address($order->deliveryAddress, 'delivery', MappingRepository::ADDRESS_DELIVERY, $partnerId),
        ];
    }

    private function customer(CustomerData $customer, AddressData $invoice): int
    {
        $values = $this->mapper->customer($customer, $invoice);
        $hash = Hasher::hash($values);

        $mapping = $this->mappings->findByShopId(MappingRepository::CUSTOMER, $customer->id);
        $current = null === $mapping ? null : $this->read([['id', '=', $mapping->odooId]]);
        $current ??= $this->read([['ref', '=', $values['ref']], ['parent_id', '=', false]]);

        if (null !== $current) {
            $id = (int) $current['id'];
            if ($mapping?->hash !== $hash || $mapping->odooId !== $id) {
                $this->update($id, $values, (bool) $current['is_company']);
                $this->remember(MappingRepository::CUSTOMER, $customer->id, $id, $hash);
            }

            return $id;
        }

        $id = $this->findByEmail($customer->email);
        if (null === $id) {
            $id = $this->create($values);
            $this->remember(MappingRepository::CUSTOMER, $customer->id, $id, $hash);

            return $id;
        }

        // Known in Odoo before the shop. Its record is left as it is: anybody can type that e-mail
        // in a guest checkout. A registered customer is linked, so later changes will follow.
        if (!$customer->isGuest && null === $this->mappings->findByOdooId(MappingRepository::CUSTOMER, $id)) {
            $row = $this->erp->searchRead(self::MODEL, [['id', '=', $id]], ['ref'], 1);
            if (isset($row[0]) && !$row[0]['ref']) {
                $this->erp->write(self::MODEL, $id, ['ref' => $values['ref']]);
            }
            $this->remember(MappingRepository::CUSTOMER, $customer->id, $id, $hash);
        }

        return $id;
    }

    /**
     * @param 'invoice'|'delivery' $type
     */
    private function address(AddressData $address, string $type, string $entity, int $partnerId): int
    {
        $values = $this->mapper->address($address, $type, $partnerId);
        $hash = Hasher::hash($values);

        $mapping = $this->mappings->findByShopId($entity, $address->id);
        $current = null === $mapping ? null : $this->read([['id', '=', $mapping->odooId], ['parent_id', '=', $partnerId]]);
        $current ??= $this->read([['ref', '=', $values['ref']], ['parent_id', '=', $partnerId]]);

        if (null === $current) {
            $id = $this->create($values);
        } else {
            $id = (int) $current['id'];
            if ($mapping?->hash === $hash && $mapping->odooId === $id) {
                return $id;
            }
            $this->erp->write(self::MODEL, $id, $values);
        }
        $this->remember($entity, $address->id, $id, $hash);

        return $id;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function update(int $id, array $values, bool $isCompany): void
    {
        if ($isCompany && !$values['is_company']) {
            // A private order placed by someone known as a company does not rename the company.
            unset($values['name'], $values['is_company']);
        }
        $this->withoutInvalidVat($values, function (array $values) use ($id): int {
            $this->erp->write(self::MODEL, $id, $values);

            return $id;
        });
    }

    /**
     * @param array<string, mixed> $values
     */
    private function create(array $values): int
    {
        return $this->withoutInvalidVat($values, fn (array $values): int => $this->erp->create(self::MODEL, $values));
    }

    /**
     * Odoo may check VAT numbers. A typing mistake by the customer must not block the order.
     *
     * @param array<string, mixed>                $values
     * @param callable(array<string, mixed>): int $save
     */
    private function withoutInvalidVat(array $values, callable $save): int
    {
        try {
            return $save($values);
        } catch (ValidationException $e) {
            if (!isset($values['vat'])) {
                throw $e;
            }
            unset($values['vat']);
            $id = $save($values);
            $this->logger->warning('Odoo refused the VAT number of a customer; the contact was saved without it', ['odoo_partner_id' => $id]);

            return $id;
        }
    }

    private function findByEmail(string $email): ?int
    {
        if ('' === $email) {
            return null;
        }
        // "_" and "%" are wildcards for =ilike, and "_" is common in addresses.
        $rows = $this->erp->searchRead(
            self::MODEL,
            [['email', '=ilike', addcslashes($email, '\\%_')], ['type', '=', 'contact']],
            ['parent_id'],
            50,
            'id asc',
        );
        foreach ($rows as $row) {
            if (!is_array($row['parent_id'])) {
                return (int) $row['id'];
            }
        }

        return isset($rows[0]) ? (int) $rows[0]['id'] : null;
    }

    /**
     * @param list<mixed> $domain
     *
     * @return array<string, mixed>|null
     */
    private function read(array $domain): ?array
    {
        return $this->erp->searchRead(self::MODEL, $domain, ['is_company'], 1, 'id asc')[0] ?? null;
    }

    private function remember(string $entity, int $shopId, int $odooId, string $hash): void
    {
        $holder = $this->mappings->findByOdooId($entity, $odooId);
        if (null !== $holder && $holder->shopId !== $shopId) {
            $this->mappings->delete($holder);
        }
        $this->mappings->save(new Mapping($entity, $shopId, $odooId, self::MODEL, $hash));
    }
}
