<?php

use App\Actions\Contacts\SaveContact;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Enums\ExpenseStatus;
use App\Exceptions\Posting\PeriodLockedException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Expense;
use App\Models\TaxCode;
use App\Rules\MoneyString;
use App\Services\AttachmentService;
use App\Services\Classification\CategorySuggester;
use App\Services\Inbox\OCR\Contracts\ReceiptIntelligence;
use App\Services\Inbox\OCR\ReceiptTaxMapper;
use App\Services\Posting\ExpensePoster;
use App\Support\Banking\LastBankAccount;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Fork: phone-friendly expense capture (see README-FORK-PATCHES §30).
 *
 * One receipt, one line: the amount is what was paid (tax included) and is split
 * into net + tax by SaveExpense, exactly as for any other expense. The optional
 * AI reader is the same receipt reader the Inbox uses, behind the same two gates
 * (the operator's key and the company's "read receipts" switch); its result only
 * pre-fills the form for the person to check. Nothing is saved until they choose
 * Save as draft or Post.
 */
new #[Title('Capture expense')] class extends Component
{
    use WithFileUploads;

    public Company $company;

    public string $expense_date = '';

    public string $payee_name = '';

    /** What was paid, tax included. */
    public string $amount = '';

    public ?int $account_id = null;

    public ?int $tax_code_id = null;

    public ?int $payment_account_id = null;

    public string $memo = '';

    public bool $useAi = false;

    /** @var mixed */
    public $photo = null;

    public string $aiNotice = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->expense_date = $company->currentDateTime()->toDateString();

        $fallback = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->first();
        $this->payment_account_id = LastBankAccount::recall($company, $this->paymentAccounts) ?? $fallback?->id;
        $this->useAi = $this->aiAvailable;
    }

    /**
     * The reader is offered only when it can actually run for this company.
     */
    #[Computed]
    public function aiAvailable(): bool
    {
        return app(ReceiptIntelligence::class)->isEnabled()
            && (bool) data_get($this->company->settings, 'inbox.ocr_enabled', false);
    }

    public function updatedPhoto(): void
    {
        $this->aiNotice = '';

        if ($this->photo === null) {
            return;
        }

        $this->validate(['photo' => $this->photoRules()]);

        if ($this->useAi && $this->aiAvailable) {
            $this->readReceipt();
        }
    }

    public function updatedUseAi(): void
    {
        if ($this->useAi && $this->photo !== null && $this->aiAvailable) {
            $this->readReceipt();
        }
    }

    public function updatedPaymentAccountId(): void
    {
        LastBankAccount::remember($this->company, $this->payment_account_id);
    }

    /**
     * @return array<int, mixed>
     */
    private function photoRules(): array
    {
        return ['nullable', ...AttachmentService::uploadRules('photo')['photo.*']];
    }

    /**
     * Run the receipt reader on the attached photo and pre-fill what it found.
     * A field the person already typed is left alone.
     */
    public function readReceipt(): void
    {
        $this->aiNotice = '';

        if ($this->photo === null || ! $this->aiAvailable) {
            return;
        }

        $intelligence = app(ReceiptIntelligence::class);
        $extracted = $intelligence->extract($this->photo->getRealPath(), (string) ($this->photo->getMimeType() ?: 'image/jpeg'));

        if ($extracted === null) {
            $this->aiNotice = $intelligence->lastError() !== null
                ? __('The receipt reader could not be reached. Fill the details in by hand.')
                : __('Nothing could be read from this photo. Fill the details in by hand.');

            return;
        }

        $extracted = app(ReceiptTaxMapper::class)->map($extracted);

        $vendor = trim((string) ($extracted['vendor'] ?? ''));

        if ($vendor !== '' && $this->payee_name === '') {
            $this->payee_name = $vendor;
        }

        $date = $extracted['date'] ?? null;

        if (is_string($date) && $date !== '') {
            try {
                $this->expense_date = CarbonImmutable::parse($date)->toDateString();
            } catch (Throwable) {
                // keep today's date
            }
        }

        $cents = isset($extracted['amount_cents']) ? (int) $extracted['amount_cents'] : 0;

        if ($cents > 0 && ($this->amount === '' || (float) $this->amount === 0.0)) {
            $this->amount = Money::fromCents($cents)->toDecimalString();
        }

        $currency = strtoupper((string) ($extracted['currency'] ?? ''));

        if ($currency !== '' && $currency !== strtoupper((string) $this->company->currency_code)) {
            $this->aiNotice = __('This receipt looks like it is in :currency, not your base currency. Check the amount.', ['currency' => $currency]);
        }

        foreach ((array) ($extracted['taxes'] ?? []) as $tax) {
            if (is_array($tax) && ! empty($tax['tax_code_id'])) {
                $this->tax_code_id ??= (int) $tax['tax_code_id'];
                break;
            }
        }

        if ($this->account_id === null) {
            $suggestion = app(CategorySuggester::class)->suggest(
                (int) $this->company->id,
                $this->matchVendor($this->payee_name)?->id,
                $this->payee_name !== '' ? $this->payee_name : null,
            );

            $this->account_id = $suggestion?->accountId;
        }

        if ($this->aiNotice === '') {
            $this->aiNotice = __('Read from the receipt — please check before saving.');
        }
    }

    private function matchVendor(string $name): ?Contact
    {
        $name = trim($name);

        if ($name === '') {
            return null;
        }

        return Contact::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(display_name) = ?', [mb_strtolower($name)])
            ->orderByDesc('is_vendor')
            ->orderBy('id')
            ->first();
    }

    public function saveDraft(): void
    {
        $expense = $this->persist();

        if ($expense === null) {
            return;
        }

        Flux::toast(variant: 'success', text: __('Draft saved.'));
        $this->redirectRoute('capture', navigate: true);
    }

    public function postExpense(ExpensePoster $poster): void
    {
        $expense = $this->persist();

        if ($expense === null) {
            return;
        }

        try {
            $poster->post($expense);
        } catch (PeriodLockedException|RuntimeException $e) {
            // The draft stays, so nothing typed is lost; it can be posted from the full form.
            Flux::toast(variant: 'warning', text: $e->getMessage().' '.__('Saved as a draft instead.'));
            $this->redirectRoute('capture', navigate: true);

            return;
        }

        Flux::toast(variant: 'success', text: __('Expense posted.'));
        $this->redirectRoute('capture', navigate: true);
    }

    public function removePhoto(): void
    {
        $this->reset(['photo', 'aiNotice']);
    }

    private function persist(): ?Expense
    {
        $companyId = $this->company->id;

        $this->validate([
            'payment_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId), function (string $attribute, mixed $value, \Closure $fail) {
                if (! Account::query()->expensePaymentSources()->whereKey($value)->exists()) {
                    $fail(__('Choose a bank or credit-card account, or one switched on with Use to pay expenses.'));
                }
            }],
            'expense_date' => ['required', 'date'],
            'payee_name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'string', new MoneyString],
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $companyId)],
            'tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $companyId)],
            'memo' => ['nullable', 'string', 'max:1000'],
            'photo' => $this->photoRules(),
        ], [
            'payee_name.required' => __('Who was paid?'),
            'account_id.required' => __('Choose a category.'),
        ]);

        $cents = Money::fromString($this->amount)->cents;

        if ($cents <= 0) {
            $this->addError('amount', __('Enter the amount paid.'));

            return null;
        }

        $expense = DB::transaction(function () use ($cents): Expense {
            // A name that is not in the contacts yet becomes a new supplier.
            $name = trim($this->payee_name);
            $contact = $this->matchVendor($name)
                ?? app(SaveContact::class)->handle(['display_name' => $name], 'is_vendor');

            return app(SaveExpense::class)->handle([
                'payment_account_id' => $this->payment_account_id,
                'expense_date' => $this->expense_date,
                'payee_contact_id' => $contact->id,
                'payee_name' => $name,
                'memo' => $this->memo !== '' ? $this->memo : null,
                'lines' => [[
                    'account_id' => $this->account_id,
                    'description' => null,
                    'amount_cents' => $cents,
                    'tax_code_id' => $this->tax_code_id,
                    'amount_includes_tax' => true,
                ]],
            ]);
        });

        if ($this->photo !== null) {
            app(AttachmentService::class)->upload($expense, [$this->photo], Auth::id());
        }

        return $expense;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Account>
     */
    #[Computed]
    public function paymentAccounts()
    {
        return Account::query()->expensePaymentSources()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
    }

    /**
     * @return \Illuminate\Support\Collection<int, Account>
     */
    #[Computed]
    public function categoryOptions()
    {
        return Account::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']);
    }

    #[Computed]
    public function taxCodeOptions()
    {
        return TaxCode::query()->offeredForPurchases()->orderBy('code')->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, string>
     */
    #[Computed]
    public function payeeSuggestions()
    {
        return Contact::query()->where('is_active', true)->orderByDesc('is_vendor')->orderBy('display_name')->limit(300)->pluck('display_name');
    }

    /**
     * @return \Illuminate\Support\Collection<int, Expense>
     */
    #[Computed]
    public function recentExpenses()
    {
        return Expense::query()->whereIn('status', [ExpenseStatus::Draft->value, ExpenseStatus::Posted->value])
            ->orderByDesc('id')->limit(8)->get();
    }
}; ?>

