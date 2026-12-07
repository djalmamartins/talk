<?php

declare(strict_types=1);

namespace ConnectTalk\Tests\Unit;

use ConnectTalk\Support\Version;
use PHPUnit\Framework\TestCase;

/** A versão mostrada no menu e no /health é a do topo do CHANGELOG. */
final class VersionTest extends TestCase
{
    public function testVersionMatchesTopOfChangelog(): void
    {
        $changelog = (string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md');
        self::assertMatchesRegularExpression('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog);
        preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $m);
        self::assertSame($m[1], Version::NUMBER);
    }
}
