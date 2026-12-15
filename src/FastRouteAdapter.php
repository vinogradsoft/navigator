<?php
declare(strict_types=1);

namespace Navigator;

use FastRoute\RouteParser\Std;

class FastRouteAdapter implements Adapter
{
    /**
     * @param array<string,mixed> $placeholders
     * @return list<string>
     * @inheritDoc
     */
    #[\Override]
    public function buildDynamicPath(string $pattern, array $placeholders = []): array
    {
        $routeWithoutClosingOptionals = rtrim($pattern, ']');
        $numOptionals = strlen($pattern) - strlen($routeWithoutClosingOptionals);
        $segments = preg_split('~' . Std::VARIABLE_REGEX . '(*SKIP)(*F) | \[~x', $routeWithoutClosingOptionals);
        if ($segments === false) {
            throw new BadParameterException('Failed to parse route pattern.');
        }

        /** @var list<string> $segments */
        if ($numOptionals !== count($segments) - 1) {
            if (preg_match('~' . Std::VARIABLE_REGEX . '(*SKIP)(*F) | \]~x', $routeWithoutClosingOptionals)) {
                throw new BadParameterException('Optional segments can only occur at the end of a route');
            }
            throw new BadParameterException("Number of opening '[' and closing ']' does not match");
        }

        $omitted = false;
        $url = '';
        foreach ($segments as $index => $segment) {
            if ($index > 0 && $segment === '') {
                throw new BadParameterException('Empty optional part');
            }

            $part = $this->fillPlaceholders($index === 0, $segment, $placeholders);
            if ($part === null) {
                $omitted = true;
            } elseif ($omitted) {
                throw new BadParameterException('Not enough parameters.');
            } else {
                $url .= $part;
            }
        }

        return explode('/', ltrim($url, '/'));
    }

    /** @param array<string,mixed> $placeholders */
    private function fillPlaceholders(bool $required, string $segment, array $placeholders): ?string
    {
        $matchesCount = preg_match_all(
            '~' . Std::VARIABLE_REGEX . '~x', $segment, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER
        );
        if ($matchesCount === false) {
            throw new BadParameterException('Failed to parse route pattern.');
        }
        if ($matchesCount === 0) {
            if ($required) {
                return $segment;
            }
            $include = $placeholders[$segment] ?? false;
            if (!is_bool($include)) {
                throw new BadParameterException('Invalid placeholder type.');
            }
            return $include ? $segment : null;
        }

        $missing = 0;
        $offset = 0;
        $result = '';
        foreach ($matches as $set) {
            $data = $placeholders[$set[1][0]] ?? null;
            if (!$required && $data === null) {
                ++$missing;
                continue;
            }
            if ($data === null) {
                throw new BadParameterException('Not enough parameters.');
            }
            if (!is_string($data) && !is_int($data)) {
                throw new BadParameterException('Invalid placeholder type.');
            }

            $regex = isset($set[2]) ? trim($set[2][0]) : Std::DEFAULT_DISPATCH_REGEX;
            if (!preg_match('~\A(?:' . $regex . ')\z~', (string)$data)) {
                throw new BadParameterException('Placeholder value does not match its route.');
            }

            // Only substitute tokens from the pattern, never from an earlier value.
            [$token, $position] = $set[0];
            $result .= substr($segment, $offset, $position - $offset) . $data;
            $offset = $position + strlen($token);
        }

        if ($missing === $matchesCount) {
            return null;
        }
        if ($missing !== 0) {
            throw new BadParameterException('Not enough parameters.');
        }
        return $result . substr($segment, $offset);
    }

    #[\Override]
    public function buildStaticPath(string $pattern): string
    {
        return implode('/', $this->buildDynamicPath($pattern));
    }
}
