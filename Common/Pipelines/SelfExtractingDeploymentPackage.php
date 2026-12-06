<?php

namespace axenox\Deployer\Common\Pipelines;

use axenox\Deployer\Interfaces\ReleaseDeploymentTaskInterface;
use exface\Core\Exceptions\InvalidArgumentException;
use exface\Core\Exceptions\RuntimeException;

/** Streams an existing build archive behind the standalone legacy installer. */
final class SelfExtractingDeploymentPackage
{
    private const FOOTER = '__HALT_COMPILER();';

    /**
     * Build and publish an attempt-owned artifact. The caller supplies managed,
     * non-public storage with restrictive permissions (including ACLs on Windows).
     *
     * @param string[] $sharedDirectories
     * @param string[] $copyDirectories
     */
    public static function create(
        ReleaseDeploymentTaskInterface $task,
        string $root,
        string $php,
        array $sharedDirectories,
        array $copyDirectories,
        int $keepReleases,
        array $deployConfig
    ): string {
        $buildName = $task->getBuildName();
        $identity = $task->getIdentity();
        if ($identity === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.+-]*\z/', $buildName) !== 1
            || strlen($buildName) > 160
        ) {
            throw new InvalidArgumentException('A deployment requires a run identity and a safe build name.');
        }
        $directory = realpath($task->getArtifactDirectory());
        if ($directory === false || ! is_dir($directory)) {
            throw new InvalidArgumentException('Deployment artifact storage must be an existing directory.');
        }
        $stub = self::renderInstaller($root, $php, $sharedDirectories, $copyDirectories, $keepReleases, $deployConfig);
        $archive = $task->getBuildArchive();
        if (! is_file($archive) || ! is_readable($archive)) {
            throw new InvalidArgumentException('The selected build archive is not a readable file.');
        }

        $artifact = $directory . DIRECTORY_SEPARATOR . $buildName . '_' . hash('sha256', $identity) . '.phx';
        $partial = $artifact . '.part';
        // Exclusive creation reserves the attempt. Keep the final name invisible until
        // the entire archive is written, then rename in the same directory.
        $output = @fopen($partial, 'xb');
        if ($output === false) {
            throw new RuntimeException('Cannot reserve deployment artifact storage; use a new identity for a new run.');
        }
        $published = false;
        try {
            try {
                if (file_exists($artifact) || is_link($artifact)) {
                    throw new RuntimeException('The deployment artifact already exists; use a new identity for a new run.');
                }
                if (DIRECTORY_SEPARATOR !== '\\' && ! @chmod($partial, 0600)) {
                    throw new RuntimeException('Cannot protect the partial deployment package.');
                }
                self::writePackage($archive, $output, $stub);
            } finally {
                fclose($output);
            }
            if (! @rename($partial, $artifact)) {
                throw new RuntimeException('Cannot publish the deployment package.');
            }
            $published = true;
            return $artifact;
        } finally {
            if (! $published) {
                @unlink($partial);
            }
        }
    }

    /** Render literals in one pass so values containing placeholders are not rewritten. */
    private static function renderInstaller(
        string $root,
        string $php,
        array $sharedDirectories,
        array $copyDirectories,
        int $keepReleases,
        array $deployConfig
    ): string {
        $source = dirname(__DIR__, 2) . '/Recipes/SelfExtractingPHP/SelfExtractingDeployment.php';
        $stub = @file_get_contents($source);
        if ($stub === false || ! str_ends_with(rtrim($stub, "\r\n"), self::FOOTER)) {
            throw new RuntimeException('The bundled installer is missing its expected archive footer.');
        }

        return strtr(rtrim($stub, "\r\n"), [
            "'[#basic#]'" => var_export($root, true),
            // Stay at the root while selecting the legacy public-link branch, not the web-config rewrite.
            "'[#relative#]'" => "'.'",
            "'[#php#]'" => var_export($php, true),
            '[#shared#]' => var_export($sharedDirectories, true),
            '[#copy#]' => var_export($copyDirectories, true),
            '[#releases#]' => (string) $keepReleases,
            '[#deploy_config#]' => var_export($deployConfig, true),
        ]);
    }

    /**
     * Copy binary archive bytes without buffering the archive in memory.
     *
     * @param resource $output
     */
    private static function writePackage(string $archive, $output, string $stub): void
    {
        $input = @fopen($archive, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot open the selected build archive.');
        }
        try {
            $size = fstat($input)['size'] ?? 0;
            if ($size <= 0) {
                throw new RuntimeException('The selected build archive is empty or unreadable.');
            }
            if (@fwrite($output, $stub) !== strlen($stub)
                || @stream_copy_to_stream($input, $output) !== $size
                || ! @fflush($output)
            ) {
                throw new RuntimeException('Cannot write the complete deployment package.');
            }
        } finally {
            fclose($input);
        }
    }
}
