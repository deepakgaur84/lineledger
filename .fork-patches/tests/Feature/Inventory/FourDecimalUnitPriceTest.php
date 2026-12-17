<?php

use App\Enums\AccountSubtype;
use App\Enums\BillType;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Item;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Inventory\InventoryCostingFactory;
use App\Services\Inventory\MovementContext;
use App\Services\Posting\BillPoster;
use App\Support\PrecisePrice;
use Livewire\Livewire;

/**
 * Fork: a unit price may have up to four decimals (0.0125), so bills for cheap
 * stock save, and stock is valued at exactly what the bill posts.
 */
it('parses up to four decimals and keeps a sub-cent price exact', function () {
    expect(PrecisePrice::tryParse('0.0125'))->toBe('0.0125')
        ->and(PrecisePrice::tryParse('1,234.5'))->toBe('1234.5000')
        ->and(PrecisePrice::tryParse('1.23456'))->toBeNull()
        ->and(PrecisePrice::toCents('0.0125'))->toBe(1)
        ->and(PrecisePrice::sidecar('0.0125'))->toBe('1.2500')
        ->and(PrecisePrice::sidecar('2.5000'))->toBeNull()
        ->and(PrecisePrice::lineCents('1000', '1.2500'))->toBe(1250)
        ->and(PrecisePrice::display(1, '1.250000'))->toBe('0.0125')
        ->and(PrecisePrice::display(1250, null))->toBe('12.50');
});

describe('a bill for cheap stock', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['costing_method' => 'fifo']);
        $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
        $this->actingAs($this->user);
        app()->instance('current_company', $this->company);

        $this->vendor = Contact::create(['display_name' => 'Bolt Supply', 'is_vendor' => true]);
        $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
        $this->tracked = Item::factory()->tracked()->create([
            'inventory_asset_account_id' => Account::query()->where('subtype', AccountSubtype::Inventory->value)->firstOrFail()->id,
            'cogs_account_id' => Account::query()->where('subtype', AccountSubtype::CostOfGoodsSold->value)->firstOrFail()->id,
        ]);
    });

    afterEach(fn () => app()->forgetInstance('current_company'));

    it('saves from the bill form at 0.0125 a unit', function () {
        $component = Livewire::test('pages::bills.form', ['company' => $this->company])
            ->set('contact_id', $this->vendor->id)
            ->set('bill_no', 'B-4DP')
            ->set('bill_date', '2026-06-10')
            ->set('due_date', '2026-07-10')
            ->set('lines.0.item_id', $this->tracked->id)
            ->set('lines.0.account_id', $this->expense->id)
            ->set('lines.0.quantity', '1000')
            ->set('lines.0.unit_price', '0.0125')
            ->call('saveDraft')
            ->assertHasNoErrors();

        $bill = Bill::query()->where('bill_no', 'B-4DP')->firstOrFail();
        $line = $bill->lines()->firstOrFail();

        expect($line->line_subtotal_cents)->toBe(1250)
            ->and($line->unit_price_cents)->toBe(1)
            ->and((float) $line->unit_price_cents_precise)->toBe(1.25)
            ->and($bill->total_cents)->toBe(1250);

        // And the price comes back as typed when the bill is reopened.
        $reopened = Livewire::test('pages::bills.form', ['company' => $this->company, 'bill' => $bill]);
        expect($reopened->get('lines.0.unit_price'))->toBe('0.0125');
    });

    it('rejects a price with more than four decimals', function () {
        Livewire::test('pages::bills.form', ['company' => $this->company])
            ->set('contact_id', $this->vendor->id)
            ->set('bill_no', 'B-5DP')
            ->set('bill_date', '2026-06-10')
            ->set('due_date', '2026-07-10')
            ->set('lines.0.account_id', $this->expense->id)
            ->set('lines.0.quantity', '1')
            ->set('lines.0.unit_price', '0.12345')
            ->call('saveDraft')
            ->assertHasErrors('lines.0.unit_price');
    });

    it('values the stock at exactly what the bill posts', function () {
        $bill = Bill::create([
            'contact_id' => $this->vendor->id,
            'bill_type' => BillType::Vendor,
            'bill_no' => 'B-STOCK',
            'bill_date' => '2026-06-10',
            'due_date' => '2026-07-10',
        ]);
        $bill->lines()->create([
            'item_id' => $this->tracked->id,
            'account_id' => $this->expense->id,
            'description' => 'bolts',
            'quantity' => '1000',
            'unit_price_cents' => 1,
            'unit_price_cents_precise' => '1.250000',
            'line_subtotal_cents' => 1250,
            'line_tax_cents' => 0,
            'line_total_cents' => 1250,
            'line_order' => 0,
        ]);

        app(BillPoster::class)->post($bill->fresh('lines.item'));

        $movement = StockMovement::query()->where('item_id', $this->tracked->id)->firstOrFail();
        $layer = StockLayer::query()->where('item_id', $this->tracked->id)->firstOrFail();

        expect($movement->total_cost_cents)->toBe(1250)
            ->and((float) $movement->unit_cost_cents_precise)->toBe(1.25)
            ->and((float) $layer->unit_cost_cents_precise)->toBe(1.25);

        // Issuing 400 of the 1000 costs 400 × 0.0125 = 5.00, not 400 × 0.01 = 4.00.
        $issue = app(InventoryCostingFactory::class)->for($this->company)
            ->recordIssue($this->tracked->refresh(), '400', MovementContext::for(now(), 'test', 1, null, null, 'issue'));

        expect($issue['cost_cents'])->toBe(500);
    });
});
