<?php
declare(strict_types=1);

namespace Unit;

use Navigator\ArrayRulesProvider;
use Navigator\RoutConfigurationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ArrayRulesProviderTest extends TestCase
{
    private ArrayRulesProvider $rulesProvider;
    private string $var1 = 'user/profile';
    private string $var2 = 'user.profile';
    private string $var3 = 'user_profile';
    private string $var4 = 'user:profile';
    private string $var5 = 'test';

    private string $value1 = '/user/profile';
    private string $value2 = '/user/profile2';
    private string $value3 = '/user/profile3';
    private string $value4 = '/test';
    private string $value5 = '/test/test';

    /**
     * @inheritDoc
     */
    public function setUp(): void
    {
        $this->rulesProvider = new ArrayRulesProvider(
            [
                $this->var1 => $this->value1,
                $this->var2 => $this->value2,
                $this->var3 => $this->value3,
                $this->var4 => $this->value4,
                $this->var5 => $this->value5,
            ]
        );
    }

    /**
     * @return void
     */
    public function testGetPattern(): void
    {
        $result1 = $this->rulesProvider->getPattern($this->var1);
        $result2 = $this->rulesProvider->getPattern($this->var2);
        $result3 = $this->rulesProvider->getPattern($this->var3);
        $result4 = $this->rulesProvider->getPattern($this->var4);
        $result5 = $this->rulesProvider->getPattern($this->var5);
        self::assertEquals($this->value1, $result1);
        self::assertEquals($this->value2, $result2);
        self::assertEquals($this->value3, $result3);
        self::assertEquals($this->value4, $result4);
        self::assertEquals($this->value5, $result5);

        $result1 = $this->rulesProvider->getPattern('/' . $this->var1);
        $result2 = $this->rulesProvider->getPattern('/' . $this->var2);
        $result3 = $this->rulesProvider->getPattern('/' . $this->var3);
        $result4 = $this->rulesProvider->getPattern('/' . $this->var4);
        $result5 = $this->rulesProvider->getPattern('/' . $this->var5);
        self::assertEquals($this->value1, $result1);
        self::assertEquals($this->value2, $result2);
        self::assertEquals($this->value3, $result3);
        self::assertEquals($this->value4, $result4);
        self::assertEquals($this->value5, $result5);

        $result1 = $this->rulesProvider->getPattern('//' . $this->var1);
        $result2 = $this->rulesProvider->getPattern('//' . $this->var2);
        $result3 = $this->rulesProvider->getPattern('//' . $this->var3);
        $result4 = $this->rulesProvider->getPattern('//' . $this->var4);
        $result5 = $this->rulesProvider->getPattern('//' . $this->var5);
        self::assertEquals($this->value1, $result1);
        self::assertEquals($this->value2, $result2);
        self::assertEquals($this->value3, $result3);
        self::assertEquals($this->value4, $result4);
        self::assertEquals($this->value5, $result5);
    }

    /**
     * @return void
     */
    public function testGetPatternException(): void
    {
        $this->expectException(RoutConfigurationException::class);
        $this->rulesProvider->getPattern('no');
    }

    #[DataProvider('getData')]
    public function testConstructAndGetPatternException(string $name, string $badName): void
    {
        $this->expectException(RoutConfigurationException::class);
        $this->rulesProvider = new ArrayRulesProvider(
            [
                $badName => $this->value1,
            ]
        );
        $this->rulesProvider->getPattern($name);
    }

    /**
     * @return list<array{string, string}>
     */
    public static function getData(): array
    {
        return [
            ['/user', '/user'],
            [' /user', '/user'],
            [' /user', ' /user'],
            ['user', '/user'],
            ['user', ' /user'],
            [' user', ' /user'],
            ['user', '/'],
            ['/', '/'],
            [' /', '/'],
            ['/ ', '/'],
            ['/', ' /'],
            ['/', '/ '],
            [' /', '/ '],
            [' / ', ' / '],
            ['/ ', '/ '],
            [' /', ' /'],
            ['/', ''],
            ['/ ', ' '],
            [' / ', ' '],
            [' /', ' '],
            ['', '/'],
            ['', ''],
            [' ', ' '],
            [' ', ''],
            ['         ', ''],
            ["/ \t\n\r\0\x0B", ''],
            ['', ' '],
        ];
    }
}
