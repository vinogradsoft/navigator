<?php
declare(strict_types=1);

namespace Test\Unit\UrlBuilder;

use Compass\DefaultUrlStrategy;
use Compass\Exception\InvalidUrlException;
use Compass\Path;
use Compass\Query;
use Compass\Url;
use FastRoute\DataGenerator;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Navigator\Adapter;
use Navigator\ArrayRulesProvider;
use Navigator\BadParameterException;
use Navigator\FastRouteAdapter;
use Navigator\RoutConfigurationException;
use Navigator\RulesProvider;
use Navigator\UrlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Test\Cases\Dummy\ReferralUrlStrategy;
use function FastRoute\simpleDispatcher;

final class RouteRoundTripTest extends TestCase
{
    private function builder(string $pattern): UrlBuilder
    {
        return new UrlBuilder('https://example.test', new ArrayRulesProvider(['r' => $pattern]));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $expectedParams
     */
    #[DataProvider('validRoutes')]
    public function testGeneratedUrlMatchesItsRoute(
        string $pattern,
        array $params,
        string $expected,
        array $expectedParams
    ): void {
        $builder = $this->builder($pattern);
        $url = $builder->build('/r', $params);
        self::assertSame($expected, $url);
        self::assertSame('https://example.test' . $expected, $builder->build('r', $params, true));
        $router = simpleDispatcher(static function (RouteCollector $routes) use ($pattern): void {
            $routes->addRoute('GET', $pattern, 'r');
        });
        $path = parse_url($url, PHP_URL_PATH);
        self::assertIsString($path);
        self::assertSame([Dispatcher::FOUND, 'r', $expectedParams], $router->dispatch('GET', rawurldecode($path)));
    }

    public function testGroupPositionDispatcherPreservesAnEmptyPlaceholder(): void
    {
        $pattern = '/files/{path:.*}';
        $url = $this->builder($pattern)->build('/r', ['path' => '']);
        $router = simpleDispatcher(static function (RouteCollector $routes) use ($pattern): void {
            $routes->addRoute('GET', $pattern, 'files');
        }, [
            'dataGenerator' => DataGenerator\GroupPosBased::class,
            'dispatcher' => Dispatcher\GroupPosBased::class,
        ]);
        self::assertSame('/files/', $url);
        self::assertSame([Dispatcher::FOUND, 'files', ['path' => '']], $router->dispatch('GET', $url));
    }

    /** @return list<array{string, array<string, mixed>, string, array<string, string>}> */
    public static function validRoutes(): array
    {
        return [
            ['/{id:\d+}', ['id' => 0], '/0', ['id' => '0']],
            ['/user[/{id:\d+}]', ['id' => '0'], '/user/0', ['id' => '0']],
            ['/[{lang}]', ['lang' => 'en'], '/en', ['lang' => 'en']],
            ['/blog/', [], '/blog/', []],
            ['/blog/', ['?' => 'page=2'], '/blog/?page=2', []],
            ['//', [], '/%2F', []],
            ['///blog', [], '/%2F%2Fblog', []],
            ['//blog[/{id}]', [], '/%2Fblog', []],
            ['//blog[/{id}]', ['id' => 0], '/%2Fblog/0', ['id' => '0']],
            ['///{path:.+}', ['path' => '/item'], '/%2F%2F%2Fitem', ['path' => '/item']],
            ['/category[/full]', ['?' => ['p' => 0]], '/category?p=0', []],
            ['/category[/full]', ['/full' => true], '/category/full', []],
            ['/category[/full]', ['/full' => false], '/category', []],
            ['/post/{a}/{b}', ['a' => '{b}', 'b' => 'red'], '/post/%7Bb%7D/red', ['a' => '{b}', 'b' => 'red']],
            ['/post/{cat:news|docs}', ['cat' => 'news'], '/post/news', ['cat' => 'news']],
            ['/post/{cat:(?:news|docs)}', ['cat' => 'docs'], '/post/docs', ['cat' => 'docs']],
            ['/post/{cat:[()a-z]+}', ['cat' => '(docs)'], '/post/%28docs%29', ['cat' => '(docs)']],
            ['/foo/{x:(?<=/)bar}', ['x' => 'bar'], '/foo/bar', ['x' => 'bar']],
            ['/export/{name:[^/]+(?=\.csv)}.csv', ['name' => 'report'], '/export/report.csv', ['name' => 'report']],
            ['/a[/{lang:(?<=/)[a-z]+}]', [], '/a', []],
            ['/a[/{lang:(?<=/)[a-z]+}]', ['lang' => 'en'], '/a/en', ['lang' => 'en']],
            ['/list[{tag:(?=new)new}]', ['tag' => 'new'], '/listnew', ['tag' => 'new']],
            ['/list[{tag:(?=new)new}]', [], '/list', []],
            ['/page/{id:\d++}/items', ['id' => 42], '/page/42/items', ['id' => '42']],
            ['/{slug:[^/.]+}[.html]', ['slug' => 'news', '.html' => true], '/news.html', ['slug' => 'news']],
            ['/a/{p}', ['p' => 'a ?#%', '#' => '0'], '/a/a%20%3F%23%25#0', ['p' => 'a ?#%']],
            ['/files/{path:.+}', ['path' => 'a/b'], '/files/a/b', ['path' => 'a/b']],
            ['/{path:.+}', ['path' => '/'], '/%2F', ['path' => '/']],
            ['/{path:.+}', ['path' => '/app/a b'], '/%2Fapp/a%20b', ['path' => '/app/a b']],
            ['/[{path:.+}]', ['path' => '//cdn.test/image'], '/%2F%2Fcdn.test/image', ['path' => '//cdn.test/image']],
            ['[/{path:.+}]', ['path' => '/a'], '/%2Fa', ['path' => '/a']],
            ['/{lang:[a-z]*}/items', ['lang' => ''], '/%2Fitems', ['lang' => '']],
            ['/files/{path:.+}', ['path' => '/a/b'], '/files//a/b', ['path' => '/a/b']],
            ['/prefix[/{n:\d+}[.html]]', ['n' => 0, '.html' => true], '/prefix/0.html', ['n' => '0']],
        ];
    }

    public function testSlashesAtTheStartOfAValueRemainInTheFirstSegment(): void
    {
        $rules = new ArrayRulesProvider(['file' => '/{path:.+}']);
        $url = Url::createBlank();
        $builder = new UrlBuilder('https://example.test', $rules, url: $url);
        $params = ['path' => '//cdn.test/file', '?' => ['a' => 'b'], '#' => 'top'];
        $expected = '%2F%2Fcdn.test/file?a=b#top';
        self::assertSame($expected, $builder->build('file', $params));
        self::assertSame('/' . $expected, $builder->build('/file', $params));
        self::assertSame('https://example.test/' . $expected, $builder->build('file', $params, true));
        self::assertSame(['//cdn.test', 'file'], $url->getAll()[Url::PATH]);
    }

    public function testRepeatedLiteralSlashesNeverStartANetworkPathReference(): void
    {
        $rules = new ArrayRulesProvider(['route' => '///blog[/{id}]']);
        foreach ([null, Url::createBlank()] as $url) {
            $builder = new UrlBuilder('https://example.test', $rules, url: $url);
            self::assertSame('%2F%2Fblog', $builder->build('route'));
            self::assertSame('/%2F%2Fblog', $builder->build('/route'));
            self::assertSame('https://example.test/%2F%2Fblog', $builder->build('route', [], true));
            self::assertSame('%2F%2Fblog/0', $builder->build('route', ['id' => 0]));
        }
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('invalidRoutes')]
    public function testInvalidValuesAreRejected(string $pattern, array $params): void
    {
        $this->expectException(BadParameterException::class);
        $this->builder($pattern)->build('/r', $params);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDefaultRenderingMatchesCompassAcrossSuccessiveBuilds(bool $withStrategy): void
    {
        $base = 'https://a%2Fb:p%40ss@пример.рф:8443/old?discard=1#old';
        $rules = new ArrayRulesProvider([
            'root' => '/',
            'static' => '///путь//a%2Fb ?#/',
            'dynamic' => '/files/{path:.+}',
        ]);
        $strategies = $withStrategy ? ['referral' => new ReferralUrlStrategy()] : [];
        $standard = new UrlBuilder($base, $rules, $strategies);
        $url = Url::createBlank();
        $reference = new UrlBuilder($base, $rules, $strategies, $url);

        foreach ([
            ['static', null],
            ['root', []],
            ['root', ['?' => ['a.b' => 0, 'items' => ['a b', 'c']], '#' => '0']],
            ['dynamic', ['path' => '/a/b', ':idn' => true, ':strategy' => $withStrategy ? 'referral' : null]],
            ['dynamic', ['path' => '0', ':idn' => true, '?' => 'x.y=1&x_y=2&tags[]=a+b&tags[]=c%2Fd']],
            ['static', ['?' => 'x.y=1&x_y=2']],
            ['root', ['?' => '', ':idn' => true]],
            ['static', []],
            ['dynamic', ['path' => '0', '?' => ['skip' => null], '#' => '']],
            ['dynamic', ['path' => 'a%2Fb//c #/', '#' => 'мёд?']],
        ] as [$name, $params]) {
            foreach ([$name, '/' . $name] as $route) {
                foreach ([false, true] as $absolute) {
                    self::assertSame(
                        $reference->build($route, $params, $absolute),
                        $standard->build($route, $params, $absolute)
                    );
                }
            }
        }
        self::assertSame('files/a%252Fb//c%20%23/', $url->getPath());
    }

    public function testPatternIsResolvedOnEveryBuild(): void
    {
        $rules = new class implements RulesProvider {
            public string $pattern = '/first/{id}';

            public function getPattern(string $name): string
            {
                return $this->pattern;
            }
        };
        $builder = new UrlBuilder('https://example.test', $rules);
        self::assertSame('/first/1', $builder->build('/item', ['id' => 1]));
        $rules->pattern = '/second/{id}';
        self::assertSame('/second/2', $builder->build('/item', ['id' => 2]));
    }

    public function testReinitializingWithAnInjectedUrlDiscardsThePreviousBase(): void
    {
        $rules = new ArrayRulesProvider(['items' => '/items']);
        $builder = new UrlBuilder('https://first.test', $rules);
        $url = Url::createBlank();
        $builder->__construct('https://second.test', $rules, url: $url);

        self::assertSame('https://second.test/items', $builder->build('items', null, true));
        self::assertSame('/items', $builder->build('/items'));
        self::assertSame('/items', $url->getPath());
    }

    public function testReinitializingDiscardsTheConvertedBase(): void
    {
        $rules = new ArrayRulesProvider(['items' => '/items']);
        $builder = new UrlBuilder('https://пример.рф/old?old=1#old', $rules);
        self::assertSame('https://xn--e1afmkfd.xn--p1ai/items', $builder->build('items', [':idn' => true], true));

        $builder->__construct('https://second.test', $rules);
        self::assertSame('https://second.test/items', $builder->build('items', [':idn' => true], true));
    }

    public function testRouteFailurePrecedesIdnConversion(): void
    {
        $builder = $this->builder('/item/{id}');
        $limit = ini_set('pcre.backtrack_limit', '0');
        if ($limit === false) {
            self::markTestSkipped('Cannot change the PCRE backtrack limit.');
        }

        $error = null;
        try {
            $builder->build('r', [':idn' => true], true);
        } catch (BadParameterException $exception) {
            $error = $exception->getMessage();
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame('Failed to parse route pattern.', $error);
        self::assertSame('https://example.test/item/3', $builder->build('r', ['id' => 3, ':idn' => true], true));
    }

    #[TestWith([false, 'items?page=2'])]
    #[TestWith([true, 'https://xn--e1afmkfd.xn--p1ai/items?page=2'])]
    public function testOptionsAreReadAfterResolvingTheRoute(bool $absolute, string $expected): void
    {
        $rules = new class implements RulesProvider {
            /** @var array<string, int> */
            public array $query = [];
            public bool $idn = false;

            public function getPattern(string $name): string
            {
                $this->query['page'] = 2;
                $this->idn = true;
                return '/items';
            }
        };
        $builder = new UrlBuilder('https://пример.рф', $rules);
        $params = ['?' => &$rules->query, ':idn' => &$rules->idn];
        self::assertSame($expected, $builder->build('items', $params, $absolute));
    }

    public function testInvalidFragmentIsRejectedBeforeSerializingTheQuery(): void
    {
        $type = new \ReflectionClass(new class {
            public int $id;
        });
        $lazy = $type->newLazyGhost(static function (): void {
            throw new \LogicException('The query should not be evaluated.');
        });

        $this->expectException(BadParameterException::class);
        $this->expectExceptionMessage('The # placeholder must be a string.');
        $this->builder('/items')->build('r', ['?' => ['item' => $lazy], '#' => false]);
    }

    #[TestWith(['#'])]
    #[TestWith(['?'])]
    public function testPlaceholderValidationOrderDoesNotDependOnTheUrlInstance(string $key): void
    {
        $rules = new ArrayRulesProvider(['items' => '/items']);
        foreach ([null, Url::createBlank()] as $url) {
            $builder = new UrlBuilder('https://example.test', $rules, url: $url);
            try {
                $builder->build('items', [$key => false, ':idn' => 'invalid'], true);
                self::fail('Expected an invalid placeholder.');
            } catch (BadParameterException $exception) {
                self::assertSame("The $key placeholder must be a string.", $exception->getMessage());
            }
        }
    }

    public function testDefaultBuildReleasesQueryObjectsFromThePreviousBuild(): void
    {
        $builder = $this->builder('/items');
        $item = (object)['id' => 1];
        $reference = \WeakReference::create($item);
        $builder->build('r', [':idn' => true, '?' => ['item' => $item]], true);
        unset($item);

        self::assertSame('/items', $builder->build('/r'));
        self::assertNull($reference->get());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBuildingALinkWhileSerializingTheQueryKeepsBothUrlsIndependent(bool $withStrategy): void
    {
        $rules = new ArrayRulesProvider(['items' => '/items', 'details' => '/details']);
        $strategies = $withStrategy ? ['referral' => new ReferralUrlStrategy()] : [];
        $builder = new UrlBuilder('https://пример.рф', $rules, $strategies);
        $nested = null;
        $type = new \ReflectionClass(new class {
            public int $id = 5;
        });
        $item = $type->newLazyGhost(static function () use ($builder, &$nested): void {
            $nested = $builder->build('details', ['?' => 'page=2'], true);
        });

        $outer = $builder->build('items', [
            '?' => ['item' => $item], '#' => 'private', ':idn' => true,
            ':strategy' => $withStrategy ? 'referral' : null,
        ], true);

        self::assertSame('https://пример.рф/details?page=2', $nested);
        $referral = $withStrategy ? '&refid=222' : '';
        self::assertSame("https://xn--e1afmkfd.xn--p1ai/items?item%5Bid%5D=5{$referral}#private", $outer);
    }

    public function testNestedBuildDuringRouteLookupDoesNotChangeTheInjectedUrl(): void
    {
        $rules = new class implements RulesProvider {
            public UrlBuilder $builder;

            public function getPattern(string $name): string
            {
                if ($name === 'items') {
                    $this->builder->build('details', ['?' => ['page' => 2], '#' => 'nested']);
                }
                return '/' . $name;
            }
        };
        $url = Url::createBlank();
        $rules->builder = new UrlBuilder('https://example.test', $rules, url: $url);

        self::assertSame('https://example.test/items', $rules->builder->build('items', null, true));
        self::assertSame('https://example.test/items', $url->getSource());
    }

    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function testNestedBuildDuringForceUnlockPreservesOuterUrl(bool $external, bool $injected): void
    {
        $strategy = new class($external) extends DefaultUrlStrategy {
            public UrlBuilder $builder;
            public ?string $nested = null;

            public function __construct(private bool $external) {}

            public function forceUnlockMethod(
                bool &$schemeState, int &$authoritySate, int &$relativeUrlState, array $items,
                array $pathItems, array $queryItems, bool $updateAbsoluteUrl, ?string $suffix = null
            ): void {
                if (isset($queryItems['page'])) {
                    $this->nested = $this->external
                        ? $this->builder->buildExternal([':src' => 'https://cdn.test/details'])
                        : $this->builder->build('details', null, true);
                }
            }
        };
        $url = Url::createBlank(updateStrategy: $injected ? $strategy : null);
        $original = $url->getUpdateStrategy();
        $builder = new UrlBuilder(
            'https://example.test',
            new ArrayRulesProvider(['items' => '/items', 'details' => '/details']),
            $injected ? [] : ['nested' => $strategy],
            url: $external ? null : $url,
            externalUrl: $external ? $url : null,
        );
        $strategy->builder = $builder;
        $options = ['?' => ['page' => 2], '#' => 'top', ':strategy' => $injected ? null : 'nested'];
        $outer = $external
            ? $builder->buildExternal([':src' => 'https://cdn.test/items?old=1'] + $options)
            : $builder->build('items', $options, true);

        $base = $external ? 'https://cdn.test' : 'https://example.test';
        self::assertSame($base . '/details', $strategy->nested);
        self::assertSame($base . '/items?page=2#top', $outer);
        self::assertSame($outer, $url->getSource());
        self::assertSame($original, $url->getUpdateStrategy());
    }

    public function testExternalPathValueCanBuildAnotherExternalUrl(): void
    {
        $builder = $this->builder('/');
        $value = new class($builder) implements \Stringable {
            public function __construct(private UrlBuilder $builder) {}

            public function __toString(): string
            {
                return $this->builder->buildExternal([':src' => 'https://cdn.test/image']);
            }
        };

        self::assertSame(
            'https://example.test/preview/https%3A%2F%2Fcdn.test%2Fimage?size=2',
            $builder->buildExternal([':src' => 'https://example.test?size=2', ':path' => ['preview', $value]])
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSharedUrlUsesTheInternalBaseDuringAndAfterAnExternalBuild(bool $separateBuilders): void
    {
        $url = Url::createBlank();
        $builder = new UrlBuilder(
            'https://example.test:8443/old?discard=1',
            new ArrayRulesProvider(['items' => '/items']),
            url: $url,
            externalUrl: $separateBuilders ? null : $url,
        );
        $externalBuilder = $separateBuilders
            ? new UrlBuilder('https://other.test', new ArrayRulesProvider([]), externalUrl: $url)
            : $builder;
        $value = new class($builder) implements \Stringable {
            public function __construct(private UrlBuilder $builder) {}

            public function __toString(): string
            {
                return $this->builder->build('items', null, true);
            }
        };

        $internal = 'https://example.test:8443/items';
        $external = $externalBuilder->buildExternal([':src' => 'https://cdn.test', ':path' => ['preview', $value]]);
        self::assertSame('https://cdn.test/preview/' . rawurlencode($internal), $external);
        self::assertSame($external, $url->getSource());
        self::assertSame($internal, $builder->build('items', null, true));
        self::assertSame($internal, $url->getSource());
    }

    public function testBuildersSharingAnInjectedUrlKeepTheirOwnBase(): void
    {
        $url = Url::createBlank();
        $rules = new ArrayRulesProvider(['items' => '/items']);
        $first = new UrlBuilder('https://example.test', $rules, url: $url);
        $first->build('items', null, true);
        $firstComponents = $url->getAll();
        $second = new UrlBuilder('https://user:pass@example.test', $rules, url: $url);
        self::assertSame('https://example.test/items', $first->build('items', null, true));
        self::assertSame($firstComponents, $url->getAll());
        self::assertSame('https://user:pass@example.test/items', $second->build('items', null, true));
    }

    public function testCallerCanUpdateTheInjectedAuthorityBetweenBuilds(): void
    {
        $url = Url::createBlank();
        $builder = new UrlBuilder('https://example.test', new ArrayRulesProvider(['items' => '/items']), url: $url);
        self::assertSame('https://example.test/items', $builder->build('items', null, true));

        $url->setHost('tenant.test')->setPort('8443');
        self::assertSame('https://tenant.test:8443/items', $builder->build('items', null, true));
        $copy = clone $builder;
        self::assertSame('https://tenant.test:8443/items', $copy->build('items', null, true));
        self::assertSame('https://tenant.test:8443/items', $url->getSource());
    }

    public function testSharedUrlKeepsCallerEditsWhenSwitchingBuilders(): void
    {
        $url = Url::createBlank();
        $rules = new ArrayRulesProvider(['items' => '/items']);
        $first = new UrlBuilder('https://example.test', $rules, url: $url);
        $url->setHost('tenant.test')->setPort('8443');
        $second = new UrlBuilder('https://shop.test', $rules, url: $url);
        $url->setUser('a/b')->setPassword('p@ss');

        self::assertSame('https://tenant.test:8443/items', $first->build('items', null, true));
        self::assertSame('https://a%2Fb:p%40ss@shop.test/items', $second->build('items', null, true));
        self::assertSame('https://tenant.test:8443/items', $first->build('items', null, true));
    }

    private static function shopRules(Url $url, string $shopAuthority): RulesProvider
    {
        return new class($url, $shopAuthority) implements RulesProvider {
            public function __construct(private Url $url, private string $shopAuthority) {}

            public function getPattern(string $name): string
            {
                return $this->url->getBaseUrl() === 'https://' . $this->shopAuthority
                    && $this->url->getAuthority() === $this->shopAuthority
                    ? '/shop/items' : '/items';
            }
        };
    }

    public function testExternalBuildPreservesTheEditedInternalBaseAndItsIdnMode(): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'пример.рф:8443');
        $builder = new UrlBuilder('https://example.test', $rules, url: $url, externalUrl: $url);
        $url->setHost('пример.рф')->setPort('8443');
        $url->updateSource();
        $expected = 'https://пример.рф:8443/shop/items';
        self::assertSame($expected . '?page=1', $builder->build('items', ['?' => ['page' => 1]], true));
        $builder->buildExternal([':src' => 'https://cdn.test/file', ':idn' => true]);
        self::assertSame($expected, $builder->build('items', null, true));
    }

    public function testInvalidCallerUpdateStillGoesThroughCompassValidation(): void
    {
        $url = Url::createBlank();
        $builder = new UrlBuilder('https://example.test', new ArrayRulesProvider(['items' => '/items']), url: $url);
        $url->setPort('65536');

        $this->expectException(InvalidUrlException::class);
        $builder->build('items', null, true);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRouteLookupSeesTheCorrectedPortAfterValidationFails(bool $switchUrls): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'example.test:8443');
        $builder = new UrlBuilder('https://example.test', $rules, url: $url, externalUrl: $url);
        $url->setPort('65536');
        if ($switchUrls) {
            $builder->buildExternal([':src' => 'https://cdn.test/image']);
        }

        try {
            $builder->build('items', null, true);
            self::fail('Expected the invalid port to be rejected.');
        } catch (InvalidUrlException) {
            $url->setPort('8443');
            self::assertSame('https://example.test:8443/shop/items', $builder->build('items', null, true));
        }
    }

    public function testConstructingAnotherBuilderDuringAnExternalBuildKeepsTheUrlsIndependent(): void
    {
        $url = new class('https://example.test') extends Url {
            /** @var \WeakMap<Url, bool> */
            public \WeakMap $copies;

            public function __clone(): void
            {
                parent::__clone();
                $this->copies[$this] = true;
            }
        };
        $url->copies = new \WeakMap();
        $builder = new UrlBuilder('https://example.test', new ArrayRulesProvider([]), externalUrl: $url);
        $value = new class($url) implements \Stringable {
            public UrlBuilder $nested;

            public function __construct(private Url $url) {}

            public function __toString(): string
            {
                $this->nested = new UrlBuilder(
                    'https://inner.test/base?discard=1#old', new ArrayRulesProvider(['item' => '/item']), url: $this->url
                );
                return $this->nested->build('item', null, true);
            }
        };

        $outer = $builder->buildExternal([
            ':src' => 'https://cdn.test?size=2#preview', ':path' => ['image', $value],
        ]);
        self::assertSame('https://cdn.test/image/' . rawurlencode('https://inner.test/item') . '?size=2#preview', $outer);
        self::assertSame($outer, $url->getSource());
        self::assertCount(0, $url->copies);
        self::assertSame('https://inner.test/item', $value->nested->build('item', null, true));
        self::assertSame('https://inner.test/item', $url->getSource());
    }

    public function testFailedExternalPortOverrideDoesNotAffectTheSharedInternalUrl(): void
    {
        $url = Url::createBlank();
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['items' => '/items']), url: $url, externalUrl: $url
        );
        try {
            $builder->buildExternal([':src' => 'https://example.test/old', ':port' => '65536']);
            self::fail('Expected the invalid port to be rejected.');
        } catch (BadParameterException) {
            self::assertSame('https://example.test/items', $builder->build('items', null, true));
        }
    }

    public function testRestoringSharedBaseDoesNotReplayTheDiscardedQueryInANestedBuild(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public UrlBuilder $builder;
            public ?string $nested = null;
            public int $calls = 0;

            public function updateQuery(array $items): string
            {
                if (isset($this->builder, $items['page'])) {
                    if (++$this->calls > 1) {
                        throw new \LogicException('The discarded query triggered a recursive build.');
                    }
                    $this->nested = $this->builder->build('details', null, true);
                }
                return parent::updateQuery($items);
            }
        };
        $url = Url::createBlank(updateStrategy: $strategy);
        $base = 'https://a%2Fb:p%40ss@пример.рф:8443';
        $builder = new UrlBuilder(
            $base . '/old?page=1#old',
            new ArrayRulesProvider(['items' => '/items', 'details' => '/details']),
            url: $url,
            externalUrl: $url,
        );
        $strategy->builder = $builder;
        $builder->buildExternal([':src' => 'https://cdn.test/file']);

        self::assertSame($base . '/items?page=2', $builder->build('items', ['?' => ['page' => 2]], true));
        self::assertSame($base . '/details', $strategy->nested);
        self::assertSame(1, $strategy->calls);

        $strategy->calls = 0;
        $url->setPort('9443');
        $outer = $builder->buildExternal([':src' => 'https://cdn.test/file', '?' => ['page' => 3]]);
        self::assertSame('https://cdn.test/file?page=3', $outer);
        self::assertSame('https://a%2Fb:p%40ss@пример.рф:9443/details', $strategy->nested);
        self::assertSame(1, $strategy->calls);
    }

