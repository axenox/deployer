<?php

namespace axenox\Deployer\Tests\PHPUnit\Unit;

use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\ReleaseDeploymentTask;
use axenox\Deployer\Interfaces\ConfigurationDeploymentTaskInterface;
use axenox\Deployer\Interfaces\PublishesOtaInterface;
use axenox\Deployer\Pipelines\Deploy\LocalBldAzureAppServiceManualInstall;
use axenox\Deployer\Pipelines\Deploy\LocalBldUpdaterCron;
use axenox\Deployer\Pipelines\Deploy\LocalBldUpdaterPull;
use axenox\Deployer\Pipelines\Deploy\LocalBldUpdaterPush;
use axenox\Deployer\Pipelines\Deploy\LocalBldUsbSelfExtractor;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\UxonMapError;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/** Exercises package preparation and transport without running any installer or contacting a host. */
final class DeploymentPipelineTest extends TestCase
{
    private const ARCHIVE = "\x1f\x8b\x00\xffarchive\r\n";

    private string $directory;
    private string $archive;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp(): void
    {
        $this->directory = __DIR__ . DIRECTORY_SEPARATOR . '.deployment-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $this->archive = $this->directory . DIRECTORY_SEPARATOR . 'build.tar.gz';
        file_put_contents($this->archive, self::ARCHIVE);
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->directory) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** The archive starts immediately after the compiler halt and stays unmodified. */
    public function testPackagePreservesInstallerContractAndIsolatesAttempts(): void
    {
        $pipeline = $this->configure(new LocalBldUsbSelfExtractor(), 'Windows');
        $pipeline->importUxonObject(new UxonObject([
            'config' => ['System.config.json' => ['NAME' => "O'Reilly\\[#php#]"]],
            'local_packages' => ['client/payload'],
            'keep_releases' => -1,
        ]));
        $run = $pipeline->run($this->release('first'));
        $log = implode('', iterator_to_array($run));
        $artifact = $run->getReturn()->getArtifact();
        $this->assertSame(67, $run->getReturn()->getStatus());
        $this->assertSame(realpath($this->directory), dirname($artifact));
        $this->assertStringContainsString('cd /d C:\\Apps\\Workbench', $log);
        $this->assertStringContainsString('mklink /D', $log);

        $bytes = file_get_contents($artifact);
        $footer = token_get_all($bytes);
        $this->assertSame(self::ARCHIVE, end($footer)[1]);
        $stub = substr($bytes, 0, -strlen(self::ARCHIVE));
        $this->assertStringEndsWith('__HALT_COMPILER();', $stub);
        $this->assertStringContainsString('$relativeDeployPath = \'.\';', $stub);
        $this->assertStringContainsString('$keepReleases = -1;', $stub);
        $this->assertStringContainsString("'default_app_config' =>", $stub);
        $this->assertStringContainsString(var_export("O'Reilly\\[#php#]", true), $stub);
        $this->assertStringContainsString("'client/payload'", $stub);

        $second = $pipeline->run($this->release('second'));
        iterator_to_array($second);
        $this->assertNotSame($artifact, $second->getReturn()->getArtifact());
        $this->expectException(RuntimeException::class);
        try {
            iterator_to_array($pipeline->run($this->release('first')));
        } finally {
            $this->assertSame($bytes, file_get_contents($artifact));
            $this->assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*.part'));
        }
    }

    /** Reject a non-release task before doing any work. */
    public function testConfigurationTaskCannotGeneratePackage(): void
    {
        $task = $this->createStub(ConfigurationDeploymentTaskInterface::class);
        $this->expectException(InvalidArgumentException::class);
        iterator_to_array((new LocalBldUpdaterPull())->run($task));
    }

    /** Host settings cannot be supplied by prototype UXON. */
    public function testHostSettingsCannotBeOverriddenByUxon(): void
    {
        $this->expectException(UxonMapError::class);
        (new LocalBldUpdaterPull())->importUxonObject(new UxonObject([
            'host_path_to_installation_root' => '/wrong',
        ]));
    }

