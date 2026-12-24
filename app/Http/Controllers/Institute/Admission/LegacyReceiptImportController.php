<?php

namespace App\Http\Controllers\Institute\Admission;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentLegacyReceipt;
use App\Services\AuditLogService;
use App\Services\LegacyReceiptFileParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Imports receipts issued by the institute's PREVIOUS system and attaches them to the matching
// students as a read-only record (StudentLegacyReceipt). Nothing here creates a FeeInvoice or
// touches a wallet / journal / report — the money was collected long before this ERP, so the
// only effect is that the old receipts can be seen and printed from the student's Fee History.
//
// The upload accepts the old system's own export as-is: columns are recognised by their header
// NAME (any order, extra columns ignored), so no template is required. Semester/period is
// optional because institutes run semester, yearly, trimester or monthly courses.
class LegacyReceiptImportController extends Controller
{
    private const MAX_ROWS    = LegacyReceiptFileParser::MAX_ROWS;
    private const MAX_FILE_MB = 10;
    private const PREVIEW_TTL = 60; // minutes
    private const CHUNK       = 500;


    // ── helpers ───────────────────────────────────────────────────────────
    private function instituteId(): int
    {
        foreach (['web', 'staff'] as $guard) {
            if (auth()->guard($guard)->check()) {
                $id = auth()->guard($guard)->user()?->institute_id;
                if ($id) return (int) $id;
            }
        }
        abort(403, 'Institute context missing.');
    }

    private function ensureAccess(): void
    {
        $staff = Auth::guard('staff')->user();
        if (!$staff) return;
        abort_if(!$staff->hasPermission('admission_add'), 403, 'You are not allowed to import receipts.');
    }

    private function actorName(): string
    {
        foreach (['web', 'staff'] as $guard) {
            if (auth()->guard($guard)->check()) {
                $u = auth()->guard($guard)->user();
                return (string) ($u?->name ?? $u?->email ?? 'Institute Admin');
            }
        }
        return 'Institute Admin';
    }

    private function previewDir(): string
    {
        return storage_path('app/legacy-receipt-previews');
    }

    private function previewPath(string $token): string
    {
        return $this->previewDir() . DIRECTORY_SEPARATOR . $token . '.json';
    }

    private function batchProblemsPath(int $instituteId, string $batch): string
    {
        return storage_path('app/legacy-receipt-batches') . DIRECTORY_SEPARATOR . $instituteId . '-' . $batch . '.json';
    }

