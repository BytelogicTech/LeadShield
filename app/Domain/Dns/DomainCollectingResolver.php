<?php

namespace App\Domain\Dns;

/**
 * Used for the bulk pre-pass: records which domains survive the cheap rules
 * (duplicates, keywords, blanks, ...) without doing any real DNS work.
 */
class DomainCollectingResolver extends DnsResolver
{
    /** @var array<string, true> */
    private array $collected = [];

    public function lookup(string $domain): DnsLookupResult
    {
        $domain = strtolower(trim($domain));
        if ($domain !== '') {
            $this->collected[$domain] = true;
        }

        return new DnsLookupResult('ok');
    }

    /**
     * @return list<string>
     */
    public function domains(): array
    {
        return array_map('strval', array_keys($this->collected));
    }
}
