<?php

namespace App\Services\Reconciliation;

use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\ReconciliationOutOfBalanceException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalLine;
use App\Services\Banking\AccountCurrencyAmounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Fork: makes For Review do the bank reconciliation, the way Xero does — a bank
 * line is reconciled the moment it is matched or added, with no separate
 * "enter the ending balance and tick everything again" step.
 *
 * It rides on the existing reconciliation: each account keeps one running
 * (in-progress) reconciliation, and {@see self::sync()} ticks into it the
 * bank-side entry of every bank-feed line that has been matched or added.
 * Ticking alone locks nothing; only completing a reconciliation does. "Reconcile
 * up to here" completes it as at the last feed line before the first one still
 * waiting, taking that line's running balance as the statement ending balance.
 * Book entries the bank will never show (opening balances, history) are ticked
 * by hand with {@see self::mark()} ("Mark as reconciled").
 */
final class FeedReconciliation
{
    private const DONE = [StatementLineMatchStatus::Matched->value, StatementLineMatchStatus::Created->value];

    private const WAITING = [StatementLineMatchStatus::Unmatched->value, StatementLineMatchStatus::Suggested->value];

    public function __construct(private readonly BankReconciliationService $reconciliations) {}

    /**
     * Ids of accounts that receive a bank feed (have feed lines).
     *
     * @return list<int>
     */
    public function feedAccountIds(): array
    {
        return BankStatementLine::query()
            ->whereHas('import', fn ($q) => $q->whereNotNull('bank_feed_account_id'))
            ->distinct()
            ->pluck('account_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Tick the bank-side entry of every matched / added feed line into its
     * account's running reconciliation. Idempotent.
     *
     * @return int how many book lines were newly ticked
     */
    public function sync(Company $company, ?int $accountId = null): int
    {
        $rows = $this->doneBookLines($company, $accountId)->whereNull('x.bank_reconciliation_id')->get(['x.id', 'x.account_id']);

        $ticked = 0;

        foreach ($rows->groupBy('account_id') as $account => $group) {
            $account = Account::query()->find($account);

            if ($account === null) {
                continue;
            }

            $rec = $this->running($account);
            $new = $group->pluck('id')->map(fn ($id) => (int) $id)->diff($rec->markedLineIds())->values()->all();

            if ($new === []) {
                continue;
            }

            $eligible = JournalLine::query()
                ->where('account_id', $account->id)
                ->whereIn('id', $new)
                ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
                ->pluck('id')
                ->all();

            if ($eligible !== []) {
                $this->reconciliations->markLines($rec, $eligible);
                $ticked += count($eligible);
            }
        }

        return $ticked;
    }

    /**
     * The account's running reconciliation, opened on first use.
     */
    public function running(Account $account): BankReconciliation
    {
        return BankReconciliation::query()->forAccount($account->id)->inProgress()->first()
            ?? $this->reconciliations->begin($account, now(), 0);
    }

    /**
     * The Xero-style picture for one account: statement balance against the
     * books, and what explains the gap.
     *
     * @return array{
     *     account: Account, statement_cents: ?int, books_cents: int, outstanding_cents: int,
     *     outstanding_count: int, waiting_cents: int, waiting_count: int,
     *     excluded_count: int, difference_cents: ?int, can_reconcile: bool, anchor_date: ?string
     * }
     */
    public function status(Account $account): array
    {
        $amounts = AccountCurrencyAmounts::for($account);
        $rec = BankReconciliation::query()->forAccount($account->id)->inProgress()->first();
        $marked = $rec?->markedLineIds() ?? [];

        $posted = fn () => JournalLine::query()
            ->where('account_id', $account->id)
            ->where('is_posted', true)
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->withoutUnsettledVoids();

        $books = $amounts->sum($posted());
        $outstandingQuery = $posted()->whereNull('bank_reconciliation_id')->when($marked !== [], fn ($q) => $q->whereNotIn('id', $marked));
        $outstanding = $amounts->sum($outstandingQuery);

        $waiting = BankStatementLine::query()->forReview()->where('account_id', $account->id);
        $excluded = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->where('match_status', StatementLineMatchStatus::Ignored->value)
            ->whereNull('created_journal_entry_id');

        $latest = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->whereNotNull('balance_cents')
            ->orderByDesc('txn_date')
            ->orderByDesc('id')
            ->first();

        $anchor = $this->anchor($account);
        $statement = $latest?->balance_cents !== null ? (int) $latest->balance_cents : null;
        $waitingSum = (int) $waiting->sum('amount_cents');

        return [
            'account' => $account,
            'statement_cents' => $statement,
            'books_cents' => $books,
            'outstanding_cents' => $outstanding,
            'outstanding_count' => (clone $outstandingQuery)->count(),
            'waiting_cents' => $waitingSum,
            'waiting_count' => (clone $waiting)->count(),
            'excluded_count' => (clone $excluded)->count(),
            // statement = books − outstanding + waiting. Excluded lines are left out on
            // purpose: they are ones the person chose not to book, usually because the
            // books already hold them under another entry (a transfer, a conversion).
            'difference_cents' => $statement === null ? null : $statement - ($books - $outstanding + $waitingSum),
            'can_reconcile' => $anchor !== null,
            'anchor_date' => $anchor !== null ? $this->day($anchor) : null,
        ];
    }

    /**
     * Complete the running reconciliation as at the last feed line before the
     * first one still waiting (or the newest line when nothing waits).
     *
     * @throws RuntimeException when there is nothing to reconcile or the figures disagree
     */
    public function reconcileUpTo(Account $account): BankReconciliation
    {
        $anchor = $this->anchor($account);

        if ($anchor === null) {
            throw new RuntimeException(__('Nothing to reconcile yet — no bank line with a running balance sits ahead of an unreviewed one.'));
        }

        return DB::transaction(function () use ($account, $anchor): BankReconciliation {
            $this->sync(app('current_company'), $account->id);

            $rec = $this->running($account);
            $after = $this->doneBookLines($account->company, $account->id)
                ->where(fn ($q) => $q->where('x.txn_date', '>', $this->day($anchor))
                    ->orWhere(fn ($w) => $w->where('x.txn_date', $this->day($anchor))->where('x.line_id', '>', $anchor->id)))
                ->pluck('x.id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $rec->forceFill([
                'statement_date' => $this->day($anchor),
                'ending_balance_cents' => (int) $anchor->balance_cents,
                'marked_line_ids' => array_values(array_diff($rec->markedLineIds(), $after)),
            ])->save();

            try {
                return $this->reconciliations->complete($rec, auth()->user());
            } catch (ReconciliationOutOfBalanceException $e) {
                throw new RuntimeException(__('The books and the bank disagree as at :date: :detail Mark any entries the bank will never show (such as an opening balance) as reconciled, or add what is missing.', [
                    'date' => $this->day($anchor),
                    'detail' => $e->getMessage(),
                ]));
            }
        });
    }

    /**
     * "Mark as reconciled": tick a book line the bank will never show.
     */
    public function mark(Account $account, int $journalLineId): void
    {
        $this->reconciliations->markLines($this->running($account), [$journalLineId]);
    }

    /**
     * Posted entries on the account that nothing has reconciled yet, newest first.
     *
     * @return Collection<int, JournalLine>
     */
    public function outstanding(Account $account, int $limit = 100): Collection
    {
        $marked = BankReconciliation::query()->forAccount($account->id)->inProgress()->first()?->markedLineIds() ?? [];

        return JournalLine::query()
            ->where('account_id', $account->id)
            ->where('is_posted', true)
            ->whereNull('bank_reconciliation_id')
            ->when($marked !== [], fn ($q) => $q->whereNotIn('id', $marked))
            ->whereHas('journalEntry', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->withoutUnsettledVoids()
            ->with('journalEntry:id,entry_no')
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    private function day(BankStatementLine $line): string
    {
        return CarbonImmutable::parse($line->txn_date)->toDateString();
    }

    /**
     * The newest feed line with a running balance that sits before every line
     * still waiting for review.
     */
    private function anchor(Account $account): ?BankStatementLine
    {
        $first = BankStatementLine::query()
            ->where('account_id', $account->id)
            ->whereIn('match_status', self::WAITING)
            ->whereNull('created_journal_entry_id')
            ->orderBy('txn_date')
            ->orderBy('id')
            ->first();

        return BankStatementLine::query()
            ->where('account_id', $account->id)
            ->whereIn('match_status', self::DONE)
            ->whereNotNull('balance_cents')
            ->when($first !== null, fn ($q) => $q->where(fn ($w) => $w->where('txn_date', '<', $this->day($first))
                ->orWhere(fn ($x) => $x->where('txn_date', $this->day($first))->where('id', '<', $first->id))))
            ->orderByDesc('txn_date')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Bank-side journal lines of matched / added feed lines (via the line's own
     * link and via the extra entries a split or payment adds), as a query over
     * the columns id, account_id, bank_reconciliation_id, txn_date, line_id.
     */
    private function doneBookLines(Company $company, ?int $accountId): Builder
    {
        $scope = fn ($q) => $q
            ->where('l.company_id', $company->id)
            ->whereIn('l.match_status', self::DONE)
            ->when($accountId !== null, fn ($w) => $w->where('l.account_id', $accountId));

        $direct = DB::table('bank_statement_lines as l')
            ->join('bank_statement_imports as i', 'i.id', '=', 'l.bank_statement_import_id')
            ->join('journal_lines as jl', 'jl.id', '=', 'l.matched_journal_line_id')
            ->whereNotNull('i.bank_feed_account_id')
            ->tap($scope)
            ->select(['jl.id as id', 'jl.account_id as account_id', 'jl.bank_reconciliation_id as bank_reconciliation_id', 'l.txn_date as txn_date', 'l.id as line_id']);

        $extra = DB::table('bank_statement_lines as l')
            ->join('bank_statement_imports as i', 'i.id', '=', 'l.bank_statement_import_id')
            ->join('bank_statement_line_entries as e', 'e.bank_statement_line_id', '=', 'l.id')
            ->join('journal_lines as jl', 'jl.id', '=', 'e.journal_line_id')
            ->whereNotNull('i.bank_feed_account_id')
            ->tap($scope)
            ->select(['jl.id as id', 'jl.account_id as account_id', 'jl.bank_reconciliation_id as bank_reconciliation_id', 'l.txn_date as txn_date', 'l.id as line_id']);

        return DB::query()->fromSub($direct->union($extra), 'x');
    }
}
