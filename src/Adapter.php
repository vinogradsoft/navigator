<?php
declare(strict_types=1);

namespace Navigator;

interface Adapter
{
    /**
     * @throws BadParameterException
     */
    public function buildStaticPath(string $pattern): string;

    /**
     * @param array<string,mixed> $placeholders
     * @return list<string>
     * @throws BadParameterException
     */
    public function buildDynamicPath(string $pattern, array $placeholders = []): array;
}
