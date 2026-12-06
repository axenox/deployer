<?php

namespace axenox\Deployer\Common\Pipelines\Build;

use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use JsonException;
use stdClass;

/**
 * Prepares root Composer manifests for the build and for subsequent deployment.
 */
final class ComposerBuildConfig
{
    /**
     * Emit useful Composer messages, redacting configured auth strings even across process chunks.
     *
     * @param iterable<string> $chunks
     * @param array<string, mixed> $auth
     * @return \Generator<int, string, mixed, void>
     */
    public static function filterCommandOutput(iterable $chunks, array $auth): \Generator
    {
        $secrets = [];
        array_walk_recursive($auth, static function ($value) use (&$secrets): void {
            if (is_string($value) && $value !== '') {
                $secrets[$value] = $secrets[rawurlencode($value)] = '[redacted]';
            }
        });
        $buffer = '';
        foreach ($chunks as $chunk) {
            $lines = explode("\n", $buffer . $chunk);
            $buffer = array_pop($lines);
            foreach ($lines as $line) {
                if (! preg_match('/^\s*(?:-\s*)?(?:Locking|Downloading)\s/', $line)) {
                    yield self::redactCommandLine($line, $secrets) . "\n";
                }
            }
        }
        if ($buffer !== '') {
            yield self::redactCommandLine($buffer, $secrets) . "\n";
        }
    }

    /**
     * Redact HTTP userinfo even if a repository contains inline credentials.
     *
     * @param array<string, string> $secrets
     */
    private static function redactCommandLine(string $line, array $secrets): string
    {
        $line = preg_replace('~(https?://)[^\s/@]+@~i', '$1[redacted]@', $line);
        return strtr($line, $secrets);
    }

    /**
     * Prepend cache endpoints for previously locked asset packages, without pinning any versions.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public static function addAssetRepositories(array $manifest, ?string $previousLock): array
    {
        if ($previousLock === null || trim($previousLock) === '') {
            return $manifest;
        }
        try {
            $lock = json_decode($previousLock, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The previous successful build has an invalid Composer lock.');
        }
        if (! is_array($lock['packages'] ?? null)) {
            throw new InvalidArgumentException('The previous successful Composer lock has no package list.');
        }

        $assets = [];
        foreach ($lock['packages'] as $package) {
            $name = $package['name'] ?? null;
            if (is_string($name) && preg_match('~^(npm-asset|bower-asset)/[a-z0-9._-]+$~D', $name)) {
                $assets[$name] = [
                    'type' => 'composer',
                    'url' => "https://cdn.asset-packagist.org/p/{$name}/latest.json",
                    'only' => [$name],
                ];
            }
        }
        if ($assets !== []) {
            $repositories = $manifest['repositories'] ?? [];
            if (! is_array($repositories)) {
                throw new InvalidArgumentException('Composer repositories must be a list or a named map.');
            }
            $manifest['repositories'] = array_merge(array_values($assets), $repositories);
        }
        return $manifest;
    }

    /**
     * Encode Composer and auth as JSON objects, retaining numeric strings such as version constraints and tokens.
     * Restore empty map shapes which UXON's associative decoding cannot distinguish from empty lists.
     *
     * @param array<string, mixed> $data
     */
    public static function encodeObject(array $data): string
    {
        foreach ([
            'require', 'require-dev', 'config', 'autoload', 'autoload-dev', 'scripts', 'extra',
            'replace', 'provide', 'conflict', 'suggest',
        ] as $key) {
            if (($data[$key] ?? null) === []) {
                $data[$key] = new stdClass();
            }
        }
        try {
            return json_encode((object) $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Composer configuration cannot be encoded as JSON.');
        }
    }

    /**
     * Install the target-side PackageManager hooks after the build's Composer phase.
     * The retained recipe deliberately substitutes build scripts and autoload rules on the target.
     */
    public static function prepareDeploymentManifest(string $workspace): string
    {
        $json = @file_get_contents($workspace . '/composer.json');
        try {
            $manifest = $json === false ? null : json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $manifest = null;
        }
        if (! $manifest instanceof stdClass) {
            throw new RuntimeException('Cannot read the installed build Composer manifest.');
        }

        $manifest->autoload = ['psr-0' => ['axenox\\PackageManager' => 'vendor/']];
        $manifest->{'optimize-autoloader'} = true;
        $script = 'vendor/axenox/packagemanager/bin/composer-script.php';
        if (is_file($workspace . '/' . $script)) {
            $update = ['Composer\\Config::disableProcessTimeout', "@php {$script} composerFinishUpdate"];
            $install = ['Composer\\Config::disableProcessTimeout', "@php {$script} composerFinishInstall"];
        } else {
            // Older versions of PackageManager expose only its legacy static callbacks.
            $update = ['axenox\\PackageManager\\StaticInstaller::composerFinishUpdate'];
            $install = ['axenox\\PackageManager\\StaticInstaller::composerFinishInstall'];
        }
        $manifest->scripts = [
            'post-update-cmd' => $update,
            'post-install-cmd' => $install,
            'post-package-install' => ['axenox\\PackageManager\\StaticInstaller::composerFinishPackageInstall'],
            'post-package-update' => ['axenox\\PackageManager\\StaticInstaller::composerFinishPackageUpdate'],
        ];
        return self::encodeObject((array) $manifest);
    }
}
