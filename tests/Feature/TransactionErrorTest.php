<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * @internal
 * @coversNothing
 */
class TransactionErrorTest extends TestCase
{
    public function set_up()
    {
        parent::set_up();

        if (!method_exists($this->cache, 'redis_status') || !$this->cache->redis_status()) {
            $this->markTestSkipped('This test requires the Redis object cache drop-in and a reachable Redis server.');
        }
    }

    public function testSetMultipleShowsErrorScreenWhenDiscardFails(): void
    {
        $this->breakConnection();

        $this->expectErrorScreen();

        $this->cache->set_multiple(['foo' => 'bar', 'baz' => 'qux']);
    }

    public function testAddMultipleShowsErrorScreenWhenDiscardFails(): void
    {
        $this->breakConnection();

        $this->expectErrorScreen();

        $this->cache->add_multiple(['foo' => 'bar', 'baz' => 'qux']);
    }

    public function testDeleteMultipleShowsErrorScreenWhenDiscardFails(): void
    {
        $this->breakConnection();

        $this->expectErrorScreen();

        $this->cache->delete_multiple(['foo', 'baz']);
    }

    private function expectErrorScreen(): void
    {
        add_action(
            'redis_object_cache_error',
            function ($exception, $message) {
                $this->assertSame('Connection lost', $message);
            },
            10,
            2
        );

        $this->expectException(\WPDieException::class);
        $this->expectExceptionMessage('Error establishing a Redis connection');
    }

    /**
     * Replaces the Redis client with one whose pipeline fails on `exec()`,
     * and whose `discard()` fails as well, like a dropped connection.
     */
    private function breakConnection(): void
    {
        $pipeline = new class() {
            public function exec()
            {
                throw new \Exception('Connection lost');
            }

            public function discard()
            {
                throw new \Exception('Connection lost again');
            }

            public function __call($name, $arguments)
            {
                return $this;
            }
        };

        $client = new class($pipeline) {
            private $pipeline;

            public function __construct($pipeline)
            {
                $this->pipeline = $pipeline;
            }

            public function pipeline()
            {
                return $this->pipeline;
            }

            public function __call($name, $arguments)
            {
                throw new \Exception('Connection lost');
            }
        };

        $setClient = function ($client) {
            $this->redis = $client;
        };

        \Closure::bind($setClient, $this->cache, get_class($this->cache))($client);
    }
}
