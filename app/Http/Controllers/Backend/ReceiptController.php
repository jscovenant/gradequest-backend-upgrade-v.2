<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Models\PaymentGateway;
use Illuminate\Support\Facades\Storage;
use App\Notifications\SystemNotification;
use Illuminate\Support\Facades\DB;

class ReceiptController extends Controller
{
 
   

public function uploadReceipts(Request $request)
{
    $request->validate([
        'reg_no' => 'required|string|max:50',
        'payment_method' => 'required|in:online,cash',
        'payer_name' => 'nullable|string|max:150',
        'payment_date' => 'nullable|date',
        'payment_time' => 'nullable|string|max:40',
        'reference' => 'nullable|string|max:100',
        'term_id' => 'nullable|exists:terms,id',
        'session_id' => 'nullable|exists:academic_sessions,id',
        'amount' => 'nullable|numeric',
        'receipts.*' => 'required|file|mimes:jpg,jpeg,png,pdf|max:5120',
    ]);

    $user = Auth::user();
    $schoolId = $user->school_id;
    $regNo = trim($request->reg_no);

    // ✅ Resolve student_id by reg_no + school
    $student = DB::table('users')
        ->where('school_id', $schoolId)
        ->where('reg_no', $regNo)
        ->select('id')
        ->first();

    if (!$student) {
        return response()->json(['message' => 'Student not found for this Reg No.'], 404);
    }

    $destinationPath = public_path('uploads/receipts');
    if (!file_exists($destinationPath)) {
        mkdir($destinationPath, 0775, true);
    }

    $uploadedPaths = [];
    if ($request->hasFile('receipts')) {
        foreach ($request->file('receipts') as $file) {
            $fileName = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $file->move($destinationPath, $fileName);
            $uploadedPaths[] = 'uploads/receipts/' . $fileName;
        }
    }

    $payerName = !empty($request->payer_name)
        ? trim((string) $request->payer_name)
        : trim(($user->firstname ?? '') . ' ' . ($user->surname ?? ''));
    $paymentDate = !empty($request->payment_date)
        ? $request->payment_date
        : now()->toDateString();
    $paymentTime = !empty($request->payment_time)
        ? trim((string) $request->payment_time)
        : now()->format('H:i');
    $amount = $request->amount !== null && $request->amount !== '' ? round((float) $request->amount, 2) : null;
    $reference = $request->reference ? trim((string) $request->reference) : null;

    if ($amount !== null && $amount > 0) {
        $policyService = app(\App\Services\SchoolFeeAccessPolicyService::class);
        $agg = $policyService->studentTermFeeAggregates(
            (int) $schoolId,
            (int) $student->id,
            $request->session_id ? (int) $request->session_id : null,
            $request->term_id ? (int) $request->term_id : null
        );
        if ($agg['balance'] > 0) {
            $violation = $policyService->assertInstallmentPaymentAllowed(
                (int) $schoolId,
                $agg['total_amount'],
                $agg['amount_paid'],
                $agg['balance'],
                $amount
            );
            if ($violation) {
                return response()->json($violation, 422);
            }
        }
    }

    $offlineProofId = null;
    try {
        $proof = \App\Models\OfflinePaymentProof::create([
            'school_id' => (int) $schoolId,
            'parent_id' => (int) $user->id,
            'student_id' => (int) $student->id,
            'amount' => $amount ?? 0,
            'payment_date' => $paymentDate,
            'payment_time' => $paymentTime,
            'reference' => $reference,
            'payer_name' => $payerName,
            'payer_phone' => $user->phone ?? null,
            'proof_image' => $uploadedPaths[0] ?? null,
            'term_id' => $request->term_id ?? null,
            'session_id' => $request->session_id ?? null,
            'status' => 'pending',
        ]);
        $offlineProofId = $proof->id;
    } catch (\Throwable $e) {
        // Non-blocking fallback
    }

    $receipt = PaymentReceipt::create([
        'student_id' => (int)$student->id,
        'school_id' => $schoolId,
        'payment_method' => $request->payment_method,
        'amount' => $amount,
        'payer_name' => $payerName,
        'payment_date' => $paymentDate,
        'payment_time' => $paymentTime,
        'reference' => $reference,
        'offline_proof_id' => $offlineProofId,
        'receipt_path' => json_encode($uploadedPaths),
        'status' => 'pending',
    ]);

    return response()->json([
        'message' => 'Receipts uploaded successfully',
        'data' => [
            'id' => $receipt->id,
            'payer_name' => $receipt->payer_name,
            'payment_date' => $receipt->payment_date,
            'payment_time' => $receipt->payment_time,
            'amount' => $receipt->amount,
            'reference' => $receipt->reference,
            'files' => array_map(fn($p) => asset($p), $uploadedPaths),
            'status' => $receipt->status,
        ],
    ]);
}

