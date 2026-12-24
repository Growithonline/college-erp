<?php

namespace App\Services;

use App\Models\ChequePayment;
use App\Models\FeeInvoice;
use App\Models\Student;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Brings receipts of the institute's PREVIOUS system in as real ERP payments, against the fee the ERP
// has already charged the student in the current session. Each old receipt becomes one FeeInvoice
// (original date, same wallet / institute-wallet / journal effect as a normal collection, by reusing
// WalletService::settleApprovedInvoice) so reports and the wallet include it.
//
// A receipt is imported only if it fits entirely inside the student's pending fee (paid first, then
// discount, spread over the fee heads in the ERP's own order). Anything else is skipped with a reason
// and left for manual handling — nothing is ever partly imported or forced.
class LegacyPaymentImporter
{
    private const EPS = 0.01;

    public static function norm(?string $v): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower((string) $v));
    }

    // Old-system payment mode text -> the ERP's own mode (cash, online, cheque, dd, upi, neft, rtgs).
    public static function mapMode(?string $raw): ?string
    {
        $m = strtolower(trim((string) $raw));
        if ($m === '') return null;
        return match (true) {
            str_contains($m, 'cash')                                  => 'cash',
            str_contains($m, 'upi') || str_contains($m, 'phonepe')
                || str_contains($m, 'gpay') || str_contains($m, 'paytm') => 'upi',
            str_contains($m, 'neft')                                  => 'neft',
            str_contains($m, 'rtgs')                                  => 'rtgs',
            str_contains($m, 'cheque') || str_contains($m, 'check')  => 'cheque',
            $m === 'dd' || str_contains($m, 'demand')                 => 'dd',
            str_contains($m, 'online') || str_contains($m, 'card')
                || str_contains($m, 'net bank') || str_contains($m, 'bank') => 'online',
            default                                                   => null,
        };
    }

    // "UTR NO 658103375719 ON ..." -> 658103375719 (null when the description has none).
    public static function extractRef(?string $desc): ?string
    {
        if ($desc && preg_match('/\b(?:UTR|REF|TXN|TRANSACTION|CHEQUE|CHQ)\s*(?:NO|NUMBER|ID)?\.?\s*[:\-#]?\s*([A-Z0-9]{6,30})\b/i', $desc, $m)) {
            return strtoupper($m[1]);
        }
        return null;
    }

    /**
     * @param  Collection  $receipts  parsed receipt rows (objects) of ONE student
     * @param  callable    $bankFor   fn(?string $feeCenter): ?int — bank account for a non-cash receipt
     * @return array<int, array>      one outcome row per receipt
     */
    public function importStudent(Student $student, Collection $receipts, string $batch, callable $bankFor, string $actor): array
    {
        $student->loadMissing('session');
        $sid     = (int) $student->academic_session_id;
        $sessKey = self::norm($student->session?->name);
        $out     = [];

        $outcome = fn($r, string $status, string $reason = '', ?string $invoiceNo = null) => [
            'receipt_no' => $r->receipt_no, 'student_id' => $student->id, 'uid' => $student->student_uid, 'name' => $student->name,
            'paid' => (float) $r->paid_amount, 'discount' => (float) $r->discount,
            'status' => $status, 'reason' => $reason, 'invoice_no' => $invoiceNo,
        ];

        $receipts = $receipts->sortBy(fn($r) => ($r->receipt_date ?: '9999-12-31') . '|' . $r->receipt_no)->values();

        foreach ($receipts as $r) {
            if ($student->status !== 'active') { $out[] = $outcome($r, 'skipped', "Student status is '{$student->status}'"); continue; }

            $isCurrent = ($r->academic_session_id && (int) $r->academic_session_id === $sid)
                || ($r->session_name && self::norm($r->session_name) === $sessKey);
            if (!$isCurrent)            { $out[] = $outcome($r, 'skipped', 'Not the current session — left as record only'); continue; }
            if (!$r->receipt_date)      { $out[] = $outcome($r, 'skipped', 'Receipt date is missing'); continue; }

            $paid = round((float) $r->paid_amount, 2);
            $disc = round((float) $r->discount, 2);
            if ($paid <= 0 && $disc <= 0) { $out[] = $outcome($r, 'skipped', 'No amount'); continue; }

            $mode = $paid > 0 ? self::mapMode($r->payment_mode) : 'cash';
            if ($mode === null) { $out[] = $outcome($r, 'skipped', "Payment mode '" . ($r->payment_mode ?: 'blank') . "' not recognised"); continue; }

            $bankId = null;
            if ($mode !== 'cash') {
                $bankId = $bankFor($r->fee_center ?: null);
                if (!$bankId) { $out[] = $outcome($r, 'skipped', 'No bank account chosen for fee center ' . ($r->fee_center ?: '(blank)')); continue; }
            }

            $exists = FeeInvoice::where('institute_id', $student->institute_id)->where('student_id', $student->id)
                ->where('import_receipt_no', $r->receipt_no)->first(['invoice_no']);
            if ($exists) { $out[] = $outcome($r, 'existing', 'Already brought in earlier', $exists->invoice_no); continue; }

            try {
                $res = $this->importOne($student, $r, $paid, $disc, $mode, $bankId, $batch, $actor, $sid);
                $out[] = is_string($res) ? $outcome($r, 'skipped', $res) : $outcome($r, 'imported', '', $res->invoice_no);
            } catch (UniqueConstraintViolationException) {
                $out[] = $outcome($r, 'existing', 'Already brought in earlier');
            } catch (\Throwable $e) {
                report($e);
                $out[] = $outcome($r, 'error', mb_substr($e->getMessage(), 0, 150));
            }
        }

        return $out;
    }

    // Returns the created FeeInvoice, or a string = reason the receipt does not fit.
    private function importOne(Student $student, object $r, float $paid, float $disc, string $mode, ?int $bankId, string $batch, string $actor, int $sid): FeeInvoice|string
    {
        $state   = WalletService::buildPromotionAwareFeeState($student, $sid);
        $byLabel = collect($state['grouped_items'] ?? $state['items'] ?? [])->keyBy(fn($i) => trim((string) ($i['label'] ?? '')));
        $pending = WalletService::buildPendingRows($student, $sid, $state)->filter(fn($p) => $p['pending'] > self::EPS)->values();

        // Spread cash first, then discount, over the pending heads in the ERP's own order.
        $left = $pending->mapWithKeys(fn($p) => [$p['name'] => (float) $p['pending']])->all();
        $take = function (float $amt) use (&$left): array {
            $alloc = [];
            foreach ($left as $name => $avail) {
                if ($amt <= self::EPS) break;
                $t = round(min($amt, $avail), 2);
                if ($t > 0) { $alloc[$name] = $t; $left[$name] = round($avail - $t, 2); $amt = round($amt - $t, 2); }
            }
            return [$alloc, $amt];
        };
        [$paidAlloc, $paidLeft] = $take($paid);
        [$discAlloc, $discLeft] = $take($disc);
        if ($paidLeft > self::EPS || $discLeft > self::EPS) {
            $over = number_format($paidLeft + $discLeft, 2);
            return $pending->isEmpty()
                ? 'ERP has no pending fee for this student (nothing charged, or already fully paid)'
                : "More than the pending fee in the ERP (₹{$over} over)";
        }

        $items = [];
        foreach (array_unique(array_merge(array_keys($paidAlloc), array_keys($discAlloc))) as $name) {
            $it = $byLabel->get($name, []);
            $items[] = [
                'fee_name'    => $name,
                'fee_type_id' => !empty($it['fee_type_id']) ? (int) $it['fee_type_id'] : null,
                'subject_id'  => !empty($it['subject_id']) ? (int) $it['subject_id'] : null,
                'item_type'   => (string) ($it['type'] ?? ''),
                'total_fee'   => (float) ($it['amount'] ?? 0),
                'amount'      => (float) ($paidAlloc[$name] ?? 0),
                'discount'    => (float) ($discAlloc[$name] ?? 0),
                'fine'        => 0.0,
                'transport_allocation_id' => !empty($it['transport_allocation_id']) ? (int) $it['transport_allocation_id'] : null,
            ];
        }

        $date = \Carbon\Carbon::parse($r->receipt_date)->startOfDay();
        $year = StudentIdService::getYearFromSession((string) ($student->session?->name ?? ''));
        $ref  = $mode === 'cash' ? null : mb_substr(self::extractRef($r->description) ?: 'OLD-' . $r->receipt_no, 0, 100);
        $remarks = mb_substr(trim('Imported from previous system · Receipt ' . $r->receipt_no
            . ($r->fee_center ? ' · ' . $r->fee_center : '') . ($r->submitted_by ? ' · by ' . $r->submitted_by : '')
            . ($r->description ? ' · ' . $r->description : '')), 0, 255);

        $invoice = DB::transaction(function () use ($student, $r, $paid, $disc, $mode, $bankId, $batch, $actor, $sid, $items, $date, $year, $ref, $remarks) {
            $invoice = FeeInvoice::create([
                'institute_id'        => $student->institute_id,
                'student_id'          => $student->id,
                'academic_session_id' => $sid,
                'semester'            => $student->current_semester ?: 1,
                'invoice_no'          => StudentIdService::generateInvoiceId((int) $student->institute_id, $year),
                'total_amount'        => round($paid + $disc, 2),
                'discount'            => $disc,
                'paid_amount'         => $paid,
                'payment_mode'        => $mode,
                'bank_account_id'     => $bankId,
                'transaction_ref'     => $ref,
                'payment_date'        => $date->toDateString(),
                'payment_datetime'    => $date,
                'remarks'             => $remarks,
                'collected_by'        => mb_substr($actor, 0, 190),
                'approval_status'     => FeeInvoice::STATUS_APPROVED,
                'import_batch'        => $batch,
                'import_receipt_no'   => mb_substr((string) $r->receipt_no, 0, 100),
            ]);
            $invoice->load('student');

            WalletService::settleApprovedInvoice($invoice, $items, true, true);

            // These cheques/drafts were cleared long ago in the old system.
            if (in_array($mode, ['cheque', 'dd'], true)) {
                ChequePayment::withoutGlobalScopes()->where('fee_invoice_id', $invoice->id)
                    ->update(['status' => ChequePayment::STATUS_CLEARED, 'clearance_date' => $date->toDateString()]);
            }
            return $invoice;
        });

        WalletService::saveRemainingDueSnapshot($invoice->id);
        return $invoice;
    }
}
