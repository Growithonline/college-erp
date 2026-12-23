<?php

namespace App\Console\Commands;

use App\Models\Institute;
use App\Services\BulkImportJournalRepairService;
use Illuminate\Console\Command;

// Posts the accounting entries that Bulk Import Pending Review could not record at approval
// time. Dry-run by default; pass --apply to actually post. Safe to re-run (idempotent).
class RepairBulkImportJournal extends Command
{
    protected $signature = 'bulk-import:repair-journal {--institute=} {--apply}';

    protected $description = 'List (default) or post (--apply) missing accounting entries for bulk-import previous dues';

    public function handle(): int
    {
        $ids = $this->option('institute')
            ? [(int) $this->option('institute')]
            : Institute::pluck('id')->all();

        $apply = (bool) $this->option('apply');
        $totalMissing = 0;

        foreach ($ids as $instituteId) {
            $missing = BulkImportJournalRepairService::missing($instituteId);
            if ($missing->isEmpty()) {
                continue;
            }
            $totalMissing += $missing->count();

            $this->line("\nInstitute #{$instituteId}: {$missing->count()} missing entr" . ($missing->count() === 1 ? 'y' : 'ies'));
            $this->table(
                ['student', 'uid', 'semester', 'amount', 'session', 'date'],
                $missing->map(fn($d) => [$d['student']->name, $d['student']->student_uid, $d['semester'], number_format($d['amount'], 2), $d['session_id'], $d['date']])->all()
            );

            if (!$apply) {
                continue;
            }

            $result = BulkImportJournalRepairService::repair($instituteId);
            if ($result['issue']) {
                $this->error("Skipped — {$result['issue']}.");
                continue;
            }
            $this->info("Posted {$result['posted']}, failed {$result['failed']}.");
            foreach ($result['failures'] as $f) {
                $this->warn("  failed: {$f}");
            }
        }

        if ($totalMissing === 0) {
            $this->info('Nothing missing.');
        } elseif (!$apply) {
            $this->comment('Dry run only — re-run with --apply to post these entries.');
        }

        return self::SUCCESS;
    }
}
