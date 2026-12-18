<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

require_once __DIR__ . '/ValkeyGlideBaseTest.php';
require_once __DIR__ . '/TestConstants.php';

/**
 * Integration tests for the AddressResolver feature.
 */
class AddressResolverTest extends ValkeyGlideBaseTest
{
    /**
     * Resolver maps a fake host/port to the real server — ping() succeeds.
     */
    public function testAddressResolverWithFakeAddress()
    {
        $this->skipIfTlsEnabled();

        $realHost = $this->getHost();
        $realPort = $this->getPort();

        $resolver = function (string $host, int $port) use ($realHost, $realPort): array {
            return ['host' => $realHost, 'port' => $realPort];
        };

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => 'fake.nonexistent.host', 'port' => 9999]],
            address_resolver: $resolver,
        );

        $this->assertConnected($client);
        $client->close();
    }

    /**
     * Resolver throws an exception — client falls back to original address, ping() succeeds.
     */
    public function testAddressResolverExceptionFallsBackToOriginal()
    {
        $this->skipIfTlsEnabled();

        $called = false;
        $resolver = function (string $host, int $port) use (&$called): array {
            $called = true;
            throw new RuntimeException("resolver error");
        };

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            address_resolver: $resolver,
        );

        $this->assertTrue($called);
        $this->assertConnected($client);
        $client->close();
    }

    /**
     * Resolver returns invalid data (null) — client falls back to original address, ping() succeeds.
     */
    public function testAddressResolverReturnsInvalidFallsBackToOriginal()
    {
        $this->skipIfTlsEnabled();

        $called = false;
        $resolver = function (string $host, int $port) use (&$called): mixed {
            $called = true;
            return null;
        };

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            address_resolver: $resolver,
        );

        $this->assertTrue($called);
        $this->assertConnected($client);
        $client->close();
    }

    /**
     * Two clients with different resolvers don't interfere with each other.
     */
    public function testMultiClientResolversAreIsolated()
    {
        $this->skipIfTlsEnabled();

        $realHost = $this->getHost();
        $realPort = $this->getPort();

        $calledA = false;
        $resolverA = function (string $host, int $port) use ($realHost, $realPort, &$calledA): array {
            $calledA = true;
            return ['host' => $realHost, 'port' => $realPort];
        };

        $calledB = false;
        $resolverB = function (string $host, int $port) use ($realHost, $realPort, &$calledB): array {
            $calledB = true;
            return ['host' => $realHost, 'port' => $realPort];
        };

        $clientA = new ValkeyGlide();
        $clientA->connect(
            addresses: [['host' => 'fake-a.nonexistent', 'port' => 9998]],
            address_resolver: $resolverA,
        );

        $clientB = new ValkeyGlide();
        $clientB->connect(
            addresses: [['host' => 'fake-b.nonexistent', 'port' => 9999]],
            address_resolver: $resolverB,
        );

        $this->assertTrue($calledA, 'Resolver A must have been invoked for client A');
        $this->assertTrue($calledB, 'Resolver B must have been invoked for client B');
        $this->assertConnected($clientA);
        $this->assertConnected($clientB);

        $clientA->close();
        $clientB->close();
    }

    /**
     * No resolver — normal connection works.
     */
    public function testNullAddressResolverConnectsNormally()
    {
        $this->skipIfTlsEnabled();

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
            address_resolver: null,
        );

        $this->assertConnected($client);
        $client->close();
    }

    /**
     * close() drops the resolver callable after the client handle: a destructor that runs then
     * and calls the client sees it closed.
     */
    public function testCommandFromResolverDestructorDuringCloseThrowsClosed()
    {
        $this->skipIfTlsEnabled();

        $realHost = $this->getHost();
        $realPort = $this->getPort();
        $state = new stdClass();
        $state->client = null;
        $state->message = null;
        $sentinel = new class ($state) {
            public function __construct(private stdClass $state)
            {
            }

            public function __destruct()
            {
                try {
                    $this->state->client->get('x');
                } catch (ValkeyGlideException $e) {
                    $this->state->message = $e->getMessage();
                }
            }
        };
        $resolver = function (string $host, int $port) use ($realHost, $realPort, $sentinel): array {
            return ['host' => $realHost, 'port' => $realPort];
        };

        $client = new ValkeyGlide();
        $client->connect(
            addresses: [['host' => $realHost, 'port' => $realPort]],
            address_resolver: $resolver,
        );
        $this->assertConnected($client);
        $client->setOption(ValkeyGlide::OPT_THROW_ON_IO_ERROR, true);
        /* The client's resolver closure holds the only references */
        unset($resolver, $sentinel);
        $state->client = $client;

        $client->close();
        $state->client = null;
        $this->assertEquals('Client is closed', $state->message);
    }
}
