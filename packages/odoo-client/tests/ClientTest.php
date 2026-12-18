<?php

declare(strict_types=1);

namespace AppDezigner\OdooClient\Tests;

use AppDezigner\OdooClient\Client;
use AppDezigner\OdooClient\Credentials;
use AppDezigner\OdooClient\Exception\AccessException;
use AppDezigner\OdooClient\Exception\AuthenticationException;
use AppDezigner\OdooClient\Exception\ConfigurationException;
use AppDezigner\OdooClient\Exception\ConnectionException;
use AppDezigner\OdooClient\Exception\NotFoundException;
use AppDezigner\OdooClient\Exception\OdooException;
use AppDezigner\OdooClient\Exception\ServerException;
use AppDezigner\OdooClient\Exception\ValidationException;
use AppDezigner\OdooClient\ServerVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Contract tests: responses recorded from real Odoo 17 and 19 servers, replayed without network.
 */
final class ClientTest extends TestCase
{
    public function testOdoo19UsesJson2(): void
    {
        $http = new RecordedHttpClient('v19_version', 'v19_search_read');
        $rows = $this->client($http)->searchRead('res.lang', [['active', '=', true]], ['code'], 5, 'id asc', 0, ['lang' => 'en_US']);

        self::assertSame('fr_FR', $rows[0]['code']);
        $request = $http->requests[1];
        self::assertSame('https://odoo.test/json/2/res.lang/search_read', (string) $request->getUri());
        self::assertSame('bearer secret-key', $request->getHeaderLine('Authorization'));
        self::assertSame('shop', $request->getHeaderLine('X-Odoo-Database'));
        self::assertSame([
            'domain' => [['active', '=', true]],
            'fields' => ['code'],
            'limit' => 5,
            'offset' => 0,
            'order' => 'id asc',
            'context' => ['lang' => 'en_US'],
        ], $http->payload(1));
    }

    public function testOdoo17UsesJsonRpcAndAuthenticatesOnce(): void
    {
        $http = new RecordedHttpClient('v17_version_missing', 'v17_version_info', 'v17_authenticate', 'v17_search_read', 'v17_search_read');
        $client = $this->client($http);
        $client->searchRead('res.lang', [], ['code'], 5);
        $rows = $client->searchRead('res.lang', [], ['code'], 5);

        self::assertSame('fr_FR', $rows[0]['code']);
        self::assertCount(5, $http->requests);
        self::assertSame('common', $http->payload(2)['params']['service']);
        $args = $http->payload(3)['params']['args'];
        self::assertSame(['shop', 'secret-key', 'res.lang', 'search_read', []], [$args[0], $args[2], $args[3], $args[4], $args[5]]);
        self::assertIsInt($args[1]);
        self::assertSame(['domain' => [], 'fields' => ['code'], 'limit' => 5, 'offset' => 0], $args[6]);
    }

    public function testCreateAndWriteShareOneSignature(): void
    {
        $http = new RecordedHttpClient('v19_version', [200, '[42]'], [200, 'true']);
        $client = $this->client($http);
        self::assertSame(42, $client->create('res.partner', ['name' => 'A']));
        $client->write('res.partner', [42], ['name' => 'B']);
        self::assertSame(['vals_list' => [['name' => 'A']]], $http->payload(1));
        self::assertSame(['vals' => ['name' => 'B'], 'ids' => [42]], $http->payload(2));

        $http = new RecordedHttpClient('v17_version_missing', 'v17_version_info', 'v17_authenticate', [200, '{"jsonrpc":"2.0","id":1,"result":[42]}'], [200, '{"jsonrpc":"2.0","id":1,"result":true}']);
        $client = $this->client($http);
        self::assertSame(42, $client->create('res.partner', ['name' => 'A']));
        $client->write('res.partner', [42], ['name' => 'B']);
        self::assertSame([[['name' => 'A']]], $http->payload(3)['params']['args'][5]);
        self::assertSame([[42], ['name' => 'B']], $http->payload(4)['params']['args'][5]);
    }

