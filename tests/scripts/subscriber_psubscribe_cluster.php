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


$host = $argv[1];
$port = (int)$argv[2];
$pattern = $argv[3];
$channel = $argv[4];
$expected_message = $argv[5];
$sync_file = $argv[6];
$result_file = $argv[7];
$error_file = $result_file . '.error';
/* 'phpredis' sets OPT_PSUBSCRIBE_PHPREDIS_ORDER; 'default' leaves it unset */
$order = $argv[8] ?? 'phpredis';

/* Record the psubscribe() order notices, for the test to check; other notices go to PHP */
$deprecations = [];
set_error_handler(function ($errno, $errstr) use (&$deprecations) {
    if (!str_contains($errstr, 'OPT_PSUBSCRIBE_PHPREDIS_ORDER')) {
        return false;
    }
    $deprecations[] = $errstr;
    return true;
}, E_DEPRECATED);

try {
    $client = new ValkeyGlideCluster(addresses: [['host' => $host, 'port' => $port]]);

    if ($order === 'phpredis') {
        $client->setOption(ValkeyGlideCluster::OPT_PSUBSCRIBE_PHPREDIS_ORDER, true);
    }

    file_put_contents($sync_file, '1');

    $client->psubscribe([$pattern], function ($client, ...$args) use ($order, &$deprecations, $expected_message, $result_file) {
        if ($order === 'phpredis') {
            [$pattern, $channel, $message] = $args + [null, null, null];
        } else {
            [$channel, $message, $pattern] = $args + [null, null, null];
        }
        /* Record the test's message whichever argument it arrives in, so the test can report
         * the order the arguments came in */
        if (in_array($expected_message, $args, true)) {
            /* Write then rename, so the test never reads a partial file */
            file_put_contents(
                $result_file . '.tmp',
                json_encode([
                    'pattern' => $pattern,
                    'channel' => $channel,
                    'message' => $message,
                    'argc' => count($args) + 1,
                    'deprecations' => $deprecations,
                ])
            );
            rename($result_file . '.tmp', $result_file);
            $client->punsubscribe([$pattern]);
        }
    });
} catch (Exception $e) {
    file_put_contents($error_file, $e->getMessage() . "\n" . $e->getTraceAsString());
    file_put_contents($sync_file, 'error');
}
