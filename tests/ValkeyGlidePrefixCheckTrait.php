<?php

defined('VALKEY_GLIDE_PHP_TESTRUN') or die("Use TestValkeyGlide.php to run tests!\n");

/**
 * Checks that OPT_PREFIX reaches every key and channel a method sends (#403).
 *
 * Each call runs on a prefixed client logged in as a restricted ACL user, and the server's
 * ACL LOG shows which keys and channels it was denied:
 *
 * - Escape pass: the user may access only prefixed keys and channels, so a denied object
 *   without the prefix is a key or channel that OPT_PREFIX skipped. This sees every key of a
 *   command whose key positions the server knows (its key specs), whatever the method returns.
 * - Reach pass: the user may access no key or channel, so every call must be denied at least
 *   once, with the prefix on the denied object. This shows the call sends a key at all.
 *
 * Both passes run each call directly, in pipeline() and in multi(). A command the server does
 * not know is rejected before the ACL check, so the reach pass skips, per
 * prefixCheckMinVersions(), calls the running server cannot check: hash field expiry, hSetEx(),
 * hPSetEx(), hGetEx() and delIfEq() before Valkey 9.0, hGetDel() before 9.1, and delex() and
 * sIsMemberIfExists() before 9.2. prefixCheckSkippedModes() lists the calls the client or
 * server refuses before the ACL check in some mode; they still run, and the check fails once one
 * is no longer refused. Any other exception that comes with no ACL denial fails the check, except
 * the server's error reply from fcall(), fcall_ro() and the JSON methods, which throw it. Data a
 * call needs (for the blocking pops) is written beforehand through the unrestricted client
 * (prefixCheckSeeds()), so each measured call sends only the command it checks. Over-prefixing,
 * and arguments the server does not treat as keys (SORT BY/GET patterns, SCAN MATCH), are not
 * seen.
 *
 * Used by ValkeyGlideTest (and ValkeyGlideClusterTest) for every method but JSON, and by the
 * JSON test classes, which run against a server with the JSON module, for JSON methods.
 */
trait ValkeyGlidePrefixCheckTrait
{
    protected const PREFIX_CHECK_PREFIX = '{pfx}:';

    protected const PREFIX_CHECK_USER = 'glide_prefix_check';

    /* Key names the calls use; they are deleted (with the prefix) afterwards. The absent* keys are
     * never created */
    protected const PREFIX_CHECK_KEYS = [
        'k', 'k2', 'k3', 'dst', 'list', 'list2', 'set', 'set2', 'zset', 'zset2', 'hash', 'geo',
        'hll', 'hll2', 'stream', 'json', 'json2', 'absent', 'absent2',
    ];

    protected function prefixCheckIsCluster(): bool
    {
        return $this->valkey_glide instanceof ValkeyGlideCluster;
    }

    /* Public methods that send no key or channel the prefix applies to. Every public method
     * must be listed here, in prefixUncheckedMethods(), prefixKeyCalls() or
     * prefixJsonKeyCalls(), so that a new method has to be classified */
    protected function prefixKeylessMethods(): array
    {
        return [
            '__construct', '__destruct', 'connect', 'pconnect', 'registerPHPRedisAliases',
            'setOption', 'getOption', '_prefix', 'getLastError', 'clearLastError', 'close',
            '_serialize', '_unserialize', '_pack', '_unpack', '_masters',
            'getStatistics', 'getCacheHitRate', 'getCacheMissRate', 'getCacheEntryCount',
            'getCacheEvictions', 'getCacheExpirations', 'getCacheTotalLookups',
            'setOtelSamplePercentage', 'getOtelSamplePercentage',
            'updateConnectionPassword', 'clearConnectionPassword', 'refreshIamToken',
            'multi', 'pipeline', 'exec', 'discard', 'unwatch', 'select', 'reset', 'wait',
            /* Cluster versions take a route key, which is prefixed (testPrefixRouteKey) but is
             * not a command argument */
            'ping', 'echo', 'dbSize', 'flushAll', 'flushDB', 'bgSave', 'bgRewriteAof', 'save',
            'lastSave', 'info', 'client', 'clientPause', 'clientUnpause', 'clientTrackingInfo',
            'config', 'time', 'lolwut', 'randomKey', 'replicaof', 'failover',
            'memoryDoctor', 'memoryMallocStats', 'memoryPurge', 'memoryStats',
            'latencyHistory', 'latencyLatest', 'latencyReset', 'latencyResetWithRoute',
            'script', 'scriptExists', 'scriptFlush', 'scriptKill', 'scriptShow',
            'function', 'functionLoad', 'functionList', 'functionFlush', 'functionDelete',
            'functionDump', 'functionRestore', 'functionKill', 'functionStats',
            /* Search index and alias names are not keys */
            'ftCreate', 'ftDropIndex', 'ftList', 'ftSearch', 'ftAggregate', 'ftInfo', 'ftAliasAdd',
            'ftAliasDel', 'ftAliasUpdate', 'ftAliasList', 'ftHybrid', 'ftCursorRead', 'ftCursorDel',
        ];
    }

