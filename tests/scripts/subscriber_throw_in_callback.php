<?php

/** Copyright Valkey GLIDE Project Contributors - SPDX Identifier: Apache-2.0 */

// Subscriber script for testPubSubCallbackExceptionEndsSubscribe
// Args: host, port, channel, sync_file, result_file

$host = $argv[1];
$port = (int)$argv[2];
$channel = $argv[3];
$sync_file = $argv[4];
$result_file = $argv[5];
$error_file = $result_file . '.error';

try {
    $subscriber = new ValkeyGlide();
    $subscriber->connect(addresses: [['host' => $host, 'port' => $port]]);
    file_put_contents($sync_file, 'ready');

    try {
        $subscriber->subscribe([$channel], function ($client, $ch, $msg) {
            throw new RuntimeException('thrown by the callback');
        });
        $result = 'returned without the exception';
    } catch (RuntimeException $e) {
        // subscribe() hung here before the exception ended its loop
        $result = 'caught: ' . $e->getMessage();
    }

    // The client is usable after subscribe() ended this way, and unsubscribed
    $result .= $subscriber->ping() === true ? ', ping ok' : ', ping failed';
    $counts = $subscriber->pubsub('numsub', [$channel]);
    $result .= ', subscribers ' . (array_is_list($counts) ? $counts[1] : $counts[$channel]);
    $result .= $subscriber->close() ? ', closed' : ', close failed';
    file_put_contents($result_file, $result);
} catch (Throwable $e) {
    file_put_contents($error_file, $e->getMessage() . "\n" . $e->getTraceAsString());
    file_put_contents($sync_file, 'error');
}
