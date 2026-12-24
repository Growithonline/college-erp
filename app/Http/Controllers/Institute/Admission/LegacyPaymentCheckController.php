<?php

namespace App\Http\Controllers\Institute\Admission;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\StudentWallet;
use App\Models\FeeInvoice;
use App\Models\InstituteBankAccount;
use App\Services\AuditLogService;
use App\Services\LegacyPaymentImporter;
use App\Services\LegacyReceiptFileParser;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Http\Request;

// DRY-RUN ONLY. For an uploaded Excel of old-system receipts it works out, per student, what would
// happen if those receipts were brought in as real payments against the CURRENT session's fee:
// ERP charge vs. what the old system says was paid, and the balance left afterwards.
// It reads only — no invoice, wallet, journal or any other table is written.
//
// The uploaded file is parked in a temp file (token). Runs in small AJAX chunks (CHUNK students per request) so a 15,000-receipt batch cannot hit a
// server timeout; the page collects the rows and builds the CSV in the browser.
class LegacyPaymentCheckController extends Controller
{
    private const CHUNK = 40;
    private const APPLY_CHUNK = 10;
    private const UNDO_CHUNK  = 40;
    private const EPS   = 0.01;

    private function instituteId(): int
    {
        // Money feature: institute admin only (web guard), never staff/center/partner.
        $user = auth()->guard('web')->user();
        abort_if(!$user || !$user->institute_id, 403, 'Only the institute admin can use this.');
        return (int) $user->institute_id;
    }

    private function dir(): string
    {
        return storage_path('app/payment-import-previews');
    }

