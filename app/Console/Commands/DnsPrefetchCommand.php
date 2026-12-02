<?php

namespace App\Console\Commands;

use App\Domain\Dns\DnsResolver;
use Illuminate\Console\Command;

class DnsPrefetchCommand extends Command
{
    protected $signature = 'leadshield:dns-prefetch {input : File with one domain per line} {progress : File that receives the number of domains done}';

    protected $description = 'Resolve a list of domains into the DNS cache (worker for parallel prefetching)';

    public function handle(DnsResolver $dns): int
    {
        $domains = array_filter(array_map('trim', file((string) $this->argument('input')) ?: []));
        $done = 0;

        foreach ($domains as $domain) {
            $dns->lookup($domain);
            $done++;

            if ($done % 10 === 0) {
                file_put_contents((string) $this->argument('progress'), (string) $done);
            }
        }

        file_put_contents((string) $this->argument('progress'), (string) $done);

        return self::SUCCESS;
    }
}
