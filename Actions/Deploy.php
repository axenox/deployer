<?php
namespace axenox\Deployer\Actions;

use exface\Core\CommonLogic\AbstractActionDeferred;
use exface\Core\Exceptions\Actions\ActionInputError;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\Actions\iCanBeCalledFromCLI;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use axenox\Deployer\Common\Pipelines\DeploymentResult;
use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\ReleaseDeploymentTask;
use axenox\Deployer\Factories\PipelineFactory;
use axenox\Deployer\Interfaces\DeploymentPipelineInterface;
use axenox\Deployer\Interfaces\DeploymentViaConnectionInterface;
use axenox\Deployer\Interfaces\PublishesOtaInterface;
use axenox\Deployer\Facades\DeployerFacade;
use axenox\Deployer\Pipelines\Deploy\LocalBldUpdaterPull;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\Interfaces\Actions\iCreateData;
use exface\Core\Exceptions\Actions\ActionInputMissingError;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\DataTypes\ComparatorDataType;
use exface\Core\Factories\DataConnectionFactory;
use axenox\Deployer\Actions\Traits\BuildProjectTrait;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\CommonLogic\Filemanager;
use exface\Core\Factories\FacadeFactory;
use exface\Core\Interfaces\Tasks\ResultMessageStreamInterface;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use axenox\PackageManager\Common\LicenseBOM\BOMPackage;
use axenox\PackageManager\Common\LicenseBOM\LicenseBOM;

/**
 * Deploys a build to a specific host.
 * 
 * This action requires an instance of a build and an instance of a host as parameters.
 * The action may either be called via the PowerUI frontend or via CLI-command.
 * The parameters for the CLI-call are the names of the host and build, which have to be existing instances of
 * `axenox.Deployer.host` and `axenox.Deployer.build` objects.
 * This action will then extract the data, required for the deployment, from the given objects, create a working directory
 * and call the actual command for the deployment process. 
 * Upon finishing the deployment process, the action will delete every temporary file / directories created.
 * 
 * ## Commandline Usage:
 * 
 * ```
 * action axenox.Deployer:Deploy [BuildName] [HostName]
 * ```
 * 
 * For example:
 * ```
 * action axenox.Deployer:Deploy 1.1.2+20191108145134 sdrexf2
 * ```
 * 
 * 
 * @author Andrej Kabachnik
 *
 */
class Deploy extends AbstractActionDeferred implements iCanBeCalledFromCLI, iCreateData
{
    use BuildProjectTrait;
    
    private $projectData = null;

    private $buildData = null;

