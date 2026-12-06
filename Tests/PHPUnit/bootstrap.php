<?php

$packageRoot = dirname(__DIR__, 2);
$autoloadCandidates = [
    $packageRoot . '/vendor/autoload.php',
    dirname($packageRoot, 2) . '/autoload.php'
];

foreach ($autoloadCandidates as $autoload) {
    if (is_file($autoload)) {
        $loader = require $autoload;
        // Test the working tree even when the shared installation has an older class map.
        $loader->addPsr4('axenox\\Deployer\\', $packageRoot, true);
        break;
    }
}

if (! class_exists(\PHPUnit\Framework\TestCase::class)) {
    throw new \RuntimeException('Composer autoloader with PHPUnit could not be found.');
}