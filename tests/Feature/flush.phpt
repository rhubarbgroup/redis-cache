--TEST--
Group and selective flushes match literal names and preserve protected groups
--FILE--
<?php

use PHPUnit\Framework\Assert;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Load the Redis drop-in in its own process, independently of the WordPress runtime cache.
define('ABSPATH', __DIR__);
define('WP_REDIS_SELECTIVE_FLUSH', true);
define('WP_REDIS_CLIENT', getenv('WP_REDIS_CLIENT') ?: 'phpredis');
define('WP_REDIS_PLUGIN_PATH', dirname(__DIR__, 2));
$namespace = '{flush-' . bin2hex(random_bytes(6)) . '}';
define('WP_REDIS_PREFIX', $namespace . "O'Brien*?[ab]\\");

if (getenv('GH_REDIS_CLUSTER')) {
    define('WP_REDIS_CLUSTER', ['tcp://127.0.0.1:6379']);
} elseif (getenv('WP_REDIS_PATH')) {
    define('WP_REDIS_SCHEME', 'unix');
    define('WP_REDIS_PATH', getenv('WP_REDIS_PATH'));
}

require dirname(__DIR__, 2) . '/includes/object-cache.php';

function is_multisite() {
    return $GLOBALS['multisite'];
}

$table_prefix = 'wp_';
$blog_id = 1;
$multisite = false;
$cache = new WP_Object_Cache();
$redis = $cache->redis_instance();

$group = "editor's-picks*";
$target = $cache->build_key('one', $group);
$sibling = $cache->build_key('one', "editor's-picks-archive");
$outside = str_replace("O'Brien*", "O'Brien-archive", $sibling);
foreach ([$target, $sibling, $outside] as $key) {
    $redis->setex($key, 60, 'value');
}

$cache->flush_group($group);
Assert::assertFalse((bool) $redis->exists($target));
Assert::assertTrue((bool) $redis->exists($sibling));

$cache->flush();
Assert::assertFalse((bool) $redis->exists($sibling));
Assert::assertTrue((bool) $redis->exists($outside));

$multisite = true;
$cache = new WP_Object_Cache();
$blog1 = $cache->build_key('one', $group);
$cache->switch_to_blog(2);
$blog2 = $cache->build_key('one', $group);
$protected = $cache->build_key('one', 'keep[1]');
$ordinary = $cache->build_key('one', 'keep1');
foreach ([$blog1, $blog2, $protected, $ordinary] as $key) {
    $redis->setex($key, 60, 'value');
}

$cache->flush_group($group);
Assert::assertFalse((bool) $redis->exists($blog1));
Assert::assertFalse((bool) $redis->exists($blog2));
Assert::assertTrue((bool) $redis->exists($ordinary));

$cache->add_unflushable_groups(['keep[1]']);
$cache->flush();
Assert::assertTrue((bool) $redis->exists($protected));
Assert::assertFalse((bool) $redis->exists($ordinary));
Assert::assertTrue((bool) $redis->exists($outside));

echo "OK\n";
?>
--EXPECT--
OK