    /**
     * List receipts for a student (Parent view or Student view).
     * Query: ?student_id=744
     */


public function myReceipts(Request $request)
{
    $request->validate([
        'reg_no' => 'required|string|max:50',
    ]);

    $user = Auth::user();
    $schoolId = $user->school_id;
    $regNo = trim($request->reg_no);

    // ✅ Resolve student by reg_no within this school
    $student = DB::table('users')
        ->where('school_id', $schoolId)
        ->where('reg_no', $regNo)
        ->select('id', 'reg_no', 'firstname', 'surname')
        ->first();

    if (!$student) {
        return response()->json(['message' => 'Student not found for this Reg No.'], 404);
    }

    $studentId = (int) $student->id;

    // ✅ Parent ownership check (fixed)
    $isParent = strtolower((string)($user->role ?? '')) === 'parent';
    if ($isParent) {
        $link = DB::table('parent_students')
            ->where('parent_id', $user->id)
            ->where('student_id', $studentId)
            ->first();

        if (!$link) {
            return response()->json(['message' => 'You are not authorized to view this student.'], 403);
        }

        if (isset($link->school_id) && (int) $link->school_id !== (int) $schoolId) {
            return response()->json(['message' => 'Invalid school context.'], 403);
        }
    }

    $rows = PaymentReceipt::where('school_id', $schoolId)
        ->where('student_id', $studentId)
        ->latest()
        ->get()
        ->map(function ($r) {
            $paths = [];
            try {
                $decoded = json_decode($r->receipt_path ?? '[]', true);
                if (is_array($decoded)) $paths = $decoded;
            } catch (\Throwable $e) {}

            return [
                'id' => $r->id,
                'student_id' => $r->student_id,
                'school_id' => $r->school_id,
                'payment_method' => $r->payment_method,
                'amount' => $r->amount !== null ? (float) $r->amount : null,
                'payer_name' => $r->payer_name,
                'payment_date' => $r->payment_date,
                'payment_time' => $r->payment_time,
                'reference' => $r->reference,
                'notes' => $r->notes,
                'status' => $r->status,
                'files' => array_map(fn($p) => asset($p), $paths),
                'created_at' => $r->created_at,
                'updated_at' => $r->updated_at,
            ];
        });

    return response()->json([
        'reg_no' => $student->reg_no,
        'student' => [
            'id' => $studentId,
            'reg_no' => $student->reg_no,
            'name' => trim(($student->firstname ?? '').' '.($student->surname ?? '')),
        ],
        'receipts' => $rows,
    ]);
}







