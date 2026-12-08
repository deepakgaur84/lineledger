<?php

namespace App\Livewire\Concerns;

use App\Actions\Contacts\SaveContact;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\BankStatementLine;
use App\Models\Contact;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;

/**
 * Host side of the per-row `<x-statement-contact-combo>` picker used by the
 * import wizard and the For Review feed: search, pick, inline-create and clear
 * a payee for one statement line, persisting the choice on the line's
 * `suggested_contact_id` so a reload (or the commit) sees it.
 *
 * The page supplies how to find a line and what to do once its payee changes
 * (pre-fill the category from the vendor's default, refresh bill offers…).
 */
trait ManagesStatementLineContacts
{
    /** @var array<int, array{id: ?int, query: string, creating: bool, new_name: string}> keyed by line id */
    public array $lineContact = [];

    /** @var array<int, string> per-row helper text (vendor default pre-filled / will be remembered) */
    public array $lineHint = [];

    abstract protected function statementLineForContact(int $lineId): ?BankStatementLine;

    abstract protected function afterLineContactChanged(BankStatementLine $line, ?Contact $contact): void;

    protected function seedLineContact(BankStatementLine $line): void
    {
        $this->lineContact[$line->id] = [
            'id' => $line->suggested_contact_id !== null ? (int) $line->suggested_contact_id : null,
            'query' => '',
            'creating' => false,
            'new_name' => '',
        ];
    }

    /**
     * @return array{id: ?int, query: string, creating: bool, new_name: string}
     */
    public function lineContactState(int $lineId): array
    {
        $state = $this->lineContact[$lineId] ?? [];

        return [
            'id' => isset($state['id']) && $state['id'] !== '' ? (int) $state['id'] : null,
            'query' => (string) ($state['query'] ?? ''),
            'creating' => (bool) ($state['creating'] ?? false),
            'new_name' => (string) ($state['new_name'] ?? ''),
        ];
    }

    /**
     * The payee currently chosen for a line: the picker's state when the row has
     * been touched, else what the pipeline suggested.
     */
    public function lineContactId(BankStatementLine $line): ?int
    {
        if (array_key_exists($line->id, $this->lineContact)) {
            return $this->lineContactState($line->id)['id'];
        }

        return $line->suggested_contact_id !== null ? (int) $line->suggested_contact_id : null;
    }

    /**
     * Search results for a row's picker: active contacts matching the typed
     * text — vendors, then employees (expense-claim reimbursements), for money
     * out; customers first for money in.
     *
     * @return Collection<int, Contact>
     */
    public function lineContactOptions(int $lineId): Collection
    {
        $query = trim($this->lineContactState($lineId)['query']);

        if ($query === '') {
            return collect();
        }

        $line = $this->statementLineForContact($lineId);
        $inflow = $line !== null && $line->isInflow();

        return Contact::query()
            ->where('is_active', true)
            ->where('display_name', 'like', '%'.$query.'%')
            ->when($inflow, fn ($q) => $q->orderByDesc('is_customer'))
            ->unless($inflow, fn ($q) => $q->orderByDesc('is_vendor')->orderByDesc('is_employee'))
            ->orderBy('display_name')
            ->limit(50)
            ->get(['id', 'display_name', 'is_vendor', 'is_employee', 'is_customer']);
    }

