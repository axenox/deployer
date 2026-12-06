<?php
namespace axenox\Deployer\Interfaces;

/** Run-specific input, supplied by the action rather than by UXON. */
interface PipelineTaskInterface
{
    /** Return the unique run identity. */
    public function getIdentity(): string;
}
