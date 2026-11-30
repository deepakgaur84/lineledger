<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\ExpenseStatus;
use App\Enums\Section;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\User;
use App\Services\Inbox\OCR\Contracts\ReceiptIntelligence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * Fork: phone expense capture (README-FORK-PATCHES §30).
 */
beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->category = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function fakeReceiptReader(?array $result, bool $enabled = true): void
{
    app()->bind(ReceiptIntelligence::class, fn () => new class($result, $enabled) implements ReceiptIntelligence
    {
        public function __construct(private ?array $result, private bool $enabled) {}

        public function isEnabled(): bool
        {
            return $this->enabled;
        }

        public function extract(string $absolutePath, string $mime): ?array
        {
            return $this->result;
        }

        public function lastError(): ?string
        {
            return null;
        }
    });
}

it('saves a captured receipt as a draft expense', function () {
    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('payee_name', 'Corner Cafe')
        ->set('amount', '23.50')
        ->set('account_id', $this->category->id)
        ->call('saveDraft')
        ->assertHasNoErrors()
        ->assertRedirect(route('capture'));

    $expense = Expense::firstOrFail();

    expect($expense->status)->toBe(ExpenseStatus::Draft)
        ->and($expense->payee_name)->toBe('Corner Cafe')
        ->and($expense->amount_cents)->toBe(2350)
        ->and($expense->journal_entry_id)->toBeNull();
});

it('posts a captured receipt', function () {
    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('payee_name', 'Corner Cafe')
        ->set('amount', '23.50')
        ->set('account_id', $this->category->id)
        ->call('postExpense')
        ->assertHasNoErrors()
        ->assertRedirect(route('capture'));

    $expense = Expense::firstOrFail();

    expect($expense->status)->toBe(ExpenseStatus::Posted)
        ->and($expense->journal_entry_id)->not->toBeNull()
        ->and($this->bank->fresh()->balance_cents)->toBe(-2350);
});

it('creates a supplier when the name is not in the contacts yet', function () {
    expect(Contact::where('display_name', 'Brand New Cafe')->exists())->toBeFalse();

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('payee_name', 'Brand New Cafe')
        ->set('amount', '12.00')
        ->set('account_id', $this->category->id)
        ->call('saveDraft')
        ->assertHasNoErrors();

    $contact = Contact::where('display_name', 'Brand New Cafe')->firstOrFail();

    expect($contact->is_vendor)->toBeTrue()
        ->and(Expense::firstOrFail()->payee_contact_id)->toBe($contact->id);
});

it('reuses an existing supplier instead of creating a duplicate', function () {
    $existing = Contact::factory()->create(['display_name' => 'Corner Cafe', 'is_vendor' => true]);

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('payee_name', 'corner cafe')
        ->set('amount', '12.00')
        ->set('account_id', $this->category->id)
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(Contact::where('display_name', 'like', 'corner cafe')->count())->toBe(1)
        ->and(Expense::firstOrFail()->payee_contact_id)->toBe($existing->id);
});

it('shows the photo as a button, and lets it be removed', function () {
    Storage::fake('local');

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->assertSeeHtml('data-test="capture-photo-button"')
        ->set('useAi', false)
        ->set('photo', UploadedFile::fake()->image('receipt.jpg'))
        ->assertSee('receipt.jpg')
        ->call('removePhoto')
        ->assertSet('photo', null);
});

it('requires a payee, an amount and a category', function () {
    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->call('saveDraft')
        ->assertHasErrors(['payee_name', 'amount', 'account_id']);

    expect(Expense::count())->toBe(0);
});

it('rejects a zero amount', function () {
    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('payee_name', 'Corner Cafe')
        ->set('amount', '0.00')
        ->set('account_id', $this->category->id)
        ->call('saveDraft')
        ->assertHasErrors(['amount']);

    expect(Expense::count())->toBe(0);
});

it('attaches the receipt photo to the saved expense', function () {
    Storage::fake('local');

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payment_account_id', $this->bank->id)
        ->set('useAi', false)
        ->set('photo', UploadedFile::fake()->image('receipt.jpg'))
        ->set('payee_name', 'Corner Cafe')
        ->set('amount', '10.00')
        ->set('account_id', $this->category->id)
        ->call('saveDraft')
        ->assertHasNoErrors();

    expect(Expense::firstOrFail()->attachments()->count())->toBe(1);
});

