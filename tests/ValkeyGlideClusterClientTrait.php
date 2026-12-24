<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

/**
 * Shared ValkeyGlideCluster client construction for cluster test suites.
 *
 * Cluster suites do not share a single base class (ValkeyGlideClusterTest extends
 * ValkeyGlideTest, ValkeyGlideClusterBatchTest extends ValkeyGlideBatchTest), so
 * the factory lives in a trait rather than in ValkeyGlideClusterBaseTest.
 */
trait ValkeyGlideClusterClientTrait
{
    /* From ValkeyGlideBaseTest */
    abstract protected function localServerPids(array $pids): ?array;

    /* Process ids of the cluster primaries by port, or null unless ps shows each as a server
     * process on this host listening on that port */
    protected function localPrimaryPids(): ?array
    {
        if (!function_exists('exec')) {
            return null;
        }
        $pids = [];
        foreach ($this->valkey_glide->info('allPrimaries', 'server') as $node) {
            if (isset($node['process_id'])) {
                $pids[(int) $node['tcp_port']] = (int) $node['process_id'];
            }
        }
        return $this->localServerPids($pids);
    }

    /**
     * Get cluster seed addresses.
     *
     * Reads a comma-separated list from the VALKEY_CLUSTER_SEEDS env var
     * ("host:port" or bare "port" entries), falling back to the configured
     * host and cluster port.
     *
     * @return array<int, array{host: string, port: int}>
     */
    protected function getClusterAddresses(): array
    {
        $addresses = [];
        $envSeeds = getenv('VALKEY_CLUSTER_SEEDS');
        if (!empty($envSeeds)) {
            foreach (explode(',', $envSeeds) as $seed) {
                $seed = trim($seed);
                if ($seed === '') {
                    continue;
                }
                $sep = strrpos($seed, ':');
                if ($sep !== false) {
                    $addresses[] = [
                        'host' => trim(substr($seed, 0, $sep), '[]'),
                        'port' => (int) substr($seed, $sep + 1),
                    ];
                } else {
                    $addresses[] = ['host' => $this->getHost(), 'port' => (int) $seed];
                }
            }
        }
        if (empty($addresses)) {
            $addresses = [['host' => $this->getHost(), 'port' => $this->getPort()]];
        }
        return $addresses;
    }

    /* As plaintextAddresses(), for a cluster client */
    protected function plaintextClusterAddresses(): array
    {
        if ($this->getTLS() || $this->getAuth()) {
            return [['host' => $this->getHost(), 'port' => self::CLUSTER_PORT]];
        }
        return $this->getClusterAddresses();
    }

    protected function reachableClusterAddress(): array
    {
        $addresses = $this->getClusterAddresses();
        foreach ($addresses as $address) {
            /* fsockopen() takes an IPv6 host only in brackets */
            $host = str_contains($address['host'], ':') ? "[{$address['host']}]" : $address['host'];
            $fp = @fsockopen($host, $address['port'], $errno, $errstr, 0.5);
            if ($fp) {
                fclose($fp);
                return $address;
            }
        }
        return $addresses[0];
    }

    /**
     * Create a ValkeyGlideCluster client, retrying transient connection failures.
     *
     * @param int|null $databaseId Database to select, or null to not send one.
     */
    protected function newClusterInstance(?int $databaseId = null): ValkeyGlideCluster
    {
        $addresses = $this->getClusterAddresses();
        $options = [
            'addresses' => $addresses,
            'use_tls' => (bool) ($this->getTLS() ?? false),
            'credentials' => $this->fixtureCredentials(),
            'read_from' => ValkeyGlide::READ_FROM_PRIMARY,
            'request_timeout' => 10000,
            'advanced_config' => ['connection_timeout' => self::CONNECTION_TIMEOUT_MS] + ($this->fixtureTlsConfig() ?? []),
        ];
        if ($databaseId !== null) {
            $options['database_id'] = $databaseId;
        }

        $attempts = 3;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return new ValkeyGlideCluster(...$options);
            } catch (Exception $ex) {
                if ($attempt === $attempts) {
                    TestSuite::errorMessage("Fatal error: %s\n", $ex->getMessage());
                    TestSuite::errorMessage("Seeds: %s\n", json_encode($addresses));
                    exit(1);
                }
                echo "Warning: Cluster client connection attempt $attempt failed ({$ex->getMessage()}), " .
                    "retrying in 500ms...\n";
                usleep(500000);
            }
        }
    }
}
