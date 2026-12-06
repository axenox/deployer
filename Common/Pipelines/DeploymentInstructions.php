<?php

namespace axenox\Deployer\Common\Pipelines;

/** Build operator guidance without executing commands on the host. */
final class DeploymentInstructions
{
    /** Explain how to run an already transferred package from the host installation root. */
    public static function install(string $artifact, string $root, string $php, string $os): string
    {
        $cd = $os === 'Windows' ? 'cd /d' : 'cd';
        $shell = $os === 'Windows' ? 'an elevated Command Prompt' : 'a shell with installation permissions';
        $separator = $os === 'Windows' ? '\\' : '/';
        $file = basename($artifact);
        return "Open {$shell} on the host and run:" . PHP_EOL
            . "{$cd} {$root}" . PHP_EOL
            . "{$php} -d memory_limit=2G \"PRIVATE_UPLOAD_DIRECTORY{$separator}{$file}\"" . PHP_EOL
            . 'Replace PRIVATE_UPLOAD_DIRECTORY with the absolute path of the private upload directory.' . PHP_EOL;
    }

    /** Provide a manual way forward when no automated transfer is available. */
    public static function transfer(string $artifact, string $root, string $php, string $os): string
    {
        return 'Download the prepared package and transfer it to a private directory outside the web root.' . PHP_EOL
            . self::install($artifact, $root, $php, $os);
    }

    /** Describe the legacy release link and installer recovery process without destructive commands. */
    public static function rollback(string $root, string $os): string
    {
        $action = $os === 'Windows' ? 'current\\vendor\\bin\\action' : 'current/vendor/bin/action';
        $link = $os === 'Windows' ? 'directory symlink (mklink /D)' : 'symbolic link (ln -s)';
        return "If rollback is needed, restore the current {$link} in {$root} to the last working release." . PHP_EOL
            . "From {$root}, rerun the Core installer: {$action} axenox.PackageManager:InstallApp exface.Core" . PHP_EOL;
    }
}
