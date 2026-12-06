<?php
namespace axenox\Deployer\Interfaces;

/** Structured outcome returned after the output stream ends. */
interface PipelineResultInterface
{
    /** Return the reached status for the owning action to persist. */
    public function getStatus(): int;
}
