<?php

/*
* --------------------------------------------------------------------
*                   The PHP License, version 3.01
* Copyright (c) 1999 - 2010 The PHP Group. All rights reserved.
* --------------------------------------------------------------------
*
* Redistribution and use in source and binary forms, with or without
* modification, is permitted provided that the following conditions
* are met:
*
*   1. Redistributions of source code must retain the above copyright
*      notice, this list of conditions and the following disclaimer.
*
*  2. Redistributions in binary form must reproduce the above copyright
*      notice, this list of conditions and the following disclaimer in
*      the documentation and/or other materials provided with the
*      distribution.
*
*   3. The name "PHP" must not be used to endorse or promote products
*      derived from this software without prior written permission. For
*      written permission, please contact group@php.net.
*
*   4. Products derived from this software may not be called "PHP", nor
*      may "PHP" appear in their name, without prior written permission
*      from group@php.net.  You may indicate that your software works in
*      conjunction with PHP by saying "Foo for PHP" instead of calling
*      it "PHP Foo" or "phpfoo"
*
*   5. The PHP Group may publish revised and/or new versions of the
*      license from time to time. Each version will be given a
*      distinguishing version number.
*      Once covered code has been published under a particular version
*      of the license, you may always continue to use it under the terms
*      of that version. You may also choose to use such covered code
*      under the terms of any subsequent version of the license
*      published by the PHP Group. No one other than the PHP Group has
*      the right to modify the terms applicable to covered code created
*      under this License.
*
*   6. Redistributions of any form whatsoever must retain the following
*      acknowledgment:
*      "This product includes PHP software, freely available from
*      <http://www.php.net/software/>".
*
* THIS SOFTWARE IS PROVIDED BY THE PHP DEVELOPMENT TEAM ``AS IS'' AND
* ANY EXPRESSED OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO,
* THE IMPLIED WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A
* PARTICULAR PURPOSE ARE DISCLAIMED.  IN NO EVENT SHALL THE PHP
* DEVELOPMENT TEAM OR ITS CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
* INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
* (INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR
* SERVICES; LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION)
* HOWEVER CAUSED AND ON ANY THEORY OF LIABILITY, WHETHER IN CONTRACT,
* STRICT LIABILITY, OR TORT (INCLUDING NEGLIGENCE OR OTHERWISE)
* ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE, EVEN IF ADVISED
* OF THE POSSIBILITY OF SUCH DAMAGE.
*
* --------------------------------------------------------------------
*
* This software consists of voluntary contributions made by many
* individuals on behalf of the PHP Group.
*
* The PHP Group can be contacted via Email at group@php.net.
*
* For more information on the PHP Group and the PHP project,
* please see <http://www.php.net>.
*
* PHP includes the Zend Engine, freely available at
* <http://www.zend.com>.
*/


// Subscriber script for testPubSubCloseInCallback
// Args: host, port, channel, sync_file, result_file [, mode]
// Modes: 'reconnect' (default); 'at-once': the callback closes the subscriber and another client,
// and both connections must be gone while subscribe() still runs; 'nested': a subscription is
// started while a method converts its arguments, and its callback closes that method's client

$host = $argv[1];
$port = (int)$argv[2];
$channel = $argv[3];
$sync_file = $argv[4];
$result_file = $argv[5];
$mode = $argv[6] ?? 'reconnect';
$error_file = $result_file . '.error';
$addresses = [['host' => $host, 'port' => $port]];

function connectClient(array $addresses, ?string $name = null): ValkeyGlide
{
    $client = new ValkeyGlide();
    $client->connect(addresses: $addresses, client_name: $name, advanced_config: ['connection_timeout' => 2000]);
    return $client;
}

try {
    if ($mode === 'at-once') {
        $name = 'close-at-once-' . uniqid();
        $subscriber = connectClient($addresses);
        $other = connectClient($addresses, $name);
        $admin = connectClient($addresses);
        file_put_contents($sync_file, 'ready');

        $listed = fn () => str_contains($admin->rawcommand('CLIENT', 'LIST'), "name=$name ");
        $subscribers = fn () => $admin->pubsub('numsub', [$channel])[1] ?? -1;
        // The server may take a moment to drop a connection, but not until subscribe() returns
        $waitFor = function (callable $done) {
            for ($i = 0; $i < 40 && !$done(); $i++) {
                usleep(50000);
            }
            return $done();
        };
        $result = 'callback not called';
        $subscriber->subscribe([$channel], function ($client) use ($other, $listed, $subscribers, $waitFor, &$result) {
            $before = $listed() && $subscribers() === 1;
            $other->close();
            $client->close();
            $gone = $waitFor(fn () => !$listed()) && $waitFor(fn () => $subscribers() === 0);
            $result = $before && $gone ? 'closed at once' : "before=$before gone=$gone";
        });
        file_put_contents($result_file, $result);
        return;
    }
    if ($mode === 'nested') {
        $outer = connectClient($addresses);
        $inner = connectClient($addresses);
        $key = new class ($inner, $outer, $channel, $sync_file) {
            public function __construct(private $inner, private $outer, private $channel, private $sync)
            {
            }

            public function __toString(): string
            {
                file_put_contents($this->sync, 'ready');
                $this->inner->subscribe([$this->channel], function ($client) {
                    $this->outer->close();
                    $client->unsubscribe([$this->channel]);
                });
                return 'nested_conversion_key';
            }
        };
        try {
            $outer->mget([$key]);
            $result = 'mget() did not throw';
        } catch (ValkeyGlideException $e) {
            $result = $e->getMessage() === 'Client is closed' ? 'finished' : $e->getMessage();
        }
        file_put_contents($result_file, $result);
        return;
    }
    $subscriber = new ValkeyGlide();
    $subscriber->connect(addresses: [['host' => $host, 'port' => $port]]);
    file_put_contents($sync_file, 'ready');

    $pinged = false;
    $subscriber->subscribe([$channel], function ($client, $ch, $msg) use ($host, $port, &$pinged) {
        $client->close();
        // The new connection may get the closed client's address; it must
        // not inherit that client's subscribe state
        $client->connect(addresses: [['host' => $host, 'port' => $port]]);
        $pinged = $client->ping() === true;
    });

    // Reached only if closing the client ended the subscribe loop
    file_put_contents($result_file, $pinged ? 'returned' : 'returned, ping failed');
} catch (Exception $e) {
    file_put_contents($error_file, $e->getMessage() . "\n" . $e->getTraceAsString());
    file_put_contents($sync_file, 'error');
}
