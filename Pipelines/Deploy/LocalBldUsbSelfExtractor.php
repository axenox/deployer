<?php

namespace axenox\Deployer\Pipelines\Deploy;

use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\DeploymentInstructions;
use axenox\Deployer\Common\Pipelines\DeploymentResult;

/**
 * Package a release for an operator to transfer and install manually.
 *
 * Example: `{"config":{},"keep_releases":4}`
 */
class LocalBldUsbSelfExtractor extends AbstractSelfExtractingDeployment
{
    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::deployPackage()
     */
    protected function deployPackage(string $artifact, string $root, string $php, string $os): \Generator
    {
        yield DeploymentInstructions::transfer($artifact, $root, $php, $os);
        yield DeploymentInstructions::rollback($root, $os);
        return new DeploymentResult(self::AWAITING_MANUAL_INSTALL, $artifact);
    }
}
