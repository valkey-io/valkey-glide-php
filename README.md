# Welcome to Valkey GLIDE PHP

GLIDE is the official open-source Valkey client library, proudly part of the Valkey organization. Our mission is to make your experience with Valkey and Redis OSS seamless and enjoyable. Whether you're a seasoned developer or just starting out, Valkey GLIDE is here to support you every step of the way.

**`valkey-glide-php`** is the PHP binding for Valkey GLIDE. It brings the power and flexibility of the Valkey GLIDE core to the PHP ecosystem, with a familiar and convenient interface based on the popular [PHPRedis](https://github.com/phpredis/phpredis) API. By providing a drop-in replacement client for PHPRedis, this client offers an easy migration path and minimal learning curve—while adding the features of Valkey GLIDE.

## Why Choose Valkey GLIDE?

- **Community and Open Source**: Join our vibrant community and contribute to the project. We are always here to respond, and the client is for the community.
- **Reliability**: Built with best practices learned from over a decade of operating Redis OSS-compatible services.
- **Performance**: Optimized for high performance and low latency.
- **High Availability**: Designed to ensure your applications are always up and running.
- **Cross-Language Support**: Implemented using a core driver framework written in Rust, with language-specific extensions to ensure consistency and reduce complexity.
- **Stability and Fault Tolerance**: We brought our years of experience to create a bulletproof client.
- **Backed and Supported by AWS and GCP**: Ensuring robust support and continuous improvement of the project.

## Key Features

- **[Cluster-Aware MGET/MSET/DEL/FLUSHALL](https://github.com/valkey-io/valkey-glide/wiki/General-Concepts#multi-slot-command-handling:~:text=Multi%2DSlot%20Command%20Execution,JSON.MGET)** – Execute multi-key commands across cluster slots without manual key grouping.
- **[Cluster Scan](https://github.com/valkey-io/valkey-glide/wiki/General-Concepts#cluster-scan)** – Unified key iteration across shards using a consistent, high-level API for cluster environments.

## Supported Engine Versions

Valkey GLIDE is API-compatible with the following engine versions:

| Engine Type           |  6.2  |  7.0  |   7.1  |  7.2  |  8.0  |  8.1  |  9.0  |
|-----------------------|-------|-------|--------|-------|-------|-------|-------|
| Valkey                |   -   |   -   |   -    |   V   |   V   |   V   |   V   |
| Redis                 |   V   |   V   |   V    |   V   |   -   |   -   |   -   |

## Getting Started - PHP Wrapper

### System Requirements

The release of Valkey GLIDE was tested on the following platforms:

Linux:

- Ubuntu 24.04 (x86_64/amd64 and arm64/aarch64)

Alpine Linux:

- Alpine 3.19+ (x86_64/amd64 and arm64/aarch64) — uses musl libc

macOS:

- macOS 14.7 (Apple silicon/aarch_64)

### PHP Supported Versions

| PHP Version |
|-------------|
| 8.2         |
| 8.3         |
| 8.4         |
| 8.5         |
| 8.6         |

### Installation and Setup

#### Prerequisites

Before installing Valkey GLIDE PHP extension, ensure you have the following dependencies:

- PHP development headers (`php-dev` or `php-devel`)
- Build tools (`gcc`, `make`, `autotools`)
- Git
- pkg-config
- python3
- protoc (protobuf compiler) >= v3.20.0
- protobuf-c library and compiler (`libprotobuf-c-dev`, `protobuf-c-compiler`)
- libffi development headers (`libffi-dev`)
- openssl and openssl-dev
- rustup (Rust toolchain)
- cbindgen (`cargo install cbindgen`)
- php-bcmath (Protobuf PHP dependency, needed only for testing)

#### Installing Dependencies

**Ubuntu/Debian:**

```bash
sudo apt update -y
sudo apt install -y php-dev php-cli git gcc make autotools-dev pkg-config openssl libssl-dev unzip php-bcmath python3 libprotobuf-c-dev protobuf-c-compiler libffi-dev
# Install rust
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
# Install cbindgen
cargo install cbindgen
```

**CentOS/RHEL:**

```bash
sudo yum update -y
sudo yum install -y php-devel php-cli git gcc make pkgconfig openssl openssl-devel unzip php-bcmath python3 protobuf-c-devel protobuf-c-compiler libffi-devel
# Install rust
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
# Install cbindgen
cargo install cbindgen
```

**macOS:**

```bash
brew update
brew install php git gcc make pkgconfig protobuf openssl
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
```

**Alpine Linux:**

```bash
apk update
apk add php83-dev php83-cli git gcc g++ make autoconf automake pkgconfig \
  openssl-dev libffi-dev protobuf-c-dev protobuf-dev cmake perl \
  linux-headers python3 bash curl tar
# Install rust
curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | sh
source "$HOME/.cargo/env"
```

#### Installing protobuf compiler

**For macOS:**

```bash
brew install protobuf
brew install protobuf-c
# Verify installation
protoc --version
```

**For Linux:**

```bash
PB_REL="https://github.com/protocolbuffers/protobuf/releases"
curl -LO $PB_REL/download/v3.20.3/protoc-3.20.3-linux-x86_64.zip
unzip protoc-3.20.3-linux-x86_64.zip -d $HOME/.local
export PATH="$PATH:$HOME/.local/bin"
# Verify installation (minimum version 3.20.0 required)
protoc --version
```

### Installing from Packagist

You can use pie to install the extension from the Packagist repository.
See: <https://packagist.org/packages/valkey-io/valkey-glide-php>

Before starting this step, make sure you've installed all dependencies above.

Additionally, you will need to install the pie tool.

On Linux, you can download pie with curl. eg:

```bash
curl -L https://github.com/php/pie/releases/latest/download/pie.phar -o pie
chmod +x pie
sudo mv pie /usr/local/bin/pie
export PATH="$PATH:/usr/local/bin"
```

On MacOS, install with Homebrew:

```bash
brew install pie
```

To install the Valkey Glide extension, simply use the pie command:

```bash
# VERSION can be set to any release tag or branch at https://github.com/valkey-io/valkey-glide-php.git
export VERSION=1.0.0
pie install valkey-io/valkey-glide-php:$VERSION
```

### Installing from PECL

You can install the extension using PECL from GitHub releases:

```bash
# Download the package
curl -L https://github.com/valkey-io/valkey-glide-php/releases/download/v1.0.0/valkey_glide-1.0.0.tgz -o valkey_glide-1.0.0.tgz

# Install with PECL
pecl install valkey_glide-1.0.0.tgz
```

After installation, add the extension to your php.ini:

```ini
extension=valkey_glide
```

Verify the installation:

```bash
php -m | grep valkey_glide
php -r "if (extension_loaded('valkey_glide')) echo 'SUCCESS: Extension loaded!'; else echo 'ERROR: Extension not loaded';"
```

#### Building and Installing the Extension from source

1. Clone the repository:

    ```bash
    git clone --recurse-submodules https://github.com/valkey-io/valkey-glide-php.git
    cd valkey-glide-php
    ```

2. Initialize submodules (if not cloned with --recurse-submodules):

    ```bash
    git submodule update --init --recursive
    ```

3. Build the FFI library (required dependency):

    ```bash
    python3 utils/patch_proto_and_rust.py
    cd valkey-glide/ffi
    cargo build --release --locked
    cd ../../
    ```

4. Build the extension:

    ```bash
    phpize
    ./configure --enable-valkey-glide
    make build-modules-pre
    make install
    ```

5. Enable the extension by adding it to your `php.ini` file:

    ```ini
    extension=valkey_glide
    ```

6. Generate PHP protobuf classes used for testing purposes:

   ```bash
   protoc --proto_path=./valkey-glide/glide-core/src/protobuf --php_out=./tests/ ./valkey-glide/glide-core/src/protobuf/connection_request.proto
   ```

7. Install PHP dependencies with composer:

   ```bash
   composer install --no-interaction --prefer-dist --optimize-autoloader
   ```

8. Execute the tests:

    ```bash
    make test
    ```

## Basic Examples

### Standalone Valkey

```php
// Create ValkeyGlide client
$client = new ValkeyGlide();
$client->connect(addresses: [['host' => 'localhost', 'port' => 6379]]);

// Basic operations
$setResult = $client->set('foo', 'bar');
echo "SET result: " . $setResult . "\n";

$getValue = $client->get('foo');
echo "GET result: " . $getValue . "\n";

$pingResult = $client->ping();
echo "PING result: " . $pingResult . "\n";

// Close the connection
$client->close();
```

### PHPRedis-Compatible Class Names

For easier migration from PHPRedis, you can use PHPRedis-compatible class names:

**Standalone:**

```php
// Register PHPRedis compatibility aliases
ValkeyGlide::registerPHPRedisAliases();

// Now you can use Redis instead of ValkeyGlide
$client = new Redis();
$client->connect(addresses: [['host' => 'localhost', 'port' => 6379]]);

$client->set('foo', 'bar');
$value = $client->get('foo');

// Exceptions are also aliased
try {
    // Operations that may fail
} catch (RedisException $e) {
    echo "Caught RedisException: " . $e->getMessage() . "\n";
}

$client->close();
```

**Cluster:**

```php
// Register PHPRedis compatibility aliases
ValkeyGlide::registerPHPRedisAliases();

// Now you can use RedisCluster instead of ValkeyGlideCluster
$cluster = new RedisCluster(
    addresses: [
        ['host' => 'localhost', 'port' => 7001],
        ['host' => 'localhost', 'port' => 7002]
    ]
);

$cluster->set('foo', 'bar');
$value = $cluster->get('foo');

$cluster->close();
```

**Requirements:**

- PHP 8.3 or higher (required for `class_alias()` support with internal classes)

**Laravel:** Laravel's PhpRedis connection treats the client as serializing values when
`Redis::OPT_SERIALIZER` is defined and `getOption(Redis::OPT_SERIALIZER)` isn't the int
`Redis::SERIALIZER_NONE`. In 1.x, GLIDE doesn't define `OPT_SERIALIZER`, so with
`registerPHPRedisAliases()` alone nothing changes. If the PHPRedis extension is also loaded,
`Redis::OPT_SERIALIZER` is defined, and GLIDE's `getOption(1)` returns the deprecated
`OPT_REPLY_LITERAL` bool, so Laravel stores arrays as `"Array"`. Turn on the GLIDE-only
`OPT_REPORT_SERIALIZER` on each client to make `getOption(1)` return `0`:

```php
$client->setOption(ValkeyGlide::OPT_REPORT_SERIALIZER, true);
```

### With IAM Authentication for AWS ElastiCache

```php
// Create ValkeyGlide client with IAM authentication.
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'my-cluster.xxxxx.use1.cache.amazonaws.com', 'port' => 6379]],
    use_tls: true,  // REQUIRED for IAM authentication
    credentials: [
        'username' => 'my-iam-user',  // REQUIRED for IAM
        'iamConfig' => [
            ValkeyGlide::IAM_CONFIG_CLUSTER_NAME => 'my-cluster',
            ValkeyGlide::IAM_CONFIG_REGION => 'us-east-1',
            ValkeyGlide::IAM_CONFIG_SERVICE => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
            ValkeyGlide::IAM_CONFIG_REFRESH_INTERVAL => 300  // Optional, defaults to 300 seconds
        ]
    ]
);

// Use the client normally - IAM tokens are managed automatically
$client->set('key', 'value');
$value = $client->get('key');
echo "Value: " . $value . "\n";

$client->close();
```

To get AWS credentials from your own source (for example HashiCorp Vault or a custom STS
assume-role flow) instead of the default AWS credential chain, set a credential provider:

```php
$client->connect(
    addresses: [['host' => 'my-cluster.xxxxx.use1.cache.amazonaws.com', 'port' => 6379]],
    use_tls: true,
    credentials: [
        'username' => 'my-iam-user',
        'iamConfig' => [
            ValkeyGlide::IAM_CONFIG_CLUSTER_NAME => 'my-cluster',
            ValkeyGlide::IAM_CONFIG_REGION => 'us-east-1',
            ValkeyGlide::IAM_CONFIG_SERVICE => ValkeyGlide::IAM_SERVICE_ELASTICACHE,
            ValkeyGlide::IAM_CONFIG_CREDENTIAL_PROVIDER => fn () => [
                'accessKeyId' => $vault->accessKeyId(),         // required
                'secretAccessKey' => $vault->secretAccessKey(), // required
                'sessionToken' => $vault->sessionToken(),       // optional
                'expiresAt' => $vault->expiresAtMillis(),       // optional, Unix epoch ms; null for no expiry
            ],
        ]
    ]
);
```

The provider runs on connect, before a command once half the refresh interval has passed (or
when the credentials expire within one interval), while `subscribe()`, `psubscribe()` or
`ssubscribe()` waits for messages, and in `refreshIamToken()`. PHP code can only run in your
script, so the provider is not called while the script is otherwise idle: the client signs new
tokens with the last credentials until they expire. Each renewal also signs a new token at
once, so a reconnect after the script resumes uses the new credentials. If a renewal before a
command fails, the previous credentials stay, a warning is logged, and the next attempt waits
2 seconds after the first failure and twice as long after each further failure in a row, up to
30 seconds. Inside the provider, `multi()`, `pipeline()` and `setOption(OPT_SLAVE_FAILOVER)`
are refused. A client with a credential provider is never persistent, cannot use
`address_resolver` and cannot be used with `ValkeyGlideMonitor`.

### With TLS

```php
// Create ValkeyGlide client with TLS configuration
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'localhost', 'port' => 6379]],
    use_tls: true,
    advanced_config: ['tls_config' => ['root_certs' => $root_certs_data]]
);

// Create ValkeyGlide client with TLS stream context
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'localhost', 'port' => 6379]],
    context: stream_context_create(['ssl' => 'ca-cert.pem'])   
)
```

### With Mutual TLS (mTLS)

```php
// Create ValkeyGlide client with mutual TLS (client certificate authentication).
// Both a client certificate and a client key are required for mTLS.
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'localhost', 'port' => 6379]],
    use_tls: true,  // REQUIRED for mTLS
    advanced_config: [
        'tls_config' => [
            'root_certs'  => file_get_contents('ca-cert.pem'),      // PEM CA certificate(s)
            'client_cert' => file_get_contents('client-cert.pem'),  // PEM client certificate bytes
            'client_key'  => file_get_contents('client-key.pem'),   // PEM client private key bytes
        ]
    ]
);

$client->set('key', 'value');
$client->close();
```

Alternatively, use path-based mTLS by providing file paths instead of inline bytes.
With path-based mTLS the core reads the files and periodically reloads them, so a rotated
certificate is adopted on the next reconnect. Byte-based and path-based mTLS are mutually
exclusive — provide one mode or the other, and each requires both of its fields:

```php
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'localhost', 'port' => 6379]],
    use_tls: true,
    advanced_config: [
        'tls_config' => [
            'root_certs'       => file_get_contents('ca-cert.pem'),
            'client_cert_path' => 'client-cert.pem',  // Path to PEM client certificate file
            'client_key_path'  => 'client-key.pem',   // Path to PEM client private key file
            // Optional: override the automatic reload cadence (path-based mTLS only).
            'cert_reload_interval_seconds' => 300,
        ]
    ]
);

$client->set('key', 'value');
$client->close();
```

> **Note:** mTLS is only supported through the `advanced_config['tls_config']` path shown above.
> Client certificates/keys supplied via a stream context (`context: stream_context_create([...])`)
> are not used for mutual TLS.

### Node Discovery Mode (Standalone)

For standalone clients, `node_discovery_mode` controls how the client discovers node roles and topology. It is only applicable to standalone clients (`ValkeyGlide`).

- `ValkeyGlide::NODE_DISCOVERY_MODE_STANDARD` (default): Verifies node roles via `INFO REPLICATION` and uses only the provided addresses.
- `ValkeyGlide::NODE_DISCOVERY_MODE_STATIC`: Skips role detection. Trusts the provided addresses as-is (the first address is treated as the primary). Enables connectivity through proxies (e.g., Envoy, HAProxy) that do not support `INFO`. Do not set `client_name` when using this mode with a proxy.
- `ValkeyGlide::NODE_DISCOVERY_MODE_DISCOVER_ALL`: Auto-discovers the full topology (primary + all replicas) from any single starting node (primary or replica).

```php
// STATIC: trust provided addresses, skip role detection (e.g., behind a proxy)
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'proxy-host', 'port' => 6379]],
    node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_STATIC
);

// DISCOVER_ALL: discover the full topology from any single node
$client = new ValkeyGlide();
$client->connect(
    addresses: [['host' => 'localhost', 'port' => 6379]],
    node_discovery_mode: ValkeyGlide::NODE_DISCOVERY_MODE_DISCOVER_ALL
);
```

### Cluster Valkey

```php
// Create cluster client configuration
$addresses = [
    ['host' => 'localhost', 'port' => 7001],
    ['host' => 'localhost', 'port' => 7002],
    ['host' => 'localhost', 'port' => 7003]
];

// Create ValkeyGlideCluster client with multi-database support (Valkey 9.0+)
$client = new ValkeyGlideCluster(
    addresses: $addresses,
    read_from: ValkeyGlide::READ_FROM_PREFER_REPLICA, 
    database_id: 1 // Requires Valkey 9.0+ with cluster-databases > 1
);

// Basic operations
$setResult = $client->set('foo', 'bar');
echo "SET result: " . $setResult . "\n";

$getValue = $client->get('foo');
echo "GET result: " . $getValue . "\n";

$pingResult = $client->ping();
echo "PING result: " . $pingResult . "\n";

// Close the connection
$client->close();
```

### Spreading Search Queries Across Shards (Cluster)

By default `ftSearch()` and `ftAggregate()` go to the slot of the index name. With `search_coordinator: true`, a cluster client sends them (without `WITHCURSOR`) to a random slot, and to a random shard where `read_from` picks the node, so queries spread across shards. `rawcommand()` keeps the route the caller gives it, so `FT.SEARCH` and `FT.AGGREGATE` sent through it are not spread. The valkey-search coordinator must be enabled on every shard; a shard without it fails the query with an `Index not found` error. The option has no effect on a standalone client.

```php
$client = new ValkeyGlideCluster(
    addresses: [['host' => 'localhost', 'port' => 7001]],
    search_coordinator: true
);
```

### Requests During Cluster Recovery

While a cluster connection recovers (a reconnect or a slot refresh), the core buffers incoming requests and retries them once recovery completes. `recovery_requests_queue_size` caps how many it buffers; requests beyond the cap fail immediately with `Connection in recovery`. Leave it unset (`null`) for the core default of 1000, or set it to `0` to disable the queue so requests fail fast during recovery instead of waiting up to the request timeout. A PHP client sends one request at a time, so `0` is the setting that changes behaviour. When the core falls back to reconnecting to the initial nodes, requests fail fast whatever this setting is, and requests already buffered fail too. Valid values are 0 to 4294967294; the option exists on `ValkeyGlideCluster` only.

```php
$client = new ValkeyGlideCluster(
    addresses: [['host' => 'localhost', 'port' => 7001]],
    recovery_requests_queue_size: 0 // fail fast during cluster recovery
);
```

### Timeouts

| Timeout | Default | Set with |
| --- | --- | --- |
| Connection: how long to wait for a connection, including the TLS handshake | 2 s | `advanced_config: ['connection_timeout' => ms]`, or `ValkeyGlideCluster`'s PHPRedis-style `$timeout` in seconds |
| Request: how long to wait for a command's response | 5 s | `request_timeout: ms`, `ValkeyGlideCluster`'s PHPRedis-style `$read_timeout` in seconds, or `ValkeyGlide::connect()`'s PHPRedis-style `$timeout` in seconds |

A connection that takes longer fails with an error such as `connection attempt timed out`. Raise the connection timeout for a slow network or a busy host, or lower it to fail faster when a server is down:

```php
$cluster = new ValkeyGlideCluster(
    addresses: [['host' => 'localhost', 'port' => 7001]],
    advanced_config: ['connection_timeout' => 5000] // 5 s
);
```

### Persistent Clients (PHP-FPM)

By default a client is closed at the end of the request. In PHP-FPM and other long-lived worker processes, a persistent client stays open and later requests in the same process reuse it, instead of connecting (and, for clusters, discovering the topology) on every request.

```php
$client = new ValkeyGlide();
$client->connect(addresses: [['host' => 'localhost', 'port' => 6379]], persistent_id: 'app');
// or, as in PHPRedis: $client->pconnect('localhost', 6379);

$cluster = new ValkeyGlideCluster(addresses: [['host' => 'localhost', 'port' => 7001]], persistent: true);
```

`pconnect()` without a `persistent_id` keys the client by configuration alone: `pconnect()` calls with identical configuration share a client, and calls with different configuration do not.

A kept client is reused only by a request that uses the same configuration (and, for `ValkeyGlide`, the same `persistent_id`):

- One object uses it at a time; another object with the same configuration in the same request gets its own client.
- After `select()`, the configured database is selected again at the end of the request. A client with a `client_side_cache` is closed instead, since its cache may hold the other database's values. A `WATCH` still active at the end of the request is cleared with `UNWATCH`. If either fails, the client is closed instead of kept.
- The `client_side_cache` `cache_id` is not part of the configuration: a client is reused with the cache it was created with (see `ClientSideCache`). A client whose cache ID was also used in the same request by a client with another configuration (one `ClientSideCache` instance passed to clients with different credentials or databases, for example; any other difference in the connection settings counts too), or by a client that changed its database or user (`select()`, `reset()`, or `SELECT`, `AUTH`, `HELLO`, `RESET` through `rawCommand()`), is closed instead of kept, since they share one cache. In a thread-safe (ZTS) build this is only checked between clients of the same thread: don't pass one `ClientSideCache`, or a fixed `cache_id`, to clients with different credentials or databases.
- The client is closed, not kept, after the request changes other connection state: `reset()`, `client('SETNAME', ...)` and other `CLIENT` subcommands that change the connection, `subscribe()`/`psubscribe()`/`ssubscribe()`, `updateConnectionPassword()`, or `SELECT`, `AUTH`, `HELLO`, `MULTI`, `WATCH` and similar commands sent through `rawCommand()`.
- `close()` closes it.
- It is never reused or closed by a process other than the one that created it (`fork()`).
- It is not kept when an `address_resolver` is configured.
- Its read routing is fixed when it is created: on a persistent client, `setOption(ValkeyGlideCluster::OPT_SLAVE_FAILOVER, ...)` fails (returns false, see `getLastError()`) unless the mode matches the routing it already has (with an AZ-affinity `read_from`, it always fails). Set read routing with the constructor's `read_from` instead, which is also part of the configuration that decides whether a kept client is reused.

The ini setting `valkey_glide.max_persistent_clients` (default `32`) limits how many clients each process keeps (each thread, in a thread-safe (ZTS) build such as FrankenPHP: four threads can keep up to 4 × 32 clients). When it is reached, the least recently used client that no object is using is closed to make room (for example after a password rotation, the client with the old password); if all kept clients are in use, the new client is closed at the end of the request as usual. `0` disables persistent clients.

`getStatistics()` reports how persistent clients are used in the current process (thread, in a ZTS build): `persistent_clients_kept` is the number kept now; `persistent_clients_created`, `persistent_clients_reused` and `persistent_clients_busy` (a kept client was busy, so a client that is not kept was used instead) count how requests got their client; `persistent_clients_not_kept` and `persistent_clients_evicted` count the effects of `valkey_glide.max_persistent_clients`; and `persistent_clients_closed`, `persistent_clients_discarded_state`, `persistent_clients_discarded_restore` and `persistent_clients_discarded_fork` count kept clients closed by `close()`, after a connection-state change, after a failed `UNWATCH` or database restore, and after `fork()`. Read them at the end of a request, or log them periodically per worker, to see why requests open new connections.

## Building & Testing

Development instructions for local building & testing the package are in the [DEVELOPER.md](DEVELOPER.md) file.

## Contributing

GitHub is a platform for collaborative coding. If you're interested in writing code, we encourage you to contribute by submitting pull requests from forked copies of this repository. Additionally, please consider creating GitHub issues for reporting bugs and suggesting new features. Feel free to comment on issues that interest. For more info see [Contributing](./CONTRIBUTING.md).

All contributions are automatically validated through our CI pipeline, ensuring:

- Code style compliance
- All tests passing across supported PHP versions
- Memory leak detection and performance benchmarks

## Get Involved

We invite you to join our open-source community and contribute to Valkey GLIDE. Whether it's reporting bugs, suggesting new features, or submitting pull requests, your contributions are highly valued. Check out our [Contributing Guidelines](./CONTRIBUTING.md) to get started.

If you have any questions or need assistance, don't hesitate to reach out. Open a GitHub issue, and our community and contributors will be happy to help you.

## Community Support and Feedback

We encourage you to join our community to support, share feedback, and ask questions. You can approach us for anything on our Valkey Slack: [Join Valkey Slack](https://join.slack.com/t/valkey-oss-developer/shared_invite/zt-2nxs51chx-EB9hu9Qdch3GMfRcztTSkQ).

## License

- [Apache License 2.0](./LICENSE)
