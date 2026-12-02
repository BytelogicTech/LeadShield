<?php

namespace App\Domain\Cleaning\Stages;

use App\Domain\Cleaning\CleaningStage;
use App\Domain\Cleaning\EmailNormaliser;
use App\Domain\Cleaning\LeadContext;

/**
 * Removes a row when its registrant_email or administrative_email already appeared
 * in an earlier row (in either column). The first occurrence is kept. The same address
 * in both columns of one row is normal and is not a duplicate.
 * Case, Gmail dots and +tags are ignored. Skipped for columns that are not mapped.
 */
class ContactEmailDuplicateStage implements CleaningStage
{
    /** @var array<string, true> */
    private array $seen = [];

    public function __construct(private EmailNormaliser $normaliser) {}

    public function key(): string
    {
        return 'duplicate_contact_email';
    }

    public function reset(): void
    {
        $this->seen = [];
    }

    public function handle(LeadContext $ctx): LeadContext
    {
        if ($ctx->stopped) {
            return $ctx;
        }

        $keys = [];
        foreach (['registrant_email', 'administrative_email'] as $field) {
            $column = $ctx->raw['_columns'][$field] ?? null;
            if (! filled($column)) {
                continue;
            }

            $email = $this->normaliser->normalise($ctx->raw[$column] ?? '');
            if ($email !== '') {
                $keys[$field] = $this->normaliser->duplicateKey($email);
            }
        }

        foreach ($keys as $field => $key) {
            if (isset($this->seen[$key])) {
                $label = $field === 'registrant_email' ? 'Registrant' : 'Administrative';
                $ctx->reject('duplicate_contact_email', $label.' email already appeared in an earlier row');

                return $ctx;
            }
        }

        foreach ($keys as $key) {
            $this->seen[$key] = true;
        }

        return $ctx;
    }
}
