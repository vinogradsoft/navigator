<?php
declare(strict_types=1);

namespace Navigator;

use FastRoute\BadRouteException;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use function FastRoute\simpleDispatcher;

/**
 * @phpstan-type Variable array{string, string, ?string}
 * @phpstan-type VariableSegment array{variables: non-empty-list<Variable>, tail: string}
 * @phpstan-type Segment string|VariableSegment
 * @phpstan-type CompiledRoute array{list<Segment>, ?Dispatcher}
 */
class FastRouteAdapter implements Adapter
{
    private const int CACHE_LIMIT = 256;
    private const string DEFAULT_REGEX = '~\A(?:' . Std::DEFAULT_DISPATCH_REGEX . ')\z~';
    // Lookarounds, anchors, boundaries, atomic groups and possessive quantifiers
    // can depend on the text surrounding a placeholder.
    private const string CONTEXT_REGEX = '~\(\?(?:<?[!=]|>)|\(\*|(?<!\[)\^|\$|\\\\[AbBGKzZ]|[*+?}]\+~';

    /** @var array<string, CompiledRoute> Patterns only, never caller-supplied values. */
    private array $routes = [];
    private bool $sharedPatternHit = false;

    /**
     * @param array<string,mixed> $placeholders
     * @return list<string>
     * @inheritDoc
     */
    #[\Override]
    public function buildDynamicPath(string $pattern, array $placeholders = []): array
    {
        $route = $this->routes[$pattern] ?? null;
        $url = '';
        $suffix = '';
        if ($route === null && \count($this->routes) >= self::CACHE_LIMIT) {
            // At capacity, share parsed placeholders across routes with different surrounding text.
            [$url, $core, $suffix] = self::splitLiterals($pattern);
            $route = $this->routes[$core] ?? null;
            if ($route !== null) {
                $this->sharedPatternHit = true;
            }
        }
        [$segments, $dispatcher] = $route ?? $this->compile($core ?? $pattern);
        $omitted = false;
        foreach ($segments as $index => $segment) {
            $part = $this->fillPlaceholders($index === 0, $segment, $placeholders);
            if ($part === null) {
                $omitted = true;
            } elseif ($omitted) {
                throw new BadParameterException('Not enough parameters.');
            } else {
                $url .= $part;
            }
        }

        $url .= $suffix;
        if ($dispatcher !== null && !self::matchesRoute($dispatcher, $url, $segments, $placeholders)) {
            throw new BadParameterException('Placeholder value does not match its route.');
        }
        $trimmed = \ltrim($url, '/');
        $path = \explode('/', $trimmed);
        $slashes = \strlen($url) - \strlen($trimmed);
        if ($slashes > 0 && (\str_starts_with($pattern, '/') || \str_starts_with($pattern, '[/'))) {
            --$slashes;
        }
        if ($slashes > 0) {
            // Keep slashes beyond the root in the first segment so Compass escapes them.
            $path[0] = \str_repeat('/', $slashes) . $path[0];
        }
        return $path;
    }

