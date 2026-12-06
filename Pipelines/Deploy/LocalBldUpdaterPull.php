<?php

namespace axenox\Deployer\Pipelines\Deploy;

use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\DeploymentInstructions;
use axenox\Deployer\Common\Pipelines\DeploymentResult;
use axenox\Deployer\Interfaces\PublishesOtaInterface;
use exface\Core\Exceptions\InvalidArgumentException;

/**
 * Prepare a release for the existing authenticated SelfUpdate download flow.
 *
 * Example: `{"config":{},"local_vendors":["client"]}`
 */
class LocalBldUpdaterPull extends AbstractSelfExtractingDeployment implements PublishesOtaInterface
{
    private ?string $otaSourceUrl = null;

    /**
     * Supply the host-specific OTA endpoint for first-use instructions only.
     * Never include credentials, query parameters, or a fragment in the logged URL.
     */
    public function setOtaSourceUrl(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Expected an HTTP(S) OTA endpoint with no credentials, query, or fragment.');
        }
        $this->otaSourceUrl = $url;
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::deployPackage()
     */
    protected function deployPackage(string $artifact, string $root, string $php, string $os): \Generator
    {
        yield 'Package ready for authenticated download by PackageManager SelfUpdate.' . PHP_EOL;
        yield 'For first use, set PackageManager SELF_UPDATE.SOURCE.URL to '
            . ($this->otaSourceUrl ?? 'the host-specific OTA endpoint from your build-server administrator') . '. '
            . 'Configure the authorized username and password separately on the host.' . PHP_EOL;
        yield 'Run vendor/bin/action axenox.PackageManager:SelfUpdate on the host to request the published release.'
            . PHP_EOL;
        yield 'For polling, configure SelfUpdate on the host in Administration > BG Processing > Scheduler '
            . 'or schedule the CLI command with the OS scheduler. This pipeline does not configure a schedule.' . PHP_EOL;
        yield DeploymentInstructions::rollback($root, $os);
        return new DeploymentResult(self::AWAITING_HOST, $artifact);
    }
}
