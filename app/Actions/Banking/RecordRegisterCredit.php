<?php

namespace App\Actions\Banking;

use App\Enums\AccountSubtype;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Company;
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

    public function handle(Account $cardAccount, int $categoryAccountId, string $date, int $amountCents, ?string $memo): JournalEntry
    {
        return DB::transaction(function () use ($cardAccount, $categoryAccountId, $date, $amountCents, $memo): JournalEntry {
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

            $category = Account::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->selectableForItemAccount()
                ->find($categoryAccountId);

            if ($category === null || $category->id === $cardAccount->id) {
                throw new PostingValidationException(__('Choose an active category account other than the credit card.'));
            }

            if ($amountCents <= 0) {
                throw new PostingValidationException(__('Enter an amount greater than zero.'));
            }

            $this->currencyGuard->assertCategoriesFit($cardAccount, [$categoryAccountId]);

            $entryDate = CarbonImmutable::parse($date);
            $foreignCurrency = ! $company->isHomeCurrency($cardAccount->currency_code);
            $currency = $foreignCurrency ? mb_strtoupper((string) $cardAccount->currency_code) : null;
            $rate = $foreignCurrency
                ? $this->exchangeRates->rateFor($company, (string) $currency, $entryDate)
                : '1';
            $homeCents = Currency::toHomeCents($amountCents, $rate);
            $detail = trim((string) $memo);
            $lineMemo = $detail === '' ? __('Credit card credit') : __('Credit card credit: :memo', ['memo' => $detail]);

            $entry = JournalEntry::query()->create([
                'company_id' => $company->id,
                'entry_no' => $this->entryNumbers->next($company),
                'entry_date' => $entryDate->toDateString(),
                'memo' => $lineMemo,
            ]);

            $entry->lines()->create([
                'account_id' => $cardAccount->id,
                'debit_cents' => $homeCents,
                'credit_cents' => 0,
                'memo' => $lineMemo,
                'line_order' => 0,
                ...Currency::lineMemo($currency, $rate, $amountCents, 0),
            ]);

            $entry->lines()->create([
                'account_id' => $category->id,
                'debit_cents' => 0,
                'credit_cents' => $homeCents,
                'memo' => $lineMemo,
                'line_order' => 1,
                ...Currency::lineMemo($currency, $rate, 0, $amountCents),
            ]);

            return $this->poster->post($entry);
        });
    }
}
