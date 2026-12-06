<?php
namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\PipelineResultInterface;

/** A deployment outcome; not every deployment produces an artifact. */
final class DeploymentResult implements PipelineResultInterface
{
    /** Capture the reached state and any generated artifact. */
    public function __construct(private int $status, private ?string $artifact = null)
    {
    }

    /** @see PipelineResultInterface::getStatus() */
    public function getStatus(): int { return $this->status; }

    /** Return the generated artifact path, when applicable. */
    public function getArtifact(): ?string { return $this->artifact; }
}