    /* Methods that take a key, channel or pattern but that the ACL check cannot run, each with
     * the reason and the test that covers it */
    protected function prefixUncheckedMethods(): array
    {
        return [
            /* Sends its arguments unchanged, as in PHPRedis */
            'rawcommand' => 'testPrefixNotAppliedToRawCommand',
            /* A MATCH pattern is not checked against key permissions */
            'scan' => 'testPrefixScan',
            /* The server does not check PUBSUB NUMSUB against channel permissions */
            'pubsub' => 'ValkeyGlidePubSubTest::testPubSubPrefix',
            /* A denied (P)SUBSCRIBE still blocks waiting for messages, and the server does not
             * check (P)UNSUBSCRIBE against channel permissions */
            'subscribe' => 'ValkeyGlidePubSubTest::testPubSubPrefix',
            'unsubscribe' => 'ValkeyGlidePubSubTest::testPubSubPrefix',
            'psubscribe' => 'ValkeyGlidePubSubTest::testPubSubPatternPrefix',
            'punsubscribe' => 'ValkeyGlidePubSubTest::testPubSubPatternPrefix',
        ];
    }

    /* The oldest server that knows each version-gated method's command. On an older server the
     * call is rejected before the ACL check, so the reach pass skips it */
    protected function prefixCheckMinVersions(): array
    {
        return [
            'hExpire' => '9.0.0', 'hPExpire' => '9.0.0', 'hExpireAt' => '9.0.0',
            'hPExpireAt' => '9.0.0', 'hExpireTime' => '9.0.0', 'hPExpireTime' => '9.0.0',
            'hTtl' => '9.0.0', 'hPTtl' => '9.0.0', 'hPersist' => '9.0.0',
            'hSetEx' => '9.0.0', 'hPSetEx' => '9.0.0', 'hGetEx' => '9.0.0',
            'delIfEq' => '9.0.0', 'hGetDel' => '9.1.0',
            /* SISMEMBER ... XX; an older server replies "wrong number of arguments" */
            'sIsMemberIfExists' => '9.2.0', 'delex' => '9.2.0',
        ];
    }

