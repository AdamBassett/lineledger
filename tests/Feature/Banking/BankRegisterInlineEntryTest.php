<?php

use App\Enums\AccountSubtype;
use App\Enums\ChequeStatus;
use App\Enums\CompanyRole;
use App\Enums\DepositStatus;
use App\Enums\ExpenseStatus;
use App\Enums\TransferStatus;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Transfer;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->card = Account::query()->where('subtype', AccountSubtype::CreditCard->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

function inlineRegisterFor($test, ?int $accountId = null)
{
    return Livewire::test('pages::banking.register', ['company' => $test->company])
        ->set('account_id', $accountId ?? $test->bank->id);
}

function inlineRegisterPayee(string $name = 'Office Supply Co.', string $role = 'is_vendor'): Contact
{
    return Contact::create([
        'display_name' => $name,
        $role => true,
    ]);
}

it('keeps an empty inline entry row at the end of the register', function () {
    inlineRegisterFor($this)
        ->assertSeeHtml('data-test="register-inline-entry"')
        ->assertSeeHtml('data-test="inline-payee-combo"')
        ->assertSeeHtml('data-test="inline-payee-disclosure"')
        ->assertDontSeeHtml('data-test="inline-payee-option"')
        ->assertSeeHtml('data-test="inline-entry-cheque-no"')
        ->assertSeeHtml('data-test="inline-entry-payment"')
        ->assertSeeHtml('data-test="inline-entry-deposit"')
        ->assertSeeHtml('data-test="save-inline-entry"')
        ->assertSee('Record')
        ->assertSeeHtml('data-test="revert-inline-entry"')
        ->assertSeeHtml('data-test="inline-split-button"')
        ->call('toggleInlineSplit')
        ->assertSeeHtml('data-test="inline-split-editor"')
        ->assertSeeHtml('data-test="inline-split-account"')
        ->assertSeeHtml('data-test="account-combo-disclosure"')
        ->assertSeeHtml('data-test="inline-split-amount"')
        ->assertSeeHtml('data-test="inline-split-memo"');
});

it('resets inline picker state when switching register accounts', function () {
    inlineRegisterFor($this)
        ->call('showAllInlinePayees')
        ->set('account_id', $this->card->id)
        ->assertSet('inlinePayeeShowAll', false)
        ->assertDispatched('close-inline-account-combos')
        ->assertDispatched('close-inline-payee-options');
});

it('creates and links a chart account from the inline account picker', function () {
    $payee = inlineRegisterPayee();

    $register = inlineRegisterFor($this)
        ->assertSeeHtml('data-type-to-search="true"')
        ->assertSeeHtml('data-create-action="openInlineAccountCreate"')
        ->call('openInlineAccountCreate', null, 'Office Supplies')
        ->set('inlineNewAccountCode', '6300')
        ->set('inlineNewAccountName', 'Office Supplies')
        ->set('inlineNewAccountSubtype', AccountSubtype::Expense->value)
        ->call('saveInlineAccount')
        ->assertHasNoErrors();

    $account = Account::query()->where('code', '6300')->firstOrFail();

    $register
        ->assertSet('inlineAccountId', $account->id)
        ->set('inlineDate', '2026-01-15')
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '32.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $cheque = Cheque::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();

    expect($account->type)->toBe(AccountSubtype::Expense->type())
        ->and($cheque->lines()->first()->account_id)->toBe($account->id);
});

it('assigns a newly created account to the split row that opened its picker', function () {
    $register = inlineRegisterFor($this)
        ->call('toggleInlineSplit')
        ->assertSeeHtml('data-create-argument="0"')
        ->call('openInlineAccountCreate', 0, 'Repairs')
        ->set('inlineNewAccountCode', '6310')
        ->set('inlineNewAccountName', 'Repairs')
        ->set('inlineNewAccountSubtype', AccountSubtype::Expense->value)
        ->call('saveInlineAccount')
        ->assertHasNoErrors();

    $account = Account::query()->where('code', '6310')->firstOrFail();

    $register->assertSet('inlineSplitLines.0.account_id', $account->id);
});

it('shows existing account codes and names grouped by category when creating an inline account', function () {
    inlineRegisterFor($this)
        ->call('openInlineAccountCreate')
        ->assertSeeHtml('data-test="inline-account-chart-sidebar"')
        ->assertSeeHtml('data-test="inline-account-chart-group-expense"')
        ->assertSeeHtml('data-test="inline-account-chart-row"')
        ->assertSee('Expense')
        ->assertSee($this->expense->code)
        ->assertSee($this->expense->displayName());
});

it('filters the inline account code guide to the selected account type', function () {
    inlineRegisterFor($this)
        ->call('openInlineAccountCreate')
        ->set('inlineNewAccountSubtype', AccountSubtype::Expense->value)
        ->assertSeeHtml('data-test="inline-account-chart-group-expense"')
        ->assertDontSeeHtml('data-test="inline-account-chart-group-asset"')
        ->assertDontSeeHtml('data-test="inline-account-chart-group-income"');
});

it('searches and selects active customer and vendor payees', function () {
    $vendor = inlineRegisterPayee('Office Supply Co.');
    inlineRegisterPayee('Local Customer', 'is_customer');

    inlineRegisterFor($this)
        ->set('inlinePayeeQuery', 'supply')
        ->assertSee('Office Supply Co.')
        ->assertDontSee('Local Customer')
        ->call('selectInlinePayee', $vendor->id)
        ->assertSet('inlinePayeeContactId', $vendor->id)
        ->assertSet('inlinePayeeQuery', 'Office Supply Co.')
        ->assertSet('inlinePayee', 'Office Supply Co.');
});

it('shows all payees from the disclosure and resumes filtering when text is entered', function () {
    $vendor = inlineRegisterPayee('Office Supply Co.');
    inlineRegisterPayee('Local Customer', 'is_customer');

    inlineRegisterFor($this)
        ->call('showAllInlinePayees')
        ->assertSet('inlinePayeeShowAll', true)
        ->assertSee('Office Supply Co.')
        ->assertSee('Local Customer')
        ->set('inlinePayeeQuery', 'supply')
        ->assertSet('inlinePayeeShowAll', false)
        ->assertSee('Office Supply Co.')
        ->assertDontSee('Local Customer');
});

it('prompts again for an unmatched payee after cancelling', function () {
    inlineRegisterFor($this)
        ->call('checkInlinePayee', 'New Supplier')
        ->assertSet('inlinePayeeModalStep', 'prompt')
        ->assertSee('No payee named New Supplier was found.')
        ->call('cancelInlinePayeeWizard')
        ->assertSet('inlinePayeeModalStep', '')
        ->assertSet('inlinePayeeQuery', 'New Supplier')
        ->call('checkInlinePayee', 'New Supplier')
        ->assertSet('inlinePayeeModalStep', 'prompt');
});

it('does not record free-text payees without linking a contact', function () {
    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->set('inlinePayeeQuery', 'Unknown Supplier')
        ->set('inlinePayment', '25.00')
        ->call('saveInlineEntry')
        ->assertSet('inlinePayeeModalStep', 'prompt');

    expect(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('creates and selects payees of each available type from the wizard', function (string $type, string $name, array $fields, string $role) {
    $component = inlineRegisterFor($this)
        ->set('inlinePayeeQuery', $name)
        ->call('checkInlinePayee', $name)
        ->call('beginInlinePayeeCreation')
        ->set('inlineNewPayeeType', $type)
        ->call('backInlinePayeeToPrompt')
        ->assertSet('inlinePayeeModalStep', 'prompt')
        ->call('beginInlinePayeeCreation')
        ->set('inlineNewPayeeType', $type)
        ->call('continueInlinePayeeCreation')
        ->set('inlineNewPayeeDisplayName', $name);

    $component->call('backInlinePayeeToType')
        ->assertSet('inlinePayeeModalStep', 'type')
        ->call('continueInlinePayeeCreation')
        ->assertSet('inlinePayeeModalStep', 'details');

    foreach ($fields as $field => $value) {
        $component->set($field, $value);
    }

    $component->call('saveInlinePayee')
        ->assertHasNoErrors()
        ->assertSet('inlinePayeeModalStep', '')
        ->assertSet('inlinePayeeQuery', $name);

    $contact = Contact::query()->where('display_name', $name)->firstOrFail();

    expect($contact->getAttribute($role))->toBeTrue();
    $component->assertSet('inlinePayeeContactId', $contact->id);

    foreach ($fields as $field => $value) {
        $column = match ($field) {
            'inlineNewPayeeAccountNo' => 'account_no',
            'inlineNewPayeeTaxNumber' => 'tax_number',
            'inlineNewPayeeEmployeeId' => 'employee_id',
            'inlineNewPayeeJobTitle' => 'job_title',
            'inlineNewPayeeNotes' => 'notes',
            default => null,
        };
        if ($column !== null) {
            expect($contact->getAttribute($column))->toBe($value);
        }
    }
})->with([
    'vendor' => ['vendor', 'Inline Vendor', ['inlineNewPayeeAccountNo' => 'V-200', 'inlineNewPayeeTaxNumber' => 'T-200', 'inlineNewPayeeJobTitle' => 'Buyer'], 'is_vendor'],
    'customer' => ['customer', 'Inline Customer', ['inlineNewPayeeTaxNumber' => 'T-300'], 'is_customer'],
    'employee' => ['employee', 'Inline Employee', ['inlineNewPayeeEmployeeId' => 'E-400', 'inlineNewPayeeJobTitle' => 'Clerk'], 'is_employee'],
    'other name' => ['other', 'Inline Other', ['inlineNewPayeeNotes' => 'One-time payee'], 'is_other_name'],
]);

it('uses the exact matching contact when the typed payee loses focus', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->call('checkInlinePayee', 'office supply co.')
        ->assertSet('inlinePayeeModalStep', '')
        ->assertSet('inlinePayeeContactId', $payee->id)
        ->assertSet('inlinePayee', 'Office Supply Co.');
});

it('creates and posts a cheque when an amount is entered in Payment', function () {
    $payee = inlineRegisterPayee();

    $register = inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineChequeNo', 'CHK-902')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineMemo', 'Printer paper')
        ->set('inlinePayment', '42.50')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $cheque = Cheque::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();

    expect($cheque->status)->toBe(ChequeStatus::Posted)
        ->and($cheque->bank_account_id)->toBe($this->bank->id)
        ->and($cheque->cheque_no)->toBe('CHK-902')
        ->and($cheque->payee_name)->toBe('Office Supply Co.')
        ->and($cheque->payee_contact_id)->toBe($payee->id)
        ->and((int) $cheque->amount_cents)->toBe(4250)
        ->and($cheque->journalEntry)->not->toBeNull()
        ->and($cheque->lines()->first()->account_id)->toBe($this->expense->id);

    inlineRegisterFor($this)
        ->assertSeeText('Payee')
        ->assertSeeText('Office Supply Co.')
        ->assertSeeText($this->expense->code.' — '.$this->expense->displayName())
        ->assertSeeText('Printer paper');

    $register->assertSeeHtml('href="'.route('cheques.show', ['company' => $this->company->slug, 'cheque' => $cheque->id]).'"')
        ->assertSeeHtml('>View</a>')
        ->assertSeeHtml('data-test="register-check-number">'.$cheque->cheque_no.'</span>');
});

it('keeps the inline cheque number blank when none is entered', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '42.50')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    expect(Cheque::query()->where('company_id', $this->company->id)->firstOrFail()->cheque_no)->toBe('');
});

