<?php

declare(strict_types=1);

namespace ExpandingWeb\AgentReadiness\Test\Unit\Metadata;

use ExpandingWeb\AgentReadiness\Model\Config;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class VersionMetadataTest extends TestCase
{
    public function testComposerVersionMatchesTheModuleVersionConstant(): void
    {
        $configFile = (new ReflectionClass(Config::class))->getFileName();
        $moduleRoot = dirname((string)$configFile, 2);
        $composer = json_decode((string)file_get_contents($moduleRoot . '/composer.json'), true);

        $this->assertIsArray($composer);
        $this->assertArrayHasKey('version', $composer, 'composer.json must declare the Marketplace package version');
        $this->assertSame(Config::VERSION, $composer['version']);
    }
}
