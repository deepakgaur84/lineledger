<?php

use App\Actions\Banking\SaveBankRule;
use App\Enums\BankRuleMatchType;
use App\Livewire\Attributes\RequiresSave;
use App\Livewire\Concerns\HoldsEditLock;
use App\Models\Account;
use App\Models\BankRule;
use App\Models\Company;
use App\Models\Contact;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Bank rules')] class extends Component {
    use HoldsEditLock;

    public Company $company;

    public ?int $editingId = null;

    public string $f_name = '';

    public string $f_match_type = 'contains';

    public string $f_match_pattern = '';

    public ?int $f_action_account_id = null;

    public ?int $f_action_contact_id = null;

    /** Fork: split a matching line across several accounts, each a % of the amount. */
    public bool $f_split = false;

    /** @var list<array{account_id: int|string|null, percent: string}> */
    public array $f_splits = [];

    public string $f_priority = '0';

    public bool $f_is_active = true;

    public function mount(Company $company): void
    {
        $this->company = $company;
    }

    public function openCreate(): void
    {
        $this->releaseEditLock();
        $this->reset(['editingId', 'f_name', 'f_match_type', 'f_match_pattern', 'f_action_account_id', 'f_action_contact_id', 'f_split', 'f_splits', 'f_priority', 'f_is_active']);
        $this->f_match_type = 'contains';
        $this->f_priority = '0';
        $this->f_is_active = true;
        Flux::modal('bank-rule-form')->show();
    }

    public function openEdit(int $id): void
    {
        $r = BankRule::findOrFail($id);

        if (! $this->acquireEditLock($r, reopen: 'openEdit', reopenArgs: [$id])) {
            return;
        }

        $this->editingId = $r->id;
        $this->f_name = $r->name;
        $this->f_match_type = $r->match_type->value;
        $this->f_match_pattern = $r->match_pattern;
        $this->f_action_account_id = $r->action_account_id;
        $this->f_action_contact_id = $r->action_contact_id;
        $this->f_split = count((array) $r->action_splits) >= 2;
        $this->f_splits = $this->f_split
            ? array_map(fn (array $s): array => ['account_id' => (int) $s['account_id'], 'percent' => rtrim(rtrim(number_format((float) $s['percent'], 2, '.', ''), '0'), '.')], array_values((array) $r->action_splits))
            : [];
        $this->f_priority = (string) $r->priority;
        $this->f_is_active = $r->is_active;
        Flux::modal('bank-rule-form')->show();
    }

    public function enableSplit(): void
    {
        $this->f_split = true;

        if (count($this->f_splits) < 2) {
            $this->f_splits = [
                ['account_id' => $this->f_action_account_id, 'percent' => '100'],
                ['account_id' => null, 'percent' => ''],
            ];
        }
    }

    public function disableSplit(): void
    {
        $this->f_split = false;
        $this->f_action_account_id = (int) ($this->f_splits[0]['account_id'] ?? 0) ?: $this->f_action_account_id;
        $this->f_splits = [];
    }

    public function addSplitLine(): void
    {
        $this->f_splits[] = ['account_id' => null, 'percent' => ''];
    }

    public function removeSplitLine(int $index): void
    {
        if (count($this->f_splits) > 2) {
            unset($this->f_splits[$index]);
            $this->f_splits = array_values($this->f_splits);
        }
    }

    #[RequiresSave('editingId')]
    public function save(): void
    {
        if ($this->editingId !== null && ! $this->ensureEditLockForSave(BankRule::class, $this->editingId)) {
            return;
        }

        $validated = $this->validate([
            'f_name' => ['required', 'string', 'max:255'],
            'f_match_type' => ['required', Rule::enum(BankRuleMatchType::class)],
            'f_match_pattern' => ['required', 'string', 'max:255'],
            'f_action_account_id' => [$this->f_split ? 'nullable' : 'required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)],
            'f_splits' => ['array'],
            'f_splits.*.account_id' => [Rule::requiredIf($this->f_split), 'nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->company->id)],
            'f_splits.*.percent' => [Rule::requiredIf($this->f_split), 'nullable', 'numeric', 'between:-1000,1000', 'not_in:0'],
            'f_action_contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $this->company->id)],
            'f_priority' => ['nullable', 'integer', 'min:0'],
            'f_is_active' => ['boolean'],
        ]);

        $splits = [];

        if ($this->f_split) {
            $splits = array_values(array_map(fn (array $s): array => ['account_id' => (int) $s['account_id'], 'percent' => (float) $s['percent']], $validated['f_splits']));

            if (count($splits) < 2 || abs(array_sum(array_column($splits, 'percent')) - 100) > 0.005) {
                $this->addError('f_splits', __('The percentages must add up to 100%.'));

                return;
            }
        }

        $editing = $this->editingId ? BankRule::findOrFail($this->editingId) : null;
        abort_if($editing !== null && $editing->company_id !== $this->company->id, 403);

        app(SaveBankRule::class)->handle([
            'name' => $validated['f_name'],
            'match_type' => $validated['f_match_type'],
            'match_pattern' => $validated['f_match_pattern'],
            'action_account_id' => $splits !== [] ? $splits[0]['account_id'] : $validated['f_action_account_id'],
            'action_splits' => $splits,
            'action_contact_id' => $validated['f_action_contact_id'] ?? null,
            'priority' => (int) ($validated['f_priority'] ?: 0),
            'is_active' => $validated['f_is_active'],
        ], $editing);

        $this->completeEditLockSave();
        Flux::modal('bank-rule-form')->close();
        Flux::toast(variant: 'success', text: __('Bank rule saved.'));
    }

    #[Computed]
    public function rules()
    {
        return BankRule::query()->with('actionAccount', 'actionContact')->orderBy('priority')->orderBy('name')->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, Contact>
     */
    #[Computed]
    public function contactOptions()
    {
        return Contact::query()
            ->where(function ($q) {
                $q->where('is_active', true);
                if ($this->f_action_contact_id) {
                    $q->orWhere('id', $this->f_action_contact_id);
                }
            })
            ->orderByDesc('is_vendor')
            ->orderBy('display_name')
            ->get(['id', 'display_name']);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    #[Computed]
    public function matchTypeOptions(): array
    {
        return array_map(fn (BankRuleMatchType $t) => ['value' => $t->value, 'label' => $t->label()], BankRuleMatchType::cases());
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function accountLabels(): array
    {
        return Account::query()->get(['id', 'code', 'name'])->mapWithKeys(fn (Account $a) => [$a->id => "{$a->code} — {$a->displayName()}"])->all();
    }

    #[Computed]
    public function accountOptions()
    {
        return Account::query()
            ->where(function ($q) {
                $q->where(fn ($inner) => $inner->selectableForItemAccount()->where('is_active', true));
                if ($this->f_action_account_id) {
                    $q->orWhere('id', $this->f_action_account_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Bank rules') }}</flux:heading>
            <flux:subheading>{{ __('Automatically categorize imported bank transactions whose description matches a pattern — and, when a rule names a vendor, record them as expenses to that vendor. “Always do this” on the import screen writes rules here too.') }}</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="openCreate" data-test="new-bank-rule-button">{{ __('New rule') }}</flux:button>
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-4 py-2 text-left">{{ __('Priority') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Name') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('When description') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Categorize to') }}</th>
                    <th class="px-4 py-2 text-left">{{ __('Vendor') }}</th>
                    <th class="px-4 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->rules as $r)
                    <tr data-test="bank-rule-row" class="@if(! $r->is_active) opacity-50 @endif">
                        <td class="px-4 py-2 font-mono">{{ $r->priority }}</td>
                        <td class="px-4 py-2">{{ $r->name }}</td>
                        <td class="px-4 py-2 text-muted-foreground">{{ $r->match_type->label() }} “{{ $r->match_pattern }}”</td>
                        <td class="px-4 py-2 text-muted-foreground" data-test="bank-rule-account-cell">
                            @if (count((array) $r->action_splits) >= 2)
                                @foreach ($r->action_splits as $part)
                                    <div>{{ $this->accountLabels[$part['account_id']] ?? '#'.$part['account_id'] }} · {{ rtrim(rtrim(number_format((float) $part['percent'], 2, '.', ''), '0'), '.') }}%</div>
                                @endforeach
                            @else
                                {{ optional($r->actionAccount)->code }} — {{ optional($r->actionAccount)->name }}
                            @endif
                        </td>
                        <td class="px-4 py-2 text-muted-foreground" data-test="bank-rule-vendor">{{ $r->actionContact?->display_name ?? '—' }}</td>
                        <td class="px-4 py-2 text-right">
                            <flux:button variant="ghost" size="sm" icon="pencil" wire:click="openEdit({{ $r->id }})" />
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ __('No bank rules yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <flux:modal name="bank-rule-form" class="max-w-lg" wire:close="releaseEditLock">
        <form wire:submit="save" class="space-y-6">
            @if ($editLockToken)
                <x-edit-lock.keeper :config="$this->editLockKeeper" :token="$editLockToken" />
            @endif
            <flux:heading size="lg">{{ $editingId ? __('Edit rule') : __('New rule') }}</flux:heading>

            <flux:input wire:model="f_name" :label="__('Rule name')" required data-test="bank-rule-name" />

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:select wire:model="f_match_type" :label="__('Match')" data-test="bank-rule-match-type">
                    @foreach ($this->matchTypeOptions as $opt)
                        <flux:select.option :value="$opt['value']">{{ $opt['label'] }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="f_match_pattern" :label="__('Pattern')" required data-test="bank-rule-pattern" />
            </div>

            @if (! $f_split)
                <flux:select wire:model="f_action_account_id" :label="__('Categorize to account')" required data-test="bank-rule-account">
                    <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                    @foreach ($this->accountOptions as $a)
                        <flux:select.option :value="$a->id">{{ $a->code }} — {{ $a->displayName() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:button size="sm" variant="ghost" icon="plus" wire:click="enableSplit" data-test="bank-rule-split-on">{{ __('Split across several accounts') }}</flux:button>
            @else
                <div class="space-y-2" data-test="bank-rule-splits">
                    <flux:heading size="sm">{{ __('Split across accounts') }}</flux:heading>
                    <flux:text size="sm">{{ __('Each line is a percentage of the bank amount and the lines must add up to 100%. Use a negative percentage for a deduction — e.g. interest paid net of tax: 150% Interest income, −50% Tax withheld.') }}</flux:text>
                    @foreach ($f_splits as $i => $split)
                        <div class="grid grid-cols-12 items-center gap-2" wire:key="rule-split-{{ $i }}">
                            <flux:select wire:model="f_splits.{{ $i }}.account_id" class="col-span-8" data-test="bank-rule-split-account">
                                <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                                @foreach ($this->accountOptions as $a)
                                    <flux:select.option :value="$a->id">{{ $a->code }} — {{ $a->displayName() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                            <flux:input wire:model="f_splits.{{ $i }}.percent" class="col-span-3" inputmode="decimal" placeholder="%" data-test="bank-rule-split-percent" />
                            <div class="col-span-1 text-right">
                                @if (count($f_splits) > 2)
                                    <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeSplitLine({{ $i }})" />
                                @endif
                            </div>
                        </div>
                    @endforeach
                    <flux:error name="f_splits" />
                    <div class="flex items-center justify-between">
                        <flux:button size="sm" variant="ghost" icon="plus" wire:click="addSplitLine">{{ __('Add line') }}</flux:button>
                        <span class="font-mono text-sm {{ abs(collect($f_splits)->sum(fn ($s) => is_numeric($s['percent'] ?? null) ? (float) $s['percent'] : 0) - 100) < 0.005 ? 'text-green-600 dark:text-green-500' : 'text-muted-foreground' }}" data-test="bank-rule-split-total">{{ __('Total :n%', ['n' => rtrim(rtrim(number_format(collect($f_splits)->sum(fn ($s) => is_numeric($s['percent'] ?? null) ? (float) $s['percent'] : 0), 2, '.', ''), '0'), '.')]) }}</span>
                    </div>
                    <flux:button size="sm" variant="ghost" wire:click="disableSplit">{{ __('Use a single account instead') }}</flux:button>
                </div>
            @endif

            <flux:select wire:model="f_action_contact_id" :label="__('Vendor / contact (optional)')" :description="__('Pre-fills the payee on matching lines, so money out is recorded as an expense to this vendor.')" data-test="bank-rule-contact">
                <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                @foreach ($this->contactOptions as $c)
                    <flux:select.option :value="$c->id">{{ $c->display_name }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                <flux:input wire:model="f_priority" type="number" :label="__('Priority')" :description="__('Lower numbers win first.')" />
                <div class="flex items-end"><flux:switch wire:model="f_is_active" :label="__('Active')" /></div>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="filled">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="bank-rule-save-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <x-edit-lock.takeover-modal :pending="$editLockPendingTakeover" />
</section>
