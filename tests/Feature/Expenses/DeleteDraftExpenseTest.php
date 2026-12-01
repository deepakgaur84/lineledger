<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Expense;
use App\Models\User;
use Livewire\Livewire;

/**
 * Fork: draft expenses can be deleted, posted ones cannot (README-FORK-PATCHES §31).
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->category = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $capture = function (string $method) {
        Livewire::test('pages::expenses.capture', ['company' => $this->company])
            ->set('payment_account_id', $this->bank->id)
            ->set('payee_name', 'Corner Cafe')
            ->set('amount', '23.50')
            ->set('account_id', $this->category->id)
            ->call($method)
            ->assertHasNoErrors();

        return Expense::query()->latest('id')->firstOrFail();
    };

    $this->captureDraft = fn () => $capture('saveDraft');
    $this->capturePosted = fn () => $capture('postExpense');
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('deletes a draft expense', function () {
    $draft = ($this->captureDraft)();

    Livewire::test('pages::expenses.show', ['company' => $this->company, 'expense' => $draft])
        ->assertSeeHtml('data-test="delete-draft-expense-button"')
        ->call('deleteDraft')
        ->assertRedirect(route('expenses.index', ['company' => $this->company->slug]));

    expect(Expense::find($draft->id))->toBeNull();
});

it('does not offer or allow deleting a posted expense', function () {
    $posted = ($this->capturePosted)();

    Livewire::test('pages::expenses.show', ['company' => $this->company, 'expense' => $posted])
        ->assertDontSeeHtml('data-test="delete-draft-expense-button"')
        ->call('deleteDraft')
        ->assertNoRedirect();

    expect(Expense::find($posted->id))->not->toBeNull();
});
