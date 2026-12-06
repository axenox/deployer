<?php
namespace axenox\Deployer\Interfaces;

/** Run inputs for a build pipeline. */
interface BuildTaskInterface extends PipelineTaskInterface
{
    /** Return the operator's comment. */
    public function getComment(): string;

    /** Return the operator's notes. */
    public function getNotes(): string;

    /** Return the requested version. */
    public function getVersion(): string;

    /** Return the generated build name. */
    public function getBuildName(): string;

    /** Return the project build output directory. */
    public function getArtifactDirectory(): string;

    /** Return the build server PHP executable. */
    public function getPhpExecutable(): string;

    /** Return the previous successful lock contents, if available. */
    public function getPreviousLock(): ?string;

    /** Return the captured project license overrides. */
    public function getProjectLicenses(): ?string;
}
