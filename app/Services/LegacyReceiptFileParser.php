<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Student;
use App\Models\StudentLegacyReceipt;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Reads an old-system receipt export (Excel), recognises its columns by header name and matches every
// row to a student of the institute. Pure reading: nothing is written. Shared by the "Import Old
// Receipts" record importer and the "Bring in as real payments" dry-run so both read a file the same way.
class LegacyReceiptFileParser
{
    public const MAX_ROWS = 10000;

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

    // Returns ['error' => string] or the parsed result.
    public function parse(string $path, int $instituteId): array
    {
        $realPath = $path;
        try {
            $reader = IOFactory::createReaderForFile($realPath, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($realPath)->getSheet(0);
            $grid  = $sheet->toArray(null, true, false, false); // raw values
        } catch (\Throwable $e) {
            return ['error' => 'Could not read file. Make sure it is a valid Excel file.'];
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
            return ['error' => 'Could not find the header row. The file needs at least "Receipt No", "Paid Amount" and a student identifier column (UIN / Roll No / Student Name). Download the template to see the expected headers.'];
        }
        $missing = [];
        if (!isset($map['paid'])) $missing[] = 'Paid Amount';
        if (!isset($map['uin']) && !isset($map['roll']) && !isset($map['student_uid']) && !isset($map['name'])) {
            $missing[] = 'a student column (UIN / Roll No / Student UID / Student Name)';
        }
        if ($missing) {
            return ['error' => 'Missing column(s): ' . implode(', ', $missing) . '.'];
        }

        $dataRows = array_slice($grid, $headerRow + 1, null, true);
        $dataRows = array_filter($dataRows, fn($r) => !empty(array_filter($r, fn($v) => trim((string) $v) !== '')));
        if (empty($dataRows)) {
            return ['error' => 'No receipt rows found below the header.'];
        }
        if (count($dataRows) > self::MAX_ROWS) {
            return ['error' => 'File has ' . count($dataRows) . ' rows. Maximum is ' . self::MAX_ROWS . ' per file — please split it.'];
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

        return [
            'matched'    => $matched,
            'problems'   => $problems,
            'counts'     => $counts,
            'total'      => $total,
            'hasPeriod'  => isset($map['period']),
            'hasSession' => isset($map['session']),
        ];
    }
}
