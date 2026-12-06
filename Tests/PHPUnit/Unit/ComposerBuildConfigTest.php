<?php

namespace axenox\Deployer\Tests\PHPUnit\Unit;

use axenox\Deployer\Common\Pipelines\Build\ComposerBuildConfig;
use axenox\Deployer\Common\Pipelines\Build\LocalBuildPlatform;
use axenox\Deployer\Pipelines\Build\ComposerInstall;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\UxonMapError;
use PHPUnit\Framework\TestCase;

/**
 * Verifies portable archive settings, asset repositories and Composer log filtering without running a process.
 */
final class ComposerBuildConfigTest extends TestCase
{
    /**
     * The cache workaround only adds entries for locked asset packages and preserves configured repositories.
     */
    public function testAssetRepositoriesPrecedeConfiguredSources(): void
    {
        $repositories = ['internal' => ['type' => 'composer', 'url' => 'https://example.invalid']];
        $manifest = ['repositories' => $repositories];
        $lock = '{"packages":[{"name":"exface/core"},{"name":"npm-asset/some-lib"},{"name":"bower-asset/theme"}]}';

        self::assertSame($manifest, ComposerBuildConfig::addAssetRepositories($manifest, null));
        $resolved = ComposerBuildConfig::addAssetRepositories($manifest, $lock)['repositories'];
        self::assertSame([
            'type' => 'composer',
            'url' => 'https://cdn.asset-packagist.org/p/npm-asset/some-lib/latest.json',
            'only' => ['npm-asset/some-lib'],
        ], $resolved[0]);
        self::assertSame(['bower-asset/theme'], $resolved[1]['only']);
        self::assertSame($repositories['internal'], $resolved['internal']);
    }

    /**
     * The archive must contain the deployable tree, and traversal or credential entries are never valid.
     */
    public function testRejectsUnsafeArchiveEntries(): void
    {
        $required = LocalBuildPlatform::REQUIRED_ENTRIES;
        self::assertSame([...$required, 'docs/hello world.txt'], LocalBuildPlatform::normalizeArchiveEntries(
            [...$required, 'docs\\hello world.txt']
        ));
        foreach ([
            ['vendor'],
            [...$required, 'vendor/../README'],
            [...$required, 'C:\\private.txt'],
            [...$required, 'vendor/AUTH.JSON'],
            [...$required, '/etc/passwd'],
        ] as $invalid) {
            try {
                LocalBuildPlatform::normalizeArchiveEntries($invalid);
                self::fail('Accepted an incomplete or unsafe archive entry list.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    /**
     * A link whose final target is archived also needs its intermediate directories to be archived.
     */
    public function testArchiveLinkCannotGoThroughAnUnselectedDirectory(): void
    {
        $workspace = LocalBuildPlatform::createWorkspace(dirname(__DIR__, 3));
        try {
            mkdir($workspace . '/vendor');
            mkdir($workspace . '/unselected');
            file_put_contents($workspace . '/vendor/target.php', '<?php');
            if (! @symlink('../unselected/../vendor/target.php', $workspace . '/vendor/link.php')) {
                self::markTestSkipped('Creating local symbolic links is not available.');
            }
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('unavailable directory');
            LocalBuildPlatform::validateArchiveEntries($workspace, ['vendor']);
        } finally {
            LocalBuildPlatform::removeWorkspace($workspace);
        }
    }

    /**
     * The built-in UXON mapper accepts only the build-specific settings.
     */
    public function testImportsSettingsAndRejectsRunInputs(): void
    {
        $pipeline = new ComposerInstall();
        $pipeline->importUxonObject(new UxonObject([
            'composer_json' => ['require' => ['demo/example' => '001']],
            'source_files' => LocalBuildPlatform::REQUIRED_ENTRIES,
            'composer_timeout' => 60,
            'asset_packagist_cache_fix' => true,
        ]));
        $manifest = $pipeline->exportUxonObject()->getProperty('composer_json')->toArray();
        self::assertSame('001', json_decode(ComposerBuildConfig::encodeObject($manifest), true)['require']['demo/example']);

        $this->expectException(UxonMapError::class);
        $pipeline->importUxonObject(new UxonObject(['build_name' => 'another-build']));
    }

    /**
     * Composer output may split authentication strings across chunks and mix trace lines with diagnostics.
     */
    public function testFiltersComposerOutputWithoutDroppingDiagnostics(): void
    {
        $filtered = ComposerBuildConfig::filterCommandOutput(
            ["  - Lock", "ing demo/demo\nInstalling demo/demo\nToken: sec", "ret-value\nError: 100% unavailable"],
            ['github-oauth' => ['example.invalid' => 'secret-value']]
        );
        self::assertSame(
            "Installing demo/demo\nToken: [redacted]\nError: 100% unavailable\n",
            implode('', iterator_to_array($filtered))
        );
    }
}