    /* One or more calls for each method that sends a key or channel, except JSON methods
     * (prefixJsonKeyCalls()). Keys of EVAL, EVALSHA and FCALL are prefixed in
     * valkey_glide_script_commands.c (valkey_glide_prefix_arg_range()), the others through
     * mark_keys() in valkey_glide_prefix.c */
    protected function prefixKeyCalls(): array
    {
        $calls = [
            /* strings */
            'append' => fn ($c) => $c->append('k', 'v'),
            'bitcount' => fn ($c) => $c->bitcount('k'),
            'bitop' => fn ($c) => $c->bitop('AND', 'dst', 'k', 'k2'),
            'bitpos' => fn ($c) => $c->bitpos('k', true),
            'decr' => fn ($c) => $c->decr('k3'),
            'decrBy' => fn ($c) => $c->decrBy('k3', 2),
            'get' => fn ($c) => $c->get('k'),
            'getBit' => fn ($c) => $c->getBit('k', 0),
            'getDel' => fn ($c) => $c->getDel('k'),
            'getEx' => fn ($c) => $c->getEx('k', ['EX' => 100]),
            'getRange' => fn ($c) => $c->getRange('k', 0, 1),
            'getset' => fn ($c) => $c->getset('k', 'v'),
            'incr' => fn ($c) => $c->incr('k3'),
            'incrBy' => fn ($c) => $c->incrBy('k3', 2),
            'incrByFloat' => fn ($c) => $c->incrByFloat('k3', 1.5),
            'lcs' => fn ($c) => $c->lcs('k', 'k2'),
            'mget' => fn ($c) => $c->mget(['k', 'k2']),
            'mset' => fn ($c) => $c->mset(['k' => 'v', 'k2' => 'v']),
            'msetnx' => fn ($c) => $c->msetnx(['k' => 'v', 'k2' => 'v']),
            'psetex' => fn ($c) => $c->psetex('k', 100000, 'v'),
            'set' => [
                fn ($c) => $c->set('k', 'v'),
                fn ($c) => $c->set('k', 'v', ['XX', 'EX' => 100]),
            ],
            'setBit' => fn ($c) => $c->setBit('k2', 0, true),
            'setex' => fn ($c) => $c->setex('k', 100, 'v'),
            'setnx' => fn ($c) => $c->setnx('k', 'v'),
            'setRange' => fn ($c) => $c->setRange('k', 0, 'v'),
            'strlen' => fn ($c) => $c->strlen('k'),
            'delex' => fn ($c) => $c->delex('k', ['IFEQ' => 'other']),
            'delIfEq' => fn ($c) => $c->delIfEq('k', 'other'),

            /* generic */
            'copy' => fn ($c) => $c->copy('k', 'dst'),
            'del' => [fn ($c) => $c->del('dst'), fn ($c) => $c->del('dst', 'k3'), fn ($c) => $c->del(['dst', 'k3'])],
            'dump' => fn ($c) => $c->dump('k'),
            'exists' => [fn ($c) => $c->exists('k'), fn ($c) => $c->exists('k', 'k2'), fn ($c) => $c->exists(['k', 'k2'])],
            'expire' => fn ($c) => $c->expire('k', 100),
            'expireAt' => fn ($c) => $c->expireAt('k', time() + 100),
            'expiretime' => fn ($c) => $c->expiretime('k'),
            'migrate' => [
                /* The keys are never created, so the server replies NOKEY without connecting */
                fn ($c) => $c->migrate($this->getHost(), 1, 'absent', 0, 1),
                fn ($c) => $c->migrate($this->getHost(), 1, ['absent', 'absent2'], 0, 1),
            ],
            /* The key is never created, so nothing reaches database 1 */
            'move' => fn ($c) => $c->move('absent', 1),
            'object' => [
                fn ($c) => $c->object('encoding', 'k'),
                fn ($c) => $c->object('freq', 'k'),
                fn ($c) => $c->object('idletime', 'k'),
                fn ($c) => $c->object('refcount', 'k'),
            ],
            'persist' => fn ($c) => $c->persist('k'),
            'pexpire' => fn ($c) => $c->pexpire('k', 100000),
            'pexpireAt' => fn ($c) => $c->pexpireAt('k', (time() + 100) * 1000),
            'pexpiretime' => fn ($c) => $c->pexpiretime('k'),
            'pttl' => fn ($c) => $c->pttl('k'),
            'rename' => fn ($c) => $c->rename('k3', 'dst'),
            'renameNx' => fn ($c) => $c->renameNx('k3', 'dst'),
            'restore' => fn ($c) => $c->restore('k3', 0, 'not a dump payload'),
            'sort' => [fn ($c) => $c->sort('list'), fn ($c) => $c->sort('list', ['alpha' => true, 'store' => 'dst'])],
            'sort_ro' => fn ($c) => $c->sort_ro('list', ['alpha' => true]),
            'touch' => [fn ($c) => $c->touch('k'), fn ($c) => $c->touch('k', 'k2'), fn ($c) => $c->touch(['k', 'k2'])],
            'ttl' => fn ($c) => $c->ttl('k'),
            'type' => fn ($c) => $c->type('k'),
            'unlink' => [fn ($c) => $c->unlink('dst'), fn ($c) => $c->unlink('dst', 'k3'), fn ($c) => $c->unlink(['dst', 'k3'])],
            /* The check runs UNWATCH after the call, outside what it measures */
            'watch' => [fn ($c) => $c->watch('k', 'k2')],

            /* scripts and functions: only the declared keys are prefixed */
            'eval' => fn ($c) => $c->eval('return 1', ['k', 'arg'], 1),
            'eval_ro' => fn ($c) => $c->eval_ro('return 1', ['k', 'arg'], 1),
            'evalsha' => fn ($c) => $c->evalsha(sha1('return 1'), ['k', 'arg'], 1),
            'evalsha_ro' => fn ($c) => $c->evalsha_ro(sha1('return 1'), ['k', 'arg'], 1),
            'fcall' => fn ($c) => $c->fcall('no_such_function', ['k'], ['arg']),
            'fcall_ro' => fn ($c) => $c->fcall_ro('no_such_function', ['k'], ['arg']),

            /* lists (prefixCheckSeeds() fills list2 so the blocking pops return at once) */
            'blPop' => [
                fn ($c) => $c->blPop(['list', 'list2'], 1),
                fn ($c) => $c->blPop('list', 'list2', 1),
            ],
            'brPop' => [
                fn ($c) => $c->brPop(['list', 'list2'], 1),
                fn ($c) => $c->brPop('list', 'list2', 1),
            ],
            'blmove' => fn ($c) => $c->blmove('list2', 'list', 'LEFT', 'RIGHT', 1),
            'blmpop' => fn ($c) => $c->blmpop(1, ['list', 'list2'], 'LEFT'),
            'lInsert' => fn ($c) => $c->lInsert('list', 'BEFORE', 'a', 'b'),
            'lLen' => fn ($c) => $c->lLen('list'),
            'lMove' => fn ($c) => $c->lMove('list', 'list2', 'LEFT', 'RIGHT'),
            'lmpop' => fn ($c) => $c->lmpop(['list', 'list2'], 'LEFT'),
            'lPop' => fn ($c) => $c->lPop('list'),
            'lPos' => fn ($c) => $c->lPos('list', 'a'),
            'lPush' => fn ($c) => $c->lPush('list', 'a', 'b'),
            'lPushx' => fn ($c) => $c->lPushx('list', 'a'),
            'lSet' => fn ($c) => $c->lSet('list', 0, 'a'),
            'lindex' => fn ($c) => $c->lindex('list', 0),
            'lrange' => fn ($c) => $c->lrange('list', 0, -1),
            'lrem' => fn ($c) => $c->lrem('list', 'b'),
            'ltrim' => fn ($c) => $c->ltrim('list', 0, 10),
            'rPop' => fn ($c) => $c->rPop('list2'),
            'rPush' => fn ($c) => $c->rPush('list', 'a', 'b'),
            'rPushx' => fn ($c) => $c->rPushx('list', 'a'),

            /* sets */
            'sAdd' => fn ($c) => $c->sAdd('set', 'a', 'b'),
            'scard' => fn ($c) => $c->scard('set'),
            'sDiff' => fn ($c) => $c->sDiff('set', 'set2'),
            'sDiffStore' => fn ($c) => $c->sDiffStore('dst', 'set', 'set2'),
            'sInter' => fn ($c) => $c->sInter('set', 'set2'),
            'sintercard' => fn ($c) => $c->sintercard(['set', 'set2']),
            'sInterStore' => fn ($c) => $c->sInterStore('dst', 'set', 'set2'),
            'sismember' => fn ($c) => $c->sismember('set', 'a'),
            'sIsMemberIfExists' => fn ($c) => $c->sIsMemberIfExists('set', 'a'),
            'sMembers' => fn ($c) => $c->sMembers('set'),
            'sMisMember' => fn ($c) => $c->sMisMember('set', 'a', 'b'),
            'sMove' => fn ($c) => $c->sMove('set', 'set2', 'a'),
            'sPop' => fn ($c) => $c->sPop('set2'),
            'sRandMember' => fn ($c) => $c->sRandMember('set'),
            'srem' => fn ($c) => $c->srem('set', 'b'),
            'sscan' => function ($c) {
                $it = null;
                return $c->sscan('set', $it);
            },
            'sUnion' => fn ($c) => $c->sUnion('set', 'set2'),
            'sUnionStore' => fn ($c) => $c->sUnionStore('dst', 'set', 'set2'),

            /* sorted sets (prefixCheckSeeds() fills zset2 so the blocking pops return at once) */
            'bzPopMax' => fn ($c) => $c->bzPopMax(['zset', 'zset2'], 1),
            'bzPopMin' => fn ($c) => $c->bzPopMin(['zset', 'zset2'], 1),
            'bzmpop' => fn ($c) => $c->bzmpop(1, ['zset', 'zset2'], 'MIN'),
            'zAdd' => fn ($c) => $c->zAdd('zset', 1, 'a', 2, 'b'),
            'zCard' => fn ($c) => $c->zCard('zset'),
            'zCount' => fn ($c) => $c->zCount('zset', '-inf', '+inf'),
            'zdiff' => fn ($c) => $c->zdiff(['zset', 'zset2']),
            'zdiffstore' => fn ($c) => $c->zdiffstore('dst', ['zset', 'zset2']),
            'zIncrBy' => fn ($c) => $c->zIncrBy('zset', 1, 'a'),
            'zinter' => fn ($c) => $c->zinter(['zset', 'zset2']),
            'zintercard' => fn ($c) => $c->zintercard(['zset', 'zset2']),
            'zinterstore' => fn ($c) => $c->zinterstore('dst', ['zset', 'zset2']),
            'zLexCount' => fn ($c) => $c->zLexCount('zset', '-', '+'),
            'zmpop' => fn ($c) => $c->zmpop(['zset2', 'zset'], 'MIN'),
            'zMscore' => fn ($c) => $c->zMscore('zset', 'a', 'b'),
            'zPopMax' => fn ($c) => $c->zPopMax('zset2'),
            'zPopMin' => fn ($c) => $c->zPopMin('zset2'),
            'zRandMember' => fn ($c) => $c->zRandMember('zset'),
            'zRange' => [fn ($c) => $c->zRange('zset', 0, -1), fn ($c) => $c->zRange('zset', 0, -1, ['withscores' => true])],
            'zRangeByLex' => fn ($c) => $c->zRangeByLex('zset', '-', '+'),
            'zRangeByScore' => fn ($c) => $c->zRangeByScore('zset', '-inf', '+inf'),
            'zrangestore' => fn ($c) => $c->zrangestore('dst', 'zset', '0', '-1'),
            'zRank' => fn ($c) => $c->zRank('zset', 'a'),
            'zRem' => fn ($c) => $c->zRem('zset', 'b'),
            'zRemRangeByLex' => fn ($c) => $c->zRemRangeByLex('zset', '[x', '[y'),
            'zRemRangeByRank' => fn ($c) => $c->zRemRangeByRank('zset', 10, 20),
            'zRemRangeByScore' => fn ($c) => $c->zRemRangeByScore('zset', '10', '20'),
            'zRevRangeByScore' => fn ($c) => $c->zRevRangeByScore('zset', '+inf', '-inf'),
            'zRevRank' => fn ($c) => $c->zRevRank('zset', 'a'),
            'zscan' => function ($c) {
                $it = null;
                return $c->zscan('zset', $it);
            },
            'zScore' => fn ($c) => $c->zScore('zset', 'a'),
            'zunion' => fn ($c) => $c->zunion(['zset', 'zset2']),
            'zunionstore' => fn ($c) => $c->zunionstore('dst', ['zset', 'zset2']),

            /* hashes */
            'hDel' => fn ($c) => $c->hDel('hash', 'x'),
            'hExists' => fn ($c) => $c->hExists('hash', 'f'),
            'hExpire' => fn ($c) => $c->hExpire('hash', 100, null, 'f'),
            'hExpireAt' => fn ($c) => $c->hExpireAt('hash', time() + 100, null, 'f'),
            'hExpireTime' => fn ($c) => $c->hExpireTime('hash', 'f'),
            'hGet' => fn ($c) => $c->hGet('hash', 'f'),
            'hGetAll' => fn ($c) => $c->hGetAll('hash'),
            'hGetDel' => fn ($c) => $c->hGetDel('hash', ['x']),
            'hGetEx' => fn ($c) => $c->hGetEx('hash', ['f'], ['EX' => 100]),
            'hIncrBy' => fn ($c) => $c->hIncrBy('hash', 'n', 1),
            'hIncrByFloat' => fn ($c) => $c->hIncrByFloat('hash', 'n', 1.5),
            'hKeys' => fn ($c) => $c->hKeys('hash'),
            'hLen' => fn ($c) => $c->hLen('hash'),
            'hMget' => fn ($c) => $c->hMget('hash', ['f', 'n']),
            'hMset' => fn ($c) => $c->hMset('hash', ['f' => 'v', 'g' => 'v']),
            'hPersist' => fn ($c) => $c->hPersist('hash', 'f'),
            'hPExpire' => fn ($c) => $c->hPExpire('hash', 100000, null, 'f'),
            'hPExpireAt' => fn ($c) => $c->hPExpireAt('hash', (time() + 100) * 1000, null, 'f'),
            'hPExpireTime' => fn ($c) => $c->hPExpireTime('hash', 'f'),
            'hPSetEx' => fn ($c) => $c->hPSetEx('hash', 100000, null, 'f', 'v'),
            'hPTtl' => fn ($c) => $c->hPTtl('hash', 'f'),
            'hRandField' => fn ($c) => $c->hRandField('hash'),
            'hscan' => function ($c) {
                $it = null;
                return $c->hscan('hash', $it);
            },
            'hSet' => fn ($c) => $c->hSet('hash', 'f', 'v'),
            'hSetEx' => [
                fn ($c) => $c->hSetEx('hash', ['f' => 'v'], ['EX' => 100]),
                fn ($c) => $c->hSetEx('hash', 100, null, 'f', 'v'),
            ],
            'hSetNx' => fn ($c) => $c->hSetNx('hash', 'f', 'v'),
            'hStrLen' => fn ($c) => $c->hStrLen('hash', 'f'),
            'hTtl' => fn ($c) => $c->hTtl('hash', 'f'),
            'hVals' => fn ($c) => $c->hVals('hash'),

            /* geo */
            'geoadd' => fn ($c) => $c->geoadd('geo', 13.361389, 38.115556, 'a', 15.087269, 37.502669, 'b'),
            'geodist' => fn ($c) => $c->geodist('geo', 'a', 'b'),
            'geohash' => fn ($c) => $c->geohash('geo', 'a'),
            'geopos' => fn ($c) => $c->geopos('geo', 'a'),
            'geosearch' => fn ($c) => $c->geosearch('geo', [15, 37], 200, 'km'),
            'geosearchstore' => fn ($c) => $c->geosearchstore('dst', 'geo', [15, 37], 200, 'km'),

            /* HyperLogLog */
            'pfadd' => fn ($c) => $c->pfadd('hll', ['a', 'b']),
            'pfcount' => [fn ($c) => $c->pfcount('hll'), fn ($c) => $c->pfcount(['hll', 'hll2'])],
            'pfmerge' => fn ($c) => $c->pfmerge('hll2', ['hll', 'hll2']),

            /* streams */
            'xadd' => fn ($c) => $c->xadd('stream', '*', ['f' => 'v']),
            'xgroup' => [
                fn ($c) => $c->xgroup('CREATE', 'stream', 'grp', '0', true),
                fn ($c) => $c->xgroup('SETID', 'stream', 'grp', '0'),
                fn ($c) => $c->xgroup('CREATECONSUMER', 'stream', 'grp', 'consumer'),
                fn ($c) => $c->xgroup('DELCONSUMER', 'stream', 'grp', 'other'),
                fn ($c) => $c->xgroup('DESTROY', 'stream', 'other_group'),
            ],
            'xreadgroup' => fn ($c) => $c->xreadgroup('grp', 'consumer', ['stream' => '>']),
            'xack' => fn ($c) => $c->xack('stream', 'grp', ['0-1']),
            'xautoclaim' => fn ($c) => $c->xautoclaim('stream', 'grp', 'consumer', 0, '0-0'),
            'xclaim' => fn ($c) => $c->xclaim('stream', 'grp', 'consumer', 0, ['0-1'], []),
            'xdel' => fn ($c) => $c->xdel('stream', ['0-1']),
            'xinfo' => [
                fn ($c) => $c->xinfo('STREAM', 'stream'),
                fn ($c) => $c->xinfo('GROUPS', 'stream'),
                fn ($c) => $c->xinfo('CONSUMERS', 'stream', 'grp'),
            ],
            'xlen' => fn ($c) => $c->xlen('stream'),
            'xpending' => [fn ($c) => $c->xpending('stream', 'grp'), fn ($c) => $c->xpending('stream', 'grp', '-', '+', 10)],
            'xrange' => fn ($c) => $c->xrange('stream', '-', '+'),
            'xread' => fn ($c) => $c->xread(['stream' => '0', 'k3' => '0']),
            'xrevrange' => fn ($c) => $c->xrevrange('stream', '+', '-'),
            'xtrim' => fn ($c) => $c->xtrim('stream', '100'),

            /* pub/sub channels are prefixed, as in PHPRedis */
            'publish' => fn ($c) => $c->publish('channel', 'message'),
        ];
        if (!$this->prefixCheckIsCluster()) {
            /* The cluster client takes only separate keys */
            $calls['watch'][] = fn ($c) => $c->watch(['k', 'k2']);
        }
        return $calls;
    }
    /* One or more calls for each JSON method. They run only against a server with the JSON
     * module, from the JSON test classes */
    protected function prefixJsonKeyCalls(): array
    {
        return [
            'jsonSet' => fn ($c) => $c->jsonSet('json', '$', '{"a":[1],"s":"x","b":true,"n":1}'),
            'jsonGet' => fn ($c) => $c->jsonGet('json'),
            'jsonMGet' => fn ($c) => $c->jsonMGet(['json', 'json2'], '$'),
            'jsonType' => fn ($c) => $c->jsonType('json', '$'),
            'jsonNumIncrBy' => fn ($c) => $c->jsonNumIncrBy('json', '$.n', 1),
            'jsonNumMultBy' => fn ($c) => $c->jsonNumMultBy('json', '$.n', 2),
            'jsonToggle' => fn ($c) => $c->jsonToggle('json', '$.b'),
            'jsonStrAppend' => fn ($c) => $c->jsonStrAppend('json', '$.s', '"y"'),
            'jsonStrLen' => fn ($c) => $c->jsonStrLen('json', '$.s'),
            'jsonObjLen' => fn ($c) => $c->jsonObjLen('json', '$'),
            'jsonObjKeys' => fn ($c) => $c->jsonObjKeys('json', '$'),
            'jsonResp' => fn ($c) => $c->jsonResp('json', '$'),
            'jsonDebugMemory' => fn ($c) => $c->jsonDebugMemory('json', '$'),
            'jsonDebugFields' => fn ($c) => $c->jsonDebugFields('json', '$'),
            'jsonArrAppend' => fn ($c) => $c->jsonArrAppend('json', '$.a', '2'),
            'jsonArrInsert' => fn ($c) => $c->jsonArrInsert('json', '$.a', 0, '0'),
            'jsonArrIndex' => fn ($c) => $c->jsonArrIndex('json', '$.a', '1'),
            'jsonArrLen' => fn ($c) => $c->jsonArrLen('json', '$.a'),
            'jsonArrPop' => fn ($c) => $c->jsonArrPop('json', '$.a'),
            'jsonArrTrim' => fn ($c) => $c->jsonArrTrim('json', '$.a', 0, 1),
            'jsonClear' => fn ($c) => $c->jsonClear('json', '$.a'),
            'jsonForget' => fn ($c) => $c->jsonForget('json2', '$'),
            'jsonDel' => fn ($c) => $c->jsonDel('json', '$'),
        ];
    }

