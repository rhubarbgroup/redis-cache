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

    /**
     * @dataProvider multiKeyCalls
     */
    public function testShowsErrorScreenWhenDiscardFails(string $method, array $args): void
    {
        $this->useClient($this->clientWithFailingDiscard());

        $this->assertErrorScreen($method, $args);
    }

    /**
     * @dataProvider multiKeyCalls
     */
    public function testShowsErrorScreenWhenPipelineFails(string $method, array $args): void
    {
        $this->useClient($this->clientWithFailingPipeline());

        $this->assertErrorScreen($method, $args);
    }

    public static function multiKeyCalls(): array
    {
        return [
            'set_multiple' => ['set_multiple', [['foo' => 'bar', 'baz' => 'qux']]],
            'add_multiple' => ['add_multiple', [['foo' => 'bar', 'baz' => 'qux']]],
            'delete_multiple' => ['delete_multiple', [['foo', 'baz']]],
        ];
    }

    /**
     * Asserts that the call shows the error screen and fires the error action once,
     * with the original error rather than the one from `discard()`.
     */
    private function assertErrorScreen(string $method, array $args): void
    {
        $messages = [];

        add_action(
            'redis_object_cache_error',
            function ($exception, $message) use (&$messages) {
                $messages[] = $message;
            },
            10,
            2
        );

        try {
            $this->cache->{$method}(...$args);
            $this->fail('The Redis error screen was not shown.');
        } catch (\WPDieException $exception) {
            $this->assertStringContainsString('Error establishing a Redis connection', $exception->getMessage());
        }

        $this->assertSame(['Connection lost'], $messages);
    }

    /**
     * A client whose pipeline fails on `exec()` and on `discard()`,
     * like PhpRedis after the connection dropped.
     */
    private function clientWithFailingDiscard(): object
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

        return new class($pipeline) {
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
    }

    /**
     * A client that fails to create a pipeline, like Relay after the connection dropped.
     */
    private function clientWithFailingPipeline(): object
    {
        return new class() {
            public function pipeline()
            {
                throw new \Exception('Connection lost');
            }

            public function __call($name, $arguments)
            {
                throw new \Exception('Connection lost');
            }
        };
    }

    /**
     * Replaces the Redis client of the cache under test.
     */
    private function useClient(object $client): void
    {
        $setClient = function ($client) {
            $this->redis = $client;
        };

        \Closure::bind($setClient, $this->cache, get_class($this->cache))($client);
    }
}
