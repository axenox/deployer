<?php
namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\ReleaseDeploymentTaskInterface;

/** An action-owned request to deploy a particular build. */
final class ReleaseDeploymentTask implements ReleaseDeploymentTaskInterface
{
    /** Capture the attempt identity and artifact paths. */
    public function __construct(
        private string $identity,
        private string $buildName,
        private string $buildArchive,
        private string $artifactDirectory
    ) {
    }

    /** @see \axenox\Deployer\Interfaces\PipelineTaskInterface::getIdentity() */
    public function getIdentity(): string { return $this->identity; }

    /** @see ReleaseDeploymentTaskInterface::getBuildName() */
    public function getBuildName(): string { return $this->buildName; }

    /** @see ReleaseDeploymentTaskInterface::getBuildArchive() */
    public function getBuildArchive(): string { return $this->buildArchive; }

    /** @see ReleaseDeploymentTaskInterface::getArtifactDirectory() */
    public function getArtifactDirectory(): string { return $this->artifactDirectory; }
}