    public function testRulesProviderSeesTheRestoredBaseBeforeResolvingThePattern(): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'shop.test');
        $builder = new UrlBuilder('https://shop.test', $rules, url: $url, externalUrl: $url);
        $builder->buildExternal([':src' => 'https://cdn.test/image']);

        self::assertSame('/shop/items', $builder->build('/items'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRouteLookupDetectsChangesEvenWhenRawHostMatchesTheOriginal(bool $replaceStrategy): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'shop.test');
        $builder = new UrlBuilder('https://example.test', $rules, url: $url);
        if ($replaceStrategy) {
            $url->setUpdateStrategy(new class extends DefaultUrlStrategy {
                public function updateAuthority(array $items, bool $idn): string
                {
                    return 'shop.test';
                }
            });
            $expected = 'https://shop.test/shop/items';
        } else {
            $url->setHost('shop.test')->updateSource();
            $url->setHost('example.test');
            $expected = 'https://example.test/items';
        }

        self::assertSame($expected, $builder->build('items', null, true));
        self::assertSame($expected, $builder->build('items', null, true));
    }

    #[TestWith(['idn'])]
    #[TestWith(['strategy'])]
    #[TestWith(['failure'])]
    #[TestWith(['base-failure'])]
    public function testRouteLookupDoesNotInheritThePreviousLinksBase(string $mode): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'пример.рф');
        $cdn = new class($mode) extends DefaultUrlStrategy {
            public function __construct(private string $mode) {}

            public function updateAuthority(array $items, bool $idn): string
            {
                return 'cdn.test';
            }

            public function updateBaseUrl(array $items, string $authority, bool $idn): string
            {
                if ($this->mode === 'base-failure') {
                    throw new \RuntimeException('Base failed.');
                }
                return 'https://cdn.test';
            }

            public function updateQuery(array $items): string
            {
                if ($this->mode === 'failure') {
                    throw new \RuntimeException('Query failed.');
                }
                return parent::updateQuery($items);
            }
        };
        $builder = new UrlBuilder('https://пример.рф', $rules, ['cdn' => $cdn], $url);
        $copy = clone $builder;
        $options = $mode === 'idn' ? [':idn' => true] : [':strategy' => 'cdn'];
        try {
            $result = $builder->build('items', $options, true);
            self::assertContains($mode, ['idn', 'strategy']);
            $base = $mode === 'idn' ? 'https://xn--e1afmkfd.xn--p1ai' : 'https://cdn.test';
            self::assertSame($base . '/shop/items', $result);
            self::assertSame($result, $url->getSource());
        } catch (\RuntimeException $e) {
            self::assertContains($mode, ['failure', 'base-failure']);
            self::assertSame($mode === 'failure' ? 'Query failed.' : 'Base failed.', $e->getMessage());
        }

        self::assertSame('https://пример.рф/shop/items', $copy->build('items', null, true));
        self::assertSame('https://пример.рф/shop/items', $builder->build('items', null, true));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testRouteLookupSeesCallerEditsRegardlessOfThePreviousBuild(bool $idn, bool $external): void
    {
        $url = Url::createBlank();
        $rules = self::shopRules($url, 'пример.рф:8443');
        $builder = new UrlBuilder('https://пример.рф', $rules, url: $url, externalUrl: $url);
        $builder->build('items', [':idn' => $idn], true);
        $url->setPort('8443');
        if ($external) {
            $builder->buildExternal([':src' => 'https://cdn.test/image']);
        }

        self::assertSame('https://пример.рф:8443/shop/items', $builder->build('items', null, true));
    }

    public function testCallerCanKeepEditingTheRenderedIdnLinkUntilTheNextBuild(): void
    {
        $url = Url::createBlank();
        $rules = new ArrayRulesProvider(['items' => '/items']);
        $builder = new UrlBuilder('https://пример.рф', $rules, url: $url);
        $link = $builder->build('items', [':idn' => true], true);
        self::assertTrue($url->isConversionIdnToAscii());
        $url->setFragment('edit')->updateSource();
        self::assertSame($link . '#edit', $url->getSource());

        self::assertSame('https://пример.рф/items', $builder->build('items', null, true));
        self::assertFalse($url->isConversionIdnToAscii());
    }

    public function testStrategyCanBuildAnotherLinkWhileRestoringTheBase(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public UrlBuilder $builder;
            public ?string $nested = null;
            private bool $restoring = false;

            public function forceUnlockMethod(
                bool &$schemeState, int &$authoritySate, int &$relativeUrlState, array $items,
                array $pathItems, array $queryItems, bool $updateAbsoluteUrl, ?string $suffix = null
            ): void {
                if ($pathItems === [] && isset($this->builder)) {
                    if ($this->restoring) {
                        throw new \LogicException('A nested link re-entered base restoration.');
                    }
                    $this->restoring = true;
                    $this->nested = $this->builder->build('details', null, true);
                    $this->restoring = false;
                }
            }
        };
        $url = Url::createBlank(updateStrategy: $strategy);
        $builder = new UrlBuilder(
            'https://example.test',
            new ArrayRulesProvider(['items' => '/items', 'details' => '/details']),
            url: $url,
            externalUrl: $url,
        );
        $builder->buildExternal([':src' => 'https://cdn.test/image']);
        $strategy->builder = $builder;

        self::assertSame('https://example.test/items', $builder->build('items', null, true));
        self::assertSame('https://example.test/details', $strategy->nested);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNestedLinkCanUseTheOriginalBaseDuringIdnConversion(bool $subclass): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public UrlBuilder $builder;
            public ?string $nested = null;
            private bool $rendering = false;

            public function updateBaseUrl(array $items, string $authority, bool $idn): string
            {
                if (isset($this->builder)) {
                    if ($this->rendering) {
                        throw new \LogicException('A nested link re-entered base rendering.');
                    }
                    $this->rendering = true;
                    $this->nested = $this->builder->build('details', null, true);
                    $this->rendering = false;
                }
                return parent::updateBaseUrl($items, $authority, $idn);
            }
        };
        $url = $subclass
            ? new class('https://пример.рф', updateStrategy: $strategy) extends Url {}
            : Url::createBlank(updateStrategy: $strategy);
        $strategy->builder = new UrlBuilder(
            'https://пример.рф',
            new ArrayRulesProvider(['items' => '/items', 'details' => '/details']),
            url: $url, externalUrl: $url,
        );
        self::assertSame(
            'https://xn--e1afmkfd.xn--p1ai/items',
            $strategy->builder->build('items', [':idn' => true], true)
        );
        self::assertSame('https://пример.рф/details', $strategy->nested);
        $strategy->nested = null;
        self::assertSame('https://пример.рф/items', $strategy->builder->build('items', null, true));
        self::assertSame('https://пример.рф/details', $strategy->nested);
        $strategy->nested = null;
        $source = 'https://cdn.test/image';
        self::assertSame($source, $strategy->builder->buildExternal([':src' => $source]));
        self::assertSame('https://пример.рф/details', $strategy->nested);
    }

    public function testClonedBuilderDoesNotLeaveAFragmentInTheOriginal(): void
    {
        $builder = $this->builder('/items');
        self::assertSame('/items', $builder->build('/r'));
        $copy = clone $builder;
        self::assertSame('/items?page=1#top', $copy->build('/r', ['?' => 'page=1', '#' => 'top']));
        self::assertSame('/items?page=2', $builder->build('/r', ['?' => 'page=2']));
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    public function testSerializableBuilderCanReuseAnInjectedUrlAfterRestoringIt(bool $externalFirst, bool $custom): void
    {
        $url = Url::createBlank(updateStrategy: $custom ? new ReferralUrlStrategy() : null);
        $suffix = $custom ? '?refid=222' : '';
        $builder = new UrlBuilder(
            'https://пример.рф', new ArrayRulesProvider(['r' => '/items/{id}']), url: $url, externalUrl: $url
        );
        $builder->build('r', ['id' => 1, ':idn' => true], true);
        $url->setPort('8443');
        if ($externalFirst) {
            $builder->buildExternal([':src' => 'https://other.test']);
        }
        $copy = unserialize(serialize($builder));
        self::assertInstanceOf(UrlBuilder::class, $copy);
        self::assertSame('https://пример.рф:8443/items/2' . $suffix, $copy->build('r', ['id' => 2], true));
        $copy->buildExternal([':src' => 'https://cdn.test/image']);
        self::assertSame('https://пример.рф:8443/items/3' . $suffix, $copy->build('r', ['id' => 3], true));
        self::assertSame('https://пример.рф:8443/items/4' . $suffix, $builder->build('r', ['id' => 4], true));
    }

    public function testFailedBuildDoesNotLeaveQueryOrFragmentInTheNextUrl(): void
    {
        $builder = $this->builder('/items');
        try {
            $builder->build('r', ['?' => ['page' => 1], '#' => 'old', ':idn' => 'yes'], true);
            self::fail('Expected invalid IDN option to be rejected.');
        } catch (BadParameterException $exception) {
            self::assertSame('The :idn placeholder must be a bool.', $exception->getMessage());
        }

        self::assertSame('https://example.test/items', $builder->build('r', [':idn' => true], true));
    }

    public function testInjectedUrlsAreReusedAfterFailures(): void
    {
        $internal = Url::createBlank();
        $external = Url::createBlank();
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['r' => '/items']), url: $internal, externalUrl: $external
        );

        try {
            $builder->build('missing');
            self::fail('Expected the unknown route to be rejected.');
        } catch (RoutConfigurationException) {
            self::assertSame('/items', $builder->build('/r'));
            self::assertSame('/items', $internal->getPath());
        }

        try {
            $builder->buildExternal([':src' => 'https://cdn.test:99999']);
            self::fail('Expected the invalid port to be rejected.');
        } catch (BadParameterException) {
            $source = 'https://cdn.test/image';
            self::assertSame($source, $builder->buildExternal([':src' => $source]));
            self::assertSame($source, $external->getSource());
        }
    }

    public function testStrategyObservesDefaultBuildsBetweenCalls(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public Path $path;
            public Query $query;
            public bool $idn;

            /** @param array<string, string> $items */
            public function updateRelativeUrl(
                array $items, Path $path, Query $query, bool $updateAbsoluteUrl, bool $idn, ?string $suffix = null
            ): string {
                $this->path = $path;
                $this->query = $query;
                $this->idn = $idn;
                return parent::updateRelativeUrl($items, $path, $query, $updateAbsoluteUrl, $idn, $suffix);
            }
        };
        $rules = new ArrayRulesProvider(['first' => '/first', 'second' => '/second']);
        $builder = new UrlBuilder('https://пример.рф', $rules, ['observe' => $strategy]);

        $builder->build('first', [':idn' => true], true);
        $builder->build('second', null, true);
        $builder->build('/first', [':strategy' => 'observe']);
        self::assertFalse($strategy->idn);

        $builder->build('/second', ['?' => ['page' => 2]]);
        self::assertSame('/second', $strategy->path->getSource());
        self::assertSame('page=2', $strategy->query->getSource());
    }

    public function testExplicitStrategyBypassesTheInjectedStrategyForStringsAndArrays(): void
    {
        $original = new class extends DefaultUrlStrategy {
            public int $calls = 0;

            public function updatePath(array $items, string $separator, ?string $suffix = null): string
            {
                ++$this->calls;
                return parent::updatePath($items, $separator, $suffix);
            }

            public function updateQuery(array $items): string
            {
                ++$this->calls;
                return 'default=1';
            }
        };
        $internal = Url::createBlank(updateStrategy: $original);
        $external = Url::createBlank(updateStrategy: $original);
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['r' => '/items']),
            ['plain' => new DefaultUrlStrategy()], $internal, $external
        );
        $options = [':strategy' => 'plain'];
        $expected = 'https://example.test/items?page=2';
        foreach (['page=2', ['page' => 2]] as $query) {
            self::assertSame($expected, $builder->build('r', $options + ['?' => $query], true));
            self::assertSame($original, $internal->getUpdateStrategy());
        }
        self::assertSame($expected, $builder->buildExternal($options + [':src' => $expected]));
        foreach (['items', ['items']] as $path) {
            self::assertSame($expected, $builder->buildExternal($options + [
                ':scheme' => 'https', ':host' => 'example.test', ':path' => $path, '?' => 'page=2',
            ]));
            self::assertSame($original, $external->getUpdateStrategy());
        }
        self::assertSame(0, $original->calls);
        self::assertSame('/items?default=1', $builder->build('/r'));
        self::assertSame('https://example.test/items?default=1', $builder->buildExternal([':src' => $expected]));
    }

    public function testInjectedStrategyRendersEachSuppliedComponentOnce(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public int $paths = 0;
            public int $queries = 0;
            public int $links = 0;

            public function updatePath(array $items, string $separator, ?string $suffix = null): string
            {
                ++$this->paths;
                return parent::updatePath($items, $separator, $suffix);
            }

            public function updateQuery(array $items): string
            {
                ++$this->queries;
                return parent::updateQuery($items);
            }

            public function updateAbsoluteUrl(
                array $items, string $relativeUrl, string $baseUrl, Path $path, Query $query,
                bool $idn, ?string $suffix = null
            ): string {
                ++$this->links;
                return parent::updateAbsoluteUrl($items, $relativeUrl, $baseUrl, $path, $query, $idn, $suffix);
            }
        };
        $url = Url::createBlank(updateStrategy: $strategy);
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['r' => '/items']), url: $url, externalUrl: $url
        );
        $base = [':scheme' => 'https', ':host' => 'example.test'];
        $expected = 'https://example.test/items?page=2';
        foreach ([
            fn() => $builder->build('r', ['?' => 'page=2', ':idn' => true], true),
            fn() => $builder->build('r', ['?' => ['page' => '2']], true),
            fn() => $builder->buildExternal($base + [':path' => 'items', '?' => 'page=2']),
            fn() => $builder->buildExternal($base + [':path' => ['items'], '?' => ['page' => '2']]),
            fn() => $builder->buildExternal([':src' => $expected]),
            fn() => $builder->buildExternal([':src' => 'https://example.test/old?page=1', ':path' => 'items', '?' => 'page=2']),
            fn() => $builder->build('r', ['?' => 'page=2'], true),
        ] as $build) {
            $strategy->paths = $strategy->queries = $strategy->links = 0;
            self::assertSame($expected, $build());
            self::assertSame([1, 1, 1], [$strategy->paths, $strategy->queries, $strategy->links]);
        }
        $strategy->paths = 0;
        self::assertSame('/items', $builder->build('/r'));
        self::assertSame(1, $strategy->paths);
    }

    #[TestWith(['https://example.test'])]
    #[TestWith(['https://example.test/'])]
    #[TestWith(['https://example.test/items'])]
    #[TestWith(['https://example.test?'])]
    #[TestWith(['https://example.test?x=1'])]
    #[TestWith(['https://example.test#fragment?x=2'])]
    #[TestWith(['https://example.test/?#fragment'])]
    #[TestWith(['https://user:p%40ss@[::1]:8443/items%2Fnew/?q.x=1#top'])]
    #[TestWith(['https://user:p%40ss@пример.рф:0008443/a%2Fb?q.x=1#top'])]
    public function testSourcePreservesAbsentAndEmptyPartsForAnInjectedStrategy(string $source): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public function updateQuery(array $items): string
            {
                return $items === [] ? 'empty=1' : parent::updateQuery($items);
            }

            public function updatePath(array $items, string $separator, ?string $suffix = null): string
            {
                return $items === [] ? 'empty' : parent::updatePath($items, $separator, $suffix);
            }
        };
        $target = Url::createBlank(updateStrategy: $strategy);
        $builder = new UrlBuilder('https://shop.test', new ArrayRulesProvider([]), externalUrl: $target);
        $reference = new Url($source, updateStrategy: $strategy);
        self::assertSame($reference->getSource(), $builder->buildExternal([':src' => $source]));
        self::assertSame($reference->getAll(), $target->getAll());
    }

    public function testInvalidInputRestoresTheInjectedStrategiesBeforeRetry(): void
    {
        $strategy = new ReferralUrlStrategy();
        $internal = Url::createBlank(updateStrategy: $strategy);
        $external = Url::createBlank(updateStrategy: $strategy);
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['items' => '/items']),
            ['plain' => new DefaultUrlStrategy()], $internal, $external
        );
        try {
            $builder->build('/items', [':strategy' => 'plain', '?' => 42]);
            self::fail('Expected a query validation failure.');
        } catch (BadParameterException) {
            self::assertSame($strategy, $internal->getUpdateStrategy());
            self::assertSame('/items?refid=222', $builder->build('/items'));
        }
        try {
            $builder->buildExternal([':strategy' => 'plain', ':src' => 'https://example.test:99999']);
            self::fail('Expected a port validation failure.');
        } catch (BadParameterException) {
            self::assertSame($strategy, $external->getUpdateStrategy());
            self::assertSame('https://example.test/?refid=222', $builder->buildExternal([':src' => 'https://example.test']));
        }
    }

    public function testIndependentAdapterHandlesStaticAndDynamicRoutes(): void
    {
        $adapter = new class implements Adapter {
            public function buildStaticPath(string $pattern): string
            {
                return str_replace('.', '/', $pattern);
            }

            public function buildDynamicPath(string $pattern, array $placeholders = []): array
            {
                $item = $placeholders['item'] ?? null;
                if (!is_string($item)) {
                    throw new BadParameterException('Expected a string item.');
                }
                return [...explode('.', $pattern), $item];
            }
        };
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['r' => 'shop.items']), adapter: $adapter
        );

        self::assertSame('/shop/items', $builder->build('/r'));
        self::assertSame('https://example.test/shop/items/a%2Fb', $builder->build('r', ['item' => 'a/b'], true));
        self::assertSame('shop/items', $builder->build('r'));
    }

    public function testCustomAdapterControlsPathSegments(): void
    {
        $adapter = new class extends FastRouteAdapter {
            public function buildDynamicPath(string $pattern, array $placeholders = []): array
            {
                return ['custom', 'a/b'];
            }
        };
        $builder = new UrlBuilder('https://example.test', new ArrayRulesProvider(['r' => '/r']), adapter: $adapter);
        self::assertSame('/custom/a/b', $builder->build('/r'));
        self::assertSame('/custom/a%2Fb', $builder->build('/r', ['id' => 1]));
    }

    public function testCustomUrlKeepsItsStringSettersWithAnInjectedStrategy(): void
    {
        $url = new class('https://example.test', updateStrategy: new class extends DefaultUrlStrategy {}) extends Url {
            public function setSource(string $source): void
            {
                parent::setSource(str_replace('old.test', 'new.test', $source));
            }

            public function setPath(string $pathString): static
            {
                return parent::setPath('/prefix/' . ltrim($pathString, '/'));
            }

            public function setQuery(string $queryString): static
            {
                return parent::setQuery('custom=1&' . $queryString);
            }
        };
        $builder = new UrlBuilder(
            'https://example.test', new ArrayRulesProvider(['r' => '/home']), url: $url, externalUrl: $url
        );
        self::assertSame('/prefix/home', $builder->build('/r'));
        self::assertSame('https://example.test/home?custom=1&a=1', $builder->build('r', ['?' => 'a=1'], true));
        self::assertSame('https://new.test/prefix/items?custom=1&p=1', $builder->buildExternal([
            ':src' => 'https://old.test/news', ':path' => 'items', '?' => 'p=1',
        ]));
    }

    public function testCustomUrlIsClonedOnlyWhenTheStrategyBuildsANestedLink(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public UrlBuilder $builder;
            public ?string $nested = null;

            public function forceUnlockMethod(
                bool &$schemeState, int &$authoritySate, int &$relativeUrlState, array $items,
                array $pathItems, array $queryItems, bool $updateAbsoluteUrl, ?string $suffix = null
            ): void {
                if (isset($queryItems['page'])) {
                    $this->nested = $this->builder->build('details', null, true);
                }
            }
        };
        $url = new class('https://example.test', updateStrategy: $strategy) extends Url {
            public bool $allowClone = false;

            public function __clone(): void
            {
                if (!$this->allowClone) {
                    throw new \LogicException('Unexpected eager clone.');
                }
                parent::__clone();
            }
        };
        $strategy->builder = new UrlBuilder(
            'https://example.test',
            new ArrayRulesProvider(['items' => '/items', 'details' => '/details']),
            url: $url,
        );
        self::assertSame('https://example.test/items', $strategy->builder->build('items', null, true));
        $url->allowClone = true;
        $outer = $strategy->builder->build('items', ['?' => ['page' => 2]], true);
        self::assertSame('https://example.test/items?page=2', $outer);
        self::assertSame($outer, $url->getSource());
        self::assertSame('https://example.test/details', $strategy->nested);
    }

    /** @return list<array{string, array<string, mixed>}> */
    public static function invalidRoutes(): array
    {
        return [
            ['/post/{cat:news|docs}', ['cat' => 'newspaper']],
            ['/post/{cat:news|docs}', ['cat' => 'mydocs']],
            ['/post/{cat:[a-z]+}', ['cat' => 'NEWS']],
            ['/foo/{x:^bar$}', ['x' => 'bar']],
            ['/{name:foo\b}x', ['name' => 'foo']],
            ['/{first:\w+(?=-)}-{second}', ['first' => 'foo-bar', 'second' => 'news']],
            ['/list[{tag:(?=new)new}]', ['tag' => '']],
            ['/page/{id:\d++}1', ['id' => 42]],
            ['/{path:.*+}/suffix', ['path' => 'items']],
            ['/user/{id:\d+}', ['id' => false]],
            ['/user/{id}', ['id' => [1]]],
            ['/user[/{id}]', ['id' => true]],
            ['/user/{id}', ['id' => 'a/b']],
            ['/user[/{id}', []],
            ['/user/{id}', ['id' => 1, '#' => false]],
            ['/user', ['?' => 123]],
            ['/user', [':idn' => 'yes']],
            ['/user', [':strategy' => 'unregistered']],
            ['/user', [':strategy' => false]],
        ];
    }

    public function testSourceOnlyBuildResetsThePreviousIdnConversion(): void
    {
        $builder = $this->builder('/');
        $source = 'https://пример.рф/a%2Fb?q=1';
        self::assertSame('https://xn--e1afmkfd.xn--p1ai/a%2Fb?q=1', $builder->buildExternal([
            ':src' => $source, ':idn' => true,
        ]));
        self::assertSame($source, $builder->buildExternal([':src' => $source]));
        self::assertSame($source, $builder->buildExternal([':src' => $source]));
    }

    public function testStrategySeesTheCurrentIdnOptionOnEveryBuild(): void
    {
        $strategy = new class extends DefaultUrlStrategy {
            public function updateRelativeUrl(
                array $items, Path $path, Query $query, bool $updateAbsoluteUrl, bool $idn, ?string $suffix = null
            ): string {
                $relative = parent::updateRelativeUrl($items, $path, $query, $updateAbsoluteUrl, $idn, $suffix);
                return ($idn ? 'ascii/' : 'local/') . ltrim($relative, '/');
            }
        };
        $builder = new UrlBuilder(
            'https://пример.рф', new ArrayRulesProvider(['items' => '/items']), ['format' => $strategy],
            externalUrl: Url::createBlank(updateStrategy: $strategy)
        );
        $source = 'https://пример.рф/items';
        $ascii = 'https://xn--e1afmkfd.xn--p1ai/ascii/items';
        $local = 'https://пример.рф/local/items';
        foreach ([true, true, false, false] as $idn) {
            $options = $idn ? [':idn' => true] : [];
            self::assertSame($idn ? $ascii : $local, $builder->buildExternal([':src' => $source] + $options));
            self::assertSame($idn ? $ascii : $local, $builder->build('items', [':strategy' => 'format'] + $options, true));
            self::assertSame('local/items', $builder->build('items', [':strategy' => 'format']));
            self::assertSame('ascii/items', $builder->build('items', [':strategy' => 'format', ':idn' => true]));
        }
    }

    public function testExternalOverridesHandleZeroAndEmptyValues(): void
    {
        $builder = $this->builder('/');
        $source = 'https://example.test/old?key=1#old';
        self::assertSame('https://0:0@example.test/0#0', $builder->buildExternal([
            ':src' => $source, ':user' => '0', ':password' => '0', ':path' => '0', '?' => [], '#' => '0',
        ]));
        self::assertSame('https://example.test', $builder->buildExternal([
            ':src' => $source, ':path' => [], '?' => '', '#' => '',
        ]));
        self::assertSame('https://example.test/a%2Fb0?x.y=1&x_y=2', $builder->buildExternal([
            ':scheme' => 'https', ':host' => 'example.test', ':path' => ['a/b'], ':suffix' => '0',
            '?' => 'x.y=1&x_y=2',
        ]));
    }

    public function testInternalAndExternalUrlsRoundTripThroughCompass(): void
    {
        $builder = new UrlBuilder('https://пример.рф', new ArrayRulesProvider(['item' => '/item/{name}']));
        foreach (['мёд ?#%', '0', 'a%2Fb'] as $name) {
            foreach ([true, false] as $idn) {
                $options = [':idn' => $idn, '?' => ['a.b' => $name, 'a_b' => '0'], '#' => $name];
                $internal = $builder->build('item', ['name' => $name] + $options, true);
                $external = $builder->buildExternal([
                    ':scheme' => 'https', ':host' => 'пример.рф', ':path' => ['item', $name],
                ] + $options);
                self::assertSame($internal, $external);
                self::assertSame($external, $builder->buildExternal([':src' => $external]));
                $parsed = new Url($internal);
                self::assertSame(['', 'item', $name], $parsed->getAll()[Url::PATH]);
                self::assertSame($name, $parsed->getParameter('a.b'));
                self::assertSame('0', $parsed->getParameter('a_b'));
                self::assertSame($name, $parsed->getFragment());
            }
        }
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('invalidExternal')]
    public function testInvalidExternalOptionsAreRejected(array $params): void
    {
        $this->expectException(BadParameterException::class);
        $this->builder('/')->buildExternal($params);
    }

    /** @return list<array{array<string, mixed>}> */
    public static function invalidExternal(): array
    {
        return [
            [[':scheme' => '', ':host' => '']],
            [[':scheme' => 'https', ':host' => 'example.test', ':user' => '', ':password' => 'secret']],
            [[':src' => 'https://example.test', ':port' => '0']],
            [[':src' => 'https://example.test', ':path' => false]],
            [[':src' => 'https://example.test', ':path' => [['nested']]]],
            [[':src' => 'https://example.test', ':idn' => 'false']],
            [[':src' => 'https://example.test:80abc/']],
            [[':src' => 'https://example.test', '?' => false]],
        ];
    }
}
