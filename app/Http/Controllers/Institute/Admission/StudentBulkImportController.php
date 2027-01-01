<?php

namespace App\Http\Controllers\Institute\Admission;

use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Center;
use App\Models\ChannelPartner;
use App\Models\Course;
use App\Models\CoursePart;
use App\Models\CourseStream;
use App\Models\Student;
use App\Models\StudentAcademicIdentity;
use App\Models\StudentType;
use App\Services\AuditLogService;
use App\Services\StudentAcademicChangeService;
use App\Services\StudentIdService;
use App\Services\WalletService;
use App\Support\StudentSnapshotBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class StudentBulkImportController extends Controller
{
    private const MAX_ROWS       = 500;
    private const MAX_FILE_MB    = 5;
    private const SESSION_TTL    = 30; // minutes
    private const TEMPLATE_SHEET = 'Import Template';

    // The template's sample row — if it is left in the file it would otherwise pass
    // validation as a real student (it uses a real course/stream from the institute).
    private const EXAMPLE_NAME   = 'Rahul Sharma';
    private const EXAMPLE_MOBILE = '9876543210';

    // Template columns (0-based, header order) that hold identifiers / phone numbers / pincodes:
    // the template formats them as Text and the importer reads their exact value, so Excel
    // can never turn e.g. a 12-digit Aadhar into "1.23457E+11". UID, Mobile, Enrollment, Roll,
    // UIN, Exam Form, Institute Form, SR, Reference, Father/Mother/Guardian Mobile, Aadhar,
    // APAAR, Perm/Comm Pincode, Scholarship Ref.
    private const TEXT_COLUMNS = [0, 2, 6, 7, 8, 9, 10, 11, 12, 19, 22, 25, 35, 36, 44, 52, 58];
    private const TEXT_FORMAT_ROWS = 1000;
    private const MAX_FIXED_LENGTH = 255; // plain varchar(255) columns

    private const RELIGION_OPTIONS = ['hindu', 'muslim', 'sikh', 'christian', 'jain', 'parsi', 'buddhist', 'others'];
    private const GUARDIAN_RELATION_OPTIONS = ['father', 'mother', 'uncle', 'aunt', 'brother', 'sister', 'grandfather', 'grandmother', 'others'];
    private const SCHOLARSHIP_TYPE_OPTIONS = ['govt_central', 'govt_state', 'university', 'institute', 'private', 'other'];

    // ── Resolve institute_id for any guard ────────────────────────────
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

    // ── Permission gate — no-op for the institute-owner (web) guard,
    // mirrors PromotionController::ensurePromotionAccess() for consistency
    // if these routes are ever extended to the staff guard.
    private function ensureBulkImportAccess(): void
    {
        $staff = Auth::guard('staff')->user();
        if (!$staff) return;
        abort_if(!$staff->hasPermission('admission_add'), 403, 'You are not allowed to bulk-import students.');
    }

    // Defuse spreadsheet formula injection (=HYPERLINK(...), @SUM(...), +cmd|...) if this data is
    // later opened in Excel, without damaging ordinary text. "=" and "@" never start real names
    // or addresses, so they are always stripped. A leading "+"/"-" is only stripped when the value
    // also carries formula syntax (parentheses, pipe, "!", comparison/backslash characters) — so
    // "-Near Temple" or "+91 98765 43210" survive. A plain number ("-500") or a comma-separated
    // list of numbers ("-500,300") is data: its sign is kept so the negative-amount checks can
    // still catch it (stripping it would silently turn a -500 into a +500 due).
    private function sanitizeCell(string $value): string
    {
        $value = trim(strip_tags($value));
        if (is_numeric($value) || preg_match('/^[+-]?\d+(?:\.\d+)?(?:\s*,\s*[+-]?\d+(?:\.\d+)?)*$/', $value)) {
            return $value;
        }
        // Only symbols (a lone "-" typed as "blank") is not data.
        if (preg_match('/^[+\-=@\s]+$/', $value)) {
            return '';
        }
        $value = preg_replace('/^[=@]+/', '', $value);
        if (preg_match('/^[+\-]/', $value) && preg_match('/[()|!<>=\\\\]/', $value)) {
            $value = preg_replace('/^[+\-]+/', '', $value);
        }
        return trim($value);
    }

    // "" -> null, but unlike `$v ?: null` a legitimate "0" is kept.
    private static function nullIfEmpty(string $value): ?string
    {
        return $value === '' ? null : $value;
    }

    // Exact text of an identifier-style cell. toArray() hands back the *formatted* value, which
    // for a number typed into a General-format cell can be scientific notation or lose digits;
    // the raw value is the truth. Whole numbers are written out in full.
    private function exactText(mixed $raw, mixed $formatted): string
    {
        if (is_int($raw)) {
            return (string) $raw;
        }
        if (is_float($raw) && is_finite($raw) && floor($raw) === $raw && abs($raw) < 1e15) {
            return sprintf('%.0f', $raw);
        }
        if (is_string($raw)) {
            return $raw;
        }
        return (string) ($formatted ?? '');
    }

    // Truncation-safe guard for fixed-length varchar columns: a longer value would
    // otherwise only fail at insert time ("Data too long"), after the user already
    // confirmed the preview. Flag it as a minor issue and leave the field blank.
    private function fitLength(string $value, int $max, string $label, array &$softErrors): ?string
    {
        if ($value === '') return null;
        if (mb_strlen($value) > $max) {
            $softErrors[] = "{$label} is too long (max {$max} characters) — left blank";
            return null;
        }
        return $value;
    }

    // ── Show upload page ──────────────────────────────────────────────
    public function index()
    {
        $this->ensureBulkImportAccess();
        $instituteId    = $this->instituteId();
        $sessions       = AcademicSession::where('institute_id', $instituteId)->orderByDesc('id')->get();
        $activeSession  = $sessions->firstWhere('is_active', true);
        return view('institute.admission.bulk-import', compact('sessions', 'activeSession'));
    }

    // ── Download Excel Template ───────────────────────────────────────
    public function downloadTemplate()
    {
        $this->ensureBulkImportAccess();
        $instituteId = $this->instituteId();

        $courses = Course::where('institute_id', $instituteId)
            ->where('status', true)
            ->with(['streams' => fn($q) => $q->where('status', true)->orderBy('name')])
            ->orderBy('name')->get();

        $centers  = Center::where('institute_id', $instituteId)->where('status', true)->orderBy('name')->get();
        $partners = ChannelPartner::where('institute_id', $instituteId)->orderBy('name')->get();

        $studentTypes = StudentType::forInstitute($instituteId)->active()->orderBy('sort_order')->orderBy('name')->get();
        $exampleStudentType = $studentTypes->firstWhere('slug', 'regular')?->name ?? $studentTypes->first()?->name ?? 'Regular';

        $spreadsheet = new Spreadsheet();

        // ── Sheet 1: Import Template ──────────────────────────────────
        $sheet = $spreadsheet->getActiveSheet()->setTitle(self::TEMPLATE_SHEET);

        $headers = [
            'A'  => 'Student UID',
            'B'  => 'Name *',
            'C'  => 'Mobile *',
            'D'  => 'Course Name *',
            'E'  => 'Stream Name *',
            'F'  => 'Semester *',
            'G'  => 'Enrollment No',
            'H'  => 'Roll No',
            'I'  => 'UIN No',
            'J'  => 'Exam Form No',
            'K'  => 'Institute Form No',
            'L'  => 'SR No',
            'M'  => 'Reference No',
            'N'  => 'Admission Type',
            'O'  => 'Admission Source',
            'P'  => 'Source Name',
            'Q'  => 'Admission Date (DD/MM/YYYY)',
            'R'  => 'Gap Year (Yes/No)',
            'S'  => 'Father Name',
            'T'  => 'Father Mobile',
            'U'  => 'Father Occupation',
            'V'  => 'Mother Name',
            'W'  => 'Mother Mobile',
            'X'  => 'Mother Occupation',
            'Y'  => 'Guardian Name',
            'Z'  => 'Guardian Mobile',
            'AA' => 'Guardian Relation',
            'AB' => 'Email',
            'AC' => 'DOB (DD/MM/YYYY)',
            'AD' => 'Gender',
            'AE' => 'Category',
            'AF' => 'Special Category',
            'AG' => 'Religion',
            'AH' => 'Nationality',
            'AI' => 'Marital Status',
            'AJ' => 'Aadhar No',
            'AK' => 'APAAR No',
            'AL' => 'Student Type',
            'AM' => 'Perm Address',
            'AN' => 'Perm Village',
            'AO' => 'Perm Post',
            'AP' => 'Perm Thana',
            'AQ' => 'Perm District',
            'AR' => 'Perm State',
            'AS' => 'Perm Pincode',
            'AT' => 'Comm Same as Perm (Yes/No)',
            'AU' => 'Comm Address',
            'AV' => 'Comm City',
            'AW' => 'Comm Post',
            'AX' => 'Comm Thana',
            'AY' => 'Comm District',
            'AZ' => 'Comm State',
            'BA' => 'Comm Pincode',
            'BB' => 'Has Scholarship (Yes/No)',
            'BC' => 'Scholarship Name',
            'BD' => 'Scholarship Type',
            'BE' => 'Scholarship Authority',
            'BF' => 'Scholarship Amount',
            'BG' => 'Scholarship Ref No',
            'BH' => 'Scholarship Applied Date',
            'BI' => 'Student Status',
            'BJ' => 'Major Subject',
            'BK' => 'Minor Subjects (comma-separated)',
        ];

        foreach ($headers as $col => $label) {
            $sheet->setCellValue($col . '1', $label);
        }

        $lastCol = array_key_last($headers);

        // Dark header for all columns
        $sheet->getStyle('A1:' . $lastCol . '1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF'], 'size' => 10],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
                'wrapText'   => true,
            ],
        ]);

        // Purple highlight for required columns A–F
        $sheet->getStyle('A1:F1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF7C3AED']],
        ]);

        // Example data row
        $example = [
            'A' => '',  // leave blank = auto-generate
            'B' => self::EXAMPLE_NAME,
            'C' => self::EXAMPLE_MOBILE,
            'D' => $courses->first()?->name ?? 'B.Sc.',
            'E' => $courses->first()?->streams->first()?->name ?? 'B.Sc. Physics',
            'F' => '1',
            'G' => 'EN2024001',
            'H' => '2024001',
            'I' => 'UIN001',
            'J' => '',
            'K' => '',
            'L' => '',
            'M' => '',
            'N' => 'New',
            'O' => 'Direct',
            'P' => '',
            'Q' => '01/07/2024',
            'R' => 'No',
            'S' => 'Ramesh Sharma',
            'T' => '9123456789',
            'U' => 'Farmer',
            'V' => 'Sunita Sharma',
            'W' => '',
            'X' => '',
            'Y' => '',
            'Z' => '',
            'AA' => '',
            'AB' => 'rahul@gmail.com',
            'AC' => '15/08/2002',
            'AD' => 'Male',
            'AE' => 'General',
            'AF' => '',
            'AG' => 'Hindu',
            'AH' => 'Indian',
            'AI' => 'Single',
            'AJ' => '1234-5678-9012',
            'AK' => '',
            'AL' => $exampleStudentType,
            'AM' => 'Sector 5, Near Temple',
            'AN' => 'VillageName',
            'AO' => '',
            'AP' => '',
            'AQ' => 'Raipur',
            'AR' => 'Chhattisgarh',
            'AS' => '492001',
            'AT' => 'No',
            'AU' => '',
            'AV' => '',
            'AW' => '',
            'AX' => '',
            'AY' => '',
            'AZ' => '',
            'BA' => '',
            'BB' => 'No',
            'BC' => '',
            'BD' => '',
            'BE' => '',
            'BF' => '',
            'BG' => '',
            'BH' => '',
            'BI' => 'Active',
            'BJ' => '',
            'BK' => '',
        ];

        // Identifier / phone / pincode columns are Text-formatted for the whole data area, and
        // the sample values are written as real strings (a numeric-looking string would
        // otherwise be converted to a number again by the default value binder).
        $textCols = array_map(fn($i) => Coordinate::stringFromColumnIndex($i + 1), self::TEXT_COLUMNS);
        foreach ($textCols as $col) {
            $sheet->getStyle($col . '2:' . $col . self::TEXT_FORMAT_ROWS)
                ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        foreach ($example as $col => $val) {
            if (in_array($col, $textCols, true) && $val !== '') {
                $sheet->setCellValueExplicit($col . '2', (string) $val, DataType::TYPE_STRING);
            } else {
                $sheet->setCellValue($col . '2', $val);
            }
        }

        $sheet->getStyle('A2:' . $lastCol . '2')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF0FDF4']],
            'font' => ['italic' => true, 'color' => ['argb' => 'FF64748B']],
        ]);

        // Warning notice row
        $sheet->mergeCells('A3:' . $lastCol . '3');
        $sheet->setCellValue('A3', '⚠ Row 2 is only a SAMPLE and this yellow line (row 3) is a notice. DELETE BOTH rows, then type the real student data starting from row 2.');
        $sheet->getStyle('A3')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFEF3C7']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FF92400E'], 'size' => 10],
        ]);

        // Freeze header row, auto-size columns, set row height
        $sheet->freezePane('A4');
        $sheet->getRowDimension(1)->setRowHeight(32);
        foreach (array_keys($headers) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // ── Sheet 2: Courses & Streams Reference ─────────────────────
        $refSheet = $spreadsheet->createSheet()->setTitle('Courses_Streams');
        $refSheet->setCellValue('A1', 'Course Name');
        $refSheet->setCellValue('B1', 'Stream Name');
        $refSheet->getStyle('A1:B1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        ]);
        $rRow = 2;
        foreach ($courses as $course) {
            foreach ($course->streams as $stream) {
                $refSheet->setCellValue('A' . $rRow, $course->name);
                $refSheet->setCellValue('B' . $rRow, $stream->name);
                $rRow++;
            }
        }
        $refSheet->getColumnDimension('A')->setAutoSize(true);
        $refSheet->getColumnDimension('B')->setAutoSize(true);

        // Subjects reference — the exact names the Major / Minor Subject columns must use, per
        // stream and year. "Auto-enrolled" subjects are added to the student automatically.
        $subjSheet = $spreadsheet->createSheet()->setTitle('Subjects');
        foreach (['Course Name', 'Stream Name', 'Year', 'Semesters of that year', 'Subject Name', 'Type in ERP', 'Auto-enrolled?'] as $i => $h) {
            $subjSheet->setCellValue([$i + 1, 1], $h);
        }
        $subjSheet->getStyle('A1:G1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        ]);
        $streamMeta = [];
        foreach ($courses as $course) {
            foreach ($course->streams as $stream) {
                $streamMeta[$stream->id] = [$course->name, $stream->name, max(1, $course->effectiveSemestersPerYear())];
            }
        }
        $sRow2 = 2;
        if ($streamMeta) {
            $subjectRows = \Illuminate\Support\Facades\DB::table('course_stream_subjects as css')
                ->join('subjects as s', 's.id', '=', 'css.subject_id')
                ->whereIn('css.course_stream_id', array_keys($streamMeta))
                ->where('css.is_active', true)
                ->orderBy('css.course_stream_id')->orderBy('css.year_number')->orderBy('css.sort_order')->orderBy('s.name')
                ->get(['css.course_stream_id', 'css.year_number', 'css.subject_role', 'css.is_chooseable', 's.name']);
            foreach ($subjectRows as $r) {
                [$cName, $stName, $spy] = $streamMeta[$r->course_stream_id];
                $first = ($r->year_number - 1) * $spy + 1;
                $sems  = $spy === 1 ? '—' : implode(', ', range($first, $first + $spy - 1));
                $subjSheet->setCellValue("A{$sRow2}", $cName);
                $subjSheet->setCellValue("B{$sRow2}", $stName);
                $subjSheet->setCellValue("C{$sRow2}", (int) $r->year_number);
                $subjSheet->setCellValueExplicit("D{$sRow2}", $sems, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $subjSheet->setCellValueExplicit("E{$sRow2}", (string) $r->name, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $subjSheet->setCellValue("F{$sRow2}", ucfirst((string) $r->subject_role));
                $subjSheet->setCellValue("G{$sRow2}", $r->is_chooseable ? 'No — choose it' : 'Yes');
                $sRow2++;
            }
        }
        foreach (range('A', 'G') as $col) {
            $subjSheet->getColumnDimension($col)->setAutoSize(true);
        }
        $subjSheet->freezePane('A2');

        // Centers & Partners sub-sheet
        if ($centers->isNotEmpty() || $partners->isNotEmpty()) {
            $srcSheet = $spreadsheet->createSheet()->setTitle('Sources');
            $srcSheet->setCellValue('A1', 'Type');
            $srcSheet->setCellValue('B1', 'Name (use in Source Name column)');
            $srcSheet->getStyle('A1:B1')->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            ]);
            $sRow = 2;
            foreach ($centers as $c) {
                $srcSheet->setCellValue('A' . $sRow, 'Center');
                $srcSheet->setCellValue('B' . $sRow, $c->name);
                $sRow++;
            }
            foreach ($partners as $p) {
                $srcSheet->setCellValue('A' . $sRow, 'Channel');
                $srcSheet->setCellValue('B' . $sRow, $p->name);
                $sRow++;
            }
            $srcSheet->getColumnDimension('A')->setAutoSize(true);
            $srcSheet->getColumnDimension('B')->setAutoSize(true);
        }

        // ── Sheet 3: Instructions ────────────────────────────────────
        $instrSheet = $spreadsheet->createSheet()->setTitle('Instructions');
        $rows = [
            ['Field',                       'Allowed Values / Notes'],
            ['Student UID',                 'Leave blank to auto-generate. If given, must be unique across the system.'],
            ['Name *',                      'Required. Full student name.'],
            ['Mobile *',                    'Required. 10-digit mobile number. Can repeat across students (e.g. siblings sharing a number).'],
            ['Course Name *',               'Required. Must match EXACTLY from "Courses_Streams" sheet (case-insensitive).'],
            ['Stream Name *',               'Required. Must match EXACTLY from "Courses_Streams" sheet for that course.'],
            ['Semester *',                  'Required. Absolute semester/term number for that course (e.g. a 3-year, 2-semester/year course allows 1-6; a 4-year trimester course allows 1-12) — NOT a fixed 1-8 range.'],
            ['Admission Type',              'New / Lateral / Transfer / Readmission  (default: New)'],
            ['Admission Source',            'Direct / Center / Channel  (default: Direct)'],
            ['Source Name',                 'If source is Center or Channel, enter name from "Sources" sheet.'],
            ['Admission Date',              'Format: DD/MM/YYYY  (default: today)'],
            ['Gap Year',                    'Yes / No  (default: No)'],
            ['DOB',                         'Format: DD/MM/YYYY'],
            ['Gender',                      'Male / Female / Other'],
            ['Category',                    'General / OBC / SC / ST / EWS / Others'],
            ['Special Category',            'Scholarship Quota / Sports Quota / Others / None (default: None)'],
            ['Marital Status',              'Single / Married / Divorced / Widowed (default: Single)'],
            ['Student Type',                ($studentTypes->isNotEmpty() ? $studentTypes->pluck('name')->implode(' / ') : 'Regular') . '  (default: Regular). Must match one of your institute\'s Student Types — this drives which fee rules apply. Unrecognized values are treated as Regular.'],
            ['Comm Same as Perm',           'Yes / No — If Yes, communication address auto-copied from permanent.'],
            ['Has Scholarship',             'Yes / No'],
            ['Scholarship Type',            'Govt Central / Govt State / University / Institute / Private / Other'],
            ['Scholarship Amount',          'Numeric value only. Example: 5000'],
            ['Scholarship Applied Date',    'Format: DD/MM/YYYY'],
            ['Student Status',              'Active / Passed Out / Detained / Transferred / Cancelled (default: Active). This is the status the student ends up with AFTER the fee-history review below is approved — see "Fee History Review" note. "Passed Out" specifically means the student COMPLETED the course, so it is only accepted when Semester equals the course\'s own LAST semester (e.g. Semester 6 for a 3-year/2-semester course) — a row claiming Passed Out at any earlier semester is rejected. Use Detained/Transferred/Cancelled instead for a student who left before finishing the course.'],
            ['Semester * (for non-Active)', 'For Detained/Transferred/Cancelled students, enter their LAST/final semester here — not a currently-ongoing one. For Passed Out, this MUST be the course\'s final semester (see Student Status above).'],
            ['Major Subject',               'Optional. Copy the name EXACTLY from the "Subjects" sheet (same Course/Stream/Year). Unmatched names are skipped, not blocked.'],
            ['Minor Subjects',              'Optional. For more than one minor subject, separate the names with a comma, e.g. Hindi, English (comma ONLY between two subjects — never inside a subject name). Copy names EXACTLY from the "Subjects" sheet. Subjects marked "Auto-enrolled = Yes" are added regardless of this column.'],
            ['',                            ''],
            ['IMPORTANT RULES',             ''],
            ['',                            '1. Columns marked with * are REQUIRED — a row missing these cannot be imported.'],
            ['',                            '2. DO NOT change column header names or order.'],
            ['',                            '3. DELETE the sample row (row 2) and the yellow notice row (row 3) before uploading — the sample student (' . self::EXAMPLE_NAME . ') is rejected if left in.'],
            ['',                            '4. Maximum ' . self::MAX_ROWS . ' data rows per file.'],
            ['',                            '5. File size must be under ' . self::MAX_FILE_MB . ' MB.'],
            ['',                            '6. Accepted formats: .xlsx, .xls only.'],
            ['',                            '7. Duplicate Student UID / Roll No / Enrollment No / UIN / Exam Form No are flagged as minor issues — you choose at preview time whether to still import that row.'],
            ['',                            '8. If Student UID is left blank (or is a duplicate), the system generates one automatically.'],
            ['',                            '8a. Identifier columns (UID, Mobile, Enrollment/Roll/UIN/Exam Form/SR/Reference No, parent mobiles, Aadhar, APAAR, Pincodes) are pre-formatted as TEXT — keep them as Text so long numbers and leading zeros are not changed by Excel.'],
            ['',                            '9. Re-uploading a file that still has already-imported rows in it: if the same Name + Mobile already exists, it is flagged as a "possible duplicate" minor issue — remove those rows or leave "Import Anyway" unchecked to skip them.'],
            ['',                            ''],
            ['FEE HISTORY REVIEW',           ''],
            ['',                            'This sheet does NOT ask for past-semester fee dues. Every imported student is created with status "Pending" and held back (no login, no fee collection, hidden from student lists) until a staff member reviews and approves their fee history on the "Bulk Import Pending Review" page (Admissions menu).'],
            ['',                            'On that page, for each semester the student has already completed before joining this system, the system shows a reference fee amount and asks how much of it was actually paid. Any shortfall is recorded as a due, tagged so it is clearly identified as coming from this bulk import. Only after that review is approved does the student become Active (or whatever Student Status this file specified) and start appearing everywhere normally.'],
            ['',                            'A student imported directly into Semester 1 has no past semesters to review, so approval for them is a single click.'],
        ];
        foreach ($rows as $i => $row) {
            $instrSheet->setCellValue('A' . ($i + 1), $row[0]);
            $instrSheet->setCellValue('B' . ($i + 1), $row[1]);
        }
        $instrSheet->getStyle('A1:B1')->applyFromArray([
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1E293B']],
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
        ]);
        $instrSheet->getColumnDimension('A')->setWidth(28);
        $instrSheet->getColumnDimension('B')->setWidth(75);

        // Activate first sheet
        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'student_import_template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    // ── Preview: parse, validate, store in session ────────────────────
    public function preview(Request $request)
    {
        $this->ensureBulkImportAccess();
        $request->validate([
            'file'       => ['required', 'file', 'mimes:xlsx,xls', 'max:' . (self::MAX_FILE_MB * 1024)],
            'session_id' => ['required', 'integer', 'min:1'],
        ]);

        $instituteId = $this->instituteId();
        @set_time_limit(300); // parsing + validating up to MAX_ROWS rows

        // Verify session belongs to this institute
        $session = AcademicSession::where('id', $request->session_id)
            ->where('institute_id', $instituteId)
            ->firstOrFail();

        // ── Parse Excel ───────────────────────────────────────────────
        // The reader is restricted to real Excel formats by file CONTENT. That replaces a
        // strict MIME whitelist (which can wrongly reject valid files whose detected type
        // differs, e.g. application/zip or application/CDFV2) and also stops IOFactory from
        // auto-detecting the HTML/CSV/XML readers for a renamed file.
        $realPath = $request->file('file')->getRealPath();
        try {
            $reader = IOFactory::createReaderForFile($realPath, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($realPath);
            // Don't trust getActiveSheet(): for legacy .xls the reader honours whichever tab
            // was open when the file was saved (and the UI sends people to the Courses_Streams
            // tab to look names up), and for .xlsx it is simply the first sheet even if the
            // sheets were reordered. Read the template's own sheet, first sheet as fallback.
            $sheet   = $spreadsheet->getSheetByName(self::TEMPLATE_SHEET) ?? $spreadsheet->getSheet(0);
            $rawRows = $sheet->toArray(null, true, true, false);
            // Unformatted twin of the same grid — used for identifier columns (see TEXT_COLUMNS).
            $exactRows = $sheet->toArray(null, true, false, false);
        } catch (\Throwable $e) {
            return back()->withErrors(['file' => 'Could not read file. Make sure it is a valid Excel file.']);
        }

        if (empty($rawRows)) {
            return back()->withErrors(['file' => 'File is empty.']);
        }

        // Remove header row
        array_shift($rawRows);
        array_shift($exactRows);

        // Filter out completely empty rows. Keys are deliberately preserved (no
        // array_values): after the header shift, key 0 == Excel row 2, so the key still
        // identifies the true Excel row even when blank rows sit between data rows.
        $dataRows = array_filter(
            $rawRows,
            fn($r) => !empty(array_filter(array_map('strval', $r), fn($v) => trim($v) !== ''))
        );

        // The template's yellow "EXAMPLE row" notice (row 3) is not student data — ignore it if
        // it was left in, instead of reporting it as an invalid row.
        $dataRows = array_filter($dataRows, fn($r) => !str_starts_with(trim((string) ($r[0] ?? '')), '⚠'));

        // Identifier columns: take the exact raw value, not Excel's display format.
        foreach ($dataRows as $k => $r) {
            foreach (self::TEXT_COLUMNS as $i) {
                if (array_key_exists($i, $exactRows[$k] ?? [])) {
                    $dataRows[$k][$i] = $this->exactText($exactRows[$k][$i], $r[$i] ?? null);
                }
            }
        }

        if (empty($dataRows)) {
            return back()->withErrors(['file' => 'No data rows found. Please fill in student data and remove example rows.']);
        }

        if (count($dataRows) > self::MAX_ROWS) {
            return back()->withErrors(['file' => 'File has ' . count($dataRows) . ' rows. Maximum allowed is ' . self::MAX_ROWS . '. Please split into smaller files.']);
        }

        // ── Load lookup maps ──────────────────────────────────────────
        $coursesAll = Course::where('institute_id', $instituteId)->where('status', true)->get();
        $coursesLower = $coursesAll->mapWithKeys(fn($c) => [strtolower(trim($c->name)) => $c]);

        $streamsAll = CourseStream::whereIn('course_id', $coursesAll->pluck('id'))
            ->where('status', true)->get();
        // Key: "stream_lower|course_id" => stream model
        $streamsLower = $streamsAll->mapWithKeys(
            fn($s) => [strtolower(trim($s->name)) . '|' . $s->course_id => $s]
        );

        $centersLower  = Center::where('institute_id', $instituteId)->where('status', true)->get()
            ->mapWithKeys(fn($c) => [strtolower(trim($c->name)) => $c->id])->toArray();
        $partnersLower = ChannelPartner::where('institute_id', $instituteId)->get()
            ->mapWithKeys(fn($p) => [strtolower(trim($p->name)) => $p->id])->toArray();

        // Existing records for duplicate detection (only truly unique fields). Looked up
        // only for the values actually present in this file (at most MAX_ROWS each)
        // instead of loading every student of the institute into memory.
        $fileValues = fn(int $col, bool $digitsOnly = false) => collect($dataRows)
            ->map(function ($r) use ($col, $digitsOnly) {
                $v = $this->sanitizeCell((string) ($r[$col] ?? ''));
                return $digitsOnly ? preg_replace('/[^0-9]/', '', $v) : $v;
            })
            ->filter(fn($v) => $v !== '')->unique()->values()->all();

        $existingOf = function (string $column, int $col) use ($fileValues, $instituteId) {
            $values = $fileValues($col);
            return $values
                ? Student::where('institute_id', $instituteId)->whereIn($column, $values)->pluck($column)->flip()->toArray()
                : [];
        };

        // student_uid is unique across ALL institutes, so this one is intentionally not
        // institute-scoped (matches the check in importRow()).
        $uidValues         = $fileValues(0);
        $existingUids      = $uidValues ? Student::whereIn('student_uid', $uidValues)->pluck('student_uid')->flip()->toArray() : [];
        $existingRolls     = $existingOf('roll_no', 7);
        $existingEnrolls   = $existingOf('enrollment_no', 6);
        $existingUins      = $existingOf('uin_no', 8);
        $existingExamForms = $existingOf('exam_form_no', 9);

        // Name+Mobile combo lookup — catches the common "re-uploaded the same
        // file after fixing a few rows" case, where Student UID/Roll/etc. were
        // left blank the first time (so those checks above never trigger) but
        // the student was already created. Soft only: Mobile alone can repeat
        // legitimately (e.g. siblings), so this only flags when BOTH match.
        $mobileValues = $fileValues(2, true);
        $existingByNameMobile = $mobileValues
            ? Student::where('institute_id', $instituteId)->whereIn('mobile', $mobileValues)
                ->get(['student_uid', 'name', 'mobile'])
                ->keyBy(fn($s) => strtolower(trim($s->name)) . '|' . $s->mobile)
            : collect();
        $seenNameMobile = [];

        // Institute's own Student Types, keyed by lower-cased slug AND name → slug.
        // Fee rules match on the slug (e.g. "lateral_entry"), so free text from the sheet
        // ("Lateral Entry", "Regular") must be resolved to it, not stored as typed.
        $studentTypesLower = [];
        foreach (StudentType::forInstitute($instituteId)->active()->get() as $st) {
            $studentTypesLower[strtolower($st->slug)] = $st->slug;
            $studentTypesLower[strtolower(trim($st->name))] = $st->slug;
        }

        $validRows   = [];
        $softRows    = [];
        $invalidRows = [];
        $subjectLookupCache = []; // "streamId|year" => ['available' => [...], 'compulsory' => [...]]
        $seenUids        = [];
        $seenRolls       = [];
        $seenEnrolls     = [];
        $seenUins        = [];
        $seenExamForms   = [];

        foreach ($dataRows as $rowIdx => $rawCols) {
            $rowNum = $rowIdx + 2; // true Excel row number (header=1, data starts at 2)

            // Pad to 63 columns, convert all to trimmed, formula-defanged strings
            $c = array_map(
                fn($v) => $this->sanitizeCell((string)($v ?? '')),
                array_pad(array_values($rawCols), 63, '')
            );

            // Map columns by index (matches template header order)
            [$uid, $name, $mobile, $courseName, $streamName, $semester,
             $enrollNo, $rollNo, $uinNo, $examFormNo, $instFormNo, $srNo, $refNo,
             $admType, $admSource, $sourceName, $admDate, $gapYear,
             $fatherName, $fatherMobile, $fatherOcc,
             $motherName, $motherMobile, $motherOcc,
             $guardianName, $guardianMobile, $guardianRel,
             $email, $dob, $gender, $category, $specialCat,
             $religion, $nationality, $maritalStatus, $aadhar, $apaar, $studentType,
             $permAddr, $permVillage, $permPost, $permThana, $permDist, $permState, $permPin,
             $commSame, $commAddr, $commCity, $commPost, $commThana, $commDist, $commState, $commPin,
             $hasScholar, $scholarName, $scholarType, $scholarAuth,
             $scholarAmt, $scholarRef, $scholarDate,
             $studentStatusRaw,
             $majorSubjectsRaw, $minorSubjectsRaw]
                = array_pad($c, 63, '');

            // Hard errors block the row entirely (mandatory fields: Name, Mobile,
            // Course, Stream, Semester). Soft errors are optional-field problems —
            // the row still previews as importable, but the user is asked to
            // confirm before those specific fields get left blank.
            $hardErrors = [];
            $softErrors = [];

            // Clean mobile
            $mobile = preg_replace('/[^0-9]/', '', $mobile);

            // ── Required fields ───────────────────────────────────────
            if ($name === '') $hardErrors[] = 'Name is required';
            if ($mobile === '') {
                $hardErrors[] = 'Mobile is required';
            } elseif (strlen($mobile) !== 10) {
                $hardErrors[] = 'Mobile must be exactly 10 digits';
            }

            // The template's sample student carries a real course/stream, so it would
            // otherwise validate cleanly and be imported as a ghost student.
            if (strcasecmp($name, self::EXAMPLE_NAME) === 0 && $mobile === self::EXAMPLE_MOBILE) {
                $hardErrors[] = 'This is the template\'s example row — delete it before uploading';
            }

            // ── Possible duplicate (same Name + Mobile already imported) ──
            if ($name !== '' && $mobile !== '') {
                $comboKey = strtolower(trim($name)) . '|' . $mobile;
                if ($existingMatch = $existingByNameMobile->get($comboKey)) {
                    $softErrors[] = "Possible duplicate — \"{$name}\" with this mobile already exists (UID \"{$existingMatch->student_uid}\"). Check before importing again.";
                } elseif (isset($seenNameMobile[$comboKey])) {
                    $softErrors[] = "Possible duplicate — \"{$name}\" with this mobile appears more than once in this file.";
                } else {
                    $seenNameMobile[$comboKey] = true;
                }
            }

            // Course
            $courseObj = null;
            $courseId  = null;
            if ($courseName === '') {
                $hardErrors[] = 'Course Name is required';
            } else {
                $courseObj = $coursesLower[strtolower($courseName)] ?? null;
                if (!$courseObj) {
                    $hardErrors[] = "Course \"{$courseName}\" not found — check spelling or Courses_Streams sheet";
                } else {
                    $courseId = $courseObj->id;
                }
            }

            // Stream
            $streamObj = null;
            $streamId  = null;
            if ($streamName === '') {
                $hardErrors[] = 'Stream Name is required';
            } elseif ($courseId) {
                $streamObj = $streamsLower[strtolower($streamName) . '|' . $courseId] ?? null;
                if (!$streamObj) {
                    $hardErrors[] = "Stream \"{$streamName}\" not found in course \"{$courseName}\" — check Courses_Streams sheet";
                } else {
                    $streamId = $streamObj->id;
                }
            }

            // Semester — max valid value depends on the course's own length
            // (duration in years × its semesters/trimesters per year), not a fixed
            // number: a 3-year semester course tops out at 6, a 5-year course at 10,
            // a 4-year trimester course at 12, etc.
            $sem = (int) $semester;
            $semestersPerYear = $courseObj ? max(1, $courseObj->effectiveSemestersPerYear()) : 1;
            $courseMaxPart = $courseObj
                ? max(1, (int) ($courseObj->duration ?? 1)) * $semestersPerYear
                : 8;
            if ($sem < 1 || $sem > $courseMaxPart) {
                $hardErrors[] = $courseObj
                    ? "Semester must be a number from 1 to {$courseMaxPart} for course \"{$courseName}\""
                    : 'Semester must be a positive number';
            }
            // Year/Part this semester falls in — uses the course's actual
            // semesters-per-year instead of a hardcoded ÷2, so a trimester or
            // yearly course maps to the right CoursePart and subject list.
            $yearNumber = max(1, (int) ceil($sem / $semestersPerYear));

            // ── Student Status ────────────────────────────────────────
            $statusNorm = match(strtolower(trim($studentStatusRaw))) {
                '', 'active'                           => 'active',
                'passed out', 'passed_out', 'passout'  => 'passed_out',
                'detained'                              => 'detained',
                'transferred'                           => 'transferred',
                'cancelled', 'canceled'                 => 'cancelled',
                default                                 => null,
            };
            if ($statusNorm === null) {
                $softErrors[] = "Student Status \"{$studentStatusRaw}\" not recognized — treated as Active";
                $statusNorm = 'active';
            }
            // "Passed Out" specifically claims the student COMPLETED the entire course —
            // it can only be true at the course's own final semester. Detained/
            // Transferred/Cancelled can legitimately happen at any semester (none of
            // those claim course completion), so only Passed Out needs this check. A row
            // claiming Passed Out at an earlier semester would create a student record
            // that says "graduated" without ever having studied the remaining semesters —
            // a hard error, not a soft one, since it is not a cosmetic mismatch.
            if ($statusNorm === 'passed_out' && $courseObj && $sem !== $courseMaxPart) {
                $hardErrors[] = "Student Status \"Passed Out\" requires Semester to be {$courseMaxPart} (the last semester of \"{$courseName}\") — got Semester {$sem}. Use Detained/Transferred/Cancelled instead if the student left before completing the course.";
            }
            // Past-semester fee history (how much of each earlier semester was paid) is
            // no longer collected here — every imported student is held at status
            // "Pending" and reviewed on the separate "Bulk Import Pending Review" page
            // before becoming $statusNorm (see importRow() and BulkImportApprovalController).

            // ── Duplicate checks (only truly unique fields) — soft, since a
            // duplicate here just means that specific identifier gets dropped
            // (Student UID auto-regenerates; the rest are left blank) rather
            // than blocking the whole student from being imported.
            $cleanUid = $this->fitLength($uid, self::MAX_FIXED_LENGTH, 'Student UID', $softErrors);
            if ($cleanUid !== null) {
                if (isset($existingUids[$cleanUid])) {
                    $softErrors[] = "Student UID \"{$cleanUid}\" already exists — a new one will be auto-generated";
                } elseif (isset($seenUids[$cleanUid])) {
                    $softErrors[] = "Student UID \"{$cleanUid}\" appears more than once in this file — a new one will be auto-generated";
                } else {
                    $seenUids[$cleanUid] = true;
                }
            }

            $cleanRoll = $this->fitLength($rollNo, self::MAX_FIXED_LENGTH, 'Roll No', $softErrors);
            if ($cleanRoll !== null) {
                if (isset($existingRolls[$cleanRoll])) {
                    $softErrors[] = "Roll No \"{$cleanRoll}\" already exists in the system";
                } elseif (isset($seenRolls[$cleanRoll])) {
                    $softErrors[] = "Roll No \"{$cleanRoll}\" appears more than once in this file";
                } else {
                    $seenRolls[$cleanRoll] = true;
                }
            }

            $cleanEnroll = $this->fitLength($enrollNo, self::MAX_FIXED_LENGTH, 'Enrollment No', $softErrors);
            if ($cleanEnroll !== null) {
                if (isset($existingEnrolls[$cleanEnroll])) {
                    $softErrors[] = "Enrollment No \"{$cleanEnroll}\" already exists in the system";
                } elseif (isset($seenEnrolls[$cleanEnroll])) {
                    $softErrors[] = "Enrollment No \"{$cleanEnroll}\" appears more than once in this file";
                } else {
                    $seenEnrolls[$cleanEnroll] = true;
                }
            }

            $cleanUin = self::nullIfEmpty($uinNo);
            if ($cleanUin !== null) {
                if (isset($existingUins[$cleanUin])) {
                    $softErrors[] = "UIN No \"{$cleanUin}\" already exists in the system";
                } elseif (isset($seenUins[$cleanUin])) {
                    $softErrors[] = "UIN No \"{$cleanUin}\" appears more than once in this file";
                } else {
                    $seenUins[$cleanUin] = true;
                }
            }

            $cleanExamForm = self::nullIfEmpty($examFormNo);
            if ($cleanExamForm !== null) {
                if (isset($existingExamForms[$cleanExamForm])) {
                    $softErrors[] = "Exam Form No \"{$cleanExamForm}\" already exists in the system";
                } elseif (isset($seenExamForms[$cleanExamForm])) {
                    $softErrors[] = "Exam Form No \"{$cleanExamForm}\" appears more than once in this file";
                } else {
                    $seenExamForms[$cleanExamForm] = true;
                }
            }

            // ── Admission source ──────────────────────────────────────
            // 'channel_partner' is the actual DB enum value — 'channel' (the
            // template's display word) is not, and used to fail silently at
            // insert time with a truncation error.
            $admSourceNorm = 'direct';
            $admSourceId   = null;
            $srcLower = strtolower($admSource);
            if (in_array($srcLower, ['center', 'centre'])) {
                $admSourceNorm = 'center';
                if ($sourceName !== '') {
                    $admSourceId = $centersLower[strtolower($sourceName)] ?? null;
                    if (!$admSourceId) $softErrors[] = "Center \"{$sourceName}\" not found — Source Name left unlinked";
                }
            } elseif (in_array($srcLower, ['channel', 'channel_partner', 'channel partner'])) {
                $admSourceNorm = 'channel_partner';
                if ($sourceName !== '') {
                    $admSourceId = $partnersLower[strtolower($sourceName)] ?? null;
                    if (!$admSourceId) $softErrors[] = "Channel Partner \"{$sourceName}\" not found — Source Name left unlinked";
                }
            } elseif ($srcLower === 'online') {
                $admSourceNorm = 'online';
            } elseif ($srcLower !== '' && $srcLower !== 'direct') {
                $softErrors[] = "Admission Source \"{$admSource}\" not recognized — treated as Direct";
            }

            // ── Date parsing ──────────────────────────────────────────
            $parsedAdmDate     = $this->parseDate($admDate)     ?? now()->toDateString();
            $parsedDob         = $this->parseDate($dob);
            $parsedScholarDate = $this->parseDate($scholarDate);

            if ($dob !== '' && !$parsedDob)         $softErrors[] = "DOB \"{$dob}\" invalid — left blank";
            if ($admDate !== '' && !$this->parseDate($admDate)) $softErrors[] = "Admission Date \"{$admDate}\" invalid — defaulted to today";
            if ($scholarDate !== '' && !$parsedScholarDate) $softErrors[] = "Scholarship Applied Date \"{$scholarDate}\" invalid — left blank";

            // ── Enum normalisation ────────────────────────────────────
            // Mapped to the exact enum values the `students` table accepts (see
            // create_students_table migration) — a value that merely LOOKS right
            // (e.g. 'general' instead of 'gen', 'readmission' instead of
            // 're_admission') fails at insert time with a MySQL "Data truncated"
            // error instead of a friendly validation message, since these are
            // native ENUM columns, not free-text.
            $genderNorm = match(strtolower(trim($gender))) { 'male' => 'male', 'female' => 'female', 'other' => 'other', '' => null, default => null };
            if ($gender !== '' && $genderNorm === null) {
                $softErrors[] = "Gender \"{$gender}\" not recognized — left blank";
            }
            $categoryNorm   = match(strtolower(trim($category))) {
                'general', 'gen' => 'gen',
                'obc'            => 'obc',
                'sc'             => 'sc',
                'st'             => 'st',
                'ews'            => 'ews',
                'others', 'other'=> 'others',
                default          => null,
            };
            if ($category !== '' && $categoryNorm === null) {
                $softErrors[] = "Category \"{$category}\" not recognized — left blank";
            }
            $maritalNorm    = match(strtolower(trim($maritalStatus))) {
                '', 'single'        => 'single',
                'married'           => 'married',
                'divorced'          => 'divorced',
                'widowed'           => 'widowed',
                default             => null,
            };
            if ($maritalNorm === null) {
                $softErrors[] = "Marital Status \"{$maritalStatus}\" not recognized — treated as Single";
                $maritalNorm = 'single';
            }
            $admTypeNorm    = match(strtolower(trim($admType))) {
                '', 'new'                        => 'new',
                'lateral'                        => 'lateral',
                'transfer'                       => 'transfer',
                'readmission', 're_admission', 're-admission' => 're_admission',
                default                          => null,
            };
            if ($admTypeNorm === null) {
                $softErrors[] = "Admission Type \"{$admType}\" not recognized — treated as New";
                $admTypeNorm = 'new';
            }
            // special_category is a free-text varchar column (not an ENUM), so
            // an unrecognized value is passed through as-is instead of rejected.
            $specialCatNorm = match(strtolower(trim($specialCat))) {
                '', 'none', 'na', 'n/a'                  => 'none',
                'scholarship quota', 'scholarship_quota' => 'scholarship_quota',
                'sports quota', 'sports_quota', 'sports' => 'sports_quota',
                'pwd'                                    => 'pwd',
                'ex_serviceman', 'ex-serviceman', 'ex serviceman' => 'ex_serviceman',
                'ncc'                                    => 'ncc',
                'others', 'other'                        => 'others',
                default                                  => mb_substr(trim($specialCat), 0, 50),
            };

            $religionNorm = null;
            if ($religion !== '') {
                $religionLower = strtolower(trim($religion));
                if (in_array($religionLower, self::RELIGION_OPTIONS, true)) {
                    $religionNorm = $religionLower;
                } else {
                    $softErrors[] = "Religion \"{$religion}\" not recognized — left blank";
                }
            }

            $guardianRelNorm = null;
            if ($guardianRel !== '') {
                $guardianRelLower = strtolower(trim($guardianRel));
                if (in_array($guardianRelLower, self::GUARDIAN_RELATION_OPTIONS, true)) {
                    $guardianRelNorm = $guardianRelLower;
                } else {
                    $softErrors[] = "Guardian Relation \"{$guardianRel}\" not recognized — left blank";
                }
            }

            $scholarTypeNorm = null;
            if ($scholarType !== '') {
                $scholarTypeLower = strtolower(str_replace([' ', '-'], '_', trim($scholarType)));
                $scholarTypeNorm = match ($scholarTypeLower) {
                    'govt_central', 'central_govt', 'central_government', 'government_central' => 'govt_central',
                    'govt_state', 'state_govt', 'state_government', 'government_state' => 'govt_state',
                    'university' => 'university',
                    'institute', 'college' => 'institute',
                    'private' => 'private',
                    'other', 'others' => 'other',
                    default => null,
                };
                if ($scholarTypeNorm === null) {
                    $softErrors[] = "Scholarship Type \"{$scholarType}\" not recognized — left blank. Use: Govt Central / Govt State / University / Institute / Private / Other";
                }
            }

            $emailNorm = null;
            if ($email !== '') {
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $emailNorm = $email;
                } else {
                    $softErrors[] = "Email \"{$email}\" is not valid — left blank";
                }
            }

            $scholarAmtNorm = null;
            if ($scholarAmt !== '') {
                if (is_numeric($scholarAmt)) {
                    $scholarAmtNorm = (float) $scholarAmt;
                } else {
                    $softErrors[] = "Scholarship Amount \"{$scholarAmt}\" is not numeric — left blank";
                }
            }
            if ($scholarAmtNorm !== null && $scholarAmtNorm < 0) {
                $softErrors[] = "Scholarship Amount \"{$scholarAmt}\" cannot be negative — left blank";
                $scholarAmtNorm = null;
            }

            // ── Student Type ──────────────────────────────────────────
            // Must resolve to one of the institute's own types (their slug drives fee-rule
            // matching); free text is never stored as typed.
            $studentTypeNorm = 'regular';
            if ($studentType !== '') {
                $studentTypeKey  = strtolower(trim($studentType));
                $studentTypeNorm = $studentTypesLower[$studentTypeKey]
                    ?? $studentTypesLower[str_replace([' ', '-'], '_', $studentTypeKey)]
                    ?? null;
                if ($studentTypeNorm === null) {
                    $softErrors[] = "Student Type \"{$studentType}\" not recognized — treated as Regular. Use a name from the Instructions sheet";
                    $studentTypeNorm = 'regular';
                }
            }

            // ── Fixed-length columns — too-long values are flagged here instead of
            // failing at insert time (after the user already confirmed the preview).
            $aadharNorm       = $this->fitLength(preg_replace('/[^0-9\-]/', '', $aadhar), 20, 'Aadhar No', $softErrors);
            $apaarNorm        = $this->fitLength($apaar, 20, 'APAAR No', $softErrors);
            $fatherMobileNorm = $this->fitLength(preg_replace('/[^0-9]/', '', $fatherMobile), 15, 'Father Mobile', $softErrors);
            $motherMobileNorm = $this->fitLength(preg_replace('/[^0-9]/', '', $motherMobile), 15, 'Mother Mobile', $softErrors);
            $guardianMobileNorm = $this->fitLength(preg_replace('/[^0-9]/', '', $guardianMobile), 15, 'Guardian Mobile', $softErrors);
            $permPinNorm      = $this->fitLength($permPin, 10, 'Perm Pincode', $softErrors);
            $commPinNorm      = $this->fitLength($commPin, 10, 'Comm Pincode', $softErrors);
            $examFormNorm     = $this->fitLength($examFormNo, 50, 'Exam Form No', $softErrors);
            $uinNorm          = $this->fitLength($uinNo, 50, 'UIN No', $softErrors);
            $srNorm           = $this->fitLength($srNo, self::MAX_FIXED_LENGTH, 'SR No', $softErrors);
            $instFormNorm     = $this->fitLength($instFormNo, 50, 'Institute Form No', $softErrors);
            $refNorm          = $this->fitLength($refNo, 100, 'Reference No', $softErrors);

            // ── Subject enrollment (optional) ─────────────────────────
            // Course/Stream stay mandatory as before; individual subjects do
            // not. Unmatched subject names are skipped (soft error), not
            // blocking. Compulsory subjects for the stream/year are always
            // auto-included, same as the normal admission form.
            $subjectRoleRows = [];
            if ($streamObj) {
                $cacheKey = $streamObj->id . '|' . $yearNumber;
                if (!isset($subjectLookupCache[$cacheKey])) {
                    $subjectLookupCache[$cacheKey] = [
                        'available'   => $streamObj->subjectsForYear($yearNumber)->get()
                            ->mapWithKeys(fn($s) => [strtolower(trim($s->name)) => ['id' => $s->id, 'role' => strtolower((string) $s->pivot->subject_role)]]),
                        'compulsory'  => $streamObj->compulsorySubjectsForYear($yearNumber)->get()
                            ->map(fn($s) => ['subject_id' => $s->id, 'subject_role' => $s->pivot->subject_role]),
                    ];
                }
                $subjectCacheEntry = $subjectLookupCache[$cacheKey];

                foreach (['major' => $majorSubjectsRaw, 'minor' => $minorSubjectsRaw] as $role => $rawList) {
                    foreach (array_filter(array_map('trim', explode(',', $rawList)), fn($v) => $v !== '') as $subjName) {
                        $found  = $subjectCacheEntry['available'][strtolower($subjName)] ?? null;
                        $subjId = $found['id'] ?? null;
                        if ($subjId) {
                            $subjectRoleRows[] = ['subject_id' => $subjId, 'subject_role' => $role, 'is_auto_included' => false];
                            // The column decides the role (it is kept as typed) — only warn when it differs from
                            // how the stream defines this subject. Never blocks the row.
                            if (in_array($found['role'], ['major', 'minor'], true) && $found['role'] !== $role) {
                                $softErrors[] = "Subject \"{$subjName}\" is a " . ucfirst($found['role']) . " subject in \"{$streamName}\" but was entered under " . ucfirst($role) . " — saved as " . ucfirst($role) . ", please check";
                            }
                        } else {
                            $softErrors[] = ucfirst($role) . " Subject \"{$subjName}\" not found for \"{$streamName}\" Semester {$sem} — skipped";
                        }
                    }
                }

                foreach ($subjectCacheEntry['compulsory'] as $compulsory) {
                    $subjectRoleRows[] = $compulsory + ['is_auto_included' => true];
                }
            }

            $rowData = [
                'row_num'                  => $rowNum,
                'student_uid'              => $cleanUid,
                'name'                     => $name,
                'mobile'                   => $mobile,
                'course_name'              => $courseObj?->name ?? $courseName,
                'stream_name'              => $streamObj?->name ?? $streamName,
                'course_id'                => $courseId,
                'course_type_id'           => $courseObj?->course_type_id ?? null,
                'stream_id'                => $streamId,
                'current_semester'         => $sem,
                'year_number'              => $yearNumber,
                'subject_role_rows'        => $subjectRoleRows,
                'enrollment_no'            => $cleanEnroll,
                'roll_no'                  => $cleanRoll,
                'uin_no'                   => $uinNorm,
                'exam_form_no'             => $examFormNorm,
                'institute_form_no'        => $instFormNorm,
                'sr_no'                    => $srNorm,
                'reference_no'             => $refNorm,
                'admission_type'           => $admTypeNorm,
                'admission_source'         => $admSourceNorm,
                'admission_source_id'      => $admSourceId,
                'admission_date'           => $parsedAdmDate,
                'gap_year'                 => strtolower($gapYear) === 'yes',
                'father_name'              => self::nullIfEmpty($fatherName),
                'father_mobile'            => $fatherMobileNorm,
                'father_occupation'        => self::nullIfEmpty($fatherOcc),
                'mother_name'              => self::nullIfEmpty($motherName),
                'mother_mobile'            => $motherMobileNorm,
                'mother_occupation'        => self::nullIfEmpty($motherOcc),
                'guardian_name'            => self::nullIfEmpty($guardianName),
                'guardian_mobile'          => $guardianMobileNorm,
                'guardian_relation'        => $guardianRelNorm,
                'email'                    => $emailNorm,
                'dob'                      => $parsedDob,
                'gender'                   => $genderNorm,
                'category'                 => $categoryNorm,
                'special_category'         => $specialCatNorm,
                'religion'                 => $religionNorm,
                'nationality'              => match(strtolower(trim($nationality))) {
                    'indian'      => 'indian',
                    'nepali'      => 'nepali',
                    'bhutanese'   => 'bhutanese',
                    'sri_lankan', 'srilankan', 'sri lankan' => 'sri_lankan',
                    'others', 'other' => 'others',
                    default       => 'indian',
                },
                'marital_status'           => $maritalNorm,
                'aadhar_no'                => $aadharNorm,
                'apaar_no'                 => $apaarNorm,
                'student_type'             => $studentTypeNorm,
                'perm_address'             => self::nullIfEmpty($permAddr),
                'perm_village'             => self::nullIfEmpty($permVillage),
                'perm_post'                => self::nullIfEmpty($permPost),
                'perm_thana'               => self::nullIfEmpty($permThana),
                'perm_district'            => self::nullIfEmpty($permDist),
                'perm_state'               => self::nullIfEmpty($permState),
                'perm_pincode'             => $permPinNorm,
                'comm_same_as_perm'        => strtolower($commSame) === 'yes',
                'comm_address'             => self::nullIfEmpty($commAddr),
                'comm_city'                => self::nullIfEmpty($commCity),
                'comm_post'                => self::nullIfEmpty($commPost),
                'comm_thana'               => self::nullIfEmpty($commThana),
                'comm_district'            => self::nullIfEmpty($commDist),
                'comm_state'               => self::nullIfEmpty($commState),
                'comm_pincode'             => $commPinNorm,
                'has_scholarship'          => strtolower($hasScholar) === 'yes',
                'scholarship_name'         => self::nullIfEmpty($scholarName),
                'scholarship_type'         => $scholarTypeNorm,
                'scholarship_authority'    => self::nullIfEmpty($scholarAuth),
                'scholarship_amount'       => $scholarAmtNorm,
                'scholarship_ref_no'       => self::nullIfEmpty($scholarRef),
                'scholarship_applied_date' => $parsedScholarDate,
                'student_status'           => $statusNorm,
                'soft_errors'              => $softErrors,
                'errors'                   => array_merge($hardErrors, $softErrors),
            ];

            if (!empty($hardErrors)) {
                $invalidRows[] = $rowData;
            } elseif (!empty($softErrors)) {
                $softRows[] = $rowData;
            } else {
                $validRows[] = $rowData;
            }
        }

        if (empty($validRows) && empty($softRows) && empty($invalidRows)) {
            return back()->withErrors(['file' => 'No readable data found in the file.']);
        }

        // Store valid + soft-issue rows in session with an expiring token —
        // import() decides at confirm time whether to include the soft ones.
        $token = Str::random(48);
        session([
            'bulk_import_token'      => $token,
            'bulk_import_session_id' => $session->id,
            'bulk_import_rows'       => $validRows,
            'bulk_import_soft_rows'  => $softRows,
            'bulk_import_expires_at' => now()->addMinutes(self::SESSION_TTL)->timestamp,
        ]);

        return view('institute.admission.bulk-import-preview', compact(
            'validRows', 'softRows', 'invalidRows', 'token', 'session'
        ));
    }

    // ── Import: consume session and create students ───────────────────
    public function import(Request $request)
    {
        $this->ensureBulkImportAccess();
        $request->validate(['token' => ['required', 'string', 'size:48']]);

        $instituteId = $this->instituteId();

        // Token & expiry check
        if (session('bulk_import_token') !== $request->token) {
            return redirect()->route('admissions.bulk-import.index')
                ->withErrors(['token' => 'Import session expired or invalid. Please upload the file again.']);
        }
        if ((int) session('bulk_import_expires_at', 0) < now()->timestamp) {
            session()->forget(['bulk_import_token', 'bulk_import_rows', 'bulk_import_soft_rows', 'bulk_import_session_id', 'bulk_import_expires_at']);
            return redirect()->route('admissions.bulk-import.index')
                ->withErrors(['token' => 'Import session expired (30 min limit). Please upload again.']);
        }

        $sessionId  = (int) session('bulk_import_session_id');
        $rows       = session('bulk_import_rows', []);
        $softRows   = session('bulk_import_soft_rows', []);
        $includeSoft = $request->boolean('include_soft_rows');
        $softIncludedCount = $includeSoft ? count($softRows) : 0;
        if ($includeSoft) {
            $rows = array_merge($rows, $softRows);
        }

        $sessionKeys = ['bulk_import_token', 'bulk_import_rows', 'bulk_import_soft_rows', 'bulk_import_session_id', 'bulk_import_expires_at'];
        $pendingRoute = 'admissions.bulk-import.pending.index';

        // A large file can outlive the web server's timeout. Keep processing after the browser
        // gives up, and make the import resumable: the token stays valid until the LAST row is
        // done, finished rows are remembered (cache), and a retry simply skips them — nothing is
        // imported twice and nothing has to be uploaded again.
        @set_time_limit(900);
        ignore_user_abort(true);

        // Single-flight guard (replaces "consume the token first"): a double-click or a retry
        // while the first request is still running must not process the same rows twice.
        $lock = null;
        try {
            $lock = Cache::lock('bulk-import:' . $request->token, 900);
            if (!$lock->get()) {
                return redirect()->route($pendingRoute)->with('warning',
                    'This import is still running in the background. Please wait a minute and refresh this page — the imported students appear below. Do not upload the file again.');
            }
        } catch (\Throwable $e) {
            // Lock backend unavailable — fall back to the old behaviour: consume the token
            // before processing so a double-submit can never import the rows twice.
            report($e);
            $lock = null;
            session()->forget($sessionKeys);
        }

        // Verify session still belongs to institute
        $academicSession = AcademicSession::where('id', $sessionId)
            ->where('institute_id', $instituteId)
            ->first();

        if (!$academicSession || empty($rows)) {
            $lock?->release();
            session()->forget($sessionKeys);
            return redirect()->route('admissions.bulk-import.index')
                ->withErrors(['token' => 'No valid rows to import.']);
        }

        $doneKey  = 'bulk_import_done:' . $request->token;
        $done     = Cache::get($doneKey, []);   // row_num => true, rows already saved by an earlier attempt
        $resumed  = 0;

        // Re-verify course/stream still exist, are active, and belong to this
        // institute — the preview snapshot can be up to 30 minutes old.
        $validCourseIds = Course::where('institute_id', $instituteId)->where('status', true)->pluck('id')->flip();
        $validStreamIds = CourseStream::whereIn('course_id', $validCourseIds->keys())->where('status', true)->pluck('id')->flip();

        $year      = StudentIdService::getYearFromSession($academicSession->name);
        $imported  = 0;
        $failed    = 0;
        $lastError = null;

        // Load course parts for year-number lookup
        $coursePartsByYear = CoursePart::whereIn('course_id', array_unique(array_column($rows, 'course_id')))
            ->get()
            ->groupBy(fn($p) => $p->course_id . '|' . $p->year_number);

        try {
            // Each row gets its own transaction: a row that fails half-way (e.g. the fee
            // charge throws after the student row was created) rolls back completely
            // instead of leaving a fee-less student behind, and the admission_counters
            // lock taken by generateStudentId() is released per row rather than held for
            // the whole file (which would block every other admission in the meantime).
            foreach ($rows as $rowData) {
                $rowNum = $rowData['row_num'] ?? null;
                if ($rowNum !== null && isset($done[$rowNum])) {
                    $resumed++;
                    continue;
                }

                try {
                    DB::transaction(fn() => $this->importRow(
                        $rowData, $instituteId, $sessionId, $year,
                        $coursePartsByYear, $validCourseIds, $validStreamIds
                    ));
                    $imported++;
                    if ($rowNum !== null) {
                        $done[$rowNum] = true;
                        Cache::put($doneKey, $done, now()->addHours(2));
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    $lastError = $e->getMessage();
                    \Log::error('Bulk import row failed', [
                        'row'   => $rowData['row_num'] ?? '?',
                        'name'  => $rowData['name'] ?? '?',
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Whole file processed — only now is the token spent.
            session()->forget($sessionKeys);
            Cache::forget($doneKey);
        } finally {
            $lock?->release();
        }

        $imported += $resumed; // rows saved by an earlier, interrupted attempt of this same import

        if ($imported === 0) {
            $errMsg = $lastError
                ? "Import failed. No students were saved. Error: {$lastError}"
                : "Import failed — no students were saved. Please try again or contact support.";
            return redirect()->route('admissions.bulk-import.index')->withErrors(['import' => $errMsg]);
        }

        $msg = "{$imported} student(s) imported and are now Pending review.";
        if ($softIncludedCount > 0) $msg .= " ({$softIncludedCount} of them had minor data issues you chose to import anyway.)";
        if ($failed > 0) $msg .= " {$failed} row(s) failed to save — check Laravel logs.";
        $msg .= " Go to Bulk Import Pending Review to confirm each student's fee history before they become Active.";

        AuditLogService::log(
            $instituteId,
            'admission',
            'bulk_import_completed',
            $msg,
            null,
            ['session_id' => $sessionId, 'imported' => $imported, 'resumed' => $resumed, 'failed' => $failed, 'soft_issue_rows_included' => $softIncludedCount]
        );

        return redirect()->route($pendingRoute)->with('success', $msg);
    }

    // ── Create one student (+ fee charge, dues, subjects, identity) from a
    // validated preview row. Always called inside a per-row transaction (see import()).
    private function importRow(
        array $rowData, int $instituteId, int $sessionId, int $year,
        $coursePartsByYear, $validCourseIds, $validStreamIds
    ): void {
        if (!isset($validCourseIds[$rowData['course_id'] ?? 0]) || !isset($validStreamIds[$rowData['stream_id'] ?? 0])) {
            throw new \RuntimeException('Course or Stream is no longer active/available.');
        }

        // Generate or use provided UID
        $uid = $rowData['student_uid'] ?: null;
        if (!$uid) {
            $uid = StudentIdService::generateStudentId($instituteId, $year);
        } elseif (Student::where('student_uid', $uid)->exists()) {
            // Provided UID already taken (student_uid is unique across ALL institutes,
            // so this check must not be scoped) — auto-generate instead
            $uid = StudentIdService::generateStudentId($instituteId, $year);
        }

        // Resolve course part from the year computed at preview time
        // (course's own semesters-per-year, not a hardcoded ÷2).
        $yearNumber  = $rowData['year_number'] ?? 1;
        $partKey     = ($rowData['course_id'] ?? 0) . '|' . $yearNumber;
        $coursePartId = $coursePartsByYear->get($partKey)?->first()?->id ?? null;

        $student = Student::create([
            'institute_id'             => $instituteId,
            'academic_session_id'      => $sessionId,
            'student_uid'              => $uid,
            'name'                     => $rowData['name'],
            'mobile'                   => $rowData['mobile'],
            'email'                    => $rowData['email'],
            'dob'                      => $rowData['dob'],
            'gender'                   => $rowData['gender'],
            'religion'                 => $rowData['religion'],
            'category'                 => $rowData['category'],
            'special_category'         => $rowData['special_category'],
            'nationality'              => $rowData['nationality'],
            'marital_status'           => $rowData['marital_status'],
            'aadhar_no'                => $rowData['aadhar_no'],
            'apaar_no'                 => $rowData['apaar_no'],
            'student_type'             => $rowData['student_type'],
            'father_name'              => $rowData['father_name'],
            'father_mobile'            => $rowData['father_mobile'],
            'father_occupation'        => $rowData['father_occupation'],
            'mother_name'              => $rowData['mother_name'],
            'mother_mobile'            => $rowData['mother_mobile'],
            'mother_occupation'        => $rowData['mother_occupation'],
            'guardian_name'            => $rowData['guardian_name'],
            'guardian_mobile'          => $rowData['guardian_mobile'],
            'guardian_relation'        => $rowData['guardian_relation'],
            'enrollment_no'            => $rowData['enrollment_no'],
            'roll_no'                  => $rowData['roll_no'],
            'uin_no'                   => $rowData['uin_no'],
            'exam_form_no'             => $rowData['exam_form_no'],
            'institute_form_no'        => $rowData['institute_form_no'],
            'sr_no'                    => $rowData['sr_no'],
            'reference_no'             => $rowData['reference_no'],
            'admission_type'           => $rowData['admission_type'],
            'admission_source'         => $rowData['admission_source'],
            'admission_source_id'      => $rowData['admission_source_id'],
            'admission_date'           => $rowData['admission_date'],
            'submitted_date'           => now()->toDateString(),
            'gap_year'                 => $rowData['gap_year'],
            'course_type_id'           => $rowData['course_type_id'],
            'course_stream_id'         => $rowData['stream_id'],
            'course_part_id'           => $coursePartId,
            'current_semester'         => $rowData['current_semester'],
            'perm_address'             => $rowData['perm_address'],
            'perm_village'             => $rowData['perm_village'],
            'perm_post'                => $rowData['perm_post'],
            'perm_thana'               => $rowData['perm_thana'],
            'perm_district'            => $rowData['perm_district'],
            'perm_state'               => $rowData['perm_state'],
            'perm_pincode'             => $rowData['perm_pincode'],
            'comm_same_as_perm'        => $rowData['comm_same_as_perm'],
            'comm_address'             => $rowData['comm_address'],
            'comm_city'                => $rowData['comm_city'],
            'comm_post'                => $rowData['comm_post'],
            'comm_thana'               => $rowData['comm_thana'],
            'comm_district'            => $rowData['comm_district'],
            'comm_state'               => $rowData['comm_state'],
            'comm_pincode'             => $rowData['comm_pincode'],
            'has_scholarship'          => $rowData['has_scholarship'],
            'scholarship_name'         => $rowData['scholarship_name'],
            'scholarship_type'         => $rowData['scholarship_type'],
            'scholarship_authority'    => $rowData['scholarship_authority'],
            'scholarship_amount'       => $rowData['scholarship_amount'],
            'scholarship_ref_no'       => $rowData['scholarship_ref_no'],
            'scholarship_applied_date' => $rowData['scholarship_applied_date'],
            // Every bulk-imported student is held at "Pending" — same as an online
            // admission awaiting approval: no login, hidden from active student lists,
            // fee collection blocked — until its fee-history review is approved on the
            // "Bulk Import Pending Review" page. The status the row should switch to
            // once approved (Active, or whatever Student Status the file specified for
            // a Passed Out/Detained/Transferred/Cancelled row) is remembered separately
            // so it isn't lost while the student sits pending.
            'status'                     => 'pending',
            'is_bulk_import'             => true,
            'bulk_import_target_status'  => $rowData['student_status'] ?? 'active',
            'is_quick_admission'       => false,
            'admitted_by_staff_id'     => Auth::guard('staff')->check() ? Auth::guard('staff')->id() : null,
            'admitted_by_type'         => Auth::guard('staff')->check() ? 'staff' : 'admin',
        ]);

        // Subjects are synced BEFORE the fee is charged: WalletService::onAdmission() reads
        // the student's enrolled subjects to add subject-linked fees (same order as the
        // normal admission flow). Subjects are optional here — when the sheet leaves them
        // blank they can be added later and the fee follows, as in quick admission.
        $subjectIds = [];
        if (!empty($rowData['subject_role_rows'])) {
            $subjectIds = StudentAcademicChangeService::syncSubjects(
                $student, $sessionId, $yearNumber, $rowData['subject_role_rows']
            );
        }

        // Only auto-charge the current-semester fee for students who are actually
        // still studying — a Passed Out/Detained/Transferred/Cancelled row is a
        // historical record, not a fresh enrollment. This still happens immediately
        // (while the student is "Pending"), matching how online admissions already
        // charge their fee as soon as the application is submitted, before staff
        // approval — see AdmissionApplicationController::store(). Only the PAST
        // semesters' fee history is deferred to the approval review.
        if (($rowData['student_status'] ?? 'active') === 'active') {
            WalletService::onAdmission($student);
        }

        $student->load('educationDetails');

        StudentAcademicIdentity::firstOrCreate(
            [
                'student_id'          => $student->id,
                'academic_session_id' => $student->academic_session_id,
            ],
            [
                'institute_id'              => $student->institute_id,
                'course_id'                 => $rowData['course_id'],
                'course_stream_id'          => $student->course_stream_id,
                'course_part_id'            => $student->course_part_id,
                'semester_at_time'          => $student->current_semester,
                'subjects_json'             => $subjectIds,
                'form_no'                   => last(explode('/', $student->student_uid)),
                'sr_no_snapshot'            => $student->sr_no,
                'enrollment_no_snapshot'    => $student->enrollment_no,
                'roll_no_snapshot'          => $student->roll_no,
                'admission_source_snapshot' => $student->admission_source,
                'source'                    => 'admission',
                'admission_type'            => $student->admission_type ?? 'new',
                'profile_snapshot'          => StudentSnapshotBuilder::build($student),
            ]
        );
    }

    // ── Helper: parse date from common formats or Excel serial number ─
    private function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;

        // Excel stores dates as serial numbers (e.g. 36932 = 15/08/2002)
        // This happens when setReadDataOnly(true) skips cell formatting
        if (is_numeric($value) && (float)$value > 1000) {
            try {
                $dt = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float)$value);
                return $dt->format('Y-m-d');
            } catch (\Throwable) {}
        }

        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'd-m-y', 'Y/m/d'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $value);
            if ($dt && $dt->format($fmt) === $value) {
                return $dt->format('Y-m-d');
            }
        }
        return null;
    }
}
