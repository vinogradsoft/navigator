<?php
declare(strict_types=1);

namespace Unit;

use FastRoute\RouteParser\Std;
use Navigator\BadParameterException;
use Navigator\FastRouteAdapter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type PlaceholderMap array<string, mixed>
 * @phpstan-type DynamicPathExpectation list<int|string>
 * @phpstan-type DynamicPathRow array{string, PlaceholderMap, DynamicPathExpectation}
 * @phpstan-type DynamicPathErrorRow array{string, PlaceholderMap}
 * @phpstan-type StaticPathRow array{string, string}
 * @phpstan-type StaticPathErrorRow array{string}
 */
class FastRouteAdapterTest extends TestCase
{
    private FastRouteAdapter $fastRouteAdapter;

    /**
     * @inheritDoc
     */
    public function setUp(): void
    {
        $this->fastRouteAdapter = new FastRouteAdapter();
    }

    /**
     * @param PlaceholderMap $placeholders
     * @param DynamicPathExpectation $expected
     */
    #[DataProvider('getData')]
    public function testBuildDynamicPath(string $pattern, array $placeholders, array $expected): void
    {
        $result = $this->fastRouteAdapter->buildDynamicPath($pattern, $placeholders);
        self::assertEquals($expected, $result);
    }

    public function testReusedPatternRechecksValuesAndOptionalParts(): void
    {
        $route = '/item[/{id:[0-9]{1,3}}-{slug}[.html]]';
        $adapter = $this->fastRouteAdapter;
        self::assertSame(['item', '0-{id}.html'], $adapter->buildDynamicPath(
            $route, ['id' => 0, 'slug' => '{id}', '.html' => true]
        ));
        self::assertSame('item', $adapter->buildStaticPath($route));
        self::assertSame(['item', '12-next'], $adapter->buildDynamicPath($route, ['id' => 12, 'slug' => 'next']));

        $this->expectException(BadParameterException::class);
        $adapter->buildDynamicPath($route, ['id' => 1234, 'slug' => 'next']);
    }

    public function testReusingRoutesAfterCacheEviction(): void
    {
        $adapter = $this->fastRouteAdapter;
        self::assertSame(['a', '1'], $adapter->buildDynamicPath('/a/{id}', ['id' => 1]));
        for ($i = 0; $i < 1024; ++$i) {
            $adapter->buildDynamicPath("/{id}/$i/{slug}", ['id' => 0, 'slug' => 'news']);
        }
        self::assertSame(['a', '2'], $adapter->buildDynamicPath('/a/{id}', ['id' => 2]));

        $this->expectException(BadParameterException::class);
        $adapter->buildDynamicPath('/a/{id}[/info]/extra', ['id' => 3]);
    }

    public function testEvictionPreservesNumericPatternKeys(): void
    {
        $adapter = $this->fastRouteAdapter;
        for ($i = 0; $i <= 256; ++$i) {
            $adapter->buildDynamicPath((string)$i);
        }

        self::assertSame(['0'], $adapter->buildDynamicPath('0'));
        self::assertSame(['255'], $adapter->buildDynamicPath('255'));
    }

    #[RunInSeparateProcess]
    public function testParsingNeedsNoMoreRecursionThanFastRoute(): void
    {
        // A previously cached JIT expression would ignore the interpreter's recursion limit.
        $pattern = '/item/{id:[0-9]{1,3}}';
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_get('pcre.recursion_limit');
        if ($jit === false || $limit === false) {
            self::markTestSkipped('Cannot configure PCRE.');
        }

        try {
            // Find the limit for this PCRE version.
            for ($depth = 1; $depth <= 64; ++$depth) {
                ini_set('pcre.recursion_limit', (string)$depth);
                if (preg_match('~' . Std::VARIABLE_REGEX . '~x', $pattern) === 1) {
                    break;
                }
            }
            $result = $this->fastRouteAdapter->buildDynamicPath($pattern, ['id' => 123]);
        } finally {
            ini_set('pcre.recursion_limit', $limit);
            ini_set('pcre.jit', $jit);
        }

        self::assertSame(['item', '123'], $result);
    }

    #[RunInSeparateProcess]
    public function testDispatcherParsingFailureCanBeRetriedAfterRestoringPcreLimits(): void
    {
        $pattern = '/test/{id:(?<=/)[0-9]+}';
        $jit = ini_set('pcre.jit', '0');
        $original = ini_get('pcre.backtrack_limit');
        if ($jit === false || $original === false) {
            self::markTestSkipped('Cannot configure PCRE.');
        }
        try {
            // The two parsers can exhaust their backtracking budgets at different limits.
            for ($limit = 1; $limit <= 24; ++$limit) {
                $adapter = new FastRouteAdapter();
                ini_set('pcre.backtrack_limit', (string)$limit);
                try {
                    $adapter->buildDynamicPath($pattern, ['id' => 12]);
                } catch (BadParameterException) {
                    // A constrained run may reject the pattern, but must leave the cache usable.
                }
                ini_set('pcre.backtrack_limit', $original);
                self::assertSame(['test', '12'], $adapter->buildDynamicPath($pattern, ['id' => 12]));
            }
        } finally {
            ini_set('pcre.backtrack_limit', $original);
            ini_set('pcre.jit', $jit);
        }
    }

