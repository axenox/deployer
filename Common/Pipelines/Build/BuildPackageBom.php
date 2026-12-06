<?php

namespace axenox\Deployer\Common\Pipelines\Build;

use axenox\PackageManager\Common\LicenseBOM\BOMPackage;
use axenox\PackageManager\Common\LicenseBOM\ComposerBOM;
use axenox\PackageManager\Common\LicenseBOM\Format\JsonBOM;
use axenox\PackageManager\Common\LicenseBOM\IncludesBOM;
use axenox\PackageManager\Common\LicenseBOM\LicenseBOM;
use axenox\PackageManager\Common\LicenseBOM\LocalVendorBOM;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\JsonDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use Psr\Http\Client\ClientInterface;

/**
 * Captures a license and package inventory while the installed dependencies are still available.
 */
final class BuildPackageBom
{
    /**
     * Reuse a packaged inventory when available. Otherwise, assemble it from the lock file and bundled assets.
     * Apply project overrides before enrichment so the result reflects the project's license choices.
     */
    public static function capture(
        string $projectPath,
        ?string $projectLicensesJson = null,
        ?ClientInterface $client = null,
        bool $includeAllInstalled = false
    ): LicenseBOM {
        $vendorPath = $projectPath . '/vendor';
        $licensePath = $vendorPath . '/licenses.json';
        $bom = new LocalVendorBOM($vendorPath, $client);
        if (is_file($licensePath)) {
            $data = JsonDataType::decodeJson(file_get_contents($licensePath));
            if (! is_array($data['packages'] ?? null)) {
                throw new InvalidArgumentException('Build package BOM must contain a packages array.');
            }
            $bom->merge(new LicenseBOM($data));
            if ($includeAllInstalled) {
                self::addMissingLockedPackages($bom, $projectPath);
            }
        } else {
            $bom->merge(new ComposerBOM($projectPath . '/composer.lock'));
            if ($includeAllInstalled) {
                self::addMissingLockedPackages($bom, $projectPath);
            }
            $bundleUrns = [];
            foreach ($bom->getPackages() as $package) {
                $bundleUrns[$package->getName()] = $package->getUrn();
            }
            foreach (glob($vendorPath . '/*/*/includes.json') as $include) {
                $bundleName = basename(dirname($include, 2)) . '/' . basename(dirname($include));
                $bom->merge(new IncludesBOM($include, $vendorPath, $bundleUrns[$bundleName] ?? null));
            }
            $licensesPath = $projectPath . '/config/Licenses.config.json';
            if (is_file($licensesPath)) {
                $bom->merge(new IncludesBOM($licensesPath, $vendorPath));
            }
        }
        if ($projectLicensesJson !== null && trim($projectLicensesJson) !== '') {
            $configuration = UxonObject::fromJson($projectLicensesJson)->toArray();
            $projectBom = new LicenseBOM();
            $projectBom->setLicenses($configuration['licenses'] ?? []);
            foreach ($configuration['packages'] ?? (isset($configuration[0]) ? $configuration : []) as $package) {
                $configuredPackage = new BOMPackage();
                $configuredPackage->importUxonObject(new UxonObject(BOMPackage::normalizeArray($package)));
                $projectBom->addPackage($configuredPackage);
            }
            $bom->merge($projectBom);
        }
        $bom->enrich();
        return $bom;
    }

    /**
     * Return the full BOM for the action to validate and compact before persisting.
     *
     * @return array<string, mixed>
     */
    public static function captureBuild(string $workspace, ?string $projectLicensesJson): array
    {
        $bom = self::capture($workspace, $projectLicensesJson, includeAllInstalled: true);
        return JsonDataType::decodeJson((new JsonBOM($bom))->buildJson());
    }

    /**
     * Include production and development dependencies omitted by a pre-generated inventory.
     * Composer install uses dev mode, so both sets travel with the artifact.
     */
    private static function addMissingLockedPackages(LocalVendorBOM $bom, string $workspace): void
    {
        $lock = JsonDataType::decodeJson(file_get_contents($workspace . '/composer.lock'));
        if (! is_array($lock['packages'] ?? null) || ! is_array($lock['packages-dev'] ?? [])) {
            throw new InvalidArgumentException('The installed Composer lock has no valid package list.');
        }
        $inventoried = [];
        foreach ($bom->getPackages() as $package) {
            $inventoried[$package->getUrn()] = true;
        }
        foreach (array_merge($lock['packages'], $lock['packages-dev'] ?? []) as $data) {
            $package = new BOMPackage($data);
            if (! isset($inventoried[$package->getUrn()])) {
                $bom->addPackage($package);
            }
        }
    }
}