    private $hostData = null;
    
    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\CommonLogic\AbstractAction::init()
     */
    protected function init()
    {
        parent::init();
        $this->setInputRowsMin(1);
        $this->setInputRowsMax(1);
        $this->setInputObjectAlias('axenox.Deployer.deployment');
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\AbstractActionDeferred::performImmediately()
     */
    protected function performImmediately(TaskInterface $task, DataTransactionInterface $transaction, ResultMessageStreamInterface $result) : array
    {
        $this->validateHostsBelongToBuildProject($task);
        // $buildData based on object axenox.Deployer.deployment
        try {
            $deployData = $this->getInputDataSheet($task);
        } catch (ActionInputMissingError $e) {
            $deployData = DataSheetFactory::createFromObject($this->getInputObjectExpected());
            $hostCount = $this->getHostCount($task);
            for ($hostIndex = 0; $hostIndex < $hostCount; $hostIndex++) {
                $deployData->addRow([
                    'build' => $this->getBuildData($task, 'name'),
                    'host' => $this->getHostData($task, 'name', $hostIndex)
                ]);
            }
        }
        return [$task, $deployData];
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\AbstractActionDeferred::performDeferred()
     */
    protected function performDeferred(TaskInterface $task = null, DataSheetInterface $deployData = null) : \Generator
    {
        if ($task === null) {
            throw new InvalidArgumentException('Missing argument $task in deferred action call!');
        }
        
        if ($deployData === null) {
            throw new InvalidArgumentException('Missing argument $deployData in deferred action call!');
        }
        
        $hostCount = $this->getHostCount($task);

        for($hostIndex = 0; $hostIndex < $hostCount; $hostIndex++) {
            $deployData->setCellValue('status', $hostIndex, 50);
            $deployData->setCellValue('host', $hostIndex, $this->getHostData($task, 'uid', $hostIndex));
            $deployData->setCellValue('build', $hostIndex, $this->getBuildData($task, 'uid'));
            $deployData->setCellValue('started_on', $hostIndex, date(DateTimeDataType::DATETIME_FORMAT_INTERNAL));
            $deployData->setCellValue('deploy_recipe_file', $hostIndex, $this->getHostData($task, 'prototype_file', $hostIndex));
            $deployData->setCellValue('ota_available', $hostIndex, 0);
        }
        
        // Do not use the transaction to force force creating a separate one for this operation.
        $deployData->dataCreate(false);
        
        for($hostIndex = 0; $hostIndex < $hostCount; $hostIndex++) {
            $log = '';
            try {
                $buildName = $this->getBuildData($task, 'name');
                $hostName = $this->getHostData($task, 'name', $hostIndex);
                $prototype = $this->getHostData($task, 'prototype_file', $hostIndex);
                if (! $prototype) {
                    throw new ActionInputError($this, 'This host must be migrated to a supported deployment pipeline.');
                }
                $json = $this->getHostData($task, 'deploy_config', $hostIndex);
                $uxon = PipelineFactory::decodeConfiguration($json);
                $pipeline = PipelineFactory::createPipelineFromUxon(
                    $this->getWorkbench(), $prototype, $uxon, DeploymentPipelineInterface::class
                );
                if ($task->hasParameter('ota_retry') && $task->getParameter('ota_retry')
                    && ! $pipeline instanceof PublishesOtaInterface) {
                    throw new ActionInputError($this, 'OTA retry is available only for pull pipelines.');
                }
                $root = $this->getHostData($task, 'path_abs_to_api', $hostIndex) ?? '';
                if ($pipeline instanceof AbstractSelfExtractingDeployment) {
                    $config = $uxon->toArray();
                    if (isset($config['config']['System.config.json'])
                        && is_array($config['config']['System.config.json'])) {
                        $config['config']['System.config.json']['SERVER.INSTALLATION_NAME']
                            ??= basename(rtrim(str_replace('\\', '/', $root), '/'));
                    }
                    $pipeline->importUxonObject(new UxonObject(
                        $this->mergeProjectLicensesConfig($config, $this->getProjectData($task, 'licenses_config'))
                    ));
                }
                $pipeline->setHostPathToInstallationRoot($root);
                $pipeline->setHostPhpExecutable($this->getHostData($task, 'php_cli', $hostIndex) ?: 'php');
                $pipeline->setHostOperatingSystem($this->getHostData($task, 'operating_system', $hostIndex) ?? '');
                if ($pipeline instanceof LocalBldUpdaterPull) {
                    $facade = FacadeFactory::createFromString(DeployerFacade::class, $this->getWorkbench());
                    $pipeline->setOtaSourceUrl(rtrim($this->getWorkbench()->getUrl(), '/') . '/'
                        . $facade->getUrlRouteDefault() . '/ota/'
                        . rawurlencode($this->getProjectData($task, 'alias')) . '/'
                        . rawurlencode($this->getHostData($task, 'uid', $hostIndex)));
                }
                if ($pipeline instanceof DeploymentViaConnectionInterface) {
                    $connectionUid = $this->getHostData($task, 'data_connection', $hostIndex);
                    if (! $connectionUid) {
                        throw new ActionInputError($this, 'This deployment pipeline requires a host connection.');
                    }
                    $pipeline->setConnection(DataConnectionFactory::createFromModel($this->getWorkbench(), $connectionUid));
                }
                $directory = $this->getBasePath() . $this->getProjectFolderRelativePath($task)
                    . DIRECTORY_SEPARATOR . $this->getFolderNameForBuilds();
                $packages = dirname($directory) . DIRECTORY_SEPARATOR . '.packages';
                Filemanager::pathConstruct($packages);
                if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._+-]*$/D', $buildName)) {
                    throw new ActionInputError($this, 'The selected build does not have a filesystem-safe name.');
                }
                $execution = $pipeline->run(new ReleaseDeploymentTask(
                    $deployData->getCellValue('uid', $hostIndex),
                    $buildName,
                    $directory . DIRECTORY_SEPARATOR . $buildName . '.tar.gz',
                    $packages
                ));
                yield PHP_EOL . 'Preparing deployment for ' . $hostName . '...' . PHP_EOL;
                foreach ($execution as $msg) {
                    $log .= $msg;
                    $deployData->setCellValue('log', $hostIndex, $log);
                    $deployData->dataUpdate(false);
                    yield $msg;
                }
                $outcome = $execution->getReturn();
                if (! $outcome instanceof DeploymentResult) {
                    throw new ActionRuntimeError($this, 'Deployment pipeline returned an invalid result.');
                }
                $status = $outcome->getStatus();
                $artifact = $outcome->getArtifact();
                $deployData->setCellValue('status', $hostIndex, $status);
                $deployData->setCellValue('ota_available', $hostIndex, $artifact !== null && $pipeline instanceof PublishesOtaInterface ? 1 : 0);
                if ($artifact !== null) {
                    $deployData->setCellValue('artifact_file', $hostIndex, basename($artifact));
                }
                if ($status >= 90) {
                    $deployData->setCellValue('completed_on', $hostIndex, DateTimeDataType::now());
                }
                $msg = match ($status) {
                    60 => 'Package ready; host installation is not confirmed.',
                    67 => 'Package ready for manual installation.',
                    90 => '✘ FAILED preparing or transferring the deployment.',
                    99 => 'Deployment completed.',
                    default => 'Deployment reached status ' . $status . '.'
                };
                $log .= PHP_EOL . $msg . PHP_EOL;
                $deployData->setCellValue('log', $hostIndex, $log);
                $deployData->dataUpdate(false);
                yield PHP_EOL . $msg . PHP_EOL;
                if ($artifact !== null) {
                    $facade = FacadeFactory::createFromString(DeployerFacade::class, $this->getWorkbench());
                    yield 'Download package: ' . rtrim($this->getWorkbench()->getUrl(), '/') . '/'
                        . $facade->getUrlRouteDefault() . '/package/' . $deployData->getCellValue('uid', $hostIndex) . PHP_EOL;
                }
            } catch (\Throwable $e) {
                $msg = PHP_EOL . '✘ ERROR: ' . $e->getMessage() . PHP_EOL;
                $log .= $msg;
                $deployData->setCellValue('log', $hostIndex, $log);
                $deployData->setCellValue('status', $hostIndex, 90); // failed
                $deployData->setCellValue('completed_on', $hostIndex, DateTimeDataType::now());
                $this->getWorkbench()->getLogger()->logException($e);
                $deployData->dataUpdate(false);
                yield $msg;
            }
        }
    }
    