    #[TestWith(['/item/{id}'])]
    #[TestWith(['/item/{id:\d+}'])]
    #[TestWith(['/item[/{id}]'])]
    public function testFailedParsingDoesNotPopulateTheCache(string $pattern): void
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        if ($limit === false) {
            self::markTestSkipped('Cannot change the PCRE backtrack limit.');
        }
        $error = null;
        try {
            $this->fastRouteAdapter->buildDynamicPath($pattern, ['id' => 3]);
        } catch (BadParameterException $exception) {
            $error = $exception->getMessage();
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame('Failed to parse route pattern.', $error);
        self::assertSame(['item', '3'], $this->fastRouteAdapter->buildDynamicPath($pattern, ['id' => 3]));
    }

    public function testSharedPatternKeepsEachLiteralPrefixAndSuffix(): void
    {
        $adapter = $this->fastRouteAdapter;
        $cores = ['[/{id}]', '{id}', '{id}[.json]', ''];
        foreach ($cores as $core) {
            $adapter->buildDynamicPath($core, ['id' => 0]);
        }
        for ($i = count($cores); $i < 256; ++$i) {
            $adapter->buildDynamicPath("/{id}/$i", ['id' => 0]);
        }

        self::assertSame(['a', '0'], $adapter->buildDynamicPath('/a[/{id}]', ['id' => 0]));
        self::assertSame('b', $adapter->buildStaticPath('/b[/{id}]'));
        self::assertSame(['c', '', '3'], $adapter->buildDynamicPath('/c/[/{id}]', ['id' => 3]));
        self::assertSame(['d4'], $adapter->buildDynamicPath('d{id}', ['id' => 4]));
        self::assertSame(['5'], $adapter->buildDynamicPath('{id}', ['id' => 5]));
        self::assertSame(['e6.html'], $adapter->buildDynamicPath('/e{id}.html', ['id' => 6]));
        self::assertSame(['f', '7', 'info'], $adapter->buildDynamicPath('/f/{id}/info', ['id' => 7]));
        self::assertSame(['g8'], $adapter->buildDynamicPath('/g{id}[.json]', ['id' => 8]));
        self::assertSame(['fixed', ''], $adapter->buildDynamicPath('/fixed/'));
        self::assertSame(['item', '9'], $adapter->buildDynamicPath('/item/{id:\d+}', ['id' => 9]));
        self::assertSame(['h10'], $adapter->buildDynamicPath('h{id}', ['id' => 10]));

        $this->expectException(BadParameterException::class);
        $adapter->buildStaticPath('/missing/{id}');
    }

    public function testSharedPatternDistinguishesRouteSlashesFromValues(): void
    {
        $adapter = $this->fastRouteAdapter;
        $params = ['path' => '/app/item'];
        self::assertSame(['/app', 'item'], $adapter->buildDynamicPath('{path:.+}', $params));
        for ($i = 1; $i < 256; ++$i) {
            $adapter->buildDynamicPath("/$i/{id}", ['id' => $i]);
        }
        self::assertSame(['/app', 'item.json'], $adapter->buildDynamicPath('/{path:.+}.json', $params));
        self::assertSame(['prefix', '', 'app', 'item'], $adapter->buildDynamicPath('/prefix/{path:.+}', $params));
        self::assertSame(['/app', 'item'], $adapter->buildDynamicPath('/{path:.+}', $params));
    }

    public function testLookaroundConstraintsKeepTheLiteralContextAtCapacity(): void
    {
        $adapter = $this->fastRouteAdapter;
        $constraint = '{name:(?<=a/)[a-z]+(?=\.csv)}';
        $params = ['name' => 'items'];
        for ($i = 0; $i < 256; ++$i) {
            $adapter->buildDynamicPath("/$i/{id}", ['id' => $i]);
        }
        self::assertSame(['a', 'items.csv'], $adapter->buildDynamicPath('/a/' . $constraint . '.csv', $params));
        $this->expectException(BadParameterException::class);
        $adapter->buildDynamicPath('/b/' . $constraint . '.csv', $params);
    }