    /**
     * @param list<Segment> $segments
     * @param array<string,mixed> $placeholders
     */
    private static function matchesRoute(Dispatcher $dispatcher, string $url, array $segments, array $placeholders): bool
    {
        $match = $dispatcher->dispatch('GET', $url);
        if ($match[0] !== Dispatcher::FOUND) {
            return false;
        }
        /** @var array<string, string> $captures */
        $captures = $match[2];
        // A shorter optional variant can match the URL while losing a supplied value.
        foreach ($segments as $segment) {
            if (\is_string($segment)) {
                continue;
            }
            foreach ($segment['variables'] as [, $name]) {
                $input = $placeholders[$name] ?? null;
                if (($captures[$name] ?? null) !== (\is_int($input) ? (string)$input : $input)) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return array{string, string, string} Literal prefix, pattern to parse, literal suffix. */
    private static function splitLiterals(string $pattern): array
    {
        if (\str_contains($pattern, ':') && \preg_match(self::CONTEXT_REGEX, $pattern)) {
            return ['', $pattern, ''];
        }
        $start = \strcspn($pattern, '{[]');
        $prefix = \substr($pattern, 0, $start);
        $pattern = \substr($pattern, $start);
        $end = \strrpos($pattern, '}');
        if ($end !== false && $end + 1 < \strlen($pattern)) {
            $suffix = \substr($pattern, $end + 1);
            // Leave brackets in place so the parser still validates the optional parts.
            if (\strpbrk($suffix, '[]') === false) {
                return [$prefix, \substr($pattern, 0, $end + 1), $suffix];
            }
        }
        return [$prefix, $pattern, ''];
    }

    /** @return CompiledRoute */
    private function compile(string $pattern): array
    {
        if (!\str_contains($pattern, '[') && !\str_ends_with($pattern, ']') && !\str_contains($pattern, ':')) {
            $segments = [$this->compileSimpleSegment($pattern)];
        } else {
            $segments = $this->parseSegments($pattern);
        }

        $names = [];
        $needsContext = false;
        foreach ($segments as $index => $segment) {
            if (\is_string($segment)) {
                if ($index > 0 && $segment === '') {
                    throw new BadParameterException('Empty optional part');
                }
                continue;
            }
            foreach ($segment['variables'] as [, $name, $regex]) {
                if (isset($names[$name])) {
                    throw new BadParameterException(\sprintf('Cannot use the same placeholder "%s" twice', $name));
                }
                $names[$name] = true;
                $needsContext = $needsContext || $regex === null;
            }
        }
        $dispatcher = null;
        if ($needsContext || (\str_contains($pattern, '(') && \str_contains($pattern, ':'))) {
            // FastRoute rejects capturing groups even in omitted optional parts.
            $dispatcher = self::compileDispatcher($pattern);
        }

        if (\count($this->routes) >= self::CACHE_LIMIT) {
            if ($this->sharedPatternHit) {
                // Keep sharing patterns at capacity while the lookup is paying off.
                unset($this->routes[\array_key_first($this->routes)]);
                $this->sharedPatternHit = false;
            } else {
                // On repeated misses, avoid scanning for the oldest key on every insertion.
                $this->routes = \array_slice($this->routes, \intdiv(self::CACHE_LIMIT, 2), preserve_keys: true);
            }
        }
        return $this->routes[$pattern] = [$segments, $needsContext ? $dispatcher : null];
    }

    /** @return list<Segment> */
    private function parseSegments(string $pattern): array
    {
        // Brackets inside a placeholder belong to its expression. Match the whole
        // placeholder before trying the alternative for an optional boundary.
        $route = \rtrim($pattern, ']');
        $numOptionals = \strlen($pattern) - \strlen($route);
        $count = \preg_match_all(
            '~' . Std::VARIABLE_REGEX . ' | \[~x', $route, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );
        if ($count === false) {
            throw new BadParameterException('Failed to parse route pattern.');
        }

        $segments = [];
        $variables = [];
        $offset = 0;
        foreach ($matches as $match) {
            [$token, $position] = $match[0];
            $literal = \substr($route, $offset, $position - $offset);
            if ($token === '[') {
                $segments[] = $variables === [] ? $literal : ['variables' => $variables, 'tail' => $literal];
                $variables = [];
            } else {
                $name = $match[1][0];
                $regex = isset($match[2]) ? self::compileConstraint($name, \trim($match[2][0])) : self::DEFAULT_REGEX;
                $variables[] = [$literal, $name, $regex];
            }
            $offset = $position + \strlen($token);
        }
        if ($numOptionals !== \count($segments)) {
            if (\preg_match('~' . Std::VARIABLE_REGEX . '(*SKIP)(*F) | \]~x', $route)) {
                throw new BadParameterException('Optional segments can only occur at the end of a route');
            }
            throw new BadParameterException("Number of opening '[' and closing ']' does not match");
        }

        $tail = \substr($route, $offset);
        $segments[] = $variables === [] ? $tail : ['variables' => $variables, 'tail' => $tail];
        return $segments;
    }

    private static function compileDispatcher(string $pattern): Dispatcher
    {
        try {
            return simpleDispatcher(static function (RouteCollector $routes) use ($pattern): void {
                $routes->get($pattern, true);
            });
        } catch (BadRouteException $e) {
            throw new BadParameterException($e->getMessage(), previous: $e);
        } catch (\TypeError $e) {
            // FastRoute 1.x calls count() on the result of preg_split(), even
            // when PCRE reports a resource limit by returning false.
            if (\preg_last_error() === PREG_NO_ERROR) {
                throw $e;
            }
            throw new BadParameterException('Failed to parse route pattern.', previous: $e);
        }
    }

    private static function compileConstraint(string $name, string $constraint): ?string
    {
        $regex = '~\A(?:' . $constraint . ')\z~';
        // Convert PCRE compilation warnings into a route error before caching.
        if (@\preg_match($regex, '') === false) {
            throw new BadParameterException(\sprintf('Invalid route expression for placeholder "%s".', $name));
        }
        return \preg_match(self::CONTEXT_REGEX, $constraint) ? null : $regex;
    }

    /** @return Segment */
    private function compileSimpleSegment(string $segment): string|array
    {
        if (!\str_contains($segment, '{')) {
            return $segment;
        }

        // Without constraints the captures alternate between literal text and placeholder names.
        $parts = \preg_split('~' . Std::VARIABLE_REGEX . '~x', $segment, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            throw new BadParameterException('Failed to parse route pattern.');
        }
        $variables = [];
        $last = \count($parts) - 1;
        for ($i = 0; $i < $last; $i += 2) {
            $variables[] = [$parts[$i], $parts[$i + 1], self::DEFAULT_REGEX];
        }
        return $variables === [] ? $segment : ['variables' => $variables, 'tail' => $parts[$last]];
    }

    /**
     * @param Segment $segment
     * @param array<string,mixed> $placeholders
     */
    private function fillPlaceholders(bool $required, string|array $segment, array $placeholders): ?string
    {
        if (\is_string($segment)) {
            if ($required) {
                return $segment;
            }
            $include = $placeholders[$segment] ?? false;
            if (!\is_bool($include)) {
                throw new BadParameterException('Invalid placeholder type.');
            }
            return $include ? $segment : null;
        }

        $missing = 0;
        $result = '';
        foreach ($segment['variables'] as [$prefix, $name, $regex]) {
            $data = $placeholders[$name] ?? null;
            if ($data === null) {
                if ($required) {
                    throw new BadParameterException('Not enough parameters.');
                }
                ++$missing;
                continue;
            }
            if (!\is_string($data) && !\is_int($data)) {
                throw new BadParameterException('Invalid placeholder type.');
            }

            $value = (string)$data;
            if ($regex !== null && !\preg_match($regex, $value)) {
                throw new BadParameterException('Placeholder value does not match its route.');
            }

            $result .= $prefix . $value;
        }

        if ($missing !== 0) {
            if ($missing === \count($segment['variables'])) {
                return null;
            }
            throw new BadParameterException('Not enough parameters.');
        }
        return $result . $segment['tail'];
    }

    #[\Override]
    public function buildStaticPath(string $pattern): string
    {
        // Subclasses may override buildDynamicPath() even for literal routes.
        if (
            static::class === self::class && !\str_contains($pattern, '{')
            && !\str_contains($pattern, '[') && !\str_ends_with($pattern, ']')
        ) {
            return \str_starts_with($pattern, '/') ? \substr($pattern, 1) : $pattern;
        }
        return implode('/', $this->buildDynamicPath($pattern));
    }
}
