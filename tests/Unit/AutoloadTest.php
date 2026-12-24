<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every class of the SDK can be loaded by its name alone.
 */
#[CoversNothing]
final class AutoloadTest extends TestCase
{
    #[Test]
    public function everyFileHoldsOneTypeNamedAfterIt(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $checked = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src)) as $file) {
            $path = (string) $file;
            // src/Types/ has a classmap in composer.json; the stubs are generated.
            if (!str_ends_with($path, '.php') || str_contains($path, '/Types/') || str_contains($path, '/Stubs/')) {
                continue;
            }

            preg_match_all('/^(?:final |abstract |readonly )*(?:class|enum|interface|trait) (\w+)/m', (string) file_get_contents($path), $types);

            $this->assertSame([basename($path, '.php')], $types[1], $path);
            $checked++;
        }

        $this->assertGreaterThan(50, $checked);
    }

    /**
     * An application may use a package that only this one requires. Taking it out
     * is a change for a major version, also when nothing in src/ needs it.
     */
    #[Test]
    public function packagesThatArriveThroughThisOneStayRequired(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        foreach (['google/protobuf', 'grpc/grpc', 'guzzlehttp/guzzle', 'nyholm/psr7', 'psr/http-message', 'psr/log'] as $package) {
            $this->assertArrayHasKey($package, $composer['require']);
        }
    }
}
