<?php
namespace axenox\Deployer\Actions;

use axenox\Deployer\DataTypes\BuildablePhpVersionDataType;
use exface\Core\CommonLogic\AbstractActionDeferred;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\HexadecimalNumberDataType;
use exface\Core\DataTypes\SortingDirectionsDataType;
use axenox\Deployer\Common\Pipelines\BuildResult;
use axenox\Deployer\Common\Pipelines\BuildTask;
use axenox\Deployer\Common\Pipelines\Build\BuildPackageBom;
use axenox\Deployer\Factories\PipelineFactory;
use axenox\Deployer\Interfaces\BuildPipelineInterface;
use axenox\Deployer\Pipelines\Build\ComposerInstall;
use exface\Core\Exceptions\Actions\ActionRuntimeError;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\Actions\iCanBeCalledFromCLI;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use exface\Core\CommonLogic\Actions\ServiceParameter;
use exface\Core\Interfaces\Actions\iCreateData;
use exface\Core\Exceptions\Actions\ActionInputMissingError;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\DataTypes\ComparatorDataType;
use axenox\Deployer\Actions\Traits\BuildProjectTrait;
use exface\Core\Interfaces\Tasks\ResultMessageStreamInterface;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\Actions\ActionInputError;
use exface\Core\Factories\ActionFactory;
use exface\Core\Factories\TaskFactory;
use axenox\PackageManager\Common\LicenseBOM\Format\JsonBOM;
use axenox\PackageManager\Common\LicenseBOM\LicenseBOM;
use GuzzleHttp\ClientInterface;
use exface\Core\DataTypes\JsonDataType;

/**
 * Creates a new build for a project from one of the build variants configured for it.
 * 
 * Successful builds are automatically audited by `axenox.Deployer.AuditBuild` after
 * their Composer lock and minimal package BOM are saved. Audit errors are logged
 * without failing the build.
 * 
 * ## Parameters
 * 
 * This action takes the following parameters
 * 
 * - project alias
 * - build number for the new build (see below)
 * - name of the build variant to use
 * - build comment - optional - a short text describing the build
 * - notes - optional - a (longer) text for side-notes
 * 
 * The parameters can either be passed via command line or with input data (as values for the
 * respective meta attributes of the build object).
 * 
 * The action creates a build archive named after a comination of the verison number and current time seperated 
 * by a '+' character: `[version]+yyyymmddhhmmss`, e.g. `1.0-beta+20191108145134`. The achrive-file is saved 
 * within the deployers data folder in `[config:PROJECTS_FOLDER][hostname]/[buildfolder]/[buildname].tar.gz`. 
 * 
 * After completing the building process, you can deploy the build to a host of your choice, using the action 
 * `axenox.Deployer.Deploy` or the corresponding the CLI command `axenox.Deployer:Deploy`. 
 * 
 * ## Build numbers
 * 
 * The build number can be anything you like, but it is recommended to use [semantic versioning](https://semver.org/) 
 * to make build number well readable and ensure proper sorting by build number.
 * 
 * Examples:
 * 
 * - `1.0`
 * - `1.0.01`
 * - `1.1-beta01`
 * 
 * Remember, that a build name derived from the current time will be added automatically!
 * 
 * ## Commandline Usage:
 * 
 * ```
 * vendor\bin\action axenox.Deployer:Build [project alias] [version] [variant name] <--comment some text> <--notes some text>
 * 
 * ```
 * 
 * For example:
 * ```
 * action axenox.Deployer:Build testProject 1.0-beta "test build"
 * 
 * ```
 * 
 * @author Andrej Kabachnik
 *        
 */
class Build extends AbstractActionDeferred implements iCanBeCalledFromCLI, iCreateData
{
    use BuildProjectTrait;
    