it('hides the AI switch when the receipt reader is not available', function () {
    fakeReceiptReader(null, enabled: false);

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->assertDontSee('Read receipt with AI');
});

it('hides the AI switch when the company has not turned on receipt reading', function () {
    fakeReceiptReader(['vendor' => 'X'], enabled: true);

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->assertDontSee('Read receipt with AI');
});

it('pre-fills the form from the AI reader without saving anything', function () {
    Storage::fake('local');
    $this->company->forceFill(['settings' => ['inbox' => ['ocr_enabled' => true]]])->save();
    fakeReceiptReader(['vendor' => 'Bunnings', 'amount_cents' => 4599, 'date' => '2026-11-20', 'currency' => $this->company->currency_code]);

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->assertSee('Read receipt with AI')
        ->set('photo', UploadedFile::fake()->image('receipt.jpg'))
        ->assertSet('payee_name', 'Bunnings')
        ->assertSet('amount', '45.99')
        ->assertSet('expense_date', '2026-11-20');

    expect(Expense::count())->toBe(0);
});

it('does not overwrite what was already typed when the reader runs', function () {
    Storage::fake('local');
    $this->company->forceFill(['settings' => ['inbox' => ['ocr_enabled' => true]]])->save();
    fakeReceiptReader(['vendor' => 'Bunnings', 'amount_cents' => 4599]);

    Livewire::test('pages::expenses.capture', ['company' => $this->company])
        ->set('payee_name', 'My hardware shop')
        ->set('amount', '12.00')
        ->set('photo', UploadedFile::fake()->image('receipt.jpg'))
        ->assertSet('payee_name', 'My hardware shop')
        ->assertSet('amount', '12.00');
});

it('lets the capture page be reached by a role that can use expenses', function () {
    $this->get(route('expenses.capture', ['company' => $this->company->slug]))->assertOk();
});

it('refuses the capture page to a member without the Vendors section', function () {
    $clerk = User::factory()->create();
    $this->company->members()->attach($clerk, [
        'role' => CompanyRole::Custom->value,
        'sections' => [Section::Customers->value],
    ]);

    $this->actingAs($clerk)
        ->get(route('expenses.capture', ['company' => $this->company->slug]))
        ->assertForbidden();
});

it('sends a single eligible organization straight to its capture page', function () {
    $solo = User::factory()->create();
    $solo->companies()->sync([$this->company->id => ['role' => CompanyRole::Owner->value]]);

    Livewire::actingAs($solo)
        ->test('pages::capture.picker')
        ->assertRedirect(route('expenses.capture', ['company' => $this->company->slug]));
});

it('lists only organizations where the person can use expenses', function () {
    $second = Company::factory()->create();
    $second->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);

    $locked = Company::factory()->create(['name' => 'Locked Out Ltd']);
    $locked->members()->attach($this->user, [
        'role' => CompanyRole::Custom->value,
        'sections' => [Section::Customers->value],
    ]);

    $names = Livewire::test('pages::capture.picker')
        ->assertOk()
        ->instance()->companies->map(fn (Company $c) => $c->id)->all();

    expect($names)->toContain($this->company->id, $second->id)
        ->not->toContain($locked->id);
});

it('shows a message when no organization has expenses available to the person', function () {
    $clerk = User::factory()->create();
    $clerk->companies()->sync([$this->company->id => [
        'role' => CompanyRole::Custom->value,
        'sections' => json_encode([Section::Customers->value]),
    ]]);

    Livewire::actingAs($clerk)
        ->test('pages::capture.picker')
        ->assertSee('None of your organizations have expenses switched on for your role.');
});

it('opens the capture page as the home page of the capture hostname', function () {
    config(['capture.host' => 'exp.example.test']);

    $this->get('http://exp.example.test/')
        ->assertRedirectContains('/capture');
});

it('leaves the normal home page alone on other hostnames', function () {
    config(['capture.host' => 'exp.example.test']);

    $this->get('/')->assertRedirectContains('/dashboard');
});
