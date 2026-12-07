<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\RecordRegisterCredit;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Rules\MoneyString;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\DocumentNumberGenerator;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\JournalPoster;
use App\Support\Access\CurrentViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Access\PermissionSet;
use App\Support\Banking\LastBankAccount;
use App\Support\Money;
use App\Support\Preferences\UserPreferences;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Bank register')] class extends Component
{
    use WithPagination;

    /** Sortable columns => the direction a first click sorts in. */
    public const SORT_FIELDS = [
        'date' => 'desc',
        'entry' => 'desc',
        'memo' => 'asc',
        'payment' => 'desc',
        'deposit' => 'desc',
        'cleared' => 'asc',
    ];

    public const PER_PAGE = 50;

    public Company $company;

    #[Url(as: 'sort')]
    public string $sortField = 'date';

    #[Url(as: 'dir')]
    public string $sortDir = 'desc';

    public ?int $account_id = null;

    public string $inlineDate = '';

    public ?int $inlineAccountId = null;

    public string $inlinePayee = '';

    public string $inlineMemo = '';

    public string $inlinePayment = '';

    public string $inlineDeposit = '';

    /** @var list<array{account_id: int|string|null, amount: string, memo: string}> */
    public array $inlineSplitLines = [];

    public bool $inlineSplitExpanded = false;

    public bool $inlineSplitTotalLocked = false;

    public bool $showCleared = true;

    /** The viewer's permissions, resolved once per request (not Livewire state). */
    private ?PermissionSet $viewerPermissions = null;

    public function mount(Company $company): void
    {
        $this->company = $company;

        if (request('account')) {
            // Another organization's account (or a missing one) is a 404.
            $account = $this->companyAccount((int) request('account'));
            abort_if($account === null || ! $this->isRegisterAccount($account), 404);

            $this->account_id = $account->id;
        } else {
            // Reopen on the account this operator last worked in anywhere in
            // Banking; fall back to the lowest-numbered active account.
            $first = Account::query()
                ->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value])
                ->where('is_active', true)
                ->orderBy('code')
                ->first();
            $this->account_id = LastBankAccount::recall($company, $this->bankAccounts) ?? $first?->id;
        }

        LastBankAccount::remember($company, $this->account_id);

        $this->showCleared = (bool) UserPreferences::get($company, 'banking.register.show_cleared', true);
        $this->inlineDate = $company->currentDateTime()->toDateString();
    }

    public function updatedAccountId(): void
    {
        // account_id arrives from the browser: only one of the organization's
        // own accounts is accepted.
        $account = $this->account_id !== null ? $this->companyAccount($this->account_id) : null;
        abort_if($this->account_id !== null && ($account === null || ! $this->isRegisterAccount($account)), 404);

        unset($this->account);
        LastBankAccount::remember($this->company, $this->account_id);
        $this->resetPage();
    }

    public function sortBy(string $field): void
    {
        if (! array_key_exists($field, self::SORT_FIELDS)) {
            return;
        }

        if ($this->sortField === $field) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDir = self::SORT_FIELDS[$field];
        }

        $this->resetPage();
    }

    public function updatedShowCleared(): void
    {
        UserPreferences::put($this->company, 'banking.register.show_cleared', $this->showCleared);
        $this->resetPage();
    }

    /**
     * The register's account, resolved through the organization. journal_lines
     * carry no company_id and JournalLine has no CompanyScope, so every line
     * query keys on this account — never on the raw, client-held account_id.
     */
    #[Computed]
    public function account(): ?Account
    {
        return $this->account_id === null ? null : $this->companyAccount($this->account_id);
    }

    protected function companyAccount(int $id): ?Account
    {
        return Account::query()->whereBelongsTo($this->company)->find($id);
    }

    protected function isRegisterAccount(Account $account): bool
    {
        return ! in_array($account->subtype, [AccountSubtype::AccountsReceivable, AccountSubtype::UndepositedFunds], true)
            && ($account->type === AccountType::Asset
                || in_array($account->subtype, [
                    AccountSubtype::Bank,
                    AccountSubtype::CreditCard,
                    AccountSubtype::CurrentLiability,
                    AccountSubtype::LongTermLiability,
                    AccountSubtype::OtherLiability,
                ], true));
    }

    protected function isJournalRegisterAccount(?Account $account = null): bool
    {
        $account ??= $this->account;

        return $account !== null
            && $this->isRegisterAccount($account)
            && ! in_array($account->subtype, [AccountSubtype::Bank, AccountSubtype::CreditCard], true);
    }

    protected function isLiabilityRegister(?Account $account = null): bool
    {
        $account ??= $this->account;

        return $account !== null && in_array($account->subtype, [
            AccountSubtype::CurrentLiability,
            AccountSubtype::LongTermLiability,
            AccountSubtype::OtherLiability,
        ], true);
    }

    protected function linesQuery()
    {
        return JournalLine::query()
            ->where('account_id', $this->account?->id)
            ->where('is_posted', true);
    }

    /**
     * How the selected account's lines are counted: in its own currency, so a
     * foreign account's register reads like its statement. Null with no account.
     */
    #[Computed]
    public function amounts(): ?AccountCurrencyAmounts
    {
        $account = $this->account_id ? Account::query()->find($this->account_id) : null;

        return $account ? AccountCurrencyAmounts::for($account) : null;
    }

    /**
     * The account's currency when it isn't the home currency — the register's
     * amounts and balances are then in it — else null.
     */
    public function foreignCurrency(): ?string
    {
        return $this->amounts?->foreign ? $this->amounts->currencyCode : null;
    }

    #[Computed]
    public function lines()
    {
        return $this->linesQuery()
            ->with(['contact', 'journalEntry.source', 'journalEntry.lines.account', 'journalEntry.lines.contact'])
            // Hiding cleared rows leaves what is still outstanding, and a
            // voided cheque and its reversal never are: neither reaches the bank.
            ->when(! $this->showCleared, fn ($q) => $q->whereNull('cleared_at')->withoutUnsettledVoids())
            ->when($this->amounts, fn ($q, AccountCurrencyAmounts $amounts) => $amounts->withAmounts($q))
            ->tap(fn ($q) => $this->applySort($q))
            ->paginate(self::PER_PAGE);
    }

    /**
     * Every sort ends on a unique tiebreaker so rows sharing a date or amount
     * keep a stable order from one page load (and page) to the next.
     */
    protected function applySort($query): void
    {
        $field = array_key_exists($this->sortField, self::SORT_FIELDS) ? $this->sortField : 'date';
        $dir = $this->sortDir === 'asc' ? 'asc' : 'desc';

        match ($field) {
            'entry' => $query->orderBy(
                JournalEntry::query()->select('entry_no')->whereColumn('journal_entries.id', 'journal_lines.journal_entry_id'),
                $dir,
            ),
            // A line without its own memo shows (and so sorts by) its entry's memo.
            'memo' => $query->orderByRaw(
                "COALESCE(journal_lines.memo, (SELECT je.memo FROM journal_entries je WHERE je.id = journal_lines.journal_entry_id)) {$dir}"
            ),
            'payment' => $this->orderByAmount($query, 'payments', $dir),
            'deposit' => $this->orderByAmount($query, 'deposits', $dir),
            // asc = outstanding rows first, then cleared.
            'cleared' => $query->orderByRaw("CASE WHEN journal_lines.cleared_at IS NULL THEN 0 ELSE 1 END {$dir}"),
            default => $query->orderBy('journal_lines.entry_date', $dir),
        };

        $tieDir = $field === 'date' || $field === 'entry' ? $dir : 'desc';

        if ($field !== 'date') {
            $query->orderBy('journal_lines.entry_date', $tieDir);
        }

        $query->orderBy('journal_lines.id', $tieDir);
    }

    /**
     * Sort on the Payment or Deposit column: the home column on a
     * home-currency account, the amount in the account's own currency (money
     * out or money in) on a foreign one.
     */
    protected function orderByAmount($query, string $side, string $dir): void
    {
        if (! $this->amounts?->foreign) {
            $paymentUsesDebit = $this->isLiabilityRegister();
            $query->orderBy(
                $side === 'payments'
                    ? 'journal_lines.'.($paymentUsesDebit ? 'debit_cents' : 'credit_cents')
                    : 'journal_lines.'.($paymentUsesDebit ? 'credit_cents' : 'debit_cents'),
                $dir,
            );

            return;
        }

        [$signed, $bindings] = $this->amounts->signedSql();
        if ($this->isLiabilityRegister()) {
            $signed = "-({$signed})";
        }
        $amount = $side === 'payments'
            ? "CASE WHEN {$signed} < 0 THEN -{$signed} ELSE 0 END"
            : "CASE WHEN {$signed} > 0 THEN {$signed} ELSE 0 END";

        $query->orderByRaw("{$amount} {$dir}", [...$bindings, ...$bindings]);
    }

    /**
     * Whether the line's payroll detail is withheld from this viewer
     * (PayrollDetail): a payroll cheque or remittance leg then reads
     * "Payroll", with no link to its entry. Its amount stays.
     */
    public function hidesLine(JournalLine $line): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return PayrollDetail::hidesEntry($line->journalEntry, $this->viewerPermissions);
    }

    /** The line's memo as this viewer may see it. */
    public function lineMemo(JournalLine $line): ?string
    {
        return $this->hidesLine($line) ? PayrollDetail::label() : ($line->memo ?? $line->journalEntry?->memo);
    }

    /** The transaction's payee, or its associated contacts when unnamed. */
    public function linePayee(JournalLine $line): ?string
    {
        if ($this->hidesLine($line)) {
            return PayrollDetail::label();
        }

        $sourcePayee = trim((string) $line->journalEntry?->source?->getAttribute('payee_name'));
        if ($sourcePayee !== '') {
            return $sourcePayee;
        }

        return $line->journalEntry?->lines
            ->map(fn (JournalLine $entryLine) => $entryLine->contact?->display_name)
            ->filter(fn (?string $name) => filled($name))
            ->unique()
            ->implode(', ') ?: null;
    }

    /** The transaction's offset account(s), excluding the register account. */
    public function lineAccounts(JournalLine $line): ?string
    {
        if ($this->hidesLine($line)) {
            return null;
        }

        return $line->journalEntry?->lines
            ->reject(fn (JournalLine $entryLine) => (int) $entryLine->account_id === (int) $line->account_id)
            ->map(fn (JournalLine $entryLine) => $entryLine->account)
            ->filter()
            ->map(fn (Account $account) => trim($account->code.' — '.$account->displayName()))
            ->unique()
            ->implode(', ') ?: null;
    }

    /**
     * The account's balance after each line on the current page, always taken
     * in date order over every posted line — so it stays true whatever the
     * sort, page, or Show cleared setting. In the account's own currency.
     *
     * @return array<int, int> line id => running balance in cents
     */
    #[Computed]
    public function runningBalances(): array
    {
        $ids = $this->lines->pluck('id')->all();

        if ($ids === [] || $this->amounts === null) {
            return [];
        }

        [$signed, $bindings] = $this->amounts->signedSql();
        if ($this->isLiabilityRegister()) {
            $signed = "-({$signed})";
        }

        // Each line's amount first, then the running sum over those, so the
        // window function only ever adds up a plain column.
        $lineAmounts = $this->linesQuery()
            ->select(['journal_lines.id', 'journal_lines.entry_date'])
            ->selectRaw("{$signed} AS amount_cents", $bindings);

        $running = DB::query()
            ->fromSub($lineAmounts, 'rl')
            ->select('rl.id')
            ->selectRaw('SUM(rl.amount_cents) OVER (ORDER BY rl.entry_date, rl.id) AS balance_cents');

        return DB::query()
            ->fromSub($running, 'rb')
            ->whereIn('rb.id', $ids)
            ->pluck('rb.balance_cents', 'rb.id')
            ->map(fn ($cents) => (int) $cents)
            ->all();
    }

    /**
     * Ids of the rows that are one half of a void nobody has cleared, so the
     * register can mark them void rather than as waiting to clear.
     *
     * @return array<int, true>
     */
    #[Computed]
    public function voidLineIds(): array
    {
        return $this->linesQuery()
            ->unsettledVoids()
            ->pluck('id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    #[Computed]
    public function bankAccounts()
    {
        return Account::query()
            ->whereIn('subtype', [AccountSubtype::Bank->value, AccountSubtype::CreditCard->value])
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'subtype']);
    }

    #[Computed]
    public function registerAccounts()
    {
        $accounts = Account::query()
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->where('type', AccountType::Asset->value)
                        ->whereNotIn('subtype', [AccountSubtype::AccountsReceivable->value, AccountSubtype::UndepositedFunds->value]);
                })
                    ->orWhereIn('subtype', [
                        AccountSubtype::CreditCard->value,
                        AccountSubtype::CurrentLiability->value,
                        AccountSubtype::LongTermLiability->value,
                        AccountSubtype::OtherLiability->value,
                    ]);
            })
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'subtype']);

        if ($this->account && ! $accounts->contains('id', $this->account->id)) {
            $accounts->push($this->account);
            $accounts = $accounts->sortBy('code')->values();
        }

        return $accounts;
    }

    /**
     * What has cleared the bank so far, in the account's own currency.
     */
    public function clearedBalanceCents(): int
    {
        $balance = $this->amounts?->sum($this->linesQuery()->whereNotNull('cleared_at')) ?? 0;

        return $this->isLiabilityRegister() ? -$balance : $balance;
    }

    /**
     * Every posted line, in the account's own currency.
     */
    public function ledgerBalanceCents(): int
    {
        $balance = $this->amounts?->sum($this->linesQuery()) ?? 0;

        return $this->isLiabilityRegister() ? -$balance : $balance;
    }

    /**
     * Every posted line in home cents: the account's general-ledger balance.
     * The same as {@see ledgerBalanceCents()} on a home-currency account.
     */
    public function homeLedgerBalanceCents(): int
    {
        $balance = (int) $this->linesQuery()
            ->selectRaw('COALESCE(SUM(debit_cents - credit_cents), 0) AS bal')
            ->value('bal');

        return $this->isLiabilityRegister() ? -$balance : $balance;
    }

    #[Computed]
    public function inlineCategoryAccounts()
    {
        return Account::query()
            ->where('is_active', true)
            ->when($this->account_id !== null, fn ($query) => $query->whereKeyNot($this->account_id))
            ->selectableForItemAccount()
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    public function canCreateInlineCheque(): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return $this->viewerPermissions->allows(Activity::Cheques, PermissionAction::Create);
    }

    public function canCreateInlineDeposit(): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return match ($this->account?->subtype) {
            AccountSubtype::Bank => $this->viewerPermissions->allows(Activity::Deposits, PermissionAction::Create),
            AccountSubtype::CreditCard => $this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create),
            default => $this->isJournalRegisterAccount()
                && $this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create),
        };
    }

    public function canCreateInlinePayment(): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return match ($this->account?->subtype) {
            AccountSubtype::Bank => $this->canCreateInlineCheque(),
            AccountSubtype::CreditCard => $this->viewerPermissions->allows(Activity::Expenses, PermissionAction::Create),
            default => $this->isJournalRegisterAccount()
                && $this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create),
        };
    }

    public function toggleInlineSplit(): void
    {
        abort_unless($this->canCreateInlinePayment() || $this->canCreateInlineDeposit(), 403);

        if (! $this->inlineSplitExpanded && $this->inlineSplitLines === []) {
            $amount = $this->inlinePayment !== '' ? $this->inlinePayment : $this->inlineDeposit;
            $this->inlineSplitTotalLocked = $amount !== '';
            $this->inlineSplitLines = [[
                'account_id' => $this->inlineAccountId,
                'amount' => $amount,
                'memo' => $this->inlineMemo,
            ]];
        }

        $this->inlineSplitExpanded = ! $this->inlineSplitExpanded;
    }

    public function addInlineSplitLine(): void
    {
        $target = $this->inlineSplitTotalLocked ? $this->inlineSplitTargetCents() : null;
        $remainder = $target === null
            ? ''
            : Money::fromCents($target - $this->inlineSplitTotalCents())->toDecimalString();

        $this->inlineSplitLines[] = ['account_id' => null, 'amount' => $remainder, 'memo' => ''];
    }

    public function removeInlineSplitLine(int $index): void
    {
        if (count($this->inlineSplitLines) <= 1 || ! array_key_exists($index, $this->inlineSplitLines)) {
            return;
        }

        unset($this->inlineSplitLines[$index]);
        $this->inlineSplitLines = array_values($this->inlineSplitLines);
        $this->syncInlineSplitTotal();
    }

    public function revertInlineEntry(): void
    {
        $this->inlineDate = $this->company->currentDateTime()->toDateString();
        $this->inlineAccountId = null;
        $this->inlinePayee = '';
        $this->inlineMemo = '';
        $this->inlinePayment = '';
        $this->inlineDeposit = '';
        $this->inlineSplitLines = [];
        $this->inlineSplitExpanded = false;
        $this->inlineSplitTotalLocked = false;
        $this->resetValidation();
    }

    public function useInlineSingleLine(): void
    {
        if (count($this->inlineSplitLines) !== 1 || ($this->inlinePayment === '' && $this->inlineDeposit === '')) {
            return;
        }

        $line = $this->inlineSplitLines[0];
        $accountId = filter_var($line['account_id'] ?? null, FILTER_VALIDATE_INT);
        $this->inlineAccountId = $accountId === false ? null : $accountId;
        $this->inlineMemo = trim((string) ($line['memo'] ?? ''));
        $amount = Money::tryFromString((string) ($line['amount'] ?? ''));

        if ($amount === null) {
            return;
        }

        if ($this->inlinePayment !== '') {
            $this->inlinePayment = $amount->toDecimalString();
        } else {
            $this->inlineDeposit = $amount->toDecimalString();
        }

        $this->inlineSplitLines = [];
        $this->inlineSplitExpanded = false;
        $this->resetValidation(['inlineSplitLines']);
    }

    public function inlineSplitTotalCents(): int
    {
        $total = 0;
        foreach ($this->inlineSplitLines as $line) {
            $amount = Money::tryFromString((string) ($line['amount'] ?? ''));
            if ($amount !== null) {
                $total += $amount->cents;
            }
        }

        return $total;
    }

    public function inlineSplitTargetCents(): ?int
    {
        $amount = $this->inlinePayment !== '' ? $this->inlinePayment : $this->inlineDeposit;

        return Money::tryFromString($amount)?->cents;
    }

    public function updatedInlinePayment(): void
    {
        if ($this->inlineSplitLines !== [] && filled($this->inlinePayment)) {
            $this->inlineDeposit = '';
        }

        $this->inlineSplitTotalLocked = filled($this->inlinePayment);
        $this->syncInlineSplitTotal();
    }

    public function updatedInlineDeposit(): void
    {
        if ($this->inlineSplitLines !== [] && filled($this->inlineDeposit)) {
            $this->inlinePayment = '';
        }

        $this->inlineSplitTotalLocked = filled($this->inlineDeposit);
        $this->syncInlineSplitTotal();
    }

    public function updatedInlineSplitLines(mixed $value, ?string $key = null): void
    {
        $this->syncInlineSplitTotal();
    }

    private function syncInlineSplitTotal(): void
    {
        if ($this->inlineSplitTotalLocked || $this->inlineSplitLines === []) {
            return;
        }

        $hasAmount = collect($this->inlineSplitLines)
            ->contains(fn (array $line): bool => Money::tryFromString((string) ($line['amount'] ?? '')) !== null);
        if (! $hasAmount) {
            return;
        }

        $formatted = Money::fromCents($this->inlineSplitTotalCents())->toDecimalString();
        if ($this->inlinePayment !== '' || $this->canCreateInlinePayment()) {
            $this->inlinePayment = $formatted;
            $this->inlineDeposit = '';
        } elseif ($this->inlineDeposit !== '' || $this->canCreateInlineDeposit()) {
            $this->inlineDeposit = $formatted;
            $this->inlinePayment = '';
        }
    }

    #[Requires([Activity::Cheques, Activity::Deposits, Activity::Expenses, Activity::Journal], PermissionAction::Create)]
    public function saveInlineEntry(
        ChequePoster $chequePoster,
        DepositPoster $depositPoster,
        ExpensePoster $expensePoster,
        RecordRegisterCredit $recordRegisterCredit,
        SaveJournalEntry $saveJournalEntry,
        JournalPoster $journalPoster,
    ): void {
        $hasPayment = filled($this->inlinePayment);
        $hasDeposit = filled($this->inlineDeposit);
        $isCreditCard = $this->account?->subtype === AccountSubtype::CreditCard;

        if ($hasPayment === $hasDeposit) {
            $this->addError('inlineEntry', __('Enter an amount in either :payment or :credit, but not both.', [
                'payment' => $isCreditCard ? __('Charge') : __('Payment'),
                'credit' => $isCreditCard ? __('Credit') : __('Deposit'),
            ]));

            return;
        }

        abort_unless($hasPayment ? $this->canCreateInlinePayment() : $this->canCreateInlineDeposit(), 403);

        $hasSplitLines = $this->inlineSplitLines !== [];
        $categoryAccountRule = Rule::exists('accounts', 'id')
            ->where('company_id', $this->company->id)
            ->where('is_active', true);
        $validated = $this->validate([
            'inlineDate' => ['required', 'date'],
            'inlineAccountId' => $hasSplitLines ? ['nullable', 'integer'] : ['required', 'integer', $categoryAccountRule],
            'inlinePayee' => ['nullable', 'string', 'max:255'],
            'inlineMemo' => ['nullable', 'string'],
            'inlinePayment' => ['nullable', 'string', new MoneyString],
            'inlineDeposit' => ['nullable', 'string', new MoneyString],
            'inlineSplitLines' => $hasSplitLines ? ['required', 'array', 'min:1'] : ['nullable', 'array'],
            'inlineSplitLines.*.account_id' => $hasSplitLines ? ['required', 'integer', $categoryAccountRule] : ['nullable'],
            'inlineSplitLines.*.amount' => $hasSplitLines ? ['required', 'string', new MoneyString] : ['nullable'],
            'inlineSplitLines.*.memo' => ['nullable', 'string'],
        ]);

        $registerAccount = $this->account;
        if (! $registerAccount || ! $registerAccount->is_active || ! $this->isRegisterAccount($registerAccount)) {
            $this->addError('inlineEntry', __('Select an active register account.'));

            return;
        }

        $amount = Money::fromString($hasPayment ? $validated['inlinePayment'] : $validated['inlineDeposit']);
        if ($amount->cents <= 0) {
            $this->addError($hasPayment ? 'inlinePayment' : 'inlineDeposit', __('Enter an amount greater than zero.'));

            return;
        }

        $categoryIds = $hasSplitLines
            ? collect($validated['inlineSplitLines'])->pluck('account_id')->map(fn ($id) => (int) $id)->unique()->all()
            : [(int) $validated['inlineAccountId']];
        $categoryAccounts = Account::query()
            ->where('company_id', $this->company->id)
            ->where('is_active', true)
            ->whereKeyNot($registerAccount->id)
            ->selectableForItemAccount()
            ->whereIn('id', $categoryIds)
            ->get()
            ->keyBy('id');

        if ($categoryAccounts->count() !== count($categoryIds)) {
            $this->addError($hasSplitLines ? 'inlineSplitLines' : 'inlineAccountId', __('Choose active accounts that can be used on transaction lines.'));

            return;
        }

        $sourceLines = [];
        $splitTotalCents = 0;
        if ($hasSplitLines) {
            $fallbackMemo = trim((string) ($validated['inlineMemo'] ?? '')) ?: null;
            foreach ($validated['inlineSplitLines'] as $index => $line) {
                $lineAmount = Money::fromString((string) $line['amount']);
                if ($lineAmount->cents <= 0) {
                    $this->addError("inlineSplitLines.{$index}.amount", __('Enter an amount greater than zero.'));

                    return;
                }

                $lineMemo = trim((string) ($line['memo'] ?? '')) ?: null;
                $splitTotalCents += $lineAmount->cents;
                $sourceLines[] = [
                    'account_id' => (int) $line['account_id'],
                    'amount_cents' => $lineAmount->cents,
                    'description' => $lineMemo ?? $fallbackMemo,
                    'memo' => $lineMemo ?? $fallbackMemo,
                ];
            }
        } else {
            $lineMemo = trim((string) ($validated['inlineMemo'] ?? '')) ?: null;
            $sourceLines[] = [
                'account_id' => (int) $validated['inlineAccountId'],
                'amount_cents' => $amount->cents,
                'description' => $lineMemo,
                'memo' => $lineMemo,
            ];
            $splitTotalCents = $amount->cents;
        }

        if ($splitTotalCents !== $amount->cents) {
            $differenceCents = abs($splitTotalCents - $amount->cents);
            $message = $splitTotalCents < $amount->cents
                ? __('Split amounts are short by :amount.', ['amount' => Money::fromCents($differenceCents)->toDecimalString()])
                : __('Split amounts exceed the transaction amount by :amount.', ['amount' => Money::fromCents($differenceCents)->toDecimalString()]);

            $this->addError('inlineEntry', $message);

            return;
        }

        $isBank = $registerAccount->subtype === AccountSubtype::Bank;
        $isCheque = $hasPayment && $isBank;
        $isExpense = $hasPayment && $isCreditCard;
        $isDeposit = $hasDeposit && $isBank;
        $isCardCredit = $hasDeposit && $isCreditCard;
        $isJournalEntry = $this->isJournalRegisterAccount($registerAccount);
        $memo = trim((string) ($validated['inlineMemo'] ?? '')) ?: null;
        $payee = trim((string) ($validated['inlinePayee'] ?? '')) ?: null;

        try {
            DB::transaction(function () use (
                $isCheque,
                $isExpense,
                $isDeposit,
                $isCardCredit,
                $isJournalEntry,
                $hasPayment,
                $hasDeposit,
                $amount,
                $sourceLines,
                $registerAccount,
                $validated,
                $memo,
                $payee,
                $chequePoster,
                $depositPoster,
                $expensePoster,
                $recordRegisterCredit,
                $saveJournalEntry,
                $journalPoster,
            ): void {
                if ($isCheque) {
                    $cheque = app(SaveCheque::class)->handle([
                        'bank_account_id' => $registerAccount->id,
                        'cheque_no' => app(DocumentNumberGenerator::class)->nextChequeNumber($this->company, $registerAccount->id),
                        'cheque_date' => $validated['inlineDate'],
                        'payee_name' => $payee,
                        'memo' => $memo,
                        'lines' => $sourceLines,
                    ]);

                    $chequePoster->post($cheque);

                    return;
                }

                if ($isExpense) {
                    $expense = app(SaveExpense::class)->handle([
                        'payment_account_id' => $registerAccount->id,
                        'expense_date' => $validated['inlineDate'],
                        'payee_name' => $payee,
                        'memo' => $memo,
                        'lines' => $sourceLines,
                    ]);

                    $expensePoster->post($expense);

                    return;
                }

                if ($isDeposit) {
                    $deposit = app(SaveDeposit::class)->handle([
                        'bank_account_id' => $registerAccount->id,
                        'deposit_date' => $validated['inlineDate'],
                        'memo' => $memo,
                        'lines' => $sourceLines,
                    ]);

                    $depositPoster->post($deposit);

                    return;
                }

                if ($isCardCredit) {
                    $recordRegisterCredit->handle(
                        $registerAccount,
                        $sourceLines,
                        $validated['inlineDate'],
                        $memo,
                    );

                    return;
                }

                if ($isJournalEntry) {
                    $isLiability = $this->isLiabilityRegister($registerAccount);
                    $registerDebit = ($isLiability ? $hasPayment : $hasDeposit) ? $amount->cents : 0;
                    $registerCredit = ($isLiability ? $hasDeposit : $hasPayment) ? $amount->cents : 0;
                    $entryMemo = collect([$payee, $memo])->filter()->implode(' — ');
                    $journalLines = [[
                        'account_id' => $registerAccount->id,
                        'debit_cents' => $registerDebit,
                        'credit_cents' => $registerCredit,
                        'memo' => $memo ?? $payee,
                    ]];

                    foreach ($sourceLines as $sourceLine) {
                        $journalLines[] = [
                            'account_id' => $sourceLine['account_id'],
                            'debit_cents' => $registerCredit > 0 ? $sourceLine['amount_cents'] : 0,
                            'credit_cents' => $registerDebit > 0 ? $sourceLine['amount_cents'] : 0,
                            'memo' => $sourceLine['memo'],
                        ];
                    }

                    $entry = $saveJournalEntry->handle([
                        'entry_date' => $validated['inlineDate'],
                        'memo' => $entryMemo ?: null,
                        'lines' => $journalLines,
                    ]);

                    $journalPoster->post($entry);
                }
            });
        } catch (\RuntimeException $e) {
            $this->addError('inlineEntry', $e->getMessage());
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        LastBankAccount::remember($this->company, $registerAccount->id);
        Flux::toast(variant: 'success', text: match (true) {
            $isCheque => __('Cheque posted.'),
            $isExpense => __('Credit-card charge posted.'),
            $isDeposit => __('Deposit posted.'),
            $isJournalEntry => __('Register entry posted.'),
            default => __('Credit-card credit recorded.'),
        });

        $this->revertInlineEntry();
    }
}; ?>