    /** Reject paths that the legacy installer's unquoted shell command cannot use. */
    public function testUnsafeHostPathIsRejectedBeforePackaging(): void
    {
        $pipeline = $this->configure(new LocalBldUpdaterPull());
        $pipeline->setHostPathToInstallationRoot('/srv/not safe');
        $this->expectException(InvalidArgumentException::class);
        try {
            iterator_to_array($pipeline->run($this->release('unsafe-path')));
        } finally {
            $this->assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*.phx*'));
        }
    }

    /** Failed preparation does not publish an artifact and cleans its reservation. */
    public function testEmptyArchiveDoesNotLeavePartialPackage(): void
    {
        file_put_contents($this->archive, '');
        $this->expectException(RuntimeException::class);
        try {
            iterator_to_array($this->configure(new LocalBldUpdaterPull())->run($this->release('empty')));
        } finally {
            $this->assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*.phx*'));
        }
    }

    /** Polling and Azure stay manual at their respective host-side boundaries. */
    public function testCronAndAzureReportTheirDistinctPendingStates(): void
    {
        $cron = $this->configure(new LocalBldUpdaterCron());
        $this->assertInstanceOf(PublishesOtaInterface::class, $cron);
        $url = 'https://build.example/api/deployer/ota/project/0x1234';
        $cron->setOtaSourceUrl($url);
        $run = $cron->run($this->release('cron'));
        $log = implode('', iterator_to_array($run));
        $this->assertStringContainsString('configure SelfUpdate on the host', $log);
        $this->assertStringContainsString('SELF_UPDATE.SOURCE.URL to ' . $url, $log);
        $this->assertSame(60, $run->getReturn()->getStatus());

        $azure = $this->configure(new LocalBldAzureAppServiceManualInstall());
        $azure->importUxonObject(new UxonObject(['app_service_name' => 'example-app']));
        $run = $azure->run($this->release('azure'));
        $log = implode('', iterator_to_array($run));
        $this->assertStringContainsString('https://example-app.scm.azurewebsites.net/api/zipdeploy', $log);
        $this->assertStringContainsString('cd /srv/workbench', $log);
        $this->assertSame(67, $run->getReturn()->getStatus());
    }

