<?php

use App\Enums\AccountSubtype;
use App\Enums\BankReconciliationStatus;
use App\Enums\CompanyRole;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankFeedAccount;
use App\Models\BankFeedConnection;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Posting\JournalPoster;
use App\Services\Reconciliation\FeedReconciliation;
use Livewire\Livewire;

/**
 * Fork: For Review is the bank reconciliation — matched / added feed lines are
 * ticked into a running reconciliation and "Reconcile up to here" completes it.
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();

    $connection = BankFeedConnection::create([
        'company_id' => $this->company->id,
        'provider' => 'akahu',
        'app_token' => 'app_token_secret',
        'user_token' => 'user_token_secret',
    ]);
    $this->feedAccount = BankFeedAccount::create([
        'company_id' => $this->company->id,
        'bank_feed_connection_id' => $connection->id,
        'account_id' => $this->bank->id,
        'external_id' => 'acc_1',
        'name' => 'ANZ Everyday',
    ]);
    $this->import = BankStatementImport::factory()->create([
        'account_id' => $this->bank->id,
        'bank_feed_account_id' => $this->feedAccount->id,
    ]);

    $this->deposit = function (string $no, int $cents, string $date) {
        $entry = JournalEntry::create(['entry_no' => $no, 'entry_date' => $date, 'memo' => $no]);
        $entry->lines()->createMany([
            ['account_id' => $this->bank->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0],
            ['account_id' => $this->income->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1],
        ]);

        return app(JournalPoster::class)->post($entry)->lines()->where('account_id', $this->bank->id)->firstOrFail();
    };

    $this->feedLine = fn (int $cents, string $date, int $balance, ?int $bookLineId = null) => BankStatementLine::factory()->create([
        'bank_statement_import_id' => $this->import->id,
        'account_id' => $this->bank->id,
        'txn_date' => $date,
        'amount_cents' => $cents,
        'balance_cents' => $balance,
        'match_status' => $bookLineId ? StatementLineMatchStatus::Matched->value : StatementLineMatchStatus::Unmatched->value,
        'matched_journal_line_id' => $bookLineId,
        'suggested_account_id' => null,
        'created_journal_entry_id' => null,
    ]);

    $this->page = fn () => Livewire::test('pages::banking.register', ['company' => $this->company])->set('account_id', $this->bank->id);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('ticks a matched feed line into the running reconciliation when the bank register opens', function () {
    $book = ($this->deposit)('JE-1', 10000, '2026-06-10');
    ($this->feedLine)(10000, '2026-06-10', 10000, $book->id);

    ($this->page)();

    $rec = BankReconciliation::query()->inProgress()->where('account_id', $this->bank->id)->firstOrFail();
    expect($rec->markedLineIds())->toContain($book->id);
});

it('reconciles up to the last line before the first one still waiting', function () {
    $book = ($this->deposit)('JE-1', 10000, '2026-06-10');
    ($this->feedLine)(10000, '2026-06-10', 10000, $book->id);
    ($this->feedLine)(2000, '2026-06-12', 12000); // still waiting for review

    $component = ($this->page)();
    $component->call('reconcileAccount', $this->bank->id);

    $rec = BankReconciliation::query()->where('account_id', $this->bank->id)->firstOrFail();
    expect($rec->status)->toBe(BankReconciliationStatus::Completed)
        ->and($rec->ending_balance_cents)->toBe(10000)
        ->and($rec->statement_date->toDateString())->toBe('2026-06-10')
        ->and($book->fresh()->bank_reconciliation_id)->toBe($rec->id);
});

it('cannot reconcile when the first line is still waiting', function () {
    ($this->feedLine)(2000, '2026-06-12', 2000);

    $status = app(FeedReconciliation::class)->status($this->bank);

    expect($status['can_reconcile'])->toBeFalse()->and($status['waiting_count'])->toBe(1);
});

it('refuses to complete while an entry the bank never shows is unreconciled, then completes once it is marked', function () {
    $history = ($this->deposit)('JE-OPEN', 5000, '2026-01-01'); // before the feed began
    $book = ($this->deposit)('JE-1', 10000, '2026-06-10');
    ($this->feedLine)(10000, '2026-06-10', 15000, $book->id);

    $service = app(FeedReconciliation::class);
    $service->sync($this->company);

    expect(fn () => $service->reconcileUpTo($this->bank))->toThrow(RuntimeException::class);

    $service->mark($this->bank, $history->id);
    $rec = $service->reconcileUpTo($this->bank);

    expect($rec->status)->toBe(BankReconciliationStatus::Completed)
        ->and($history->fresh()->bank_reconciliation_id)->toBe($rec->id);
});

it('leaves a matched line dated after the cut-off for the next reconciliation', function () {
    $first = ($this->deposit)('JE-1', 10000, '2026-06-10');
    $later = ($this->deposit)('JE-2', 3000, '2026-06-14');
    ($this->feedLine)(10000, '2026-06-10', 10000, $first->id);
    ($this->feedLine)(2000, '2026-06-12', 12000); // waiting
    ($this->feedLine)(3000, '2026-06-14', 13000, $later->id);

    $service = app(FeedReconciliation::class);
    $service->sync($this->company);
    $service->reconcileUpTo($this->bank);

    expect($first->fresh()->bank_reconciliation_id)->not->toBeNull()
        ->and($later->fresh()->bank_reconciliation_id)->toBeNull();

    $service->sync($this->company);
    expect(BankReconciliation::query()->inProgress()->firstOrFail()->markedLineIds())->toContain($later->id);
});

it('does not count excluded lines against the books when the statement already agrees', function () {
    $book = ($this->deposit)('JE-1', 10000, '2026-06-10');
    $line = ($this->feedLine)(10000, '2026-06-10', 10000);
    $line->forceFill(['match_status' => StatementLineMatchStatus::Ignored->value])->save();

    // The books already hold the money and an earlier reconciliation ticked it off.
    $service = app(FeedReconciliation::class);
    $service->mark($this->bank, $book->id);

    $status = $service->status($this->bank);

    expect($status['excluded_count'])->toBe(1)->and($status['difference_cents'])->toBe(0);
});
