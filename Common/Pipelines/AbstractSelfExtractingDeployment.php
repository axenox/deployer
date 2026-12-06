<?php

namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\DeploymentPipelineInterface;
use axenox\Deployer\Interfaces\PipelineTaskInterface;
use axenox\Deployer\Interfaces\ReleaseDeploymentTaskInterface;
use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\UxonMapError;

/**
 * Prepare a host-specific release package before handing it to a transport.
 *
 * Example: `{"config":{"System.config.json":{"SERVER.INSTALLATION_NAME":"Test"}},"keep_releases":4}`
 */
abstract class AbstractSelfExtractingDeployment implements DeploymentPipelineInterface
{
    use ICanBeConvertedToUxonTrait {
        importUxonObject as private importSettings;
    }

    protected const AWAITING_HOST = 60;
    protected const AWAITING_MANUAL_INSTALL = 67;
    protected const FAILED = 90;

    private string $root = '';
    private string $php = 'php';
    private string $os = '';
    private int $keepReleases = 4;
    private array $sharedDirs = ['backup', 'data', 'logs', 'translations'];
    private array $copyDirs = ['config'];
    private array $config = [];
    private array $localVendors = [];
    private array $localPackages = [];

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::importUxonObject()
     */
    public function importUxonObject(UxonObject $uxon): void
    {
        foreach (array_keys($uxon->getPropertiesAll()) as $property) {
            if (! in_array($property, $this->getSettingsProperties(), true)) {
                throw new UxonMapError($uxon, 'Unsupported deployment pipeline setting.', null, null, $property);
            }
        }
        $this->importSettings($uxon);
    }

    /** @return string[] The UXON properties; host and run inputs are supplied separately. */
    protected function getSettingsProperties(): array
    {
        return [
            'config', 'keep_releases', 'shared_dirs', 'copy_dirs', 'local_vendors', 'local_packages', 'php_memory_limit',
        ];
    }

    /**
     * {@inheritDoc}
     * @see DeploymentPipelineInterface::setHostPathToInstallationRoot()
     */
    public function setHostPathToInstallationRoot(string $path): void
    {
        $this->root = $path;
    }

    /**
     * {@inheritDoc}
     * @see DeploymentPipelineInterface::setHostPhpExecutable()
     */
    public function setHostPhpExecutable(string $executable): void
    {
        $this->php = $executable;
    }

    /**
     * {@inheritDoc}
     * @see DeploymentPipelineInterface::setHostOperatingSystem()
     */
    public function setHostOperatingSystem(string $os): void
    {
        $this->os = DeploymentSettings::normalizeOperatingSystem($os);
    }

    /**
     * Application settings to merge into the host's config files.
     *
     * @uxon-property config
     * @uxon-type object
     * @uxon-template {"System.config.json":{"SERVER.INSTALLATION_NAME":""}}
     */
    protected function setConfig(UxonObject $config): void
    {
        $this->config = DeploymentSettings::validateConfig($config->toArray());
    }

    /**
     * Number of releases to retain; -1 disables release cleanup.
     *
     * @uxon-property keep_releases
     * @uxon-type integer
     * @uxon-default 4
     */
    protected function setKeepReleases(int $keepReleases): void
    {
        if ($keepReleases !== -1 && $keepReleases < 1) {
            throw new InvalidArgumentException('Keep releases must be -1 or a positive integer.');
        }
        $this->keepReleases = $keepReleases;
    }

    /**
     * Top-level directories shared across releases.
     *
     * @uxon-property shared_dirs
     * @uxon-type string[]
     * @uxon-default ["backup","data","logs","translations"]
     * @uxon-template ["data"]
     */
    protected function setSharedDirs(UxonObject $directories): void
    {
        $this->sharedDirs = DeploymentSettings::validateDirectories(
            $directories->toArray(),
            ['config', ...self::reservedDirectories()]
        );
    }

    /**
     * Top-level directories copied from the preceding release.
     *
     * @uxon-property copy_dirs
     * @uxon-type string[]
     * @uxon-default ["config"]
     * @uxon-template ["config"]
     */
    protected function setCopyDirs(UxonObject $directories): void
    {
        $this->copyDirs = DeploymentSettings::validateDirectories($directories->toArray(), self::reservedDirectories());
    }

    /**
     * Keep locally installed apps for these vendor namespaces.
     *
     * @uxon-property local_vendors
     * @uxon-type string[]
     * @uxon-default []
     * @uxon-template ["client"]
     */
    protected function setLocalVendors(UxonObject $vendors): void
    {
        $this->localVendors = DeploymentSettings::validateLocalNames($vendors->toArray(), false);
    }

    /**
     * Keep the existing copies of these Composer packages.
     *
     * @uxon-property local_packages
     * @uxon-type string[]
     * @uxon-default []
     * @uxon-template ["client/my-package"]
     */
    protected function setLocalPackages(UxonObject $packages): void
    {
        $this->localPackages = DeploymentSettings::validateLocalNames($packages->toArray(), true);
    }

    /**
     * Memory limit supported by the unchanged legacy installer.
     *
     * @uxon-property php_memory_limit
     * @uxon-type [2G]
     * @uxon-default 2G
     */
    protected function setPhpMemoryLimit(string $limit): void
    {
        if ($limit !== '2G') {
            throw new InvalidArgumentException('The standalone installer currently supports only a 2G memory limit.');
        }
    }

    /**
     * {@inheritDoc}
     * @see \axenox\Deployer\Interfaces\PipelineInterface::run()
     */
    final public function run(PipelineTaskInterface $task): \Generator
    {
        if (! $task instanceof ReleaseDeploymentTaskInterface) {
            throw new InvalidArgumentException('This pipeline requires a release deployment task.');
        }
        if ($this->os === '') {
            throw new InvalidArgumentException('The host operating system is required.');
        }
        $root = DeploymentSettings::normalizeRoot($this->root, $this->os);
        $php = DeploymentSettings::normalizePhpExecutable($this->php, $this->os);
        if (array_intersect(array_map('strtolower', $this->sharedDirs), array_map('strtolower', $this->copyDirs))) {
            throw new InvalidArgumentException('A deployment directory cannot be both shared and copied.');
        }
        if ($this->config !== [] && ! in_array('config', $this->copyDirs, true)) {
            throw new InvalidArgumentException('Application config overrides require the config directory in copy_dirs.');
        }

        $this->validateTransport();
        $artifact = SelfExtractingDeploymentPackage::create(
            $task,
            $root,
            $php,
            $this->sharedDirs,
            $this->copyDirs,
            $this->keepReleases,
            [
                'default_app_config' => $this->config,
                'local_vendors' => $this->localVendors,
                'local_packages' => $this->localPackages,
            ]
        );
        yield 'Prepared deployment package ' . basename($artifact) . '.' . PHP_EOL;
        return yield from $this->deployPackage($artifact, $root, $php, $this->os);
    }

    /** Validate transport-specific prerequisites before creating an artifact. */
    protected function validateTransport(): void
    {
    }

    /** Yield text and return the reached state and artifact, never a claimed host success. */
    abstract protected function deployPackage(string $artifact, string $root, string $php, string $os): \Generator;

    /** @return string[] Paths used by the installer or supplied by the release archive. */
    private static function reservedDirectories(): array
    {
        return ['current', 'shared', 'releases', 'exface', 'vendor', 'composer.json', 'composer.lock', 'composer.phar'];
    }
}
