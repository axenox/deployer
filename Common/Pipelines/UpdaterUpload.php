<?php

namespace axenox\Deployer\Common\Pipelines;

use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Interfaces\DataSources\DataConnectionInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/** Transport for the PackageManager Updater's multipart upload endpoint. */
final class UpdaterUpload
{
    /**
     * Upload the package without following redirects or downgrading TLS.
     * The connection supplies URL, optional Basic auth, and an optional CA bundle.
     */
    public static function send(
        ClientInterface $client,
        DataConnectionInterface $connection,
        string $artifact
    ): ResponseInterface {
        $settings = $connection->exportUxonObject()->toArray();
        $url = $settings['url'] ?? '';
        $parts = is_string($url) ? parse_url($url) : false;
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            throw new InvalidArgumentException('Updater push requires an HTTPS URL without embedded credentials.');
        }

        $verify = $settings['ca_bundle'] ?? $settings['verify'] ?? true;
        if ($verify !== true && (! is_string($verify) || ! is_file($verify) || ! is_readable($verify))) {
            throw new InvalidArgumentException('Updater push requires certificate verification or a readable TLS CA bundle.');
        }

        $user = $settings['user'] ?? '';
        $password = $settings['password'] ?? '';
        if (! is_string($user) || ! is_string($password) || ($user === '' && $password !== '')) {
            throw new InvalidArgumentException('Updater push credentials must be a Basic auth username and password.');
        }

        $input = @fopen($artifact, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open the deployment package for upload.');
        }
        try {
            return $client->request('POST', $url, [
                'auth' => $user === '' ? null : [$user, $password, 'basic'],
                'verify' => $verify,
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 15,
                'timeout' => 900,
                'multipart' => [
                    ['name' => 'file1', 'filename' => basename($artifact), 'contents' => $input],
                ],
            ]);
        } catch (GuzzleException) {
            // HTTP client exceptions may contain credentials, URLs or response bodies.
            throw new RuntimeException('Could not complete the HTTPS upload. Check the endpoint, TLS trust and connectivity.');
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }
    }
}
