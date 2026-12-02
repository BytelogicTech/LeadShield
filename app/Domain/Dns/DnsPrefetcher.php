<?php

namespace App\Domain\Dns;

use App\Models\DomainIntel;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Resolves many domains in parallel (several `leadshield:dns-prefetch` worker processes)
 * and stores results in domains_intel, so the main cleaning pass only reads the cache.
 */
class DnsPrefetcher
{
    /**
     * @param  list<string>  $domains
     * @return list<string> domains with no fresh cache entry
     */
    public function uncached(array $domains): array
    {
        $fresh = [];
        foreach (array_chunk($domains, 1000) as $chunk) {
            $rows = DomainIntel::query()
                ->whereIn('domain', $chunk)
                ->where('expires_at', '>', now())
                ->pluck('domain')
                ->all();
            foreach ($rows as $domain) {
                $fresh[strtolower((string) $domain)] = true;
            }
        }

        return array_values(array_filter($domains, fn (string $d): bool => ! isset($fresh[$d])));
    }

    /**
     * @param  list<string>  $domains
     * @param  callable(int, int): void|null  $onProgress  receives (done, total)
     */
    public function prefetch(array $domains, string $workDir, int $workers, ?callable $onProgress = null): void
    {
        $total = count($domains);
        if ($total === 0) {
            return;
        }

        $workers = max(1, min($workers, $total));
        Storage::disk('local')->makeDirectory($workDir);

        $processes = [];
        $progressFiles = [];
        foreach (array_chunk($domains, (int) ceil($total / $workers)) as $i => $chunk) {
            $input = Storage::disk('local')->path($workDir.'/chunk_'.$i.'.txt');
            $progress = Storage::disk('local')->path($workDir.'/chunk_'.$i.'.progress');
            file_put_contents($input, implode("\n", $chunk));
            file_put_contents($progress, '0');
            $progressFiles[] = $progress;

            $process = new Process([PHP_BINARY, base_path('artisan'), 'leadshield:dns-prefetch', $input, $progress], base_path());
            $process->setTimeout(null);
            $process->start();
            $processes[] = $process;
        }

        while (true) {
            $running = false;
            foreach ($processes as $process) {
                $running = $running || $process->isRunning();
            }

            if ($onProgress !== null) {
                $done = 0;
                foreach ($progressFiles as $file) {
                    $done += (int) @file_get_contents($file);
                }
                $onProgress(min($done, $total), $total);
            }

            if (! $running) {
                break;
            }

            sleep(2);
        }

        Storage::disk('local')->deleteDirectory($workDir);
    }
}
