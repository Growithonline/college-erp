<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\CenterWallet;
use App\Models\ChannelWallet;
use App\Models\ChequePayment;
use App\Models\CoursePart;
use App\Models\FeeExcessTransfer;
use App\Models\FeeInvoice;
use App\Models\FeeInvoiceItem;
use App\Models\FeeType;
use App\Models\InstituteTransaction;
use App\Models\InstituteWallet;
use App\Models\PartnerCommissionEntry;
use App\Models\PromotionLog;
use App\Models\Student;
use App\Models\StudentAcademicIdentity;
use App\Models\StudentSubject;
use App\Models\StudentTransaction;
use App\Models\StudentWallet;
use App\Models\InstituteTransportSetting;
use App\Models\TransportAllocation;
use App\Models\TransportPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WalletService
{
    private static function resolveCoursePartForSemester(Student $student, int $sessionId, ?int $semester, ?StudentAcademicIdentity $identity = null): ?CoursePart
    {
        $student->loadMissing(['stream.course', 'coursePart']);

        $courseId = (int) ($student->stream?->course_id ?? 0);
        if ($courseId <= 0 || !$semester) {
            return $identity?->coursePart ?? $student->coursePart;
        }

        $course        = $student->stream?->course;
        $structureType = strtolower((string) ($course?->structure_type ?? ''));
        $spy           = $course?->effectiveSemestersPerYear() ?? 2;

        if ($structureType === 'semester' || $structureType === 'trimester') {
            $semesterPart = CoursePart::where('course_id', $courseId)
                ->where('part_number', (int) $semester)
                ->first();

            if ($semesterPart) {
                return $semesterPart;
            }
        }

        $targetYear = (int) ceil(((int) $semester) / max(1, $spy));

        return CoursePart::where('course_id', $courseId)
            ->where('year_number', max(1, $targetYear))
            ->orderBy('part_number')
            ->first()
            ?: ($identity?->coursePart ?? $student->coursePart);
    }

    private static function createStudentTransaction(array $attributes): StudentTransaction
    {
        return StudentTransaction::create($attributes);
    }

    private static function createInstituteTransaction(array $attributes): InstituteTransaction
    {
        return InstituteTransaction::create($attributes);
    }

    private static function updateTransportAllocationBalance(TransportAllocation $allocation, float $paidAmount): void
    {
        $allocation->paid_amount = round((float) $allocation->paid_amount + $paidAmount, 2);

        // Compare against effective_charged, not the nominal fee_amount — once
        // charged_amount has been reduced by a discount (or a credit note), a student who
        // has paid in full relative to what is actually owed must show as 'paid', not
        // stay stuck on 'partial' forever because they never paid the original fee_amount.
        if ((float) $allocation->paid_amount <= 0) {
            $allocation->status = 'active';
        } elseif ((float) $allocation->paid_amount + 0.01 < $allocation->effective_charged) {
            $allocation->status = 'partial';
        } else {
            $allocation->status = 'paid';
        }

        $allocation->save();
    }

    /**
     * Resolve the currently authenticated user's ID across all guards.
     * Returns null when no guard has an authenticated user (e.g. CLI / queue).
     */
    private static function resolveActorId(): ?int
    {
        foreach (['staff', 'center', 'partner', 'web'] as $guard) {
            $id = auth()->guard($guard)->id();
            if ($id !== null) {
                return (int) $id;
            }
        }
        return null;
    }

    public static function chargeCustomFeeItems(FeeInvoice $invoice, iterable $items): void
    {
        $student = $invoice->student ?? $invoice->student()->first();
        if (!$student) {
            return;
        }

        $sessionId = (int) $invoice->academic_session_id;
        $wallet = StudentWallet::firstOrCreate(
            ['student_id' => $student->id, 'academic_session_id' => $sessionId],
            ['institute_id' => $invoice->institute_id, 'main_b' => 0.00]
        );
        // Lock the row for the rest of this transaction — guards against a concurrent
        // double-submit interleaving its own read-modify-write of the same wallet balance.
        $wallet = StudentWallet::where('id', $wallet->id)->lockForUpdate()->first();

        foreach ($items as $item) {
            if (empty($item['is_custom'])) {
                continue;
            }

            $assignedFee = (float) ($item['total_fee'] ?? 0);
            $chargeAmount = $assignedFee > 0
                ? $assignedFee
                : (float) ($item['amount'] ?? 0) + (float) ($item['discount'] ?? 0);
            if ($chargeAmount <= 0) {
                continue;
            }

            $feeName = trim((string) ($item['fee_name'] ?? 'Custom Fee'));
            $opBal = (float) $wallet->main_b;
            $clBal = $opBal - $chargeAmount;

            self::createStudentTransaction([
                'student_id'          => $student->id,
                'institute_id'        => $invoice->institute_id,
                'academic_session_id' => $sessionId,
                'des'                 => 'Custom fee charged: ' . $feeName . ' - Invoice: ' . $invoice->invoice_no,
                'credit'              => 0.00,
                'debit'               => $chargeAmount,
                'type'                => StudentTransaction::DEBIT,
                'date'                => $invoice->payment_date,
                'op_bal'              => $opBal,
                'cl_bal'              => $clBal,
                'fee_invoice_id'      => $invoice->id,
                'by_user_id'          => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();
        }

        JournalService::safePostCustomFeeAssigned($invoice, $items);
    }

    public static function chargeFineItems(FeeInvoice $invoice, iterable $items): void
    {
        $student = $invoice->student ?? $invoice->student()->first();
        if (!$student) {
            return;
        }

        $sessionId = (int) $invoice->academic_session_id;
        $wallet = StudentWallet::firstOrCreate(
            ['student_id' => $student->id, 'academic_session_id' => $sessionId],
            ['institute_id' => $invoice->institute_id, 'main_b' => 0.00]
        );
        // Lock the row for the rest of this transaction — guards against a concurrent
        // double-submit interleaving its own read-modify-write of the same wallet balance.
        $wallet = StudentWallet::where('id', $wallet->id)->lockForUpdate()->first();

        foreach ($items as $item) {
            $fineAmount = (float) ($item['fine'] ?? 0);
            if ($fineAmount <= 0) {
                continue;
            }

            $feeName = trim((string) ($item['fee_name'] ?? 'Fee'));
            $opBal = (float) $wallet->main_b;
            $clBal = $opBal - $fineAmount;

            self::createStudentTransaction([
                'student_id'          => $student->id,
                'institute_id'        => $invoice->institute_id,
                'academic_session_id' => $sessionId,
                'des'                 => 'Fine charged: ' . $feeName . ' - Invoice: ' . $invoice->invoice_no,
                'credit'              => 0.00,
                'debit'               => $fineAmount,
                'type'                => StudentTransaction::DEBIT,
                'date'                => $invoice->payment_date,
                'op_bal'              => $opBal,
                'cl_bal'              => $clBal,
                'fee_invoice_id'      => $invoice->id,
                'by_user_id'          => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();
        }

        JournalService::safePostFineAssigned($invoice, $items);
    }

    /**
     * Writes the actual financial effect of a fee collection: FeeInvoiceItem rows,
     * custom/fine charges, the wallet+income credit, transport settlement, and partner
     * commission. Shared by the immediate-collection path in FeeCollectionController::store()
     * and FeeApprovalController::approve() (for invoices that were held for admin approval) —
     * both must produce an identical result, so this is the single place that does it.
     *
     * Expects $invoice->total_amount/discount/paid_amount/invoice_no to already be set to
     * their final values by the caller.
     *
     * @param  bool  $postJournal  Forwarded to onFeeCollection() — see its own doc comment.
     * @param  bool  $creditInstituteWallet  Forwarded to onFeeCollection() — see its own doc comment.
     */
    public static function settleApprovedInvoice(FeeInvoice $invoice, iterable $validItems, bool $postJournal = true, bool $creditInstituteWallet = true): void
    {
        foreach ($validItems as $item) {
            $feeType = !empty($item['fee_type_id'])
                ? FeeType::find($item['fee_type_id'])
                : null;

            $fine = (float) ($item['fine'] ?? 0);

            $assignedFee = (float) ($item['total_fee'] ?? 0);
            if ($assignedFee <= 0) {
                // fallback for custom fees where no assigned fee exists
                $assignedFee = (float) ($item['amount'] ?? 0) + (float) ($item['discount'] ?? 0);
            }

            FeeInvoiceItem::create([
                'fee_invoice_id' => $invoice->id,
                'fee_type_id'    => $feeType?->id,
                'subject_id'     => !empty($item['subject_id']) ? (int) $item['subject_id'] : null,
                'item_type'      => $item['item_type'] ?: null,
                'fee_name'       => $item['fee_name'] ?? ($feeType?->name ?? 'Fee'),
                'amount'         => (float) ($item['amount'] ?? 0),
                'discount'       => (float) ($item['discount'] ?? 0),
                'fine'           => $fine,
                'total_fee'      => $assignedFee,
            ]);
        }

        self::chargeCustomFeeItems($invoice, $validItems);
        self::chargeFineItems($invoice, $validItems);
        self::onFeeCollection($invoice, $postJournal, $creditInstituteWallet);

        // Settle transport allocations collected via this invoice
        foreach ($validItems as $tItem) {
            if (($tItem['item_type'] ?? '') === 'transport' && !empty($tItem['transport_allocation_id'])) {
                self::settleTransportFromInvoice(
                    (int) $tItem['transport_allocation_id'],
                    (float) ($tItem['amount'] ?? 0),
                    $invoice->id,
                    self::resolveActorId(),
                    (float) ($tItem['fine'] ?? 0),
                    (float) ($tItem['discount'] ?? 0)
                );
            }
        }

        if ($partner = auth()->guard('partner')->user()) {
            $pct = (float) $partner->commission_percent;
            if ($pct > 0) {
                PartnerCommissionEntry::create([
                    'partner_id'         => $partner->id,
                    'fee_invoice_id'     => $invoice->id,
                    'paid_amount'        => (float) $invoice->paid_amount,
                    'commission_percent' => $pct,
                    'commission_amount'  => round((float) $invoice->paid_amount * $pct / 100, 2),
                ]);
            }
        }
    }

    public static function onAdmission(Student $student): void
    {
        $sessionId = $student->academic_session_id;
        if (!$sessionId) {
            return;
        }

        $subjectIds = $student->studentSubjects()
            ->where('academic_session_id', $sessionId)
            ->pluck('subject_id')
            ->toArray();

        $coursePart = $student->coursePart?->year_number ?? 1;
        // Use the student's own current_semester (set correctly at creation — always 1 for a
        // regular admission, whatever the staff chose for a Lateral Entry admission) rather than
        // AcademicSession.current_semester, which has no write-path anywhere in the app and stays
        // stuck at its default of 1 forever. This was always latent (harmless for course_part=1
        // admissions where relative-semester math coincidentally matched), but directly breaks
        // fee resolution for a Lateral Entry student admitted at an even semester (e.g. Sem 4).
        $semester = $student->current_semester ?: 1;

        $feeData = FeeCalculatorService::calculate(
            instituteId:     $student->institute_id,
            sessionId:       $sessionId,
            courseId:        $student->stream?->course_id ?? 0,
            coursePart:      $coursePart,
            semester:        $semester,
            studentType:     $student->student_type ?? 'regular',
            admissionSource: $student->admission_source ?? 'direct',
            category:        $student->category ?? 'general',
            gender:          $student->gender ?? 'other',
            subjectIds:      $subjectIds,
            courseStreamId:  $student->course_stream_id,
            coursePartId:    $student->course_part_id
        );

        if (empty($feeData['items']) || ($feeData['total'] ?? 0) <= 0) {
            return;
        }

        DB::transaction(function () use ($student, $sessionId, $feeData) {
            $wallet = StudentWallet::firstOrCreate(
                [
                    'student_id'          => $student->id,
                    'academic_session_id' => $sessionId,
                ],
                ['institute_id' => $student->institute_id, 'main_b' => 0.00]
            );

            foreach ($feeData['items'] as $item) {
                $amount = (float) ($item['amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }

                $opBal = (float) $wallet->main_b;
                $clBal = $opBal - $amount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $student->institute_id,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Fee charged: ' . $item['label'],
                    'credit'              => 0.00,
                    'debit'               => $amount,
                    'type'                => StudentTransaction::DEBIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $wallet->main_b = $clBal;
                $wallet->save();
            }
        });

        JournalService::safePostAdmissionFeeAssigned($student, $feeData);
    }

    // Suffix appended to every bulk-import previous-due transaction's description, so
    // staff can tell at a glance (on the Wallet ledger, Fee Collection page, receipts —
    // anywhere StudentTransaction.des is rendered) that this line came from a bulk
    // Excel import, not a manual fee adjustment. Kept as a SUFFIX, never a prefix change:
    // buildPromotionAwareFeeState() and the Fee Collection page both find these rows via
    // `des LIKE 'Previous Due (%'`, so the "Previous Due (Semester N)" prefix must stay
    // byte-for-byte identical to what a semester/session promotion writes.
    private const BULK_IMPORT_DUE_REMARK = ' — Fee details updated via Excel Import';

    /**
     * Records a pre-existing due for ONE semester the student had already completed
     * before entering this system — called once per past semester from
     * BulkImportApprovalController::finalizeApproval() (e.g. a student reviewed with
     * Semesters 1-3 outstanding gets three separate calls). Debits the wallet directly
     * and labels the transaction "Previous Due (Semester N)" so it is picked up by the
     * same 'Previous Due (%' lookup buildPromotionAwareFeeState() already uses for
     * promotion-carried dues — no separate display logic needed on the Fee Collection
     * page, Wallet ledger, or any report that reads StudentTransaction.
     *
     * Only the still-OWED amount is recorded (not the full original fee for that
     * semester) — this is an opening-balance migration, not a reconstruction of that
     * semester's fee structure/payment history. Whatever the student already paid for a
     * past semester before joining this system was never collected through this ERP, so
     * it is intentionally never fabricated as an in-app receipt here; only the net
     * outstanding balance matters for future collection.
     *
     * Deliberately charged into the student's CURRENT session (the default when
     * $sessionId is omitted), not the semester's own historical one — this is what
     * makes it actually collectible today, since the Fee Collection page only ever
     * looks at the student's current academic_session_id. The semester's own
     * historical receipt (see BulkImportApprovalController::createHistoricalInvoice())
     * shows its own "Remaining Due" correctly from FeeInvoice.remaining_due directly
     * (see FeeCollectionController::receipt()) rather than by also duplicating this
     * debit into the old session, which would make the same due appear to exist twice
     * across two session tabs on the Wallet page.
     *
     * @param  ?int  $sessionId  Override target session — not used by the caller above,
     *   kept for flexibility; defaults to the student's own current session.
     * @param  ?string  $date  The due's own date (reviewer-entered on the review page) —
     *   defaults to today when not given.
     */
    public static function chargeBulkImportPreviousDue(Student $student, int $semesterNumber, float $amount, ?int $sessionId = null, ?string $date = null): void
    {
        if ($amount <= 0) {
            return;
        }

        $sessionId = $sessionId ?? (int) $student->academic_session_id;
        $date = $date ?: now()->toDateString();

        DB::transaction(function () use ($student, $sessionId, $semesterNumber, $amount, $date) {
            $wallet = StudentWallet::firstOrCreate(
                ['student_id' => $student->id, 'academic_session_id' => $sessionId],
                ['institute_id' => $student->institute_id, 'main_b' => 0.00]
            );
            $wallet = StudentWallet::where('id', $wallet->id)->lockForUpdate()->first();

            $opBal = (float) $wallet->main_b;
            $clBal = round($opBal - $amount, 2);

            self::createStudentTransaction([
                'student_id'          => $student->id,
                'institute_id'        => $student->institute_id,
                'academic_session_id' => $sessionId,
                'des'                 => 'Previous Due (Semester ' . $semesterNumber . ')' . self::BULK_IMPORT_DUE_REMARK,
                'credit'              => 0.00,
                'debit'               => $amount,
                'type'                => StudentTransaction::DEBIT,
                'date'                => $date,
                'op_bal'              => $opBal,
                'cl_bal'              => $clBal,
                'by_user_id'          => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();
        });
    }

    /**
     * @param  bool  $postJournal  Set to false only for a backdated invoice that records
     *   money already collected BEFORE it ever entered this system (e.g. a Bulk Import
     *   fee-history entry) — the journal entry this normally posts (Debit Cash/Bank,
     *   Credit Fees Receivable) assumes the Fees Receivable side was already debited by
     *   an earlier "fee assigned" posting, which never happened for that kind of invoice.
     *   Posting it anyway would credit Fees Receivable with no matching debit, silently
     *   understating what the institute is really owed. Every normal caller keeps the
     *   default (true) and is unaffected.
     * @param  bool  $creditInstituteWallet  Set to false only when the caller is going to
     *   credit the Institute Wallet itself under a MORE SPECIFIC label than the generic
     *   "Fee received: ..." this normally writes — e.g.
     *   PreviousDueCollectionController records a non-active student's cleared due as a
     *   categorized InstituteManualIncome entry instead (via
     *   InstituteWalletService::creditManualIncome()), so accounts can see "how much came
     *   from old dues" as its own line rather than lumped into ordinary fee income.
     *   Skipping it here avoids crediting the institute wallet twice for the same money.
     *   The STUDENT's own wallet is always credited regardless — only the institute side
     *   is affected. Every normal caller keeps the default (true) and is unaffected.
     */
    public static function onFeeCollection(FeeInvoice $invoice, bool $postJournal = true, bool $creditInstituteWallet = true): void
    {
        $sessionId = $invoice->academic_session_id;
        $instituteId = $invoice->institute_id;
        $cashAmount = (float) $invoice->paid_amount;
        $discAmount = (float) ($invoice->discount ?? 0);
        $student = $invoice->student;

        DB::transaction(function () use ($invoice, $sessionId, $instituteId, $cashAmount, $discAmount, $student, $creditInstituteWallet) {
            $studentWallet = StudentWallet::firstOrCreate(
                ['student_id' => $student->id, 'academic_session_id' => $sessionId],
                ['institute_id' => $instituteId, 'main_b' => 0.00]
            );
            // Lock the row for the rest of this transaction — guards against a concurrent
            // double-submit (e.g. double-click on Collect) interleaving its own
            // read-modify-write of the same wallet balance, which would silently drop
            // one of the two credits.
            $studentWallet = StudentWallet::where('id', $studentWallet->id)->lockForUpdate()->first();

            if ($cashAmount > 0) {
                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal + $cashAmount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Fee paid - Invoice: ' . $invoice->invoice_no,
                    'credit'              => $cashAmount,
                    'debit'               => 0.00,
                    'type'                => StudentTransaction::CREDIT,
                    'date'                => $invoice->payment_date,
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            if ($discAmount > 0) {
                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal + $discAmount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Discount granted - Invoice: ' . $invoice->invoice_no,
                    'credit'              => $discAmount,
                    'debit'               => 0.00,
                    'type'                => StudentTransaction::CREDIT,
                    'date'                => $invoice->payment_date,
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            if ($creditInstituteWallet) {
                $instWallet = InstituteWallet::firstOrCreate(
                    ['institute_id' => $instituteId, 'academic_session_id' => $sessionId],
                    ['main_b' => 0.00]
                );
                // This row is shared across every fee collection for the institute+session,
                // so it sees far more concurrent writers than a per-student wallet — lock it.
                $instWallet = InstituteWallet::where('id', $instWallet->id)->lockForUpdate()->first();

                if ($cashAmount > 0) {
                    $iOpBal = (float) $instWallet->main_b;
                    $iClBal = $iOpBal + $cashAmount;

                    self::createInstituteTransaction([
                        'institute_id'        => $instituteId,
                        'academic_session_id' => $sessionId,
                        'des'                 => 'Fee received: ' . $student->name . ' - ' . $invoice->invoice_no,
                        'credit'              => $cashAmount,
                        'debit'               => 0.00,
                        'type'                => InstituteTransaction::CREDIT,
                        'date'                => $invoice->payment_date,
                        'op_bal'              => $iOpBal,
                        'cl_bal'              => $iClBal,
                        'fee_invoice_id'      => $invoice->id,
                        'source_type'         => 'fee_invoice',
                        'source_id'           => $invoice->id,
                        'by_user_id'          => self::resolveActorId(),
                    ]);

                    $instWallet->main_b = $iClBal;
                    $instWallet->save();
                }
            }

            // Auto-create cheque tracking record inside transaction so it rolls back with wallet
            if (in_array(strtolower($invoice->payment_mode ?? ''), ['cheque', 'dd'])) {
                ChequePayment::firstOrCreate(
                    ['fee_invoice_id' => $invoice->id],
                    [
                        'institute_id'        => $invoice->institute_id,
                        'academic_session_id' => $invoice->academic_session_id,
                        'cheque_no'           => $invoice->transaction_ref ?? 'N/A',
                        'drawee_bank'         => $invoice->bank_name ?? null,
                        'cheque_date'         => $invoice->payment_date,
                        'amount'              => $invoice->paid_amount,
                        'status'              => ChequePayment::STATUS_PENDING,
                        'created_by'          => self::resolveActorId(),
                    ]
                );
            }
        });

        if ($postJournal) {
            JournalService::safePostFeeCollection($invoice);
        }
    }

    /**
     * @param  float|null  $overrideAmount  Pass a prorated/adjusted amount without mutating the model's fee_amount.
     */
    public static function chargeTransportAllocation(TransportAllocation $allocation, ?float $overrideAmount = null): void
    {
        DB::transaction(function () use ($allocation, $overrideAmount) {
            $allocation->loadMissing(['student', 'route', 'stop', 'vehicle', 'driver']);

            $amount = round((float) ($overrideAmount ?? $allocation->fee_amount), 2);
            if ($amount <= 0) {
                return;
            }

            // Yearly billing: skip charge if student already paid for this academic_year on this route
            if ($allocation->route?->billing_frequency === 'yearly') {
                $setting = InstituteTransportSetting::forInstitute((int) $allocation->institute_id);
                if ($setting->yearly_fee_cross_session) {
                    // CRIT-3 fix: verify session belongs to this institute
                    $session = AcademicSession::where('id', $allocation->academic_session_id)
                        ->where('institute_id', $allocation->institute_id)
                        ->first();
                    $academicYear = $session?->academic_year;

                    if ($academicYear) {
                        $yearSessionIds = AcademicSession::where('institute_id', $allocation->institute_id)
                            ->where('academic_year', $academicYear)
                            ->pluck('id');

                        // CRIT-2 fix: lock all related allocation rows before check to prevent race condition
                        TransportAllocation::where('student_id', $allocation->student_id)
                            ->where('transport_route_id', $allocation->transport_route_id)
                            ->whereIn('academic_session_id', $yearSessionIds)
                            ->lockForUpdate()
                            ->get();

                        $alreadyCharged = TransportAllocation::where('student_id', $allocation->student_id)
                            ->where('transport_route_id', $allocation->transport_route_id)
                            ->whereIn('academic_session_id', $yearSessionIds)
                            ->where('id', '!=', $allocation->id)
                            ->where('charged_amount', '>', 0)
                            ->exists();

                        if ($alreadyCharged) {
                            $allocation->charged_amount = 0;
                            $allocation->status = 'active';
                            $allocation->save();
                            return;
                        }
                    }
                }
            }

            $wallet = StudentWallet::firstOrCreate(
                [
                    'student_id' => $allocation->student_id,
                    'academic_session_id' => $allocation->academic_session_id,
                ],
                [
                    'institute_id' => $allocation->institute_id,
                    'main_b' => 0.00,
                ]
            );

            $wallet = StudentWallet::where('student_id', $allocation->student_id)
                ->where('academic_session_id', $allocation->academic_session_id)
                ->lockForUpdate()
                ->first() ?: $wallet;

            $opBal = (float) $wallet->main_b;
            $clBal = round($opBal - $amount, 2);

            self::createStudentTransaction([
                'student_id'          => $allocation->student_id,
                'institute_id'        => $allocation->institute_id,
                'academic_session_id' => $allocation->academic_session_id,
                'des'                 => sprintf(
                    'Transport fee charged - %s%s',
                    $allocation->route?->name ?? 'Route',
                    $allocation->stop ? ' / ' . $allocation->stop->stop_name : ''
                ),
                'credit'              => 0.00,
                'debit'               => $amount,
                'type'                => StudentTransaction::DEBIT,
                'date'                => $allocation->start_date?->toDateString() ?? now()->toDateString(),
                'op_bal'              => $opBal,
                'cl_bal'              => $clBal,
                'transport_allocation_id' => $allocation->id,
                'by_user_id'          => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();

            $allocation->charged_amount = $amount;
            $allocation->paid_amount = round((float) $allocation->paid_amount, 2);
            $allocation->status = $allocation->paid_amount <= 0 ? 'active' : ((float) $allocation->paid_amount + 0.01 < $amount ? 'partial' : 'paid');
            $allocation->save();
        });
    }

    /**
     * @param  float  $fine  Extra amount to add on top of the allocation's charged_amount
     *                       (e.g. usage beyond what was originally billed). Never capped.
     * @param  float  $discount  Amount to write off the allocation's charged_amount. Capped
     *                           so it can never pull charged_amount below what has already
     *                           been paid — a discount can waive what is still outstanding,
     *                           it cannot manufacture a refund of cash already collected.
     */
    public static function settleTransportFromInvoice(
        int $allocationId,
        float $amount,
        int $invoiceId,
        ?int $actorId = null,
        float $fine = 0.0,
        float $discount = 0.0
    ): void {
        DB::transaction(function () use ($allocationId, $amount, $invoiceId, $actorId, $fine, $discount) {
            $allocation = TransportAllocation::where('id', $allocationId)->lockForUpdate()->first();
            if (!$allocation) {
                return;
            }

            $fine = max(0.0, round($fine, 2));
            $discount = max(0.0, round($discount, 2));

            if ($fine > 0 || $discount > 0) {
                $allocation->charged_amount = round(
                    max((float) $allocation->paid_amount, $allocation->effective_charged - $discount) + $fine,
                    2
                );
            }

            $amount = min(round($amount, 2), max(0, round((float) $allocation->balance, 2)));

            if ($amount <= 0 && $fine <= 0 && $discount <= 0) {
                return;
            }

            // Use the invoice's actual payment mode/date so transport collection reports
            // (cash/upi/cheque/online breakdown) reflect what staff actually selected,
            // not a generic "invoice" bucket.
            $invoice = FeeInvoice::find($invoiceId);

            // A fine/discount-only adjustment (no cash collected alongside it) still gets
            // its own zero-amount row here — otherwise the allocation's payment history has
            // no trace of it at all, even though the wallet ledger and charged_amount above
            // already reflect it.
            TransportPayment::create([
                'transport_allocation_id' => $allocation->id,
                'student_id'              => $allocation->student_id,
                'institute_id'            => $allocation->institute_id,
                'academic_session_id'     => $allocation->academic_session_id,
                'amount'                  => $amount,
                'fine'                    => $fine,
                'discount'                => $discount,
                'payment_date'            => $invoice?->payment_date ?? now()->toDateString(),
                'payment_mode'            => $invoice?->payment_mode ?? 'invoice',
                'reference_no'            => $invoice?->transaction_ref,
                'note'                    => 'Collected via fee invoice #' . $invoiceId,
                'fee_invoice_id'          => $invoiceId,
                'by_user_id'              => $actorId ?? self::resolveActorId(),
            ]);

            if ($amount > 0) {
                self::updateTransportAllocationBalance($allocation, $amount);
            } else {
                // No cash moved, but charged_amount was adjusted above — persist it.
                $allocation->save();
            }
        });
    }

    /**
     * Reconciles charged_amount (and the wallet) after staff edits an already-billed
     * allocation's fee — e.g. correcting the stop, which changes the price. Adjusts by
     * exactly the difference between what was charged and what should now be owed,
     * rather than re-charging the full new amount (which would double-debit the
     * wallet) or leaving charged_amount stale (which is the bug this fixes). A no-op
     * if the allocation was never billed — charged_amount is still null, so there is
     * nothing to reconcile until it actually gets charged.
     */
    public static function adjustTransportAllocationCharge(TransportAllocation $allocation, float $newFeeAmount, string $reason): void
    {
        DB::transaction(function () use ($allocation, $newFeeAmount, $reason) {
            $locked = TransportAllocation::where('id', $allocation->id)->lockForUpdate()->first();
            if (!$locked || $locked->charged_amount === null) {
                return;
            }

            $newFeeAmount = round(max(0, $newFeeAmount), 2);
            $diff = round($newFeeAmount - $locked->effective_charged, 2);

            if (abs($diff) < 0.01) {
                return;
            }

            if ($diff < 0) {
                self::creditTransportAllocation($locked, abs($diff), $reason);
                return;
            }

            // Fee increased — debit the wallet for the difference only, not the full new amount.
            $wallet = StudentWallet::where('student_id', $locked->student_id)
                ->where('academic_session_id', $locked->academic_session_id)
                ->lockForUpdate()
                ->first();
            if (!$wallet) {
                return;
            }

            $opBal = (float) $wallet->main_b;
            $clBal = round($opBal - $diff, 2);

            self::createStudentTransaction([
                'student_id'              => $locked->student_id,
                'institute_id'            => $locked->institute_id,
                'academic_session_id'     => $locked->academic_session_id,
                'des'                     => $reason,
                'credit'                  => 0.00,
                'debit'                   => $diff,
                'type'                    => StudentTransaction::DEBIT,
                'date'                    => now()->toDateString(),
                'op_bal'                  => $opBal,
                'cl_bal'                  => $clBal,
                'transport_allocation_id' => $locked->id,
                'by_user_id'              => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();

            $locked->charged_amount = $newFeeAmount;
            $locked->save();
        });
    }

    /**
     * Apply a credit note to a transport allocation when a student transfers routes.
     * Reduces charged_amount on the old allocation and credits the student wallet ledger.
     */
    public static function creditTransportAllocation(TransportAllocation $allocation, float $creditAmount, string $reason): void
    {
        DB::transaction(function () use ($allocation, $creditAmount, $reason) {
            // Cap credit to the actual outstanding balance (can't credit more than owed)
            $outstanding = max(0, round($allocation->effective_charged - (float) $allocation->paid_amount, 2));
            $creditAmount = min(round($creditAmount, 2), $outstanding);

            if ($creditAmount <= 0) {
                return;
            }

            $wallet = StudentWallet::where('student_id', $allocation->student_id)
                ->where('academic_session_id', $allocation->academic_session_id)
                ->lockForUpdate()
                ->first();

            if (!$wallet) {
                return;
            }

            $opBal = (float) $wallet->main_b;
            $clBal = round($opBal + $creditAmount, 2);

            self::createStudentTransaction([
                'student_id'              => $allocation->student_id,
                'institute_id'            => $allocation->institute_id,
                'academic_session_id'     => $allocation->academic_session_id,
                'des'                     => $reason,
                'credit'                  => $creditAmount,
                'debit'                   => 0.00,
                'type'                    => StudentTransaction::CREDIT,
                'date'                    => now()->toDateString(),
                'op_bal'                  => $opBal,
                'cl_bal'                  => $clBal,
                'transport_allocation_id' => $allocation->id,
                'by_user_id'              => self::resolveActorId(),
            ]);

            $wallet->main_b = $clBal;
            $wallet->save();

            // Reduce charged_amount — the billed amount shrinks by the credited portion.
            // This also resolves charged_amount to a definitive value for the first time
            // if it was still null (never billed) — a credit note settles the question of
            // what is owed either way.
            $allocation->charged_amount = round(
                max((float) $allocation->paid_amount, $allocation->effective_charged - $creditAmount),
                2
            );
            $allocation->save();
        });
    }

    /**
     * Called when a student is promoted to the next semester within the same academic
     * session (PromotionController::semesterPromote() — the session itself does not
     * change, only current_semester does). If the student currently has an active
     * semester-frequency transport allocation, it is closed — crediting back any unused
     * portion of the previous semester's charge — and a fresh allocation opens on the
     * same route/stop/vehicle/driver for the new semester, charged in full.
     *
     * Yearly and one-time routes are deliberately left untouched: a semester promotion
     * never crosses the academic-year boundary those billing frequencies are scoped to,
     * and re-running this against a yearly allocation would fight the cross-session
     * skip check in chargeTransportAllocation() and risk a double charge. A student who
     * is not continuing transport into the new semester is expected to already have had
     * their allocation closed via the Transport module before promotion runs — this
     * method only ever acts on an allocation that is still active at promotion time.
     */
    public static function carryForwardSemesterTransport(Student $student, int $sessionId): void
    {
        $old = TransportAllocation::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('is_active', true)
            ->whereHas('route', fn ($q) => $q->where('billing_frequency', 'semester'))
            ->lockForUpdate()
            ->first();

        if (!$old) {
            return;
        }

        $old->loadMissing(['route', 'stop']);
        $today = now()->startOfDay();
        $setting = InstituteTransportSetting::forInstitute((int) $old->institute_id);

        $creditAmount = $setting->proratedUnusedAmount($old, $today);
        if ($creditAmount > 0) {
            self::creditTransportAllocation(
                $old,
                $creditAmount,
                'Semester promotion — unused portion of previous semester'
            );
        }

        $old->update([
            'is_active' => false,
            'status'    => 'closed',
            'end_date'  => $today->toDateString(),
        ]);

        // Re-resolve the fee from the route/stop's current pricing rather than reusing
        // the old allocation's frozen fee_amount — if the institute has since changed
        // the route's price, the new semester should bill at the current rate.
        $feeAmount = (float) (
            ($old->stop && (float) $old->stop->fee_amount > 0 ? $old->stop->fee_amount : $old->route?->fee_amount)
            ?? $old->fee_amount
        );

        $new = TransportAllocation::create([
            'student_id'              => $old->student_id,
            'institute_id'            => $old->institute_id,
            'academic_session_id'     => $old->academic_session_id,
            'transport_route_id'      => $old->transport_route_id,
            'transport_route_stop_id' => $old->transport_route_stop_id,
            'transport_vehicle_id'    => $old->transport_vehicle_id,
            'transport_driver_id'     => $old->transport_driver_id,
            'fee_amount'              => $feeAmount,
            'paid_amount'             => 0,
            'start_date'              => $today->toDateString(),
            'status'                  => 'active',
            'is_active'               => true,
            'remarks'                 => 'Auto-continued from semester promotion',
        ]);

        self::chargeTransportAllocation($new);
    }

    /**
     * Session-promotion counterpart to carryForwardSemesterTransport(). A session
     * promotion crosses an academic_session_id boundary (unlike semester promotion,
     * which stays in the same session), so without this, an outstanding transport
     * balance would simply vanish from view — buildPromotionAwareFeeState()'s
     * transport query is strictly scoped to whatever session is being viewed, and
     * nothing else ever moves, closes, or credits an old-session TransportAllocation
     * on its own. Its dollar value would still get folded into the generic
     * "Previous Due" lump the caller computes separately, but anonymously (not
     * labeled as transport) and without ever clearing the source allocation's own
     * balance — the same amount would then exist in two disconnected places at once.
     *
     * Unlike carryForwardSemesterTransport(), this never touches an active
     * allocation — PromotionController::sessionPromote() refuses to run at all while
     * one exists (staff must close/transfer it via the Transport module first).
     * There is no safe automatic amount to credit here the way semester promotion
     * does: that path closes-and-reopens within the same session, so crediting the
     * unused portion is offset by a fresh charge, whereas session promotion
     * deliberately does not auto-create a new allocation (a new academic session can
     * mean different routes/fees), so crediting without a replacement charge would
     * just erase real revenue.
     *
     * Every allocation this finds is therefore already closed, with whatever
     * balance staff settled on when they closed/transferred it. Any of those still
     * carrying a balance is relocated to the new session by reassigning
     * academic_session_id alone — nothing else on the row changes. It resurfaces
     * under its own route/stop label in the new session's Fee Collection page
     * instead of disappearing into the anonymous "Previous Due" figure.
     *
     * Must run BEFORE the caller computes the old session's pending-due total for
     * that "Previous Due" lump sum (PromotionController::getWalletDue()), or this
     * amount would be double-counted — once here under its own label, once inside
     * "Previous Due".
     */
    public static function carryForwardTransportDuesOnSessionPromotion(Student $student, int $oldSessionId, int $newSessionId): void
    {
        TransportAllocation::where('student_id', $student->id)
            ->where('academic_session_id', $oldSessionId)
            ->where('is_active', false)
            ->lockForUpdate()
            ->get()
            ->each(function (TransportAllocation $alloc) use ($newSessionId) {
                if (round((float) $alloc->balance, 2) > 0) {
                    $alloc->update(['academic_session_id' => $newSessionId]);
                }
            });
    }

    public static function resolveAcademicContext(Student $student, int $sessionId): array
    {
        $student->loadMissing(['stream.course', 'coursePart']);

        $identity = StudentAcademicIdentity::with('coursePart')
            ->where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->realOnly()
            ->orderByDesc('semester_at_time')
            ->orderByDesc('id')
            ->first();

        $semester = $identity?->semester_at_time;
        if (!$semester && (int) $student->academic_session_id === $sessionId) {
            $semester = (int) ($student->current_semester ?? 1);
        }

        $coursePart = self::resolveCoursePartForSemester($student, $sessionId, $semester, $identity);

        $coursePartYear = (int) ($coursePart?->year_number ?? 1);
        $subjectQuery = StudentSubject::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId);

        if ($coursePartYear > 0) {
            $subjectQuery->where('year_number', $coursePartYear);
        }

        $subjectIds = $subjectQuery->pluck('subject_id')->unique()->values()->all();

        return [
            'identity'         => $identity,
            'semester'         => (int) ($semester ?: 1),
            'course_id'        => (int) ($identity?->course_id ?: ($student->stream?->course_id ?? 0)),
            'course_part'      => $coursePart,
            'course_part_year' => $coursePartYear,
            'subject_ids'      => $subjectIds,
        ];
    }

    public static function currentStatePromotionLog(Student $student, int $sessionId, ?int $semester = null): ?PromotionLog
    {
        $semester = $semester ?: self::resolveAcademicContext($student, $sessionId)['semester'];

        return PromotionLog::with('fromSession')
            ->where('student_id', $student->id)
            ->where('is_reversed', false)
            ->where('status', 'promoted')
            ->where('to_session_id', $sessionId)
            ->where('to_semester', $semester)
            ->latest('id')
            ->first();
    }

    public static function getAlreadyPaidByFeeName(
        Student $student,
        int $sessionId,
        ?PromotionLog $promotionLog = null
    ): Collection {
        $rawPaid = FeeInvoiceItem::whereHas('invoice', function ($query) use ($student, $sessionId, $promotionLog) {
                $query->where('student_id', $student->id)
                    ->where('academic_session_id', $sessionId)
                    ->where('is_cancelled', false);

                if ($promotionLog) {
                    $query->where('created_at', '>=', $promotionLog->created_at);
                }
            })
            ->selectRaw('fee_name, subject_id, item_type, SUM(amount) as paid_total, SUM(COALESCE(discount,0)) as discount_total, SUM(COALESCE(fine,0)) as fine_total')
            ->groupBy('fee_name', 'subject_id', 'item_type')
            ->get();

        $subjectPaidTotal = 0.0;
        $subjectDiscTotal = 0.0;
        $subjectFineTotal = 0.0;
        $practicalPaidTotal = 0.0;
        $practicalDiscTotal = 0.0;
        $practicalFineTotal = 0.0;
        $otherPaid = collect();

        foreach ($rawPaid as $row) {
            $name = strtolower((string) $row->fee_name);
            $itemType = strtolower(trim((string) ($row->item_type ?? '')));
            $hasSubject = !empty($row->subject_id);

            if (
                $itemType === 'subject' ||
                (
                    str_contains($name, 'subject fee') &&
                    !str_contains($name, 'all subjects') &&
                    !str_contains($name, 'practical')
                )
            ) {
                $subjectPaidTotal += (float) $row->paid_total;
                $subjectDiscTotal += (float) $row->discount_total;
                $subjectFineTotal += (float) $row->fine_total;
                continue;
            }

            if (
                ($itemType === 'practical' && $hasSubject) ||
                (
                    str_contains($name, 'practical fee') &&
                    !str_contains($name, 'all subjects') &&
                    !str_contains($name, 'subject fee')
                )
            ) {
                $otherPaid->put((string) $row->fee_name, (object) [
                    'fee_name'       => (string) $row->fee_name,
                    'paid_total'     => (float) $row->paid_total,
                    'discount_total' => (float) $row->discount_total,
                    'fine_total'     => (float) $row->fine_total,
                ]);
                continue;
            }

            if (str_contains($name, 'subject fee (all subjects)')) {
                $subjectPaidTotal += (float) $row->paid_total;
                $subjectDiscTotal += (float) $row->discount_total;
                $subjectFineTotal += (float) $row->fine_total;
                continue;
            }

            if (str_contains($name, 'practical fee (all subjects)')) {
                $practicalPaidTotal += (float) $row->paid_total;
                $practicalDiscTotal += (float) $row->discount_total;
                $practicalFineTotal += (float) $row->fine_total;
                continue;
            }

            $otherPaid->push($row);
        }

        $alreadyPaid = $otherPaid->keyBy('fee_name');

        if ($subjectPaidTotal > 0 || $subjectDiscTotal > 0 || $subjectFineTotal > 0) {
            $alreadyPaid->put('Subject Fee (All Subjects)', (object) [
                'fee_name'       => 'Subject Fee (All Subjects)',
                'paid_total'     => $subjectPaidTotal,
                'discount_total' => $subjectDiscTotal,
                'fine_total'     => $subjectFineTotal,
            ]);
        }

        if ($practicalPaidTotal > 0 || $practicalDiscTotal > 0 || $practicalFineTotal > 0) {
            $alreadyPaid->put('Practical Fee (All Subjects)', (object) [
                'fee_name'       => 'Practical Fee (All Subjects)',
                'paid_total'     => $practicalPaidTotal,
                'discount_total' => $practicalDiscTotal,
                'fine_total'     => $practicalFineTotal,
            ]);
        }

        return $alreadyPaid;
    }

    /**
     * After a semester promotion the yearly fees (semester = 0) are hidden from the current
     * semester's items — their unpaid part lives inside the carried-forward "Previous Due".
     * A payment made against one of those yearly items AFTER the promotion (before they were
     * hidden, the fee page still listed them) therefore matches no visible line and would
     * leave the carried due overstated. Returns that paid+discount amount so the caller can
     * deduct it from the carried due. Payments made before the promotion are already
     * reflected in dues_carried_forward, hence the created_at filter.
     */
    private static function paidSincePromotionOnHiddenYearlyItems(
        Student $student,
        int $sessionId,
        array $context,
        PromotionLog $promotionLog,
        array $shownItems
    ): float {
        try {
            $withYearly = FeeCalculatorService::calculate(
                instituteId:       $student->institute_id,
                sessionId:         $sessionId,
                courseId:          $context['course_id'],
                coursePart:        $context['course_part_year'],
                semester:          $context['semester'],
                studentType:       $student->student_type ?? 'regular',
                admissionSource:   $student->admission_source ?? 'direct',
                category:          $student->category ?? 'general',
                gender:            $student->gender ?? 'other',
                subjectIds:        $context['subject_ids'],
                courseStreamId:    $student->course_stream_id,
                coursePartId:      $context['course_part']->id ?? $student->course_part_id,
                includeYearlyFees: true
            );
        } catch (\Throwable $e) {
            return 0.0;
        }

        $hiddenLabels = collect($withYearly['items'] ?? [])->pluck('label')
            ->diff(collect($shownItems)->pluck('label'))
            ->unique()
            ->values()
            ->all();

        if (empty($hiddenLabels)) {
            return 0.0;
        }

        $row = FeeInvoiceItem::whereHas('invoice', function ($query) use ($student, $sessionId, $promotionLog) {
                $query->where('student_id', $student->id)
                    ->where('academic_session_id', $sessionId)
                    ->where('is_cancelled', false)
                    ->where('created_at', '>=', $promotionLog->created_at);
            })
            ->whereIn('fee_name', $hiddenLabels)
            ->selectRaw('COALESCE(SUM(amount), 0) as paid_total, COALESCE(SUM(COALESCE(discount, 0)), 0) as discount_total')
            ->first();

        return (float) ($row?->paid_total ?? 0) + (float) ($row?->discount_total ?? 0);
    }

    /**
     * What the student still owed on transport allocations that already existed when the
     * semester promotion snapshot (dues_carried_forward) was taken: today's balance, plus what
     * was paid on them since (payments reduce the live transport line, not the Previous Due
     * line), plus credits applied since (the promotion itself credits the unused part of the
     * old semester's transport right after the snapshot), minus fee corrections that raised
     * the charge since. Allocations created after the promotion were never in the snapshot
     * and are ignored.
     */
    private static function transportDueInsideCarriedForward(
        Student $student,
        int $sessionId,
        PromotionLog $promotionLog
    ): float {
        $allocations = TransportAllocation::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('created_at', '<', $promotionLog->created_at)
            ->get();

        $total = 0.0;
        foreach ($allocations as $ta) {
            $paidSince = (float) TransportPayment::where('transport_allocation_id', $ta->id)
                ->where('is_reversed', false)
                ->where('created_at', '>=', $promotionLog->created_at)
                ->sum('amount');

            // Credit notes / charge corrections written by creditTransportAllocation() and
            // adjustTransportAllocationCharge() — tagged with the allocation id, but not with
            // an invoice or transport payment (those are the payments counted above).
            $sinceAdjustments = StudentTransaction::where('transport_allocation_id', $ta->id)
                ->whereNull('transport_payment_id')
                ->whereNull('fee_invoice_id')
                ->where('created_at', '>=', $promotionLog->created_at)
                ->selectRaw('COALESCE(SUM(credit), 0) as credits, COALESCE(SUM(debit), 0) as debits')
                ->first();

            $atSnapshot = round(
                max(0, (float) $ta->balance)
                + $paidSince
                + (float) ($sinceAdjustments?->credits ?? 0)
                - (float) ($sinceAdjustments?->debits ?? 0),
                2
            );

            $total += max(0, $atSnapshot);
        }

        return round($total, 2);
    }

    public static function buildPromotionAwareFeeState(Student $student, int $sessionId): array
    {
        $student->loadMissing(['stream.course', 'coursePart']);

        $context = self::resolveAcademicContext($student, $sessionId);
        $promotionLog = self::currentStatePromotionLog($student, $sessionId, $context['semester']);

        // A Bulk Import student's fee record is ENTIRELY specified by what the reviewer
        // entered on the "Bulk Import Pending Review" page — real invoices for whatever
        // was paid, and "Previous Due (Semester N)" debits for whatever was not — never
        // by a fresh recalculation of today's fee rules. Recomputing live here anyway is
        // safe (and correct) for their OWN current session while still Active — that IS
        // their genuine, ongoing fee obligation, tracked normally like any other student.
        // It is NOT safe for a PAST session (resolveAcademicContext() has no
        // PromotionLog/StudentAcademicIdentity trail to resolve the right historical
        // semester for a bulk-imported student, since they never actually progressed
        // through one — see StudentBulkImportController/BulkImportApprovalController),
        // or once they are no longer Active (Passed Out/Detained/Transferred/Cancelled):
        // with no matching FeeInvoiceItem to net it against (a wholly-unpaid historical
        // semester never gets one — see BulkImportApprovalController::createHistoricalInvoice()),
        // a live recalculation shows up as a completely separate, unrelated "still
        // pending" line ON TOP OF the real, reviewer-entered due — e.g. a student
        // reviewed with a ₹3,000 Semester 5 shortfall additionally showing a phantom
        // ₹14,000 "Course Fee" pending that nobody actually approved, roughly
        // quintupling their apparent due. Skipping it here leaves the real
        // "Previous Due" / invoice-item figures below as the sole, authoritative source
        // for exactly these two situations, and changes nothing for any other student.
        $skipLiveFeeCalcForBulkImport = $student->is_bulk_import && (
            $sessionId !== (int) $student->academic_session_id
            || in_array($student->status, ['passed_out', 'detained', 'transferred', 'cancelled', 'inactive'], true)
        );

        $feeData = ['total' => 0.0, 'items' => []];

        // Same rule PromotionController::chargePromotionFees() applies when a semester
        // promotion charges the new semester: yearly fees (semester = 0) belong to the whole
        // session and were already charged in Sem 1, so they must not come back as a fresh
        // current-semester item. Whatever of them is still unpaid is already inside the
        // semester promotion's carried-forward "Previous Due" (added below) — listing the
        // same fee again here counted it twice (e.g. 5,000 carried + 4,000 live = 9,000).
        // A session promotion starts a new year, so yearly fees apply again there.
        $includeYearlyFees = !($promotionLog && $promotionLog->promotion_type === 'semester');

        if (!$skipLiveFeeCalcForBulkImport && $context['course_id'] > 0 && $student->stream) {
            try {
                $feeData = FeeCalculatorService::calculate(
                    instituteId:     $student->institute_id,
                    sessionId:       $sessionId,
                    courseId:        $context['course_id'],
                    coursePart:      $context['course_part_year'],
                    semester:        $context['semester'],
                    studentType:     $student->student_type ?? 'regular',
                    admissionSource: $student->admission_source ?? 'direct',
                    category:        $student->category ?? 'general',
                    gender:          $student->gender ?? 'other',
                    subjectIds:      $context['subject_ids'],
                    courseStreamId:  $student->course_stream_id,
                    coursePartId:    $context['course_part']->id ?? $student->course_part_id,
                    includeYearlyFees: $includeYearlyFees
                );
            } catch (\Throwable $e) {
                $feeData = ['total' => 0.0, 'items' => []];
            }
        }

        // Credits that take a "Previous Due (...)" debit back without editing it: a reversed
        // promotion ("Promotion reversal: <label>") and a corrected over-booked carry
        // ("Carried due correction: <label>", fees:correct-carried-due). Keyed by the label.
        $dueCorrections = StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('type', StudentTransaction::CREDIT)
            ->where(function ($q) {
                $q->where('des', 'like', 'Carried due correction: Previous Due (%')
                  ->orWhere('des', 'like', 'Promotion reversal: Previous Due (%');
            })
            ->selectRaw('des, SUM(credit) as amount')
            ->groupBy('des')
            ->get()
            ->groupBy(fn($row) => preg_replace('/^(Carried due correction|Promotion reversal): /', '', (string) $row->des))
            ->map(fn($rows) => (float) $rows->sum('amount'));

        $previousDueQuery = fn(string $columns) => StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('type', StudentTransaction::DEBIT)
            ->where('des', 'like', 'Previous Due (%')
            ->selectRaw($columns)
            ->groupBy('des')
            ->orderBy('des')
            ->get();

        // Which fee items made up each carried-forward due, saved by the promotion itself
        // (PromotionController::carryForwardContext()) so the page can show them under the line.
        // Display-only: if the lookup fails the line simply shows without its breakdown.
        try {
            $previousDueRows = $previousDueQuery('des as label, SUM(debit) as amount, MAX(promotion_log_id) as log_id');
            $breakdownByLog  = PromotionLog::whereIn('id', $previousDueRows->pluck('log_id')->filter()->all())
                ->get(['id', 'carry_forward_context'])
                ->mapWithKeys(fn($log) => [$log->id => $log->carry_forward_context['due_breakdown'] ?? null]);
        } catch (\Throwable $e) {
            report($e);
            $previousDueRows = $previousDueQuery('des as label, SUM(debit) as amount');
            $breakdownByLog  = collect();
        }

        $previousDueItems = $previousDueRows
            ->map(fn($row) => [
                'type'        => 'previous_due',
                'fee_type_id' => null,
                'label'       => $row->label,
                'amount'      => max(0.0, round((float) $row->amount - (float) ($dueCorrections[$row->label] ?? 0), 2)),
                'breakdown'   => $breakdownByLog[$row->log_id] ?? null,
            ])
            ->filter(fn($item) => $item['amount'] > 0)
            ->values();

        // Controls the date filter in getAlreadyPaidByFeeName. A semester promotion never
        // crosses academic_session_id — the same session-wide fee obligation continues, and
        // fee rules are frequently semester-agnostic (e.g. "Sem: Both"), so a payment made
        // just before the bump still belongs to the exact fee item being shown now. This must
        // be decided unconditionally (not only when $previousDueItems is empty) — a student
        // can already carry an unrelated "Previous Due (...)" row from an earlier session
        // promotion, which would otherwise skip this entirely and wrongly date-filter out a
        // legitimate payment as "not yet paid". Only session-type promotions keep the filter,
        // since those genuinely start a new fee obligation and an old session's payments must
        // not be credited against it.
        $effectivePromotionLog = ($promotionLog && $promotionLog->promotion_type === 'semester')
            ? null
            : $promotionLog;

        if ($promotionLog && $promotionLog->promotion_type === 'semester') {
            // Semester promotion never creates a real "Previous Due (...)" transaction — its
            // dues_carried_forward is only ever a PromotionLog snapshot (see semesterPromote()),
            // unlike session promotion which does via carryForwardDue(). So this must run
            // regardless of $previousDueItems — a student can already carry an unrelated
            // "Previous Due (...)" row from an earlier SESSION promotion sitting in this same
            // session, which has nothing to do with THIS semester promotion's own carried-forward
            // due; gating on it silently drops the due from the fee breakdown entirely once it
            // has happened once, even though the amount is still a real, unpaid debit in the ledger.
            $dueAmount = (float) $promotionLog->dues_carried_forward;

            // The fallback below drops the carried due in favour of the previous semester's live
            // items, so a payment already recorded against this promotion's "Previous Due
            // (Before Semester N)" line would match nothing and the due would be overstated.
            // Such a student keeps the Previous Due line (netted by those payments) instead.
            $hasPaymentsOnPreviousDue = FeeInvoiceItem::whereHas('invoice', function ($query) use ($student, $sessionId) {
                    $query->where('student_id', $student->id)
                        ->where('academic_session_id', $sessionId)
                        ->where('is_cancelled', false);
                })
                ->where('fee_name', 'like', 'Previous Due (Before Semester%')
                ->exists();

            // Current semester has no fee rules of its own: show the previous semester's fee
            // items so Total Charged / Total Paid display correctly.
            if (empty($feeData['items']) && !$hasPaymentsOnPreviousDue) {
                $fromSemester = (int) $promotionLog->from_semester;
                try {
                    $prevData = FeeCalculatorService::calculate(
                        instituteId:     $student->institute_id,
                        sessionId:       $sessionId,
                        courseId:        $context['course_id'],
                        coursePart:      $context['course_part_year'],
                        semester:        $fromSemester,
                        studentType:     $student->student_type ?? 'regular',
                        admissionSource: $student->admission_source ?? 'direct',
                        category:        $student->category ?? 'general',
                        gender:          $student->gender ?? 'other',
                        subjectIds:      $context['subject_ids'],
                        courseStreamId:  $student->course_stream_id,
                        coursePartId:    $context['course_part']->id ?? $student->course_part_id
                    );
                } catch (\Throwable $e) {
                    $prevData = ['total' => 0.0, 'items' => []];
                }

                if (($prevData['total'] ?? 0) > 0) {
                    $feeData = $prevData; // replace empty Sem N data with Sem N-1 items
                    $dueAmount = 0;       // Sem N-1's items already represent what's owed
                }
            }

            // Whether or not the current semester has its own fee items, any amount still
            // owed from before this promotion needs its own line — otherwise a leftover balance
            // from an earlier semester would vanish from the item-based breakdown the moment the
            // new semester has its own distinct charges.
            if ($dueAmount > 0 && !$includeYearlyFees) {
                $dueAmount = max(0, round($dueAmount - self::paidSincePromotionOnHiddenYearlyItems(
                    $student, $sessionId, $context, $promotionLog, $feeData['items'] ?? []
                ), 2));
            }

            // Transport allocations are listed below as their own live lines, but the amount
            // still owed on them when the promotion snapshot was taken is also inside
            // $dueAmount (it came from buildPendingRows(), which includes transport) — so the
            // same ₹ showed twice. Take that part back out of the carried due.
            if ($dueAmount > 0) {
                $dueAmount = max(0, round($dueAmount - self::transportDueInsideCarriedForward(
                    $student, $sessionId, $promotionLog
                ), 2));
            }

            if ($dueAmount > 0) {
                $previousDueItems->push([
                    'type'        => 'previous_due',
                    'fee_type_id' => null,
                    'label'       => 'Previous Due (Before Semester ' . $promotionLog->to_semester . ')',
                    'amount'      => $dueAmount,
                    'breakdown'   => $promotionLog->carry_forward_context['due_breakdown'] ?? null,
                ]);
            }
        } elseif ($previousDueItems->isEmpty() && $promotionLog) {
            // Session/readmission promotion: dues_carried_forward is normally already reflected
            // as a real "Previous Due (...)" transaction (see carryForwardDue()). Only synthesize
            // one here if that transaction is missing for some reason.
            $dueAmount = (float) $promotionLog->dues_carried_forward;

            if ($dueAmount > 0) {
                $previousDueItems = collect([[
                    'type'        => 'previous_due',
                    'fee_type_id' => null,
                    'label'       => 'Previous Due (' . ($promotionLog->fromSession?->name ?? 'Previous Session') . ')',
                    'amount'      => $dueAmount,
                ]]);
            }
        }

        $items = array_merge(
            $previousDueItems->all(),
            $feeData['items'] ?? []
        );

        // Transport fees — all allocations with outstanding balance (including closed/transferred routes)
        $transportAllocations = TransportAllocation::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->with(['route', 'stop'])
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get();

        $transportTotal = 0.0;
        foreach ($transportAllocations as $ta) {
            $balance = round((float) $ta->balance, 2);
            if ($balance <= 0) {
                continue;
            }
            $tLabel = ($ta->is_active ? '' : '[Previous Route] ') . 'Transport Fee';
            if ($ta->route) {
                $tLabel .= ' — ' . $ta->route->name;
            }
            if ($ta->stop) {
                $tLabel .= ' / ' . $ta->stop->stop_name;
            }
            $feeAmt  = round($ta->effective_charged, 2);
            $paidAmt = round((float) $ta->paid_amount, 2);
            // Gross charged amount, not the balance — every other fee item's contribution
            // to 'total' below is a gross figure (not netted against payments already
            // made), so mixing in a netted transport balance here understated "Total
            // Payable" for students with a partially-paid transport allocation.
            $transportTotal += $feeAmt;
            $items[] = [
                'type'                    => 'transport',
                'fee_type_id'             => null,
                'label'                   => $tLabel,
                'subject_id'              => null,
                // Full charged fee, not the balance — the Fee Collection "Collect Fee
                // Now" table (FeeCollectionController::create()) reads this as "the
                // total fee for this row" for its Total column and its own
                // remaining/fine math. buildPendingRows() below derives the balance
                // itself from fee_amount/paid_amount instead of reusing this field.
                'amount'                  => $feeAmt,
                'transport_allocation_id' => $ta->id,
                'fee_amount'              => $feeAmt,
                'paid_amount'             => $paidAmt,
                // Single source of truth for "what this allocation still owes" —
                // TransportAllocation::getBalanceAttribute() — reused as-is by
                // buildPendingRows() instead of it re-deriving fee_amount - paid_amount.
                'balance'                 => $balance,
            ];
        }

        // Same order and labels as the Collect Fee page rows (and One-time pay): grouped items sorted by hierarchy.
        $groupedItems = self::groupFeeItems($items);
        $fineByFee    = self::getFineByFee($student, $sessionId);

        // The re-allocation steps below only move cash between fee lines (stranded Previous Due
        // payments, excess transfers, advance). If one of them ever fails — a bug, or a table that a
        // deploy has not migrated yet — the page must still show the plain paid-by-label figures
        // rather than error out for every student, so fall back to those.
        try {
            $alreadyPaid = self::reassignStrandedPreviousDuePayments(
                $groupedItems,
                self::getAlreadyPaidByFeeName($student, $sessionId, $effectivePromotionLog),
                $fineByFee
            );
            $alreadyPaid = self::applyExcessTransfers($student, $sessionId, $groupedItems, $alreadyPaid, $fineByFee);
            [$alreadyPaid, $advanceApplied] = self::applyAdvancePool($student, $sessionId, $groupedItems, $alreadyPaid, $fineByFee);
        } catch (\Throwable $e) {
            report($e);
            $alreadyPaid    = self::getAlreadyPaidByFeeName($student, $sessionId, $effectivePromotionLog);
            $advanceApplied = 0.0;
        }

        return [
            'total'         => (float) ($feeData['total'] ?? 0) + (float) $previousDueItems->sum('amount') + $transportTotal,
            'items'         => $items,
            'grouped_items' => $groupedItems,
            'already_paid'  => $alreadyPaid,
            'excess'        => self::excessByLabel($groupedItems, $alreadyPaid, $fineByFee),
            'advance_applied' => $advanceApplied,
            'context'       => $context,
            'promotion_log' => $promotionLog,
        ];
    }

    /**
     * A payment made against a "Previous Due (...)" line that has since been taken off the page
     * (promotion reversed) or lowered (carried due corrected) would otherwise vanish: it matches
     * no line, or exceeds the line's shrunken amount, so the student looked like they still owed
     * it even though the wallet already counted the cash. Move that stranded amount onto the
     * fee lines that are still pending, in page order, so page and wallet agree.
     * Previous Due lines that are paid within their amount are left exactly as they were.
     */
    private static function reassignStrandedPreviousDuePayments(array $items, Collection $alreadyPaid, array $fineByFee): Collection
    {
        $amountByLabel = [];
        foreach ($items as $item) {
            $label = (string) ($item['label'] ?? '');
            $amountByLabel[$label] = ($amountByLabel[$label] ?? 0.0) + (float) ($item['amount'] ?? 0);
        }

        $pool = 0.0;
        foreach ($alreadyPaid as $label => $row) {
            if (!str_starts_with((string) $label, 'Previous Due (')) {
                continue;
            }

            $capacity = ($amountByLabel[$label] ?? 0.0) + (float) ($fineByFee[$label] ?? 0);
            $paid     = (float) $row->paid_total;

            if ($paid > $capacity + 0.005) {
                $pool += $paid - $capacity;
                $row->paid_total = $capacity;
            }
        }

        if ($pool <= 0.005) {
            return $alreadyPaid;
        }

        foreach ($items as $item) {
            if ($pool <= 0.005) {
                break;
            }
            if (!self::isExcessTransferable($item)) {
                continue;
            }

            $label = (string) ($item['label'] ?? '');
            $row   = $alreadyPaid->get($label) ?? (object) [
                'fee_name'       => $label,
                'paid_total'     => 0.0,
                'discount_total' => 0.0,
                'fine_total'     => 0.0,
            ];

            $capacity = (float) ($item['amount'] ?? 0) + (float) ($fineByFee[$label] ?? 0)
                - (float) $row->paid_total - (float) $row->discount_total;
            $add = min($pool, max(0.0, $capacity));
            if ($add <= 0.005) {
                continue;
            }

            $row->paid_total = (float) $row->paid_total + $add;
            $alreadyPaid->put($label, $row);
            $pool -= $add;
        }

        return $alreadyPaid;
    }

    /**
     * Every fee item on the Collect Fee page can take part in an excess adjustment except transport,
     * whose cash is settled through its own allocation (TransportPayment), not by fee name.
     */
    public static function isExcessTransferable(array $item): bool
    {
        return ($item['type'] ?? '') !== 'transport';
    }

    /**
     * What each transferable fee item may still cost: charged + fine, per label.
     *
     * @return array<string, float>
     */
    private static function transferableCapacity(array $items, array $fineByFee): array
    {
        $capacity = [];
        foreach ($items as $item) {
            if (!self::isExcessTransferable($item)) {
                continue;
            }
            $label = (string) ($item['label'] ?? '');
            $capacity[$label] = ($capacity[$label] ?? 0.0) + (float) ($item['amount'] ?? 0);
        }
        foreach ($capacity as $label => $amount) {
            $capacity[$label] = $amount + (float) ($fineByFee[$label] ?? 0);
        }

        return $capacity;
    }

    /**
     * Cash on a fee item beyond what it now costs (charged + fine − discount), per label. This is
     * what a lowered fee rule or a corrected carried due leaves behind; collectionApplied in
     * buildPendingRows() caps it away, so without this it simply vanishes from the page.
     *
     * @return array<string, float>
     */
    public static function excessByLabel(array $items, Collection $alreadyPaid, array $fineByFee): array
    {
        $excess = [];
        foreach (self::transferableCapacity($items, $fineByFee) as $label => $capacity) {
            $row = $alreadyPaid->get($label);
            if (!$row) {
                continue;
            }

            $over = round((float) $row->paid_total - max(0.0, $capacity - (float) $row->discount_total), 2);
            if ($over > 0.005) {
                $excess[$label] = $over;
            }
        }

        return $excess;
    }

    /**
     * Applies the student's active fee_excess_transfers: moves cash from the source item to the
     * target item. In the student's live session the amount is re-capped on every read — it can
     * never exceed what the source still has in excess nor what the target still owes — so a
     * fee that goes back up un-transfers itself. In any other session it stays as it was booked.
     */
    private static function applyExcessTransfers(
        Student $student,
        int $sessionId,
        array $items,
        Collection $alreadyPaid,
        array $fineByFee
    ): Collection {
        $transfers = FeeExcessTransfer::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('status', FeeExcessTransfer::ACTIVE)
            ->orderBy('id')
            ->get();

        if ($transfers->isEmpty()) {
            return $alreadyPaid;
        }

        $capacity = self::transferableCapacity($items, $fineByFee);
        $live     = (int) $student->academic_session_id === $sessionId;
        $blank    = fn(string $label) => (object) ['fee_name' => $label, 'paid_total' => 0.0, 'discount_total' => 0.0, 'fine_total' => 0.0];

        foreach ($transfers as $t) {
            if (!isset($capacity[$t->from_label], $capacity[$t->to_label])) {
                continue;
            }

            $from = $alreadyPaid->get($t->from_label);
            if (!$from) {
                continue;
            }
            $to = $alreadyPaid->get($t->to_label) ?? $blank($t->to_label);

            $amount = (float) $t->amount;
            if ($live) {
                $sourceExcess = (float) $from->paid_total - max(0.0, $capacity[$t->from_label] - (float) $from->discount_total);
                $targetRoom   = $capacity[$t->to_label] - (float) $to->paid_total - (float) $to->discount_total;
                $amount       = min($amount, $sourceExcess, $targetRoom);
            } else {
                $amount = min($amount, (float) $from->paid_total);
            }

            if ($amount <= 0.005) {
                continue;
            }

            $from->paid_total = round((float) $from->paid_total - $amount, 2);
            $to->paid_total   = round((float) $to->paid_total + $amount, 2);
            $alreadyPaid->put($t->to_label, $to);
        }

        return $alreadyPaid;
    }

    /**
     * Cash carried into this session from the last one as an advance (a session promotion's
     * leftover excess, see AdvanceService) counts against this session's pending fees, in page
     * order. Not stored per fee: it is re-spread on every read, so whatever the student pays
     * later simply leaves less for it to cover. The wallet already holds the matching credit.
     *
     * @return array{0: Collection, 1: float}  [already paid, amount of advance used]
     */
    private static function applyAdvancePool(
        Student $student,
        int $sessionId,
        array $items,
        Collection $alreadyPaid,
        array $fineByFee
    ): array {
        $pool = AdvanceService::pool($student, $sessionId);
        if ($pool <= 0.005) {
            return [$alreadyPaid, 0.0];
        }

        $capacityByLabel = self::transferableCapacity($items, $fineByFee);
        $used = 0.0;

        foreach ($capacityByLabel as $label => $capacity) {
            if ($pool - $used <= 0.005) {
                break;
            }

            $row = $alreadyPaid->get($label) ?? (object) [
                'fee_name' => $label, 'paid_total' => 0.0, 'discount_total' => 0.0, 'fine_total' => 0.0,
            ];

            $room = $capacity - (float) $row->paid_total - (float) $row->discount_total;
            $add  = min($pool - $used, max(0.0, $room));
            if ($add <= 0.005) {
                continue;
            }

            $row->paid_total = round((float) $row->paid_total + $add, 2);
            $alreadyPaid->put($label, $row);
            $used = round($used + $add, 2);
        }

        return [$alreadyPaid, $used];
    }

    public static function getFineByFee(Student $student, int $sessionId): array
    {
        $fineTxns = StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fine charged:%')
            ->get(['des', 'debit']);

        $fineReversedTxns = StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fine reversed%')
            ->get(['des', 'credit']);

        $fineByFee = [];
        foreach ($fineTxns as $txn) {
            if (preg_match('/^Fine charged: (.+?) - Invoice:/i', $txn->des, $m)) {
                $feeName = trim($m[1]);
                $fineByFee[$feeName] = ($fineByFee[$feeName] ?? 0) + (float) $txn->debit;
            }
        }
        foreach ($fineReversedTxns as $txn) {
            if (preg_match('/^Fine reversed - Fine charged: (.+?) - Invoice:/i', $txn->des, $m)) {
                $feeName = trim($m[1]);
                $fineByFee[$feeName] = max(0, ($fineByFee[$feeName] ?? 0) - (float) $txn->credit);
            }
        }

        return $fineByFee;
    }

    /**
     * Save FeeInvoice.remaining_due: the student's due in the invoice's session right after
     * this payment. Receipts and fee history read it so a reprint shows the due on the day of
     * payment, not today's live figure. Call AFTER the collecting transaction has committed.
     * Never throws — a missing snapshot only makes readers fall back to the live due.
     */
    public static function saveRemainingDueSnapshot(int $invoiceId): void
    {
        try {
            $invoice = FeeInvoice::find($invoiceId);
            $student = $invoice ? Student::find($invoice->student_id) : null;
            if (!$invoice || !$student) {
                return;
            }

            $due = self::buildPendingRows($student, (int) $invoice->academic_session_id)->sum('pending');
            FeeInvoice::where('id', $invoice->id)->update(['remaining_due' => max(0, (float) $due)]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function buildPendingRows(Student $student, int $sessionId, ?array $feeState = null): Collection
    {
        // A caller that already built the fee state (e.g. ExcessAdjustmentService::plan(), run for
        // every student of a bulk promotion) passes it in so it is not computed twice.
        $feeState ??= self::buildPromotionAwareFeeState($student, $sessionId);
        $items = $feeState['grouped_items'] ?? $feeState['items'] ?? [];
        $alreadyPaid = $feeState['already_paid'] ?? collect();

        $fineByFee = self::getFineByFee($student, $sessionId);

        return collect($items)->map(function ($item) use ($alreadyPaid, $fineByFee) {
            $label   = $item['label'] ?? 'Fee';
            $charged = (float) ($item['amount'] ?? 0);

            // Transport: 'amount' is the full charged fee here (shared with the Fee
            // Collection page's own math — see buildPromotionAwareFeeState()), so pending
            // must be derived directly from fee_amount/paid_amount rather than reused from
            // 'amount', or a partially-paid allocation would show its full charge as still
            // pending instead of charged-minus-paid. Fine/discount, however, use the exact
            // same $fineByFee / $alreadyPaid lookups every other fee type already uses below
            // — chargeFineItems()/settleApprovedInvoice() write "Fine charged: {label} -
            // Invoice: ..." and FeeInvoiceItem.discount under this item's own label
            // regardless of type, so there was never a reason for transport to hardcode 0
            // here instead of reading them like everything else does.
            if (($item['type'] ?? '') === 'transport') {
                $feeAmount  = (float) ($item['fee_amount'] ?? $charged);
                $paidAmount = (float) ($item['paid_amount'] ?? 0.0);
                $paidData   = $alreadyPaid->get($label);
                return [
                    'name'       => $label,
                    'charged'    => $feeAmount,
                    'collection' => $paidAmount,
                    'discount'   => (float) ($paidData?->discount_total ?? 0),
                    'fine'       => (float) ($fineByFee[$label] ?? 0),
                    'paid'       => $paidAmount,
                    // Reuse TransportAllocation::getBalanceAttribute() (carried through as
                    // 'balance') instead of re-deriving fee_amount - paid_amount here.
                    'pending'    => max(0, (float) ($item['balance'] ?? round($feeAmount - $paidAmount, 2))),
                ];
            }

            $paidData   = $alreadyPaid->get($label);
            $collection = (float) ($paidData?->paid_total ?? 0);
            $discount   = (float) ($paidData?->discount_total ?? 0);
            $fineFromTxn = (float) ($fineByFee[$label] ?? 0);
            $fineFromItem = (float) ($paidData?->fine_total ?? 0);
            $fine = max($fineFromTxn, $fineFromItem);
            $collectionApplied = min($collection, $charged + $fine);
            $discountApplied   = min($discount, max(0, $charged + $fine - $collectionApplied));

            return [
                'name'       => $label,
                'charged'    => $charged,
                'collection' => $collectionApplied,
                'discount'   => $discountApplied,
                'fine'       => $fine,
                'paid'       => $collectionApplied + $discountApplied,
                'pending'    => max(0, $charged + $fine - $collectionApplied - $discountApplied),
                'breakdown'  => $item['breakdown'] ?? null,
            ];
        })->filter(fn($row) => $row['charged'] > 0)->values();
    }

    public static function getStudentSummary(Student $student, int $sessionId): array
    {
        $wallet = StudentWallet::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->first();
        $walletBalance = (float) ($wallet?->main_b ?? 0.00);

        $totalCollection = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fee paid%')
            ->sum('credit');

        $collectionReversed = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fee cancelled%')
            ->sum('debit');

        $totalDiscount = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Discount granted%')
            ->sum('credit');

        $discountReversed = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Discount reversed%')
            ->sum('debit');

        $totalFineCharged = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fine charged:%')
            ->sum('debit');

        $totalFineReversed = (float) StudentTransaction::where('student_id', $student->id)
            ->where('academic_session_id', $sessionId)
            ->where('des', 'like', 'Fine reversed%')
            ->sum('credit');

        $netFine = max(0, $totalFineCharged - $totalFineReversed);

        // Use buildPendingRows so fine-coverage logic is consistent across the app
        $pendingRows = self::buildPendingRows($student, $sessionId);

        // After a semester promotion the yearly fees are no longer listed (their unpaid part is
        // inside the carried-forward Previous Due), so a fine charged on one of them — usually
        // already paid with its invoice — matches no row. Counting it here left the Balance
        // 100-odd rupees off from the Pending Due; only the fines on listed rows count.
        // A transport fine is added to the allocation's own charged_amount (see
        // settleTransportFromInvoice's $fine), so the transport row's "charged" already contains it;
        // counting it again here as a separate fine overstated the Balance by exactly that fine.
        $isTransportRow = fn($row) => str_contains((string) ($row['name'] ?? ''), 'Transport Fee');
        $transportFine  = (float) $pendingRows->filter($isTransportRow)->sum('fine');
        $netFine        = max(0, $netFine - $transportFine);

        $stateLog = self::currentStatePromotionLog($student, $sessionId);
        if ($stateLog && $stateLog->promotion_type === 'semester') {
            $netFine = min($netFine, (float) $pendingRows->reject($isTransportRow)->sum('fine'));
        }

        $totalCollectionApplied = (float) $pendingRows->sum('collection');
        $totalDiscountApplied   = (float) $pendingRows->sum('discount');
        $totalCharged           = (float) $pendingRows->sum('charged');
        $totalDue               = (float) $pendingRows->sum('pending');
        $balance                = $totalCollectionApplied + $totalDiscountApplied - $totalCharged - $netFine;
        $netCollection = max(0, $totalCollection - $collectionReversed);
        $netDiscount = max(0, $totalDiscount - $discountReversed);

        $libraryFineDue = (float) max(0, (float) DB::table('library_transactions as lt')
            ->join('library_members as lm', 'lm.id', '=', 'lt.library_member_id')
            ->where('lm.student_id', $student->id)
            ->where('lm.institute_id', $student->institute_id)
            ->where('lt.fine_amount', '>', DB::raw('lt.fine_paid'))
            ->selectRaw('COALESCE(SUM(lt.fine_amount - lt.fine_paid), 0) as amt')
            ->value('amt'));

        return [
            'balance'           => $balance,
            'wallet_balance'    => $walletBalance,
            'total_due'         => $totalDue + $libraryFineDue,
            'total_paid'        => $totalCollectionApplied,
            'total_collection'  => $totalCollectionApplied,
            'total_discount'    => $totalDiscountApplied,
            'total_fine'        => $netFine,
            'total_charged'     => $totalCharged,
            'library_fine_due'  => $libraryFineDue,
            'is_clear'          => ($totalDue + $libraryFineDue) <= 0,
            'ledger_collection' => $netCollection,
            'ledger_discount'   => $netDiscount,
        ];
    }

    /**
     * Net fee charged per session, read from the ledger: every entry except payments,
     * discounts, refunds, advance transfers and library fines. Dues carried in from an
     * earlier session are reported separately so that "All sessions" does not count them twice.
     * A bulk-import due was never charged anywhere else, so it counts as a charge.
     *
     * @return Collection<int, array{charged: float, previous_due: float}> keyed by academic_session_id
     */
    public static function getSessionChargeTotals(int $studentId): Collection
    {
        $nonCharge = ['Fee paid', 'Fee cancelled', 'Discount granted', 'Discount reversed', 'Refund paid',
            'Library ', 'Advance carried', 'Excess paid held',
            'Promotion reversal: Advance carried', 'Promotion reversal: Excess paid held'];
        $carried = ['Previous Due (', 'Promotion reversal: Previous Due (', 'Carried due correction: '];

        return StudentTransaction::where('student_id', $studentId)
            ->get(['academic_session_id', 'des', 'debit', 'credit'])
            ->reject(fn($t) => \Illuminate\Support\Str::startsWith((string) $t->des, $nonCharge))
            ->groupBy('academic_session_id')
            ->map(function ($rows) use ($carried) {
                [$previous, $charges] = $rows->partition(fn($t) =>
                    \Illuminate\Support\Str::startsWith((string) $t->des, $carried)
                    && !str_ends_with((string) $t->des, self::BULK_IMPORT_DUE_REMARK));
                $net = fn($set) => round((float) $set->sum('debit') - (float) $set->sum('credit'), 2);

                return ['charged' => $net($charges), 'previous_due' => $net($previous)];
            });
    }

    public static function createInstituteWallet(int $instituteId, int $sessionId): void
    {
        InstituteWallet::firstOrCreate(
            ['institute_id' => $instituteId, 'academic_session_id' => $sessionId],
            ['main_b' => 0.00]
        );
    }

    /**
     * Sum of all "Fee charged:" debit transactions for a student in a session.
     * This reflects the original fee assigned at admission and is stable across
     * semester promotions (unlike total_charged which can vary based on fee rules).
     */
    public static function getOriginalFeeCharged(int $studentId, int $sessionId): float
    {
        $charged = (float) StudentTransaction::where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('type', StudentTransaction::DEBIT)
            ->where('des', 'like', 'Fee charged:%')
            ->sum('debit');

        // A fee-rule correction (fees:correct-charged-amount) lowers what was charged by posting
        // a "Fee adjustment: ..." credit instead of editing the original debit — the fee-plan
        // installment base must follow it.
        $lowered = (float) StudentTransaction::where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('type', StudentTransaction::CREDIT)
            ->where('des', 'like', 'Fee adjustment: %')
            ->sum('credit');

        // fees:sync-rule-change books a fee INCREASE as a debit with the same prefix.
        $raised = (float) StudentTransaction::where('student_id', $studentId)
            ->where('academic_session_id', $sessionId)
            ->where('type', StudentTransaction::DEBIT)
            ->where('des', 'like', 'Fee adjustment: %')
            ->sum('debit');

        return max(0, round($charged + $raised - $lowered, 2));
    }

    public static function onFeeCancel(FeeInvoice $invoice): void
    {
        $sessionId = $invoice->academic_session_id;
        $instituteId = $invoice->institute_id;
        $cashAmount = (float) $invoice->paid_amount;
        $discAmount = (float) ($invoice->discount ?? 0);
        $student = $invoice->student;

        DB::transaction(function () use ($invoice, $sessionId, $instituteId, $cashAmount, $discAmount, $student) {
            $studentWallet = StudentWallet::where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($studentWallet && $cashAmount > 0) {
                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal - $cashAmount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Fee cancelled - Invoice: ' . $invoice->invoice_no,
                    'credit'              => 0.00,
                    'debit'               => $cashAmount,
                    'type'                => StudentTransaction::DEBIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            if ($studentWallet && $discAmount > 0) {
                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal - $discAmount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Discount reversed - Invoice: ' . $invoice->invoice_no,
                    'credit'              => 0.00,
                    'debit'               => $discAmount,
                    'type'                => StudentTransaction::DEBIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            $instWallet = InstituteWallet::where('institute_id', $instituteId)
                ->where('academic_session_id', $sessionId)
                ->lockForUpdate()
                ->first();

            if ($instWallet && $cashAmount > 0) {
                $iOpBal = (float) $instWallet->main_b;
                $iClBal = $iOpBal - $cashAmount;

                self::createInstituteTransaction([
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Fee cancelled: ' . $student->name . ' - ' . $invoice->invoice_no,
                    'credit'              => 0.00,
                    'debit'               => $cashAmount,
                    'type'                => InstituteTransaction::DEBIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $iOpBal,
                    'cl_bal'              => $iClBal,
                    'fee_invoice_id'      => $invoice->id,
                    'source_type'         => 'fee_invoice',
                    'source_id'           => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $instWallet->main_b = $iClBal;
                $instWallet->save();
            }

            $customChargeTransactions = StudentTransaction::where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('fee_invoice_id', $invoice->id)
                ->where('type', StudentTransaction::DEBIT)
                ->where('des', 'like', 'Custom fee charged:%')
                ->orderBy('id')
                ->get();

            foreach ($customChargeTransactions as $chargeTransaction) {
                $amount = (float) $chargeTransaction->debit;
                if ($amount <= 0) {
                    continue;
                }

                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal + $amount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Custom fee reversed - ' . $chargeTransaction->des,
                    'credit'              => $amount,
                    'debit'               => 0.00,
                    'type'                => StudentTransaction::CREDIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            $fineChargeTransactions = StudentTransaction::where('student_id', $student->id)
                ->where('academic_session_id', $sessionId)
                ->where('fee_invoice_id', $invoice->id)
                ->where('type', StudentTransaction::DEBIT)
                ->where('des', 'like', 'Fine charged:%')
                ->orderBy('id')
                ->get();

            foreach ($fineChargeTransactions as $chargeTransaction) {
                if (!$studentWallet) {
                    break;
                }

                $amount = (float) $chargeTransaction->debit;
                if ($amount <= 0) {
                    continue;
                }

                $opBal = (float) $studentWallet->main_b;
                $clBal = $opBal + $amount;

                self::createStudentTransaction([
                    'student_id'          => $student->id,
                    'institute_id'        => $instituteId,
                    'academic_session_id' => $sessionId,
                    'des'                 => 'Fine reversed - ' . $chargeTransaction->des,
                    'credit'              => $amount,
                    'debit'               => 0.00,
                    'type'                => StudentTransaction::CREDIT,
                    'date'                => now()->toDateString(),
                    'op_bal'              => $opBal,
                    'cl_bal'              => $clBal,
                    'fee_invoice_id'      => $invoice->id,
                    'by_user_id'          => self::resolveActorId(),
                ]);

                $studentWallet->main_b = $clBal;
                $studentWallet->save();
            }

            // Reverse transport payments linked to this invoice
            $transportPayments = TransportPayment::where('fee_invoice_id', $invoice->id)
                ->where('is_reversed', false)
                ->get();

            foreach ($transportPayments as $tp) {
                $allocation = TransportAllocation::where('id', $tp->transport_allocation_id)->lockForUpdate()->first();
                if (!$allocation) {
                    continue;
                }

                $tp->update(['is_reversed' => true]);

                $allocation->paid_amount = max(0, round((float) $allocation->paid_amount - (float) $tp->amount, 2));
                if ((float) $allocation->paid_amount <= 0) {
                    $allocation->status = 'active';
                } elseif ((float) $allocation->paid_amount + 0.01 < (float) $allocation->fee_amount) {
                    $allocation->status = 'partial';
                } else {
                    $allocation->status = 'paid';
                }
                $allocation->save();
            }

            // Refund center/partner token wallet if the invoice was collected via one
            if ($cashAmount > 0) {
                if ($invoice->collected_by_center_id) {
                    $centerWallet = CenterWallet::where('center_id', (int) $invoice->collected_by_center_id)
                        ->where('institute_id', $instituteId)
                        ->first();
                    $centerWallet?->refund($cashAmount, $invoice->id, self::resolveActorId(), 'Fee cancellation refund');
                } elseif ($invoice->collected_by_partner_id) {
                    $channelWallet = ChannelWallet::where('channel_partner_id', (int) $invoice->collected_by_partner_id)
                        ->where('institute_id', $instituteId)
                        ->first();
                    $channelWallet?->refund($cashAmount, $invoice->id, self::resolveActorId(), 'Fee cancellation refund');
                }
            }
        });

        JournalService::safeReverseFeeCancellation($invoice);
    }

    private static function groupFeeItems(array $items): array
    {
        $items = collect($items);
        $subjectFeeTotal = (float) $items->where('type', 'subject')->sum('amount');
        $practicalItems = $items->where('type', 'practical')->values();
        $otherItems = $items->whereNotIn('type', ['subject', 'practical'])->values();
        $groupedItems = collect();

        $getHierarchy = static function (array $item): int {
            $label = strtolower((string) ($item['label'] ?? ''));

            if (($item['type'] ?? null) === 'previous_due' || str_contains($label, 'previous due')) {
                return 0;
            }
            if (str_contains($label, 'registration')) {
                return 1;
            }
            if (str_contains($label, 'course')) {
                return 2;
            }
            if (str_contains($label, 'subject')) {
                return 3;
            }
            if (str_contains($label, 'practical')) {
                return 4;
            }
            if (str_contains($label, 'exam')) {
                return 5;
            }
            if (str_contains($label, 'admit')) {
                return 6;
            }
            if (str_contains($label, 'library')) {
                return 7;
            }
            if (str_contains($label, 'transport')) {
                return 8;
            }

            return 9;
        };

        foreach ($otherItems as $item) {
            $groupedItems->push(array_merge($item, [
                'hierarchy' => $getHierarchy($item),
            ]));
        }

        if ($subjectFeeTotal > 0) {
            $groupedItems->push([
                'type'        => 'subject_combined',
                'fee_type_id' => null,
                'label'       => 'Subject Fee (All Subjects)',
                'amount'      => $subjectFeeTotal,
                'hierarchy'   => 3,
            ]);
        }

        foreach ($practicalItems as $item) {
            $groupedItems->push(array_merge($item, [
                'hierarchy' => 4,
            ]));
        }

        return $groupedItems->sortBy('hierarchy')->values()->toArray();
    }
}
