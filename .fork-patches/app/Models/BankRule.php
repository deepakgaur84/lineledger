<?php

namespace App\Models;

use App\Concerns\BelongsToCompany;
use App\Enums\BankRuleMatchType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An auto-categorization rule for imported bank statement lines. When a line's
 * description matches the pattern, the rule's account becomes the suggested
 * contra account for adding that line to the ledger — and its contact, when
 * set, the suggested payee (an outflow to a vendor is then recorded as an
 * expense to that vendor).
 *
 * @property BankRuleMatchType $match_type
 * @property list<array{account_id: int, percent: float|int}>|null $action_splits
 */
#[Fillable([
    'company_id', 'name', 'match_type', 'match_pattern', 'action_account_id', 'action_contact_id', 'action_splits', 'is_active', 'priority',
])]
class BankRule extends Model
{
    use BelongsToCompany;

    /**
     * @return BelongsTo<Account, $this>
     */
    public function actionAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'action_account_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function actionContact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'action_contact_id');
    }

    /**
     * Fork: the rule's split of a bank amount, or null when it is a plain
     * single-category rule. Each part is a percentage of the amount's size
     * (percentages may be negative, and sum to 100); the first part absorbs any
     * rounding so the parts add up to the amount exactly. Parts are signed to
     * the amount's direction: a line of 4.36 in splits 150/-50 gives 6.54 and -2.18.
     *
     * @return list<array{account_id: int, amount_cents: int}>|null
     */
    public function splitPartsFor(int $amountCents): ?array
    {
        $splits = $this->action_splits ?? [];

        if (count($splits) < 2) {
            return null;
        }

        $target = abs($amountCents);
        $parts = [];
        $rest = $target;

        foreach (array_slice($splits, 1) as $split) {
            $cents = (int) round($target * ((float) $split['percent']) / 100);
            $parts[] = ['account_id' => (int) $split['account_id'], 'amount_cents' => $cents];
            $rest -= $cents;
        }

        array_unshift($parts, ['account_id' => (int) $splits[0]['account_id'], 'amount_cents' => $rest]);

        return $parts;
    }

    /**
     * Whether this rule's pattern matches the given statement-line description.
     */
    public function matchesDescription(?string $description): bool
    {
        return $this->match_type->matches($description ?? '', (string) $this->match_pattern);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'match_type' => BankRuleMatchType::class,
            'action_splits' => 'array',
            'is_active' => 'boolean',
            'priority' => 'integer',
        ];
    }
}
