<?php
namespace axenox\Deployer\Facades;

use axenox\PackageManager\Common\Updater\SelfUpdateInstaller;
use exface\Core\DataTypes\BooleanDataType;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade;
use exface\Core\Facades\AbstractHttpFacade\Middleware\AuthenticationMiddleware;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Factories\ActionFactory;
use exface\Core\Factories\TaskFactory;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Psr7\Response;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\DataTypes\ComparatorDataType;
use axenox\Deployer\Actions\Deploy;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\Exceptions\FileNotFoundError;
use exface\Core\DataTypes\SortingDirectionsDataType;
use exface\Core\Exceptions\Facades\HttpBadRequestError;
use exface\Core\Exceptions\DataSheets\DataNotFoundError;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;

/**
 * Handles over-the-air (OTA) updates
 * 
 * Routes: 
 * 
 * - `GET api/deployer/ota/<project_alias>/<host_uid>` - download an update if there is one awaiting self-update
 * - `GET api/deployer/ota/<project_alias>/<host_uid>?redeploy=true` - download an update and redeploy if none awaiting
 * - `POST api/deployer/ota/<project_alias>/<host_uid>` - upload log lines (incremental)
 * - `POST api/deployer/ota/<project_alias>/<host_uid>?final=true` - mark the log line as final
 * - `POST api/deployer/ota/<project_alias>/<host_uid>?error=true` - mark the log line explicitly as error
 * 
 * @author Andrej Kabachnik
 *
 */
