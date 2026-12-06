<?php

namespace axenox\Deployer\Tests\PHPUnit\Integration;

use axenox\Deployer\Common\Pipelines\Build\LocalBuildPlatform;
use axenox\Deployer\Common\Pipelines\BuildTask;
use axenox\Deployer\Pipelines\Build\ComposerInstall;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Executes an offline Composer stand-in plus local tar to verify isolated build output.
 */
final class ComposerInstallPipelineTest extends TestCase
{
    private ?string $fixture = null;

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown(): void
    {
        if ($this->fixture !== null) {
            LocalBuildPlatform::removeWorkspace($this->fixture);
        }
        parent::tearDown();
    }

    /**
     * The successful build publishes matching evidence and deployer-ready files without staging authentication.
     */
    public function testPublishesArchiveAndMatchingEvidence(): void
    {
        [$pipeline, $task, $artifacts] = $this->createPipeline(0);
        $run = $pipeline->run($task);
        $output = implode('', iterator_to_array($run, false));
        $result = $run->getReturn();
        self::assertSame(99, $result->getStatus());
        self::assertStringContainsString('Authentication: [redacted]', $output);
        self::assertStringNotContainsString('sample-fixture-token', $output);
        self::assertStringNotContainsString('sample-shared-token', $output);
        self::assertStringNotContainsString('sample-default-removed', $output);
        self::assertSame(['demo/example', 'demo/dev-tool'], array_column($result->getPackages()['packages'], 'name'));
        $archive = $result->getArtifact();
        $listing = CliCommandRunner::runCliCommandIntoArray('tar', ['-tzf', $archive])['stdout'];
        self::assertStringContainsString('vendor/autoload.php', $listing);
        self::assertStringContainsString('composer.phar', $listing);
        self::assertStringNotContainsString('auth.json', $listing);
        self::assertStringNotContainsString('.composer/', $listing);
        self::assertSame(
            $result->getComposerLock(),
            CliCommandRunner::runCliCommandIntoArray('tar', ['-xOzf', $archive, 'composer.lock'])['stdout']
        );
        $manifest = CliCommandRunner::runCliCommandIntoArray('tar', ['-xOzf', $archive, 'composer.json'])['stdout'];
        self::assertSame(
            '@php vendor/axenox/packagemanager/bin/composer-script.php composerFinishInstall',
            json_decode($manifest, true)['scripts']['post-install-cmd'][1]
        );
        self::assertSame(['.', '..', 'test+build.tar.gz'], scandir($artifacts));
    }

    /**
     * A nonzero Composer exit is not mistaken for success even if it leaves a plausible vendor and lock.
     */
    public function testFailedComposerDoesNotPublishOrLeakCredentials(): void
    {
        [$pipeline, $task, $artifacts] = $this->createPipeline(12);
        $output = '';
        try {
            foreach ($pipeline->run($task) as $line) {
                $output .= $line;
            }
            self::fail('A failed Composer run must throw.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('exit code 12', $error->getMessage());
            self::assertStringNotContainsString('sample-fixture-token', (string) $error);
        }
        self::assertStringContainsString('Authentication: [redacted]', $output);
        self::assertStringNotContainsString('sample-fixture-token', $output);
        self::assertSame(['.', '..'], scandir($artifacts));
    }

    /**
     * A name collision must not overwrite an existing artifact or leak the new workspace.
     */
    public function testExistingArtifactIsNeverReplaced(): void
    {
        [$pipeline, $task, $artifacts] = $this->createPipeline(0);
        mkdir($artifacts);
        file_put_contents($artifacts . '/test+build.tar.gz', 'existing build');
        try {
            iterator_to_array($pipeline->run($task));
            self::fail('A build artifact must not replace an existing file.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Cannot publish build output', $error->getMessage());
        }
        self::assertSame('existing build', file_get_contents($artifacts . '/test+build.tar.gz'));
        self::assertSame(['.', '..', 'test+build.tar.gz'], scandir($artifacts));
    }

    /**
     * Configure an offline process fixture and its isolated artifact root.
     *
     * @return array{ComposerInstall, BuildTask, string}
     */
    private function createPipeline(int $exitCode): array
    {
        if ((new ExecutableFinder())->find('tar') === null) {
            self::markTestSkipped('Local tar is not available.');
        }
        $this->fixture = LocalBuildPlatform::createWorkspace(dirname(__DIR__, 3));
        $fakeComposer = $this->fixture . '/fixture-composer.php';
        $script = <<<'PHP'
            <?php
            $auth = json_decode(getenv('COMPOSER_AUTH'), true)['github-oauth'];
            if ($auth !== ['example.invalid' => 'sample-fixture-token', 'shared.invalid' => 'sample-shared-token']) {
                exit(71);
            }
            echo 'Authentication: ' . $auth['example.invalid'] . PHP_EOL;
            fwrite(STDERR, 'Other repo: ' . $auth['shared.invalid'] . PHP_EOL);
            mkdir('vendor/axenox/packagemanager/bin', 0777, true);
            file_put_contents('vendor/autoload.php', '<?php');
            file_put_contents('vendor/axenox/packagemanager/bin/composer-script.php', '<?php');
            file_put_contents('composer.lock', '{"packages":[{"name":"demo/example","version":"1.0.0"}],'
                . '"packages-dev":[{"name":"demo/dev-tool","version":"1.0.0"}]}');
            PHP;
        file_put_contents($fakeComposer, $script . PHP_EOL . "exit({$exitCode});");
        $pipeline = new ComposerInstall($fakeComposer);
        $pipeline->useDefaultComposerAuth(new UxonObject([
            'github-oauth' => ['example.invalid' => 'sample-default-removed', 'shared.invalid' => 'sample-shared-token'],
        ]));
        $pipeline->importUxonObject(new UxonObject([
            'composer_json' => ['require' => ['demo/example' => '1.0.0']],
            'composer_auth' => ['github-oauth' => ['example.invalid' => 'sample-fixture-token']],
        ]));
        $artifacts = $this->fixture . '/artifacts';
        $task = new BuildTask(
            'offline',
            '1.0.0',
            'test+build',
            $artifacts,
            CliCommandRunner::findPhpExecutable(),
            '',
            '',
            null,
            null
        );
        return [$pipeline, $task, $artifacts];
    }
}
