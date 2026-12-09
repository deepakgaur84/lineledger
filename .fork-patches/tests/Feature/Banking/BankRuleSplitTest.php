<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\StatementLineMatchStatus;
use App\Enums\StatementSuggestionSource;
use App\Models\Account;
use App\Models\BankRule;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\User;
use Livewire\Livewire;

/**
 * Fork: a bank rule can split a line across accounts by percentage (interest paid
 * net of tax), and the manual split accepts a negative part on money coming in.
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    [$this->income, $this->tax] = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->limit(2)->get()->all();

    $this->feedLine = function (int $cents, string $description = 'Interest paid'): BankStatementLine {
        $import = BankStatementImport::factory()->create(['account_id' => $this->bank->id]);

        return BankStatementLine::factory()->create([
            'bank_statement_import_id' => $import->id,
            'account_id' => $this->bank->id,
            'txn_date' => '2026-06-10',
            'amount_cents' => $cents,
            'description' => $description,
            'match_status' => StatementLineMatchStatus::Unmatched->value,
            'suggested_account_id' => null,
            'created_journal_entry_id' => null,
        ]);
    };
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('splits an amount by the rule percentages and adds up exactly', function () {
    $rule = BankRule::create([
        'name' => 'Interest', 'match_type' => 'contains', 'match_pattern' => 'Interest',
        'action_account_id' => $this->income->id, 'is_active' => true, 'priority' => 0,
        'action_splits' => [['account_id' => $this->income->id, 'percent' => 150], ['account_id' => $this->tax->id, 'percent' => -50]],
    ]);

    $parts = $rule->splitPartsFor(436);

    expect($parts)->toBe([
        ['account_id' => $this->income->id, 'amount_cents' => 654],
        ['account_id' => $this->tax->id, 'amount_cents' => -218],
    ])->and(array_sum(array_column($parts, 'amount_cents')))->toBe(436);
});

it('saves a two-line rule from the rules page', function () {
    Livewire::actingAs($this->user)
        ->test('pages::banking.rules', ['company' => $this->company])
        ->call('openCreate')
        ->set('f_name', 'Interest')
        ->set('f_match_pattern', 'Interest')
        ->call('enableSplit')
        ->set('f_splits.0.account_id', $this->income->id)
        ->set('f_splits.0.percent', '150')
        ->set('f_splits.1.account_id', $this->tax->id)
        ->set('f_splits.1.percent', '-50')
        ->call('save')
        ->assertHasNoErrors();

    $rule = BankRule::query()->where('name', 'Interest')->firstOrFail();
    expect($rule->action_splits)->toHaveCount(2)->and($rule->action_account_id)->toBe($this->income->id);
});

it('refuses a rule whose percentages do not add to 100', function () {
    Livewire::actingAs($this->user)
        ->test('pages::banking.rules', ['company' => $this->company])
        ->call('openCreate')
        ->set('f_name', 'Interest')
        ->set('f_match_pattern', 'Interest')
        ->call('enableSplit')
        ->set('f_splits.0.account_id', $this->income->id)
        ->set('f_splits.0.percent', '100')
        ->set('f_splits.1.account_id', $this->tax->id)
        ->set('f_splits.1.percent', '-50')
        ->call('save')
        ->assertHasErrors('f_splits');

    expect(BankRule::query()->count())->toBe(0);
});

it('accepts a rule-categorized line as the rule split', function () {
    BankRule::create([
        'name' => 'Interest', 'match_type' => 'contains', 'match_pattern' => 'Interest',
        'action_account_id' => $this->income->id, 'is_active' => true, 'priority' => 0,
        'action_splits' => [['account_id' => $this->income->id, 'percent' => 150], ['account_id' => $this->tax->id, 'percent' => -50]],
    ]);
    $line = ($this->feedLine)(436);
    $line->forceFill(['suggested_account_id' => $this->income->id, 'suggestion_source' => StatementSuggestionSource::Rule->value])->save();

    Livewire::actingAs($this->user)
        ->test('pages::banking.review', ['company' => $this->company])
        ->call('accept', $line->id);

    $line->refresh();
    expect($line->match_status)->toBe(StatementLineMatchStatus::Created);
    $entry = $line->createdJournalEntry;
    expect((int) $entry->lines()->where('account_id', $this->tax->id)->sum('debit_cents'))->toBe(218)
        ->and((int) $entry->lines()->where('account_id', $this->income->id)->sum('credit_cents'))->toBe(654);
});

it('allows a negative part in a manual split of money coming in', function () {
    $line = ($this->feedLine)(436, 'Something');

    Livewire::actingAs($this->user)
        ->test('pages::banking.review', ['company' => $this->company])
        ->call('openSplit', $line->id)
        ->set('splits', [
            ['kind' => 'category', 'account_id' => $this->income->id, 'invoice_id' => null, 'bill_id' => null, 'amount' => '6.54', 'tax_code_ids' => []],
            ['kind' => 'category', 'account_id' => $this->tax->id, 'invoice_id' => null, 'bill_id' => null, 'amount' => '-2.18', 'tax_code_ids' => []],
        ])
        ->call('saveSplit');

    expect($line->refresh()->match_status)->toBe(StatementLineMatchStatus::Created);
});

it('still refuses a negative part on money going out', function () {
    $line = ($this->feedLine)(-436, 'Something');

    Livewire::actingAs($this->user)
        ->test('pages::banking.review', ['company' => $this->company])
        ->call('openSplit', $line->id)
        ->set('splits', [
            ['kind' => 'category', 'account_id' => $this->income->id, 'invoice_id' => null, 'bill_id' => null, 'amount' => '6.54', 'tax_code_ids' => []],
            ['kind' => 'category', 'account_id' => $this->tax->id, 'invoice_id' => null, 'bill_id' => null, 'amount' => '-2.18', 'tax_code_ids' => []],
        ])
        ->call('saveSplit');

    expect($line->refresh()->match_status)->not->toBe(StatementLineMatchStatus::Created);
});
