<?php
namespace axenox\Deployer\Interfaces;

/** A pipeline that applies a change to a host. */
interface DeploymentPipelineInterface extends PipelineInterface
{
    /** Set the absolute installation root on the target. */
    public function setHostPathToInstallationRoot(string $path): void;

    /** Set the PHP executable on the target. */
    public function setHostPhpExecutable(string $executable): void;

    /** Set the target operating system. */
    public function setHostOperatingSystem(string $os): void;
}