    private $projectData = null;
    private $buildVariantData = null;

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
        $this->setInputObjectAlias('axenox.Deployer.build');
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\AbstractActionDeferred::performImmediately()
     */
    protected function performImmediately(TaskInterface $task, DataTransactionInterface $transaction, ResultMessageStreamInterface $result) : array
    {
        // $buildData based on object axenox.Deployer.build
        try {
            $buildData = $this->getInputDataSheet($task);
        } catch (ActionInputMissingError $e) {
            $buildData = DataSheetFactory::createFromObject($this->getInputObjectExpected());
            $buildData->addRow([
                'version' => $this->getVersion($task),
                'project' => $this->getProjectData($task, 'uid'),
                'comment' => $this->getComment($task),
                'notes' => $this->getNotes($task),
                'php_version' => $this->getBuildData($task, 'php_version', 'php', BuildablePhpVersionDataType::getRuntimeVersion()),
                'build_variant' => $this->getBuildVariantData($task, 'uid')
            ]);
        }
        
        return [$task, $buildData];
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\CommonLogic\AbstractActionDeferred::performDeferred()
     */
    protected function performDeferred(TaskInterface $task = null, DataSheetInterface $buildData = null) : \Generator
    {
        if ($task === null) {
            throw new InvalidArgumentException('Missing argument $task in deferred action call!');
        }
        
        if ($buildData === null) {
            throw new InvalidArgumentException('Missing argument $buildData in deferred action call!');
        }
        
        $buildName = $this->generateBuildName($task);
        
        $log = '';
        
        $msg = 'Building ' . $buildName . '...' . PHP_EOL;
        yield $msg;
        $log .= $msg;
        
        // Create build entry and mark it as "in progress"
        $buildData->setCellValue('status', 0, 50);
        $buildData->setCellValue('name', 0, $buildName);
        $buildData->setCellValue('comment', 0, $this->getComment($task));
        $buildData->setCellValue('notes', 0, $this->getNotes($task));
        // Do not use the transaction to force force creating a separate one for this operation.
        $buildData->dataCreate(false);
        
        try {
            $prototype = $this->getBuildVariantData($task, 'prototype_file');
            if (! $prototype) {
                throw new ActionInputError($this, 'This build variant must be migrated to a supported build pipeline.');
            }
            $config = $this->getBuildVariantData($task, 'config_uxon');
            $pipeline = PipelineFactory::createPipelineFromUxon(
                $this->getWorkbench(), $prototype, PipelineFactory::decodeConfiguration($config), BuildPipelineInterface::class
            );
            if ($pipeline instanceof ComposerInstall) {
                $auth = $this->getApp()->getConfig()->getOption('COMPOSER.AUTH');
                $pipeline->useDefaultComposerAuth($auth instanceof UxonObject ? $auth : new UxonObject((array) $auth));
            }
            $phpVersion = $this->getBuildData($task, 'php_version', 'php');
            $buildTask = new BuildTask(
                $buildData->getCellValue('uid', 0),
                $this->getVersion($task),
                $buildName,
                $this->getBasePath() . $this->getProjectFolderRelativePath($task)
                    . DIRECTORY_SEPARATOR . $this->getFolderNameForBuilds(),
                $phpVersion ? BuildablePhpVersionDataType::getExecutable($phpVersion, $this->getWorkbench()) : 'php',
                $this->getComment($task),
                $this->getNotes($task),
                $this->getPreviousSuccessfulLock($task),
                $this->getProjectData($task, 'licenses_config')
            );
            $execution = $pipeline->run($buildTask);
            foreach ($execution as $msg) {
                $log .= $msg;
                $buildData->setCellValue('log', 0, $log);
                $buildData->dataUpdate(false);
                yield $msg;
            }
            $outcome = $execution->getReturn();
            if (! $outcome instanceof BuildResult) {
                throw new ActionRuntimeError($this, 'Build pipeline returned an invalid result.');
            }
            if ($outcome->getComposerLock() !== null) {
                $buildData->setCellValue('composer_lock', 0, $outcome->getComposerLock());
            }
            if ($outcome->getPackages() !== []) {
                $buildData->setCellValue('package_bom', 0, $this->encodePackageBom($outcome->getPackages()));
            }
            $status = $outcome->getStatus();
            $msg = ($status === 99 ? '✔ SUCCEEDED' : '✘ FAILED') . ' building ' . $buildName . '.' . PHP_EOL;
            $buildData->setCellValue('status', 0, $status);
            $log .= $msg;
            $buildData->setCellValue('log', 0, $log);
            $buildData->dataUpdate(false);
            yield $msg;
        } catch (\Throwable $e) {
            $msg = PHP_EOL . '✘ ERROR: ' . $e->getMessage() . PHP_EOL;
            $log .= $msg;
            $buildData->setCellValue('log', 0, $log);
            $buildData->setCellValue('status', 0, 90); // failed
            $this->getWorkbench()->getLogger()->logException($e);
            $buildData->dataUpdate(false);
            yield $msg;
        }

        if ((int) $buildData->getCellValue('status', 0) === 99) {
            $msg = PHP_EOL . 'Auditing ' . $buildName . '...' . PHP_EOL;
            yield $msg;
            $log .= $msg;

            try {
                /** @var AuditBuild $auditAction */
                $auditAction = ActionFactory::createFromString($this->getWorkbench(), AuditBuild::class);
                $auditAction->setScanners($this->getApp()->getConfig()->getOption('BUILD.AUDIT.SCANNERS'));
                $auditTask = TaskFactory::createFromDataSheet($buildData->copy());
                $auditTask->setActionSelector($auditAction->getAliasWithNamespace());
                $auditResult = $auditAction->handle($auditTask);
                $msg = $auditResult->getMessage() . PHP_EOL;
            } catch (\Throwable $e) {
                $this->getWorkbench()->getLogger()->logException($e);
                $msg = 'ERROR auditing ' . $buildName . ': ' . $e->getMessage() . PHP_EOL;
            }

            yield $msg;
            $log .= $msg;
            $buildData->setCellValue('log', 0, $log);
            $buildData->dataUpdate(false);
        }

        return $buildName;
    }

    /**
     * Captures build dependencies before recipes remove the built vendor folder.
     *
     * Project configuration overrides inventory defaults before enrichment and compaction.
     * Existing inventories are reused without rebuilding the package list. LocalVendorBOM runs
     * the same enrichers as GenerateLicenseBOM, only after all sources and overrides are merged.
     * No configured installation Workbench is required; remote download failures propagate.
     *
     * @param string $projectPath
     * @param string|null $projectLicensesJson Configuration captured when the build started.
     * @param ClientInterface|null $client HTTP transport for remote license sources.
     * @return LicenseBOM
     */
    public static function buildRecipeBom(string $projectPath, ?string $projectLicensesJson = null, ?ClientInterface $client = null) : LicenseBOM
    {
        return BuildPackageBom::capture($projectPath, $projectLicensesJson, $client);
    }

    /**
     * Reduces the staged license inventory to the build's database representation.
     * 
     * Recipes preserve the original JSON before cleaning up their vendor folder.
     * Invalid inventories fail rather than recording an apparently clean empty build.
     * JsonBOM owns the minimal format; the staged source is left unchanged.
     * 
     * @param string $filePath
     * @return string
     */
    protected function buildPackageBom(string $filePath) : string
    {
        $json = file_get_contents($filePath);
        if ($json === false) {
            throw new ActionRuntimeError($this, 'Cannot read the build package BOM: ' . $filePath);
        }
        return $this->encodePackageBom(JsonDataType::decodeJson($json));
    }

    /** Validate and compact the inventory reported by the build pipeline. */
    protected function encodePackageBom(array $data): string
    {
        if (! is_array($data['packages'] ?? null)) {
            throw new InvalidArgumentException('Build package BOM must contain a packages array.');
        }
        foreach ($data['packages'] as $package) {
            if (! is_array($package) || ! is_string($package['name'] ?? null) || $package['name'] === '') {
                throw new InvalidArgumentException('Build package BOM packages must have a nonempty name.');
            }
        }
        $bom = new LicenseBOM($data);
        return (new JsonBOM($bom))->setFormat('minimal')->buildJson();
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
    protected function getProjectData(TaskInterface $task, string $projectAttributeAlias): string
    {
        if ($this->projectData === null) {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.project');
            $ds->getColumns()->addMultiple([
                'alias',
                'licenses_config'
            ]);

            $projectUid = $projectAlias = null;
            if ($task->hasParameter('project')) {
                $projectAlias = $task->getParameter('project');
                $ds->getFilters()->addConditionFromString('alias', $projectAlias, ComparatorDataType::EQUALS);
            } else {
                $inputData = $this->getInputDataSheet($task);
                if ($col = $inputData->getColumns()->get('project')) {
                    $projectUid = $col->getValue(0);
                    $ds->getFilters()->addConditionFromString('uid', $projectUid, ComparatorDataType::EQUALS);
                }
            }
            
            if (! $projectUid && $projectAlias === null) {
                throw new ActionInputMissingError($this, 'Cannot create build: missing project reference!', '784EI40');
            }
            $ds->dataRead();
            if ($ds->isEmpty()) {
                throw new ActionInputError($this, "Project with alias/UID '" . ($projectAlias ?? $projectUid) . "' not found!", '784EI40');
            }
            $this->projectData = $ds;
        }
        return $this->projectData->getCellValue($projectAttributeAlias, 0) ?? '';
    }
    
    /**
     * This function takes an task, and an attribute as parameter, and returns the data of
     * the tasks build variant data, stored under the attribute passed as a parameter.
     * 
     * @param TaskInterface $task
     * @param string $buildVariantAttributeAlias
     * @throws ActionInputMissingError
     * @return mixed
     */
    protected function getBuildVariantData(TaskInterface $task, string $buildVariantAttributeAlias)
    {
        if ($this->buildVariantData === null) {
            if ($task->hasParameter('variant')) {
                $buildVariant = $task->getParameter('variant');
            } else {
                $inputData = $this->getInputDataSheet($task);
                if ($col = $inputData->getColumns()->get('build_variant')) {
                    $buildVariant = $col->getCellValue(0);
                }
            }
            
            if ($buildVariant === null) {
                throw new ActionInputMissingError($this, 'Cannot create build: No Build Variant provided!', '7FGBG9F');
            } elseif ($buildVariant === '') {
                throw new ActionInputMissingError($this, 'Cannot create build: Invalid/empty Build Variant provided!', '7FGBG9F');
            }
            
            $projectUid = $this->getProjectData($task, 'uid');
            $projectAlias = $this->getProjectData($task, 'alias');
            
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.build_variant');
            $ds->getColumns()->addMultiple([
                'uid',
                'project',
                'name',
                'prototype_file',
                'config_uxon'
            ]);
            $ds->getFilters()->addConditionFromString('project', $projectUid, ComparatorDataType::EQUALS);
            if (HexadecimalNumberDataType::isHexNumber($buildVariant)) {
                $ds->getFilters()->addConditionFromString('uid', $buildVariant, ComparatorDataType::EQUALS);
            } else {
                $ds->getFilters()->addConditionFromString('name', $buildVariant, ComparatorDataType::EQUALS);
            }
            $ds->dataRead();
            if ($ds->isEmpty()) {
                throw new ActionInputError($this, "There is no build variant with alias or UID '{$buildVariant}' associated with the project '{$projectAlias}'", '7FGBUMO');
            }
            $this->buildVariantData = $ds;
        }
        return $this->buildVariantData->getCellValue($buildVariantAttributeAlias, 0);
    }
    
    /** Read the most recent successful lock from this variant for the optional Composer workaround. */
    protected function getPreviousSuccessfulLock(TaskInterface $task): ?string
    {
        $data = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.build');
        $data->getFilters()->addConditionFromString('build_variant', $this->getBuildVariantData($task, 'uid'), ComparatorDataType::EQUALS);
        $data->getFilters()->addConditionFromString('status', 99, ComparatorDataType::EQUALS);
        $data->getSorters()->addFromString('created_on', SortingDirectionsDataType::DESC);
        $data->getColumns()->addFromExpression('composer_lock');
        $data->dataRead(1);
        return $data->isEmpty() ? null : $data->getCellValue('composer_lock', 0);
    }

    /**
     * Generates buildname from buildversion and current time. 
     * The returned buildname is the concatinaton of the versionnumber and a timestamp of the current time,
     * formatted as `YYYYMMDDhhmmss`, seperated by a `+` character. 
     * Example: `1.0-beta+201911210859`
     * 
     * @param TaskInterface $task
     * @return string
     */
    protected function generateBuildName(TaskInterface $task) : string
    {
        $timestamp = date('YmdHis');
        
        $version = $this->getVersion($task);
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._+-]{0,100}$/D', $version)) {
            throw new ActionInputError($this, 'Build version must be a filesystem-safe version label.');
        }
        return $version . '+' . $timestamp;

    } 
    
