<?php

namespace axenox\Deployer\Common\Pipelines\Build;

use exface\Core\DataTypes\FilePathDataType;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Facades\ConsoleFacade\CliCommandRunner;
use FilesystemIterator;

/**
 * Handles local archive and filesystem operations for Windows and Unix build servers.
 */
final class LocalBuildPlatform
{
    public const REQUIRED_ENTRIES = ['vendor', 'composer.json', 'composer.lock', 'composer.phar'];

    /**
     * Normalize a list of workspace paths without allowing traversal, globs or credential files.
     *
     * @param array<mixed> $entries
     * @return string[]
     */
    public static function normalizeArchiveEntries(array $entries): array
    {
        if (! array_is_list($entries)) {
            throw new InvalidArgumentException('Build archive entries must be a list.');
        }
        foreach ($entries as &$entry) {
            if (! is_string($entry)) {
                throw new InvalidArgumentException('Every build archive entry must be a relative path.');
            }
            $entry = str_replace('\\', '/', $entry);
            foreach (explode('/', $entry) as $component) {
                if (! preg_match('~^[^[:cntrl:]<>:"|?*]+$~D', $component)
                    || rtrim($component, '. ') !== $component
                    || self::isCredentialsEntry($component)
                ) {
                    throw new InvalidArgumentException('Invalid or private path in the build archive entries.');
                }
            }
        }
        unset($entry);

        if (array_diff(self::REQUIRED_ENTRIES, $entries) !== []) {
            throw new InvalidArgumentException('A Composer archive must include vendor, composer.json, composer.lock and composer.phar.');
        }
        return array_values(array_unique($entries));
    }

    /**
     * Reject file names reserved for the Composer credential store, independent of host case rules.
     */
    private static function isCredentialsEntry(string $entry): bool
    {
        return in_array(strtolower($entry), ['auth.json', '.composer', '.git-credentials', '.netrc', '_netrc'], true);
    }

    /**
     * Validate the name used by the action for both output files.
     */
    public static function validateBuildName(string $name): void
    {
        if (! preg_match('~^[A-Za-z0-9][A-Za-z0-9_.+-]*$~D', $name)
            || preg_match('~^(con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)~i', $name)
        ) {
            throw new InvalidArgumentException('The build name is not a valid artifact filename.');
        }
    }

    /**
     * Reserve a private, unique child of the artifact directory for this attempt.
     */
    public static function createWorkspace(string $artifactDirectory): string
    {
        if (! is_dir($artifactDirectory) && ! @mkdir($artifactDirectory, 0775, true) && ! is_dir($artifactDirectory)) {
            throw new RuntimeException('Cannot create the build artifact directory.');
        }
        $directory = realpath($artifactDirectory);
        $workspace = $directory === false ? null : $directory . DIRECTORY_SEPARATOR . '.build-' . bin2hex(random_bytes(12));
        if ($workspace === null || ! @mkdir($workspace, 0700)) {
            throw new RuntimeException('Cannot create an isolated build workspace.');
        }
        return $workspace;
    }

    /**
     * Validate all selected paths and ensure symbolic links cannot expose external or private files.
     *
     * @param string[] $entries
     */
    public static function validateArchiveEntries(string $workspace, array $entries): void
    {
        foreach ($entries as $entry) {
            $parts = explode('/', $entry);
            $candidate = $workspace;
            foreach ($parts as $part) {
                $candidate .= DIRECTORY_SEPARATOR . $part;
                if (is_link($candidate) || ! self::hasExpectedRealPath($candidate)) {
                    throw new RuntimeException('Build archive entry is missing or redirected: ' . $entry);
                }
            }
            self::validateArchiveTree($candidate, $workspace, $entries);
        }
    }

