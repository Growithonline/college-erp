<?php

namespace App\Http\Controllers\Institute\Admission;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Student;
use App\Models\StudentLegacyReceipt;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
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
    private const MAX_ROWS    = 10000;
    private const MAX_FILE_MB = 10;
    private const PREVIEW_TTL = 60; // minutes
    private const CHUNK       = 500;

    // field => normalised header names (lower-case, letters+digits only) that mean it.
    private const HEADER_ALIASES = [
        'receipt_no'  => ['receiptno', 'receiptnumber', 'receipt', 'recno', 'receiptid', 'invoiceno', 'invoicenumber'],
        'date'        => ['date', 'receiptdate', 'paymentdate', 'paiddate', 'feedate', 'depositdate'],
        'student_uid' => ['studentuid', 'uid', 'studentid', 'erpid'],
        'uin'         => ['uin', 'uinno', 'uinnumber'],
        'roll'        => ['rollno', 'rollnumber', 'roll'],
        'name'        => ['studentname', 'name', 'nameofstudent'],
        'father'      => ['fathername', 'father', 'fathersname'],
        'class'       => ['classname', 'class', 'course', 'coursename'],
        'period'      => ['semester', 'sem', 'year', 'term', 'trimester', 'period', 'month', 'coursepart'],
        'mode'        => ['paymentmode', 'mode', 'paymentmethod', 'paymenttype'],
        'paid'        => ['paidamount', 'paid', 'amount', 'amountpaid', 'totalpaid', 'receivedamount'],
        'discount'    => ['discount', 'concession'],
        'fine'        => ['fine', 'latefee', 'penalty'],
        'center'      => ['feecenter', 'center', 'centre', 'branch'],
        'session'     => ['edusession', 'session', 'academicsession', 'sessionyear', 'educationsession'],
        'description' => ['description', 'remarks', 'remark', 'narration', 'particulars', 'feehead'],
        'by'          => ['submitby', 'submittedby', 'collectedby', 'receivedby', 'cashier'],
    ];

    // Fields read as exact text (never Excel's display format): long ids lose digits otherwise.
    private const TEXT_FIELDS = ['receipt_no', 'student_uid', 'uin', 'roll'];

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

    private function norm(?string $v): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower((string) $v));
    }

    private function normName(?string $v): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z ]/', ' ', strtolower((string) $v))));
    }

    private function cleanText(mixed $v): string
    {
        return trim(strip_tags((string) ($v ?? '')));
    }

    // Exact text of an identifier cell (see StudentBulkImportController::exactText()).
    private function exactText(mixed $raw): string
    {
        if (is_int($raw)) return (string) $raw;
        if (is_float($raw) && is_finite($raw) && floor($raw) === $raw && abs($raw) < 1e15) return sprintf('%.0f', $raw);
        return trim((string) ($raw ?? ''));
    }

    private function money(mixed $raw): ?float
    {
        if ($raw === null || $raw === '') return 0.0;
        if (is_int($raw) || is_float($raw)) return round((float) $raw, 2);
        $s = str_replace([',', '₹', ' '], '', (string) $raw);
        return is_numeric($s) ? round((float) $s, 2) : null;
    }

    private function parseDate(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') return null;
        if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric($raw))) {
            if ((float) $raw > 1000) {
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $raw)->format('Y-m-d');
                } catch (\Throwable) {
                    return null;
                }
            }
            return null;
        }
        $value = trim((string) $raw);
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'd-m-y', 'Y/m/d', 'd.m.Y'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $value);
            if ($dt && $dt->format($fmt) === $value) return $dt->format('Y-m-d');
        }
        return null;
    }

    // "Semester" + 2 -> "Semester 2"; a text value ("Jan", "Year 1") is kept as typed.
    private function periodLabel(string $header, mixed $raw): ?string
    {
        $v = $this->exactText($raw);
        if ($v === '' ) return null;
        if (is_numeric($v)) {
            $label = match ($header) {
                'semester', 'sem'            => 'Semester',
                'year', 'coursepart'         => 'Year',
                'term', 'trimester'          => 'Term',
                'month'                      => 'Month',
                default                      => 'Period',
            };
            return "{$label} {$v}";
        }
        return mb_substr($v, 0, 60);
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

        $realPath = $request->file('file')->getRealPath();
        try {
            $reader = IOFactory::createReaderForFile($realPath, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($realPath)->getSheet(0);
            $grid  = $sheet->toArray(null, true, false, false); // raw values
        } catch (\Throwable $e) {
            return back()->withErrors(['file' => 'Could not read file. Make sure it is a valid Excel file.']);
        }

        // ── Find the header row (first 10 rows) and map columns by header name ──
        $headerRow = null;
        $map = [];            // field => column index
        $periodHeader = 'period';
        foreach (array_slice($grid, 0, 10, true) as $r => $cells) {
            $found = [];
            foreach ($cells as $c => $label) {
                $n = $this->norm((string) $label);
                if ($n === '') continue;
                foreach (self::HEADER_ALIASES as $field => $aliases) {
                    if (in_array($n, $aliases, true) && !isset($found[$field])) {
                        $found[$field] = $c;
                        if ($field === 'period') $periodHeader = $n;
                    }
                }
            }
            if (count($found) >= 3 && isset($found['receipt_no'])) {
                $headerRow = $r;
                $map = $found;
                break;
            }
        }

        if ($headerRow === null) {
            return back()->withErrors(['file' => 'Could not find the header row. The file needs at least "Receipt No", "Paid Amount" and a student identifier column (UIN / Roll No / Student Name). Download the template to see the expected headers.']);
        }
        $missing = [];
        if (!isset($map['paid'])) $missing[] = 'Paid Amount';
        if (!isset($map['uin']) && !isset($map['roll']) && !isset($map['student_uid']) && !isset($map['name'])) {
            $missing[] = 'a student column (UIN / Roll No / Student UID / Student Name)';
        }
        if ($missing) {
            return back()->withErrors(['file' => 'Missing column(s): ' . implode(', ', $missing) . '.']);
        }

        $dataRows = array_slice($grid, $headerRow + 1, null, true);
        $dataRows = array_filter($dataRows, fn($r) => !empty(array_filter($r, fn($v) => trim((string) $v) !== '')));
        if (empty($dataRows)) {
            return back()->withErrors(['file' => 'No receipt rows found below the header.']);
        }
        if (count($dataRows) > self::MAX_ROWS) {
            return back()->withErrors(['file' => 'File has ' . count($dataRows) . ' rows. Maximum is ' . self::MAX_ROWS . ' per file — please split it.']);
        }

        // ── Student lookup maps (this institute only) ───────────────────────
        $byUid = $byUin = $byRollName = $byNameFather = [];
        Student::where('institute_id', $instituteId)
            ->get(['id', 'student_uid', 'name', 'father_name', 'uin_no', 'roll_no'])
            ->each(function ($s) use (&$byUid, &$byUin, &$byRollName, &$byNameFather) {
                $name = $this->normName($s->name);
                if ($s->student_uid) $byUid[strtolower(trim($s->student_uid))][] = $s->id;
                if ($s->uin_no)  $byUin[$this->norm($s->uin_no)][] = $s->id;
                if ($s->roll_no) $byRollName[$this->norm($s->roll_no) . '|' . $name][] = $s->id;
                if ($s->father_name) $byNameFather[$name . '|' . $this->normName($s->father_name)][] = $s->id;
            });
        $studentInfo = Student::where('institute_id', $instituteId)->pluck('name', 'id');

        $sessionsByName = AcademicSession::where('institute_id', $instituteId)->get(['id', 'name'])
            ->mapWithKeys(fn($s) => [$this->norm($s->name) => $s->id]);

        $existingKeys = StudentLegacyReceipt::where('institute_id', $instituteId)
            ->get(['student_id', 'receipt_no'])
            ->mapWithKeys(fn($r) => [$r->student_id . '|' . $r->receipt_no => true])->all();

        $get = function (array $cells, string $field) use ($map) {
            return isset($map[$field]) ? ($cells[$map[$field]] ?? null) : null;
        };

        $matched = $problems = [];
        $counts = ['matched' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'invalid' => 0, 'duplicate' => 0, 'merged' => 0, 'warnings' => 0];
        $seen = [];
        $total = 0.0;

        foreach ($dataRows as $idx => $cells) {
            $rowNo = $idx + 1; // true Excel row
            $f = [];
            foreach (array_keys(self::HEADER_ALIASES) as $field) {
                $v = $get($cells, $field);
                $f[$field] = in_array($field, self::TEXT_FIELDS, true) ? $this->exactText($v) : $v;
            }
            $receiptNo = $this->cleanText($f['receipt_no']);
            $name      = $this->cleanText($f['name']);
            $father    = $this->cleanText($f['father']);
            $uid       = strtolower(trim($f['student_uid']));
            $uin       = $this->norm($f['uin']);
            $roll      = $this->norm($f['roll']);
            $paid      = $this->money($f['paid']);

            $label = ['row' => $rowNo, 'receipt_no' => $receiptNo, 'name' => $name, 'father' => $father,
                'uin' => $f['uin'], 'roll' => $f['roll'], 'paid' => $paid];

            // Row problems that block it.
            if ($receiptNo === '') {
                $counts['invalid']++; $problems[] = $label + ['status' => 'invalid', 'reason' => 'Receipt No is missing']; continue;
            }
            if ($paid === null || $paid < 0) {
                $counts['invalid']++; $problems[] = $label + ['status' => 'invalid', 'reason' => 'Paid Amount is not a valid number']; continue;
            }

            // Student matching: UID -> UIN -> Roll+Name -> Name+Father.
            $ids = []; $how = null;
            $n = $this->normName($name);
            if ($uid !== '' && !empty($byUid[$uid]))                                  { $ids = $byUid[$uid];                 $how = 'Student UID'; }
            elseif ($uin !== '' && !empty($byUin[$uin]))                              { $ids = $byUin[$uin];                 $how = 'UIN'; }
            elseif ($roll !== '' && $n !== '' && !empty($byRollName[$roll . '|' . $n])) { $ids = $byRollName[$roll . '|' . $n]; $how = 'Roll No + Name'; }
            elseif ($n !== '' && $father !== '' && !empty($byNameFather[$n . '|' . $this->normName($father)])) {
                $ids = $byNameFather[$n . '|' . $this->normName($father)]; $how = 'Name + Father Name';
            }
            $ids = array_values(array_unique($ids));

            if (count($ids) === 0) {
                $counts['unmatched']++; $problems[] = $label + ['status' => 'unmatched', 'reason' => 'No student found']; continue;
            }
            if (count($ids) > 1) {
                $counts['ambiguous']++; $problems[] = $label + ['status' => 'ambiguous', 'reason' => 'Matches ' . count($ids) . ' students (' . $how . ')']; continue;
            }

            $studentId = $ids[0];
            $key = $studentId . '|' . $receiptNo;
            if (isset($existingKeys[$key])) {
                $counts['duplicate']++; $problems[] = $label + ['status' => 'duplicate', 'reason' => 'Already imported earlier']; continue;
            }

            $date     = $this->parseDate($f['date']);
            $discount = $this->money($f['discount']) ?? 0.0;
            $fine     = $this->money($f['fine']) ?? 0.0;
            $descText = $this->cleanText($f['description']);

            // The same receipt number on several rows of one student = one receipt with several
            // fee-head lines: the lines are ADDED into that one receipt (so the full amount is
            // kept). A row identical to a line already seen is an accidental repeat and is skipped.
            $sig = implode('|', [$paid, $discount, $fine, $descText, $date]);
            if (isset($seen[$key])) {
                if (isset($seen[$key]['sigs'][$sig])) {
                    $counts['duplicate']++; $problems[] = $label + ['status' => 'duplicate', 'reason' => 'Identical row repeated in this file']; continue;
                }
                $seen[$key]['sigs'][$sig] = true;
                $i = $seen[$key]['idx'];
                $matched[$i]['paid_amount'] = round($matched[$i]['paid_amount'] + $paid, 2);
                $matched[$i]['discount']    = round($matched[$i]['discount'] + max(0, $discount), 2);
                $matched[$i]['fine']        = round($matched[$i]['fine'] + max(0, $fine), 2);
                if ($descText !== '' && !str_contains((string) $matched[$i]['description'], $descText)) {
                    $matched[$i]['description'] = trim(($matched[$i]['description'] ? $matched[$i]['description'] . '; ' : '') . $descText);
                }
                $matched[$i]['merged_rows'][] = $rowNo;
                if (empty($matched[$i]['merged_flag'])) {
                    $matched[$i]['merged_flag'] = true;
                    $matched[$i]['warn'][] = 'receipt number is on several rows — their amounts are added into one receipt';
                    $counts['warnings']++;
                }
                $counts['merged']++;
                $total += $paid;
                continue;
            }
            $seen[$key] = ['idx' => count($matched), 'sigs' => [$sig => true]];

            // Soft warnings (row is still imported).
            $warn = [];
            if ($f['date'] !== null && $f['date'] !== '' && !$date) $warn[] = 'date not readable — left blank';
            if ($how !== 'Name + Father Name' && $n !== '' && $this->normName($studentInfo[$studentId] ?? '') !== $n) {
                $warn[] = 'name in file ("' . $name . '") differs from ERP ("' . ($studentInfo[$studentId] ?? '') . '")';
            }
            if ($warn) $counts['warnings']++;

            $sessionName = mb_substr($this->cleanText($f['session']), 0, 60);

            $matched[] = [
                'row'          => $rowNo,
                'student_id'   => $studentId,
                'student_name' => $studentInfo[$studentId] ?? '',
                'matched_by'   => $how,
                'warn'         => $warn,
                'receipt_no'   => mb_substr($receiptNo, 0, 100),
                'receipt_date' => $date,
                'payment_mode' => mb_substr($this->cleanText($f['mode']), 0, 60) ?: null,
                'paid_amount'  => $paid,
                'discount'     => max(0, $discount),
                'fine'         => max(0, $fine),
                'fee_center'   => mb_substr($this->cleanText($f['center']), 0, 150) ?: null,
                'session_name' => $sessionName ?: null,
                'academic_session_id' => $sessionName !== '' ? ($sessionsByName[$this->norm($sessionName)] ?? null) : null,
                'period'       => isset($map['period']) ? $this->periodLabel($periodHeader, $f['period']) : null,
                'class_name'   => mb_substr($this->cleanText($f['class']), 0, 150) ?: null,
                'description'  => $descText !== '' ? $descText : null,
                'submitted_by' => mb_substr($this->cleanText($f['by']), 0, 150) ?: null,
            ];
            $counts['matched']++;
            $total += $paid;
        }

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
            'hasPeriod'  => isset($map['period']),
            'hasSession' => isset($map['session']),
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
