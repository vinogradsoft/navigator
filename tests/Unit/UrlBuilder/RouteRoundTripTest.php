<?php
declare(strict_types=1);

namespace Test\Unit\UrlBuilder;

use Compass\Url;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use Navigator\ArrayRulesProvider;
use Navigator\BadParameterException;
use Navigator\UrlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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

    /** @return list<array{string, array<string, mixed>, string, array<string, string>}> */
    public static function validRoutes(): array
    {
        return [
            ['/{id:\d+}', ['id' => 0], '/0', ['id' => '0']],
            ['/user[/{id:\d+}]', ['id' => '0'], '/user/0', ['id' => '0']],
            ['/[{lang}]', ['lang' => 'en'], '/en', ['lang' => 'en']],
            ['/blog/', [], '/blog/', []],
            ['/blog/', ['?' => 'page=2'], '/blog/?page=2', []],
            ['/category[/full]', ['?' => ['p' => 0]], '/category?p=0', []],
            ['/category[/full]', ['/full' => true], '/category/full', []],
            ['/category[/full]', ['/full' => false], '/category', []],
            ['/post/{a}/{b}', ['a' => '{b}', 'b' => 'red'], '/post/%7Bb%7D/red', ['a' => '{b}', 'b' => 'red']],
            ['/post/{cat:news|docs}', ['cat' => 'news'], '/post/news', ['cat' => 'news']],
            ['/a/{p}', ['p' => 'a ?#%', '#' => '0'], '/a/a%20%3F%23%25#0', ['p' => 'a ?#%']],
            ['/files/{path:.+}', ['path' => 'a/b'], '/files/a/b', ['path' => 'a/b']],
            ['/prefix[/{n:\d+}[.html]]', ['n' => 0, '.html' => true], '/prefix/0.html', ['n' => '0']],
        ];
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('invalidRoutes')]
    public function testInvalidValuesAreRejected(string $pattern, array $params): void
    {
        $this->expectException(BadParameterException::class);
        $this->builder($pattern)->build('/r', $params);
    }

    /** @return list<array{string, array<string, mixed>}> */
    public static function invalidRoutes(): array
    {
        return [
            ['/post/{cat:news|docs}', ['cat' => 'newspaper']],
            ['/post/{cat:news|docs}', ['cat' => 'mydocs']],
            ['/post/{cat:[a-z]+}', ['cat' => 'NEWS']],
            ['/user/{id:\d+}', ['id' => false]],
            ['/user/{id}', ['id' => [1]]],
            ['/user[/{id}]', ['id' => true]],
            ['/user/{id}', ['id' => 'a/b']],
            ['/user[/{id}', []],
            ['/user/{id}', ['id' => 1, '#' => false]],
            ['/user', ['?' => 123]],
        ];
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
