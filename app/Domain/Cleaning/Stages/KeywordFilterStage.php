<?php

namespace App\Domain\Cleaning\Stages;

use App\Domain\Cleaning\CleaningStage;
use App\Domain\Cleaning\LeadContext;

/**
 * Removes rows whose value contains any configured keyword (case-insensitive),
 * mirroring the spreadsheet SEARCH() filtering formulas.
 * The source is "email" (the mapped email column) or a key from the registrant column mapping.
 */
class KeywordFilterStage implements CleaningStage
{
    /**
     * @param  list<string>  $keywords
     */
    public function __construct(
        private string $stageKey,
        private string $source,
        private string $reasonCode,
        private string $label,
        private array $keywords,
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

        $column = $this->source === 'email'
            ? ($ctx->raw['_email_col'] ?? null)
            : ($ctx->raw['_columns'][$this->source] ?? null);

        if (! filled($column)) {
            return $ctx;
        }

        $value = strtolower(trim((string) ($ctx->raw[$column] ?? '')));
        if ($value === '') {
            return $ctx;
        }

        foreach ($this->keywords as $keyword) {
            if ($keyword !== '' && str_contains($value, strtolower($keyword))) {
                $ctx->reject($this->reasonCode, $this->label.' contains "'.$keyword.'"');

                return $ctx;
            }
        }

        return $ctx;
    }
}