    /**
     * Every active contact, once, for the picker to search in the browser — so
     * typing never waits on a server round trip. Renderless: nothing on the
     * page re-draws when this is called.
     *
     * @return list<array{id: int, n: string, v: int, e: int, c: int}>
     */
    #[Renderless]
    public function contactPool(): array
    {
        return Contact::query()
            ->where('is_active', true)
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'is_vendor', 'is_employee', 'is_customer'])
            ->map(fn (Contact $c): array => [
                'id' => (int) $c->id,
                'n' => (string) $c->display_name,
                'v' => (int) (bool) $c->is_vendor,
                'e' => (int) (bool) $c->is_employee,
                'c' => (int) (bool) $c->is_customer,
            ])
            ->values()
            ->all();
    }

    /**
     * display_name for every payee shown on the page, one query.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function contactNames(): array
    {
        $ids = collect($this->lineContact)
            ->map(fn (array $state) => isset($state['id']) && $state['id'] !== '' ? (int) $state['id'] : null)
            ->merge($this->suggestedContactIdsOnPage())
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Contact::query()
            ->whereIn('id', $ids)
            ->pluck('display_name', 'id')
            ->map(fn ($name): string => (string) $name)
            ->all();
    }

    /**
     * Contact ids suggested on lines the page shows but the user has not touched.
     *
     * @return Collection<int, int>
     */
    abstract protected function suggestedContactIdsOnPage(): Collection;

    #[Requires(null, PermissionAction::Modify)]
    public function selectLineContact(int $lineId, int $contactId): void
    {
        $line = $this->statementLineForContact($lineId);
        $contact = Contact::query()->where('is_active', true)->find($contactId);

        if ($line === null || $contact === null) {
            return;
        }

        $this->lineContact[$lineId] = ['id' => (int) $contact->id, 'query' => '', 'creating' => false, 'new_name' => ''];
        $line->forceFill(['suggested_contact_id' => $contact->id])->save();

        unset($this->contactNames);

        $this->afterLineContactChanged($line, $contact);
    }

    public function startNewLineContact(int $lineId, string $name = ''): void
    {
        $state = $this->lineContactState($lineId);
        $name = trim($name) !== '' ? trim($name) : trim($state['query']);

        $this->lineContact[$lineId] = ['id' => null, 'query' => '', 'creating' => true, 'new_name' => $name];
    }

    /**
     * A new contact name typed into a row but never ticked would otherwise be
     * dropped when the row is confirmed. Create it first so the row is recorded
     * against it. Does nothing when no new name is pending.
     */
    #[Requires([Activity::Customers, Activity::Vendors], PermissionAction::Create)]
    public function createPendingLineContact(int $lineId): void
    {
        $state = $this->lineContactState($lineId);

        if ($state['creating'] && $state['id'] === null && trim($state['new_name']) !== '') {
            $this->createLineContact($lineId);
        }
    }

    /** Same, for every row on the page — used before a whole-import commit. */
    #[Requires([Activity::Customers, Activity::Vendors], PermissionAction::Create)]
    public function createAllPendingLineContacts(): void
    {
        foreach (array_keys($this->lineContact) as $lineId) {
            $this->createPendingLineContact((int) $lineId);
        }
    }

    #[Requires(null, PermissionAction::Modify)]
    #[Requires([Activity::Customers, Activity::Vendors], PermissionAction::Create)]
    public function createLineContact(int $lineId): void
    {
        $line = $this->statementLineForContact($lineId);
        $name = trim($this->lineContactState($lineId)['new_name']);

        if ($line === null || $name === '') {
            return;
        }

        $contact = app(SaveContact::class)->handle(
            ['display_name' => $name],
            $line->isInflow() ? 'is_customer' : 'is_vendor',
        );

        // Tell every picker on the page (they cache the list in the browser) that
        // there is a new contact to offer.
        $this->dispatch('contacts-changed');

        $this->selectLineContact($lineId, (int) $contact->id);
    }

    #[Requires(null, PermissionAction::Modify)]
    public function clearLineContact(int $lineId): void
    {
        $line = $this->statementLineForContact($lineId);

        $this->lineContact[$lineId] = ['id' => null, 'query' => '', 'creating' => false, 'new_name' => ''];
        unset($this->lineHint[$lineId], $this->contactNames);

        if ($line !== null) {
            $line->forceFill(['suggested_contact_id' => null, 'suggested_bill_id' => null, 'suggested_bill_allocations' => null])->save();
            $this->afterLineContactChanged($line, null);
        }
    }
}
