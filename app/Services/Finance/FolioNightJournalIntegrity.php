<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class FolioNightJournalIntegrity
{
    public function verify(int $hotelId, object $assessment): void
    {
        try {
            $plan = (new FolioNightJournalPlan())->build((int) $assessment->gross_minor,
                (int) $assessment->folio_credit_minor, (int) $assessment->vat_minor,
                (int) $assessment->room_revenue_minor, (int) $assessment->payable_minor);
        } catch (InvalidArgumentException $e) {
            $this->fail($e->getMessage());
        }
        $this->verifyJournal($hotelId, $assessment->source_journal_id, 'folio_deferred',
            'folio-entry-'.(int) $assessment->folio_entry_id, $plan['source']);
        $this->verifyJournal($hotelId, $assessment->benefit_journal_id, 'folio_benefit',
            (string) $assessment->id, $plan['benefit']);
        $this->verifyJournal($hotelId, $assessment->vat_journal_id, 'vat_liability',
            (string) $assessment->id, $plan['vat']);
    }

    private function verifyJournal(int $hotelId, mixed $journalId, string $type, string $reference, array $expected): void
    {
        $matching = DB::table('financial_posting_journals')->where('hotel_id', $hotelId)
            ->where('source_type', $type)->where('source_reference', $reference)->get();
        if ($expected === []) {
            if ($journalId !== null || $matching->isNotEmpty()) $this->fail('Unexpected zero-amount folio journal.');
            return;
        }
        if ($journalId === null || $matching->count() !== 1) $this->fail('Missing or duplicate original folio journal.');
        $journal = $matching->first();
        if ((int) $journal->id !== (int) $journalId || $journal->currency !== 'PHP' || $journal->reverses_journal_id !== null
            || DB::table('financial_posting_journals')->where('hotel_id', $hotelId)
                ->where('reverses_journal_id', $journalId)->exists()) {
            $this->fail('Original folio journal identity or reversal status is invalid.');
        }
        $actual = DB::table('financial_posting_lines')->where('journal_id', $journalId)
            ->orderBy('line_number')->get()->map(fn ($line) => [
                'account_code' => $line->account_code, 'debit_minor' => (int) $line->debit_minor,
                'credit_minor' => (int) $line->credit_minor,
            ])->all();
        if ($actual !== $expected) $this->fail('Original folio journal amounts do not match the approved assessment.');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['source_journal_id' => $message]);
    }
}
