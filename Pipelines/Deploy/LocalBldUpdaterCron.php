<?php

namespace axenox\Deployer\Pipelines\Deploy;

/**
 * Scheduled-polling preset of the ordinary pull workflow; configure scheduling on the host.
 *
 * Example: `{"config":{},"keep_releases":4}`
 */
class LocalBldUpdaterCron extends LocalBldUpdaterPull
{
}