    // CSV of rows that were not imported (the client can fix them and upload again).
    private function streamProblemsCsv(array $problems)
    {
        return response()->streamDownload(function () use ($problems) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Excel Row', 'Status', 'Reason', 'Receipt No', 'Student Name', 'Father Name', 'UIN', 'Roll No', 'Paid Amount']);
            foreach ($problems as $p) {
                // Guard against formula injection when this CSV is opened in Excel.
                $cell = fn($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v;
                fputcsv($out, [$p['row'], $p['status'], $p['reason'], $cell($p['receipt_no']), $cell($p['name']), $cell($p['father']), $cell($p['uin']), $cell($p['roll']), $p['paid']]);
            }
            fclose($out);
        }, 'receipts_not_imported.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }


    // ── Upload page ───────────────────────────────────────────────────────
    public function index()
    {
        $this->ensureAccess();
        $instituteId = $this->instituteId();

        $batches = StudentLegacyReceipt::where('institute_id', $instituteId)
            ->selectRaw('import_batch, MAX(source_file) as source_file, MAX(imported_by) as imported_by, MIN(created_at) as imported_at, COUNT(*) as receipts, COUNT(DISTINCT student_id) as students, SUM(paid_amount) as total_paid')
            ->groupBy('import_batch')
            ->orderByDesc('imported_at')
            ->limit(30)
            ->get();

        return view('institute.admission.legacy-receipts.index', compact('batches') + [
            'maxRows' => self::MAX_ROWS, 'maxMb' => self::MAX_FILE_MB,
        ]);
    }

    // ── Optional template (the old system's own export works too) ──────────
    public function template()
    {
        $this->ensureAccess();

        $headers = ['Receipt No', 'Date (DD/MM/YYYY)', 'UIN', 'Roll No', 'Student UID', 'Student Name', 'Father Name',
            'Class Name', 'Semester / Year / Term (optional)', 'Payment Mode', 'Paid Amount', 'Discount', 'Fine',
            'Fee Center', 'Edu Session', 'Description', 'Submit By'];
        // 0-based columns holding identifiers -> Text format so Excel never rewrites them.
        $textCols = [0, 2, 3, 4];

        $ss = new Spreadsheet();
        $sh = $ss->getActiveSheet()->setTitle('Old Receipts');
        foreach ($headers as $i => $h) {
            $sh->setCellValue([$i + 1, 1], $h);
        }
        $last = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
        $sh->getStyle("A1:{$last}1")->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        ]);
        foreach ($textCols as $i) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sh->getStyle("{$col}2:{$col}5000")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }
        $sample = ['#0161818', '26/06/2026', '250000012345', '2024001', '', 'Sample Student', 'Sample Father',
            'B.A. PART-I', '', 'Cash', 500, 0, 0, 'Main Center', '2026-27', 'Admit card fee', 'Clerk'];
        foreach ($sample as $i => $v) {
            if (in_array($i, $textCols, true) && $v !== '') {
                $sh->setCellValueExplicit([$i + 1, 2], (string) $v, DataType::TYPE_STRING);
            } else {
                $sh->setCellValue([$i + 1, 2], $v);
            }
        }
        $sh->freezePane('A2');
        foreach (range(1, count($headers)) as $c) {
            $sh->getColumnDimensionByColumn($c)->setAutoSize(true);
        }