<section class="w-full">
    @php
        $foreignCurrency = $this->foreignCurrency();
        $amounts = $this->amounts;
        $creditCardRegister = $this->account?->subtype === \App\Enums\AccountSubtype::CreditCard;
        $additionalRegister = $this->account
            && ! in_array($this->account->subtype, [AccountSubtype::AccountsReceivable, AccountSubtype::UndepositedFunds, AccountSubtype::Bank, AccountSubtype::CreditCard], true)
            && ($this->account->type === AccountType::Asset || $this->isLiabilityRegister());
        $liabilityRegister = $this->isLiabilityRegister();
    @endphp

    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ $additionalRegister ? __('Account register') : __('Bank register') }}</flux:heading>
            <flux:subheading>{{ __(':label. Cleared rows are ticked off during reconciliation.', ['label' => $company->jurisdiction->chequeLabel('checkbook')]) }}</flux:subheading>
            @if ($foreignCurrency)
                <flux:text class="mt-1 text-sm" data-test="account-currency-notice">{{ __('Amounts are in :currency, the currency of this account and its statements.', ['currency' => $foreignCurrency]) }}</flux:text>
            @endif
        </div>

        <div class="flex items-end gap-3">
            <flux:select wire:model.live="account_id" :label="__('Account')" class="min-w-[260px]">
                @foreach ($this->registerAccounts as $opt)
                    <flux:select.option :value="$opt->id">{{ $opt->code }} — {{ $opt->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:dropdown align="end">
                <flux:button variant="primary" icon:trailing="chevron-down" data-test="bank-register-actions-menu">{{ __('Actions') }}</flux:button>
                <flux:menu>
                    <flux:menu.item icon="check-circle" :href="route('banking.reconcile', ['company' => $company->slug, 'account' => $account_id])" wire:navigate data-test="reconcile-menu-item">
                        {{ __('Reconcile') }}
                    </flux:menu.item>
                    <flux:menu.item icon="arrow-up-tray" :href="route('banking.import', ['company' => $company->slug])" wire:navigate data-test="import-statement-menu-item">
                        {{ __('Import statement') }}
                    </flux:menu.item>
                    <flux:menu.item icon="funnel" :href="route('banking.rules', ['company' => $company->slug])" wire:navigate data-test="bank-rules-menu-item">
                        {{ __('Bank rules') }}
                    </flux:menu.item>
                </flux:menu>
            </flux:dropdown>
        </div>
    </div>

    <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div class="rounded-lg border border-border p-3">
            <flux:text class="text-muted-foreground">{{ __('Ledger balance') }}</flux:text>
            <div class="text-lg font-mono">{{ number_format($this->ledgerBalanceCents() / 100, 2) }}</div>
            @if ($foreignCurrency)
                <flux:text class="text-xs text-muted-foreground" data-test="home-ledger-balance">{{ __(':amount in the general ledger', ['amount' => number_format($this->homeLedgerBalanceCents() / 100, 2).' '.$company->currency_code]) }}</flux:text>
            @endif
        </div>
        <div class="rounded-lg border border-border p-3">
            <flux:text class="text-muted-foreground">{{ __('Cleared balance') }}</flux:text>
            <div class="text-lg font-mono" data-test="cleared-balance">{{ number_format($this->clearedBalanceCents() / 100, 2) }}</div>
        </div>
    </div>

    <div class="mb-4 flex items-center gap-4">
        <flux:switch wire:model.live="showCleared" :label="__('Show cleared')" />
    </div>

    <div class="overflow-x-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <th class="px-3 py-2 text-left"><x-sort-header field="date" :current-field="$sortField" :current-dir="$sortDir" :label="__('Date')" /></th>
                    <th class="px-3 py-2 text-left"><x-sort-header field="entry" :current-field="$sortField" :current-dir="$sortDir" :label="__('Entry #')" /></th>
                    <th class="px-3 py-2 text-left"><x-sort-header field="memo" :current-field="$sortField" :current-dir="$sortDir" :label="__('Payee')" /></th>
                    <th class="w-32 px-2 py-2 text-right whitespace-nowrap"><x-sort-header field="payment" :current-field="$sortField" :current-dir="$sortDir" :label="$creditCardRegister ? __('Charge') : __('Payment')" align="right" /></th>
                    <th class="px-3 py-2 w-24"><x-sort-header field="cleared" :current-field="$sortField" :current-dir="$sortDir" :label="__('Cleared')" /></th>
                    <th class="w-32 px-2 py-2 text-right whitespace-nowrap"><x-sort-header field="deposit" :current-field="$sortField" :current-dir="$sortDir" :label="$creditCardRegister ? __('Credit') : __('Deposit')" align="right" /></th>
                    <th class="px-3 py-2 text-right">{{ __('Balance') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->lines as $line)
                    @php $isVoid = isset($this->voidLineIds[$line->id]); @endphp
                    <tr data-test="register-row" class="@if ($line->cleared_at) bg-green-50 dark:bg-green-900/10 @elseif ($isVoid) text-muted-foreground @endif">
                        <td class="px-3 py-2 whitespace-nowrap">{{ $line->journalEntry->entry_date->toDateString() }}</td>
                        <td class="px-3 py-2 font-mono">
                            @if ($this->hidesLine($line))
                                {{ $line->journalEntry->entry_no }}
                            @else
                                <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $line->journalEntry->id]) }}" wire:navigate class="underline">{{ $line->journalEntry->entry_no }}</a>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            @if ($this->hidesLine($line))
                                <span class="text-muted-foreground">{{ $this->linePayee($line) }}</span>
                            @else
                                <div class="space-y-1">
                                    <div class="font-medium">{{ $this->linePayee($line) ?? '—' }}</div>
                                    <div class="flex flex-wrap gap-x-3 text-muted-foreground">
                                        @if ($account = $this->lineAccounts($line))
                                            <span>{{ $account }}</span>
                                        @endif
                                        @if ($memo = $this->lineMemo($line))
                                            <span>{{ $memo }}</span>
                                        @endif
                                    </div>
                                </div>
                            @endif
                        </td>
                        @if ($foreignCurrency)
                            <td class="w-32 px-2 py-2 text-right font-mono whitespace-nowrap">
                                @php $paymentSide = $liabilityRegister ? 'deposits' : 'payments'; @endphp
                                @if ($amounts->isOnSide($line, $paymentSide))
                                    @if ($amounts->isMissing($line))
                                        <flux:icon name="exclamation-triangle" variant="micro" class="inline size-4 text-amber-600" title="{{ __('No :currency amount was recorded for this transaction, so it counts as 0.00 here. Its home value is :amount.', ['currency' => $foreignCurrency, 'amount' => number_format(abs((int) $line->debit_cents - (int) $line->credit_cents) / 100, 2).' '.$company->currency_code]) }}" data-test="missing-account-amount" />
                                    @endif
                                    {{ number_format($amounts->sideCents($line, $paymentSide) / 100, 2) }}
                                @endif
                            </td>
                        @else
                            <td class="w-32 px-2 py-2 text-right font-mono">
                                @php $paymentCents = $liabilityRegister ? $line->debit_cents : $line->credit_cents; @endphp
                                {{ $paymentCents > 0 ? number_format($paymentCents / 100, 2) : '' }}
                            </td>
                        @endif
                        <td class="px-3 py-2 text-center">
                            @if ($line->cleared_at)
                                <flux:icon name="check" variant="micro" class="size-4 text-green-600" title="{{ __('Cleared') }}" data-test="register-cleared-mark" />
                            @elseif ($isVoid)
                                <flux:icon name="no-symbol" variant="micro" class="size-4 text-muted-foreground" title="{{ __('Voided — this and its reversal cancel out and never reach the bank') }}" data-test="register-void-mark" />
                            @else
                                <span class="inline-block size-4 rounded border border-border" title="{{ __('Not cleared') }}"></span>
                            @endif
                        </td>
                        @if ($foreignCurrency)
                            <td class="w-32 px-2 py-2 text-right font-mono whitespace-nowrap">
                                @php $depositSide = $liabilityRegister ? 'payments' : 'deposits'; @endphp
                                @if ($amounts->isOnSide($line, $depositSide))
                                    @if ($amounts->isMissing($line))
                                        <flux:icon name="exclamation-triangle" variant="micro" class="inline size-4 text-amber-600" title="{{ __('No :currency amount was recorded for this transaction, so it counts as 0.00 here. Its home value is :amount.', ['currency' => $foreignCurrency, 'amount' => number_format(abs((int) $line->debit_cents - (int) $line->credit_cents) / 100, 2).' '.$company->currency_code]) }}" data-test="missing-account-amount" />
                                    @endif
                                    {{ number_format($amounts->sideCents($line, $depositSide) / 100, 2) }}
                                @endif
                            </td>
                        @else
                            <td class="w-32 px-2 py-2 text-right font-mono">
                                @php $depositCents = $liabilityRegister ? $line->credit_cents : $line->debit_cents; @endphp
                                {{ $depositCents > 0 ? number_format($depositCents / 100, 2) : '' }}
                            </td>
                        @endif
                        <td class="px-3 py-2 text-right font-mono" data-test="register-balance">{{ number_format(($this->runningBalances[$line->id] ?? 0) / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="px-3 py-8 text-center text-muted-foreground">{{ __('No transactions on this account.') }}</td></tr>
                @endforelse
                @if ($this->account
                    && ! in_array($this->account->subtype, [AccountSubtype::AccountsReceivable, AccountSubtype::UndepositedFunds], true)
                    && ($this->account->type === AccountType::Asset
                        || in_array($this->account->subtype, [
                            AccountSubtype::CreditCard,
                            AccountSubtype::CurrentLiability,
                            AccountSubtype::LongTermLiability,
                            AccountSubtype::OtherLiability,
                        ], true))
                    && ($this->canCreateInlinePayment() || $this->canCreateInlineDeposit()))
                    <tr data-test="register-inline-entry" class="bg-muted/30 align-top">
                        <td class="px-2 py-2">
                            <div class="space-y-2">
                                <flux:input type="date" wire:model="inlineDate" aria-label="{{ __('Date') }}" class="h-10 w-full" data-test="inline-entry-date" />
                                <flux:button variant="primary" type="button" wire:click="toggleInlineSplit" class="h-10 w-full" data-test="inline-split-button">
                                    {{ $inlineSplitExpanded ? __('Hide split') : __('Split') }}
                                </flux:button>
                            </div>
                        </td>
                        <td class="px-3 py-2 text-muted-foreground">—</td>
                        <td class="px-2 py-2">
                            <div class="min-w-[480px] space-y-2">
                                @if ($this->canCreateInlinePayment())
                                    <flux:input wire:model="inlinePayee" :placeholder="__('Payee')" aria-label="{{ __('Payee') }}" class="w-full" data-test="inline-entry-payee" />
                                @endif
                                @if ($inlineSplitLines !== [] && $inlineSplitExpanded)
                                    <div class="min-w-[720px] space-y-2" data-test="inline-split-editor">
                                        <div class="grid grid-cols-12 gap-2 text-xs font-medium text-muted-foreground">
                                            <span class="col-span-4">{{ __('Account') }}</span>
                                            <span class="col-span-3">{{ __('Amount') }}</span>
                                            <span class="col-span-4">{{ __('Memo') }}</span>
                                        </div>
                                        @foreach ($inlineSplitLines as $index => $splitLine)
                                            <div class="grid grid-cols-12 items-start gap-2" wire:key="inline-split-line-{{ $index }}" data-test="inline-split-line">
                                                <div class="col-span-4">
                                                    <flux:select wire:model="inlineSplitLines.{{ $index }}.account_id" aria-label="{{ __('Account') }}" data-test="inline-split-account">
                                                        <flux:select.option value="">{{ __('Choose account') }}</flux:select.option>
                                                        @foreach ($this->inlineCategoryAccounts as $categoryAccount)
                                                            <flux:select.option :value="$categoryAccount->id">{{ $categoryAccount->code }} — {{ $categoryAccount->displayName() }}</flux:select.option>
                                                        @endforeach
                                                    </flux:select>
                                                    @error("inlineSplitLines.{$index}.account_id") <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                                                </div>
                                                <div class="col-span-3">
                                                    <flux:input wire:model.live.debounce.300ms="inlineSplitLines.{{ $index }}.amount" inputmode="decimal" placeholder="0.00" aria-label="{{ __('Amount') }}" data-test="inline-split-amount" />
                                                    @error("inlineSplitLines.{$index}.amount") <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                                                </div>
                                                <div class="col-span-4">
                                                    <flux:input wire:model="inlineSplitLines.{{ $index }}.memo" :placeholder="__('Memo')" aria-label="{{ __('Memo') }}" data-test="inline-split-memo" />
                                                </div>
                                                <div class="col-span-1 pt-1 text-right">
                                                    <flux:button size="sm" variant="ghost" icon="trash" wire:click="removeInlineSplitLine({{ $index }})" :disabled="count($inlineSplitLines) === 1" :aria-label="__('Remove split line')" />
                                                </div>
                                            </div>
                                        @endforeach
                                        <div class="flex flex-wrap items-center gap-2 text-sm">
                                            <div class="flex items-center gap-2">
                                                <flux:button size="sm" variant="ghost" icon="plus" wire:click="addInlineSplitLine" data-test="inline-split-add">
                                                    {{ __('Add split line') }}
                                                </flux:button>
                                                @if (count($inlineSplitLines) === 1)
                                                    <flux:button size="sm" variant="ghost" wire:click="useInlineSingleLine" data-test="inline-split-use-single">
                                                        {{ __('Use one account') }}
                                                    </flux:button>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                @elseif ($inlineSplitLines !== [])
                                    <flux:text data-test="inline-split-summary">{{ __('Split details saved') }}</flux:text>
                                @else
                                    <div class="flex gap-2">
                                        <flux:select wire:model="inlineAccountId" aria-label="{{ __('Account') }}" class="min-w-0 flex-1" data-test="inline-entry-account">
                                            <flux:select.option value="">{{ __('Choose account') }}</flux:select.option>
                                            @foreach ($this->inlineCategoryAccounts as $categoryAccount)
                                                <flux:select.option :value="$categoryAccount->id">{{ $categoryAccount->code }} — {{ $categoryAccount->displayName() }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                        <flux:input wire:model="inlineMemo" :placeholder="__('Memo')" aria-label="{{ __('Memo') }}" class="min-w-0 flex-1" data-test="inline-entry-memo" />
                                    </div>
                                @endif
                                @error('inlineAccountId') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                                @error('inlineSplitLines') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                            </div>
                        </td>
                        <td class="w-32 px-2 py-2">
                            @if ($this->canCreateInlinePayment())
                                <flux:input wire:model.live.debounce.300ms="inlinePayment" inputmode="decimal" placeholder="0.00" :aria-label="$creditCardRegister ? __('Charge') : __('Payment')" data-test="inline-entry-payment" />
                            @endif
                        </td>
                        <td class="px-3 py-2 text-center text-muted-foreground">—</td>
                        <td class="w-32 px-2 py-2">
                            @if ($this->canCreateInlineDeposit())
                                <flux:input wire:model.live.debounce.300ms="inlineDeposit" inputmode="decimal" placeholder="0.00" :aria-label="$creditCardRegister ? __('Credit') : __('Deposit')" data-test="inline-entry-deposit" />
                            @endif
                        </td>
                        <td class="px-2 py-2 text-right">
                            <div class="flex justify-end gap-2">
                                <flux:button size="sm" variant="ghost" wire:click="revertInlineEntry" data-test="revert-inline-entry">
                                    {{ __('Revert') }}
                                </flux:button>
                                <flux:button size="sm" wire:click="saveInlineEntry" wire:loading.attr="disabled" wire:target="saveInlineEntry" data-test="save-inline-entry">
                                    {{ __('Record') }}
                                </flux:button>
                            </div>
                            @error('inlineEntry') <flux:text class="mt-1 text-left text-red-600">{{ $message }}</flux:text> @enderror
                            @error('inlineDate') <flux:text class="mt-1 text-left text-red-600">{{ $message }}</flux:text> @enderror
                            @error('inlinePayment') <flux:text class="mt-1 text-left text-red-600">{{ $message }}</flux:text> @enderror
                            @error('inlineDeposit') <flux:text class="mt-1 text-left text-red-600">{{ $message }}</flux:text> @enderror
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="mt-4">{{ $this->lines->links() }}</div>
</section>
