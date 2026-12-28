<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * @internal
 * @coversNothing
 */
class ErrorHandlingTest extends TestCase
{
    public function set_up()
    {
        parent::set_up();

        if (!method_exists($this->cache, 'redis_status') || !$this->cache->redis_status()) {
            $this->markTestSkipped('This test requires the Redis object cache drop-in and a reachable Redis server.');
        }
    }

    public function testFailedLuaFlushWithPredisShowsErrorScreen(): void
    {
        $this->setProperty($this->cache, 'redis', $this->unreachablePredisClient());

        $this->expectException(\WPDieException::class);
        $this->expectExceptionMessage('Error establishing a Redis connection');

        $this->cache->flush_group('foo');
    }

    public function testFailedLuaFlushWithPredisLetsRequestContinue(): void
    {
        $cache = $this->continuingCache();
        $this->setProperty($cache, 'redis', $this->unreachablePredisClient());

        $this->assertFalse($cache->flush_group('foo'));
        $this->assertFalse($cache->redis_status());
    }

    public function testFailedSentinelDiscoveryDuringGroupFlushShowsErrorScreen(): void
    {
        $this->setProperty($this->cache, 'redis', $this->unreachableSentinelClient());

        $this->expectException(\WPDieException::class);
        $this->expectExceptionMessage('Error establishing a Redis connection');

        $this->cache->flush_group('foo');
    }

    public function testFailedSentinelDiscoveryDuringSelectiveFlushLetsRequestContinue(): void
    {
        if (
            !defined('WP_REDIS_SELECTIVE_FLUSH') || !WP_REDIS_SELECTIVE_FLUSH
            || !defined('WP_REDIS_PREFIX') || trim(WP_REDIS_PREFIX) === ''
        ) {
            $this->markTestSkipped('This test requires selective flushing with a non-empty prefix.');
        }

        $cache = $this->continuingCache();
        $this->setProperty($cache, 'redis', $this->unreachableSentinelClient());

        $this->assertFalse($cache->flush());
        $this->assertFalse($cache->redis_status());
    }

    public function testFailedLuaFlushOnPredisClusterLetsRequestContinue(): void
    {
        $this->loadPredis();

        $cache = $this->continuingCache();
        $cluster = new \Predis\Client(['tcp://127.0.0.1:1?timeout=0.1'], ['cluster' => 'predis']);
        $this->setProperty($cache, 'redis', $cluster);

        $result = $this->bound($cache, function () {
            return $this->execute_lua_script_on_cluster(function () {
                return $this->redis->eval('return 1', 0);
            });
        });

        $this->assertFalse($result);
        $this->assertFalse($cache->redis_status());
        $this->assertSame($cluster, $this->bound($cache, function () {
            return $this->redis;
        }));
    }

    public function testFailedReadSetsFoundToFalse(): void
    {
        $cache = $this->continuingCache();
        $this->breakConnection($cache);
        $this->setProperty($cache, 'reconnected', true); // Skip the reconnect-and-retry, so the read fails.

        $found = true;

        $this->assertFalse($cache->get('foo', 'default', true, $found));
        $this->assertFalse($found);
    }

    /**
     * A write that fails may or may not have reached Redis, so the old in-memory value
     * must not be returned for the rest of the request.
     *
     * @dataProvider failedWriteProvider
     */
    public function testFailedWriteRemovesKeyFromMemory(callable $write): void
    {
        $cache = $this->continuingCache();

        $this->assertTrue($cache->set('foo', 5));
        $this->assertSame(5, $cache->get('foo'));

        $this->breakConnection($cache);

        $write($cache);

        $this->assertFalse($cache->redis_status());
        $this->assertFalse($cache->get('foo'));
    }

    public static function failedWriteProvider(): array
    {
        return [
            'set' => [function ($cache) { $cache->set('foo', 6); }],
            'replace' => [function ($cache) { $cache->replace('foo', 6); }],
            'incr' => [function ($cache) { $cache->incr('foo'); }],
            'decr' => [function ($cache) { $cache->decr('foo'); }],
            'set_multiple' => [function ($cache) { $cache->set_multiple(['foo' => 6, 'bar' => 7]); }],
            'delete_multiple' => [function ($cache) { $cache->delete_multiple(['foo', 'bar']); }],
        ];
    }

