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
        /** @var PathSegments|null $pathResult */
        $pathResult = null;
        $this->url->clearRelativeUrl();

        if (!$absolute && ($name[0] ?? null) === '/') {
            $pathResult[] = '';
        }

        $pattern = $this->rulesProvider->getPattern($name);

        if (!$placeholders) {
            $result = $this->adapter->buildStaticPath($pattern);
            $this->url->setPath(empty($pathResult) ? ltrim($result, '/') : '/' . ltrim($result, '/'));
        } else {
            $dynamic = $this->adapter->buildDynamicPath($pattern, $placeholders);
            $pathSegments = $pathResult === null ? $dynamic : array_merge($pathResult, $dynamic);
            $pathResult = $pathSegments;
            $this->url->setArrayPath($pathSegments);
        }

        if ($fragment = $placeholders['#'] ?? null) {
            $this->url->setFragment(self::requireStringPlaceholder($fragment, '#'));
        }

        $query = $placeholders['?'] ?? null;
        if (is_string($query) && $query !== '') {
            $this->url->setQuery($query);
        } elseif (is_array($query) && $query !== []) {
            $this->url->setArrayQuery(self::normalizeQueryItems($query));
        }

        $originStrategy = null;

        if ($absolute && isset($placeholders[':idn'])) {
            $this->url->setConversionIdnToAscii(self::requireBoolPlaceholder($placeholders[':idn'], ':idn'));
        } elseif ($absolute) {
            $this->url->setConversionIdnToAscii(false);
        }

        if ($strategyName = $placeholders[':strategy'] ?? null) {
            $strategy = $this->getStrategy(self::requireStringPlaceholder($strategyName, ':strategy'));
            $originStrategy = $this->url->getUpdateStrategy();
            $this->url->setUpdateStrategy($strategy);
        }

        try {
            $this->url->updateSource($absolute);

            if ($absolute) {
                return $this->url->getSource();
            }

            $result = $this->url->getRelativeUrl() ?? '';

            return $result === '' ? '/' : $result;
        } finally {
            if ($originStrategy !== null) {
                $this->url->setUpdateStrategy($originStrategy);
            }
        }
    }

    /**
     * @param array<string,mixed> $placeholders
     * @return string
     */
    public function buildExternal(array $placeholders): string
    {
        if ($this->externalUrl === null) {
            $this->externalUrl = Url::createBlank();
        }

        try {
            if (isset($placeholders[':src'])) {
                $this->externalUrl->setSource(self::requireStringPlaceholder($placeholders[':src'], ':src'));
                if ($scheme = $placeholders[':scheme'] ?? null) {
                    $this->externalUrl->setScheme(self::requireStringPlaceholder($scheme, ':scheme'));
                }
                if ($user = $placeholders[':user'] ?? null) {
                    $this->externalUrl->setUser(self::requireStringPlaceholder($user, ':user'));
                }
                if ($password = $placeholders[':password'] ?? null) {
                    if (!$this->externalUrl->getUser()) {
                        throw new BadParameterException('The :user placeholder was not found.');
                    }
                    $this->externalUrl->setPassword(self::requireStringPlaceholder($password, ':password'));
                }
            } else {
                $this->externalUrl->reset();
                $host = self::requireStringPlaceholder(
                    $placeholders[':host'] ?? throw new BadParameterException('The :host placeholder was not found.'),
                    ':host'
                );
                $this->externalUrl->setHost($host);

                $scheme = self::requireStringPlaceholder(
                    $placeholders[':scheme'] ?? throw new BadParameterException('The :scheme placeholder was not found.'),
                    ':scheme'
                );
                $this->externalUrl->setScheme($scheme);
                if ($user = $placeholders[':user'] ?? null) {
                    $this->externalUrl->setUser(self::requireStringPlaceholder($user, ':user'));
                }
                if ($password = $placeholders[':password'] ?? null) {
                    if (!isset($placeholders[':user'])) {
                        throw new BadParameterException('The :user placeholder was not found.');
                    }
                    $this->externalUrl->setPassword(self::requireStringPlaceholder($password, ':password'));
                }
            }

            if ($port = $placeholders[':port'] ?? null) {
                $this->externalUrl->setPort(self::requireStringPlaceholder($port, ':port'));
            }
            if ($path = $placeholders[':path'] ?? null) {
                if (is_string($path)) {
                    $this->externalUrl->setPath($path);
                } elseif (is_array($path)) {
                    $this->externalUrl->setArrayPath(self::normalizePathSegments($path));
                }
            }
            if ($suffix = $placeholders[':suffix'] ?? null) {
                $this->externalUrl->setSuffix(self::requireStringPlaceholder($suffix, ':suffix'));
            }
            if ($query = $placeholders['?'] ?? null) {
                if (is_string($query)) {
                    $this->externalUrl->setQuery($query);
                } elseif (is_array($query)) {
                    $this->externalUrl->setArrayQuery(self::normalizeQueryItems($query));
                }
            }
            if ($fragment = $placeholders['#'] ?? null) {
                $this->externalUrl->setFragment(self::requireStringPlaceholder($fragment, '#'));
            }

            $this->externalUrl->setConversionIdnToAscii(
                isset($placeholders[':idn']) ? self::requireBoolPlaceholder($placeholders[':idn'], ':idn') : false
            );
            $originStrategy = null;
            if ($strategyName = $placeholders[':strategy'] ?? null) {
                $strategy = $this->getStrategy(self::requireStringPlaceholder($strategyName, ':strategy'));
                $originStrategy = $this->externalUrl->getUpdateStrategy();
                $this->externalUrl->setUpdateStrategy($strategy);
            }

            try {
                $this->externalUrl->updateSource();

                return $this->externalUrl->getSource();
            } finally {
                if ($originStrategy !== null) {
                    $this->externalUrl->setUpdateStrategy($originStrategy);
                }
            }
        } catch (InvalidUrlException $e) {
            throw new BadParameterException($e->getMessage(), previous: $e);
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
