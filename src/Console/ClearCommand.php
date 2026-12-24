<?php

namespace Kalimulhaq\Rememberry\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Kalimulhaq\Rememberry\Rememberry;

/**
 * Starts new entries for a namespace, so its old entries are no longer served.
 */
class ClearCommand extends Command
{
    protected $signature = 'rememberry:clear {namespace? : The namespace to start new entries for. Default: the responses namespace}';

    protected $description = 'Start new Rememberry entries for a namespace, so its old entries are no longer served';

    public function handle(Rememberry $rememberry, Config $config): int
    {
        $namespace = (string) ($this->argument('namespace') ?? $config->get('rememberry.responses.namespace', 'responses'));

        $rememberry->bump($namespace);

        $this->components->info("Started new entries for [{$namespace}]. The old entries expire by their own windows.");

        return self::SUCCESS;
    }
}