    /* Modes in which a method (or one call, as method#index) is refused before the ACL check,
     * with the reason. These calls are not checked for the prefix in that mode: the reach pass
     * runs them only to confirm they are still refused. Any other exception that comes with no
     * ACL denial fails the check */
    protected function prefixCheckSkippedModes(): array
    {
        /* Each mode maps to [reason, how the call is refused]: the message of the
         * ValkeyGlideException it throws, or false for a batched call whose exec() returns false.
         * The check still runs these calls and fails once one is no longer refused that way, so a
         * stale entry cannot hide a fixed command */
        $scan = ['the client refuses SCAN commands in a batch', "Can't call SCAN commands in multi or pipeline mode"];
        $skipped = [
            'sscan' => ['pipeline' => $scan, 'multi' => $scan],
            'hscan' => ['pipeline' => $scan, 'multi' => $scan],
            'zscan' => ['pipeline' => $scan, 'multi' => $scan],
        ];
        /* WATCH is NO_MULTI from Valkey 8.0; before that the ACL check runs first */
        if ($this->minVersionCheck('8.0.0')) {
            $skipped['watch'] = ['multi' => ['WATCH inside MULTI is refused before the ACL check', false]];
        }
        return $skipped;
    }

    /* Data written through the unrestricted client before each call of a method, so the call
     * itself sends only the command it checks. Keys are given without the prefix */
    protected function prefixCheckSeeds(): array
    {
        $list = fn ($raw, $p) => $raw->rPush("{$p}list2", 'a');
        $zset = fn ($raw, $p) => $raw->zAdd("{$p}zset2", 1, 'a');
        return [
            'blPop' => $list, 'brPop' => $list, 'blmove' => $list, 'blmpop' => $list,
            'bzPopMax' => $zset, 'bzPopMin' => $zset, 'bzmpop' => $zset,
        ];
    }

