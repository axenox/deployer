<?php
namespace axenox\Deployer\Common\Selectors;

use axenox\Deployer\Interfaces\PipelinePrototypeSelectorInterface;
use exface\Core\CommonLogic\Selectors\AbstractSelector;
use exface\Core\CommonLogic\Selectors\Traits\PrototypeSelectorTrait;

/** Selects pipeline prototypes supplied by installed apps. */
class PipelinePrototypeSelector extends AbstractSelector implements PipelinePrototypeSelectorInterface
{
    use PrototypeSelectorTrait;

    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Selectors\SelectorInterface::getComponentType()
     */
    public function getComponentType(): string
    {
        return 'pipeline prototype';
    }
}