        $help = $ss->createSheet()->setTitle('Instructions');
        $lines = [
            ['Column', 'Notes'],
            ['Required', 'Receipt No, Paid Amount, and at least one of: UIN / Roll No / Student UID / Student Name (UIN is the most reliable).'],
            ['Matching', 'A student is matched by Student UID, else UIN, else Roll No + Name, else Name + Father Name. Rows that match nobody (or more than one student) are NOT imported and can be downloaded from the preview.'],
            ['Semester / Year / Term', 'OPTIONAL. Leave blank if the old system has no such column. A plain number is saved as it is (e.g. "2"); text like "Semester 2" or "Jan" is kept as typed.'],
            ['Edu Session', 'Text such as 2026-27. Linked to your academic session automatically when the name matches.'],
            ['Your own export', 'You can also upload the old system\'s export directly — columns are recognised by header name, in any order. Extra columns are ignored.'],
            ['Text format', 'Receipt No / UIN / Roll No / Student UID must stay in TEXT format so long numbers are not changed to 2.5E+09.'],
            ['Safe to repeat', 'Uploading the same receipts again never creates duplicates. A whole upload can be removed from the batch list.'],
        ];
        foreach ($lines as $r => $row) {
            $help->setCellValue('A' . ($r + 1), $row[0]);
            $help->setCellValue('B' . ($r + 1), $row[1]);
        }
        $help->getColumnDimension('A')->setWidth(26);
        $help->getColumnDimension('B')->setWidth(110);
        $ss->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($ss) {
            (new Xlsx($ss))->save('php://output');
        }, 'old_receipts_template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // ── Preview: parse, match students, store the result in a temp file ────
    public function preview(Request $request)
    {
        $this->ensureAccess();
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:' . (self::MAX_FILE_MB * 1024)],
        ]);
        $instituteId = $this->instituteId();
        @set_time_limit(300);

        $parsed = (new LegacyReceiptFileParser())->parse($request->file('file')->getRealPath(), $instituteId);
        if (isset($parsed['error'])) {
            return back()->withErrors(['file' => $parsed['error']]);
        }
        ['matched' => $matched, 'problems' => $problems, 'counts' => $counts, 'total' => $total] = $parsed;

        // ── Park the result in a temp file (rows are too many for the session) ──
        File::ensureDirectoryExists($this->previewDir());
        foreach (File::files($this->previewDir()) as $old) { // housekeeping
            if ($old->getMTime() < now()->subHours(3)->timestamp) @unlink($old->getPathname());
        }
        $token = Str::random(40);
        file_put_contents($this->previewPath($token), json_encode([
            'institute_id' => $instituteId,
            'expires_at'   => now()->addMinutes(self::PREVIEW_TTL)->timestamp,
            'source_file'  => mb_substr($request->file('file')->getClientOriginalName(), 0, 190),
            'matched'      => $matched,
            'problems'     => $problems,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return view('institute.admission.legacy-receipts.preview', [
            'token'      => $token,
            'counts'     => $counts,
            'total'      => $total,
            'sample'     => array_slice($matched, 0, 50),
            'problems'   => array_slice($problems, 0, 100),
            'problemCount' => count($problems),
            'sourceFile' => $request->file('file')->getClientOriginalName(),
            'hasPeriod'  => $parsed['hasPeriod'],
            'hasSession' => $parsed['hasSession'],
        ]);
    }

    private function loadPreview(string $token, int $instituteId): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $token) || !is_file($this->previewPath($token))) {
            return null;
        }
        $data = json_decode((string) file_get_contents($this->previewPath($token)), true);
        if (!is_array($data) || ($data['institute_id'] ?? 0) !== $instituteId || ($data['expires_at'] ?? 0) < now()->timestamp) {
            return null;
        }
        return $data;
    }

    // ── Rows that were NOT imported, as a CSV the client can fix and re-upload ──
    public function problems(string $token)
    {
        $this->ensureAccess();
        $data = $this->loadPreview($token, $this->instituteId());
        abort_if(!$data, 404, 'Preview expired. Please upload the file again.');

        return $this->streamProblemsCsv($data['problems']);
    }

    // ── Import the matched rows. Idempotent (unique key + insertOrIgnore), so a retry or a
    // double click can never create a second copy of a receipt. ──────────────────────────
    public function import(Request $request)
    {
        $this->ensureAccess();
        $request->validate(['token' => ['required', 'string', 'size:40']]);
        $instituteId = $this->instituteId();
        @set_time_limit(600);
        ignore_user_abort(true);

        $data = $this->loadPreview($request->token, $instituteId);
        if (!$data) {
            return redirect()->route('admissions.legacy-receipts.index')
                ->withErrors(['file' => 'This preview has expired, or was already imported. Check the batch list below, or upload the file again.']);
        }

        $batch = 'LR' . now()->format('ymdHis') . strtoupper(Str::random(4));
        $actor = $this->actorName();
        $now   = now();
        $inserted = 0;

        foreach (array_chunk($data['matched'], self::CHUNK) as $chunk) {
            $rows = array_map(fn($r) => [
                'institute_id'        => $instituteId,
                'student_id'          => $r['student_id'],
                'receipt_no'          => $r['receipt_no'],
                'receipt_date'        => $r['receipt_date'],
                'payment_mode'        => $r['payment_mode'],
                'paid_amount'         => $r['paid_amount'],
                'discount'            => $r['discount'],
                'fine'                => $r['fine'],
                'fee_center'          => $r['fee_center'],
                'session_name'        => $r['session_name'],
                'academic_session_id' => $r['academic_session_id'],
                'period'              => $r['period'],
                'class_name'          => $r['class_name'],
                'description'         => $r['description'],
                'submitted_by'        => $r['submitted_by'],
                'import_batch'        => $batch,
                'source_file'         => $data['source_file'] ?? null,
                'imported_by'         => $actor,
                'raw'                 => json_encode(['excel_row' => $r['row'], 'matched_by' => $r['matched_by']]),
                'created_at'          => $now,
                'updated_at'          => $now,
            ], $chunk);

            $inserted += (int) DB::table('student_legacy_receipts')->insertOrIgnore($rows);
        }

        // Keep the rows that were NOT imported with the batch, so they can be reviewed later.
        if (!empty($data['problems'])) {
            File::ensureDirectoryExists(dirname($this->batchProblemsPath($instituteId, $batch)));
            file_put_contents($this->batchProblemsPath($instituteId, $batch), json_encode($data['problems'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }

        @unlink($this->previewPath($request->token));

        AuditLogService::log($instituteId, 'admission', 'legacy_receipts_imported',
            "Imported {$inserted} old-system receipt(s) from \"" . ($data['source_file'] ?? 'file') . "\" (batch {$batch}).",
            null, ['batch' => $batch, 'imported' => $inserted, 'not_imported' => count($data['problems'])]);

        return redirect()->route('admissions.legacy-receipts.index')
            ->with('success', "{$inserted} old receipt(s) saved against their students (batch {$batch}). They now appear under each student's Fee History → Previous System Receipts.");
    }

    // ── Details of one earlier upload: its receipts + the rows that were not imported ──
    public function showBatch(Request $request, string $batch)
    {
        $this->ensureAccess();
        abort_if(!preg_match('/^LR[0-9A-Z]{10,20}$/', $batch), 404);
        $instituteId = $this->instituteId();

        $base = StudentLegacyReceipt::where('institute_id', $instituteId)->where('import_batch', $batch);
        abort_if(!(clone $base)->exists(), 404, 'This upload no longer exists (it may have been removed).');

        $summary = (clone $base)->selectRaw('MAX(source_file) as source_file, MAX(imported_by) as imported_by, MIN(created_at) as imported_at, COUNT(*) as receipts, COUNT(DISTINCT student_id) as students, SUM(paid_amount) as total_paid')->first();

        $query = (clone $base)->with('student:id,name,student_uid,father_name');
        if ($request->filled('q')) {
            $q = trim((string) $request->q);
            $query->where(function ($w) use ($q) {
                $w->where('receipt_no', 'like', "%{$q}%")
                  ->orWhereHas('student', fn($s) => $s->where('name', 'like', "%{$q}%")->orWhere('student_uid', 'like', "%{$q}%"));
            });
        }
        $receipts = $query->orderBy('receipt_date')->orderBy('id')->paginate(50)->withQueryString();

        $notImported = 0;
        $path = $this->batchProblemsPath($instituteId, $batch);
        if (is_file($path)) {
            $notImported = count(json_decode((string) file_get_contents($path), true) ?: []);
        }

        return view('institute.admission.legacy-receipts.batch', compact('batch', 'summary', 'receipts', 'notImported'));
    }

    public function batchProblems(string $batch)
    {
        $this->ensureAccess();
        abort_if(!preg_match('/^LR[0-9A-Z]{10,20}$/', $batch), 404);
        $path = $this->batchProblemsPath($this->instituteId(), $batch);
        abort_if(!is_file($path), 404, 'No "not imported" list was kept for this upload.');

        return $this->streamProblemsCsv(json_decode((string) file_get_contents($path), true) ?: []);
    }

    // ── Undo a whole upload. Safe: only touches this read-only record. ───────
    public function destroyBatch(Request $request, string $batch)
    {
        $this->ensureAccess();
        abort_if(!preg_match('/^LR[0-9A-Z]{10,20}$/', $batch), 404);
        $instituteId = $this->instituteId();

        $deleted = StudentLegacyReceipt::where('institute_id', $instituteId)->where('import_batch', $batch)->delete();
        @unlink($this->batchProblemsPath($instituteId, $batch));

        AuditLogService::log($instituteId, 'admission', 'legacy_receipts_batch_deleted',
            "Removed {$deleted} old-system receipt(s) of batch {$batch}.", null, ['batch' => $batch, 'deleted' => $deleted]);

        return redirect()->route('admissions.legacy-receipts.index')
            ->with('success', "Batch {$batch} removed ({$deleted} receipts). Nothing else was affected.");
    }
}
