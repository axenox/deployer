<?php

namespace axenox\Deployer\Pipelines\Build;

use axenox\Deployer\Common\Pipelines\Build\BuildPackageBom;
use axenox\Deployer\Common\Pipelines\Build\ComposerBuildConfig;
use axenox\Deployer\Common\Pipelines\Build\LocalBuildPlatform;
use axenox\Deployer\Common\Pipelines\BuildResult;
use axenox\Deployer\Interfaces\BuildPipelineInterface;
use axenox\Deployer\Interfaces\BuildTaskInterface;
use axenox\Deployer\Interfaces\PipelineInterface;
use axenox\Deployer\Interfaces\PipelineTaskInterface;
use Composer\Autoload\ClassLoader;
use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\CliRuntimeException;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;

/**
 * Build a deployable archive from a Composer manifest.
 * 
 * Set `composer_json` to declare the apps for this build variant. Keep private repository
 * credentials in `composer_auth` rather than in repository URLs or the manifest. The build
 * resolves dependencies in a clean workspace and saves the resulting lock and package inventory.
 * 
 * ```json
 * {
 *   "composer_json": {"require": {"exface/core": "^1.0", "axenox/packagemanager": "^1.0"}},
 *   "composer_timeout": 1200
 * }
 * 
 * ```
 */
class ComposerInstall implements BuildPipelineInterface
{
    use ICanBeConvertedToUxonTrait {
        exportUxonObject as private exportImportedUxonObject;
    }

    private ?UxonObject $composerJson = null;
    private ?UxonObject $composerAuth = null;
    private ?UxonObject $defaultComposerAuth = null;
    private int $composerTimeout = 1200;
    private array $sourceFiles = LocalBuildPlatform::REQUIRED_ENTRIES;
    private bool $assetPackagistCacheFix = false;

    /**
     * Use the installation's composer.phar unless an explicit local copy is supplied in code.
     */
    public function __construct(private ?string $composerPhar = null)
    {
    }

    /**
     * Set the Composer manifest to install for this build variant.
     * 
     * @uxon-property composer_json
     * @uxon-type object
     * @uxon-required true
     * @uxon-template {"require":{},"repositories":[]}
     */
    protected function setComposerJson(UxonObject $composerJson): void
    {
        $this->composerJson = $composerJson;
    }

    /**
     * Supply Composer authentication for private repositories without adding it to the archive.
     * 
     * @uxon-property composer_auth
     * @uxon-type object
     * @uxon-template {}
     */
    protected function setComposerAuth(UxonObject $composerAuth): void
    {
        $this->composerAuth = $composerAuth;
    }

    /**
     * Supply the build server's shared Composer authentication without storing it in variant UXON.
     * Variant-specific entries override these defaults.
     */
    public function useDefaultComposerAuth(UxonObject $auth): void
    {
        $this->defaultComposerAuth = $auth->copy();
    }

