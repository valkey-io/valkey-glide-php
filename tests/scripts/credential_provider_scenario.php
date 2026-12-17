<?php

/*
 * Used by the IamAuthTest credential provider tests that can exit, block or crash the process.
 *
 * Arguments: scenario host port root_certs_path
 * Prints one result line per step; the test checks the lines and the exit status.
 *
 * Scenarios:
 * - exit: the provider calls exit(3) during a renewal; the SET it ran for is not sent.
 * - subscribe: the provider runs while subscribe() waits and publishes the message it gets.
 * - subscribe_close: the provider closes its client while subscribe() waits.
 * - callable_destructor: an invokable closes its client; its destructor sends a command on
 *   another client.
 * - exception_destructor: the provider throws an exception whose destructor closes the client.
 * - fatal: a fatal error inside the provider ends the script without a crash.
 */
[$script, $scenario, $host, $port, $certs] = $argv;
$port = (int) $port;

function connect_args(string $host, int $port, string $certs): array
{
    return [
        'addresses' => [['host' => $host, 'port' => $port]],
        'use_tls' => true,
        'advanced_config' => ['tls_config' => ['root_certs' => file_get_contents($certs)]],
    ];
}

function connect_with_provider(string $host, int $port, string $certs, callable $provider): ValkeyGlide
{
    $client = new ValkeyGlide();
    $client->connect(...connect_args($host, $port, $certs), credentials: [
        'username' => 'default',
        'iamConfig' => [
            ValkeyGlide::IAM_CONFIG_CLUSTER_NAME => 'test-cluster',
            ValkeyGlide::IAM_CONFIG_REGION => 'us-east-1',
            ValkeyGlide::IAM_CONFIG_SERVICE => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
            ValkeyGlide::IAM_CONFIG_REFRESH_INTERVAL => 2,
            ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER => $provider,
        ],
    ]);
    return $client;
}

$credentials = ['accessKeyId' => 'provider_access_key', 'secretAccessKey' => 'provider_secret_key'];
$calls = 0;

switch ($scenario) {
    case 'exit':
        $key = 'iam_provider_exit_' . getmypid();
        $client = connect_with_provider($host, $port, $certs, function () use (&$calls, $credentials, $key) {
            if (++$calls === 2) {
                echo "exiting\n";
                exit(3);
            }
            return $credentials;
        });
        // Due after half the refresh interval
        usleep(1200000);
        register_shutdown_function(function () use ($host, $port, $certs, $key) {
            $check = new ValkeyGlide();
            $check->connect(...connect_args($host, $port, $certs));
            $exists = $check->exists($key);
            echo is_int($exists) ? "key exists: $exists\n" : "key check failed\n";
            $check->del($key);
        });
        $client->set($key, 'value');
        echo "continued\n";
        break;

    case 'subscribe':
    case 'subscribe_close':
        $channel = 'iam_provider_channel_' . getmypid();
        $publisher = new ValkeyGlide();
        $publisher->connect(...connect_args($host, $port, $certs));
        $client = null;
        $published = false;
        $client = connect_with_provider(
            $host,
            $port,
            $certs,
            function () use (&$calls, &$client, &$published, $publisher, $channel, $credentials, $scenario) {
                // Call 1 is connect; later calls are renewals. One can come before SUBSCRIBE is
                // sent when connecting is slow, so publish only once the channel has a subscriber
                $calls++;
                if ($scenario === 'subscribe_close') {
                    if ($calls === 2) {
                        $client->close();
                    }
                } elseif ($calls >= 2 && !$published) {
                    $numsub = $publisher->pubsub('numsub', [$channel]);
                    if ((int) end($numsub) > 0) {
                        $published = true;
                        $publisher->publish($channel, 'renewed');
                    }
                }
                return $credentials;
            }
        );
        $messages = [];
        $result = $client->subscribe([$channel], function ($subscriber, $channel, $message) use (&$messages) {
            $messages[] = $message;
            $subscriber->unsubscribe([$channel]);
        });
        echo 'subscribe returned ' . var_export($result, true) . "\n";
        echo 'provider calls: ' . $calls . "\n";
        echo 'messages: ' . implode(',', $messages) . "\n";
        break;

    case 'callable_destructor':
        $other = new ValkeyGlide();
        $other->connect(...connect_args($host, $port, $certs));
        $provider = new class ($credentials, $other) {
            public ?ValkeyGlide $client = null;
            public int $calls = 0;
            public function __construct(private array $credentials, private ValkeyGlide $other)
            {
            }
            public function __invoke(): array
            {
                if (++$this->calls === 2) {
                    $this->client->close();
                }
                return $this->credentials;
            }
            public function __destruct()
            {
                echo 'other client ping: ' . var_export($this->other->ping(), true) . "\n";
            }
        };
        $client = connect_with_provider($host, $port, $certs, $provider);
        $provider->client = $client;
        unset($provider);
        usleep(1200000);
        echo 'set returned ' . var_export($client->set('iam_provider_callable_destructor', 'value'), true) . "\n";
        $other->del('iam_provider_callable_destructor');
        break;

    case 'exception_destructor':
        $client = null;
        $client = connect_with_provider($host, $port, $certs, function () use (&$calls, &$client, $credentials) {
            if (++$calls === 2) {
                throw new class ($client) extends RuntimeException {
                    public function __construct(private ValkeyGlide $client)
                    {
                        parent::__construct('vault unavailable');
                    }
                    public function __destruct()
                    {
                        $this->client->close();
                    }
                };
            }
            return $credentials;
        });
        usleep(1200000);
        echo 'ping returned ' . var_export($client->ping(), true) . "\n";
        echo 'ping after: ' . var_export($client->ping(), true) . "\n";
        break;

    case 'fatal':
        ini_set('memory_limit', '32M');
        $client = connect_with_provider($host, $port, $certs, function () use (&$calls, $credentials) {
            if (++$calls === 2) {
                echo "exhausting memory\n";
                $data = str_repeat('x', 64 * 1024 * 1024);
            }
            return $credentials;
        });
        usleep(1200000);
        $client->ping();
        echo "continued\n";
        break;

    default:
        echo "unknown scenario\n";
        exit(2);
}
echo "done\n";
