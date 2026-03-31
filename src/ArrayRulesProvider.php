<?php
declare(strict_types=1);

namespace Navigator;

class ArrayRulesProvider implements RulesProvider
{
    private const ROUTE_NAME_TRIM_CHARACTERS = "/ \t\n\r\0\x0B";

    /**
     * @param array<string,string> $rules
     */
    public function __construct(protected array $rules) {}

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getPattern(string $name): string
    {
        $name = ltrim($name, self::ROUTE_NAME_TRIM_CHARACTERS);
        if ($name === '') {
            throw new RoutConfigurationException('The name cannot be empty.');
        }

        return $this->rules[$name] ?? throw new RoutConfigurationException('No route with this name was found.');
    }
}
