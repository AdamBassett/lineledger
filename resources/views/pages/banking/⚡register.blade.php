<?php

use App\Actions\Accounting\SaveAccount;
use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\RecordRegisterCredit;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SaveDeposit;
use App\Actions\Banking\SaveTransfer;
use App\Actions\Contacts\SaveContact;
use App\Actions\Contacts\SaveOtherName;
use App\Actions\Purchasing\SaveExpense;
use App\Enums\AccountSubtype;
use App\Enums\AccountType;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Transfer;
use App\Rules\MoneyString;
use App\Rules\ValidAccountParent;
use App\Services\Banking\AccountCurrencyAmounts;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\DepositPoster;
use App\Services\Posting\ExpensePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Posting\TransferPoster;
use App\Support\Access\CurrentViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Access\PermissionSet;
use App\Support\Access\RouteGate;
use App\Support\Banking\BankLineMemo;
use App\Support\Banking\LastBankAccount;
use App\Support\Money;
use App\Support\Preferences\UserPreferences;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Bank register')] class extends Component
{
    use WithPagination;

    /** Sortable columns => the direction a first click sorts in. */
    public const SORT_FIELDS = [
        'date' => 'asc',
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
    public string $sortDir = 'asc';

    public ?int $account_id = null;

    public string $inlineDate = '';

    public ?int $inlineAccountId = null;

    public string $inlineNewAccountCode = '';

    public string $inlineNewAccountName = '';

    public string $inlineNewAccountSubtype = '';

    public ?int $inlineNewAccountParentId = null;

    public string $inlineNewAccountDescription = '';

    #[Locked]
    public ?int $inlineAccountPickerSplitIndex = null;

    public string $inlinePayee = '';

    public ?int $inlinePayeeContactId = null;

    public string $inlinePayeeQuery = '';

    public bool $inlinePayeeShowAll = false;

    public string $inlinePayeeModalStep = '';

    public string $inlineNewPayeeType = 'vendor';

    public string $inlineNewPayeeDisplayName = '';

    public string $inlineNewPayeeCompanyName = '';

    public string $inlineNewPayeeFirstName = '';

    public string $inlineNewPayeeLastName = '';

    public string $inlineNewPayeeEmail = '';

    public string $inlineNewPayeePhone = '';

    public string $inlineNewPayeeAccountNo = '';

    public string $inlineNewPayeeTaxNumber = '';

    public string $inlineNewPayeeEmployeeId = '';

    public string $inlineNewPayeeJobTitle = '';

    public string $inlineNewPayeeNotes = '';

    public string $inlineMemo = '';

    public string $inlineChequeNo = '';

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
        unset($this->inlineCategoryAccounts, $this->inlinePayeeOptions);
        $this->inlinePayeeShowAll = false;
        $this->dispatch('close-inline-account-combos');
        $this->dispatch('close-inline-payee-options');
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
        if ($this->hidesLine($line)) {
            return PayrollDetail::label();
        }

        $entry = $line->journalEntry;
        $source = $entry?->source;

        if ($source instanceof Cheque && blank($source->cheque_no)) {
            return BankLineMemo::forSource($source);
        }

        return $line->memo ?? $entry?->memo;
    }

    /** Link register entries to their source document when it has a dedicated page. */
    public function lineEntryUrl(JournalLine $line): string
    {
        $entry = $line->journalEntry;
        $source = $entry?->source;

        return match (true) {
            $source instanceof Transfer => route('transfers.show', ['company' => $this->company->slug, 'transfer' => $source->id]),
            $source instanceof Cheque => route('cheques.show', ['company' => $this->company->slug, 'cheque' => $source->id]),
            $source instanceof Deposit => route('deposits.show', ['company' => $this->company->slug, 'deposit' => $source->id]),
            $source instanceof Expense => route('expenses.show', ['company' => $this->company->slug, 'expense' => $source->id]),
            default => route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]),
        };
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

    /**
     * All non-deleted chart accounts, including inactive accounts, grouped by
     * their top-level account category for the inline account-creation guide.
     *
     * @return list<array{type: AccountType, accounts: Collection<int, Account>}>
     */
    #[Computed]
    public function inlineAccountCodeOverview(): array
    {
        $selectedType = AccountSubtype::tryFrom($this->inlineNewAccountSubtype)?->type();
        $types = $selectedType === null ? AccountType::cases() : [$selectedType];
        $accounts = Account::query()
            ->when($selectedType !== null, fn ($query) => $query->where('type', $selectedType->value))
            ->orderBy('code')
            ->get(['code', 'name', 'type', 'is_active']);

        return collect($types)
            ->map(fn (AccountType $type): array => [
                'type' => $type,
                'accounts' => $accounts->filter(fn (Account $account): bool => $account->type === $type)->values(),
            ])
            ->filter(fn (array $group): bool => $group['accounts']->isNotEmpty())
            ->values()
            ->all();
    }

    public function canCreateInlineAccount(): bool
    {
        $permissions = $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return $permissions->allows(Activity::Accounts, PermissionAction::Create);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function inlineNewAccountSubtypeOptions(): array
    {
        $excluded = [
            AccountSubtype::AccountsReceivable,
            AccountSubtype::AccountsPayable,
            AccountSubtype::UndepositedFunds,
        ];
        $selectableTypes = [AccountType::Asset, AccountType::Liability, AccountType::Income, AccountType::Expense];

        return collect(AccountSubtype::cases())
            ->filter(fn (AccountSubtype $subtype): bool => in_array($subtype->type(), $selectableTypes, true)
                && ! in_array($subtype, $excluded, true))
            ->map(fn (AccountSubtype $subtype): array => [
                'value' => $subtype->value,
                'label' => $subtype->type()->label().': '.$subtype->label(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return Collection<int, Account>
     */
    #[Computed]
    public function inlineNewAccountParentOptions(): Collection
    {
        $type = AccountSubtype::tryFrom($this->inlineNewAccountSubtype)?->type();

        return Account::query()
            ->when($type !== null, fn ($query) => $query->where('type', $type->value))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    public function updatedInlineNewAccountSubtype(): void
    {
        $this->inlineNewAccountParentId = null;
        unset($this->inlineNewAccountParentOptions);
    }

    #[Requires(Activity::Accounts, PermissionAction::Create)]
    public function openInlineAccountCreate(?int $splitIndex = null, ?string $search = null): void
    {
        if ($splitIndex !== null && ! array_key_exists($splitIndex, $this->inlineSplitLines)) {
            abort(404);
        }

        $this->inlineAccountPickerSplitIndex = $splitIndex;
        $this->resetInlineNewAccountForm(trim((string) $search));
        $this->resetValidation([
            'inlineNewAccountCode',
            'inlineNewAccountName',
            'inlineNewAccountSubtype',
            'inlineNewAccountParentId',
            'inlineNewAccountDescription',
        ]);

        Flux::modal('register-account-create')->show();
    }

    #[Requires(Activity::Accounts, PermissionAction::Create)]
    public function saveInlineAccount(): void
    {
        $subtypes = array_column($this->inlineNewAccountSubtypeOptions, 'value');
        $uniqueCode = Rule::unique('accounts', 'code')
            ->where('company_id', $this->company->id)
            ->whereNull('deleted_at');

        $validated = $this->validate([
            'inlineNewAccountCode' => ['required', 'string', 'max:20', $uniqueCode],
            'inlineNewAccountName' => ['required', 'string', 'max:255'],
            'inlineNewAccountSubtype' => ['required', 'string', Rule::in($subtypes)],
            'inlineNewAccountParentId' => [
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('company_id', $this->company->id),
                new ValidAccountParent($this->company->id, $this->inlineNewAccountSubtype),
            ],
            'inlineNewAccountDescription' => ['nullable', 'string'],
        ]);

        if ($this->inlineAccountPickerSplitIndex !== null
            && ! array_key_exists($this->inlineAccountPickerSplitIndex, $this->inlineSplitLines)) {
            abort(404);
        }

        $account = app(SaveAccount::class)->handle([
            'code' => $validated['inlineNewAccountCode'],
            'name' => $validated['inlineNewAccountName'],
            'subtype' => $validated['inlineNewAccountSubtype'],
            'parent_id' => $validated['inlineNewAccountParentId'] ?: null,
            'description' => $validated['inlineNewAccountDescription'] ?: null,
            'is_active' => true,
        ]);

        unset($this->inlineCategoryAccounts);

        if ($this->inlineAccountPickerSplitIndex === null) {
            $this->inlineAccountId = $account->id;
        } else {
            $this->inlineSplitLines[$this->inlineAccountPickerSplitIndex]['account_id'] = $account->id;
        }

        $model = $this->inlineAccountPickerSplitIndex === null
            ? 'inlineAccountId'
            : "inlineSplitLines.{$this->inlineAccountPickerSplitIndex}.account_id";
        $this->dispatch('inline-account-selected', model: $model);

        $this->inlineAccountPickerSplitIndex = null;
        $this->resetInlineNewAccountForm();
        Flux::modal('register-account-create')->close();
        Flux::toast(variant: 'success', text: __('Account saved.'));
    }

    private function resetInlineNewAccountForm(string $name = ''): void
    {
        $this->inlineNewAccountCode = '';
        $this->inlineNewAccountName = $name;
        $this->inlineNewAccountSubtype = '';
        $this->inlineNewAccountParentId = null;
        $this->inlineNewAccountDescription = '';
        unset($this->inlineNewAccountParentOptions);
    }

    /**
     * Payable contacts matching the current search text, or the full list when requested.
     *
     * @return Collection<int, Contact>
     */
    #[Computed]
    public function inlinePayeeOptions(): Collection
    {
        $query = trim($this->inlinePayeeQuery);

        if ($query === '' && ! $this->inlinePayeeShowAll) {
            return collect();
        }

        $contacts = $this->payableContactsQuery();

        if (! $this->inlinePayeeShowAll) {
            $contacts->where('display_name', 'like', '%'.$query.'%')->limit(50);
        }

        return $contacts
            ->orderBy('display_name')
            ->get(['id', 'display_name', 'is_customer', 'is_vendor', 'is_employee', 'is_other_name']);
    }

    public function showAllInlinePayees(): void
    {
        $this->inlinePayeeShowAll = true;
        unset($this->inlinePayeeOptions);
    }

    /**
     * Which contact types the current viewer may add from this register.
     *
     * @return array<string, array{label: string, role: 'is_vendor'|'is_customer'|'is_employee'|'is_other_name', activity: Activity, route: string}>
     */
    #[Computed]
    public function inlinePayeeCreationOptions(): array
    {
        $permissions = $this->viewerPermissions ??= CurrentViewer::permissions($this->company);
        $definitions = [
            'vendor' => ['label' => __('Vendor'), 'role' => 'is_vendor', 'activity' => Activity::Vendors, 'route' => 'vendors.index'],
            'customer' => ['label' => __('Customer'), 'role' => 'is_customer', 'activity' => Activity::Customers, 'route' => 'customers.index'],
            'employee' => ['label' => __('Employee'), 'role' => 'is_employee', 'activity' => Activity::Employees, 'route' => 'employees.index'],
            'other' => ['label' => __('Other name'), 'role' => 'is_other_name', 'activity' => Activity::OtherLists, 'route' => 'lists.other-names'],
        ];

        return array_filter($definitions, function (array $definition, string $type) use ($permissions): bool {
            $canCreateType = $permissions->allows($definition['activity'], PermissionAction::Create)
                && RouteGate::reaches($definition['route'], $this->company, Auth::user());

            if ($type === 'other') {
                return $canCreateType || $this->canCreateInlinePayment() || $this->canCreateInlineDeposit();
            }

            return $canCreateType;
        }, ARRAY_FILTER_USE_BOTH);
    }

    public function updatedInlinePayeeQuery(string $value): void
    {
        $this->inlinePayeeShowAll = false;

        if ($this->inlinePayeeContactId !== null
            && mb_strtolower(trim($value)) !== mb_strtolower(trim($this->inlinePayee))) {
            $this->inlinePayeeContactId = null;
            $this->inlinePayee = '';
        }

        $this->resetErrorBag(['inlinePayeeContactId', 'inlinePayeeQuery']);
    }

    public function selectInlinePayee(int $id): void
    {
        $contact = $this->payableContactsQuery()->find($id);

        if ($contact === null) {
            return;
        }

        $this->inlinePayeeContactId = (int) $contact->id;
        $this->inlinePayee = (string) $contact->display_name;
        $this->inlinePayeeQuery = (string) $contact->display_name;
        $this->inlinePayeeShowAll = false;
        $this->inlinePayeeModalStep = '';
        $this->resetErrorBag(['inlinePayeeContactId', 'inlineNewPayeeDisplayName']);
        unset($this->inlinePayeeOptions);
        $this->dispatch('close-inline-payee-options');
    }

    public function checkInlinePayee(?string $value = null): void
    {
        $name = trim($value ?? $this->inlinePayeeQuery);
        $this->inlinePayeeQuery = $name;
        $this->inlinePayeeShowAll = false;

        if ($name === '') {
            $this->inlinePayeeContactId = null;
            $this->inlinePayee = '';

            return;
        }

        $this->resetErrorBag('inlinePayeeQuery');

        if ($this->inlinePayeeContactId !== null) {
            $selected = $this->payableContactsQuery()->find($this->inlinePayeeContactId);

            if ($selected && mb_strtolower(trim($selected->display_name)) === mb_strtolower($name)) {
                $this->inlinePayee = (string) $selected->display_name;

                return;
            }
        }

        $this->inlinePayeeContactId = null;

        $matches = $this->matchingInlinePayees($name);
        if ($matches->count() === 1) {
            $this->selectInlinePayee((int) $matches->first()->id);

            return;
        }

        if ($matches->count() > 1) {
            $this->addError('inlinePayeeQuery', __('More than one payee has this name. Choose one from the search list.'));
            $this->dispatch('focus-inline-register-payee');

            return;
        }

        $this->resetInlineNewPayeeDraft($name);
        $this->inlinePayeeModalStep = 'prompt';
        Flux::modal('inline-register-payee-wizard')->show();
    }

    public function beginInlinePayeeCreation(): void
    {
        $name = trim($this->inlinePayeeQuery);
        if ($name === '') {
            $this->cancelInlinePayeeWizard();

            return;
        }

        $matches = $this->matchingInlinePayees($name);
        if ($matches->count() === 1) {
            $this->selectInlinePayee((int) $matches->first()->id);
            Flux::modal('inline-register-payee-wizard')->close();

            return;
        }

        if ($matches->count() > 1) {
            $this->addError('inlinePayeeQuery', __('More than one payee has this name. Choose one from the search list.'));
            Flux::modal('inline-register-payee-wizard')->close();
            $this->dispatch('focus-inline-register-payee');

            return;
        }

        $options = $this->inlinePayeeCreationOptions;
        if ($options === []) {
            $this->addError('inlinePayeeQuery', __('You do not have permission to add a payee.'));

            return;
        }

        $this->resetInlineNewPayeeDraft($name);
        $this->inlineNewPayeeType = (string) array_key_first($options);
        $this->inlinePayeeModalStep = 'type';
    }

    public function continueInlinePayeeCreation(): void
    {
        if (! array_key_exists($this->inlineNewPayeeType, $this->inlinePayeeCreationOptions)) {
            $this->addError('inlineNewPayeeType', __('Choose a payee type you are allowed to add.'));

            return;
        }

        $this->inlinePayeeModalStep = 'details';
        $this->resetErrorBag();
    }

    public function backInlinePayeeToPrompt(): void
    {
        $this->inlinePayeeModalStep = 'prompt';
        $this->resetErrorBag();
    }

    public function backInlinePayeeToType(): void
    {
        $this->inlinePayeeModalStep = 'type';
        $this->resetErrorBag();
    }

    public function cancelInlinePayeeWizard(): void
    {
        $this->inlinePayeeModalStep = '';
        Flux::modal('inline-register-payee-wizard')->close();
    }

    public function refocusInlinePayee(): void
    {
        $this->dispatch('focus-inline-register-payee');
    }

    public function saveInlinePayee(): void
    {
        $options = $this->inlinePayeeCreationOptions;
        $definition = $options[$this->inlineNewPayeeType] ?? null;

        if ($definition === null) {
            abort(403);
        }

        $rules = [
            'inlineNewPayeeDisplayName' => ['required', 'string', 'max:255'],
            'inlineNewPayeeCompanyName' => ['nullable', 'string', 'max:255'],
            'inlineNewPayeeFirstName' => ['nullable', 'string', 'max:'.($this->inlineNewPayeeType === 'employee' ? 100 : 255)],
            'inlineNewPayeeLastName' => ['nullable', 'string', 'max:'.($this->inlineNewPayeeType === 'employee' ? 100 : 255)],
            'inlineNewPayeeEmail' => ['nullable', 'email', 'max:255'],
            'inlineNewPayeePhone' => ['nullable', 'string', 'max:50'],
            'inlineNewPayeeJobTitle' => ['nullable', 'string', 'max:255'],
        ];

        if ($this->inlineNewPayeeType === 'vendor') {
            $rules['inlineNewPayeeAccountNo'] = ['nullable', 'string', 'max:100'];
            $rules['inlineNewPayeeTaxNumber'] = ['nullable', 'string', 'max:50'];
        } elseif ($this->inlineNewPayeeType === 'customer') {
            $rules['inlineNewPayeeTaxNumber'] = ['nullable', 'string', 'max:50'];
        } elseif ($this->inlineNewPayeeType === 'employee') {
            $rules['inlineNewPayeeEmployeeId'] = ['nullable', 'string', 'max:50'];
        } else {
            $rules['inlineNewPayeeNotes'] = ['nullable', 'string'];
        }

        $validated = $this->validate($rules);
        $name = trim($validated['inlineNewPayeeDisplayName']);

        $matches = $this->matchingInlinePayees($name);
        if ($matches->count() === 1) {
            $this->selectInlinePayee((int) $matches->first()->id);
            Flux::modal('inline-register-payee-wizard')->close();

            return;
        }

        if ($matches->count() > 1) {
            $this->addError('inlineNewPayeeDisplayName', __('More than one payee has this name. Choose one from the search list.'));

            return;
        }

        $data = [
            'display_name' => $name,
            'company_name' => trim($validated['inlineNewPayeeCompanyName'] ?? '') ?: null,
            'first_name' => trim($validated['inlineNewPayeeFirstName'] ?? '') ?: null,
            'last_name' => trim($validated['inlineNewPayeeLastName'] ?? '') ?: null,
            'job_title' => trim($validated['inlineNewPayeeJobTitle'] ?? '') ?: null,
            'email' => trim($validated['inlineNewPayeeEmail'] ?? '') ?: null,
            'phone' => trim($validated['inlineNewPayeePhone'] ?? '') ?: null,
        ];

        if ($this->inlineNewPayeeType === 'other') {
            $contact = app(SaveOtherName::class)->handle([
                'display_name' => $name,
                'notes' => $validated['inlineNewPayeeNotes'] ?? null,
            ]);
        } else {
            if ($this->inlineNewPayeeType === 'vendor') {
                $data['account_no'] = trim($validated['inlineNewPayeeAccountNo'] ?? '') ?: null;
                $data['tax_number'] = trim($validated['inlineNewPayeeTaxNumber'] ?? '') ?: null;
            } elseif ($this->inlineNewPayeeType === 'customer') {
                $data['tax_number'] = trim($validated['inlineNewPayeeTaxNumber'] ?? '') ?: null;
            } elseif ($this->inlineNewPayeeType === 'employee') {
                $data['employee_id'] = trim($validated['inlineNewPayeeEmployeeId'] ?? '') ?: null;
                $data['job_title'] = trim($validated['inlineNewPayeeJobTitle'] ?? '') ?: null;
            }

            $contact = app(SaveContact::class)->handle($data, $definition['role']);
        }

        $this->selectInlinePayee((int) $contact->id);
        Flux::modal('inline-register-payee-wizard')->close();
        Flux::toast(variant: 'success', text: __('Payee added and selected.'));
    }

    /**
     * @return Builder<Contact>
     */
    protected function payableContactsQuery(): Builder
    {
        return Contact::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query
                ->where('is_vendor', true)
                ->orWhere('is_employee', true)
                ->orWhere('is_customer', true)
                ->orWhere('is_other_name', true));
    }

    /**
     * @return Collection<int, Contact>
     */
    protected function matchingInlinePayees(string $name): Collection
    {
        $needle = mb_strtolower(trim($name));

        return $this->payableContactsQuery()
            ->where(fn ($query) => $query->where('display_name', $name)->orWhere('display_name', 'like', $name))
            ->get(['id', 'display_name'])
            ->filter(fn (Contact $contact) => mb_strtolower(trim($contact->display_name)) === $needle)
            ->values();
    }

    protected function resetInlineNewPayeeDraft(string $name): void
    {
        $this->inlineNewPayeeDisplayName = $name;
        $this->inlineNewPayeeCompanyName = '';
        $this->inlineNewPayeeFirstName = '';
        $this->inlineNewPayeeLastName = '';
        $this->inlineNewPayeeEmail = '';
        $this->inlineNewPayeePhone = '';
        $this->inlineNewPayeeAccountNo = '';
        $this->inlineNewPayeeTaxNumber = '';
        $this->inlineNewPayeeEmployeeId = '';
        $this->inlineNewPayeeJobTitle = '';
        $this->inlineNewPayeeNotes = '';
        $this->resetErrorBag();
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
            AccountSubtype::Bank => $this->viewerPermissions->allows(Activity::Deposits, PermissionAction::Create)
                || $this->canCreateInlineTransfer(),
            AccountSubtype::CreditCard => $this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create)
                || $this->canCreateInlineTransfer(),
            default => $this->isJournalRegisterAccount()
                && ($this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create)
                    || $this->canCreateInlineTransfer()),
        };
    }

    public function canCreateInlinePayment(): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return match ($this->account?->subtype) {
            AccountSubtype::Bank => $this->canCreateInlineCheque() || $this->canCreateInlineTransfer(),
            AccountSubtype::CreditCard => $this->viewerPermissions->allows(Activity::Expenses, PermissionAction::Create)
                || $this->canCreateInlineTransfer(),
            default => $this->isJournalRegisterAccount()
                && ($this->viewerPermissions->allows(Activity::Journal, PermissionAction::Create)
                    || $this->canCreateInlineTransfer()),
        };
    }

    public function canCreateInlineTransfer(): bool
    {
        $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        return $this->viewerPermissions->allows(Activity::Transfers, PermissionAction::Create);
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
        $this->inlinePayeeContactId = null;
        $this->inlinePayeeQuery = '';
        $this->inlinePayeeShowAll = false;
        $this->inlinePayeeModalStep = '';
        $this->resetInlineNewPayeeDraft('');
        $this->inlineMemo = '';
        $this->inlineChequeNo = '';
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

    #[Requires([Activity::Cheques, Activity::Deposits, Activity::Expenses, Activity::Journal, Activity::Transfers], PermissionAction::Create)]
    public function saveInlineEntry(
        ChequePoster $chequePoster,
        DepositPoster $depositPoster,
        ExpensePoster $expensePoster,
        RecordRegisterCredit $recordRegisterCredit,
        SaveJournalEntry $saveJournalEntry,
        SaveTransfer $saveTransfer,
        JournalPoster $journalPoster,
        TransferPoster $transferPoster,
    ): void {
        if (trim($this->inlinePayeeQuery) !== '' && $this->inlinePayeeContactId === null) {
            $this->checkInlinePayee($this->inlinePayeeQuery);
            if ($this->inlinePayeeContactId === null) {
                return;
            }
        }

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
            'inlinePayeeContactId' => ['nullable', 'integer'],
            'inlineMemo' => ['nullable', 'string'],
            'inlineChequeNo' => ['nullable', 'string', 'max:40'],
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

        $payeeContactId = $validated['inlinePayeeContactId'] ?? null;
        $payeeContact = $payeeContactId !== null
            ? $this->payableContactsQuery()->find((int) $payeeContactId)
            : null;

        if ($payeeContactId !== null && $payeeContact === null) {
            $this->addError('inlinePayeeContactId', __('Choose an active payee from this organization.'));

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

        $transferCounterpart = count($sourceLines) === 1
            ? $categoryAccounts->get((int) $sourceLines[0]['account_id'])
            : null;
        $isTransfer = $transferCounterpart !== null
            && Account::query()->transferAccounts()->whereKey($registerAccount->id)->exists()
            && Account::query()->transferAccounts()->whereKey($transferCounterpart->id)->exists();

        if ($isTransfer) {
            $registerCurrency = $registerAccount->currency_code ?? $this->company->currency_code;
            $counterpartCurrency = $transferCounterpart->currency_code ?? $this->company->currency_code;
            if ($registerCurrency !== $counterpartCurrency) {
                $this->addError('inlineEntry', __('Cross-currency transfers require separate amounts. Use the Transfers form.'));

                return;
            }
        }

        $isBank = $registerAccount->subtype === AccountSubtype::Bank;
        $isCheque = $hasPayment && $isBank && ! $isTransfer;
        $isExpense = $hasPayment && $isCreditCard;
        $isDeposit = $hasDeposit && $isBank && ! $isTransfer;
        $isCardCredit = $hasDeposit && $isCreditCard;
        $isJournalEntry = $this->isJournalRegisterAccount($registerAccount);
        $memo = trim((string) ($validated['inlineMemo'] ?? '')) ?: null;
        $payee = $payeeContact?->display_name;
        $payeeContactId = $payeeContact?->id;
        $viewerPermissions = $this->viewerPermissions ??= CurrentViewer::permissions($this->company);

        if ($isTransfer) {
            abort_unless($this->canCreateInlineTransfer(), 403);
        } elseif ($isCheque) {
            abort_unless($this->canCreateInlineCheque(), 403);
            if ($payee === null) {
                $this->addError('inlinePayeeQuery', __('Choose a payee, or select an account enabled for transfers.'));

                return;
            }
        } elseif ($isExpense) {
            abort_unless($viewerPermissions->allows(Activity::Expenses, PermissionAction::Create), 403);
            if ($payee === null) {
                $this->addError('inlinePayeeQuery', __('Choose a payee for this expense.'));

                return;
            }
        } elseif ($isDeposit) {
            abort_unless($viewerPermissions->allows(Activity::Deposits, PermissionAction::Create), 403);
        } elseif ($isCardCredit || $isJournalEntry) {
            abort_unless($viewerPermissions->allows(Activity::Journal, PermissionAction::Create), 403);
        }

        try {
            DB::transaction(function () use (
                $isTransfer,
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
                $payeeContactId,
                $chequePoster,
                $depositPoster,
                $expensePoster,
                $recordRegisterCredit,
                $saveJournalEntry,
                $journalPoster,
                $saveTransfer,
                $transferPoster,
                $transferCounterpart,
            ): void {
                if ($isTransfer) {
                    $registerIsSource = $registerAccount->subtype === AccountSubtype::CreditCard
                        ? $hasPayment
                        : ($this->isLiabilityRegister($registerAccount) ? $hasDeposit : $hasPayment);
                    $fromAccount = $registerIsSource ? $registerAccount : $transferCounterpart;
                    $toAccount = $registerIsSource ? $transferCounterpart : $registerAccount;
                    $transfer = $saveTransfer->handle([
                        'from_account_id' => $fromAccount->id,
                        'to_account_id' => $toAccount->id,
                        'transfer_date' => $validated['inlineDate'],
                        'from_amount_cents' => $amount->cents,
                        'to_amount_cents' => $amount->cents,
                        'memo' => $memo ?? ($sourceLines[0]['memo'] ?? null),
                    ]);

                    $transferPoster->post($transfer);

                    return;
                }

                if ($isCheque) {
                    $cheque = app(SaveCheque::class)->handle([
                        'bank_account_id' => $registerAccount->id,
                        'cheque_no' => trim((string) ($validated['inlineChequeNo'] ?? '')),
                        'cheque_date' => $validated['inlineDate'],
                        'payee_contact_id' => $payeeContactId,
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
                        'payee_contact_id' => $payeeContactId,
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
                        'lines' => array_map(
                            fn (array $line) => [...$line, 'contact_id' => $payeeContactId],
                            $sourceLines,
                        ),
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
                        $payeeContactId,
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
                        'contact_id' => $payeeContactId,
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
            $isTransfer => __('Transfer posted.'),
            $isCheque => __('Cheque posted.'),
            $isExpense => __('Credit-card charge posted.'),
            $isDeposit => __('Deposit posted.'),
            $isJournalEntry => __('Register entry posted.'),
            default => __('Credit-card credit recorded.'),
        });

        $this->revertInlineEntry();
    }
}; ?>

<section class="flex h-full min-h-0 w-full flex-col">
    @php
        $foreignCurrency = $this->foreignCurrency();
        $amounts = $this->amounts;
        $creditCardRegister = $this->account?->subtype === \App\Enums\AccountSubtype::CreditCard;
        $additionalRegister = $this->account
            && ! in_array($this->account->subtype, [AccountSubtype::AccountsReceivable, AccountSubtype::UndepositedFunds, AccountSubtype::Bank, AccountSubtype::CreditCard], true)
            && ($this->account->type === AccountType::Asset || $this->isLiabilityRegister());
        $liabilityRegister = $this->isLiabilityRegister();
        $canCreateInlineAccount = $this->canCreateInlineAccount();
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

    <x-account-combo.options key="inlineCategoryAccounts" :options="$this->inlineCategoryAccounts" />

    <div class="min-h-0 flex-1 overflow-auto rounded-lg border border-border">
        <table class="w-full text-sm">
            <thead class="sticky top-0 z-10 bg-muted">
                <tr>
                    <th class="px-3 py-2 text-left">{{ __('View') }}</th>
                    <th class="px-3 py-2 text-left"><x-sort-header field="date" :current-field="$sortField" :current-dir="$sortDir" :label="__('Date')" /></th>
                    <th class="px-3 py-2 text-left">{{ $company->jurisdiction->chequeLabel('number') }}</th>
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
                        <td class="px-3 py-2">
                            @unless ($this->hidesLine($line))
                                <a href="{{ $this->lineEntryUrl($line) }}" wire:navigate class="underline" data-test="register-entry-link">{{ __('View') }}</a>
                            @endunless
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">{{ $line->journalEntry->entry_date->toDateString() }}</td>
                        <td class="px-3 py-2 font-mono">
                            @if (! $this->hidesLine($line) && ($source = $line->journalEntry->source) instanceof Cheque && filled($source->cheque_no))
                                <span data-test="register-check-number">{{ $source->cheque_no }}</span>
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
                    <tr><td colspan="8" class="px-3 py-8 text-center text-muted-foreground">{{ __('No transactions on this account.') }}</td></tr>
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
                    <tr data-test="register-inline-entry" class="sticky bottom-0 z-10 bg-muted align-top">
                        <td class="px-3 py-2"></td>
                        <td class="px-2 py-2">
                            <div class="space-y-2">
                                <flux:input type="date" wire:model="inlineDate" aria-label="{{ __('Date') }}" class="h-10 w-full" data-test="inline-entry-date" />
                                <flux:button variant="primary" type="button" wire:click="toggleInlineSplit" class="h-10 w-full" data-test="inline-split-button">
                                    {{ $inlineSplitExpanded ? __('Hide split') : __('Split') }}
                                </flux:button>
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            @if ($this->account?->subtype === AccountSubtype::Bank && $this->canCreateInlineCheque())
                                <div class="w-24">
                                    <flux:input
                                        wire:model="inlineChequeNo"
                                        :placeholder="$company->jurisdiction->chequeLabel('number')"
                                        :aria-label="$company->jurisdiction->chequeLabel('number')"
                                        class="w-full"
                                        data-test="inline-entry-cheque-no"
                                    />
                                </div>
                            @endif
                        </td>
                        <td class="px-2 py-2">
                            <div class="min-w-[480px] space-y-2">
                                @if ($this->canCreateInlinePayment() || $this->canCreateInlineDeposit())
                                    <div
                                        x-data="{
                                            open: false,
                                            active: -1,
                                            items() { return Array.from($root.querySelectorAll('[data-inline-payee-nav]')); },
                                            move(delta) {
                                                this.open = true;
                                                const items = this.items();
                                                if (items.length === 0) return;
                                                this.active = (this.active + delta + items.length) % items.length;
                                                items.forEach((item, index) => item.classList.toggle('bg-muted', index === this.active));
                                                items[this.active]?.scrollIntoView({ block: 'nearest' });
                                            },
                                            enter() {
                                                const items = this.items();
                                                if (this.open && items.length > 0) (items[this.active] ?? items[0]).click();
                                            },
                                            toggleDisclosure() {
                                                this.open = !this.open;
                                                this.active = -1;
                                                if (this.open) this.$wire.showAllInlinePayees();
                                                this.$nextTick(() => {
                                                    this.$refs.inlinePayee?.focus();
                                                    this.$refs.inlinePayee?.select();
                                                });
                                            },
                                        }"
                                        x-on:click.outside="open = false"
                                        x-on:keydown.escape.window="open = false"
                                        x-on:close-inline-payee-options.window="open = false; active = -1"
                                        x-on:focus-inline-register-payee.window="$nextTick(() => $refs.inlinePayee?.focus())"
                                        class="relative w-full"
                                        wire:ignore.self
                                        data-test="inline-payee-combo"
                                    >
                                        <flux:input
                                            wire:model.live.debounce.150ms="inlinePayeeQuery"
                                            x-ref="inlinePayee"
                                            x-on:input="active = -1; open = $el.value.trim().length > 0"
                                            x-on:blur="if (!$root.contains($event.relatedTarget)) { $wire.checkInlinePayee($el.value); open = false }"
                                            x-on:keydown.arrow-down.prevent="if ($el.value.trim()) move(1)"
                                            x-on:keydown.arrow-up.prevent="if ($el.value.trim()) move(-1)"
                                            x-on:keydown.enter.prevent="enter()"
                                            autocomplete="off"
                                            :placeholder="__('Payee')"
                                            aria-label="{{ __('Payee') }}"
                                            role="combobox"
                                            aria-autocomplete="list"
                                            aria-controls="inline-payee-options"
                                            x-bind:aria-expanded="open ? 'true' : 'false'"
                                            class="w-full pr-9"
                                            data-test="inline-entry-payee"
                                        />
                                        <button
                                            type="button"
                                            x-ref="inlinePayeeDisclosure"
                                            x-on:mousedown.prevent
                                            x-on:click.prevent.stop="toggleDisclosure()"
                                            aria-label="{{ __('Show all payees') }}"
                                            title="{{ __('Show all payees') }}"
                                            aria-controls="inline-payee-options"
                                            class="absolute inset-y-0 right-0 z-10 inline-flex w-9 items-center justify-center rounded-r-md text-muted-foreground hover:text-foreground"
                                            data-test="inline-payee-disclosure"
                                        >
                                            <flux:icon.chevron-down aria-hidden="true" class="size-4" />
                                        </button>
                                        <div
                                            x-show="open"
                                            x-cloak
                                            data-escape-guard
                                            x-transition.opacity.duration.100ms
                                            id="inline-payee-options"
                                            role="listbox"
                                            class="absolute left-0 right-0 top-full z-20 mt-1 max-h-60 overflow-auto rounded-md border border-border bg-card py-1 shadow-lg"
                                        >
                                            @forelse ($this->inlinePayeeOptions as $payeeOption)
                                                <button
                                                    type="button"
                                                    wire:click="selectInlinePayee({{ $payeeOption->id }})"
                                                    wire:key="inline-payee-option-{{ $payeeOption->id }}"
                                                    x-on:mousedown.prevent
                                                    data-inline-payee-nav
                                                    class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-muted"
                                                    data-test="inline-payee-option"
                                                >
                                                    <span class="truncate">{{ $payeeOption->display_name }}</span>
                                                    <span class="flex shrink-0 items-center gap-1">
                                                        @foreach (app(\App\Support\Contacts\ContactLinkResolver::class)->roleLabels($payeeOption) as $role)
                                                            <flux:badge size="sm" :color="$role['color']">{{ $role['label'] }}</flux:badge>
                                                        @endforeach
                                                    </span>
                                                </button>
                                            @empty
                                                @if ($inlinePayeeQuery !== '')
                                                    <div class="px-3 py-2 text-sm text-muted-foreground">{{ __('No matching payees.') }}</div>
                                                @endif
                                            @endforelse
                                        </div>
                                    </div>
                                    @error('inlinePayeeQuery') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                                    @error('inlinePayeeContactId') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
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
                                                    <x-account-combo
                                                        model="inlineSplitLines.{{ $index }}.account_id"
                                                        options="inlineCategoryAccounts"
                                                        :placeholder="__('Choose account')"
                                                        :type-to-search="true"
                                                        :disclosure="true"
                                                        :create-action="$canCreateInlineAccount ? 'openInlineAccountCreate' : null"
                                                        :create-argument="$index"
                                                        :create-label="__('Add account')"
                                                        class="w-full"
                                                        aria-label="{{ __('Account') }}"
                                                        data-test="inline-split-account"
                                                    />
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
                                        <x-account-combo
                                            model="inlineAccountId"
                                            options="inlineCategoryAccounts"
                                            :placeholder="__('Choose account')"
                                            :type-to-search="true"
                                            :disclosure="true"
                                            :create-action="$canCreateInlineAccount ? 'openInlineAccountCreate' : null"
                                            :create-label="__('Add account')"
                                            class="min-w-0 flex-1"
                                            aria-label="{{ __('Account') }}"
                                            data-test="inline-entry-account"
                                        />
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

    <flux:modal name="inline-register-payee-wizard" class="max-w-xl" wire:close="refocusInlinePayee" data-test="inline-payee-wizard">
        @if ($inlinePayeeModalStep === 'prompt')
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Payee not found') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('No payee named :name was found. Would you like to add it?', ['name' => $inlineNewPayeeDisplayName]) }}</flux:text>
                </div>
                @error('inlinePayeeQuery') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                <div class="flex justify-end gap-2">
                    <flux:button type="button" variant="ghost" wire:click="cancelInlinePayeeWizard" data-test="inline-payee-cancel">
                        {{ __('Cancel') }}
                    </flux:button>
                    <flux:button type="button" variant="primary" wire:click="beginInlinePayeeCreation" data-test="inline-payee-add">
                        {{ __('Add payee') }}
                    </flux:button>
                </div>
            </div>
        @elseif ($inlinePayeeModalStep === 'type')
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Choose payee type') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Choose the type of payee you want to add.') }}</flux:text>
                </div>
                <div class="space-y-2">
                    @foreach ($this->inlinePayeeCreationOptions as $type => $option)
                        <label class="flex cursor-pointer items-center gap-3 rounded-md border border-border px-3 py-2">
                            <input type="radio" wire:model="inlineNewPayeeType" value="{{ $type }}" data-test="inline-payee-type" />
                            <span>{{ $option['label'] }}</span>
                        </label>
                    @endforeach
                </div>
                @error('inlineNewPayeeType') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                <div class="flex justify-between gap-2">
                    <flux:button type="button" variant="ghost" wire:click="backInlinePayeeToPrompt">{{ __('Back') }}</flux:button>
                    <div class="flex gap-2">
                        <flux:button type="button" variant="ghost" wire:click="cancelInlinePayeeWizard">{{ __('Cancel') }}</flux:button>
                        <flux:button type="button" variant="primary" wire:click="continueInlinePayeeCreation" data-test="inline-payee-next">{{ __('Next') }}</flux:button>
                    </div>
                </div>
            </div>
        @elseif ($inlinePayeeModalStep === 'details')
            <form wire:submit="saveInlinePayee" class="space-y-5" data-test="inline-payee-details">
                <div>
                    <flux:heading size="lg">{{ __('Add payee details') }}</flux:heading>
                    <flux:text class="mt-2">{{ __('Enter the details for this payee.') }}</flux:text>
                </div>
                <flux:input wire:model="inlineNewPayeeDisplayName" :label="__('Display name')" required maxlength="255" data-test="inline-payee-display-name" />
                @error('inlineNewPayeeDisplayName') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror

                @if (in_array($inlineNewPayeeType, ['vendor', 'customer'], true))
                    <flux:input wire:model="inlineNewPayeeCompanyName" :label="__('Company name')" maxlength="255" />
                    @error('inlineNewPayeeCompanyName') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                @endif

                @if ($inlineNewPayeeType !== 'other')
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <flux:input wire:model="inlineNewPayeeFirstName" :label="__('First name')" :maxlength="$inlineNewPayeeType === 'employee' ? 100 : 255" />
                            @error('inlineNewPayeeFirstName') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="inlineNewPayeeLastName" :label="__('Last name')" :maxlength="$inlineNewPayeeType === 'employee' ? 100 : 255" />
                            @error('inlineNewPayeeLastName') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="inlineNewPayeeEmail" type="email" :label="__('Email')" maxlength="255" />
                            @error('inlineNewPayeeEmail') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="inlineNewPayeePhone" :label="__('Phone')" maxlength="50" />
                            @error('inlineNewPayeePhone') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="inlineNewPayeeJobTitle" :label="__('Job title')" maxlength="255" />
                            @error('inlineNewPayeeJobTitle') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                    </div>
                @endif

                @if ($inlineNewPayeeType === 'vendor')
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <flux:input wire:model="inlineNewPayeeAccountNo" :label="__('Account no.')" maxlength="100" />
                            @error('inlineNewPayeeAccountNo') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div>
                            <flux:input wire:model="inlineNewPayeeTaxNumber" :label="__('Tax number')" maxlength="50" />
                            @error('inlineNewPayeeTaxNumber') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                    </div>
                @elseif ($inlineNewPayeeType === 'customer')
                    <flux:input wire:model="inlineNewPayeeTaxNumber" :label="__('Business / Tax number')" maxlength="50" />
                    @error('inlineNewPayeeTaxNumber') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                @elseif ($inlineNewPayeeType === 'employee')
                    <flux:input wire:model="inlineNewPayeeEmployeeId" :label="__('Employee ID')" maxlength="50" />
                    @error('inlineNewPayeeEmployeeId') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                @else
                    <flux:textarea wire:model="inlineNewPayeeNotes" :label="__('Notes')" rows="3" />
                    @error('inlineNewPayeeNotes') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                @endif

                <div class="flex justify-between gap-2">
                    <flux:button type="button" variant="ghost" wire:click="backInlinePayeeToType">{{ __('Back') }}</flux:button>
                    <div class="flex gap-2">
                        <flux:button type="button" variant="ghost" wire:click="cancelInlinePayeeWizard">{{ __('Cancel') }}</flux:button>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveInlinePayee" data-test="inline-payee-save">
                            {{ __('Add payee') }}
                        </flux:button>
                    </div>
                </div>
            </form>
        @endif
    </flux:modal>

    <flux:modal name="register-account-create" class="max-w-6xl" data-test="register-account-create">
        <form wire:submit="saveInlineAccount" class="space-y-5">
            <div>
                <flux:heading size="lg">{{ __('New account') }}</flux:heading>
                <flux:subheading>{{ __('Add an account to the Chart of Accounts.') }}</flux:subheading>
            </div>

            <div class="grid grid-cols-[18rem_minmax(0,1fr)] items-start gap-5">
                <aside aria-label="{{ __('Chart of Accounts') }}" data-test="inline-account-chart-sidebar">
                    <flux:heading size="sm" class="mb-2">{{ __('Chart of Accounts') }}</flux:heading>
                    <div class="max-h-[65vh] overflow-y-auto rounded-md border border-border p-2">
                        @foreach ($this->inlineAccountCodeOverview as $group)
                            <section class="mb-2 last:mb-0" data-test="inline-account-chart-group-{{ $group['type']->value }}">
                                <h3 class="sticky top-0 z-10 bg-card px-1 py-1 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                                    {{ $group['type']->label() }}
                                </h3>
                                <ul class="space-y-0">
                                    @foreach ($group['accounts'] as $account)
                                        <li
                                            class="grid grid-cols-[3.5rem_minmax(0,1fr)] gap-1 py-0 text-[11px] leading-4 {{ $account->is_active ? '' : 'opacity-50' }}"
                                            title="{{ $account->code }} — {{ $account->displayName() }}"
                                            data-test="inline-account-chart-row"
                                        >
                                            <span class="font-mono tabular-nums text-muted-foreground">{{ $account->code }}</span>
                                            <span class="truncate">{{ $account->displayName() }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                    </div>
                </aside>

                <div class="min-w-0 space-y-4">
                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                        <div>
                            <flux:input wire:model="inlineNewAccountCode" :label="__('Code')" required maxlength="20" data-test="inline-new-account-code" />
                            @error('inlineNewAccountCode') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                        <div class="md:col-span-2">
                            <flux:input wire:model="inlineNewAccountName" :label="__('Name')" required maxlength="255" data-test="inline-new-account-name" />
                            @error('inlineNewAccountName') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                        </div>
                    </div>

                    <div>
                        <flux:select wire:model.live="inlineNewAccountSubtype" :label="__('Type')" required data-test="inline-new-account-subtype">
                            <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                            @foreach ($this->inlineNewAccountSubtypeOptions as $option)
                                <flux:select.option :value="$option['value']">{{ $option['label'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        @error('inlineNewAccountSubtype') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                    </div>

                    <div>
                        <flux:select wire:model="inlineNewAccountParentId" :label="__('Parent account (optional)')" data-test="inline-new-account-parent">
                            <flux:select.option value="">{{ __('— None —') }}</flux:select.option>
                            @foreach ($this->inlineNewAccountParentOptions as $parent)
                                <flux:select.option :value="$parent->id">{{ $parent->code }} — {{ $parent->displayName() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        @error('inlineNewAccountParentId') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                    </div>

                    <div>
                        <flux:textarea wire:model="inlineNewAccountDescription" :label="__('Description')" rows="2" />
                        @error('inlineNewAccountDescription') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveInlineAccount" data-test="inline-new-account-save">
                            {{ __('Save') }}
                        </flux:button>
                    </div>
                </div>
            </div>
        </form>
    </flux:modal>
</section>