<section class="mx-auto w-full max-w-lg space-y-5 p-4">
    <div>
        <flux:heading size="xl" level="1">{{ __('Capture expense') }}</flux:heading>
        <flux:subheading>{{ $company->brandDisplayName() }}</flux:subheading>
    </div>

    <form wire:submit.prevent class="space-y-4" data-test="capture-form">
        <div x-data class="space-y-2">
            <input type="file" x-ref="photoInput" wire:model="photo" accept="image/*,application/pdf" class="hidden" data-test="capture-photo" />

            <div class="flex items-center gap-2">
                <flux:button type="button" icon="camera" x-on:click="$refs.photoInput.click()" data-test="capture-photo-button">
                    {{ $photo === null ? __('Add receipt photo') : __('Change photo') }}
                </flux:button>

                @if ($photo !== null)
                    <flux:button type="button" variant="ghost" icon="x-mark" wire:click="removePhoto" data-test="capture-photo-remove">{{ __('Remove') }}</flux:button>
                @endif
            </div>

            @if ($photo !== null)
                <flux:text class="truncate text-sm" data-test="capture-photo-name">{{ $photo->getClientOriginalName() }}</flux:text>
            @endif

            <flux:error name="photo" />
            <div wire:loading wire:target="photo,readReceipt" class="text-sm text-muted-foreground">{{ __('Reading receipt…') }}</div>
        </div>

        @if ($this->aiAvailable)
            <flux:switch wire:model.live="useAi" :label="__('Read receipt with AI')" data-test="capture-use-ai" />
        @endif

        @if ($aiNotice !== '')
            <flux:callout icon="sparkles" data-test="capture-ai-notice">{{ $aiNotice }}</flux:callout>
        @endif

        <flux:field>
            <flux:label>{{ __('Paid to') }}</flux:label>
            <flux:input wire:model="payee_name" list="capture-payees" autocomplete="off" data-test="capture-payee" />
            <datalist id="capture-payees">
                @foreach ($this->payeeSuggestions as $name)
                    <option value="{{ $name }}"></option>
                @endforeach
            </datalist>
            <flux:error name="payee_name" />
        </flux:field>

        <div class="grid grid-cols-2 gap-3">
            <flux:field>
                <flux:label>{{ __('Date') }}</flux:label>
                <flux:input type="date" wire:model="expense_date" data-test="capture-date" />
                <flux:error name="expense_date" />
            </flux:field>
            <flux:field>
                <flux:label>{{ __('Amount paid (tax incl.)') }}</flux:label>
                <flux:input wire:model="amount" inputmode="decimal" placeholder="0.00" data-test="capture-amount" />
                <flux:error name="amount" />
            </flux:field>
        </div>

        <flux:field>
            <flux:label>{{ __('Category') }}</flux:label>
            <flux:select wire:model="account_id" data-test="capture-category">
                <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                @foreach ($this->categoryOptions as $account)
                    <flux:select.option value="{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="account_id" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Tax') }}</flux:label>
            <flux:select wire:model="tax_code_id" data-test="capture-tax">
                <flux:select.option value="">{{ __('No tax') }}</flux:select.option>
                @foreach ($this->taxCodeOptions as $code)
                    <flux:select.option value="{{ $code->id }}">{{ $code->code }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="tax_code_id" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Paid from') }}</flux:label>
            <flux:select wire:model.live="payment_account_id" data-test="capture-paid-from">
                @foreach ($this->paymentAccounts as $account)
                    <flux:select.option value="{{ $account->id }}">{{ $account->code }} · {{ $account->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="payment_account_id" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Note') }}</flux:label>
            <flux:input wire:model="memo" data-test="capture-memo" />
        </flux:field>

        <div class="grid grid-cols-2 gap-3">
            <flux:button wire:click="saveDraft" wire:loading.class="opacity-60" variant="ghost" class="border border-border" data-test="capture-save-draft">{{ __('Save as draft') }}</flux:button>
            <flux:button wire:click="postExpense" wire:loading.class="opacity-60" variant="primary" data-test="capture-post">{{ __('Post') }}</flux:button>
        </div>
    </form>

    @if ($this->recentExpenses->isNotEmpty())
        <div class="space-y-2" data-test="capture-recent">
            <flux:heading size="lg">{{ __('Recent') }}</flux:heading>
            @foreach ($this->recentExpenses as $recent)
                <a href="{{ $recent->status === \App\Enums\ExpenseStatus::Draft ? route('expenses.edit', ['company' => $company->slug, 'expense' => $recent->id]) : route('expenses.show', ['company' => $company->slug, 'expense' => $recent->id]) }}"
                    class="flex items-center justify-between rounded-lg border border-border bg-card p-3 text-sm" wire:navigate>
                    <span>{{ $recent->payee_name }} <span class="text-muted-foreground">· {{ $recent->expense_date->toDateString() }}</span></span>
                    <flux:badge size="sm" :color="$recent->status === \App\Enums\ExpenseStatus::Draft ? 'amber' : 'green'">{{ $recent->status === \App\Enums\ExpenseStatus::Draft ? __('Draft') : __('Posted') }}</flux:badge>
                </a>
            @endforeach
        </div>
    @endif

    <flux:link :href="route('expenses.index', ['company' => $company->slug])" wire:navigate class="text-sm">{{ __('All expenses') }}</flux:link>
</section>
