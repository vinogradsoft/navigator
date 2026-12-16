<?php
declare(strict_types=1);

namespace Navigator;

use Compass\DefaultUrlStrategy;
use Compass\Exception\InvalidUrlException;
use Compass\Query;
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

    private ?string $defaultBaseUrl = null;
    private ?string $asciiBaseUrl = null;

    private ?InjectedUrlBase $injectedBase = null;

    /** @var \WeakMap<Url, Url|UrlStrategy> Templates for nested builds, keyed by the active URL. */
    private static \WeakMap $activeUrls;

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
        $this->defaultBaseUrl = null;
        $this->asciiBaseUrl = null;
        $this->url = $url ?? new Url($this->baseUrl);
        $this->injectedBase = null;
        $this->adapter = $adapter ?? new FastRouteAdapter();

        if ($url !== null) {
            $target = self::beginBuild($url);
            try {
                $this->injectedBase = new InjectedUrlBase($target, $this->baseUrl, exposed: $target === $url);
            } finally {
                unset(self::$activeUrls[$target]);
            }
            return;
        }

        // A registered strategy can retain Compass's Path and Query and observe later builds.
        if (
            $strategies === [] && static::class === self::class
            && $this->adapter::class === FastRouteAdapter::class
            && $this->url->getUpdateStrategy()::class === DefaultUrlStrategy::class
        ) {
            $this->defaultBaseUrl = $this->url->getBaseUrl();
            $this->url->clearRelativeUrl();
        }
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
     * @phpstan-impure
     * @return string
     * @throws RoutConfigurationException
     * @throws BadParameterException
     * @throws InvalidUrlException If the injected URL contains an invalid base.
     */
    public function build(
        string $name,
        ?array $placeholders = null,
        bool $absolute = false,
    ): string {
        $leadingSlash = !$absolute && \str_starts_with($name, '/');
        if ($this->defaultBaseUrl === null) {
            $url = $this->url;
            $restore = $this->injectedBase;
            if (!isset(self::$activeUrls[$url]) && $restore?->canReuse($url)) {
                self::$activeUrls ??= new \WeakMap();
                self::$activeUrls[$url] = $url;
                $restore = null;
            } else {
                $url = self::beginBuild($url, $restore);
            }
            try {
                $restore?->restore($url, exposed: $url === $this->url);
                $url->clearRelativeUrl();
                $pattern = $this->rulesProvider->getPattern($name);
                return $this->buildWithUrl($url, $pattern, $placeholders ?? [], $absolute, $leadingSlash);
            } finally {
                unset(self::$activeUrls[$url]);
            }
        }

        $pattern = $this->rulesProvider->getPattern($name);
        if (isset($placeholders[':strategy'])) {
            return $this->buildWithUrl(clone $this->url, $pattern, $placeholders, $absolute, $leadingSlash);
        }

        $baseUrl = $this->defaultBaseUrl;
        if (!$placeholders && !\str_starts_with($pattern, '//')) {
            // Static paths use literal slashes as separators. A literal "%2F" stays escaped.
            $path = str_replace('%2F', '/', rawurlencode($this->adapter->buildStaticPath($pattern)));
        } else {
            $segments = $this->adapter->buildDynamicPath($pattern, $placeholders ?? []);
            $fragment = isset($placeholders['#']) ? self::requireStringPlaceholder($placeholders['#'], '#') : '';
            $strategy = $this->url->getUpdateStrategy();
            $query = $placeholders['?'] ?? null;
            $queryString = '';
            if ($query !== null && !\is_array($query)) {
                $queryString = (new Query(self::requireStringPlaceholder($query, '?'), $strategy))->getSource();
            }
            if (isset($placeholders[':idn']) && self::requireBoolPlaceholder($placeholders[':idn'], ':idn') && $absolute) {
                $baseUrl = $this->asciiBaseUrl ??= $this->convertBaseUrlToAscii();
            }
            $path = $strategy->updatePath($segments, '/');
            if (\is_array($query)) {
                $queryString = $strategy->updateQuery(self::normalizeQueryItems($query));
            }
            if ($queryString !== '') {
                $path .= '?' . $queryString;
            }
            if ($fragment !== '') {
                $path .= '#' . rawurlencode($fragment);
            }
        }

        if ($absolute) {
            return $path === '' ? $baseUrl : $baseUrl . '/' . $path;
        }
        return $path === '' || $leadingSlash ? '/' . $path : $path;
    }

    private function convertBaseUrlToAscii(): string
    {
        // The default URL has no relative components. Keep the original authority for other builds.
        $url = clone $this->url;
        $url->setConversionIdnToAscii(true)->updateSource();
        return $url->getSource();
    }

    private static function beginBuild(Url $url, ?InjectedUrlBase $base = null, bool $external = false): Url
    {
        self::$activeUrls ??= new \WeakMap();
        if (isset(self::$activeUrls[$url])) {
            $template = self::$activeUrls[$url];
            // A nested internal link can share its URL with an external link
            // or a different builder. Prefer its own already rendered base.
            $strategy = $template instanceof UrlStrategy ? $template : $template->getUpdateStrategy();
            $template = $base?->templateFor($strategy) ?? $template;
            if ($template instanceof UrlStrategy) {
                return Url::createBlank($url->isConversionIdnToAscii(), $template);
            }
            return InjectedUrlBase::copyUrl($template);
        }

        // Nested builds use private copies and never transfer ownership.
        InjectedUrlBase::release($url, $base);

        // External links replace all components. A nested call needs only the
        // original strategy, unless the caller supplied a subclass with extra state.
        self::$activeUrls[$url] = $external && $url::class === Url::class ? $url->getUpdateStrategy() : $url;
        return $url;
    }

    private static function deferRendering(Url $url): bool
    {
        // Compass renders strings immediately. Give an injected strategy only the
        // final components, but preserve any string setters overridden by subclasses.
        return $url::class === Url::class && $url->getUpdateStrategy()::class !== DefaultUrlStrategy::class;
    }

    private static function applyPath(Url $url, string $path): void
    {
        if ($url::class === Url::class) {
            $url->setArrayPath($path === '' ? [] : explode($url->getSeparator(), $path));
        } else {
            $url->setPath($path);
        }
    }

    /** @param PlaceholderMap $placeholders */
    private function buildWithUrl(
        Url $url,
        string $pattern,
        array $placeholders,
        bool $absolute,
        bool $leadingSlash,
    ): string {
        // Repeated leading slashes require segment encoding, even on a static route.
        if (!$placeholders && (!\str_starts_with($pattern, '//') || $this->adapter::class !== FastRouteAdapter::class)) {
            $path = ltrim($this->adapter->buildStaticPath($pattern), '/');
            self::applyPath($url, ($leadingSlash ? '/' : '') . $path);
        } else {
            $segments = $this->adapter->buildDynamicPath($pattern, $placeholders);
            if ($leadingSlash) {
                array_unshift($segments, '');
            }
            $url->setArrayPath($segments);
        }

        if ($this->injectedBase === null || $url !== $this->url) {
            return $this->render($url, $placeholders, $absolute);
        }

        // Keep the rendered link visible to the caller. A temporary strategy or
        // IDN mode must not determine the next route provider's choice of path.
        $idn = $url->isConversionIdnToAscii();
        if (($placeholders[':idn'] ?? false) !== $idn || isset($placeholders[':strategy'])) {
            self::$activeUrls[$url] = $this->injectedBase->preserveForNestedBuild($url);
        }
        try {
            return $this->render($url, $placeholders, $absolute);
        } finally {
            $this->injectedBase->afterRender($url, $idn);
        }
    }

    /**
     * @param PlaceholderMap $placeholders
     * @phpstan-impure
     */
    public function buildExternal(array $placeholders): string
    {
        $source = isset($placeholders[':src']) ? self::requireStringPlaceholder($placeholders[':src'], ':src') : null;
        $url = self::beginBuild($this->externalUrl ??= Url::createBlank(), external: true);
        try {
            if ($source !== null) {
                $url->setConversionIdnToAscii(self::requireBoolPlaceholder($placeholders[':idn'] ?? false, ':idn'));
                if (self::deferRendering($url)) {
                    $url->setSourceParts($source);
                } else {
                    $url->setSource($source);
                }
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
            // setSource() already rendered the URL with the requested IDN setting.
            if (
                $source !== null && \count($placeholders) === 1 && $url::class === Url::class
                && $url->getUpdateStrategy()::class === DefaultUrlStrategy::class
            ) {
                return $url->getSource();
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
                if (\is_array($path)) {
                    $url->setArrayPath(self::normalizePathSegments($path));
                } else {
                    self::applyPath($url, self::requireStringPlaceholder($path, ':path'));
                }
            }
            if (isset($placeholders[':suffix'])) {
                $url->setSuffix(self::requireStringPlaceholder($placeholders[':suffix'], ':suffix'));
            }

            return $this->render($url, $placeholders, true, idnConfigured: $source !== null);
        } catch (InvalidUrlException $e) {
            throw new BadParameterException($e->getMessage(), previous: $e);
        } finally {
            unset(self::$activeUrls[$url]);
        }
    }

    /** @param PlaceholderMap $placeholders */
    private function render(Url $url, array $placeholders, bool $absolute, bool $idnConfigured = false): string
    {
        if (isset($placeholders['#'])) {
            $url->setFragment(self::requireStringPlaceholder($placeholders['#'], '#'));
        }
        if (isset($placeholders['?'])) {
            $query = $placeholders['?'];
            if (\is_array($query)) {
                $url->setArrayQuery(self::normalizeQueryItems($query));
            } else {
                $query = self::requireStringPlaceholder($query, '?');
                if (self::deferRendering($url)) {
                    $url->setArrayQuery((new Query($query))->getAll());
                } else {
                    $url->setQuery($query);
                }
            }
        }
        if (!$idnConfigured) {
            $url->setConversionIdnToAscii(self::requireBoolPlaceholder($placeholders[':idn'] ?? false, ':idn'));
        }

        $original = $url->getUpdateStrategy();
        if (isset($placeholders[':strategy'])) {
            $name = self::requireStringPlaceholder($placeholders[':strategy'], ':strategy');
            $strategy = $this->getStrategy($name);
            if ((self::$activeUrls[$url] ?? null) === $url) {
                // Preserve the original strategy before installing the temporary one.
                self::$activeUrls[$url] = InjectedUrlBase::copyUrl($url);
            }
        }

        try {
            if (isset($strategy)) {
                $url->setUpdateStrategy($strategy);
            }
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
        if (!\is_string($value)) {
            throw new BadParameterException(sprintf('The %s placeholder must be a string.', $name));
        }

        return $value;
    }

    /**
     * @param mixed $value
     */
    private static function requireBoolPlaceholder(mixed $value, string $name): bool
    {
        if (!\is_bool($value)) {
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
        $segments = [];
        foreach ($path as $item) {
            if (!\is_scalar($item) && !$item instanceof \Stringable) {
                throw new BadParameterException('The :path placeholder must contain only scalar or stringable values.');
            }
            $segments[] = (string)$item;
        }
        return $segments;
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