it('records a blank-payee payment to another bank account as a transfer', function () {
    $savings = Account::create([
        'company_id' => $this->company->id,
        'code' => '9001',
        'name' => 'Savings',
        'subtype' => AccountSubtype::Bank,
        'type' => AccountSubtype::Bank->type(),
        'normal_balance' => AccountSubtype::Bank->type()->normalBalance(),
    ]);

    $register = inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $savings->id)
        ->set('inlinePayment', '65.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $transfer = Transfer::query()->where('company_id', $this->company->id)->firstOrFail();

    expect($transfer->status)->toBe(TransferStatus::Posted)
        ->and($transfer->from_account_id)->toBe($this->bank->id)
        ->and($transfer->to_account_id)->toBe($savings->id)
        ->and((int) $transfer->from_amount_cents)->toBe(6500)
        ->and((int) $transfer->to_amount_cents)->toBe(6500)
        ->and($transfer->journalEntry)->not->toBeNull()
        ->and(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse();

    $register->assertSeeHtml('href="'.route('transfers.show', ['company' => $this->company->slug, 'transfer' => $transfer->id]).'"')
        ->assertSeeHtml('>View</a>');
});

it('records a blank-payee deposit from another bank account as a transfer', function () {
    $savings = Account::create([
        'company_id' => $this->company->id,
        'code' => '9002',
        'name' => 'Savings',
        'subtype' => AccountSubtype::Bank,
        'type' => AccountSubtype::Bank->type(),
        'normal_balance' => AccountSubtype::Bank->type()->normalBalance(),
    ]);

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $savings->id)
        ->set('inlineDeposit', '80.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $transfer = Transfer::query()->where('company_id', $this->company->id)->firstOrFail();

    expect($transfer->status)->toBe(TransferStatus::Posted)
        ->and($transfer->from_account_id)->toBe($savings->id)
        ->and($transfer->to_account_id)->toBe($this->bank->id)
        ->and((int) $transfer->from_amount_cents)->toBe(8000)
        ->and((int) $transfer->to_amount_cents)->toBe(8000);
});

it('shows a payee validation error instead of inserting a cheque with a null payee', function () {
    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->set('inlinePayment', '25.00')
        ->call('saveInlineEntry')
        ->assertHasErrors('inlinePayeeQuery');

    expect(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('creates and posts a deposit when an amount is entered in Deposit', function () {
    $payee = inlineRegisterPayee('Local Customer', 'is_customer');

    $register = inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->income->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineMemo', 'Cash sales')
        ->set('inlineDeposit', '125.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $deposit = Deposit::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();

    expect($deposit->status)->toBe(DepositStatus::Posted)
        ->and($deposit->bank_account_id)->toBe($this->bank->id)
        ->and((int) $deposit->amount_cents)->toBe(12500)
        ->and($deposit->journalEntry)->not->toBeNull()
        ->and($deposit->lines()->first()->account_id)->toBe($this->income->id)
        ->and($deposit->lines()->first()->contact_id)->toBe($payee->id);

    $register->assertSeeHtml('href="'.route('deposits.show', ['company' => $this->company->slug, 'deposit' => $deposit->id]).'"')
        ->assertSeeHtml('>View</a>');
});

it('shows a blank entry row in a credit-card register with card transaction labels', function () {
    inlineRegisterFor($this, $this->card->id)
        ->assertSeeHtml('data-test="register-inline-entry"')
        ->assertSeeText('Charge')
        ->assertSeeText('Credit');
});

it('records a journal entry from an other-asset register', function () {
    $payee = inlineRegisterPayee();

    $account = Account::create([
        'company_id' => $this->company->id,
        'code' => '1590',
        'name' => 'Security Deposit',
        'subtype' => AccountSubtype::OtherAsset,
        'type' => AccountSubtype::OtherAsset->type(),
        'normal_balance' => AccountSubtype::OtherAsset->type()->normalBalance(),
    ]);

    $register = inlineRegisterFor($this, $account->id)
        ->assertSeeText('Account register')
        ->assertSeeHtml('data-test="register-inline-entry"')
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->income->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineDeposit', '75.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $entry = JournalEntry::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    $assetLine = $entry->lines()->where('account_id', $account->id)->firstOrFail();
    $incomeLine = $entry->lines()->where('account_id', $this->income->id)->firstOrFail();

    expect($entry->isPosted())->toBeTrue()
        ->and((int) $assetLine->debit_cents)->toBe(7500)
        ->and((int) $assetLine->credit_cents)->toBe(0)
        ->and($assetLine->contact_id)->toBe($payee->id)
        ->and((int) $incomeLine->credit_cents)->toBe(7500);

    $register->assertSeeHtml('href="'.route('journal.show', ['company' => $this->company->slug, 'entry' => $entry->id]).'"')
        ->assertSeeHtml('>View</a>');
});

it('records liability payments as debits in a long-term liability register', function () {
    $account = Account::create([
        'company_id' => $this->company->id,
        'code' => '2600',
        'name' => 'Equipment Loan',
        'subtype' => AccountSubtype::LongTermLiability,
        'type' => AccountSubtype::LongTermLiability->type(),
        'normal_balance' => AccountSubtype::LongTermLiability->type()->normalBalance(),
    ]);

    inlineRegisterFor($this, $account->id)
        ->assertSeeText('Account register')
        ->assertSeeHtml('data-test="register-inline-entry"')
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->set('inlinePayment', '125.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $entry = JournalEntry::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    $liabilityLine = $entry->lines()->where('account_id', $account->id)->firstOrFail();
    $offsetLine = $entry->lines()->where('account_id', $this->expense->id)->firstOrFail();

    expect($entry->isPosted())->toBeTrue()
        ->and((int) $liabilityLine->debit_cents)->toBe(12500)
        ->and((int) $liabilityLine->credit_cents)->toBe(0)
        ->and((int) $offsetLine->credit_cents)->toBe(12500);

    inlineRegisterFor($this, $account->id)
        ->set('inlineDate', '2026-01-16')
        ->set('inlineAccountId', $this->income->id)
        ->set('inlineDeposit', '80.00')
        ->call('saveInlineEntry')
        ->assertHasNoErrors()
        ->assertSeeHtml('data-test="register-balance">-45.00');

    $depositEntry = JournalEntry::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    $liabilityDepositLine = $depositEntry->lines()->where('account_id', $account->id)->firstOrFail();
    $incomeDepositLine = $depositEntry->lines()->where('account_id', $this->income->id)->firstOrFail();

    expect($depositEntry->isPosted())->toBeTrue()
        ->and((int) $liabilityDepositLine->credit_cents)->toBe(8000)
        ->and((int) $liabilityDepositLine->debit_cents)->toBe(0)
        ->and((int) $incomeDepositLine->debit_cents)->toBe(8000);
});

it('records balanced entries in current and other liability registers', function () {
    foreach ([
        [AccountSubtype::CurrentLiability, '9910', 'Line of Credit', 'payment', 2000, -20],
        [AccountSubtype::OtherLiability, '9920', 'Other Liability', 'deposit', 8000, 80],
    ] as [$subtype, $code, $name, $side, $amountCents, $balance]) {
        $account = Account::create([
            'company_id' => $this->company->id,
            'code' => $code,
            'name' => $name,
            'subtype' => $subtype,
            'type' => $subtype->type(),
            'normal_balance' => $subtype->type()->normalBalance(),
        ]);

        $component = inlineRegisterFor($this, $account->id)
            ->assertSeeText('Account register')
            ->assertSeeHtml('data-test="register-inline-entry"')
            ->set('inlineDate', '2026-01-15')
            ->set('inlineAccountId', $side === 'payment' ? $this->expense->id : $this->income->id)
            ->set($side === 'payment' ? 'inlinePayment' : 'inlineDeposit', number_format($amountCents / 100, 2))
            ->call('saveInlineEntry')
            ->assertHasNoErrors()
            ->call('sortBy', 'payment')
            ->assertSeeHtml('data-test="register-balance">'.number_format($balance, 2));

        $entry = JournalEntry::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
        $registerLine = $entry->lines()->where('account_id', $account->id)->firstOrFail();
        $offsetLine = $entry->lines()->where('account_id', $side === 'payment' ? $this->expense->id : $this->income->id)->firstOrFail();

        if ($side === 'payment') {
            expect((int) $registerLine->debit_cents)->toBe($amountCents)
                ->and((int) $offsetLine->credit_cents)->toBe($amountCents);
        } else {
            expect((int) $registerLine->credit_cents)->toBe($amountCents)
                ->and((int) $offsetLine->debit_cents)->toBe($amountCents);
        }

        expect($entry->isPosted())->toBeTrue();
    }
});

it('creates and posts an expense when an amount is entered in a card Charge column', function () {
    $payee = inlineRegisterPayee();

    $register = inlineRegisterFor($this, $this->card->id)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineMemo', 'Printer paper')
        ->set('inlinePayment', '42.50')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $expense = Expense::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    $cardLine = $expense->journalEntry->lines()->where('account_id', $this->card->id)->firstOrFail();

    expect($expense->payment_account_id)->toBe($this->card->id)
        ->and($expense->status)->toBe(ExpenseStatus::Posted)
        ->and($expense->payee_name)->toBe('Office Supply Co.')
        ->and($expense->payee_contact_id)->toBe($payee->id)
        ->and((int) $expense->amount_cents)->toBe(4250)
        ->and((int) $cardLine->credit_cents)->toBe(4250);

    $register->assertSeeHtml('href="'.route('expenses.show', ['company' => $this->company->slug, 'expense' => $expense->id]).'"')
        ->assertSeeHtml('>View</a>');
});

it('records a card Credit as a posted journal entry that reduces the card balance', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this, $this->card->id)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->income->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineMemo', 'Merchant refund')
        ->set('inlineDeposit', '15.25')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $entry = JournalEntry::query()
        ->where('company_id', $this->company->id)
        ->where('memo', 'like', 'Credit card credit%')
        ->latest('id')
        ->firstOrFail();
    $cardLine = $entry->lines()->where('account_id', $this->card->id)->firstOrFail();

    expect($entry->isPosted())->toBeTrue()
        ->and((int) $cardLine->debit_cents)->toBe(1525)
        ->and((int) $cardLine->credit_cents)->toBe(0)
        ->and($cardLine->contact_id)->toBe($payee->id);
});

it('posts split lines for bank and credit-card register entries', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->set('inlinePayment', '45.00')
        ->set('inlineSplitLines.0.account_id', $this->expense->id)
        ->set('inlineSplitLines.0.amount', '25.00')
        ->set('inlineSplitLines.0.memo', 'Supplies')
        ->call('addInlineSplitLine')
        ->assertSet('inlineSplitLines.1.amount', '20.00')
        ->set('inlineSplitLines.1.account_id', $this->income->id)
        ->set('inlineSplitLines.1.memo', 'Adjustment')
        ->assertSet('inlinePayment', '45.00')
        ->call('toggleInlineSplit')
        ->assertSeeHtml('data-test="inline-split-summary"')
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $cheque = Cheque::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    expect($cheque->lines()->orderBy('line_order')->pluck('amount_cents')->all())->toBe([2500, 2000])
        ->and($cheque->lines()->orderBy('line_order')->pluck('description')->all())->toBe(['Supplies', 'Adjustment']);

    inlineRegisterFor($this, $this->card->id)
        ->set('inlineDate', '2026-01-15')
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '40.00')
        ->set('inlineSplitLines', [
            ['account_id' => $this->expense->id, 'amount' => '25.00', 'memo' => 'Card supplies'],
            ['account_id' => $this->income->id, 'amount' => '15.00', 'memo' => 'Card adjustment'],
        ])
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $expense = Expense::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    expect($expense->lines()->orderBy('line_order')->pluck('amount_cents')->all())->toBe([2500, 1500]);

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineDeposit', '40.00')
        ->set('inlineSplitLines', [
            ['account_id' => $this->income->id, 'amount' => '25.00', 'memo' => 'Sales'],
            ['account_id' => $this->expense->id, 'amount' => '15.00', 'memo' => 'Refund'],
        ])
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $deposit = Deposit::query()->where('company_id', $this->company->id)->latest('id')->firstOrFail();
    expect($deposit->lines()->orderBy('line_order')->pluck('amount_cents')->all())->toBe([2500, 1500]);

    inlineRegisterFor($this, $this->card->id)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineDeposit', '40.00')
        ->set('inlineSplitLines', [
            ['account_id' => $this->income->id, 'amount' => '25.00', 'memo' => 'Refund'],
            ['account_id' => $this->expense->id, 'amount' => '15.00', 'memo' => 'Fee reversal'],
        ])
        ->call('saveInlineEntry')
        ->assertHasNoErrors();

    $creditEntry = JournalEntry::query()
        ->where('company_id', $this->company->id)
        ->where('memo', 'Credit card credit')
        ->latest('id')
        ->firstOrFail();
    expect($creditEntry->lines()->count())->toBe(3)
        ->and((int) $creditEntry->lines()->where('account_id', $this->card->id)->value('debit_cents'))->toBe(4000);
});

it('shows a negative remainder when split amounts exceed the register amount', function () {
    inlineRegisterFor($this)
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->set('inlineSplitLines.0.amount', '50.00')
        ->call('addInlineSplitLine')
        ->assertSet('inlinePayment', '40.00')
        ->assertSet('inlineSplitLines.0.amount', '50.00')
        ->assertSet('inlineSplitLines.1.amount', '-10.00')
        ->assertDontSee('Allocated');
});

it('updates the main amount from split lines when the main amount was left blank', function () {
    inlineRegisterFor($this)
        ->call('toggleInlineSplit')
        ->set('inlineSplitLines.0.amount', '25.00')
        ->assertSet('inlinePayment', '25.00')
        ->call('addInlineSplitLine')
        ->set('inlineSplitLines.1.amount', '20.00')
        ->assertSet('inlinePayment', '45.00')
        ->call('removeInlineSplitLine', 1)
        ->assertSet('inlinePayment', '25.00');
});

it('removes a split line without changing the register amount', function () {
    inlineRegisterFor($this)
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->call('addInlineSplitLine')
        ->call('removeInlineSplitLine', 1)
        ->assertSet('inlinePayment', '40.00')
        ->assertSet('inlineSplitLines', [
            ['account_id' => null, 'amount' => '40.00', 'memo' => ''],
        ]);
});

it('requires exactly one of Payment or Deposit', function () {
    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->set('inlinePayment', '20.00')
        ->set('inlineDeposit', '20.00')
        ->call('saveInlineEntry')
        ->assertHasErrors(['inlineEntry']);

    expect(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse()
        ->and(Deposit::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('blocks recording split amounts that are short and reports the difference', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->set('inlineSplitLines.0.account_id', $this->expense->id)
        ->set('inlineSplitLines.0.amount', '35.00')
        ->call('saveInlineEntry')
        ->assertHasErrors(['inlineEntry'])
        ->assertSee('Split amounts are short by 5.00');

    expect(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('blocks recording split amounts that exceed the main amount and reports the difference', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->set('inlineSplitLines.0.account_id', $this->expense->id)
        ->set('inlineSplitLines.0.amount', '45.00')
        ->call('saveInlineEntry')
        ->assertHasErrors(['inlineEntry'])
        ->assertSee('Split amounts exceed the transaction amount by 5.00');

    expect(Cheque::query()->where('company_id', $this->company->id)->exists())->toBeFalse();
});

it('reverts the inline entry to its initial defaults', function () {
    $payee = inlineRegisterPayee();

    inlineRegisterFor($this)
        ->set('inlineDate', '2026-01-15')
        ->set('inlineAccountId', $this->expense->id)
        ->call('selectInlinePayee', $payee->id)
        ->set('inlineMemo', 'Supplies')
        ->set('inlinePayment', '40.00')
        ->call('toggleInlineSplit')
        ->call('revertInlineEntry')
        ->assertSet('inlineDate', $this->company->currentDateTime()->toDateString())
        ->assertSet('inlineAccountId', null)
        ->assertSet('inlinePayee', '')
        ->assertSet('inlinePayeeContactId', null)
        ->assertSet('inlinePayeeQuery', '')
        ->assertSet('inlineMemo', '')
        ->assertSet('inlinePayment', '')
        ->assertSet('inlineDeposit', '')
        ->assertSet('inlineSplitLines', [])
        ->assertSet('inlineSplitExpanded', false)
        ->assertSet('inlineSplitTotalLocked', false)
        ->assertHasNoErrors();
});