    /**
     * This function takes an task, and an attribute as parameter, and returns the data of
     * the tasks project data, stored under the attribute passed as a parameter.
     *
     * @param TaskInterface $task
     * @param string $projectAttributeAlias
     * @throws ActionInputMissingError
     * @return string
     */
    protected function getProjectData(TaskInterface $task, string $projectAttributeAlias) : string
    {
        if ($this->projectData === null) {
            $projectUid = $this->getBuildData($task, 'project');
            
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.project');
            $ds->getColumns()->addMultiple([
                'alias',
                'name',
                'project_group',
                'licenses_config'
            ]);
            $ds->getFilters()->addConditionFromString('uid', $projectUid, ComparatorDataType::EQUALS);
            $ds->dataRead();
            $this->projectData = $ds;
        }
        return $this->projectData->getCellValue($projectAttributeAlias, 0) ?? '';
    }

    /**
     * This function takes an task, and an attribute as parameter, and returns the data of
     * the tasks host data, stored under the attribute passed as a parameter.
     *
     * @param TaskInterface $task
     * @param string $option
     * @param int $index
     * @return string|null
     */
    protected function getHostData(TaskInterface $task, string $option, int $index = 0) : ?string
    {
        if ($this->hostData === null) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.host');
            $ds->getColumns()->addMultiple([
                'data_connection',
                'last_build_deployed',
                'name',
                'operating_system',
                'path_abs_to_api',
                'prototype_file',
                'php_cli',
                'project',
                'stage',
                'deploy_config'
            ]);
            $hostName = null;
            $hostUid = null;
            
            if ($task->hasParameter('host')) {
                $hostName = $task->getParameter('host');
                $hostNameDelimiter = $this->getWorkbench()->model()->getObject('axenox.Deployer.host')->getAttribute('name')->getValueListDelimiter();
                $hostNames = array_filter(
                    array_unique(
                        explode($hostNameDelimiter, $hostName)
                    )
                );
                $ds->getFilters()->addConditionFromValueArray('name', $hostNames);
            } else {
                $inputData = $this->getInputDataSheet($task);
                if ($col = $inputData->getColumns()->get('host')) {
                    $hostUids = $col->getValues();
                    $ds->getFilters()->addConditionFromValueArray('uid', $hostUids);
                }
            }
            
            // Make sure, filters are set - otherwise we will deploy to ALL hosts
            if ($ds->getFilters()->isEmpty(true)) {
                throw new ActionInputMissingError($this, 'Cannot deploy build: missing host reference!', '78810KV');
            }
            
            $ds->dataRead();
            if ($ds->isEmpty()) {
                throw new ActionInputError($this, "Host with name/UID '" . ($hostName ?? $hostUid) . "' not found!", '78810KV');
            }
            $this->hostData = $ds;
        }
        return $this->hostData->getCellValue($option, $index);
    }

    /**
     * Shares project defaults while matching host overrides by package identity and license name.
     *
     * Numeric array merging could otherwise attach one license's terms to another license.
     *
     * @param array $deployConfig
     * @param string|null $projectLicensesJson
     * @return array
     */
    protected function mergeProjectLicensesConfig(array $deployConfig, ?string $projectLicensesJson) : array
    {
        if ($projectLicensesJson === null || trim($projectLicensesJson) === '') {
            return $deployConfig;
        }

        $projectConfig = UxonObject::fromJson($projectLicensesJson);
        $configKey = array_key_exists('default_app_config', $deployConfig) ? 'default_app_config' : 'config';
        $hostConfig = new UxonObject($deployConfig[$configKey]['Licenses.config.json'] ?? []);
        // Match packages and licenses by identity, not numeric UXON array positions; host values override project defaults.
        $merged = new LicenseBOM();
        foreach ([$projectConfig, $hostConfig] as $config) {
            $data = $config->toArray();
            $inventory = new LicenseBOM();
            $inventory->setLicenses($data['licenses'] ?? []);
            foreach ($data['packages'] ?? (isset($data[0]) ? $data : []) as $package) {
                $configuredPackage = new BOMPackage();
                $configuredPackage->importUxonObject(new UxonObject(BOMPackage::normalizeArray($package)));
                $inventory->addPackage($configuredPackage);
            }
            $merged->merge($inventory);
        }
        // Project merged runtime state back to configuration, excluding evidence fields and computed package URNs.
        $mergedConfig = $merged->toBOM();
        $licenseConfiguration = static function (array $license) : array {
            return array_intersect_key($license, ['name' => true, 'text' => true, 'link' => true, 'file' => true]);
        };
        if (isset($mergedConfig['licenses'])) {
            $mergedConfig['licenses'] = array_map($licenseConfiguration, $mergedConfig['licenses']);
        }
        foreach ($mergedConfig['packages'] as $index => $package) {
            unset($package['urn']);
            $package['licenses'] = array_map($licenseConfiguration, $package['licenses']);
            $mergedConfig['packages'][$index] = $package;
        }
        $deployConfig[$configKey]['Licenses.config.json'] = $mergedConfig;

        return $deployConfig;
    }

    /**
     * Gets the host count.
     * 
     * @param TaskInterface $task
     * @return int
     */
    protected function getHostCount(TaskInterface $task) : int
    {
        if ($this->hostData === null) {
            // Filling the hostData if its empty first:
            $this->getHostData($task, 'name');
        }

        return count($this->hostData->getColumnValues('name'));
    }
    
    /**
     * This function takes an task, and an attribute as parameter, and returns the data of
     * the tasks build data, stored under the attribute passed as a parameter.
     *
     * @param TaskInterface $task
     * @param string $projectAttributeAlias
     * @return string|null
     */
    protected function getBuildData(TaskInterface $task, string $projectAttributeAlias) : ?string
    {
        if ($this->buildData === null) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.build');
            $ds->getColumns()->addMultiple([
                'build_datatime',
                'comment',
                'log',
                'name',
                'notes',
                'project',
                'status',
                'version'
            ]);

            $buildUid = $buildName = null;
            if ($task->hasParameter('build')) {
                $buildName = $task->getParameter('build');
                $buildNameDelimiter = $this->getWorkbench()->model()->getObject('axenox.Deployer.build')->getAttribute('name')->getValueListDelimiter();
                $buildName = array_unique(explode($buildNameDelimiter, $buildName))[0];
                
                $ds->getFilters()->addConditionFromString('name', $buildName, ComparatorDataType::EQUALS);
            } else {
                $inputData = $this->getInputDataSheet($task);
                if ($col = $inputData->getColumns()->get('build')) {
                    $buildUid = $col->getValue(0);
                    $ds->getFilters()->addConditionFromString('uid', $buildUid, ComparatorDataType::EQUALS);
                }
            }
            
            if (! $buildUid && $buildName === null) {
                throw new ActionInputMissingError($this, 'Cannot deploy build: missing build reference!', '7880ZT2');
            }
            
            $ds->dataRead();
            if ($ds->isEmpty()) {
                throw new ActionInputError($this, "Build with name/UID '" . ($buildName ?? $buildUid) . "' not found!", '7880ZT2');
            }
            $this->buildData = $ds;
        }
        return $this->buildData->getCellValue($projectAttributeAlias, 0);
    }
 
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iCanBeCalledFromCLI::getCliArguments()
     */
    public function getCliArguments() : array
    {
        return [
            (new ServiceParameter($this))
            ->setName('build')
            ->setDescription('Name of the build to deploy')
            ->setRequired(true),
            (new ServiceParameter($this))
            ->setName('host')
            ->setDescription('Identifier of the host to deploy on')
            ->setRequired(true)
        ];
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Actions\iCanBeCalledFromCLI::getCliOptions()
     */
    public function getCliOptions() : array
    {
        return [];
    }

    /** Reproduce the historical package filename for pre-v3 OTA runs. */
    public static function getHostAlias(string $hostName) : string
    {
        $hostAlias = str_replace(' ', '_', $hostName);
        $hostAlias = preg_replace('/[^a-z0-9_]/i', '', $hostAlias);
        return $hostAlias;
    }
    
    /**
     * Validates that all selected deployment hosts belong to the same project as the selected build.
     * 
     * Note: In case of a faulty filtering of the hosts, the deployment will start for ALL hosts,
     * including the hosts from different projects. So this validation is crucial to prevent unwanted deployments to wrong hosts.
     * If the host skip logic is implemented, with faulty filtering,
     * the deployment can still happen to unwanted hosts that belongs to the same project, for example the "PROD" host.
     * So make sure that these cases are caught, bevor reworking this solution.
     *
     * @param TaskInterface $task
     * @throws ActionInputError If one of the selected hosts belongs to another project than the build.
     * @return void
     */
    protected function validateHostsBelongToBuildProject(TaskInterface $task) : void
    {
        if ((int) $this->getBuildData($task, 'status') !== 99) {
            throw new ActionInputError($this, 'Only successful builds can be deployed.');
        }
        $buildProject = $this->getBuildData($task, 'project');
        $hostCount = $this->getHostCount($task);

        for ($hostIndex = 0; $hostIndex < $hostCount; $hostIndex++) {
            $hostProject = $this->getHostData($task, 'project', $hostIndex);

            if ($buildProject !== $hostProject) {
                $hostName = $this->getHostData($task, 'name', $hostIndex);
                throw new ActionInputError(
                    $this,
                    'Cannot deploy build to host "' . $hostName . '": host belongs to a different project.'
                );
            }
        }
    }
}