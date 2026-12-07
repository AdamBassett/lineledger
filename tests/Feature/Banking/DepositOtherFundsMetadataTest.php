<?php

use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\DepositStatus;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\JournalLine;
use App\Models\PaymentMethod;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);

    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->where('is_active', true)->orderBy('code')->firstOrFail();
});

afterEach(function () {
    app()->forgetInstance('current_company');
});

it('shows a blank direct-funds line but does not save it until populated', function () {
    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->assertSet('otherLines.0.account_id', null)
        ->assertSet('otherLines.0.contact_id', null)
        ->assertSet('otherLines.0.payment_method_id', null)
        ->assertSet('otherLines.0.reference', '')
        ->assertSet('otherLines.0.amount', '')
        ->assertSeeHtml('data-test="other-line-customer"')
        ->assertSeeHtml('data-test="other-line-payment-method"')
        ->call('save')
        ->assertHasErrors('deposit');

    expect(Deposit::query()->count())->toBe(0);
});

it('offers customers as received-from choices and records the customer and payment method', function () {
    $customer = Contact::create([
        'display_name' => 'Equipment Customer',
        'is_customer' => true,
        'is_active' => true,
    ]);
    $vendor = Contact::create([
        'display_name' => 'Equipment Supplier',
        'is_vendor' => true,
        'is_active' => true,
    ]);
    $method = PaymentMethod::create([
        'name' => 'Wire transfer',
        'is_active' => true,
    ]);
    $reference = 'CHK-105';

    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->assertSeeText($customer->display_name)
        ->assertDontSeeText($vendor->display_name)
        ->set('bank_account_id', $this->bank->id)
        ->set('otherLines.0.account_id', $this->income->id)
        ->set('otherLines.0.contact_id', $customer->id)
        ->set('otherLines.0.payment_method_id', $method->id)
        ->set('otherLines.0.reference', $reference)
        ->set('otherLines.0.description', 'Equipment rebate')
        ->set('otherLines.0.amount', '125.00')
        ->call('save')
        ->assertHasNoErrors();

    $deposit = Deposit::query()->with('lines')->sole();
    $line = $deposit->lines->sole();
    $journalLine = JournalLine::query()
        ->where('journal_entry_id', $deposit->journal_entry_id)
        ->where('account_id', $this->income->id)
        ->sole();

    expect($deposit->status)->toBe(DepositStatus::Posted)
        ->and($line->contact_id)->toBe($customer->id)
        ->and($line->payment_method_id)->toBe($method->id)
        ->and($line->reference)->toBe($reference)
        ->and($line->description)->toBe('Equipment rebate')
        ->and((int) $journalLine->contact_id)->toBe($customer->id);

    Livewire::test('pages::deposits.show', ['company' => $this->company, 'deposit' => $deposit])
        ->assertSeeText($customer->display_name)
        ->assertSeeText($reference)
        ->assertSeeText($method->displayName());
});

it('allows a populated other deposit line without a reference', function () {
    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id)
        ->set('otherLines.0.account_id', $this->income->id)
        ->set('otherLines.0.amount', '125.00')
        ->call('save')
        ->assertHasNoErrors();

    expect(Deposit::query()->with('lines')->sole()->lines->sole()->reference)->toBeNull();
});

it('rejects a vendor as the received-from contact', function () {
    $vendor = Contact::create([
        'display_name' => 'Equipment Supplier',
        'is_vendor' => true,
        'is_active' => true,
    ]);

    Livewire::test('pages::deposits.form', ['company' => $this->company])
        ->set('bank_account_id', $this->bank->id)
        ->set('otherLines.0.account_id', $this->income->id)
        ->set('otherLines.0.contact_id', $vendor->id)
        ->set('otherLines.0.amount', '125.00')
        ->call('save')
        ->assertHasErrors('otherLines.0.contact_id');

    expect(Deposit::query()->count())->toBe(0);
});
