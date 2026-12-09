<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use App\Services\Posting\ExpensePoster;
use Livewire\Livewire;

/**
 * Fork: an expense keyed in after its bank line arrived can be matched from
 * For Review — automatically when unambiguous, otherwise with the Match button.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->category = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $this->expense = function (int $cents, string $date = '2026-06-10'): Expense {
        $expense = Expense::create([
            'payment_account_id' => $this->bank->id,
            'expense_date' => $date,
            'payee_name' => 'Corner Cafe',
        ]);
        $expense->lines()->create(['account_id' => $this->category->id, 'description' => null, 'amount_cents' => $cents, 'line_order' => 0]);
        app(ExpensePoster::class)->post($expense);

        return $expense->fresh();
    };

    $this->feedLine = function (int $cents, string $date = '2026-06-10'): BankStatementLine {
        $import = BankStatementImport::factory()->create(['account_id' => $this->bank->id]);

        return BankStatementLine::factory()->create([
            'bank_statement_import_id' => $import->id,
            'account_id' => $this->bank->id,
            'txn_date' => $date,
            'amount_cents' => $cents,
            'match_status' => StatementLineMatchStatus::Unmatched->value,
            'suggested_account_id' => null,
            'created_journal_entry_id' => null,
        ]);
    };

    $this->page = fn () => Livewire::actingAs($this->user)->test('pages::banking.review', ['company' => $this->company]);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('auto-matches a waiting line to the one expense added afterwards', function () {
    $line = ($this->feedLine)(-2350);
    ($this->expense)(2350, '2026-06-11');

    ($this->page)();

    $line->refresh();
    expect($line->match_status)->toBe(StatementLineMatchStatus::Matched)
        ->and($line->matched_journal_line_id)->not->toBeNull();
});

it('leaves an ambiguous line for the Match button', function () {
    $line = ($this->feedLine)(-2350);
    ($this->expense)(2350, '2026-06-10');
    ($this->expense)(2350, '2026-06-11');

    ($this->page)()->assertSee('review-match', false);

    expect($line->refresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('matches the chosen expense and removes the line from review', function () {
    $line = ($this->feedLine)(-2350);
    ($this->expense)(2350, '2026-06-10');
    $second = ($this->expense)(2350, '2026-06-11');
    $target = $second->journalEntry->lines()->where('account_id', $this->bank->id)->firstOrFail();

    $component = ($this->page)()->call('openMatch', $line->id);
    expect($component->get('matchCandidates'))->toHaveCount(2);

    $component->call('confirmMatch', $target->id);

    $line->refresh();
    expect($line->match_status)->toBe(StatementLineMatchStatus::Matched)
        ->and($line->matched_journal_line_id)->toBe($target->id);
});

it('refuses an entry with a different amount', function () {
    $line = ($this->feedLine)(-2350);
    ($this->expense)(2350, '2026-06-10');
    ($this->expense)(2350, '2026-06-11');
    $other = ($this->expense)(9900);
    $wrong = $other->journalEntry->lines()->where('account_id', $this->bank->id)->firstOrFail();

    ($this->page)()->call('openMatch', $line->id)->call('confirmMatch', $wrong->id);

    expect($line->refresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});
