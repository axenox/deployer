<?php
namespace axenox\Deployer\Factories;

use axenox\Deployer\Common\Selectors\PipelinePrototypeSelector;
use axenox\Deployer\Interfaces\PipelineInterface;
use axenox\Deployer\Interfaces\PipelinePrototypeSelectorInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\Exceptions\UxonMapError;
use exface\Core\Interfaces\WorkbenchInterface;

/** Resolves and configures pipeline prototypes from installed apps. */
final class PipelineFactory
{
    /** Decode stored settings without exposing invalid JSON or credentials in logs. */
    public static function decodeConfiguration(?string $json): UxonObject
    {
        if ($json === null || trim($json) === '') {
            return new UxonObject();
        }
        try {
            $config = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Pipeline configuration must be a valid JSON object.');
        }
        if (! $config instanceof \stdClass) {
            throw new \InvalidArgumentException('Pipeline configuration must be a JSON object.');
        }
        return UxonObject::fromJson($json);
    }

    /**
     * Resolve a vendor-relative prototype file or class and validate its family before importing settings.
     *
     * @template T of PipelineInterface
     * @param class-string<T> $family
     * @return T
     */
    public static function createPipelineFromUxon(
        WorkbenchInterface $workbench,
        PipelinePrototypeSelectorInterface|string $selectorOrString,
        UxonObject $uxon,
        string $family = PipelineInterface::class
    ): PipelineInterface {
        $selector = is_string($selectorOrString)
            ? new PipelinePrototypeSelector($workbench, $selectorOrString)
            : $selectorOrString;
        $name = $selector->toString();
        if ($selector->isFilepath()) {
            $path = str_replace('\\', '/', $name);
            if (! preg_match('~^[\w.-]+/[\w.-]+/Pipelines/(?:Build|Deploy)/(?:[\w-]+/)*[\w-]+\.php$~D', $path)
                || in_array('.', explode('/', $path), true) || in_array('..', explode('/', $path), true)) {
                throw new \InvalidArgumentException('Expected an app-relative pipeline prototype file.');
            }
            $class = PhpFilePathDataType::findClassInVendorFile($workbench, $path);
        } elseif ($selector->isClassname()) {
            $class = $name;
        } else {
            throw new \InvalidArgumentException('Select a pipeline prototype before running this action.');
        }
        if (! preg_match('~\\\\Pipelines\\\\(?:Build|Deploy)\\\\~', $class)
            || ! is_subclass_of($class, PipelineInterface::class)
            || ! is_a($class, $family, true)
            || ! (new \ReflectionClass($class))->isInstantiable()) {
            throw new \InvalidArgumentException('The selected pipeline prototype does not implement the required pipeline family.');
        }
        $pipeline = new $class();
        try {
            $pipeline->importUxonObject($uxon);
        } catch (UxonMapError | \TypeError) {
            throw new \InvalidArgumentException('Pipeline settings do not match the selected prototype. Check the configuration editor.');
        }
        return $pipeline;
    }
}
