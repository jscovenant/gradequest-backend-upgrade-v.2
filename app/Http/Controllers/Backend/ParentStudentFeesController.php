<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\OfflinePaymentProof;
use App\Models\Payment;
use App\Models\SchoolSetting;
use App\Models\StudentFee;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;


class ParentStudentFeesController extends Controller
{
    /**
     * Parent: view a child's fee details (summary + line items).
     * Query optional: term_id, session_id
     */
    public function show(Request $request, $studentId)
    {
        $user = $request->user() ?: Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $parentId = $user->id;

        // ✅ Ensure this student is assigned to this parent
        $link = DB::table('parent_students')
            ->where('parent_id', $parentId)
            ->where('student_id', $studentId)
            ->first();

        if (!$link) {
            return response()->json(['message' => 'You are not authorized to view this student.'], 403);
        }

        $schoolId = $link->school_id;

        // Determine current session/term if not provided
        $sessionId = $request->query('session_id');
        $termId = $request->query('term_id');

        // Current active session
        $currentSession = DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->where('is_current', 1)
            ->orderByDesc('id')
            ->first();

        // Current active term
        $currentTerm = DB::table('terms')
            ->where('school_id', $schoolId)
            ->where('status', 'Active')
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->first();

        if (!$sessionId) {
            $sessionId = $currentSession?->id;

            // If current active session has no fee records for this student, check if other sessions have fees
            if ($sessionId) {
                $hasSessionFees = DB::table('student_fees')
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId)
                    ->where('session_id', $sessionId)
                    ->exists();

                if (!$hasSessionFees) {
                    $fallbackSession = DB::table('student_fees')
                        ->where('school_id', $schoolId)
                        ->where('student_id', $studentId)
                        ->orderByDesc('session_id')
                        ->value('session_id');

                    if ($fallbackSession) {
                        $sessionId = $fallbackSession;
                    }
                }
            }
        }

        if (!$termId) {
            // Check if student has fees in the active term
            $hasActiveTermFees = false;
            if ($currentTerm) {
                $hasActiveTermFees = DB::table('student_fees')
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId)
                    ->when($sessionId, fn ($q) => $q->where('session_id', $sessionId))
                    ->where('term_id', $currentTerm->id)
                    ->exists();
            }

