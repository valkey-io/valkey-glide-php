<?php

/*
 * Used by the IamAuthTest tests that check which credentials sign the IAM tokens a client sends.
 * Runs in its own process, because the client blocks while it connects.
 *
 * Arguments: server_certificate server_key
 * Serves a TLS endpoint that accepts any command. Prints "PORT <port>" when ready, and
 * "AUTH <token>" for each token a client authenticates with. A "drop" line on stdin closes every
 * connection, printing "DROPPED", so the client reconnects with the token it holds. Exits when
 * stdin closes. Exits with status 77 when TLS is not available.
 */
[$script, $certificate, $key] = $argv;

// Without a php.ini (php -n) a shared OpenSSL is not loaded
if (!extension_loaded('openssl') && function_exists('dl')) {
    @dl('openssl');
}
if (!extension_loaded('openssl')) {
    exit(77);
}

$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key, 'verify_peer' => false]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (!$server) {
    exit(77);
}
echo 'PORT ' . substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n";

function read_command($connection): ?array
{
    $line = fgets($connection);
    if ($line === false || $line === '' || $line[0] !== '*') {
        return null;
    }
    $args = [];
    for ($count = (int) substr($line, 1); $count > 0; $count--) {
        $length = (int) substr((string) fgets($connection), 1);
        $args[] = substr((string) fread($connection, $length + 2), 0, $length);
    }
    return $args;
}

function reply($connection, string $command): void
{
    if ($command === 'HELLO') {
        fwrite($connection, "%2\r\n+server\r\n+valkey\r\n+proto\r\n:3\r\n");
    } elseif ($command === 'PING') {
        fwrite($connection, "+PONG\r\n");
    } elseif ($command === 'INFO') {
        $info = "role:master\r\nconnected_slaves:0\r\n";
        fwrite($connection, '$' . strlen($info) . "\r\n$info\r\n");
    } else {
        fwrite($connection, "+OK\r\n");
    }
}

$connections = [];
// A client that goes away without closing stdin must not leave this process running
$deadline = time() + 120;
while (time() < $deadline) {
    $read = array_merge([$server, STDIN], $connections);
    $write = $except = null;
    if (!stream_select($read, $write, $except, 0, 200000)) {
        continue;
    }
    foreach ($read as $stream) {
        if ($stream === STDIN) {
            $line = fgets(STDIN);
            if ($line === false) {
                exit(0);
            }
            if (trim($line) === 'drop') {
                foreach ($connections as $id => $connection) {
                    fclose($connection);
                    unset($connections[$id]);
                }
                echo "DROPPED\n";
            }
        } elseif ($stream === $server) {
            $connection = @stream_socket_accept($server, 2);
            if ($connection) {
                $connections[(int) $connection] = $connection;
            }
        } else {
            stream_set_timeout($stream, 2);
            $args = read_command($stream);
            if ($args === null) {
                fclose($stream);
                unset($connections[(int) $stream]);
                continue;
            }
            $command = strtoupper($args[0]);
            // AUTH [username] token, or HELLO version AUTH username token
            if ($command === 'AUTH' || ($command === 'HELLO' && strtoupper($args[2] ?? '') === 'AUTH')) {
                echo 'AUTH ' . end($args) . "\n";
            }
            reply($stream, $command);
        }
    }
}