    /* Run an ACL subcommand, on every node of a cluster */
    protected function prefixCheckAcl(string ...$args): mixed
    {
        return $this->prefixCheckIsCluster()
            ? $this->valkey_glide->rawCommand('allNodes', 'ACL', ...$args)
            : $this->valkey_glide->rawCommand('ACL', ...$args);
    }

    /* The ACL LOG entries of PREFIX_CHECK_USER, from every node of a cluster */
    protected function prefixCheckDenials(): array
    {
        $replies = $this->prefixCheckAcl('LOG');
        if ($this->prefixCheckIsCluster()) {
            /* One reply per node: a flat list of address, entries, address, entries, ... */
            $pairs = array_is_list($replies) ? array_chunk($replies, 2) : array_map(null, array_keys($replies), $replies);
            $replies = array_merge(...array_map(fn ($pair) => $pair[1], $pairs));
        }
        $entries = [];
        foreach ($replies as $entry) {
            if (array_is_list($entry)) {
                $pairs = [];
                for ($i = 0; $i + 1 < count($entry); $i += 2) {
                    $pairs[$entry[$i]] = $entry[$i + 1];
                }
                $entry = $pairs;
            }
            if (($entry['username'] ?? null) === self::PREFIX_CHECK_USER) {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    /* A client logged in as PREFIX_CHECK_USER, with OPT_PREFIX set */
    protected function newPrefixCheckClient()
    {
        $credentials = ['username' => self::PREFIX_CHECK_USER, 'password' => 'pw'];
        if ($this->prefixCheckIsCluster()) {
            $client = new ValkeyGlideCluster(
                addresses: $this->getClusterAddresses(),
                use_tls: (bool) ($this->getTLS() ?? false),
                credentials: $credentials,
            );
        } else {
            $client = new ValkeyGlide();
            $client->connect(
                addresses: [['host' => $this->getHost(), 'port' => $this->getPort()]],
                use_tls: $this->getTLS(),
                credentials: $credentials,
                advanced_config: $this->getTLS() ? ['tls_config' => ['use_insecure_tls' => true]] : null
            );
        }
        $this->assertTrue($client->setOption(ValkeyGlide::OPT_PREFIX, self::PREFIX_CHECK_PREFIX));
        return $client;
    }

    /* Every public method is classified for the prefix check, and only once */
    protected function checkPrefixCommandListIsComplete(): void
    {
        $public = array_map(
            fn ($m) => $m->name,
            (new ReflectionClass($this->valkey_glide))->getMethods(ReflectionMethod::IS_PUBLIC)
        );
        $listed = array_merge(
            array_keys($this->prefixKeyCalls()),
            array_keys($this->prefixJsonKeyCalls()),
            $this->prefixKeylessMethods(),
            array_keys($this->prefixUncheckedMethods())
        );

        /* A new method must be added to prefixKeyCalls() (and its keys to mark_keys() in
         * valkey_glide_prefix.c), prefixKeylessMethods() or prefixUncheckedMethods() */
        $this->assertEquals([], array_values(array_diff($public, $listed)));
        $this->assertEquals([], array_values(array_unique(array_diff_assoc($listed, array_unique($listed)))));
        /* A method of the other client class is allowed, so both classes share the lists */
        $other = $this->prefixCheckIsCluster() ? 'ValkeyGlide' : 'ValkeyGlideCluster';
        $known = array_merge($public, array_map(fn ($m) => $m->name, (new ReflectionClass($other))->getMethods()));
        $this->assertEquals([], array_values(array_diff($listed, $known)));
        $this->assertEquals([], array_values(array_diff(array_keys($this->prefixCheckMinVersions()), $listed)));
        /* Each skip entry names a call that is run, and only the three modes */
        $calls = array_merge($this->prefixKeyCalls(), $this->prefixJsonKeyCalls());
        $badSkips = [];
        foreach ($this->prefixCheckSkippedModes() as $entry => $modes) {
            [$method, $index] = array_pad(explode('#', $entry, 2), 2, null);
            $list = isset($calls[$method]) ? (is_array($calls[$method]) ? $calls[$method] : [$calls[$method]]) : null;
            if ($list === null || ($index !== null && !array_key_exists((int) $index, $list))) {
                $badSkips[] = $entry;
            }
            foreach (array_diff(array_keys($modes), ['direct', 'pipeline', 'multi']) as $mode) {
                $badSkips[] = "$entry: $mode";
            }
        }
        $this->assertEquals([], $badSkips);
        $this->assertEquals([], array_values(array_diff(array_keys($this->prefixCheckSeeds()), $listed)));
    }

    /* Run both passes over $calls (method => call or list of calls) and assert that no key or
     * channel escaped the prefix and that every call not skipped reached the server */
    protected function checkPrefixAppliedToCalls(array $calls): void
    {
        $p = self::PREFIX_CHECK_PREFIX;
        $user = self::PREFIX_CHECK_USER;
        $keys = array_map(fn ($k) => $p . $k, self::PREFIX_CHECK_KEYS);
        $failures = [];
        $skipped = [];
        $client = null;
        try {
            $this->valkey_glide->del($keys);
            $this->prefixCheckAcl('SETUSER', $user, 'reset', 'on', '>pw', 'resetkeys', "~{$p}*", 'resetchannels', "&{$p}*", '+@all');
            $client = $this->newPrefixCheckClient();

            /* The check sees an unprefixed key: rawCommand() sends its arguments unchanged
             * (on a cluster the route key is prefixed, the command's key is not) */
            $this->prefixCheckAcl('LOG', 'RESET');
            $this->assertFalse(@($this->prefixCheckIsCluster() ? $client->rawCommand('k', 'GET', 'k') : $client->rawCommand('GET', 'k')));
            $this->assertEquals([['key', 'k']], array_map(fn ($e) => [$e['reason'] ?? null, $e['object'] ?? null], $this->prefixCheckDenials()));

            foreach (['escape', 'reach'] as $pass) {
                if ($pass === 'reach') {
                    $this->prefixCheckAcl('SETUSER', $user, 'resetkeys', 'resetchannels');
                }
                foreach ($calls as $method => $list) {
                    $minVersion = $this->prefixCheckMinVersions()[$method] ?? null;
                    foreach (is_array($list) ? $list : [$list] as $i => $call) {
                        foreach (['direct', 'pipeline', 'multi'] as $mode) {
                            $name = sprintf('%s #%d (%s)', $method, $i, $mode);
                            $skipModes = $this->prefixCheckSkippedModes();
                            $skipMode = $skipModes["$method#$i"][$mode] ?? $skipModes[$method][$mode] ?? null;
                            if ($skipMode !== null) {
                                if ($pass === 'reach') {
                                    [$reason, $refusal] = $skipMode;
                                    $this->prefixCheckAcl('LOG', 'RESET');
                                    [$ret, $error] = $this->prefixCheckCall($client, $call, $mode);
                                    $refused = $refusal === false
                                        ? $error === null && $ret === false
                                        : $error instanceof ValkeyGlideException && $error->getMessage() === $refusal;
                                    if (!$refused || $this->prefixCheckDenials()) {
                                        $failures[] = sprintf(
                                            '%s: no longer refused (%s), remove it from prefixCheckSkippedModes(): %s',
                                            $name,
                                            $reason,
                                            $error ? get_class($error) . ': ' . $error->getMessage() : var_export($ret, true)
                                        );
                                    }
                                    if ($method === 'watch') {
                                        $client->unwatch();
                                    }
                                    $skipped[$reason][] = $name;
                                }
                                continue;
                            }
                            $seed = $this->prefixCheckSeeds()[$method] ?? null;
                            if ($seed) {
                                $seed($this->valkey_glide, $p);
                            }
                            $this->prefixCheckAcl('LOG', 'RESET');
                            [, $error] = $this->prefixCheckCall($client, $call, $mode);
                            $denials = $this->prefixCheckDenials();
                            if ($method === 'watch') {
                                $client->unwatch();
                            }
                            $tooOld = $minVersion !== null && !$this->minVersionCheck($minVersion);

                            foreach ($denials as $e) {
                                if (!str_starts_with((string) ($e['object'] ?? ''), $p)) {
                                    $failures[] = sprintf('%s: %s %s sent without the prefix', $name, $e['reason'] ?? '?', $e['object'] ?? '?');
                                }
                            }
                            if ($denials) {
                                continue;
                            }
                            $thrown = $error ? sprintf(' (threw %s: %s)', get_class($error), $error->getMessage()) : '';
                            if ($tooOld && $error !== null && !$error instanceof ValkeyGlideException) {
                                /* A broken call, which an old server must not hide */
                                $failures[] = "$name ($pass pass):$thrown";
                            } elseif ($tooOld) {
                                if ($pass === 'reach') {
                                    $skipped["needs Valkey $minVersion"][] = $name;
                                }
                            } elseif ($error !== null && !$this->prefixCheckIsServerError($method, $error)) {
                                /* Not a listed refusal: a broken call or an unexpected failure */
                                $failures[] = "$name ($pass pass):$thrown";
                            } elseif ($pass === 'reach') {
                                $failures[] = "$name: sent no key or channel$thrown";
                            }
                        }
                    }
                }
            }
        } finally {
            if ($client) {
                $client->close();
            }
            $this->prefixCheckAcl('DELUSER', $user);
            $this->valkey_glide->del($keys);
        }

        if ($failures) {
            foreach ($skipped as $reason => $names) {
                $failures[] = sprintf('skipped %d calls (%s): %s', count($names), $reason, implode(', ', $names));
            }
        }
        $this->assertEquals([], $failures);
    }

    /* Whether $error is the server's error reply from a method that throws it instead of
     * returning false: fcall(), fcall_ro() and the JSON methods (throw_command_error()). The
     * server got the command, so it saw its keys */
    protected function prefixCheckIsServerError(string $method, Throwable $error): bool
    {
        return $error instanceof ValkeyGlideException
            && (in_array($method, ['fcall', 'fcall_ro'], true) || str_starts_with($method, 'json'));
    }

    /* Run one call in $mode. Returns [what the call returned (what exec() returned in a batch),
     * what it threw or null] */
    protected function prefixCheckCall($client, callable $call, string $mode): array
    {
        try {
            if ($mode === 'pipeline') {
                $client->pipeline();
            } elseif ($mode === 'multi') {
                $client->multi();
            }
            $ret = @$call($client);
            if ($mode !== 'direct') {
                $ret = @$client->exec();
            }
            return [$ret, null];
        } catch (Throwable $e) {
            if ($mode !== 'direct') {
                /* A method that refuses a batch leaves it open */
                try {
                    $client->discard();
                } catch (Throwable $ignored) {
                }
            }
            return [null, $e];
        }
    }
}
