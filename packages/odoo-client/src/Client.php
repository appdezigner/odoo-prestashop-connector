<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient;

use AppDezigner\OdooClient\Exception\ConfigurationException;
use AppDezigner\OdooClient\Exception\OdooException;
use AppDezigner\OdooClient\Exception\ServerException;
use AppDezigner\OdooClient\Http\CurlHttpClient;
use AppDezigner\OdooClient\Transport\Json2Transport;
use AppDezigner\OdooClient\Transport\JsonRpcTransport;
use AppDezigner\OdooClient\Transport\TransportInterface;
use AppDezigner\OdooClient\Transport\VersionDetector;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Entry point of the library. The API (JSON-2 or JSON-RPC) is chosen from the server version on first use.
 */
final class Client
{
    public const MIN_VERSION = 16;

    private readonly ClientInterface $http;
    private readonly LoggerInterface $logger;
    private ?ServerVersion $version = null;
    private ?TransportInterface $transport = null;
    /** @var array<string, array<string, mixed>> */
    private array $fields = [];

    public function __construct(
        private readonly Credentials $credentials,
        ?ClientInterface $http = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->http = $http ?? new CurlHttpClient();
        $this->logger = $logger ?? new NullLogger();
    }

    public function version(): ServerVersion
    {
        return $this->version ??= (new VersionDetector($this->http))->detect($this->credentials->baseUrl);
    }

    /**
     * @param list<mixed>          $domain  Odoo domain, e.g. [['sale_ok', '=', true]]
     * @param string[]             $fields  always explicit: an empty list would read every field
     * @param array<string, mixed> $context
     *
     * @return list<array<string, mixed>>
     */
    public function searchRead(string $model, array $domain, array $fields, int $limit = 200, string $order = '', int $offset = 0, array $context = []): array
    {
        if ([] === $fields) {
            throw new \InvalidArgumentException('List the fields to read.');
        }
        $params = ['domain' => $domain, 'fields' => array_values($fields), 'limit' => $limit, 'offset' => $offset];
        if ('' !== $order) {
            $params['order'] = $order;
        }
        $rows = $this->call($model, 'search_read', null, $params, $context);
        if (!is_array($rows)) {
            throw new ServerException(sprintf('Unexpected result for %s.search_read.', $model));
        }

        return array_values($rows);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $context
     */
    public function create(string $model, array $values, array $context = []): int
    {
        $result = $this->call($model, 'create', null, ['vals_list' => [(object) $values]], $context);
        $id = is_array($result) ? ($result[0] ?? null) : $result;
        if (!is_int($id)) {
            throw new ServerException(sprintf('Unexpected result for %s.create.', $model));
        }

        return $id;
    }

    /**
     * @param int[]                $ids
     * @param array<string, mixed> $values
     * @param array<string, mixed> $context
     */
    public function write(string $model, array $ids, array $values, array $context = []): void
    {
        $this->call($model, 'write', $ids, ['vals' => (object) $values], $context);
    }

    /**
     * @param int[] $ids
     */
    public function unlink(string $model, array $ids): void
    {
        $this->call($model, 'unlink', $ids);
    }

    /**
     * Calls any public method. Pass $ids = null for model-level methods.
     *
     * @param int[]|null           $ids
     * @param array<string, mixed> $params
     * @param array<string, mixed> $context
     */
    public function call(string $model, string $method, ?array $ids = null, array $params = [], array $context = []): mixed
    {
        $start = microtime(true);
        try {
            $result = $this->transport()->call($model, $method, $ids, $params, $context);
        } catch (OdooException $e) {
            $this->logger->debug('Odoo call failed', ['model' => $model, 'method' => $method, 'error' => $e::class]);

            throw $e;
        }
        $this->logger->debug('Odoo call', ['model' => $model, 'method' => $method, 'ms' => (int) round((microtime(true) - $start) * 1000)]);

        return $result;
    }

    /**
     * Field names differ between Odoo versions and installed apps: ask before using the doubtful ones.
     */
    public function hasField(string $model, string $field): bool
    {
        if (!isset($this->fields[$model])) {
            $fields = $this->call($model, 'fields_get', null, ['attributes' => ['type']]);
            $this->fields[$model] = is_array($fields) ? $fields : [];
        }

        return isset($this->fields[$model][$field]);
    }

    private function transport(): TransportInterface
    {
        if (null === $this->transport) {
            $version = $this->version();
            if ($version->major < self::MIN_VERSION) {
                throw new ConfigurationException(sprintf('Odoo %s is not supported (minimum: %d.0).', $version->raw, self::MIN_VERSION));
            }
            $this->transport = $version->supportsJson2()
                ? new Json2Transport($this->credentials, $this->http)
                : new JsonRpcTransport($this->credentials, $this->http);
        }

        return $this->transport;
    }
}
