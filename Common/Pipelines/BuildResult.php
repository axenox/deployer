<?php
namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\PipelineResultInterface;

/** A build outcome and its dependency evidence, when available. */
final class BuildResult implements PipelineResultInterface
{
    /** Construct the outcome once all output has been produced. */
    public function __construct(
        private int $status,
        private ?string $artifact = null,
        private ?string $composerLock = null,
        private array $packages = []
    ) {
    }

    /** @see PipelineResultInterface::getStatus() */
    public function getStatus(): int { return $this->status; }

    /** Return the build artifact path, when produced. */
    public function getArtifact(): ?string { return $this->artifact; }

    /** Return the captured lock file contents, when produced. */
    public function getComposerLock(): ?string { return $this->composerLock; }

    /** Return the captured package inventory. */
    public function getPackages(): array { return $this->packages; }
}