class DeployerFacade extends AbstractHttpFacade
{
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getUrlRouteDefault()
     */
    public function getUrlRouteDefault(): string
    {
        return 'api/deployer';
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::createResponse()
     */
    protected function createResponse(ServerRequestInterface $request) : ResponseInterface
    {
        $uri = $request->getUri();
        $path = ltrim(StringDataType::substringAfter($uri->getPath(), $this->getUrlRouteDefault()), "/");
        [$route, $innerPath] = array_pad(explode('/', $path, 2), 2, '');
        
        switch (mb_strtolower($route)) {
            case 'ota': 
                [$projectAlias, $hostName] = array_pad(explode('/', urldecode($innerPath), 2), 2, '');
                if ($projectAlias === '' || $hostName === '') {
                    break;
                }
                switch ($request->getMethod()) {
                    case 'GET': 
                        return $this->createResponseForOTA($projectAlias, $hostName, BooleanDataType::cast($request->getQueryParams()['redeploy'] ?? false));
                    case 'POST':
                        return $this->createResponseForLog($projectAlias, $hostName, $request);
                }
                break;
            case 'package':
                if ($request->getMethod() === 'GET' && preg_match('/^0x[0-9a-f]{32}$/iD', $innerPath)) {
                    return $this->createResponseForPackage($innerPath);
                }
                break;
        }
        
        $e = new HttpBadRequestError($request, 'Cannot match route ' . $route);
        $this->getWorkbench()->getLogger()->logException($e);
        return $this->createResponseFromError($e, $request);
    }
    
    /**
     * 
     * @param string $projectAlias
     * @param string $hostName
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    protected function createResponseForLog(string $projectAlias, string $hostName, ServerRequestInterface $request) : ResponseInterface
    {
        $deploySheet = $this->createDeploymentPublishedSheet($projectAlias, $hostName);
        $deploySheet->getFilters()->addConditionFromString('status', 62, ComparatorDataType::GREATER_THAN_OR_EQUALS);
        $deploySheet->getColumns()->addMultiple([
            'log',
            'status'
        ]);
        $deploySheet->dataRead();
                
        if ($deploySheet->isEmpty()) {
            throw new DataNotFoundError($deploySheet, 'Host "' . $hostName . '" not found in project "' . $projectAlias . '"');
        }

        
        $params = $request->getQueryParams();
        $log = $deploySheet->getCellValue('log', 0);
        $logReceived = $request->getBody()->__toString() ?? '';

        $logSheet = $deploySheet->extractSystemColumns();
        $log .= $logReceived === '.' ? $logReceived : PHP_EOL . $logReceived;
        $logSheet->setCellValue('log', 0, $log);

        $status = $params['status'] ?? null;
        if ($status !== null && (! is_scalar($status) || ! in_array(
            (string) $status, ['62', '65', '67', '70', '72', '73', '75', '76', '78', '80', '90', '98', '99'], true
        ))) {
            throw new HttpBadRequestError($request, 'Invalid deployment status.');
        }
        $isError = 
            array_key_exists('error', $params)  // Received data was explicitly marked as error by the remote
            || $this->isCliError($logReceived)
        ;
        // The log message is final if it is marked as such or there is no URL param at ALL (to be backwards compatible
        // with older installations, that will not use the URL parameter) 
        switch (true) {
            case array_key_exists('final', $params):
                $isFinal = BooleanDataType::cast($params['final']);
                break;
            case preg_match('/^Finished self-update successfully!/', $logReceived):
            case preg_match('/^FAILED self-update!/', $logReceived):
                $isFinal = true;
                break;
            default: 
                $isFinal = false;
                break;
        }
        
        if ($isFinal) {
            if ($status === null) {
                if ($isError) {
                    $status = 90;
                } else {
                    $status = 99;
                }
            }
            $logSheet->setCellValue('completed_on', 0, DateTimeDataType::now());
        }

        if ($status !== null) {
            $logSheet->setCellValue('status', 0, $status);
        }

        $logSheet->dataUpdate();
        
        return new Response(200, $this->buildHeadersCommon());
    }
    
    protected function isCliError(string $cliOutput): bool {
        return mb_strpos($cliOutput, 'ERROR') !== false
            || mb_strpos($cliOutput, 'FAILED') !== false
            || mb_stripos($cliOutput, SelfUpdateInstaller::MESSAGE_INSTALLATION_FAILED) !== false
            || mb_stripos($cliOutput, 'PHP Fatal error') !== false
        ;
    }
    
    /**
     * Returns the recorded OTA artifact, falling back to legacy filenames for existing runs.
     * 
     * @param string $projectAlias
     * @param string $hostName
     * @throws FileNotFoundError
     * @return ResponseInterface
     */
    protected function createResponseForOTA(string $projectAlias, string $hostName, bool $redeploy = false) : ResponseInterface
    {
        $ds = $this->createDeploymentPublishedSheet($projectAlias, $hostName);
        $ds->getColumns()->addMultiple([
            'build__name',
            'host__name',
            'artifact_file',
            'status'
        ]);
        $ds->dataRead();
        
        $headers = $this->buildHeadersCommon();
        
        if ($ds->isEmpty()) {
            if ($redeploy === true) {
                try {
                    $this->redeploy($projectAlias, $hostName);
                    $ds = $this->createDeploymentPublishedSheet($projectAlias, $hostName);
                    $ds->getColumns()->addMultiple([
                        'build__name',
                        'host__name',
                        'artifact_file',
                        'status'
                    ]);
                    $ds->dataRead();
                } catch (\Throwable $e) {
                    return new Response(500, $headers, 'OTA redeployment failed: ' . $e->getMessage());
                }
            } else {
                return new Response(304, $headers, 'No updates found for project "' . $projectAlias . '"');
            }
        }
        
        if ($ds->isEmpty()) {
            return new Response(304, $headers);
        }
        if ((int) $ds->getCellValue('status', 0) === 60
            && ! $this->isLatestOtaPublication($projectAlias, $hostName, $ds->getCellValue('uid', 0))) {
            return new Response(304, $headers);
        }
        $artifact = $ds->getCellValue('artifact_file', 0);
        $filename = $artifact ?: $ds->getCellValue('build__name', 0) . '_'
            . Deploy::getHostAlias($ds->getCellValue('host__name', 0)) . '.phx';
        $response = $this->streamPackage($projectAlias, $filename, ! $artifact);
        if ((int) $ds->getCellValue('status', 0) === 60) {
            $statusSheet = $ds->extractSystemColumns();
            $statusSheet->setCellValue('status', 0, 62);
            $statusSheet->dataUpdate();
        }
        return $response;
    }

    /** Download a specific package through the deployment data authorization boundary. */
    protected function createResponseForPackage(string $deploymentUid): ResponseInterface
    {
        $sheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.deployment');
        $sheet->getColumns()->addMultiple(['artifact_file', 'host__project__alias']);
        $sheet->getFilters()->addConditionFromString('uid', $deploymentUid, ComparatorDataType::EQUALS);
        $sheet->dataRead(1);
        if ($sheet->isEmpty() || ! $sheet->getCellValue('artifact_file', 0)) {
            return new Response(404, $this->buildHeadersCommon());
        }
        return $this->streamPackage($sheet->getCellValue('host__project__alias', 0), $sheet->getCellValue('artifact_file', 0));
    }

    /** Publish only an existing package within the project's configured artifact directory. */
    protected function streamPackage(string $projectAlias, string $filename, bool $legacy = false): ResponseInterface
    {
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $projectAlias) || str_ends_with($projectAlias, '.')) {
            throw new FileNotFoundError('Invalid project artifact directory.');
        }
        if ($filename !== basename($filename) || strpbrk($filename, "\\/\r\n\"") !== false || strtolower(substr($filename, -4)) !== '.phx') {
            throw new FileNotFoundError('Invalid deployment artifact filename.');
        }
        $path = $this->getWorkbench()->getInstallationPath() 
        . DIRECTORY_SEPARATOR . FilePathDataType::normalize($this->getApp()->getConfig()->getOption('PROJECTS_FOLDER_RELATIVE_TO_BASE'))
        . DIRECTORY_SEPARATOR . $projectAlias
        . DIRECTORY_SEPARATOR . ($legacy ? 'builds' : '.packages')
        . DIRECTORY_SEPARATOR;
        
