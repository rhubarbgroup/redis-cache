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