    #[TestWith(['/u/{id}/{ id }'])]
    #[TestWith(['/u/{id}[/{id}]'])]
    #[TestWith(['/u/{id:\d+}/{id:\d+}'])]
    #[TestWith(['/u/{id:(\d+)}'])]
    #[TestWith(['/u[/{id:(?<value>\d+)}]'])]
    public function testInvalidRouteIsRejectedDuringCompilation(string $pattern): void
    {
        $this->expectException(BadParameterException::class);
        $this->fastRouteAdapter->buildDynamicPath($pattern, ['id' => 12]);
    }

    #[TestWith(['/u[/{id:(\d+)}]'])]
    #[TestWith(['/u[/{id:[a-z}]'])]
    #[TestWith(['/u[/{id:a~b}]'])]
    public function testInvalidConstraintIsRejectedEvenWhenOmitted(string $pattern): void
    {
        $this->expectException(BadParameterException::class);
        $this->fastRouteAdapter->buildStaticPath($pattern);
    }

    /**
     * @return list<DynamicPathRow>
     */
    public static function getData(): array
    {
        return [
            ['/user/{id:\d+}[/{name}]', ['id' => 1], ['user', 1]],
            ['/user/{id:\d+}[/{name}]', ['id' => 1, 'name' => 'test'], ['user', 1, 'test']],
            ['/user/{id:\d+}', ['id' => 1], ['user', 1]],
            ['/user/{id:\d+}/{name}', ['id' => 1, 'name' => 'test'], ['user', '1', 'test']],
            ['/user[/{id:\d+}[/{name}]]', ['id' => 1, 'name' => 'test'], ['user', 1, 'test']],
            ['/user[/{id:\d+}[/{name}]]', ['id' => 1,], ['user', 1]],
            ['/user[/{id:\d+}[/{name}]]', [], ['user']],
            ['/user/{name}/{id:[0-9]+}', ['name' => 'test', 'id' => 1,], ['user', 'test', 1]],
            ['/user/{name}/{id:[a-z]+}', ['id' => 'aaaaaaa', 'name' => 'test'], ['user', 'test', 'aaaaaaa']],

            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}]]]]', ['id' => 1, 'name' => 'test', 'ids' => 2, 'names' => 'tests'], ['user', '1', 'test', '2', 'tests']],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}]]]]', ['id' => 1, 'name' => 'test', 'ids' => 2,], ['user', '1', 'test', '2']],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}]]]]', ['id' => 1, 'name' => 'test'], ['user', '1', 'test']],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}]]]]', ['id' => 1], ['user', '1']],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}]]]]', [], ['user']],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['key' => 40, 'id' => 1, 'name' => 'test', 'ids' => 2, 'names' => 'tests'], ['user', '1', 'test', '2', 'tests', '40']],

            ['/test/{param}', ['param' => 'paramvalue'], ['test', 'paramvalue']],
            ['/test/{param1}/test2/{param2}', ['param1' => 'param1value', 'param2' => 'param2value'], ['test', 'param1value', 'test2', 'param2value']],
            ['/test/{param:\d+}', ['param' => 1], ['test', 1]],
            ['/test[/{param}]', ['param' => 'paramvalue'], ['test', 'paramvalue']],
            ['/test[/{param}]', [], ['test']],
            ['/{foo-bar}', ['foo-bar' => 'foo-barvalue'], ['foo-barvalue']],
            ['/{_foo:.*}', ['_foo' => '_foovalue'], ['_foovalue']],
            ['/te{ param }st', ['param' => 'paramvalue'], ['teparamvaluest']],
            ['/test/{ param : \d{1,9} }', ['param' => 1], ['test', '1']],
            [
                '/{name}:{empty:}{time:\d{2}:\d{2}}-{slug}.html',
                ['name' => 'slot', 'empty' => '', 'time' => '12:30', 'slug' => 'free'],
                ['slot:12:30-free.html'],
            ],

            ['[test]', ['test' => true], ['test']],
            ['[test]', ['test' => false], ['']],
            ['/{param}[opt]', ['param' => 'paramvalue', 'opt' => true], ['paramvalueopt']],
            ['/{param}[opt]', ['param' => 'paramvalue', 'opt' => false], ['paramvalue']],
            ['/{param}[opt]', ['param' => 'paramvalue'], ['paramvalue']],
            ['/{param}[opt]', ['param' => 'value', 'opt' => true], ['valueopt']],
            ['/{param:(?:\w+)}[opt]', ['param' => 'value', 'opt' => true], ['valueopt']],
            ['/{param}[opt]', ['param' => 'value', 'opt' => false], ['value']],
            ['/{param}[opt]', ['param' => 'value'], ['value']],
            ['/test[opt]', ['opt' => true], ['testopt']],
            ['/test[opt]', ['opt' => false], ['test']],
        ];
    }

    /**
     * @param PlaceholderMap $placeholders
     */
    #[DataProvider('getBadData')]
    public function testBuildDynamicPathException(string $pattern, array $placeholders): void
    {
        $this->expectException(BadParameterException::class);
        $this->fastRouteAdapter->buildDynamicPath($pattern, $placeholders);
    }

    /**
     * @return list<DynamicPathErrorRow>
     */
    public static function getBadData(): array
    {
        return [
            ['/user/{id:\d+}[/{name}]', []],
            ['/user/{id:\d+}', ['f' => 1]],
            ['/user/{id:\d+}/{test}', ['test' => 1]],
            ['/user/{id:\d+}', ['ids' => 1]],
            ['/user/{name}', []],
            ['/user/{name}', ['ids' => 1]],
            ['/{name:}', ['name' => 'nonempty']],
            ['/{name}', ['name' => '']],
            ['/user/{name}', ['names' => 'test']],
            ['/user/{id:\d+}/{ids:\d+}[/{name}]', ['id' => 1]],
            ['/user/{id:\d+}/{ids:\d+}[/{name}]', ['ids' => 1]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['name' => 'test', 'ids' => 2, 'names' => 'tests', 'key' => 40,]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['ids' => 2, 'names' => 'tests', 'key' => 40,]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['names' => 'tests', 'key' => 40,]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['key' => 40,]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]', ['key' => 40,]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['id' => 1, 'ids' => 2, 'names' => 'tests', 'key' => 'key',]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['id' => 1, 'name' => 'test', 'names' => 'tests', 'key' => 'key',]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['id' => 1, 'name' => 'test', 'ids' => 2, 'key' => 'key',]],
            ['/user[/{id:\d+}[/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]]', ['id' => 1, 'name' => 'test', 'key' => 'key',]],
            ['/user[/{id:\d+}][/{name}[/{ids:\d+}[/{names}/{key:\d+}]]]', ['id' => 1, 'name' => 'test', 'key' => 'key',]],
            ['/user/[/{name}]/{id:\d+}', ['id' => 1]],
            ['/user/[/{name}]/{id:\d+}', []],
            ['/user/[/{name}]/{id:\d+}', ['id' => 1, 'name' => 'name']],
            ['/user/[/{name}]/{id:\d+}', []],
            ['/user/[/{name}][/{id:\d+}]', ['id' => 1, 'name' => 'name']],
            ['/user/[/{name}][/{id:\d+}]', ['name' => 'name']],
            ['/user/[/{name}][/{id:\d+}]', []],
            ['/test[opt', []],
            ['/test[opt', ['opt' => true,]],
            ['/test[opt', ['opt' => false,]],
            ['/test[opt[opt2]', ['opt' => true, 'opt2' => true,]],
            ['/test[opt[opt2]', ['opt' => true, 'opt2' => false,]],
            ['/test[opt[opt2]', ['opt' => false, 'opt2' => true,]],
            ['/testopt]', []],
            ['/test[]', []],
            ['/test[[opt]]', ['opt' => true]],
            ['[[test]]', ['test' => true]],
            ['/test[/opt]/required', ['opt' => true]],
        ];
    }

    #[DataProvider('getStaticData')]
    public function testBuildStaticPath(string $pattern, string $expected): void
    {
        $result = $this->fastRouteAdapter->buildStaticPath($pattern);
        self::assertEquals($expected, $result);
    }

    /**
     * @return list<StaticPathRow>
     */
    public static function getStaticData(): array
    {
        return [
            ['[test]', ''],
            ['', ''],
            ['/test', 'test'],
            ['///test', '//test'],
            ['///test[/{param}]', '//test'],
            ['/test/test2', 'test/test2'],
            ['/test[opt]', 'test'],
            ['/test[/{param}]', 'test'],
        ];
    }

    #[DataProvider('getBadStaticData')]
    public function testBuildStaticPathException(string $pattern): void
    {
        $this->expectException(BadParameterException::class);
        $this->fastRouteAdapter->buildStaticPath($pattern);
    }

    /**
     * @return list<StaticPathErrorRow>
     */
    public static function getBadStaticData(): array
    {
        return [
            ['/user/{id:\d+}'],
            ['/user/{id:\d+}/{name}'],
            ['/user/{name}/{id:[0-9]+}'],
            ['/user/{name}/{id:[a-z]+}'],

            ['/test/{param}'],
            ['/test/{param1}/test2/{param2}'],
            ['/test/{param:\d+}'],
            ['/{foo-bar}'],
            ['/{_foo:.*}'],
            ['/te{ param }st'],
            ['/test/{ param : \d{1,9} }'],
            ['/{param}[opt]'],
        ];
    }
}
