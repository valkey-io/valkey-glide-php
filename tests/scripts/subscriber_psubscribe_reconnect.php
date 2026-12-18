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


/* psubscribe() with an E_DEPRECATED handler that closes the client and connects again: 'plain'
 * connects with connect() and sets OPT_PSUBSCRIBE_PHPREDIS_ORDER, 'persistent' uses pconnect().
 * The result file gets the callback's arguments after $client, the number of order notices,
 * whether the first connection was gone while the subscription ran and, for 'persistent',
 * persistent_clients_discarded_state before and after the object goes away. */
$host = $argv[1];
$port = (int)$argv[2];
$pattern = $argv[3];
$mode = $argv[4];
$sync_file = $argv[5];
$result_file = $argv[6];
$error_file = $result_file . '.error';
$addresses = [['host' => $host, 'port' => $port]];
$persistent_id = 'test_psub_re_' . getmypid();

$first_name = 'test_psub_re_first_' . getmypid();
try {
    $admin = new ValkeyGlide();
    $admin->connect(addresses: $addresses, advanced_config: ['connection_timeout' => 2000]);
    $client = new ValkeyGlide();
    if ($mode === 'persistent') {
        $client->pconnect(addresses: $addresses, persistent_id: $persistent_id, client_name: $first_name);
    } else {
        $client->connect(addresses: $addresses, client_name: $first_name);
    }
    $discarded_before = $client->getStatistics()['persistent_clients_discarded_state'];

    $notices = 0;
    set_error_handler(function ($errno, $errstr) use ($client, $mode, $addresses, $persistent_id, &$notices) {
        if (!str_contains($errstr, 'OPT_PSUBSCRIBE_PHPREDIS_ORDER')) {
            return false;
        }
        $notices++;
        $client->close();
        if ($mode === 'persistent') {
            $client->pconnect(addresses: $addresses, persistent_id: $persistent_id);
        } else {
            $client->connect(addresses: $addresses);
            $client->setOption(ValkeyGlide::OPT_PSUBSCRIBE_PHPREDIS_ORDER, true);
        }
        return true;
    }, E_DEPRECATED);

    file_put_contents($sync_file, '1');

    $received = null;
    $first_closed = false;
    $client->psubscribe([$pattern], function ($client, ...$args) use (&$received, &$first_closed, $admin, $first_name) {
        $received = $args;
        /* The server may take a moment to drop the connection */
        for ($i = 0; $i < 40 && !$first_closed; $i++) {
            $first_closed = !str_contains($admin->rawcommand('CLIENT', 'LIST'), "name=$first_name ");
            if (!$first_closed) {
                usleep(50000);
            }
        }
        $client->punsubscribe();
    });
    restore_error_handler();

    unset($client);
    gc_collect_cycles();
    $other = new ValkeyGlide();
    $other->connect(addresses: $addresses);
    $discarded_after = $other->getStatistics()['persistent_clients_discarded_state'];
    $other->close();

    /* Write then rename, so the test never reads a partial file */
    file_put_contents($result_file . '.tmp', json_encode([
        'received' => $received,
        'notices' => $notices,
        'first_closed' => $first_closed,
        'discarded' => $discarded_after - $discarded_before,
    ]));
    rename($result_file . '.tmp', $result_file);
} catch (Throwable $e) {
    file_put_contents($error_file, $e->getMessage() . "\n" . $e->getTraceAsString());
    file_put_contents($sync_file, 'error');
}
