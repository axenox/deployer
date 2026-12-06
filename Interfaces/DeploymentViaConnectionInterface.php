<?php
namespace axenox\Deployer\Interfaces;

use exface\Core\Interfaces\DataSources\DataConnectionInterface;

/** Optional capability for pipelines that contact the host. */
interface DeploymentViaConnectionInterface
{
    /** Supply the host connection resolved by the action. */
    public function setConnection(DataConnectionInterface $connection): void;
}