            if ($hasActiveTermFees) {
                $termId = $currentTerm->id;
            } else {
                // If no fees in active term, check if student has unpaid fees with balance > 0
                $unpaidTermId = DB::table('student_fees')
                    ->where('school_id', $schoolId)
                    ->where('student_id', $studentId)
                    ->when($sessionId, fn ($q) => $q->where('session_id', $sessionId))
                    ->where('balance', '>', 0)
                    ->orderByDesc('term_id')
                    ->value('term_id');

                if ($unpaidTermId) {
                    $termId = $unpaidTermId;
                } else {
                    // Otherwise, find the most recent term with any fee records for this student
                    $anyTermId = DB::table('student_fees')
                        ->where('school_id', $schoolId)
                        ->where('student_id', $studentId)
                        ->when($sessionId, fn ($q) => $q->where('session_id', $sessionId))
                        ->orderByDesc('term_id')
                        ->value('term_id');

                    $termId = $anyTermId ?: $currentTerm?->id;
                }
            }
        }

        // Student basics
        $student = DB::table('users')
            ->where('id', $studentId)
            ->select('id', 'firstname', 'surname', 'reg_no', 'photo', 'school_id')
            ->first();

        if (!$student || (int)$student->school_id !== (int)$schoolId) {
            return response()->json(['message' => 'Student not found in your school context.'], 404);
        }

        // Fee rows: student_fees joined with fee_types
        $rows = DB::table('student_fees as sf')
            ->leftJoin('fee_types as ft', 'ft.id', '=', 'sf.fee_type_id')
            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', $studentId)
            ->when($sessionId, fn ($q) => $q->where('sf.session_id', $sessionId))
            ->when($termId, fn ($q) => $q->where('sf.term_id', $termId))
            ->orderBy('ft.name')
            ->select([
                'sf.id',
                'sf.fee_type_id',
                DB::raw('COALESCE(ft.name, "Fee") as fee_name'),
                'sf.total_amount',
                'sf.amount_paid',
                'sf.balance',
                'sf.status',
                'sf.created_at',
                'sf.updated_at',
            ])
            ->get();

        $total = (float) $rows->sum('total_amount');
        $paid = (float) $rows->sum('amount_paid');
        $balance = (float) $rows->sum('balance');

        // Overall ledger totals across ALL sessions/terms for this student
        $ledgerAgg = DB::table('student_fees')
            ->where('school_id', $schoolId)
            ->where('student_id', $studentId)
            ->selectRaw('
                COALESCE(SUM(total_amount),0) as ledger_total,
                COALESCE(SUM(amount_paid),0) as ledger_paid,
                COALESCE(SUM(balance),0) as ledger_balance
            ')
            ->first();

        // Available terms and sessions for filter selection
        $availableTerms = DB::table('terms')
            ->where('school_id', $schoolId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'status']);

        $availableSessions = DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->orderByDesc('is_current')
            ->orderByDesc('id')
            ->get(['id', 'name', 'is_current']);

        // Term/session names for UI header
        $term = null;
        if ($termId) {
            $term = DB::table('terms')->where('id', $termId)->select('id', 'name')->first();
        }

        $session = null;
        if ($sessionId) {
            $session = DB::table('academic_sessions')->where('id', $sessionId)->select('id', 'name')->first();
        }

        // Overall status (simple)
        $overallStatus =
            $balance <= 0 && $total > 0 ? 'paid' :
            ($paid > 0 ? 'partial' : 'unpaid');

        $schoolSetting = DB::table('school_settings')->where('id', $schoolId)->first();
        $onlinePaymentEnabled = (bool) ($schoolSetting?->online_payment_enabled ?? true);

        $policyService = app(\App\Services\SchoolFeeAccessPolicyService::class);
        $agg = $policyService->studentTermFeeAggregates(
            (int) $schoolId,
            (int) $studentId,
            $sessionId ? (int) $sessionId : null,
            $termId ? (int) $termId : null
        );
        $billTotal = $agg['total_amount'] > 0 ? $agg['total_amount'] : (float) $rows->sum('total_amount');
        $billPaid = $agg['total_amount'] > 0 ? $agg['amount_paid'] : (float) $rows->sum('amount_paid');
        $billBalance = $agg['total_amount'] > 0 ? $agg['balance'] : (float) $rows->sum('balance');

        $installmentPlan = $policyService->calculateInstallmentPlan(
            (int) $schoolId,
            $billTotal,
            $billPaid,
            $billBalance
        );
        $policy = $policyService->policyForSchool((int) $schoolId);

        $platformFeeService = app(\App\Services\PlatformFeeService::class);
        $firstRow = $rows->first();
        $alreadyPaidPlatform = false;
        if ($firstRow) {
            $studentFeeModel = \App\Models\StudentFee::find($firstRow->id);
            if ($studentFeeModel) {
                $alreadyPaidPlatform = $platformFeeService->hasPaidForFee($studentFeeModel);
            }
        }
        $activePlatformFee = $alreadyPaidPlatform ? 0.0 : (float) ($policy['platform_fee_amount'] ?? 500.0);

        return response()->json([
            'student' => $student,
            'school_id' => $schoolId,
            'school' => [
                'id' => (int) $schoolId,
                'name' => $schoolSetting?->school_name ?? $schoolSetting?->name ?? 'School',
                'code' => (string) $schoolId,
            ],
            'online_payment_enabled' => $onlinePaymentEnabled,
            'installment_plan' => $installmentPlan,
            'charge_policy' => [
                'bank_charge_bearer' => $policy['bank_charge_bearer'] ?? 'parent',
                'bank_charge_amount' => (float) ($policy['bank_charge_amount'] ?? 200.0),
                'platform_fee_bearer' => $policy['platform_fee_bearer'] ?? 'school',
                'platform_fee_amount' => $activePlatformFee,
                'active_gateway' => $policy['active_payment_gateway'] ?? 'monnify',
            ],
            'filters' => [
                'term' => $term,
                'session' => $session,
                'term_id' => $termId ? (int)$termId : null,
                'session_id' => $sessionId ? (int)$sessionId : null,
            ],
            'available_terms' => $availableTerms,
            'available_sessions' => $availableSessions,
            'summary' => [
                'total' => round($total, 2),
                'paid' => round($paid, 2),
                'balance' => round($balance, 2),
                'status' => $overallStatus,
                'ledger_total' => round((float)($ledgerAgg->ledger_total ?? $total), 2),
                'ledger_paid' => round((float)($ledgerAgg->ledger_paid ?? $paid), 2),
                'ledger_balance' => round((float)($ledgerAgg->ledger_balance ?? $balance), 2),
            ],
            'items' => $rows,
        ]);
    }

    /**
     * Parent: get active bank accounts for the child’s school.
     */
    public function bankAccounts(Request $request, $studentId)
    {
        $user = $request->user() ?: Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        $parentId = $user->id;

        $link = DB::table('parent_students')
            ->where('parent_id', $parentId)
            ->where('student_id', $studentId)
            ->first();

        if (!$link) {
            return response()->json(['message' => 'You are not authorized to view this student.'], 403);
        }

        $schoolId = $link->school_id;

        $schoolSetting = DB::table('school_settings')->where('id', $schoolId)->first();
        $onlinePaymentEnabled = (bool) ($schoolSetting?->online_payment_enabled ?? true);

        $items = DB::table('school_bank_accounts')
            ->where('school_id', $schoolId)
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->select('id','bank_name','bank_code','account_name','account_number','currency')
            ->get();

        return response()->json([
            'school_id' => $schoolId,
            'online_payment_enabled' => $onlinePaymentEnabled,
            'accounts' => $items,
        ]);
    }



   private function resolveStudentOrFail(string $regNo, int $schoolId)
    {
        $student = DB::table('users')
            ->where('school_id', $schoolId)
            ->where('reg_no', $regNo)
            ->select('id', 'reg_no', 'firstname', 'surname')
            ->first();

        if (!$student) {
            abort(response()->json(['message' => 'Student not found for this Reg No.'], 404));
        }

        return $student;
    }

    private function assertParentOwnsStudent(int $parentId, int $studentId)
    {
        $link = DB::table('parent_students')
            ->where('parent_id', $parentId)
            ->where('student_id', $studentId)
            ->first();

        if (!$link) {
            abort(response()->json(['message' => 'You are not authorized to view this student.'], 403));
        }
    }

    /**
     * GET /parent/payments/summary?reg_no=REG123
     * Totals + breakdown by term/session + fee type names.
     */
    public function summary(Request $request)
    {
        $request->validate([
            'reg_no' => 'required|string|max:50',
        ]);

        $user = Auth::user();
        $schoolId = (int) $user->school_id;
        $regNo = trim($request->reg_no);

        $student = $this->resolveStudentOrFail($regNo, $schoolId);

        $isParent = strtolower((string)($user->role ?? '')) === 'Parent';
        if ($isParent) {
            $this->assertParentOwnsStudent((int)$user->id, (int)$student->id);
        }

        // Totals from student_fees
        $totals = DB::table('student_fees')
            ->where('school_id', $schoolId)
            ->where('student_id', (int)$student->id)
            ->selectRaw('
                COALESCE(SUM(total_amount),0) as total_due,
                COALESCE(SUM(amount_paid),0) as total_paid_ledger,
                COALESCE(SUM(balance),0) as total_balance
            ')
            ->first();

        // Fee status breakdown
        $feeStatusBreakdown = DB::table('student_fees')
            ->where('school_id', $schoolId)
            ->where('student_id', (int)$student->id)
            ->selectRaw('
                COALESCE(status, "unknown") as status,
                COUNT(*) as count,
                COALESCE(SUM(total_amount),0) as due,
                COALESCE(SUM(amount_paid),0) as paid,
                COALESCE(SUM(balance),0) as bal
            ')
            ->groupBy('status')
            ->orderBy('status')
            ->get();

        /**
         * Breakdown by Session + Term (names)
         * academic_sessions.school_id is nullable in your schema,
         * so we allow (school_id = this school) OR NULL to match older shared data.
         */
        $bySessionTerm = DB::table('student_fees as sf')
            ->leftJoin('academic_sessions as s', function ($j) use ($schoolId) {
                $j->on('s.id', '=', 'sf.session_id')
                  ->where(function ($q) use ($schoolId) {
                      $q->where('s.school_id', '=', $schoolId)
                        ->orWhereNull('s.school_id');
                  });
            })
            ->leftJoin('terms as t', function ($j) use ($schoolId) {
                $j->on('t.id', '=', 'sf.term_id')
                  ->where('t.school_id', '=', $schoolId);
            })
            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', (int)$student->id)
            ->selectRaw("
                sf.session_id,
                COALESCE(s.name, CONCAT('Session #', sf.session_id)) as session_name,
                sf.term_id,
                COALESCE(t.name, CONCAT('Term #', sf.term_id)) as term_name,
                COALESCE(SUM(sf.total_amount),0) as due,
                COALESCE(SUM(sf.amount_paid),0) as paid,
                COALESCE(SUM(sf.balance),0) as bal,
                COUNT(*) as items
            ")
            ->groupBy('sf.session_id', 'session_name', 'sf.term_id', 'term_name')
            ->orderBy('sf.session_id', 'desc')
            ->orderBy('sf.term_id', 'desc')
            ->get();

        /**
         * Breakdown by Fee Type (names)
         * fee_types has: section_id, session_id, term_id, school_id (nullable)
         * We join primarily on sf.fee_type_id -> ft.id, but also keep tenant strict:
         * (ft.school_id = this school) OR ft.school_id IS NULL
         */
        $byFeeType = DB::table('student_fees as sf')
            ->leftJoin('fee_types as ft', function ($j) use ($schoolId) {
                $j->on('ft.id', '=', 'sf.fee_type_id')
                  ->where(function ($q) use ($schoolId) {
                      $q->where('ft.school_id', '=', $schoolId)
                        ->orWhereNull('ft.school_id');
                  });
            })
            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', (int)$student->id)
            ->selectRaw("
                sf.fee_type_id,
                COALESCE(ft.name, CONCAT('Fee Type #', sf.fee_type_id)) as fee_type_name,
                COALESCE(SUM(sf.total_amount),0) as due,
                COALESCE(SUM(sf.amount_paid),0) as paid,
                COALESCE(SUM(sf.balance),0) as bal,
                COUNT(*) as items
            ")
            ->groupBy('sf.fee_type_id', 'fee_type_name')
            ->orderBy('sf.fee_type_id', 'asc')
            ->get();

        return response()->json([
            'student' => [
                'id' => (int)$student->id,
                'reg_no' => $student->reg_no,
                'name' => trim(($student->firstname ?? '').' '.($student->surname ?? '')),
            ],
            'totals' => [
                'total_due' => (float)($totals->total_due ?? 0),
                'total_paid' => (float)($totals->total_paid_ledger ?? 0),
                'total_balance' => (float)($totals->total_balance ?? 0),
            ],
            'breakdown' => [
                'by_fee_status' => $feeStatusBreakdown,
                'by_session_term' => $bySessionTerm,
                'by_fee_type' => $byFeeType,
            ],
        ]);
    }

    /**
     * GET /parent/payments/history?reg_no=REG123&term_id=&session_id=&fee_status=
     * Paginated payment history with session/term/fee-type names.
     */
    public function history(Request $request)
    {
        $request->validate([
            'reg_no' => 'required|string|max:50',
            'term_id' => 'nullable|integer',
            'session_id' => 'nullable|integer',
            'fee_status' => 'nullable|string|max:255',
        ]);

        $user = Auth::user();
        $schoolId = (int) $user->school_id;
        $regNo = trim($request->reg_no);

        $student = $this->resolveStudentOrFail($regNo, $schoolId);

        $isParent = strtolower((string)($user->role ?? '')) === 'parent';
        if ($isParent) {
            $this->assertParentOwnsStudent((int)$user->id, (int)$student->id);
        }

        $termId = $request->term_id;
        $sessionId = $request->session_id;
        $feeStatus = $request->fee_status;

        $q = DB::table('payments as p')
            ->join('student_fees as sf', 'sf.id', '=', 'p.student_fee_id')

            ->leftJoin('academic_sessions as s', function ($j) use ($schoolId) {
                $j->on('s.id', '=', 'sf.session_id')
                  ->where(function ($q) use ($schoolId) {
                      $q->where('s.school_id', '=', $schoolId)
                        ->orWhereNull('s.school_id');
                  });
            })
            ->leftJoin('terms as t', function ($j) use ($schoolId) {
                $j->on('t.id', '=', 'sf.term_id')
                  ->where('t.school_id', '=', $schoolId);
            })
            ->leftJoin('fee_types as ft', function ($j) use ($schoolId) {
                $j->on('ft.id', '=', 'sf.fee_type_id')
                  ->where(function ($q) use ($schoolId) {
                      $q->where('ft.school_id', '=', $schoolId)
                        ->orWhereNull('ft.school_id');
                  });
            })

            ->where('sf.school_id', $schoolId)
            ->where('sf.student_id', (int)$student->id)
            ->select([
                'p.id',
                'p.student_fee_id',
                'p.amount',
                'p.payment_method',
                'p.reference',
                'p.received_by',
                'p.created_at',
                'p.updated_at',

                'sf.section_id',
                'sf.fee_type_id',
                DB::raw("COALESCE(ft.name, CONCAT('Fee Type #', sf.fee_type_id)) as fee_type_name"),

                'sf.term_id',
                DB::raw("COALESCE(t.name, CONCAT('Term #', sf.term_id)) as term_name"),

                'sf.session_id',
                DB::raw("COALESCE(s.name, CONCAT('Session #', sf.session_id)) as session_name"),

                'sf.total_amount',
                'sf.amount_paid',
                'sf.balance',
                'sf.status as fee_status',
            ])
            ->orderByDesc('p.id');

        if ($termId) $q->where('sf.term_id', (int)$termId);
        if ($sessionId) $q->where('sf.session_id', (int)$sessionId);
        if ($feeStatus) $q->where('sf.status', $feeStatus);

        $rows = $q->paginate(25);

        return response()->json([
            'student' => [
                'id' => (int)$student->id,
                'reg_no' => $student->reg_no,
                'name' => trim(($student->firstname ?? '').' '.($student->surname ?? '')),
            ],
            'payments' => $rows,
        ]);
    }

    public function downloadPaymentReceipt(Request $request, string $reference)
    {
        $user = Auth::user();
        $schoolId = (int) $user->school_id;

        $payment = Payment::with([
            'studentFee.student.level',
            'studentFee.student.section',
            'studentFee.feeType',
            'studentFee.session',
            'studentFee.term'
        ])
            ->where('school_id', $schoolId)
            ->where('reference', $reference)
            ->firstOrFail();

        $student = $payment->studentFee?->student;
        if (! $student) {
            abort(404, 'Student fee record not found.');
        }

        $isParent = strtolower((string) ($user->role ?? '')) === 'parent';
        if ($isParent) {
            $this->assertParentOwnsStudent((int) $user->id, (int) $student->id);
        }

        $school = SchoolSetting::find($schoolId);
        $logoBase64 = $this->schoolLogoDataUri($school?->logo);

        $items = [
            [
                'name' => $payment->studentFee?->feeType?->name ?? 'School Fee',
                'session' => $payment->studentFee?->session?->name ?? '',
                'term' => $payment->studentFee?->term?->name ?? '',
                'amount' => (float) $payment->amount,
            ]
        ];

        $remainingBalance = StudentFee::where('school_id', $schoolId)
            ->where('student_id', $student->id)
            ->sum('balance');

        $payload = [
            'school' => $school,
            'student' => $student,
            'reference' => $payment->reference,
            'receipt_no' => 'REC-' . strtoupper(substr(md5($payment->reference), 0, 8)),
            'paid_at' => $payment->created_at ?? now(),
            'payer_name' => $payment->email ?? $user->name,
            'payer_email' => $payment->email ?? $user->email,
            'amount' => (float) $payment->amount,
            'remaining_balance' => (float) $remainingBalance,
            'items' => $items,
            'logoBase64' => $logoBase64,
        ];

        $filename = 'receipt-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($payment->reference)) . '.pdf';

        $response = Pdf::loadView('pdf.fee-payment-receipt', $payload)
            ->setPaper('a4', 'portrait')
            ->download($filename);

        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    private function schoolLogoDataUri(?string $logo): ?string
    {
        if (! $logo) {
            return null;
        }

        $relativePath = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $logo), DIRECTORY_SEPARATOR);
        $path = public_path($relativePath);
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $mime = mime_content_type($path) ?: 'image/png';
        return 'data:'.$mime.';base64,'.base64_encode(file_get_contents($path));
    }

    /**
     * Parent submits offline bank transfer payment proof for Bursar verification.
     */
    public function submitOfflinePaymentProof(Request $request)
    {
        $user = $request->user() ?: Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'student_id' => 'required|integer',
            'amount' => 'required|numeric|min:100',
            'payment_date' => 'nullable|date',
            'payment_time' => 'nullable|string|max:40',
            'installment_label' => 'nullable|string|max:100',
            'reference' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:100',
            'account_number' => 'nullable|string|max:50',
            'payer_name' => 'nullable|string|max:150',
            'payer_phone' => 'nullable|string|max:50',
            'proof_image' => 'nullable|string',
            'notes' => 'nullable|string|max:1000',
            'term_id' => 'nullable|integer',
            'session_id' => 'nullable|integer',
        ]);

        $studentId = (int) $validated['student_id'];
        $parentId = (int) $user->id;

        // Verify parent is linked to this student
        if (strtolower((string) $user->role) === 'parent') {
            $isLinked = DB::table('parent_students')
                ->where('parent_id', $parentId)
                ->where('student_id', $studentId)
                ->exists();
            if (!$isLinked) {
                return response()->json(['message' => 'Student not linked to your parent account.'], 403);
            }
        }

        $student = DB::table('users')->where('id', $studentId)->first();
        if (!$student) {
            return response()->json(['message' => 'Student not found.'], 404);
        }

        $schoolId = (int) ($student->school_id ?: $user->school_id);
        $amount = round((float) $validated['amount'], 2);

        // Fetch current active / outstanding fees for this student
        $outstandingFees = StudentFee::where('school_id', $schoolId)
            ->where('student_id', $studentId)
            ->where('balance', '>', 0)
            ->get();

        $totalBalance = (float) $outstandingFees->sum('balance');
        if ($totalBalance <= 0) {
            return response()->json(['message' => 'This student has no outstanding fee balance to pay.'], 422);
        }

        if ($amount > $totalBalance) {
            return response()->json([
                'message' => "Payment amount of ₦" . number_format($amount, 2) . " exceeds total outstanding balance of ₦" . number_format($totalBalance, 2) . ".",
            ], 422);
        }

        // Enforce installment policy against the target term's complete bill
        $policyService = app(\App\Services\SchoolFeeAccessPolicyService::class);
        $agg = $policyService->studentTermFeeAggregates(
            $schoolId,
            $studentId,
            !empty($validated['session_id']) ? (int) $validated['session_id'] : null,
            !empty($validated['term_id']) ? (int) $validated['term_id'] : null
        );
        $billTotal = $agg['total_amount'] > 0 ? $agg['total_amount'] : (float) $outstandingFees->sum('total_amount');
        $billPaid = $agg['total_amount'] > 0 ? $agg['amount_paid'] : (float) $outstandingFees->sum('amount_paid');
        $billBalance = $agg['total_amount'] > 0 ? $agg['balance'] : $totalBalance;

        $violation = $policyService->assertInstallmentPaymentAllowed(
            $schoolId,
            $billTotal,
            $billPaid,
            $billBalance,
            $amount
        );
        if ($violation) {
            return response()->json($violation, 422);
        }

        // Handle receipt/proof image upload or base64 storage
        $storedImagePath = null;
        if (!empty($validated['proof_image'])) {
            $imageData = $validated['proof_image'];
            if (str_starts_with($imageData, 'data:image')) {
                // Base64 image
                $parts = explode(',', $imageData);
                $decoded = base64_decode(end($parts));
                if ($decoded) {
                    $ext = 'jpg';
                    if (str_contains($parts[0], 'png')) $ext = 'png';
                    elseif (str_contains($parts[0], 'webp')) $ext = 'webp';
                    
                    $filename = 'proof_' . $studentId . '_' . time() . '_' . Str::random(6) . '.' . $ext;
                    $dir = public_path('uploads/payment_proofs');
                    if (!file_exists($dir)) {
                        mkdir($dir, 0755, true);
                    }
                    file_put_contents($dir . '/' . $filename, $decoded);
                    $storedImagePath = 'uploads/payment_proofs/' . $filename;
                }
            } else {
                $storedImagePath = $imageData;
            }
        }

        $payerName = !empty($validated['payer_name'])
            ? trim($validated['payer_name'])
            : trim(($user->firstname ?? '') . ' ' . ($user->surname ?? ''));
        $paymentDate = !empty($validated['payment_date'])
            ? $validated['payment_date']
            : now()->toDateString();
        $paymentTime = !empty($validated['payment_time'])
            ? trim($validated['payment_time'])
            : now()->format('H:i');

        $proof = OfflinePaymentProof::create([
            'school_id' => $schoolId,
            'parent_id' => $parentId,
            'student_id' => $studentId,
            'amount' => $amount,
            'installment_label' => $validated['installment_label'] ?? null,
            'payment_date' => $paymentDate,
            'payment_time' => $paymentTime,
            'reference' => $validated['reference'] ?? null,
            'bank_name' => $validated['bank_name'] ?? null,
            'account_number' => $validated['account_number'] ?? null,
            'payer_name' => $payerName,
            'payer_phone' => $validated['payer_phone'] ?? $user->phone,
            'proof_image' => $storedImagePath,
            'notes' => $validated['notes'] ?? null,
            'term_id' => $validated['term_id'] ?? null,
            'session_id' => $validated['session_id'] ?? null,
            'status' => 'pending',
        ]);

        // Also sync to PaymentReceipt so Bursar/Admin Receipt Review queue sees mobile offline submissions
        try {
            \App\Models\PaymentReceipt::create([
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'payment_method' => 'cash',
                'amount' => $amount,
                'payer_name' => $payerName,
                'payment_date' => $paymentDate,
                'payment_time' => $paymentTime,
                'reference' => $validated['reference'] ?? null,
                'offline_proof_id' => $proof->id,
                'receipt_path' => json_encode($storedImagePath ? [$storedImagePath] : []),
                'status' => 'pending',
                'notes' => $validated['notes'] ?? null,
            ]);
        } catch (\Throwable $e) {
            // Non-blocking fallback
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment evidence submitted successfully. Your payment is currently Pending Verification by the School Bursar. Your balance will be updated once confirmed.',
            'proof' => $proof,
        ], 201);
    }

    /**
     * Parent retrieves history of offline payment submissions.
     */
    public function getOfflinePaymentProofs(Request $request, $studentId)
    {
        $user = $request->user() ?: Auth::user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $studentId = (int) $studentId;
        $proofs = OfflinePaymentProof::with(['verifier:id,firstname,surname'])
            ->where('student_id', $studentId)
            ->orderByDesc('id')
            ->get()
            ->map(function ($p) {
                return [
                    'id' => $p->id,
                    'amount' => (float) $p->amount,
                    'installment_label' => $p->installment_label,
                    'payment_date' => $p->payment_date ? $p->payment_date->format('Y-m-d') : null,
                    'payment_time' => $p->payment_time,
                    'reference' => $p->reference,
                    'bank_name' => $p->bank_name,
                    'account_number' => $p->account_number,
                    'payer_name' => $p->payer_name,
                    'proof_image_url' => $p->proof_image ? (str_starts_with($p->proof_image, 'http') ? $p->proof_image : url($p->proof_image)) : null,
                    'status' => $p->status,
                    'rejection_reason' => $p->rejection_reason,
                    'verified_at' => $p->verified_at ? $p->verified_at->toIso8601String() : null,
                    'verifier_name' => $p->verifier ? trim($p->verifier->firstname . ' ' . $p->verifier->surname) : null,
                    'created_at' => $p->created_at ? $p->created_at->toIso8601String() : null,
                ];
            });

        return response()->json([
            'success' => true,
            'proofs' => $proofs,
        ]);
    }
}