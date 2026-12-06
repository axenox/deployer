<?php

namespace axenox\Deployer\Pipelines\Deploy;

use axenox\Deployer\Common\Pipelines\AbstractSelfExtractingDeployment;
use axenox\Deployer\Common\Pipelines\DeploymentInstructions;
use axenox\Deployer\Common\Pipelines\DeploymentResult;
use axenox\Deployer\Common\Pipelines\UpdaterUpload;
use axenox\Deployer\Interfaces\DeploymentViaConnectionInterface;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Send a release to the host's configured HTTPS PackageManager Updater.
 *
 * Example: `{"config":{},"keep_releases":4}`
 */
class LocalBldUpdaterPush extends AbstractSelfExtractingDeployment implements DeploymentViaConnectionInterface
{
    private ?DataConnectionInterface $connection = null;

    /**
     * {@inheritDoc}
     * @see DeploymentViaConnectionInterface::setConnection()
     */
    public function setConnection(DataConnectionInterface $connection): void
    {
        $this->connection = $connection;
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::validateTransport()
     */
    protected function validateTransport(): void
    {
        if ($this->connection === null) {
            throw new InvalidArgumentException('The host must have an Updater connection for push deployment.');
        }
    }

    /**
     * {@inheritDoc}
     * @see AbstractSelfExtractingDeployment::deployPackage()
     */
    protected function deployPackage(string $artifact, string $root, string $php, string $os): \Generator
    {
        yield 'Uploading the deployment package to the host Updater over HTTPS.' . PHP_EOL;
        try {
            $response = UpdaterUpload::send($this->createHttpClient(), $this->connection, $artifact);
            $body = $response->getBody();
            try {
                while (! $body->eof()) {
                    try {
                        $chunk = $body->read(8192);
                    } catch (\RuntimeException) {
                        throw new RuntimeException('Could not read the Updater response.');
                    }
                    if ($chunk === '') {
                        if (! $body->eof()) {
                            throw new RuntimeException('The Updater response ended before it could be read completely.');
                        }
                        break;
                    }
                    yield $chunk;
                }
            } finally {
                $body->close();
            }
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("Updater upload returned HTTP {$status}.");
            }
        } catch (InvalidArgumentException | RuntimeException $exception) {
            yield PHP_EOL . $exception->getMessage() . PHP_EOL;
            yield DeploymentInstructions::transfer($artifact, $root, $php, $os);
            yield DeploymentInstructions::rollback($root, $os);
            return new DeploymentResult(self::FAILED, $artifact);
        }
        yield PHP_EOL . 'Updater accepted the upload; awaiting authoritative host status.' . PHP_EOL;
        yield DeploymentInstructions::rollback($root, $os);
        return new DeploymentResult(self::AWAITING_HOST, $artifact);
    }

    /** Create the HTTP client used by this transport. */
    protected function createHttpClient(): ClientInterface
    {
        return new Client();
    }
}
