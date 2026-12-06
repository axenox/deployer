<?php

namespace axenox\Deployer\Pipelines\Deploy;

use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\DeploymentInstructions;
use axenox\Deployer\Common\Pipelines\DeploymentResult;
use exface\Core\Exceptions\InvalidArgumentException;

/**
 * Package a release for manual upload to Azure App Service through Kudu.
 *
 * Example: `{"config":{},"app_service_name":"example-service"}`
 */
class LocalBldAzureAppServiceManualInstall extends AbstractSelfExtractingDeployment
{
    private string $appServiceName = '';

    /**
     * The public Azure App Service name (not a URL or publishing credential).
     *
     * @uxon-property app_service_name
     * @uxon-type string
     * @uxon-required true
     */
    protected function setAppServiceName(string $name): void
    {
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,58}[a-z0-9]\z/i', $name) !== 1) {
            throw new InvalidArgumentException('Expected an Azure App Service name, not a URL.');
        }
        $this->appServiceName = $name;
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::getSettingsProperties()
     */
    protected function getSettingsProperties(): array
    {
        return [...parent::getSettingsProperties(), 'app_service_name'];
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::validateTransport()
     */
    protected function validateTransport(): void
    {
        if ($this->appServiceName === '') {
            throw new InvalidArgumentException('Azure manual deployment requires app_service_name.');
        }
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::deployPackage()
     */
    protected function deployPackage(string $artifact, string $root, string $php, string $os): \Generator
    {
        yield 'Use Kudu ZIP deployment only if the destination is private and can safely be replaced. '
            . 'Otherwise use a private file transfer. Create a ZIP containing ' . basename($artifact) . ' at its top level. '
            . 'POST the ZIP to https://' . $this->appServiceName . '.scm.azurewebsites.net/api/zipdeploy '
            . 'using your Azure publishing credentials.' . PHP_EOL;
        yield 'After transfer, open the Azure Portal host console. '
            . 'Keep the unpacked package in a private directory outside the web root.' . PHP_EOL;
        yield DeploymentInstructions::install($artifact, $root, $php, $os);
        yield DeploymentInstructions::rollback($root, $os);
        return new DeploymentResult(self::AWAITING_MANUAL_INSTALL, $artifact);
    }
}
