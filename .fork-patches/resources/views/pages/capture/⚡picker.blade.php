<?php

use App\Enums\Section;
use App\Models\Company;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Fork: choose the organization for phone expense capture. Lists only the
 * organizations where the Expenses section is switched on and this person's
 * role can use it; a single match goes straight to the capture page.
 */
new #[Title('Capture expense')] class extends Component
{
    public function mount(): void
    {
        $companies = $this->companies;

        if ($companies->count() === 1) {
            $this->redirectRoute('expenses.capture', ['company' => $companies->first()->slug], navigate: true);
        }
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        $user = Auth::user();

        return $user->companies()->get()
            ->filter(fn (Company $company) => $company->sectionEnabled(Section::Vendors) && $user->canAccessSection($company, Section::Vendors))
            ->sortBy(fn (Company $company) => mb_strtolower($company->brandDisplayName()), SORT_NATURAL)
            ->values();
    }
}; ?>

<section class="mx-auto w-full max-w-lg space-y-4 p-4">
    <flux:heading size="xl" level="1">{{ __('Capture expense') }}</flux:heading>

    @if ($this->companies->isEmpty())
        <flux:text data-test="capture-none">{{ __('None of your organizations have expenses switched on for your role.') }}</flux:text>
    @else
        <flux:subheading>{{ __('Which organization is this for?') }}</flux:subheading>

        <div class="space-y-2">
            @foreach ($this->companies as $company)
                <a href="{{ route('expenses.capture', ['company' => $company->slug]) }}" wire:navigate
                    class="flex items-center justify-between rounded-lg border border-border bg-card p-4 hover:bg-muted" data-test="capture-company">
                    <span class="font-medium">{{ $company->brandDisplayName() }}</span>
                    <flux:icon name="chevron-right" class="size-5 text-muted-foreground" />
                </a>
            @endforeach
        </div>
    @endif
</section>