    // Optional: admin endpoints to list/approve/reject receipts
  public function listReceipts(Request $request)
{
    $schoolId = Auth::user()->school_id;

    // Ensure any OfflinePaymentProof records without a PaymentReceipt row are synced so Bursar sees all submissions
    try {
        $existingProofIds = PaymentReceipt::where('school_id', $schoolId)
            ->whereNotNull('offline_proof_id')
            ->pluck('offline_proof_id')
            ->all();

        $unsyncedProofs = \App\Models\OfflinePaymentProof::where('school_id', $schoolId)
            ->when(!empty($existingProofIds), fn($q) => $q->whereNotIn('id', $existingProofIds))
            ->get();

        foreach ($unsyncedProofs as $p) {
            PaymentReceipt::create([
                'student_id' => (int) $p->student_id,
                'school_id' => (int) $schoolId,
                'payment_method' => 'cash',
                'amount' => $p->amount,
                'payer_name' => $p->payer_name,
                'payment_date' => $p->payment_date ? $p->payment_date->format('Y-m-d') : null,
                'payment_time' => $p->payment_time,
                'reference' => $p->reference,
                'offline_proof_id' => $p->id,
                'receipt_path' => json_encode($p->proof_image ? [$p->proof_image] : []),
                'status' => $p->status ?: 'pending',
                'notes' => $p->rejection_reason ?: $p->notes,
            ]);
        }
    } catch (\Throwable $e) {}

    $receipts = PaymentReceipt::where('school_id', $schoolId)
        ->with('student')
        ->orderBy('created_at', 'desc')
        ->get()
        ->map(function ($r) {
            return [
                'payment_id' => $r->id,
                'student' => $r->student,
                'payment_method' => $r->payment_method,
                'amount' => $r->amount !== null ? (float) $r->amount : null,
                'payer_name' => $r->payer_name,
                'payment_date' => $r->payment_date,
                'payment_time' => $r->payment_time,
                'reference' => $r->reference,
                'notes' => $r->notes,
                'status' => $r->status,
                'receipts' => json_decode($r->receipt_path, true) ?: [],
                'created_at' => $r->created_at,
            ];
        });

    return response()->json($receipts);
}




public function updateStatus(Request $request, $id)
{
    $request->validate([
        'status' => 'required|in:pending,approved,rejected',
        'notes' => 'nullable|string'
    ]);

    $receipt = PaymentReceipt::with('student')->findOrFail($id);
    $student = $receipt->student;

    // Update receipt
    $receipt->status = $request->status;
    $receipt->notes = $request->notes;
    $receipt->save();

    // Sync with OfflinePaymentProof and credit student fee ledger if approved
    try {
        $proof = !empty($receipt->offline_proof_id)
            ? \App\Models\OfflinePaymentProof::find($receipt->offline_proof_id)
            : null;

        if ($request->status === 'approved') {
            $amountToPay = round((float) ($receipt->amount ?: ($proof->amount ?? 0)), 2);
            $alreadyCredited = $proof && !empty($proof->payment_id);

            if ($amountToPay > 0 && !$alreadyCredited && $student) {
                DB::transaction(function () use ($receipt, $proof, $student, $amountToPay) {
                    $schoolId = (int) $receipt->school_id;
                    $studentId = (int) $student->id;

                    $outstandingFees = \App\Models\StudentFee::where('school_id', $schoolId)
                        ->where('student_id', $studentId)
                        ->where('balance', '>', 0)
                        ->orderBy('created_at', 'asc')
                        ->lockForUpdate()
                        ->get();

                    if ($outstandingFees->isNotEmpty()) {
                        $firstFee = $outstandingFees->first();
                        $receiptNo = 'RCP-' . $schoolId . '-' . strtoupper(\Illuminate\Support\Str::random(8));
                        $qrToken = bin2hex(random_bytes(16));
                        $reference = $receipt->reference ?: ($proof->reference ?? ('OFF-' . strtoupper(\Illuminate\Support\Str::random(10))));

                        $paymentRecord = \App\Models\Payment::create([
                            'student_fee_id' => $firstFee->id,
                            'school_id' => $schoolId,
                            'amount' => $amountToPay,
                            'current_paid' => $amountToPay,
                            'arrears_paid' => 0.00,
                            'platform_fee' => 0,
                            'payment_method' => 'Bank Transfer',
                            'status' => 'success',
                            'reference' => $reference,
                            'receipt_number' => $receiptNo,
                            'qr_code_token' => $qrToken,
                            'payer_name' => $receipt->payer_name ?: ($proof->payer_name ?? null),
                            'payer_phone' => $proof->payer_phone ?? null,
                            'paid_by' => $proof->parent_id ?? null,
                            'received_by' => Auth::id(),
                            'meta' => json_encode([
                                'source' => 'offline_bank_transfer_receipt',
                                'receipt_id' => $receipt->id,
                                'proof_id' => $proof->id ?? null,
                                'payment_date' => $receipt->payment_date,
                                'payment_time' => $receipt->payment_time,
                                'verified_by' => Auth::id(),
                                'verified_at' => now()->toIso8601String(),
                            ]),
                        ]);

                        $remaining = $amountToPay;
                        foreach ($outstandingFees as $fee) {
                            if ($remaining <= 0) break;
                            $feeBal = (float) $fee->balance;
                            $alloc = min($remaining, $feeBal);
                            $fee->amount_paid = (float) $fee->amount_paid + $alloc;
                            $fee->balance = max(0, $feeBal - $alloc);
                            $fee->status = $fee->balance <= 0 ? 'paid' : 'partial';
                            $fee->save();
                            $remaining -= $alloc;
                        }

                        if ($proof) {
                            $proof->update([
                                'status' => 'approved',
                                'verified_by' => Auth::id(),
                                'verified_at' => now(),
                                'payment_id' => $paymentRecord->id,
                            ]);
                        }
                    }
                });
            } elseif ($proof) {
                $proof->update([
                    'status' => 'approved',
                    'verified_by' => Auth::id(),
                    'verified_at' => now(),
                ]);
            }
        } elseif ($proof) {
            $proof->update([
                'status' => $request->status,
                'rejection_reason' => $request->status === 'rejected' ? $request->notes : $proof->rejection_reason,
                'verified_by' => Auth::id(),
                'verified_at' => now(),
            ]);
        }
    } catch (\Throwable $e) {}

    // Get parent from parent_students table
    $parent = $student->parentAccount();

    if ($parent) {
        // Notification message depending on status
        $statusMessage = match ($request->status) {
            'approved' => "Your child's payment receipt has been approved.",
            'rejected' => "Your child's payment receipt was rejected. Please re-upload.",
            default => "Your child's payment receipt status was updated."
        };

        // Optional: link to where parent can view receipt
        // $actionUrl = url('/parent/receipts/' . $receipt->id);

        // Send notification
        $parent->notify(new SystemNotification(
            $statusMessage,
            $request->status,
            // $actionUrl
        ));
    }

    return response()->json([
        'message' => 'Payment receipt status updated successfully',
        'data' => [
            'payment_id' => $receipt->id,
            'student' => $student,
            'payment_method' => $receipt->payment_method,
            'status' => $receipt->status,
            'receipts' => json_decode($receipt->receipt_path, true) ?: [],
            'notes' => $receipt->notes,
        ]
    ]);
}





}