    /**
     * This function gets the version for the current build, passed as an parameter for this action.
     * Because of this Parameter being required for the build action, this function throws an `ActionInputMissingError` 
     * if the version is missing or invalid.
     * Any non-empty string is valid as parameter for the version.
     * The version number is returned as a string. 
     * 
     * @param TaskInterface $task
     * @throws ActionInputMissingError
     * @return string
     */
    protected function getVersion(TaskInterface $task) : string 
    {
        $version = $this->getBuildData($task, 'version', 'version');
        
        if ($version === null) {
            throw new ActionInputMissingError($this, 'Cannot create build: No version number provided!', '784EENG');
        } else if ($version === '') {
            throw new ActionInputMissingError($this, 'Cannot create build: Invalid/empty version number provided!', '784EENG');
        }
        
        return $version;        
    }
  
    /**
     * This function gets the comment, possibly passed as an argument to the build action, and returns them as a string.
     * 
     * @param TaskInterface $task
     * @return string
     */
    protected function getComment(TaskInterface $task) : string
    {
        return $this->getBuildData($task, 'comment', 'comment', '');
    }

    /**
     * @param TaskInterface $task
     * @param string $buildAttribute
     * @param $default
     * @return mixed|null
     */
    protected function getBuildData(TaskInterface $task, string $buildAttribute, string $taskParam, $default = null)
    {
        $val = null;
        if ($task->hasParameter($taskParam)) {
            $val = $task->getParameter($taskParam);
        } else {
            try {
                $inputData = $this->getInputDataSheet($task);
                if ($col = $inputData->getColumns()->get($buildAttribute)) {
                    $val = $col->getCellValue(0);
                }
            } catch (ActionInputMissingError $e) {
                $val = $default;
            }
        }
        return $val ?? $default;
    }
    