    private function path(string $token): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . $token . '.json';
    }

    private function load(string $token, int $instituteId): array
    {
        abort_if(!preg_match('/^[A-Za-z0-9]{40}$/', $token) || !is_file($this->path($token)), 404, 'This check has expired. Please upload the file again.');
        $data = json_decode((string) file_get_contents($this->path($token)), true);
        abort_if(!is_array($data) || ($data['institute_id'] ?? 0) !== $instituteId || ($data['expires_at'] ?? 0) < now()->timestamp, 404, 'This check has expired. Please upload the file again.');
        return $data;
    }

    public function index()
    {
        $this->instituteId();
        return view('institute.admission.legacy-receipts.payment-upload', ['maxRows' => LegacyReceiptFileParser::MAX_ROWS]);
    }

    // Upload: read + match the file, park the result in a temp file, then show the dry-run page.
    public function upload(Request $request)
    {
        $instituteId = $this->instituteId();
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240']]);
        @set_time_limit(300);

        $parsed = (new LegacyReceiptFileParser())->parse($request->file('file')->getRealPath(), $instituteId);
        if (isset($parsed['error'])) {
            return back()->withErrors(['file' => $parsed['error']]);
        }

        File::ensureDirectoryExists($this->dir());
        foreach (File::files($this->dir()) as $old) { // housekeeping
            if ($old->getMTime() < now()->subHours(6)->timestamp) @unlink($old->getPathname());
        }
        $token = Str::random(40);
        file_put_contents($this->path($token), json_encode([
            'institute_id' => $instituteId,
            'expires_at'   => now()->addHours(3)->timestamp,
            'source_file'  => mb_substr($request->file('file')->getClientOriginalName(), 0, 190),
            'counts'       => $parsed['counts'],
            'total'        => $parsed['total'],
            'matched'      => $parsed['matched'],
            'problems'     => $parsed['problems'],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return redirect()->route('admissions.payment-import.check', $token);
    }

    public function show(string $token)
    {
        $data = $this->load($token, $this->instituteId());
        return view('institute.admission.legacy-receipts.payment-check', [
            'token'    => $token,
            'file'     => $data['source_file'],
            'counts'   => $data['counts'],
            'receipts' => count($data['matched']),
            'students' => collect($data['matched'])->pluck('student_id')->unique()->count(),
            'problemCount' => count($data['problems']),
            'batch'    => $this->batchId($token),
            'banks'    => InstituteBankAccount::where('institute_id', $this->instituteId())->where('is_active', true)->orderBy('sort_order')->get(),
            'centers'  => $this->nonCashCenters($data),
        ]);
    }

    public function problems(string $token)
    {
        $data = $this->load($token, $this->instituteId());
        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Excel Row', 'Status', 'Reason', 'Receipt No', 'Student Name', 'Father Name', 'UIN', 'Roll No', 'Paid Amount']);
            $cell = fn($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v;
            foreach ($data['problems'] as $p) {
                fputcsv($out, [$p['row'], $p['status'], $p['reason'], $cell($p['receipt_no']), $cell($p['name']), $cell($p['father']), $cell($p['uin']), $cell($p['roll']), $p['paid']]);
            }
            fclose($out);
        }, 'receipts_not_matched.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function chunk(Request $request, string $token)
    {
        $instituteId = $this->instituteId();
        $data = $this->load($token, $instituteId);
        $offset = max(0, (int) $request->input('offset', 0));
        @set_time_limit(120);

        $byStudent = collect($data['matched'])->map(fn($r) => (object) $r)->groupBy('student_id');
        $ids = $byStudent->keys()->sort()->values();
        $total = $ids->count();
        $slice = $ids->slice($offset, self::CHUNK)->values();

        $students = Student::with('session:id,name')->where('institute_id', $instituteId)
            ->whereIn('id', $slice)->get()->keyBy('id');

        $rows = [];
        foreach ($slice as $sid) {
            $student = $students->get($sid);
            if (!$student) continue;
            $receipts = $byStudent->get($sid)->sortBy('receipt_date')->values();
            try {
                $rows[] = $this->plan($student, $receipts);
            } catch (\Throwable $e) {
                report($e);
                $rows[] = $this->row($student, 'error', 'Could not be calculated: ' . mb_substr($e->getMessage(), 0, 120));
            }
        }

        $next = $offset + self::CHUNK;
        return response()->json(['rows' => $rows, 'total' => $total, 'next' => $next < $total ? $next : null]);
    }

    // One batch id per upload (same token => same batch), so a retried run stays idempotent.
    private function batchId(string $token): string
    {
        return 'OP' . strtoupper(substr(md5($token), 0, 10));
    }

    // Fee centers of the file's non-cash receipts => number of such receipts.
    private function nonCashCenters(array $data): array
    {
        $out = [];
        foreach ($data['matched'] as $r) {
            if ((float) $r['paid_amount'] > 0 && LegacyPaymentImporter::mapMode($r['payment_mode']) !== 'cash') {
                $k = $r['fee_center'] ?: '';
                $out[$k] = ($out[$k] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }

    // ── Step 3: confirm. Writes real payments, a few students per request. ────────────────
    public function apply(Request $request, string $token)
    {
        $instituteId = $this->instituteId();
        $data = $this->load($token, $instituteId);
        $request->validate([
            'offset'      => ['nullable', 'integer', 'min:0'],
            'bank_mode'   => ['required', 'in:single,center'],
            'bank_id'     => ['nullable', 'integer'],
            'center_bank' => ['nullable', 'array'],
            'center_bank.*' => ['nullable', 'integer'],
            'confirmed'   => ['accepted'],
        ]);

        $validBanks = InstituteBankAccount::where('institute_id', $instituteId)->where('is_active', true)->pluck('id')->map(fn($i) => (int) $i)->all();
        $pick = fn($id) => $id && in_array((int) $id, $validBanks, true) ? (int) $id : null;
        $single   = $pick($request->input('bank_id'));
        $perCentre = [];
        foreach ((array) $request->input('center_bank', []) as $name => $id) {
            $perCentre[LegacyPaymentImporter::norm((string) $name)] = $pick($id);
        }
        $default = $single;
        $bankFor = $request->bank_mode === 'single'
            ? fn(?string $center) => $single
            : fn(?string $center) => $perCentre[LegacyPaymentImporter::norm((string) $center)] ?? $default;

        @set_time_limit(180);
        ignore_user_abort(true);
        $offset = (int) $request->input('offset', 0);
        $batch  = $this->batchId($token);

        $byStudent = collect($data['matched'])->map(fn($r) => (object) $r)->groupBy('student_id');
        $ids = $byStudent->keys()->sort()->values();
        $total = $ids->count();
        $slice = $ids->slice($offset, self::APPLY_CHUNK)->values();
        $students = Student::with('session:id,name')->where('institute_id', $instituteId)->whereIn('id', $slice)->get()->keyBy('id');

        $actor = (string) (auth()->guard('web')->user()?->name ?? 'Institute Admin');
        $importer = new LegacyPaymentImporter();
        $results = [];
        foreach ($slice as $sid) {
            if ($student = $students->get($sid)) {
                $results = array_merge($results, $importer->importStudent($student, $byStudent->get($sid), $batch, $bankFor, $actor));
            }
        }

        $imported = count(array_filter($results, fn($x) => $x['status'] === 'imported'));
        if ($imported > 0) {
            AuditLogService::log($instituteId, 'fee', 'old_payments_imported',
                "Brought in {$imported} receipt(s) from the previous system (batch {$batch}).", null, ['batch' => $batch, 'imported' => $imported]);
        }

        $next = $offset + self::APPLY_CHUNK;
        return response()->json(['results' => $results, 'total' => $total, 'next' => $next < $total ? $next : null, 'batch' => $batch]);
    }

    // Undo (chunked): cancels this upload's imported invoices through the normal cancel path, which
    // reverses the student wallet, institute wallet and journal. The old receipt number is released
    // so the file can be brought in again.
    public function undo(Request $request, string $token)
    {
        $instituteId = $this->instituteId();
        abort_if(!preg_match('/^[A-Za-z0-9]{40}$/', $token), 404);
        $batch = $this->batchId($token);
        @set_time_limit(180);
        ignore_user_abort(true);

        $invoices = FeeInvoice::where('institute_id', $instituteId)->where('import_batch', $batch)
            ->where('is_cancelled', false)->orderBy('id')->limit(self::UNDO_CHUNK)->get();
        $actor = auth()->guard('web')->id();

        foreach ($invoices as $inv) {
            DB::transaction(function () use ($inv, $actor) {
                $fresh = FeeInvoice::where('id', $inv->id)->lockForUpdate()->first();
                if (!$fresh || $fresh->is_cancelled) return;
                $fresh->update([
                    'is_cancelled' => true, 'cancel_reason' => 'Undo of old-payment import ' . $fresh->import_batch . ' (receipt ' . $fresh->import_receipt_no . ')',
                    'cancelled_at' => now(), 'cancelled_by' => $actor, 'import_receipt_no' => null,
                ]);
                WalletService::onFeeCancel($fresh);
            });
        }

        $left = FeeInvoice::where('institute_id', $instituteId)->where('import_batch', $batch)->where('is_cancelled', false)->count();
        if ($invoices->isNotEmpty() && $left === 0) {
            AuditLogService::log($instituteId, 'fee', 'old_payments_undone', "Undid old-payment import {$batch}.", null, ['batch' => $batch]);
        }
        return response()->json(['cancelled' => $invoices->count(), 'left' => $left]);
    }

    private function row(Student $s, string $status, string $note, array $extra = []): array
    {
        return $extra + [
            'student_id' => $s->id, 'uid' => $s->student_uid, 'name' => $s->name, 'father' => $s->father_name,
            'status' => $status, 'note' => $note,
            'receipts' => 0, 'charged' => 0, 'pending' => 0, 'paid' => 0, 'discount' => 0, 'fine' => 0,
            'after' => 0, 'excess' => 0, 'wallet' => 0, 'skipped' => 0,
        ];
    }

    private function plan(Student $student, $receipts): array
    {
        $sid     = (int) $student->academic_session_id;
        $sessKey = LegacyPaymentImporter::norm($student->session?->name);

        // Only receipts of the student's CURRENT session become payments; others stay record-only.
        $current = $receipts->filter(fn($r) => ($r->academic_session_id && (int) $r->academic_session_id === $sid)
            || ($r->session_name && LegacyPaymentImporter::norm($r->session_name) === $sessKey));
        $skipped = $receipts->count() - $current->count();

        $notes = [];
        if ($skipped) $notes[] = "{$skipped} receipt(s) of another/unknown session left as record only";

        if ($student->status !== 'active') {
            return $this->row($student, 'not_active', "Student status is '{$student->status}'", ['skipped' => $receipts->count()]);
        }
        if ($current->isEmpty()) {
            return $this->row($student, 'no_current', implode('; ', $notes) ?: 'No receipt of the current session', ['skipped' => $skipped]);
        }

        $paid = round((float) $current->sum('paid_amount'), 2);
        $disc = round((float) $current->sum('discount'), 2);
        $fine = round((float) $current->sum('fine'), 2);

        foreach ($current as $r) {
            $mode = LegacyPaymentImporter::mapMode($r->payment_mode);
            if ($mode === null && (float) $r->paid_amount > 0) {
                $notes[] = "receipt {$r->receipt_no}: payment mode '" . ($r->payment_mode ?: 'blank') . "' not recognised";
            } elseif ($mode !== null && $mode !== 'cash' && (float) $r->paid_amount > 0 && !LegacyPaymentImporter::extractRef($r->description)) {
                $notes[] = "receipt {$r->receipt_no}: no UTR/reference found in description";
            }
        }
        if ($fine > 0) $notes[] = "fine ₹{$fine} in old receipts is not adjusted against fee heads";

        $pendingRows = WalletService::buildPendingRows($student, $sid);
        $charged = round((float) $pendingRows->sum('charged'), 2);
        $pending = round((float) $pendingRows->sum('pending'), 2);
        $wallet  = (float) (StudentWallet::where('student_id', $student->id)->where('academic_session_id', $sid)->value('main_b') ?? 0);

        $settle = round($paid + $disc, 2);
        $extra = [
            'receipts' => $current->count(), 'charged' => $charged, 'pending' => $pending,
            'paid' => $paid, 'discount' => $disc, 'fine' => $fine, 'wallet' => $wallet, 'skipped' => $skipped,
            'after' => round(max(0, $pending - $settle), 2), 'excess' => round(max(0, $settle - $pending), 2),
        ];

        if ($charged <= 0) {
            return $this->row($student, 'no_charge', 'No fee is charged for this student in the current session — nothing to adjust against. ' . implode('; ', $notes), $extra);
        }
        if ($settle > $pending + self::EPS) {
            return $this->row($student, 'excess', 'Old receipts are MORE than the pending fee. ' . implode('; ', $notes), $extra);
        }
        return $this->row($student, $notes ? 'warning' : 'ok', implode('; ', $notes), $extra);
    }
}
