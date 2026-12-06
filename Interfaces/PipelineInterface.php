<?php
namespace axenox\Deployer\Interfaces;

use exface\Core\Interfaces\iCanBeConvertedToUxon;

/** A configurable workflow with text output and a structured outcome. */
interface PipelineInterface extends iCanBeConvertedToUxon
{
    /**
     * Run a supported task; reject unsupported tasks before doing any work.
     *
     * @return \Generator<int, string, mixed, PipelineResultInterface>
     */
    public function run(PipelineTaskInterface $task): \Generator;
}