    /**
     * Check selected directories without following links.
     *
     * @param string[] $entries
     */
    private static function validateArchiveTree(string $path, string $workspace, array $entries): void
    {
        if (is_link($path)) {
            $link = readlink($path);
            $target = realpath($path);
            $prefix = $workspace . DIRECTORY_SEPARATOR;
            if ($link === false || FilePathDataType::isAbsolute($link)
                || $target === false || ! str_starts_with($target, $prefix)
            ) {
                throw new RuntimeException('The build archive contains a link that cannot be relocated.');
            }
            self::validateLinkRoute($path, $link, $workspace, $entries);
            $relativeTarget = str_replace(DIRECTORY_SEPARATOR, '/', substr($target, strlen($prefix)));
            if (! self::willArchivePath($relativeTarget, $entries)) {
                throw new RuntimeException('The build archive contains a link to an entry that is not selected.');
            }
            return;
        }
        if (! self::hasExpectedRealPath($path)) {
            throw new RuntimeException('The build archive contains a redirected filesystem entry.');
        }
        if (is_dir($path)) {
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
                if (self::isCredentialsEntry($entry->getFilename())) {
                    throw new RuntimeException('The build archive contains a private entry.');
                }
                self::validateArchiveTree($entry->getPathname(), $workspace, $entries);
            }
        } elseif (! is_file($path)) {
            throw new RuntimeException('The build archive contains an unsupported filesystem entry.');
        }
    }

    /**
     * Require each directory used by the link target to survive archive extraction.
     *
     * @param string[] $entries
     */
    private static function validateLinkRoute(string $linkPath, string $link, string $workspace, array $entries): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $link = str_replace('\\', '/', $link);
        }
        $components = explode('/', $link);
        $directory = dirname($linkPath);
        foreach ($components as $index => $component) {
            if ($component === '.' || $component === '') {
                continue;
            }
            if (self::isCredentialsEntry($component) || ($component === '..' && $directory === $workspace)) {
                throw new RuntimeException('The build archive contains a link through a private or external entry.');
            }
            if ($component === '..') {
                $directory = dirname($directory);
                continue;
            }
            $directory .= DIRECTORY_SEPARATOR . $component;
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($directory, strlen($workspace) + 1));
            if (! self::willArchivePath($relative, $entries)
                || ($index < count($components) - 1
                    && (! is_dir($directory) || ! self::hasExpectedRealPath($directory)))
            ) {
                throw new RuntimeException('The build archive contains a link through an unavailable directory.');
            }
        }
    }

    /**
     * Determine whether a path will be archived or created as an ancestor during extraction.
     *
     * @param string[] $entries
     */
    private static function willArchivePath(string $relative, array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($relative === $entry || str_starts_with($relative, $entry . '/') || str_starts_with($entry, $relative . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Detect Windows directory junctions as well as symlinked parents on either platform.
     */
    private static function hasExpectedRealPath(string $path): bool
    {
        $resolved = realpath($path);
        return $resolved !== false && (DIRECTORY_SEPARATOR === '\\'
            ? strcasecmp($resolved, $path) === 0
            : $resolved === $path);
    }

    /**
     * Create a tarball from literal workspace paths using the installed tar executable.
     *
     * @param string[] $entries
     */
    public static function createArchive(string $workspace, array $entries, string $output, int $timeout): void
    {
        CliCommandRunner::runCliCommandIntoArray(
            'tar',
            array_merge(['-czf', $output, '--'], $entries),
            $workspace,
            [0],
            $timeout,
            ['TAR_OPTIONS' => false]
        );
    }

    /**
     * Publish completed files without replacing a concurrent or previously successful build.
     */
    public static function publish(string $source, string $destination): void
    {
        if (! @link($source, $destination)) {
            throw new RuntimeException('Cannot publish build output without replacing an existing file: ' . basename($destination));
        }
    }

    /**
     * Remove an isolated workspace without following symlinks or Windows directory junctions.
     */
    public static function removeWorkspace(string $workspace): void
    {
        clearstatcache(true, $workspace);
        if (is_dir($workspace)) {
            if (! is_link($workspace) && self::hasExpectedRealPath($workspace)) {
                foreach (new FilesystemIterator($workspace, FilesystemIterator::SKIP_DOTS) as $entry) {
                    self::removeWorkspace($entry->getPathname());
                }
            }
            $removed = @rmdir($workspace) || (is_link($workspace) && @unlink($workspace));
        } else {
            $removed = @unlink($workspace);
        }
        if (! $removed) {
            throw new RuntimeException('Cannot remove a build workspace entry: ' . basename($workspace));
        }
    }
}
