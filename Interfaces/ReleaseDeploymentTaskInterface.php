<?php
namespace axenox\Deployer\Interfaces;

/** A deployment of an explicitly selected release. */
interface ReleaseDeploymentTaskInterface extends DeploymentTaskInterface
{
    /** Return the existing build archive path. */
    public function getBuildArchive(): string;

    /** Return the selected build name. */
    public function getBuildName(): string;

    /** Return the deployment artifact directory. */
    public function getArtifactDirectory(): string;
}
