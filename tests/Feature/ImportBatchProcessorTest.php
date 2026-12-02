<?php

use App\Domain\Import\ImportBatchProcessor;
use App\Enums\LeadVerdict;
use App\Enums\SuppressionReason;
use App\Enums\WorkspaceRole;
use App\Models\BatchLead;
use App\Models\ImportBatch;
use App\Models\Suppression;
use App\Models\User;
use App\Models\Workspace;
use App\Support\SuppressionSources;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');

    $this->workspace = Workspace::query()->create(['name' => 'WS']);
    $this->user = User::query()->create([
        'workspace_id' => $this->workspace->id,
        'name' => 'Admin',
        'email' => 'admin@import.test',
        'password' => Hash::make('password'),
        'role' => WorkspaceRole::Owner,
        'must_change_password' => false,
    ]);
});

it('sets total rows before cleaning and adds removed emails to leadshield suppressions', function () {
    $relative = 'imports/tmp/clean_me.csv';
    Storage::disk('local')->put($relative, implode("\n", [
        'email,company',
        'good@gmail.com,Acme',
        'info@acme.com,Acme',
        'bad@mailinator.com,SpamCo',
    ])."\n");

    $batch = ImportBatch::query()->withoutGlobalScopes()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'original_filename' => 'clean_me.csv',
        'storage_path' => $relative,
        'column_mapping' => ['email' => 'email'],
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
    ]);

    app(ImportBatchProcessor::class)->process($batch->fresh());

    $batch->refresh();

    expect($batch->status)->toBe('completed')
        ->and($batch->total_rows)->toBe(3)
        ->and($batch->processed_rows)->toBe(3);

    $verdicts = BatchLead::query()
        ->where('import_batch_id', $batch->id)
        ->pluck('verdict')
        ->map(fn ($v) => $v instanceof LeadVerdict ? $v->value : $v)
        ->all();

    expect($verdicts)->toContain(LeadVerdict::Safe->value)
        ->and($verdicts)->toContain(LeadVerdict::Rejected->value);

    expect(
        Suppression::query()->withoutGlobalScopes()
            ->where('workspace_id', $this->workspace->id)
            ->where('source', SuppressionSources::LEADSHIELD)
            ->where('reason', SuppressionReason::Cleaning->value)
            ->whereIn('value', ['info@acme.com', 'bad@mailinator.com'])
            ->count()
    )->toBeGreaterThanOrEqual(1);
});

it('respects the mapped email column when multiple email columns exist', function () {
    $relative = 'imports/tmp/two_emails.csv';
    Storage::disk('local')->put($relative, implode("\n", [
        'name,work_email,personal_email',
        'Ada,ada@gmail.com,ada.personal@mailinator.com',
    ])."\n");

    $batch = ImportBatch::query()->withoutGlobalScopes()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'original_filename' => 'two_emails.csv',
        'storage_path' => $relative,
        'column_mapping' => ['email' => 'work_email'],
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
    ]);

    app(ImportBatchProcessor::class)->process($batch->fresh());
    $batch->refresh();

    expect($batch->status)->toBe('completed')
        ->and(data_get($batch->column_mapping, 'email'))->toBe('work_email');

    $lead = BatchLead::query()->where('import_batch_id', $batch->id)->first();
    expect($lead?->verdict)->toBe(LeadVerdict::Safe);
});

it('removes blank registrant name/country rows and rows repeating a registrant or admin email', function () {
    $relative = 'imports/tmp/whois.csv';
    Storage::disk('local')->put($relative, implode("\n", [
        'Registrant Name,Registrant Country,Registrant Email,Administrative Email',
        'Ada,US,ada@gmail.com,boss@gmail.com',
        ',US,noname@gmail.com,x@gmail.com',
        'Bob,,nocountry@gmail.com,y@gmail.com',
        'Cy,US,cy@gmail.com,CY@gmail.com',
        'Dee,US,dee@gmail.com,boss@gmail.com',
        'Eve,US,eve@gmail.com,eve@gmail.com',
        'Fay,US,cy@gmail.com,fay@gmail.com',
    ])."\n");

    $batch = ImportBatch::query()->withoutGlobalScopes()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'original_filename' => 'whois.csv',
        'storage_path' => $relative,
        'column_mapping' => ['email' => 'Registrant Email'],
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
    ]);

    app(ImportBatchProcessor::class)->process($batch->fresh());

    $codes = BatchLead::query()->where('import_batch_id', $batch->id)->orderBy('row_number')->get()
        ->map(fn (BatchLead $lead): string => $lead->verdict === LeadVerdict::Safe ? 'safe' : $lead->reasons[0]['code'])
        ->all();

    expect($codes)->toBe(['safe', 'registrant_name_blank', 'registrant_country_blank', 'safe', 'duplicate_contact_email', 'safe', 'duplicate'])
        ->and(data_get($batch->fresh()->column_mapping, 'registrant_country'))->toBe('Registrant Country');
});

it('skips the registrant rules for columns the user chose not to map', function () {
    $relative = 'imports/tmp/skip.csv';
    Storage::disk('local')->put($relative, implode("\n", [
        'Registrant Name,Registrant Country,Email',
        ',,ada@gmail.com',
    ])."\n");

    $batch = ImportBatch::query()->withoutGlobalScopes()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'original_filename' => 'skip.csv',
        'storage_path' => $relative,
        'column_mapping' => ['email' => 'Email', 'registrant_name' => null, 'registrant_country' => null],
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
    ]);

    app(ImportBatchProcessor::class)->process($batch->fresh());

    expect(BatchLead::query()->where('import_batch_id', $batch->id)->first()?->verdict)->toBe(LeadVerdict::Safe);
});

it('removes rows matching the email, domain name and name keyword filters', function () {
    $relative = 'imports/tmp/keywords.csv';
    Storage::disk('local')->put($relative, implode("\n", [
        'Domain Name,Registrant Name,Registrant Email',
        'acme.com,Ada Lovelace,ada@gmail.com',
        'acme.com,Ada Lovelace,whoisguard@gmail.com',
        'techworld.com,Ada Lovelace,bob@gmail.com',
        'acme.com,Domain Admin,cy@gmail.com',
    ])."\n");

    $batch = ImportBatch::query()->withoutGlobalScopes()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'original_filename' => 'keywords.csv',
        'storage_path' => $relative,
        'column_mapping' => ['email' => 'Registrant Email'],
        'status' => 'queued',
        'total_rows' => 0,
        'processed_rows' => 0,
    ]);

    app(ImportBatchProcessor::class)->process($batch->fresh());

    $codes = BatchLead::query()->where('import_batch_id', $batch->id)->orderBy('row_number')->get()
        ->map(fn (BatchLead $lead): string => $lead->verdict === LeadVerdict::Safe ? 'safe' : $lead->reasons[0]['code'])
        ->all();

    expect($codes)->toBe(['safe', 'email_keyword', 'domain_keyword', 'name_keyword']);
});
