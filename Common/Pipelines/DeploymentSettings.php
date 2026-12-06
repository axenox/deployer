<?php

namespace axenox\Deployer\Common\Pipelines;

use exface\Core\Exceptions\InvalidArgumentException;

/**
 * Validate values consumed by the unchanged standalone installer. Its paths are
 * also used in unquoted shell commands, so they must be shell-safe for the host.
 */
final class DeploymentSettings
{
    /** Normalize a supported target OS, not the build server's OS. */
    public static function normalizeOperatingSystem(string $os): string
    {
        return match (strtolower(trim($os))) {
            'windows', 'windowsssh' => 'Windows',
            'linux' => 'Linux',
            default => throw new InvalidArgumentException('Deployment requires Windows or Linux as the host OS.'),
        };
    }

    /** Validate and normalize a non-filesystem-root installation path. */
    public static function normalizeRoot(string $path, string $os): string
    {
        return self::normalizeAbsolutePath($path, $os, 'Installation root');
    }

    /** Accept an executable name on PATH or an absolute executable path, never a command. */
    public static function normalizePhpExecutable(string $executable, string $os): string
    {
        if (preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $executable) === 1) {
            self::validatePathSegment($executable, $os === 'Windows');
            return $executable;
        }
        return self::normalizeAbsolutePath($executable, $os, 'PHP executable');
    }

    /**
     * The installer only creates one level of directory and expects the rest of
     * the release tree to come from the build. Do not mask an archive entry.
     *
     * @return string[]
     */
    public static function validateDirectories(array $directories, array $reserved): array
    {
        $seen = [];
        if (! array_is_list($directories)) {
            throw new InvalidArgumentException('Deployment directories must be listed as an array.');
        }
        foreach ($directories as $directory) {
            self::validatePathSegment($directory);
            $key = strtolower($directory);
            if (isset($seen[$key]) || in_array($key, $reserved, true)) {
                throw new InvalidArgumentException('A deployment directory is duplicated or reserved.');
            }
            $seen[$key] = true;
        }
        return $directories;
    }

    /** Validate per-file application overrides without exposing their values. */
    public static function validateConfig(array $config): array
    {
        $seen = [];
        foreach ($config as $filename => $overrides) {
            self::validatePathSegment($filename);
            $key = strtolower($filename);
            if (! str_ends_with($key, '.config.json') || ! is_array($overrides) || isset($seen[$key])) {
                throw new InvalidArgumentException('Deployment config must map unique *.config.json files to settings.');
            }
            $seen[$key] = true;
        }
        return $config;
    }

    /** @return string[] Validated local vendor namespaces or Composer package names. */
    public static function validateLocalNames(array $names, bool $packages): array
    {
        if (! array_is_list($names)) {
            throw new InvalidArgumentException('Local vendors and packages must be lists.');
        }
        foreach ($names as $name) {
            $parts = is_string($name) ? explode('/', $name) : [];
            if (count($parts) !== ($packages ? 2 : 1)) {
                throw new InvalidArgumentException('Expected a local vendor or a vendor/package name.');
            }
            foreach ($parts as $part) {
                self::validatePathSegment($part);
            }
        }
        return $names;
    }

    /** Reject paths that the legacy bootstrap cannot safely use. */
    private static function normalizeAbsolutePath(string $path, string $os, string $label): string
    {
        $windows = $os === 'Windows';
        $path = $windows ? str_replace('\\', '/', $path) : $path;
        $prefixLength = $windows ? 3 : 1;
        if (($windows && preg_match('~\A[A-Za-z]:/~', $path) !== 1)
            || (! $windows && ! str_starts_with($path, '/'))
        ) {
            throw new InvalidArgumentException($label . ' must be absolute on the target OS.');
        }
        $path = rtrim($path, '/');
        foreach (explode('/', substr($path, $prefixLength)) as $segment) {
            self::validatePathSegment($segment, $windows);
        }
        return $windows ? str_replace('/', '\\', $path) : $path;
    }

    /** Require a portable, shell-safe segment with no traversal or device alias. */
    private static function validatePathSegment(mixed $segment, bool $windows = true): void
    {
        if (! is_string($segment)
            || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $segment) !== 1
            || str_ends_with($segment, '.')
            || ($windows && preg_match('/\A(?:CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|\z)/i', $segment) === 1)
        ) {
            throw new InvalidArgumentException(
                'Deployment paths must use simple names without spaces, traversal, or shell characters.'
            );
        }
    }
}