    /**
     * @param class-string<OdooException> $expected
     */
    #[DataProvider('errors')]
    public function testErrorsAreTyped(string $fixture, string $expected, bool $retryable): void
    {
        $recorded = str_starts_with($fixture, 'v19')
            ? ['v19_version', $fixture]
            : ['v17_version_missing', 'v17_version_info', 'v17_authenticate', $fixture];
        try {
            $this->client(new RecordedHttpClient(...$recorded))->searchRead('res.partner', [], ['id']);
            self::fail('An exception was expected.');
        } catch (OdooException $e) {
            self::assertInstanceOf($expected, $e);
            self::assertSame($retryable, $e->isRetryable());
            self::assertNotSame('', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, class-string<OdooException>, bool}>
     */
    public static function errors(): iterable
    {
        yield 'JSON-2 bad key' => ['v19_error_auth', AuthenticationException::class, true];
        yield 'JSON-2 access' => ['v19_error_access', AccessException::class, false];
        yield 'JSON-2 validation' => ['v19_error_validation', ValidationException::class, false];
        yield 'JSON-2 unknown model' => ['v19_error_model', NotFoundException::class, false];
        yield 'JSON-RPC access' => ['v17_error_access', AccessException::class, false];
        yield 'JSON-RPC validation' => ['v17_error_validation', ValidationException::class, false];
        yield 'JSON-RPC unknown model' => ['v17_error_model', ValidationException::class, false];
    }

    public function testRejectedLogin(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->client(new RecordedHttpClient('v17_version_missing', 'v17_version_info', 'v17_authenticate_refused'))->searchRead('res.lang', [], ['id']);
    }

    public function testNetworkFailureAndMaintenancePage(): void
    {
        foreach ([[null, ConnectionException::class], [[502, '<html>Bad gateway</html>'], ServerException::class]] as [$response, $class]) {
            try {
                $this->client(new RecordedHttpClient('v19_version', $response))->searchRead('res.lang', [], ['id']);
                self::fail('An exception was expected.');
            } catch (OdooException $e) {
                self::assertInstanceOf($class, $e);
                self::assertTrue($e->isRetryable());
            }
        }
    }

    public function testServerErrorDuringDetectionDoesNotPickATransport(): void
    {
        $http = new RecordedHttpClient([503, 'down'], 'v19_version', [200, '[]']);
        $client = $this->client($http);
        try {
            $client->searchRead('res.lang', [], ['id']);
            self::fail('An exception was expected.');
        } catch (ServerException) {
        }
        self::assertSame([], $client->searchRead('res.lang', [], ['id']));
    }

    public function testApiKeyNeverAppearsInErrorsOrDumps(): void
    {
        $credentials = new Credentials('https://odoo.test', 'shop', 'bot@example.com', 'secret-key');
        self::assertStringNotContainsString('secret-key', print_r($credentials, true));
        try {
            $this->client(new RecordedHttpClient('v19_version', null))->searchRead('res.lang', [], ['id']);
        } catch (OdooException $e) {
            self::assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    #[DataProvider('badUrls')]
    public function testOnlyHttpsIsAccepted(string $url): void
    {
        $this->expectException(ConfigurationException::class);
        new Credentials($url, 'shop', 'bot', 'key');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function badUrls(): iterable
    {
        yield ['http://odoo.test'];
        yield ['odoo.test'];
        yield ['https://user:pass@odoo.test'];
        yield [''];
    }

    public function testVersions(): void
    {
        foreach (['17.0' => [17, false], '18.0+e' => [18, false], 'saas~18.4' => [18, false], '19.0-20260101' => [19, true], '20.0' => [20, true]] as $raw => [$major, $json2]) {
            $version = ServerVersion::fromString((string) $raw);
            self::assertSame($major, $version?->major);
            self::assertSame($json2, $version->supportsJson2());
        }
        self::assertNull(ServerVersion::fromString('unknown'));
    }

    public function testOldOdooIsRefused(): void
    {
        $http = new RecordedHttpClient([404, ''], [200, '{"jsonrpc":"2.0","result":{"server_version":"15.0"}}']);
        $this->expectException(ConfigurationException::class);
        $this->client($http)->searchRead('res.lang', [], ['id']);
    }

    private function client(RecordedHttpClient $http): Client
    {
        return new Client(new Credentials('https://odoo.test/', 'shop', 'bot@example.com', 'secret-key'), $http);
    }
}
