<?php

namespace Kalimulhaq\Rememberry\Tests\Unit\Http;

use Kalimulhaq\Rememberry\Http\Middleware\CacheResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CacheResponseTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function middlewareStrings(): array
    {
        $class = CacheResponse::class;

        return [
            'nothing' => [[], $class],
            'fresh seconds' => [['fresh' => 300], $class.':300'],
            'fresh and namespace' => [['fresh' => 300, 'namespace' => 'reports'], $class.':300,reports'],
            'all three' => [['fresh' => 300, 'namespace' => 'reports', 'shared' => true], $class.':300,reports,shared'],
            'namespace only' => [['namespace' => 'reports'], $class.':,reports'],
            'shared only' => [['shared' => true], $class.':,,shared'],
            'fresh and shared' => [['fresh' => 300, 'shared' => true], $class.':300,,shared'],
            'zero seconds' => [['fresh' => 0], $class.':0'],
            'shared off' => [['fresh' => 300, 'shared' => false], $class.':300'],
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('middlewareStrings')]
    public function test_using_builds_the_middleware_string(array $arguments, string $expected): void
    {
        $this->assertSame($expected, CacheResponse::using(...$arguments));
    }
}
