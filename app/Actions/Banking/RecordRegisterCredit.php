<?php

namespace App\Actions\Banking;

use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Services\Banking\StatementLineCurrencyGuard;
use App\Services\Currency\ExchangeRateService;
use App\Services\Posting\EntryNumberGenerator;
use App\Services\Posting\JournalPoster;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Record a credit into a credit-card account as a posted journal entry.
 */
final class RecordRegisterCredit
{
    public function __construct(
        private readonly EntryNumberGenerator $entryNumbers,
        private readonly ExchangeRateService $exchangeRates,
        private readonly JournalPoster $poster,
        private readonly StatementLineCurrencyGuard $currencyGuard,
    ) {}

    /**
     * @param  list<array{account_id: int, amount_cents: int, memo?: ?string}>  $categoryLines
     */
    public function handle(Account $cardAccount, array $categoryLines, string $date, ?string $memo, ?int $payeeContactId = null): JournalEntry
    {
        return DB::transaction(function () use ($cardAccount, $categoryLines, $date, $memo, $payeeContactId): JournalEntry {
            $company = app('current_company');
            if (! $company instanceof Company || (int) $cardAccount->company_id !== (int) $company->id) {
                throw new PostingValidationException(__('Choose a credit-card account in this organization.'));
            }

            $cardAccount = Account::query()
                ->whereBelongsTo($company)
                ->where('is_active', true)
                ->where('subtype', AccountSubtype::CreditCard->value)
                ->find($cardAccount->id);

            if ($cardAccount === null) {
                throw new PostingValidationException(__('Choose an active credit-card account.'));
            }

            $payee = $payeeContactId !== null
                ? Contact::query()
                    ->where('company_id', $company->id)
                    ->where('is_active', true)
                    ->where(fn ($query) => $query
                        ->where('is_vendor', true)
                        ->orWhere('is_employee', true)
                        ->orWhere('is_customer', true)
                        ->orWhere('is_other_name', true))
                    ->find($payeeContactId)
                : null;

            if ($payeeContactId !== null && $payee === null) {
                throw new PostingValidationException(__('Choose an active payee from this organization.'));
            }

            $categoryAccountIds = [];
            foreach ($categoryLines as $line) {
                if (! is_array($line)) {
                    throw new PostingValidationException(__('Choose active category accounts other than the credit card.'));
                }

                $accountId = filter_var($line['account_id'] ?? null, FILTER_VALIDATE_INT);
                $amountCents = filter_var($line['amount_cents'] ?? null, FILTER_VALIDATE_INT);
                if ($accountId === false || $accountId <= 0 || $amountCents === false || $amountCents <= 0) {
                    throw new PostingValidationException(__('Every split needs a valid account and an amount greater than zero.'));
                }

                $categoryAccountIds[] = $accountId;
            }
            $categoryAccountIds = array_values(array_unique($categoryAccountIds));

            $categories = Account::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->selectableForItemAccount()
                ->whereKeyNot($cardAccount->id)
                ->whereIn('id', $categoryAccountIds)
                ->get()
                ->keyBy('id');

            if ($categoryLines === [] || $categories->count() !== count($categoryAccountIds)) {
                throw new PostingValidationException(__('Choose active category accounts other than the credit card.'));
            }

            $this->currencyGuard->assertCategoriesFit($cardAccount, $categoryAccountIds);

            $entryDate = CarbonImmutable::parse($date);
            $foreignCurrency = ! $company->isHomeCurrency($cardAccount->currency_code);
            $currency = $foreignCurrency ? mb_strtoupper((string) $cardAccount->currency_code) : null;
            $rate = $foreignCurrency
                ? $this->exchangeRates->rateFor($company, (string) $currency, $entryDate)
                : '1';
            $detail = trim((string) $memo);
            $entryMemo = $detail === '' ? __('Credit card credit') : __('Credit card credit: :memo', ['memo' => $detail]);
            $homeCents = 0;
            $foreignCents = 0;
            $lines = [];

            foreach ($categoryLines as $line) {
                $amountCents = (int) $line['amount_cents'];
                $lineHomeCents = Currency::toHomeCents($amountCents, $rate);
                $lineDetail = trim((string) ($line['memo'] ?? $memo));
                $lineMemo = $lineDetail === '' ? __('Credit card credit') : __('Credit card credit: :memo', ['memo' => $lineDetail]);

                $homeCents += $lineHomeCents;
                $foreignCents += $amountCents;
                $lines[] = [
                    'account_id' => (int) $line['account_id'],
                    'amount_cents' => $amountCents,
                    'home_cents' => $lineHomeCents,
                    'memo' => $lineMemo,
                ];
            }

            $entry = JournalEntry::query()->create([
                'company_id' => $company->id,
                'entry_no' => $this->entryNumbers->next($company),
                'entry_date' => $entryDate->toDateString(),
                'memo' => $entryMemo,
            ]);

            $entry->lines()->create([
                'account_id' => $cardAccount->id,
                'debit_cents' => $homeCents,
                'credit_cents' => 0,
                'contact_id' => $payee?->id,
                'memo' => $entryMemo,
                'line_order' => 0,
                ...Currency::lineMemo($currency, $rate, $foreignCents, 0),
            ]);

            foreach ($lines as $index => $line) {
                $entry->lines()->create([
                    'account_id' => $line['account_id'],
                    'debit_cents' => 0,
                    'credit_cents' => $line['home_cents'],
                    'memo' => $line['memo'],
                    'line_order' => $index + 1,
                    ...Currency::lineMemo($currency, $rate, 0, $line['amount_cents']),
                ]);
            }

            return $this->poster->post($entry);
        });
    }
}
