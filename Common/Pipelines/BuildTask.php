<?php
namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\BuildTaskInterface;

/** An action-owned build request. */
final class BuildTask implements BuildTaskInterface
{
    /** Capture the inputs independently of the action and its data sheets. */
    public function __construct(
        private string $identity,
        private string $version,
        private string $buildName,
        private string $artifactDirectory,
        private string $phpExecutable,
        private string $comment,
        private string $notes,
        private ?string $previousLock,
        private ?string $projectLicenses
    ) {
    }

    /** @see \axenox\Deployer\Interfaces\PipelineTaskInterface::getIdentity() */
    public function getIdentity(): string { return $this->identity; }

    /** @see BuildTaskInterface::getVersion() */
    public function getVersion(): string { return $this->version; }

    /** @see BuildTaskInterface::getBuildName() */
    public function getBuildName(): string { return $this->buildName; }

    /** @see BuildTaskInterface::getArtifactDirectory() */
    public function getArtifactDirectory(): string { return $this->artifactDirectory; }

    /** @see BuildTaskInterface::getPhpExecutable() */
    public function getPhpExecutable(): string { return $this->phpExecutable; }

    /** @see BuildTaskInterface::getComment() */
    public function getComment(): string { return $this->comment; }

    /** @see BuildTaskInterface::getNotes() */
    public function getNotes(): string { return $this->notes; }

    /** @see BuildTaskInterface::getPreviousLock() */
    public function getPreviousLock(): ?string { return $this->previousLock; }

    /** @see BuildTaskInterface::getProjectLicenses() */
    public function getProjectLicenses(): ?string { return $this->projectLicenses; }
}