    /**
     * Like core, adding a key that is already in memory fails without asking Redis.
     */
    public function testAddingKnownKeysSkipsRedis(): void
    {
        $cache = $this->continuingCache();

        $this->assertTrue($cache->set('foo', 5));
        $this->assertTrue($cache->set('bar', 6));

        // Any command sent to Redis from here on fails.
        $this->breakConnection($cache);

        $this->assertFalse($cache->add('foo', 7));
        $this->assertSame(['foo' => false, 'bar' => false], $cache->add_multiple(['foo' => 7, 'bar' => 8]));

        $this->assertTrue($cache->redis_status());
        $this->assertSame(5, $cache->get('foo'));
        $this->assertSame(6, $cache->get('bar'));
    }

    /**
     * A failed `add_multiple()` only forgets the keys it tried to write.
     */
    public function testFailedAddMultipleKeepsKnownKeysInMemory(): void
    {
        $cache = $this->continuingCache();

        $this->assertTrue($cache->set('foo', 5));

        $this->breakConnection($cache);

        $this->assertSame(['foo' => false, 'bar' => false], $cache->add_multiple(['foo' => 6, 'bar' => 7]));

        $this->assertFalse($cache->redis_status());
        $this->assertSame(5, $cache->get('foo'));
        $this->assertFalse($cache->get('bar'));
    }

    /**
     * Global groups keep the shared key prefix after an error, including groups registered
     * afterwards, so on multisite a value is still found after `switch_to_blog()`.
     */
    public function testGlobalGroupsStayGlobalAfterAnError(): void
    {
        $cache = $this->continuingCache();
        $this->breakConnection($cache);

        $this->assertFalse($cache->set('foo', 'bar'));
        $cache->add_global_groups(['global-after-error']);

        $this->assertTrue($this->bound($cache, function () {
            return $this->is_global_group('global-cache-test');
        }));
        $this->assertTrue($this->bound($cache, function () {
            return $this->is_global_group('global-after-error');
        }));
    }

    /**
     * Replaces the Redis client with one that throws on every command,
     * like a client whose server was stopped or stopped responding.
     */
    private function breakConnection(\WP_Object_Cache $cache): void
    {
        $this->setProperty($cache, 'redis', new class() {
            public function __call($name, $arguments)
            {
                throw new \Exception('Connection lost');
            }

            // Declared so the multi-key methods take their pipelined path.
            public function pipeline()
            {
                throw new \Exception('Connection lost');
            }
        });
    }

    /**
     * A Predis client that cannot connect, like one Predis disconnected after an error.
     */
    private function unreachablePredisClient(): \Predis\Client
    {
        $this->loadPredis();

        return new \Predis\Client(['host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.1]);
    }

    private function unreachableSentinelClient(): \Predis\Client
    {
        $this->loadPredis();

        return new \Predis\Client(
            ['tcp://127.0.0.1:1?timeout=0.1'],
            ['replication' => 'sentinel', 'service' => 'cache-primary']
        );
    }

    private function loadPredis(): void
    {
        if (!class_exists('Predis\Client')) {
            require_once dirname(__DIR__, 2).'/dependencies/predis/predis/autoload.php';
        }
    }

    private function continuingCache(): \WP_Object_Cache
    {
        $cache = new ContinuingCache();
        $cache->add_global_groups(['global-cache-test']);

        return $cache;
    }

    /**
     * @param mixed $value
     */
    private function setProperty(\WP_Object_Cache $cache, string $name, $value): void
    {
        $this->bound($cache, function () use ($name, $value) {
            $this->{$name} = $value;
        });
    }

    /**
     * Runs the callback with access to the cache's private and protected members.
     *
     * @return mixed
     */
    private function bound(\WP_Object_Cache $cache, \Closure $callback)
    {
        return \Closure::bind($callback, $cache, \WP_Object_Cache::class)();
    }
}

/**
 * An object cache that keeps going after a Redis error instead of showing the error screen,
 * like a request that finishes on the in-memory cache.
 */
class ContinuingCache extends \WP_Object_Cache
{
    protected function show_error_and_die(\Exception $exception)
    {
    }
}