        if (! is_file($path . $filename) || is_link($path . $filename)) {
            throw new FileNotFoundError('Deployment package not found.');
        }

        $downloadMaxExecutionTime = (int) $this->getApp()->getConfig()->getOption('OTA_DOWNLOAD_MAX_EXECUTION_TIME');
        $currentMaxExecutionTime = (int) ini_get('max_execution_time');
        if ($currentMaxExecutionTime > 0 && $currentMaxExecutionTime < $downloadMaxExecutionTime) {
            set_time_limit($downloadMaxExecutionTime);
        }
        
        $headers = array_merge($this->buildHeadersCommon(), [
            'Expires' => 0,
            'Cache-Control' => 'private, no-store',
            // Older PackageManager clients do not strip quotes from the filename.
            'Content-Disposition' => 'attachment; filename=' . $filename,
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff'
        ]);
        
        $resource = Utils::tryFopen($path . $filename, 'rb');
        $stream = Utils::streamFor($resource);
        
        return new Response(200, $headers, $stream);
    }

    /**
     * @param string $projectAlias
     * @param string $hostName
     * @return void
     */
    protected function redeploy(string $projectAlias, string $hostName)
    {
        $lastCompletedSheet = $this->createDeploymentCompletedSheet($projectAlias, $hostName);
        $lastCompletedSheet->dataRead();
        if ($lastCompletedSheet->isEmpty()) {
            throw new RuntimeException('Cannot redeploy to host "' . $hostName . '": no previous successfully deployments found');
        }
        $data = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.deployment');
        $data->addRow(['build' => $lastCompletedSheet->getCellValue('build', 0), 'host' => $hostName]);
        $task = TaskFactory::createFromDataSheet($data);
        $task->setParameter('ota_retry', true);
        $deployAction = ActionFactory::createFromString($this->getWorkbench(), Deploy::class);
        $result = $deployAction->handle($task);
        $output = $result->getMessage();
        if ($this->isCliError($output)) {
            throw new RuntimeException('Redeployment failed: ' . $output);
        }
    }
    
    /**
     * 
     * @param string $projectAlias
     * @param string $hostName
     * @return DataSheetInterface
     */
    protected function createDeploymentSheet(string $projectAlias, string $hostName, bool $preferActive = false) : DataSheetInterface
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'axenox.Deployer.deployment');
        $ds->getColumns()->addFromSystemAttributes();
        
        $ds->getFilters()->addConditionFromString('host__project__alias', $projectAlias, ComparatorDataType::EQUALS);
        $ds->getFilters()->addConditionFromString('host', $hostName, comparatorDataType::EQUALS);
        
        if ($preferActive) {
            $ds->getSorters()->addFromString('status', SortingDirectionsDataType::DESC);
        }
        $ds->getSorters()->addFromString('started_on', SortingDirectionsDataType::DESC);
        $ds->getSorters()->addFromString('uid', SortingDirectionsDataType::DESC);
        $ds->setRowsLimit(1);
        return $ds;
    }

    /**
     * @param string $projectAlias
     * @param string $hostName
     * @return DataSheetInterface
     */
    protected function createDeploymentPublishedSheet(string $projectAlias, string $hostName) : DataSheetInterface
    {
        $ds = $this->createDeploymentSheet($projectAlias, $hostName, true);
        $ds->getFilters()->addConditionFromString('status', 60, ComparatorDataType::GREATER_THAN_OR_EQUALS);
        $ds->getFilters()->addConditionFromString('status', 90, ComparatorDataType::LESS_THAN);
        $this->filterOtaRuns($ds);
        return $ds;
    }

    /**
     * @param string $projectAlias
     * @param string $hostName
     * @return DataSheetInterface
     */
    protected function createDeploymentCompletedSheet(string $projectAlias, string $hostName) : DataSheetInterface
    {
        $ds = $this->createDeploymentSheet($projectAlias, $hostName);
        $ds->getFilters()->addConditionFromString('status', 99, ComparatorDataType::EQUALS);
        $ds->getColumns()->addFromExpression('build');
        $this->filterOtaRuns($ds);
        return $ds;
    }

    /** Exclude push and manual runs while allowing previously published legacy runs. */
    private function filterOtaRuns(DataSheetInterface $sheet): void
    {
        $filter = $sheet->getFilters()->addNestedOr();
        $filter->addConditionFromString('ota_available', 1, ComparatorDataType::EQUALS);
        $legacy = $filter->addNestedAND();
        $legacy->addConditionFromString('ota_available', EXF_LOGICAL_NULL, ComparatorDataType::EQUALS);
        $recipes = $legacy->addNestedOR();
        foreach (['LocalBldUpdaterPull.php', 'LocalBldUpdaterCron.php'] as $recipe) {
            $recipes->addConditionFromString('deploy_recipe_file', $recipe, ComparatorDataType::IS);
        }
    }

    /** A terminal replacement must not make an older queued package eligible again. */
    private function isLatestOtaPublication(string $projectAlias, string $hostName, string $uid): bool
    {
        $sheet = $this->createDeploymentSheet($projectAlias, $hostName);
        $this->filterOtaRuns($sheet);
        $sheet->getFilters()->addConditionFromString('status', 60, ComparatorDataType::GREATER_THAN_OR_EQUALS);
        $sheet->dataRead();
        return ! $sheet->isEmpty() && $sheet->getCellValue('uid', 0) === $uid;
    }
    
    /**
     *
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::getMiddleware()
     */
    protected function getMiddleware() : array
    {
        $middleware = parent::getMiddleware();
        $middleware[] = new AuthenticationMiddleware(
            $this,
            [
                [AuthenticationMiddleware::class, 'extractBasicHttpAuthToken']
            ],
            true
        );
        
        return $middleware;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Facades\AbstractHttpFacade\AbstractHttpFacade::buildHeadersCommon()
     */
    protected function buildHeadersCommon() : array
    {
        // TODO add more headers
        return parent::buildHeadersCommon();
    }
}