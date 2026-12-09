<?php

namespace App\Services\Banking\Import;

use App\Enums\StatementLineMatchStatus;
use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\JournalLine;
use App\Services\Banking\AccountCurrencyAmounts;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Fork: matches bank lines that are already waiting on For Review to entries
 * posted after the line arrived (an expense keyed in once the feed line was in).
 *
 * {@see StatementMatcher} only runs when a feed or statement is imported, so a
 * book entry created afterwards was never offered. This reuses its candidate
 * rules — a posted, uncleared, non-voided line on the bank account whose signed
 * amount equals the bank line's — and its date tolerance, but works on lines
 * that are already stored. A matched line leaves For Review and is cleared at
 * the next reconciliation, exactly like one matched at import.
 */
class StatementLineRematcher
{
    /**
     * Book lines this bank line could be, nearest date first.
     *
     * @return list<array{id: int, date: string, days: int, entry_id: int, entry_no: string, memo: ?string}>
     */
    public function candidatesFor(BankStatementLine $line, int $limit = 8): array
    {
        if (! $this->isOpen($line)) {
            return [];
        }

        $available = $this->available($line->account()->firstOrFail());
        $date = CarbonImmutable::parse($line->txn_date);

        $out = [];
        foreach ($available[(int) $line->amount_cents] ?? [] as $candidate) {
            $out[] = [
                'id' => $candidate['id'],
                'date' => $candidate['date']->toDateString(),
                'days' => (int) abs($candidate['date']->diffInDays($date)),
                'entry_id' => $candidate['entry_id'],
                'entry_no' => $candidate['entry_no'],
                'memo' => $candidate['memo'],
            ];
        }

        usort($out, fn ($a, $b) => [$a['days'], $a['id']] <=> [$b['days'], $b['id']]);

        return array_slice($out, 0, $limit);
    }

    /**
     * Match one waiting line to the chosen book line (the user's decision).
     *
     * @throws RuntimeException when the book line is not a valid candidate
     */
    public function match(BankStatementLine $line, int $journalLineId): void
    {
        $valid = collect($this->candidatesFor($line, PHP_INT_MAX))->firstWhere('id', $journalLineId);

        if ($valid === null) {
            throw new RuntimeException(__('That entry can no longer be matched to this transaction.'));
        }

        $this->record($line, $journalLineId, 100, __('Matched to an existing entry.'));
    }

    /**
     * Auto-match the unambiguous cases: for an account and amount, exactly one
     * waiting bank line and exactly one candidate within the date tolerance.
     * Anything murkier is left for the user's Match button.
     *
     * @return int how many lines were matched
     */
    public function autoMatch(?int $accountId = null): int
    {
        $tolerance = (int) config('banking.statement_import.match.date_tolerance_days', 4);

        $lines = BankStatementLine::query()
            ->forReview()
            ->when($accountId !== null, fn ($q) => $q->where('account_id', $accountId))
            ->get();

        $matched = 0;

        foreach ($lines->groupBy('account_id') as $group) {
            $account = Account::query()->find($group->first()->account_id);

            if ($account === null) {
                continue;
            }

            $available = $this->available($account);

            foreach ($group->groupBy('amount_cents') as $amount => $sameAmount) {
                if ($sameAmount->count() !== 1) {
                    continue;
                }

                $line = $sameAmount->first();
                $date = CarbonImmutable::parse($line->txn_date);

                $near = array_values(array_filter(
                    $available[(int) $amount] ?? [],
                    fn (array $c) => abs($c['date']->diffInDays($date)) <= $tolerance,
                ));

                if (count($near) !== 1) {
                    continue;
                }

                $this->record($line, $near[0]['id'], 90, __('Matched automatically to an entry added after the transaction arrived.'));
                $matched++;
            }
        }

        return $matched;
    }

    private function isOpen(BankStatementLine $line): bool
    {
        return in_array($line->match_status, [StatementLineMatchStatus::Unmatched, StatementLineMatchStatus::Suggested], true)
            && $line->created_journal_entry_id === null;
    }

    private function record(BankStatementLine $line, int $journalLineId, int $confidence, string $reason): void
    {
        $line->forceFill([
            'match_status' => StatementLineMatchStatus::Matched->value,
            'matched_journal_line_id' => $journalLineId,
            'match_confidence' => $confidence,
            'match_reason' => $reason,
        ])->save();
    }

    /**
     * Candidate book lines on the account keyed by signed amount, leaving out
     * ones another bank line has already claimed.
     *
     * @return array<int, list<array{id: int, date: CarbonImmutable, entry_id: int, entry_no: string, memo: ?string}>>
     */
    private function available(Account $account): array
    {
        $amounts = AccountCurrencyAmounts::for($account);

        $claimed = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->where('match_status', StatementLineMatchStatus::Matched->value)
            ->whereNotNull('matched_journal_line_id')
            ->pluck('matched_journal_line_id')
            ->all();

        $rows = $amounts->withAmounts(JournalLine::query()
            ->where('account_id', $account->id)
            ->where('is_posted', true)
            ->whereNull('cleared_at')
            ->whereNull('bank_reconciliation_id')
            ->when($claimed !== [], fn ($q) => $q->whereNotIn('id', $claimed))
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->withoutUnsettledVoids()
            ->with('journalEntry:id,entry_no'))
            ->get(['id', 'journal_entry_id', 'entry_date', 'memo', 'debit_cents', 'credit_cents']);

        $byAmount = [];
        foreach ($rows as $row) {
            $signed = $amounts->signedCents($row);

            if ($amounts->foreign && $signed === 0) {
                continue;
            }

            $byAmount[$signed][] = [
                'id' => (int) $row->id,
                'date' => CarbonImmutable::parse($row->entry_date),
                'entry_id' => (int) $row->journal_entry_id,
                'entry_no' => (string) ($row->journalEntry?->entry_no ?? ''),
                'memo' => $row->memo,
            ];
        }

        return $byAmount;
    }
}