    /**
     * This function gets the notes, possibly passed as an argument to the build action, and returns them as a string.
     * 
     * @param TaskInterface $task
     * @return string
     */
    protected function getNotes(TaskInterface $task) : string
    {
        return $this->getBuildData($task, 'notes', 'notes', '');
    }
    
    /**
     *
     * {@inheritdoc}
     * @see iCanBeCalledFromCLI::getCliArguments()
     */
    public function getCliArguments(): array
    {
        return [
            (new ServiceParameter($this))
                ->setName('project')
                ->setDescription('Alias of the project to build')
                ->setRequired(true),
            (new ServiceParameter($this))
                ->setName('version')
                ->setDescription('Version number - e.g. 1.0.12 or 2.0-beta. Use sematic versioning!')
                ->setRequired(true),
            (new ServiceParameter($this))
                ->setName('variant')
                ->setDescription('Build variant name or UID')
                ->setRequired(true)
        ];
    }

    /**
     *
     * {@inheritdoc}
     * @see iCanBeCalledFromCLI::getCliOptions()
     */
    public function getCliOptions(): array
    {
        return [
            (new ServiceParameter($this))
                ->setName('comment')
                ->setDescription('Comment to give a short description about the build.'),
            (new ServiceParameter($this))
                ->setName('notes')
                ->setDescription('You can save a note to the build to give further information.'),
            (new ServiceParameter($this))
                ->setName('php')
                ->setDescription('Custom PHP version to be used (must be registered in axenox.Deployer.config.json!)')
        ];
    }
    
}
