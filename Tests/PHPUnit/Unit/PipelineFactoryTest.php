<?php
namespace axenox\Deployer\Tests\PHPUnit\Unit;

use axenox\Deployer\Factories\PipelineFactory;
use axenox\Deployer\Interfaces\BuildPipelineInterface;
use axenox\Deployer\Interfaces\DeploymentPipelineInterface;
use axenox\Deployer\Pipelines\Build\ComposerInstall;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;

/** Covers the pipeline selection boundary without a database. */
final class PipelineFactoryTest extends TestCase
{
    /** The stored vendor-relative path resolves to the same prototype as the PHP class. */
    public function testResolvingStoredPrototypePath(): void
    {
        $pipeline = PipelineFactory::createPipelineFromUxon(
            new Workbench(),
            'axenox/deployer/Pipelines/Build/ComposerInstall.php',
            UxonObject::fromJson('{"composer_json":{"require":{}}}'),
            BuildPipelineInterface::class
        );
        self::assertInstanceOf(ComposerInstall::class, $pipeline);
    }

    /** A deployment host cannot select a build prototype. */
    public function testRejectingWrongPipelineFamily(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required pipeline family');
        PipelineFactory::createPipelineFromUxon(
            new Workbench(), '\\' . ComposerInstall::class, new UxonObject(), DeploymentPipelineInterface::class
        );
    }

    /** Stored prototype paths cannot leave their app. */
    public function testRejectingTraversalInPrototypePath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PipelineFactory::createPipelineFromUxon(
            new Workbench(), 'axenox/deployer/Pipelines/Build/../Deploy/Unrelated.php', new UxonObject()
        );
    }

    /** Malformed configuration is not echoed in error messages or linked exceptions. */
    public function testMalformedConfigurationDoesNotExposeValues(): void
    {
        try {
            PipelineFactory::decodeConfiguration('{"token":"private-test-value",');
            self::fail('Malformed pipeline configuration was accepted.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringNotContainsString('private-test-value', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }
}
