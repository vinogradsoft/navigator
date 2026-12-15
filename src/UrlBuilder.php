<?php
declare(strict_types=1);

namespace Navigator;

use Compass\Exception\InvalidUrlException;
use Compass\Url;
use Compass\UrlStrategy;

/**
 * @phpstan-type PathSegments list<string>
 * @phpstan-type QueryItems array<string,mixed>
 * @phpstan-type PlaceholderMap array<string,mixed>
 */
class UrlBuilder
{
    protected Url $url;
    protected Adapter $adapter;
    protected ?string $suffix = null;

    /**
     * @param array<string,UrlStrategy> $strategies
     * @param Url|null $url
     * @param Adapter|null $adapter
     */
    public function __construct(
        private string $baseUrl,
        protected RulesProvider $rulesProvider,
        protected array $strategies = [],
        ?Url $url = null,
        protected ?Url $externalUrl = null,
        ?Adapter $adapter = null,
    ) {
        $this->baseUrl = trim($this->baseUrl);
        $this->url = $url ?? Url::createBlank();
        $this->url->setSource($this->baseUrl);
        $this->adapter = $adapter ?? new FastRouteAdapter();
    }

    /**
     * @param string $name
     * @return UrlStrategy
     */
    protected function getStrategy(string $name): UrlStrategy
    {
        if (array_key_exists($name, $this->strategies)) {
            return $this->strategies[$name];
        }
        throw new BadParameterException(sprintf('The parameter %s is not registered.', $name));
    }

    /**
     * @return string
     */
    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @param string $name
     * @param array<string,mixed>|null $placeholders
     * @param bool $absolute
     * @return string
     * @throws RoutConfigurationException
     * @throws BadParameterException
     */
    public function build(
        string $name,
        ?array $placeholders = null,
        bool $absolute = false,
    ): string {
        $this->url->clearRelativeUrl();
        $pattern = $this->rulesProvider->getPattern($name);
        $leadingSlash = !$absolute && str_starts_with($name, '/');
        if (!$placeholders) {
            $path = ltrim($this->adapter->buildStaticPath($pattern), '/');
            $this->url->setPath(($leadingSlash ? '/' : '') . $path);
        } else {
            $segments = $this->adapter->buildDynamicPath($pattern, $placeholders);
            if ($leadingSlash) {
                array_unshift($segments, '');
            }
            $this->url->setArrayPath($segments);
        }

        return $this->render($this->url, $placeholders ?? [], $absolute);
    }

    /** @param PlaceholderMap $placeholders */
    public function buildExternal(array $placeholders): string
    {
        $url = $this->externalUrl ??= Url::createBlank();
        try {
            if (isset($placeholders[':src'])) {
                $url->setSource(self::requireStringPlaceholder($placeholders[':src'], ':src'));
            } else {
                $url->reset();
                $url->setHost(self::requireStringPlaceholder(
                    $placeholders[':host'] ?? throw new BadParameterException('The :host placeholder was not found.'),
                    ':host'
                ));
                if (!isset($placeholders[':scheme'])) {
                    throw new BadParameterException('The :scheme placeholder was not found.');
                }
            }

            if (isset($placeholders[':scheme'])) {
                $url->setScheme(self::requireStringPlaceholder($placeholders[':scheme'], ':scheme'));
            }
            if ($url->getHost() === null || $url->getScheme() === null) {
                throw new BadParameterException('An external URL needs a scheme and host.');
            }
            if (isset($placeholders[':user'])) {
                $url->setUser(self::requireStringPlaceholder($placeholders[':user'], ':user'));
            }
            if (isset($placeholders[':password'])) {
                $password = self::requireStringPlaceholder($placeholders[':password'], ':password');
                if ($password !== '' && $url->getUser() === null) {
                    throw new BadParameterException('The :user placeholder was not found.');
                }
                $url->setPassword($password);
            }
            if (isset($placeholders[':port'])) {
                $url->setPort(self::requireStringPlaceholder($placeholders[':port'], ':port'));
            }
            if (isset($placeholders[':path'])) {
                $path = $placeholders[':path'];
                if (is_array($path)) {
                    $url->setArrayPath(self::normalizePathSegments($path));
                } else {
                    $url->setPath(self::requireStringPlaceholder($path, ':path'));
                }
            }
            if (isset($placeholders[':suffix'])) {
                $url->setSuffix(self::requireStringPlaceholder($placeholders[':suffix'], ':suffix'));
            }

            return $this->render($url, $placeholders, true);
        } catch (InvalidUrlException $e) {
            throw new BadParameterException($e->getMessage(), previous: $e);
        }
    }

    /** @param PlaceholderMap $placeholders */
    private function render(Url $url, array $placeholders, bool $absolute): string
    {
        if (isset($placeholders['#'])) {
            $url->setFragment(self::requireStringPlaceholder($placeholders['#'], '#'));
        }
        if (isset($placeholders['?'])) {
            $query = $placeholders['?'];
            if (is_array($query)) {
                $url->setArrayQuery(self::normalizeQueryItems($query));
            } else {
                $url->setQuery(self::requireStringPlaceholder($query, '?'));
            }
        }
        if ($absolute) {
            $url->setConversionIdnToAscii(self::requireBoolPlaceholder($placeholders[':idn'] ?? false, ':idn'));
        }

        $original = $url->getUpdateStrategy();
        if (isset($placeholders[':strategy'])) {
            $name = self::requireStringPlaceholder($placeholders[':strategy'], ':strategy');
            $url->setUpdateStrategy($this->getStrategy($name));
        }

        try {
            $url->updateSource($absolute);
            if ($absolute) {
                return $url->getSource();
            }
            $relative = $url->getRelativeUrl() ?? '';
            return $relative === '' ? '/' : $relative;
        } finally {
            $url->setUpdateStrategy($original);
        }
    }

    /**
     * @param mixed $value
     */
    private static function requireStringPlaceholder(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new BadParameterException(sprintf('The %s placeholder must be a string.', $name));
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function requireBoolPlaceholder(mixed $value, string $name): bool
    {
        if (!is_bool($value)) {
            throw new BadParameterException(sprintf('The %s placeholder must be a bool.', $name));
        }

        return $value;
    }

    /**
     * @param array<mixed> $path
     * @return PathSegments
     */
    private static function normalizePathSegments(array $path): array
    {
        return array_values(array_map(
            static function (mixed $item): string {
                if (is_string($item) || is_int($item) || is_float($item) || is_bool($item) || $item instanceof \Stringable) {
                    return (string)$item;
                }

                throw new BadParameterException('The :path placeholder must contain only scalar or stringable values.');
            },
            $path
        ));
    }

    /**
     * @param array<mixed> $query
     * @return QueryItems
     */
    private static function normalizeQueryItems(array $query): array
    {
        $items = [];

        foreach ($query as $key => $value) {
            $items[(string)$key] = $value;
        }

        return $items;
    }
}