    /** The optional endpoint can be shown only without embedded or query-string credentials. */
    public function testPullRefusesToLogCredentialsInOtaEndpoint(): void
    {
        $pipeline = $this->configure(new LocalBldUpdaterPull());
        foreach ([
            'https://user:test-password@build.example/api/deployer/ota/project/0x1234',
            'https://build.example/api/deployer/ota/project/0x1234?token=test-password',
        ] as $url) {
            try {
                $pipeline->setOtaSourceUrl($url);
                $this->fail('An OTA URL that may expose credentials was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringNotContainsString('test-password', $exception->getMessage());
            }
        }
        $run = $pipeline->run($this->release('pull-no-url'));
        $this->assertStringContainsString('from your build-server administrator', implode('', iterator_to_array($run)));
        $this->assertSame(60, $run->getReturn()->getStatus());
    }

    /** Verify the actual multipart request without doing any network I/O. */
    public function testPushPreservesResponseEvidenceWithoutInferringHostStatus(): void
    {
        $seen = [];
        $pipeline = $this->makePush($seen, new Response(200, [], 'Installation status: Failure'));
        $this->setConnection($pipeline, 'https://host.example/api/updater/upload-file', true);
        $run = $pipeline->run($this->release('push-success'));
        $this->assertStringContainsString('Installation status: Failure', implode('', iterator_to_array($run)));
        $this->assertSame(60, $run->getReturn()->getStatus());
        $this->assertTrue($seen[0]['options']['verify']);
        $this->assertFalse($seen[0]['options']['allow_redirects']);
        $this->assertSame('POST', $seen[0]['request']->getMethod());
        $this->assertSame('Basic ' . base64_encode('updater:test-password'), $seen[0]['request']->getHeaderLine('Authorization'));
        $this->assertStringContainsString('name="file1"', $seen[0]['multipart']);
        $this->assertStringContainsString(basename($run->getReturn()->getArtifact()), $seen[0]['multipart']);
        $this->assertStringContainsString(self::ARCHIVE, $seen[0]['multipart']);
    }

    /** HTTP failures retain a manual recovery artifact and do not follow redirects. */
    public function testPushHttpFailureKeepsRecoveryArtifact(): void
    {
        $seen = [];
        $pipeline = $this->makePush($seen, new Response(302, ['Location' => 'http://host.example/upload'], 'Moved'));
        $this->setConnection($pipeline, 'https://host.example/api/updater/upload-file', $this->archive);
        $run = $pipeline->run($this->release('push-failure'));
        $log = implode('', iterator_to_array($run));
        $this->assertStringContainsString('Moved', $log);
        $this->assertStringContainsString('HTTP 302', $log);
        $this->assertStringContainsString('Download the prepared package', $log);
        $this->assertSame(90, $run->getReturn()->getStatus());
        $this->assertFileExists($run->getReturn()->getArtifact());
        $this->assertCount(1, $seen);
        $this->assertSame($this->archive, $seen[0]['options']['verify']);
    }

    /** Neither an insecure URL nor disabled verification can cause a request. */
    public function testPushRejectsInsecureTransportBeforeRequest(): void
    {
        $seen = [];
        $pipeline = $this->makePush($seen);
        foreach (['http' => true, 'https' => false] as $scheme => $verify) {
            $this->setConnection($pipeline, $scheme . '://host.example/upload', $verify);
            $run = $pipeline->run($this->release('unsafe-' . $scheme));
            iterator_to_array($run);
            $this->assertSame(90, $run->getReturn()->getStatus());
        }
        $this->assertSame([], $seen);
    }

    /** Set the runtime inputs through the same public methods as the action. */
    private function configure(
        AbstractSelfExtractingDeployment $pipeline,
        string $os = 'Linux'
    ): AbstractSelfExtractingDeployment {
        $pipeline->setHostOperatingSystem($os);
        $pipeline->setHostPathToInstallationRoot($os === 'Windows' ? 'C:\\Apps\\Workbench' : '/srv/workbench');
        $pipeline->setHostPhpExecutable($os === 'Windows' ? 'C:\\Tools\\php.exe' : '/usr/bin/php');
        return $pipeline;
    }

    /** Use one binary fixture for all release attempts. */
    private function release(string $identity): ReleaseDeploymentTask
    {
        return new ReleaseDeploymentTask($identity, '1.0.0+test-build', $this->archive, $this->directory);
    }

    /** Supply connection configuration without a Workbench or live connection. */
    private function setConnection(LocalBldUpdaterPush $pipeline, string $url, bool|string $verify): void
    {
        $connection = $this->createStub(DataConnectionInterface::class);
        $connection->method('exportUxonObject')->willReturn(new UxonObject([
            'url' => $url,
            'verify' => $verify,
            'user' => 'updater',
            'password' => 'test-password',
        ]));
        $pipeline->setConnection($connection);
    }

    /** Capture the outgoing body before the pipeline closes the upload handle. */
    private function makePush(array &$seen, Response ...$responses): LocalBldUpdaterPush
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(static function ($handler) use (&$seen) {
            return static function ($request, $options) use ($handler, &$seen) {
                $multipart = (string) $request->getBody();
                $request->getBody()->rewind();
                $seen[] = ['request' => $request, 'options' => $options, 'multipart' => $multipart];
                return $handler($request, $options);
            };
        });
        $pipeline = new class (new Client(['handler' => $stack])) extends LocalBldUpdaterPush {
            /** Supply an HTTP client whose handler does not use the network. */
            public function __construct(private ClientInterface $client)
            {
            }

            /**
             * {@inheritDoc}
             * @see LocalBldUpdaterPush::createHttpClient()
             */
            protected function createHttpClient(): ClientInterface
            {
                return $this->client;
            }
        };
        return $this->configure($pipeline);
    }
}
