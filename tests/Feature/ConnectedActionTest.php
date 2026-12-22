<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * @internal
 * @coversNothing
 */
class ConnectedActionTest extends TestCase
{
    /**
     * @var array<int, array{cache: \WP_Object_Cache, connected: bool}>
     */
    private $calls = [];

    public function set_up()
    {
        parent::set_up();

        if (!method_exists($this->cache, 'redis_status') || !$this->cache->redis_status()) {
            $this->markTestSkipped('This test requires the Redis object cache drop-in and a reachable Redis server.');
        }

        $this->calls = [];
    }

    public function tear_down()
    {
        remove_all_actions('redis_cache_dropin_connected');

        parent::tear_down();
    }

    public function testFiresOnceAfterConnectingWithTheCacheInstance(): void
    {
        add_action('redis_cache_dropin_connected', function ($cache) {
            $this->calls[] = ['cache' => $cache, 'connected' => $cache->redis_status()];
        });

        $cache = new \WP_Object_Cache();

        $this->assertCount(1, $this->calls);
        $this->assertSame($cache, $this->calls[0]['cache']);
        $this->assertTrue($this->calls[0]['connected']);
    }

    /**
     * The action runs before anything is read, so a site that served the request
     * without Redis can delete stale keys before the next request reads them.
     */
    public function testCallbackCanFlushBeforeTheFirstRead(): void
    {
        $this->assertTrue($this->cache->set('foo', 'stale'));

        add_action('redis_cache_dropin_connected', function ($cache) {
            $cache->flush();
        });

        $cache = new \WP_Object_Cache();

        $this->assertFalse($cache->get('foo', 'default', true));
    }

    public function testDoesNotFireWhenConnectingFails(): void
    {
        add_action('redis_cache_dropin_connected', function ($cache) {
            $this->calls[] = ['cache' => $cache, 'connected' => $cache->redis_status()];
        });

        $cache = new FailingConnectionCache();

        $this->assertSame([], $this->calls);
        $this->assertFalse($cache->redis_status());
    }
}

/**
 * An object cache whose connection fails, and that keeps going instead of showing the error screen.
 */
class FailingConnectionCache extends \WP_Object_Cache
{
    protected function connect($client, $parameters)
    {
        throw new \Exception('Connection refused');
    }

    protected function show_error_and_die(\Exception $exception)
    {
    }
}
