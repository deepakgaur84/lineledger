<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\Posting\ExpensePoster;
use App\Support\Contacts\ContactLinkResolver;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/**
 * Fork: bank register shows an expense's payee in the memo and a Reconciled /
 * Unreconciled status on every row (README-FORK-PATCHES §32).
 */
beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->category = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();

    $this->expenseFor = function (string $payee, int $cents, ?string $memo = null): Expense {
        $expense = Expense::create([
            'payment_account_id' => $this->bank->id,
            'expense_date' => '2026-03-05',
            'payee_name' => $payee,
            'memo' => $memo,
        ]);
        $expense->lines()->create(['account_id' => $this->category->id, 'description' => null, 'amount_cents' => $cents, 'line_order' => 0]);
        app(ExpensePoster::class)->post($expense);

        return $expense->fresh();
    };

    $this->register = fn () => Livewire::actingAs($this->user)
        ->test('pages::banking.register', ['company' => $this->company])
        ->set('account_id', $this->bank->id);
});

afterEach(fn () => app()->forgetInstance('current_company'));

it('names the payee in an expense row', function () {
    ($this->expenseFor)('Corner Cafe', 2350);

    ($this->register)()->assertSeeInOrder(['Expense', 'Corner Cafe']);
});

it('keeps the operator memo after the payee', function () {
    ($this->expenseFor)('Corner Cafe', 2350, 'team lunch');

    $html = ($this->register)()->html();
    preg_match_all('/data-test="register-memo"[^>]*>(.*?)<\/td>/s', $html, $m);
    $memos = array_map(fn ($c) => trim(html_entity_decode(strip_tags($c))), $m[1]);

    expect(implode(' | ', $memos))->toContain('Corner Cafe — team lunch');
});

it('links the payee to its contact', function () {
    $contact = Contact::factory()->create(['display_name' => 'Corner Cafe', 'is_vendor' => true]);
    $expense = ($this->expenseFor)('Corner Cafe', 2350);
    $expense->forceFill(['payee_contact_id' => $contact->id])->save();

    ($this->register)()
        ->assertSeeHtml('data-test="register-payee-link"')
        ->assertSeeHtml(app(ContactLinkResolver::class)->urlFor($contact, $this->company));
});

it('shows the payee as plain text when there is no contact', function () {
    ($this->expenseFor)('Corner Cafe', 2350);

    ($this->register)()->assertSee('Corner Cafe')->assertDontSeeHtml('data-test="register-payee-link"');
});

it('marks uncleared rows Unreconciled and cleared rows Reconciled', function () {
    ($this->expenseFor)('Corner Cafe', 2350);
    ($this->expenseFor)('Hardware Shop', 9900);

    ($this->register)()->assertSee('Unreconciled')->assertDontSeeHtml('data-test="register-cleared-mark"');

    JournalLine::query()->where('account_id', $this->bank->id)->where('credit_cents', 9900)
        ->update(['cleared_at' => CarbonImmutable::parse('2026-03-06')]);

    ($this->register)()->assertSee('Reconciled')->assertSee('Unreconciled')->assertSeeHtml('data-test="register-cleared-mark"');
});