    /**
     * Limit the install and archive commands to this many seconds each.
     * 
     * @uxon-property composer_timeout
     * @uxon-type integer
     * @uxon-default 1200
     */
    protected function setComposerTimeout(int $seconds): void
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Composer timeout must be a positive number of seconds.');
        }
        $this->composerTimeout = $seconds;
    }

    /**
     * List the relative paths to archive, including the four entries required for deployment.
     * 
     * @uxon-property source_files
     * @uxon-type string[]
     * @uxon-default ["vendor","composer.json","composer.lock","composer.phar"]
     * @uxon-template ["vendor","composer.json","composer.lock","composer.phar"]
     */
    protected function setSourceFiles(UxonObject $files): void
    {
        $this->sourceFiles = LocalBuildPlatform::normalizeArchiveEntries($files->toArray());
    }

    /**
     * Prefer asset-packagist cache repositories for asset names found in the last successful lock.
     * When there is no previous lock, the first build uses the configured repositories unchanged.
     * 
     * @uxon-property asset_packagist_cache_fix
     * @uxon-type boolean
     * @uxon-default false
     */
    protected function setAssetPackagistCacheFix(bool $enabled): void
    {
        $this->assetPackagistCacheFix = $enabled;
    }

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject(): UxonObject
    {
        return $this->exportImportedUxonObject()?->copy() ?? new UxonObject();
    }

    /**
     * {@inheritDoc}
     * @see PipelineInterface::run()
     * @return \Generator<int, string, mixed, BuildResult>
     */
    public function run(PipelineTaskInterface $task): \Generator
    {
        if (! $task instanceof BuildTaskInterface) {
            throw new InvalidArgumentException('ComposerInstall requires a build task.');
        }
        if ($this->composerJson === null) {
            throw new InvalidArgumentException('Configure composer_json before starting a Composer build.');
        }

        $buildName = $task->getBuildName();
        LocalBuildPlatform::validateBuildName($buildName);
        $manifest = $this->composerJson->toArray();
        $previousLock = $task->getPreviousLock();
        if ($this->assetPackagistCacheFix) {
            if ($previousLock === null || trim($previousLock) === '') {
                yield "Asset cache workaround: no previous lock; using configured repositories." . PHP_EOL;
            } else {
                $manifest = ComposerBuildConfig::addAssetRepositories($manifest, $previousLock);
            }
        }

        $composerPhar = $this->findComposerPhar();
        $staging = LocalBuildPlatform::createWorkspace($task->getArtifactDirectory());
        $workspace = $staging . DIRECTORY_SEPARATOR . 'source';
        $artifact = dirname($staging) . DIRECTORY_SEPARATOR . $buildName . '.tar.gz';
        $published = false;
        $failure = null;
        try {
            if (! @mkdir($workspace, 0700) || ! @copy($composerPhar, $workspace . '/composer.phar')
                || ! @mkdir($workspace . '/.composer', 0700)
            ) {
                throw new RuntimeException('Cannot stage Composer in the build workspace.');
            }
            $this->writeManifest($workspace, ComposerBuildConfig::encodeObject($manifest));

            yield "Installing Composer dependencies." . PHP_EOL;
            yield from $this->installDependencies($task->getPhpExecutable(), $workspace);
            clearstatcache(true);
            LocalBuildPlatform::validateArchiveEntries($workspace, $this->sourceFiles);
            if (! is_dir($workspace . '/vendor') || ! is_file($workspace . '/vendor/autoload.php')
                || ! is_file($workspace . '/composer.lock')
            ) {
                throw new RuntimeException('Composer did not produce both vendor/autoload.php and composer.lock.');
            }
            $lock = @file_get_contents($workspace . '/composer.lock');
            if ($lock === false || $lock === '') {
                throw new RuntimeException('Cannot capture the installed Composer lock.');
            }
            $this->writeManifest($workspace, ComposerBuildConfig::prepareDeploymentManifest($workspace));

            yield "Capturing the installed package inventory." . PHP_EOL;
            $packages = BuildPackageBom::captureBuild($workspace, $task->getProjectLicenses());
            yield "Creating the build archive." . PHP_EOL;
            $stagedArchive = $staging . DIRECTORY_SEPARATOR . 'artifact.tar.gz';
            LocalBuildPlatform::createArchive($workspace, $this->sourceFiles, $stagedArchive, $this->composerTimeout);

            LocalBuildPlatform::publish($stagedArchive, $artifact);
            $published = true;
        } catch (\Throwable $error) {
            $failure = $error;
            throw $error;
        } finally {
            try {
                LocalBuildPlatform::removeWorkspace($staging);
            } catch (\Throwable $cleanupError) {
                $failure ??= $cleanupError;
                throw new RuntimeException('Unable to remove the isolated build workspace.', null, $failure);
            } finally {
                if ($failure !== null && $published) {
                    @unlink($artifact);
                }
            }
        }
        return new BuildResult(99, $artifact, $lock, $packages);
    }

    /**
     * Resolve composer.phar from the installation that contains this package, regardless of CWD.
     */
    private function findComposerPhar(): string
    {
        if ($this->composerPhar !== null) {
            if (is_file($this->composerPhar)) {
                return $this->composerPhar;
            }
            throw new RuntimeException('The supplied composer.phar does not exist.');
        }

        foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $vendorDirectory) {
            $candidate = dirname($vendorDirectory) . DIRECTORY_SEPARATOR . 'composer.phar';
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        throw new RuntimeException('composer.phar was not found in the build server installation.');
    }

    /**
     * Stage the root Composer manifest without altering the installation's own manifest.
     */
    private function writeManifest(string $workspace, string $json): void
    {
        if (@file_put_contents($workspace . '/composer.json', $json) !== strlen($json)) {
            throw new RuntimeException('Cannot write the build Composer manifest.');
        }
    }

    /**
     * Collect Composer progress from the workspace without passing credentials in command-line arguments.
     *
     * @return \Generator<int, string, mixed, void>
     */
    private function installDependencies(string $php, string $workspace): \Generator
    {
        $php = trim($php, '"');
        if ($php === '' || preg_match('/[[:cntrl:]]/', $php)) {
            throw new InvalidArgumentException('A valid CLI PHP executable is required.');
        }
        $arguments = ['composer.phar', 'install', '--prefer-dist', '--no-interaction', '--no-progress'];
        $auth = ($this->defaultComposerAuth ?? new UxonObject())
            ->extend($this->composerAuth ?? new UxonObject())
            ->toArray();
        $environment = [
            'COMPOSER' => false,
            'COMPOSER_VENDOR_DIR' => false,
            'COMPOSER_BIN_DIR' => false,
            'COMPOSER_NO_DEV' => false,
            'COMPOSER_HOME' => $workspace . '/.composer',
            'COMPOSER_CACHE_DIR' => $workspace . '/.composer/cache',
            'COMPOSER_AUTH' => $auth === [] ? false : ComposerBuildConfig::encodeObject($auth),
        ];
        try {
            // Handle authenticated output per stream; Core's streaming API combines both streams.
            // IIS also needs this path, since Core's IIS shell fallback ignores the workspace and timeout.
            $requiresArgumentVector = $auth !== [] || (DIRECTORY_SEPARATOR === '\\' && (
                stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'microsoft-iis') !== false
                || strpbrk($php, '%!"') !== false
            ));
            if ($requiresArgumentVector) {
                $result = CliCommandRunner::runCliCommandIntoArray(
                    $php,
                    $arguments,
                    $workspace,
                    range(0, 255),
                    $this->composerTimeout,
                    $environment
                );
                yield from ComposerBuildConfig::filterCommandOutput([$result['stdout']], $auth);
                yield from ComposerBuildConfig::filterCommandOutput([$result['stderr']], $auth);
                if ($result['exit_code'] !== 0) {
                    throw new RuntimeException("Composer install failed (exit code {$result['exit_code']}).");
                }
            } else {
                yield from ComposerBuildConfig::filterCommandOutput(CliCommandRunner::runCliCommand(
                    escapeshellarg($php) . ' ' . implode(' ', $arguments),
                    $environment,
                    $this->composerTimeout,
                    $workspace,
                    false
                ), []);
            }
        } catch (CliRuntimeException $error) {
            $exitCode = $error->getExitCode();
            // Core's exception includes raw process output. Do not retain it as a previous exception.
            throw new RuntimeException('Composer install failed' . ($exitCode === null ? '.' : " (exit code {$exitCode})."));
        } catch (ProcessExceptionInterface) {
            throw new RuntimeException('Composer could not start or did not finish within the configured timeout.');
        }
    }
}
