<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use Compass\DefaultUrlStrategy;
use Compass\Url;
use Navigator\ArrayRulesProvider;
use Navigator\FastRouteAdapter;
use Navigator\UrlBuilder;

require dirname(__DIR__) . '/vendor/autoload.php';

// Run with XDEBUG_MODE=off php -d opcache.enable_cli=1 tests/benchmark.php [iterations]
$iterations = max(1, (int)($argv[1] ?? 50_000));
$rounds = 7;
$rules = [
    'about' => '/about/team',
    'user' => '/user/{id:\d+}',
    'post' => '/{lang}/posts/{id:\d+}[/{slug}[.html]]',
];
// Compare shared placeholders with more distinct patterns than fit in the cache.
for ($i = 0; $i < 1024; ++$i) {
    $rules["item$i"] = "/items/$i/{id}";
    $rules["detail$i"] = "/items/{id}/$i/{slug}";
}
$provider = new ArrayRulesProvider($rules);
$builder = new UrlBuilder('https://example.test', $provider);
$idnBuilder = new UrlBuilder('https://пример.рф', $provider);
$injected = new UrlBuilder('https://example.test', $provider, url: Url::createBlank());
$strategy = new class extends DefaultUrlStrategy {};
$custom = new UrlBuilder(
    'https://example.test', $provider,
    url: Url::createBlank(updateStrategy: $strategy),
    externalUrl: Url::createBlank(updateStrategy: $strategy),
);
$adapter = new FastRouteAdapter();

$cases = [
    'Adapter only' => static fn(int $i) => $adapter->buildDynamicPath($rules['user'], ['id' => $i]),
    'Static' => static fn(int $i) => $builder->build('/about'),
    'Dynamic' => static fn(int $i) => $builder->build('/user', ['id' => $i]),
    'Injected URL' => static fn(int $i) => $injected->build('/user', ['id' => $i]),
    'Injected strategy' => static fn(int $i) => $custom->build('/user', ['id' => $i]),
    'Absolute' => static fn(int $i) => $builder->build('user', ['id' => $i], true),
    'Absolute IDN' => static fn(int $i) => $idnBuilder->build('user', ['id' => $i, ':idn' => true], true),
    'Nested optionals' => static fn(int $i) => $builder->build('/post', [
        'lang' => 'en', 'id' => $i, 'slug' => 'Hello world', '.html' => true,
    ]),
    'Query and fragment' => static fn(int $i) => $builder->build('/user', [
        'id' => $i, '?' => ['page' => $i, 'q' => 'a b'], '#' => 'top',
    ]),
    '1024 routes' => static fn(int $i) => $builder->build('item' . ($i % 1024), ['id' => $i]),
    '1024 distinct patterns' => static fn(int $i) => $builder->build('detail' . ($i % 1024), [
        'id' => $i, 'slug' => 'news',
    ]),
    'Adapter 1024 distinct' => static fn(int $i) => $adapter->buildDynamicPath($rules['detail' . ($i % 1024)], [
        'id' => $i, 'slug' => 'news',
    ]),
    'Adapter mixed' => static fn(int $i) => $adapter->buildDynamicPath(
        $rules[($i % 10 === 0 ? 'detail' : 'item') . ($i % 1024)],
        ['id' => $i, 'slug' => 'news']
    ),
    'New builder + URL' => static fn(int $i) => (new UrlBuilder('https://example.test', $provider))
        ->build('/user', ['id' => $i]),
    'External' => static fn(int $i) => $builder->buildExternal([
        ':scheme' => 'https', ':host' => 'example.test', ':path' => ['item', $i], '?' => ['q' => $i],
    ]),
    'External from source' => static fn(int $i) => $builder->buildExternal([
        ':src' => "https://example.test/items/$i?a=b", '#' => 'top',
    ]),
    'Source with strategy' => static fn(int $i) => $custom->buildExternal([
        ':src' => "https://example.test/items/$i?a=b", '#' => 'top',
    ]),
];

printf(
    "PHP %s, FastRoute %s, median of %d rounds of %d calls\n",
    PHP_VERSION, InstalledVersions::getPrettyVersion('nikic/fast-route'), $rounds, $iterations
);
foreach ($cases as $name => $build) {
    for ($i = 0; $i < 2000; ++$i) {
        $build($i);
    }

    $samples = [];
    for ($round = 0; $round < $rounds; ++$round) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $build($i);
        }
        $samples[] = (hrtime(true) - $start) / $iterations;
    }
    sort($samples);
    $ns = $samples[intdiv($rounds, 2)];
    printf("%-22s %8.1f ns/call %10.0f calls/s\n", $name, $ns, 1e9 / $ns);
}
