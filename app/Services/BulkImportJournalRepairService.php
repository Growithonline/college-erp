<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\Student;
use App\Models\StudentTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

// Finds — and posts — the accounting entries that Bulk Import Pending Review could not
// record at approval time (e.g. a missing "Fees Receivable" mapping or account 5000).
// The student wallet debit ("Previous Due (Semester N) — ... Excel Import") is the source
// of truth for which dues exist; a due is "missing" when no journal entry with the
// matching entry_key exists yet. Posting is idempotent: JournalService::post() returns the
// existing entry for a repeated entry_key, so running this twice never double-books.
//
// Limitation: the reviewer's chosen historical session is not stored anywhere, so the
// repaired entry is booked in the session of the wallet debit (the student's current
// session) and dated with the debit's own date.
class BulkImportJournalRepairService
{
    private const SUMMARY_TTL_SECONDS = 600;

    // Dashboard banner data. The full scan loads every bulk-imported student's wallet debits, so
    // it is cached (any cache driver — no Redis needed) and cleared whenever an approval or a
    // repair changes the answer.
    /** @return array{count: int, amount: float, issue: ?string} */
    public static function summary(int $instituteId): array
    {
        return Cache::remember(self::summaryKey($instituteId), self::SUMMARY_TTL_SECONDS, function () use ($instituteId) {
            $missing = self::missing($instituteId);
            return [
                'count'  => $missing->count(),
                'amount' => round((float) $missing->sum('amount'), 2),
                'issue'  => $missing->isNotEmpty() ? JournalService::bulkImportOpeningBalanceIssue($instituteId) : null,
            ];
        });
    }

    public static function forgetSummary(int $instituteId): void
    {
        Cache::forget(self::summaryKey($instituteId));
    }

    private static function summaryKey(int $instituteId): string
    {
        return 'bulk_import_missing_journal:' . $instituteId;
    }

    /** @return Collection<int, array{student: Student, semester: int, amount: float, session_id: int, date: string}> */
    public static function missing(int $instituteId): Collection
    {
        $students = Student::where('institute_id', $instituteId)
            ->where('is_bulk_import', true)
            ->where('status', '!=', 'pending')
            ->get(['id', 'institute_id', 'student_uid', 'name'])
            ->keyBy('id');

        if ($students->isEmpty()) {
            return collect();
        }

        $txns = StudentTransaction::whereIn('student_id', $students->keys())
            ->where('type', StudentTransaction::DEBIT)
            ->where('des', 'like', 'Previous Due (Semester %')
            ->where('des', 'like', '%Fee details updated via Excel Import%')
            ->orderBy('id')
            ->get(['student_id', 'academic_session_id', 'des', 'debit', 'date']);

        // One entry per student + semester (the entry_key granularity).
        $dues = [];
        foreach ($txns as $t) {
            if (!preg_match('/^Previous Due \(Semester (\d+)\)/', (string) $t->des, $m)) {
                continue;
            }
            $key = $t->student_id . '|' . (int) $m[1];
            $dues[$key] ??= [
                'student'    => $students[$t->student_id],
                'semester'   => (int) $m[1],
                'amount'     => 0.0,
                'session_id' => (int) $t->academic_session_id,
                'date'       => $t->date ? (string) \Illuminate\Support\Carbon::parse($t->date)->toDateString() : now()->toDateString(),
            ];
            $dues[$key]['amount'] = round($dues[$key]['amount'] + (float) $t->debit, 2);
        }

        if (!$dues) {
            return collect();
        }

        $keys = collect($dues)->map(fn($d) => JournalService::bulkImportOpeningEntryKey($d['student']->id, $d['semester']))->all();
        $existing = JournalEntry::where('institute_id', $instituteId)
            ->whereIn('entry_key', $keys)
            ->pluck('entry_key')
            ->flip();

        return collect($dues)
            ->filter(fn($d) => $d['amount'] > 0 && !isset($existing[JournalService::bulkImportOpeningEntryKey($d['student']->id, $d['semester'])]))
            ->values();
    }

    /**
     * @return array{posted: int, failed: int, issue: ?string, failures: array<int, string>}
     */
    public static function repair(int $instituteId): array
    {
        $issue = JournalService::bulkImportOpeningBalanceIssue($instituteId);
        if ($issue) {
            return ['posted' => 0, 'failed' => 0, 'issue' => $issue, 'failures' => []];
        }

        $posted = 0;
        $failures = [];
        foreach (self::missing($instituteId) as $d) {
            $entry = JournalService::safePostBulkImportOpeningBalance(
                $d['student'], $d['semester'], 'Semester ' . $d['semester'], $d['amount'], $d['session_id'], $d['date']
            );
            if ($entry) {
                $posted++;
            } else {
                $failures[] = "{$d['student']->name} ({$d['student']->student_uid}) — Semester {$d['semester']}";
            }
        }

        self::forgetSummary($instituteId);

        return ['posted' => $posted, 'failed' => count($failures), 'issue' => null, 'failures' => $failures];
    }
}
