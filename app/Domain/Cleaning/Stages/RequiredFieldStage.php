<?php

namespace App\Domain\Cleaning\Stages;

use App\Domain\Cleaning\CleaningStage;
use App\Domain\Cleaning\LeadContext;

/**
 * Removes rows where a mapped column (e.g. registrant_name) is blank.
 * Skipped when the column is not mapped for the upload.
 */
class RequiredFieldStage implements CleaningStage
{
    public function __construct(
        private string $stageKey,
        private string $columnKey,
        private string $reasonCode,
        private string $message,
    ) {}

    public function key(): string
    {
        return $this->stageKey;
    }

    public function handle(LeadContext $ctx): LeadContext
    {
        if ($ctx->stopped) {
            return $ctx;
        }

        $column = $ctx->raw['_columns'][$this->columnKey] ?? null;
        if (! filled($column)) {
            return $ctx;
        }

        if (trim((string) ($ctx->raw[$column] ?? '')) === '') {
            $ctx->reject($this->reasonCode, $this->message);
        }

        return $ctx;
    }
}
