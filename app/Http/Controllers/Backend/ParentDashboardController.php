<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\ResultTemplateSetting;
use App\Models\SchoolSetting;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ParentDashboardController extends Controller
{
    public function dashboard(Request $request)
    {
        $parent = Auth::user();

        if (!$parent || strtolower((string)$parent->role) !== 'parent') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schoolId = (int) $parent->school_id;
        $parentId = (int) $parent->id;

        // =========================
        // Children list (parent_students -> users)
        // parent_students has: parent_id, student_id, school_id
        // users has: firstname, surname, reg_no, level_id, photo...
        // =========================
        $children = DB::table('parent_students as ps')
            ->join('users as u', 'u.id', '=', 'ps.student_id')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'u.level_id')
            ->where('ps.parent_id', $parentId)
            ->where('u.school_id', $schoolId)
            ->whereRaw('LOWER(u.role) = ?', ['student'])
            ->where(function ($query) use ($schoolId) {
                $query->where('ps.school_id', $schoolId)
                    ->orWhereNull('ps.school_id');
            })
            ->select([
                'u.id',
                'u.firstname',
                'u.surname',
                'u.reg_no',
                'u.photo',
                'u.level_id',
                'sc.name as class_name',
            ])
            ->orderBy('u.surname')
            ->get();

        $childIds = $children->pluck('id')->map(fn ($v) => (int)$v)->values()->all();

        if (count($childIds) === 0) {
            return response()->json([
                'parent' => [
                    'id' => $parentId,
                    'name' => trim(($parent->surname ?? '') . ' ' . ($parent->firstname ?? '')),
                    'email' => $parent->email,
                ],
                'stats' => [
                    'children' => 0,
                    'total_fees' => 0,
                    'total_paid' => 0,
                    'total_balance' => 0,
                    'unread_notifications' => 0,
                ],
                'children' => [],
                'charts' => [
                    'fee_balance_by_child' => [
                        'labels' => [],
                        'data' => [],
                    ],
                    'attendance_weekly' => [
                        'labels' => ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'],
                        'data' => [0,0,0,0,0,0,0],
                    ],
                ],
                'recent_notifications' => [],
                'message' => 'No children assigned to this parent yet.',
            ]);
        }

        // =========================
        // FEES aggregates (student_fees)
        // student_fees: student_id, total_amount, amount_paid, balance
        // =========================
        $feeAgg = DB::table('student_fees')
            ->whereIn('student_id', $childIds)
            ->selectRaw("
                COALESCE(SUM(total_amount),0) as total_fees,
                COALESCE(SUM(amount_paid),0) as total_paid,
                COALESCE(SUM(balance),0) as total_balance
            ")
            ->first();

        // Fee balance per child (chart)
        $feeByChild = DB::table('student_fees as sf')
            ->join('users as u', 'u.id', '=', 'sf.student_id')
            ->whereIn('sf.student_id', $childIds)
            ->groupBy('sf.student_id', 'u.firstname', 'u.surname')
            ->selectRaw("
                sf.student_id,
                CONCAT(u.surname,' ',u.firstname) as child_name,
                COALESCE(SUM(sf.balance),0) as balance
            ")
            ->orderBy('child_name')
            ->get();

        $feeLabels = $feeByChild->pluck('child_name')->values()->all();
        $feeData   = $feeByChild->pluck('balance')->map(fn($v)=> (float)$v)->values()->all();

        // =========================
        // Attendance weekly for a selected child (first child)
        // attendances table: student_id, school_id, date, status(enum)
        // =========================
        $selectedChildId = (int)($request->query('child_id') ?? $childIds[0]);

        if (!in_array($selectedChildId, $childIds, true)) {
            $selectedChildId = $childIds[0];
        }

        $weeklyRows = DB::table('attendances')
            ->where('school_id', $schoolId)
            ->where('student_id', $selectedChildId)
            ->where('date', '>=', now()->subDays(6)->toDateString())
            ->selectRaw("DAYNAME(date) as day_name, SUM(status IN ('present','late')) as present_like")
            ->groupBy('day_name')
            ->get();

        $dayOrder = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
        $weeklyMap = [];
        foreach ($weeklyRows as $r) {
            $weeklyMap[$r->day_name] = (int)$r->present_like;
        }

        $weeklyLabels = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];
        $weeklyData = [];
        foreach ($dayOrder as $dn) {
            $weeklyData[] = $weeklyMap[$dn] ?? 0;
        }

        // =========================
        // Per-child quick summary:
        // - attendance rate (all-time or last 30 days)
        // - fee balance
        // - results count
        // =========================
        $attendance30 = DB::table('attendances')
            ->where('school_id', $schoolId)
            ->whereIn('student_id', $childIds)
            ->where('date', '>=', now()->subDays(30)->toDateString())
            ->groupBy('student_id')
            ->selectRaw("
                student_id,
                SUM(status = 'present') as present_days,
                SUM(status = 'absent') as absent_days,
                SUM(status = 'late') as late_days,
                SUM(status = 'excused') as excused_days
            ")
            ->get()
            ->keyBy('student_id');

        $balanceMap = DB::table('student_fees')
            ->whereIn('student_id', $childIds)
            ->groupBy('student_id')
            ->selectRaw("
                student_id,
                COALESCE(SUM(total_amount),0) as total_fees,
                COALESCE(SUM(amount_paid),0) as total_paid,
                COALESCE(SUM(balance),0) as balance
            ")
            ->get()
            ->keyBy('student_id');

        // results count: student_results_v2.user_id links to users.id
        $resultsMap = DB::table('student_results_v2')
            ->whereIn('user_id', $childIds)
            ->groupBy('user_id')
            ->selectRaw("user_id, COUNT(*) as results_count")
            ->get()
            ->keyBy('user_id');

        $childrenOut = $children->map(function ($c) use ($attendance30, $balanceMap, $resultsMap, $schoolId) {
            $sid = (int)$c->id;

            $att = $attendance30->get($sid);
            $p = (int)($att->present_days ?? 0);
            $a = (int)($att->absent_days ?? 0);
            $l = (int)($att->late_days ?? 0);
            $e = (int)($att->excused_days ?? 0);

            $total = $p + $a + $l + $e;
            $effectivePresent = $p + $l; // treat late as present
            $rate = $total > 0 ? round(($effectivePresent / $total) * 100, 1) : 0;

            $feeInfo   = $balanceMap->get($sid);
            $bal       = (float)($feeInfo->balance ?? 0);
            $feeBilled = (float)($feeInfo->total_fees ?? $bal);
            $feePaid   = (float)($feeInfo->total_paid ?? 0);
            $rc        = (int)($resultsMap->get($sid)->results_count ?? 0);

            $photo = $c->photo;
            $photoUrl = $photo
                ? (str_starts_with($photo, 'http') ? $photo : url('uploads/users/' . ltrim($photo, '/')))
                : null;

            return [
                'id' => $sid,
                'name' => trim(($c->surname ?? '') . ' ' . ($c->firstname ?? '')),
                'reg_no' => $c->reg_no,
                'photo' => $photoUrl,
                'class' => $c->class_name,
                'attendance_rate_30d' => $rate,
                'fee_billed' => $feeBilled,
                'fee_paid' => $feePaid,
                'fee_balance' => $bal,
                'results_count' => $rc,
                'school_id' => $schoolId,
            ];
        })->values();

        // =========================
        // Parent notifications
        // notifications: notifiable_id
        // =========================
        $unreadCount = DB::table('notifications')
            ->where('notifiable_id', $parentId)
            ->whereNull('read_at')
            ->count();

        $recentNotifications = DB::table('notifications')
            ->where('notifiable_id', $parentId)
            ->latest('created_at')
            ->limit(8)
            ->get(['id', 'type', 'data', 'read_at', 'created_at']);

        $schoolName = DB::table('school_settings')->where('id', $schoolId)->value('school_name') ?? 'School';

        return response()->json([
            'parent' => [
                'id' => $parentId,
                'name' => trim(($parent->surname ?? '') . ' ' . ($parent->firstname ?? '')),
                'email' => $parent->email,
                'phone' => $parent->phone ?? null,
            ],
            'school' => [
                'id' => (int) $schoolId,
                'name' => $schoolName,
                'code' => (string) $schoolId,
            ],
            'stats' => [
                'children' => count($childIds),
                'total_fees' => (float)($feeAgg->total_fees ?? 0),
                'total_paid' => (float)($feeAgg->total_paid ?? 0),
                'total_balance' => (float)($feeAgg->total_balance ?? 0),
                'unread_notifications' => (int)$unreadCount,
                'online_payment_enabled' => (bool) (DB::table('school_settings')->where('id', $parent->school_id)->value('online_payment_enabled') ?? true),
            ],
            'selected_child_id' => $selectedChildId,
            'children' => $childrenOut,
            'charts' => [
                'fee_balance_by_child' => [
                    'labels' => $feeLabels,
                    'data' => $feeData,
                ],
                'attendance_weekly' => [
                    'labels' => $weeklyLabels,
                    'data' => $weeklyData,
                ],
            ],
            'recent_notifications' => $recentNotifications,
        ]);
    }

    /**
     * Get detailed attendance records and statistics for parent's children.
     */
    public function attendance(Request $request)
    {
        $parent = Auth::user();
        if (!$parent || strtolower((string)$parent->role) !== 'parent') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schoolId = (int) $parent->school_id;
        $parentId = (int) $parent->id;

        $children = DB::table('parent_students as ps')
            ->join('users as u', 'u.id', '=', 'ps.student_id')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'u.level_id')
            ->where('ps.parent_id', $parentId)
            ->where('u.school_id', $schoolId)
            ->whereRaw('LOWER(u.role) = ?', ['student'])
            ->where(function ($query) use ($schoolId) {
                $query->where('ps.school_id', $schoolId)
                    ->orWhereNull('ps.school_id');
            })
            ->select([
                'u.id',
                'u.firstname',
                'u.surname',
                'u.reg_no',
                'u.photo',
                'u.level_id',
                'sc.name as class_name',
            ])
            ->orderBy('u.surname')
            ->get()
            ->map(function ($c) {
                $photo = $c->photo;
                $photoUrl = $photo
                    ? (str_starts_with($photo, 'http') ? $photo : url('uploads/users/' . ltrim($photo, '/')))
                    : null;
                return (object)[
                    'id' => (int)$c->id,
                    'firstname' => $c->firstname,
                    'surname' => $c->surname,
                    'reg_no' => $c->reg_no,
                    'photo' => $photoUrl,
                    'level_id' => $c->level_id,
                    'class_name' => $c->class_name,
                ];
            });

        if ($children->isEmpty()) {
            return response()->json([
                'children' => [],
                'selected_child' => null,
                'stats' => [
                    'total_days' => 0,
                    'present_days' => 0,
                    'late_days' => 0,
                    'absent_days' => 0,
                    'excused_days' => 0,
                    'attendance_rate' => 0,
                ],
                'records' => [],
                'monthly_breakdown' => [],
            ]);
        }

        $childIds = $children->pluck('id')->map(fn($v) => (int)$v)->values()->all();
        $selectedChildId = (int) ($request->query('child_id') ?? $childIds[0]);
        if (!in_array($selectedChildId, $childIds, true)) {
            $selectedChildId = $childIds[0];
        }

        $selectedChild = $children->firstWhere('id', $selectedChildId);

        $month = $request->query('month');
        $year = $request->query('year') ?? date('Y');

        // Find class teacher name for the selected child's class
        $teacherEnrollment = DB::table('teacher_enrollments as te')
            ->join('users as u', 'u.id', '=', 'te.user_id')
            ->where('te.school_id', $schoolId)
            ->where('te.level_id', $selectedChild->level_id ?? 0)
            ->where('te.enroll', 1)
            ->selectRaw("CONCAT(COALESCE(u.firstname,''), ' ', COALESCE(u.surname,'')) as teacher_name")
            ->first();
        $classTeacherName = trim($teacherEnrollment->teacher_name ?? '') ?: 'Class Teacher';

        $query = DB::table('attendances as a')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'a.class_id')
            ->where('a.school_id', $schoolId)
            ->where('a.student_id', $selectedChildId);

        if ($month) {
            $query->whereMonth('a.date', (int)$month)->whereYear('a.date', (int)$year);
        }

        $records = $query->select([
                'a.id',
                'a.date',
                'a.status',
                'a.remarks',
                'a.created_at',
                'sc.name as class_name',
            ])
            ->orderByDesc('a.date')
            ->limit(100)
            ->get()
            ->map(function ($r) use ($classTeacherName) {
                $dateTs = strtotime($r->date);
                return [
                    'id' => $r->id,
                    'date' => $r->date,
                    'day' => date('l', $dateTs),
                    'status' => strtolower($r->status ?? 'present'),
                    'remarks' => $r->remarks ?: 'Normal class attendance',
                    'week_number' => (int)date('W', $dateTs),
                    'marked_by' => $classTeacherName,
                ];
            });

        // Summary calculations for the selected child
        $allTime = DB::table('attendances')
            ->where('school_id', $schoolId)
            ->where('student_id', $selectedChildId)
            ->selectRaw("
                COUNT(*) as total_days,
                SUM(status = 'present') as present_days,
                SUM(status = 'late') as late_days,
                SUM(status = 'absent') as absent_days,
                SUM(status = 'excused') as excused_days
            ")
            ->first();

        $totalDays = (int) ($allTime->total_days ?? 0);
        $presentDays = (int) ($allTime->present_days ?? 0);
        $lateDays = (int) ($allTime->late_days ?? 0);
        $absentDays = (int) ($allTime->absent_days ?? 0);
        $excusedDays = (int) ($allTime->excused_days ?? 0);

        $effectivePresent = $presentDays + $lateDays;
        $attendanceRate = $totalDays > 0 ? round(($effectivePresent / $totalDays) * 100, 1) : 100.0;

        // Monthly breakdown
        $monthlyBreakdown = DB::table('attendances')
            ->where('school_id', $schoolId)
            ->where('student_id', $selectedChildId)
            ->where('date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
            ->selectRaw("
                DATE_FORMAT(date, '%Y-%m') as ym,
                DATE_FORMAT(date, '%b %Y') as month_name,
                COUNT(*) as total,
                SUM(status IN ('present', 'late')) as present_count,
                SUM(status = 'absent') as absent_count
            ")
            ->groupBy('ym', 'month_name')
            ->orderBy('ym')
            ->get()
            ->map(function ($m) {
                $tot = (int) $m->total;
                $pres = (int) $m->present_count;
                $rate = $tot > 0 ? round(($pres / $tot) * 100, 1) : 100;
                return [
                    'month' => $m->month_name,
                    'total' => $tot,
                    'present' => $pres,
                    'absent' => (int) $m->absent_count,
                    'rate' => $rate,
                ];
            });

        return response()->json([
            'children' => $children,
            'selected_child' => $selectedChild,
            'stats' => [
                'total_days' => $totalDays,
                'present_days' => $presentDays,
                'late_days' => $lateDays,
                'absent_days' => $absentDays,
                'excused_days' => $excusedDays,
                'attendance_rate' => $attendanceRate,
            ],
            'records' => $records,
            'monthly_breakdown' => $monthlyBreakdown,
        ]);
    }

    /**
     * Get communications, announcements, and notices for the parent.
     */
    public function communication(Request $request)
    {
        $parent = Auth::user();
        if (!$parent || strtolower((string)$parent->role) !== 'parent') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schoolId = (int) $parent->school_id;
        $parentId = (int) $parent->id;

        // 1. Direct notifications from notifications table
        $notifications = DB::table('notifications')
            ->where('notifiable_id', $parentId)
            ->latest('created_at')
            ->limit(50)
            ->get()
            ->map(function ($n) {
                $data = is_string($n->data) ? json_decode($n->data, true) : (array)$n->data;
                return [
                    'id' => 'notif_' . (string)$n->id,
                    'title' => $data['title'] ?? 'School Notice',
                    'message' => $data['message'] ?? '',
                    'type' => $data['type'] ?? 'general',
                    'category' => $data['category'] ?? 'notice',
                    'sender' => $data['sender'] ?? 'School Administration',
                    'action_url' => $data['action_url'] ?? null,
                    'is_read' => !empty($n->read_at),
                    'date' => date('M d, Y h:i A', strtotime($n->created_at)),
                    'time_ago' => \Carbon\Carbon::parse($n->created_at)->diffForHumans(),
                ];
            });

        // 2. Absence Announcements for parent's children
        $childStudents = DB::table('parent_students as ps')
            ->join('users as u', 'u.id', '=', 'ps.student_id')
            ->where('ps.parent_id', $parentId)
            ->where('u.school_id', $schoolId)
            ->select(['u.id', 'u.firstname', 'u.surname'])
            ->get();

        $childIds = $childStudents->pluck('id')->all();

        $absenceNotices = collect();
        if (!empty($childIds)) {
            $absences = DB::table('attendances as a')
                ->join('users as u', 'u.id', '=', 'a.student_id')
                ->where('a.school_id', $schoolId)
                ->whereIn('a.student_id', $childIds)
                ->whereIn('a.status', ['absent', 'excused'])
                ->select([
                    'a.id',
                    'a.student_id',
                    'a.date',
                    'a.status',
                    'a.remarks',
                    'a.created_at',
                    'u.firstname',
                    'u.surname',
                ])
                ->orderByDesc('a.date')
                ->limit(30)
                ->get();

            $absenceNotices = $absences->map(function ($att) {
                $childName = trim(($att->surname ?? '') . ' ' . ($att->firstname ?? ''));
                $dateFormatted = date('M d, Y', strtotime($att->date));
                $statusUpper = ucfirst(strtolower($att->status));
                $remarksText = !empty($att->remarks) ? " Reason: {$att->remarks}." : "";

                return [
                    'id' => 'abs_' . $att->id,
                    'title' => "Absence Alert: {$childName} ({$statusUpper})",
                    'message' => "Notice: Your ward {$childName} was marked {$statusUpper} on {$dateFormatted}.{$remarksText} If you have questions regarding this attendance record, please contact the school administration or class teacher.",
                    'type' => 'attendance',
                    'category' => 'notice',
                    'sender' => 'Attendance Management Office',
                    'action_url' => '/parent/attendance?child_id=' . $att->student_id,
                    'is_read' => false,
                    'date' => date('M d, Y h:i A', strtotime($att->created_at ?? $att->date)),
                    'time_ago' => \Carbon\Carbon::parse($att->created_at ?? $att->date)->diffForHumans(),
                ];
            });
        }

        // 3. School Broadcasts & Announcements
        $broadcasts = DB::table('broadcasts')
            ->where('school_id', $schoolId)
            ->where(function ($q) {
                $q->whereNull('audience')
                  ->orWhereIn(DB::raw('LOWER(audience)'), ['all', 'parents', 'everyone', 'parent']);
            })
            ->latest('created_at')
            ->limit(20)
            ->get()
            ->map(function ($b) {
                return [
                    'id' => 'bc_' . $b->id,
                    'title' => $b->subject ?: 'General School Announcement',
                    'message' => $b->message ?? '',
                    'type' => 'announcement',
                    'category' => 'notice',
                    'sender' => 'School Administration',
                    'action_url' => null,
                    'is_read' => false,
                    'date' => date('M d, Y h:i A', strtotime($b->sent_at ?? $b->created_at)),
                    'time_ago' => \Carbon\Carbon::parse($b->sent_at ?? $b->created_at)->diffForHumans(),
                ];
            });

        // 4. Outstanding fee notices for children
        $feeNotices = collect();
        if (!empty($childIds)) {
            $fees = DB::table('student_fees as sf')
                ->join('users as u', 'u.id', '=', 'sf.student_id')
                ->whereIn('sf.student_id', $childIds)
                ->where('sf.balance', '>', 0)
                ->select([
                    'sf.id',
                    'sf.student_id',
                    'sf.balance',
                    'sf.updated_at',
                    'u.firstname',
                    'u.surname',
                ])
                ->get();

            $feeNotices = $fees->map(function ($f) {
                $childName = trim(($f->surname ?? '') . ' ' . ($f->firstname ?? ''));
                return [
                    'id' => 'fee_' . $f->id,
                    'title' => "Fee Payment Reminder: {$childName}",
                    'message' => "An outstanding school fee balance of ₦" . number_format((float)$f->balance, 2) . " is due for {$childName}. Please make payment or upload your payment receipt via the parent portal.",
                    'type' => 'fee',
                    'category' => 'fee_alert',
                    'sender' => 'Bursary Department',
                    'action_url' => '/parent/payments',
                    'is_read' => false,
                    'date' => date('M d, Y h:i A', strtotime($f->updated_at ?? now())),
                    'time_ago' => \Carbon\Carbon::parse($f->updated_at ?? now())->diffForHumans(),
                ];
            });
        }

        $combined = $notifications
            ->concat($absenceNotices)
            ->concat($broadcasts)
            ->concat($feeNotices)
            ->sortByDesc('date')
            ->values();

        $unreadCount = $combined->where('is_read', false)->count();

        return response()->json([
            'unread_count' => $unreadCount,
            'communications' => $combined,
        ]);
    }

    /**
     * Get school info, academic calendar, sessions, terms, and events for parent.
     */
    public function schoolInfo(Request $request)
    {
        $parent = Auth::user();
        if (!$parent || strtolower((string)$parent->role) !== 'parent') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $schoolId = (int) $parent->school_id;

        $school = DB::table('users')->where('id', $schoolId)->first();
        $schoolSetting = DB::table('school_settings')->where('user_id', $schoolId)->first();

        $activeSession = DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->where(function ($q) {
                $q->where('is_current', 1)
                  ->orWhereRaw('LOWER(status) = ?', ['active']);
            })
            ->orderByDesc('is_current')
            ->orderByDesc('id')
            ->first();

        $sessions = DB::table('academic_sessions')
            ->where('school_id', $schoolId)
            ->orderByDesc('id')
            ->get();

        $terms = DB::table('terms')
            ->where('school_id', $schoolId)
            ->orderBy('id')
            ->get();

        $activeTerm = $terms->first(function ($t) {
            return strtolower($t->status ?? '') === 'active';
        }) ?? $terms->first();

        $schoolName = $schoolSetting->school_name 
            ?? $school->school_name 
            ?? trim(($school->firstname ?? '') . ' ' . ($school->surname ?? ''))
            ?: 'GradeQuest Academy';

        $logo = $schoolSetting->logo ?? $school->photo ?? null;
        $logoUrl = $logo ? (str_starts_with($logo, 'http') ? $logo : url('uploads/users/' . ltrim($logo, '/'))) : null;

        return response()->json([
            'school' => [
                'name' => $schoolName,
                'email' => $schoolSetting->email ?? $school->email ?? null,
                'phone' => $schoolSetting->phone ?? $school->phone ?? null,
                'address' => $schoolSetting->address ?? $school->address ?? 'Main Campus',
                'logo' => $logoUrl,
                'motto' => $schoolSetting->motto ?? 'Excellence in Education',
            ],
            'academic_calendar' => [
                'current_session' => $activeSession->name ?? date('Y') . '/' . (date('Y') + 1),
                'current_term' => $activeTerm->name ?? 'First Term',
                'terms' => $terms->map(function ($t) {
                    return [
                        'id' => (int)$t->id,
                        'name' => $t->name,
                        'start_date' => $t->start_date,
                        'end_date' => $t->end_date,
                        'status' => $t->status ?? 'Active',
                    ];
                })->values(),
                'sessions' => $sessions->map(function ($s) {
                    return [
                        'id' => (int)$s->id,
                        'name' => $s->name,
                        'start_date' => $s->start_date,
                        'end_date' => $s->end_date,
                        'status' => $s->status ?? 'Active',
                        'is_current' => (bool)$s->is_current,
                    ];
                })->values(),
            ],
        ]);
    }

    /**
     * Get published academic results & broadsheet summary for a parent's child.
     */
    public function childResults(Request $request)
    {
        $parent = Auth::user();
        if (!$parent || strtolower((string)$parent->role) !== 'parent') {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $parentId = (int) $parent->id;
        $schoolId = (int) ($parent->school_id ?: DB::table('parent_students')->where('parent_id', $parentId)->value('school_id'));

        // Get linked children
        $children = DB::table('parent_students as ps')
            ->join('users as u', 'u.id', '=', 'ps.student_id')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'u.level_id')
            ->where('ps.parent_id', $parentId)
            ->where('u.school_id', $schoolId)
            ->whereRaw('LOWER(u.role) = ?', ['student'])
            ->where(function ($query) use ($schoolId) {
                $query->where('ps.school_id', $schoolId)
                    ->orWhereNull('ps.school_id');
            })
            ->select([
                'u.id',
                'u.firstname',
                'u.surname',
                'u.reg_no',
                'u.photo',
                'u.level_id',
                'sc.name as class_name',
            ])
            ->orderBy('u.surname')
            ->get()
            ->map(function ($c) {
                $photo = $c->photo;
                $photoUrl = $photo
                    ? (str_starts_with($photo, 'http') ? $photo : url('uploads/users/' . ltrim($photo, '/')))
                    : null;
                return [
                    'id' => (int)$c->id,
                    'firstname' => $c->firstname,
                    'surname' => $c->surname,
                    'reg_no' => $c->reg_no,
                    'photo' => $photoUrl,
                    'level_id' => $c->level_id,
                    'class_name' => $c->class_name,
                ];
            });

        if ($children->isEmpty()) {
            return response()->json([
                'children' => [],
                'selected_child' => null,
                'results' => [],
            ]);
        }

        $childIds = $children->pluck('id')->map(fn($v) => (int)$v)->values()->all();
        $selectedChildId = (int) ($request->query('student_id') ?? $request->query('child_id') ?? $childIds[0]);
        if (!in_array($selectedChildId, $childIds, true)) {
            $selectedChildId = $childIds[0];
        }

        $selectedChild = $children->firstWhere('id', $selectedChildId);

        // Fetch published results for this student from student_results_v2 and result_batches
        $v2Results = DB::table('student_results_v2 as sr')
            ->join('result_batches as rb', 'rb.id', '=', 'sr.batch_id')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'rb.class_id')
            ->where('sr.user_id', $selectedChildId)
            ->where('rb.school_id', $schoolId)
            ->where('rb.status', 'published')
            ->select([
                'sr.id as student_result_id',
                'sr.batch_id',
                'sr.total_score',
                'sr.total_average as average_score',
                'sr.total_grade',
                'sr.position',
                'sr.class_size as total_students',
                'sr.class_teacher_comment',
                'sr.principal_comment',
                'sr.general_remark',
                'sr.meta_json',
                'sr.no_present',
                'sr.no_absent',
                'sr.school_open',
                'sr.resumption_date',
                'rb.term',
                'rb.session',
                'rb.class_id',
                'sc.name as class_name',
            ])
            ->orderByDesc('rb.session')
            ->orderByDesc('rb.term')
            ->get();

        $feePolicyService = app(\App\Services\SchoolFeeAccessPolicyService::class);
        $billingService = app(\App\Services\SchoolBillingService::class);
        $billingClearance = $billingService->studentAcademicClearanceStatus($schoolId, $selectedChildId);

        // Attach subject breakdown for each result
        $resultsOut = $v2Results->map(function ($r) use ($schoolId, $selectedChildId, $feePolicyService, $billingClearance) {
            $feeAccess = $feePolicyService->resultAccessStatus($schoolId, $selectedChildId, (string) $r->session, (string) $r->term);
            $isPlatformCleared = (bool) ($billingClearance['allowed'] ?? true);
            $isFeeAllowed = (bool) ($feeAccess['allowed'] ?? true);

            if (! $isFeeAllowed || ! $isPlatformCleared) {
                $msg = ! $isFeeAllowed
                    ? ($feeAccess['message'] ?? 'Result access is restricted pending school fee clearance.')
                    : ($billingClearance['explanatory_note'] ?? 'Platform fee clearance is required to view results.');

                return [
                    'student_result_id' => $r->student_result_id,
                    'batch_id' => $r->batch_id,
                    'term' => $r->term,
                    'session' => $r->session,
                    'class_id' => $r->class_id,
                    'class_name' => $r->class_name,
                    'total_score' => null,
                    'average_score' => null,
                    'total_grade' => null,
                    'position' => null,
                    'total_students' => $r->total_students,
                    'class_teacher_comment' => null,
                    'principal_comment' => null,
                    'general_remark' => null,
                    'no_present' => null,
                    'no_absent' => null,
                    'school_open' => null,
                    'resumption_date' => null,
                    'subjects' => [],
                    'subjects_count' => 0,
                    'fee_restricted' => true,
                    'restriction_reason' => ! $isFeeAllowed ? 'school_fee' : 'platform_fee',
                    'restriction_message' => $msg,
                    'fee_access' => $feeAccess,
                ];
            }

            $subjects = DB::table('subject_results_v2 as sub')
                ->join('subjects as s', 's.id', '=', 'sub.subject_id')
                ->where('sub.student_result_id', $r->student_result_id)
                ->select([
                    'sub.id',
                    'sub.subject_id',
                    's.name as subject_name',
                    'sub.exam as exam_score',
                    'sub.ca_total',
                    'sub.total as total_score',
                    'sub.grade',
                    'sub.remark',
                    'sub.comment as teacher_comment',
                ])
                ->orderBy('s.name')
                ->get();

            return [
                'student_result_id' => $r->student_result_id,
                'batch_id' => $r->batch_id,
                'term' => $r->term,
                'session' => $r->session,
                'class_id' => $r->class_id,
                'class_name' => $r->class_name,
                'total_score' => (float)$r->total_score,
                'average_score' => (float)$r->average_score,
                'total_grade' => $r->total_grade,
                'position' => $r->position,
                'total_students' => $r->total_students,
                'class_teacher_comment' => $r->class_teacher_comment,
                'principal_comment' => $r->principal_comment,
                'general_remark' => $r->general_remark,
                'no_present' => $r->no_present,
                'no_absent' => $r->no_absent,
                'school_open' => $r->school_open,
                'resumption_date' => $r->resumption_date,
                'subjects' => $subjects,
                'subjects_count' => $subjects->count(),
                'fee_restricted' => false,
            ];
        });

        // Also check if any legacy results exist in case school migrated
        $legacyAverages = DB::table('averages as a')
            ->leftJoin('student_classes as sc', 'sc.id', '=', 'a.class_id')
            ->where('a.user_id', $selectedChildId)
            ->where('a.school_id', $schoolId)
            ->select([
                'a.id',
                'a.term',
                'a.session',
                'a.class_id',
                'a.total_average',
                'a.total_grade',
                'a.position',
                'a.class_size',
                'a.class_teacher_comment',
                'a.principal_comment',
                'sc.name as class_name',
            ])
            ->get();

        $legacyOut = $legacyAverages->map(function ($la) use ($selectedChildId, $schoolId, $feePolicyService, $billingClearance) {
            $feeAccess = $feePolicyService->resultAccessStatus($schoolId, $selectedChildId, (string) $la->session, (string) $la->term);
            $isPlatformCleared = (bool) ($billingClearance['allowed'] ?? true);
            $isFeeAllowed = (bool) ($feeAccess['allowed'] ?? true);

            if (! $isFeeAllowed || ! $isPlatformCleared) {
                $msg = ! $isFeeAllowed
                    ? ($feeAccess['message'] ?? 'Result access is restricted pending school fee clearance.')
                    : ($billingClearance['explanatory_note'] ?? 'Platform fee clearance is required to view results.');

                return [
                    'batch_id' => null,
                    'term' => $la->term,
                    'session' => $la->session,
                    'class_id' => $la->class_id,
                    'class_name' => $la->class_name,
                    'total_score' => null,
                    'average_score' => null,
                    'position' => null,
                    'total_students' => $la->class_size,
                    'class_teacher_comment' => null,
                    'principal_comment' => null,
                    'subjects' => [],
                    'subjects_count' => 0,
                    'fee_restricted' => true,
                    'restriction_reason' => ! $isFeeAllowed ? 'school_fee' : 'platform_fee',
                    'restriction_message' => $msg,
                    'fee_access' => $feeAccess,
                ];
            }

            $tableName = match ($la->term) {
                'Second Term' => 'second_term_results',
                'Third Term' => 'third_term_results',
                default => 'first_term_results',
            };

            $legacySubjects = DB::table("{$tableName} as ftr")
                ->join('subjects as s', 's.id', '=', 'ftr.subject_id')
                ->where('ftr.average_id', $la->id)
                ->select([
                    'ftr.id',
                    'ftr.subject_id',
                    's.name as subject_name',
                    'ftr.exam as exam_score',
                    'ftr.ca as ca_total',
                    'ftr.total as total_score',
                    'ftr.grade',
                    'ftr.remark',
                ])
                ->get();

            return [
                'batch_id' => null,
                'term' => $la->term,
                'session' => $la->session,
                'class_id' => $la->class_id,
                'class_name' => $la->class_name,
                'total_score' => 0,
                'average_score' => (float)$la->total_average,
                'position' => $la->position,
                'total_students' => $la->class_size,
                'class_teacher_comment' => $la->class_teacher_comment,
                'principal_comment' => $la->principal_comment,
                'subjects' => $legacySubjects,
                'subjects_count' => $legacySubjects->count(),
                'fee_restricted' => false,
            ];
        });

        $combinedResults = $resultsOut->concat($legacyOut)->unique(function ($item) {
            return $item['session'] . '_' . $item['term'];
        })->values();

        return response()->json([
            'school_id' => $schoolId,
            'children' => $children,
            'selected_child' => $selectedChild,
            'results' => $combinedResults,
        ]);
    }

    /**
     * Generate & Download Official Student Report Card PDF matching School Template.
     */
    public function downloadChildReportCardPdf(Request $request, $studentId)
    {
        $parent = $request->user('sanctum') ?: Auth::user();
        if (!$parent && $request->filled('token')) {
            $rawToken = urldecode(trim((string) $request->query('token')));
            $personalAccessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($rawToken);
            if ($personalAccessToken && $personalAccessToken->tokenable) {
                $parent = $personalAccessToken->tokenable;
                Auth::setUser($parent);
            }
        }

        if (!$parent) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $parentId = (int) $parent->id;
        $studentId = (int) $studentId;

        // Ensure parent is linked to this student
        if (strtolower((string) $parent->role) === 'parent') {
            $isLinked = DB::table('parent_students')
                ->where('parent_id', $parentId)
                ->where('student_id', $studentId)
                ->exists();
            if (!$isLinked) {
                return response()->json(['message' => 'You are not authorized to access this student report card.'], 403);
            }
        }

        $student = User::with(['level:id,name', 'section:id,name'])->findOrFail($studentId);
        $schoolId = (int) ($student->school_id ?: $parent->school_id);
        $school = SchoolSetting::find($schoolId);

        $term = $request->query('term');
        $session = $request->query('session');
        $batchId = $request->query('batch_id');

        // Locate published batch or latest published result
        $batch = null;
        if ($batchId) {
            $batch = DB::table('result_batches')
                ->where('id', $batchId)
                ->where('school_id', $schoolId)
                ->where('status', 'published')
                ->first();
        } elseif ($term && $session) {
            $batch = DB::table('result_batches')
                ->where('school_id', $schoolId)
                ->where('term', $term)
                ->where('session', $session)
                ->where('class_id', $student->level_id)
                ->where('status', 'published')
                ->first();
        } else {
            // Find most recent published batch for student
            $srRecent = DB::table('student_results_v2 as sr')
                ->join('result_batches as rb', 'rb.id', '=', 'sr.batch_id')
                ->where('sr.user_id', $studentId)
                ->where('rb.school_id', $schoolId)
                ->where('rb.status', 'published')
                ->orderByDesc('rb.session')
                ->orderByDesc('rb.term')
                ->first(['sr.batch_id']);
            if ($srRecent) {
                $batch = DB::table('result_batches')->where('id', $srRecent->batch_id)->first();
            }
        }

        $templateSetting = ResultTemplateSetting::firstOrCreate(
            ['school_id' => $schoolId],
            ResultTemplateSetting::defaults($schoolId)
        )->normalized();

        $photoBase64 = null;
        if ($student->photo) {
            $cleanPhoto = ltrim((string) $student->photo, '/');
            $photoCandidates = [
                public_path('uploads/users/' . $cleanPhoto),
                public_path('uploads/students/' . $cleanPhoto),
                public_path($cleanPhoto),
                storage_path('app/public/' . $cleanPhoto),
                storage_path('app/public/uploads/users/' . $cleanPhoto),
            ];
            foreach ($photoCandidates as $photoPath) {
                if (is_file($photoPath) && is_readable($photoPath)) {
                    $mime = mime_content_type($photoPath) ?: 'image/jpeg';
                    $photoBase64 = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($photoPath));
                    break;
                }
            }
        }

        $logoBase64 = null;
        if (!empty($school?->logo)) {
            $cleanLogo = ltrim((string) $school->logo, '/');
            $logoCandidates = [
                public_path($cleanLogo),
                public_path('uploads/logo/' . basename($cleanLogo)),
                public_path('uploads/schools/' . basename($cleanLogo)),
                storage_path('app/public/' . $cleanLogo),
            ];
            foreach ($logoCandidates as $logoPath) {
                if (is_file($logoPath) && is_readable($logoPath)) {
                    $mime = mime_content_type($logoPath) ?: 'image/jpeg';
                    $logoBase64 = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($logoPath));
                    break;
                }
            }
        }

        $sigBase64 = null;
        if (!empty($school?->principal_signature)) {
            $cleanSig = ltrim((string) $school->principal_signature, '/');
            $sigCandidates = [
                public_path($cleanSig),
                public_path('uploads/signatures/' . basename($cleanSig)),
                storage_path('app/public/' . $cleanSig),
            ];
            foreach ($sigCandidates as $sigPath) {
                if (is_file($sigPath) && is_readable($sigPath)) {
                    $mime = mime_content_type($sigPath) ?: 'image/png';
                    $sigBase64 = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($sigPath));
                    break;
                }
            }
        }

        $stampBase64 = null;
        if (!empty($school?->stamp)) {
            $cleanStamp = ltrim((string) $school->stamp, '/');
            $stampCandidates = [
                public_path($cleanStamp),
                public_path('uploads/stamps/' . basename($cleanStamp)),
                storage_path('app/public/' . $cleanStamp),
            ];
            foreach ($stampCandidates as $stampPath) {
                if (is_file($stampPath) && is_readable($stampPath)) {
                    $mime = mime_content_type($stampPath) ?: 'image/png';
                    $stampBase64 = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($stampPath));
                    break;
                }
            }
        }

        $repo = new \App\Repositories\ResultRepository();
        $averageData = [];
        $subjectsOut = [];
        $source = 'v2';
        $resolvedClassId = (int) ($batch?->class_id ?: $student->level_id);

        if ($batch) {
            $sr = $repo->getV2StudentResult((int) $batch->id, $studentId);

            if ($sr) {
                $meta = json_decode($sr->meta_json ?? '{}', true) ?: [];
                $term = (string) $batch->term;
                $session = (string) $batch->session;
                $resolvedClassId = (int) ($batch->class_id ?: $student->level_id);

                $avgModel = \App\Models\Average::where([
                    'user_id' => $studentId,
                    'school_id' => $schoolId,
                    'class_id' => $resolvedClassId,
                    'session' => $session,
                    'term' => $term,
                ])->first();

                $averageData = [
                    'total_score' => (float) ($sr->total_score ?? 0),
                    'total_average' => $avgModel?->total_average ?: ($sr->total_average ?? '0'),
                    'total_grade' => $avgModel?->total_grade ?: ($sr->total_grade ?: 'N/A'),
                    'position' => $avgModel?->position ?: ($sr->position ?: 'N/A'),
                    'class_size' => $avgModel?->class_size ?: ($sr->class_size ?: 'N/A'),
                    'class_teacher_comment' => $avgModel?->class_teacher_comment ?: ($sr->class_teacher_comment ?? ''),
                    'principal_comment' => $avgModel?->principal_comment ?: ($sr->principal_comment ?? ''),
                    'general_remark' => $avgModel?->general_remark ?: ($sr->general_remark ?? ''),
                    'no_present' => $avgModel?->no_present ?: ($sr->no_present ?? ($meta['no_present'] ?? ($meta['present'] ?? '0'))),
                    'no_absent' => $avgModel?->no_absent ?: ($sr->no_absent ?? ($meta['no_absent'] ?? ($meta['absent'] ?? '0'))),
                    'school_open' => $avgModel?->school_open ?: ($sr->school_open ?? ($meta['school_open'] ?? ($meta['times_open'] ?? '0'))),
                    'resumption_date' => $avgModel?->resumption_date ?: ($sr->resumption_date ?: ($meta['resumption_date'] ?? null)),
                ];

                $rawSubjects = $repo->getV2SubjectResults((int) $sr->id);
                $subjectsOut = array_map(fn ($item) => (array) $item, $rawSubjects);
            }
        }

        // If no v2, check legacy averages
        if (empty($averageData)) {
            $source = 'legacy';
            $la = DB::table('averages')
                ->where('user_id', $studentId)
                ->where('school_id', $schoolId)
                ->when($term, fn ($q) => $q->where('term', $term))
                ->when($session, fn ($q) => $q->where('session', $session))
                ->orderByDesc('id')
                ->first();

            if ($la) {
                $resolvedClassId = (int) ($la->class_id ?: $student->level_id);
                $averageData = [
                    'total_score' => 0,
                    'total_average' => $la->total_average ?? 0,
                    'total_grade' => $la->total_grade ?: 'N/A',
                    'position' => $la->position ?: 'N/A',
                    'class_size' => $la->class_size ?: 'N/A',
                    'class_teacher_comment' => $la->class_teacher_comment ?? '',
                    'principal_comment' => $la->principal_comment ?? '',
                    'general_remark' => $la->general_remark ?? '',
                    'no_present' => $la->no_present ?? null,
                    'no_absent' => $la->no_absent ?? null,
                    'school_open' => $la->school_open ?? null,
                    'resumption_date' => $la->resumption_date ?? null,
                ];

                $tableName = match ($la->term) {
                    'Second Term' => 'second_term_results',
                    'Third Term' => 'third_term_results',
                    default => 'first_term_results',
                };

                $subjectsOut = DB::table("{$tableName} as ftr")
                    ->join('subjects as s', 's.id', '=', 'ftr.subject_id')
                    ->where('ftr.average_id', $la->id)
                    ->select([
                        'ftr.id',
                        'ftr.subject_id',
                        's.name as subject_name',
                        'ftr.exam',
                        'ftr.ca',
                        'ftr.total',
                        'ftr.firstterm',
                        'ftr.secondterm',
                        'ftr.average',
                        'ftr.grade',
                        'ftr.remark',
                    ])
                    ->get()
                    ->map(fn ($item) => (array) $item)
                    ->toArray();

                $term = $la->term;
                $session = $la->session;
            }
        }

        if (empty($averageData)) {
            return response()->json(['message' => 'No published result found for this student.'], 404);
        }

        $feeAccess = app(\App\Services\SchoolFeeAccessPolicyService::class)->resultAccessStatus(
            $schoolId,
            $studentId,
            (string) ($session ?? ''),
            (string) ($term ?? '')
        );
        if (! ($feeAccess['allowed'] ?? true)) {
            return response()->json([
                'status' => 'fee_access_restricted',
                'message' => $feeAccess['message'],
                'fee_access' => $feeAccess,
            ], 403);
        }

        $billingClearance = app(\App\Services\SchoolBillingService::class)->studentAcademicClearanceStatus($schoolId, $studentId);
        if (! ($billingClearance['allowed'] ?? true)) {
            $totalFeeRequired = (float) ($billingClearance['total_fee_required'] ?? 1000);
            $explanatoryNote = $billingClearance['explanatory_note'] ?? ('SchoolProfit platform fee of ₦' . number_format($totalFeeRequired, 2) . ' is unpaid.');
            return response()->json([
                'status' => 'platform_fee_required',
                'message' => "Official Report Card PDF is locked. {$explanatoryNote}",
                'reason' => 'student_outstanding_billing_required',
                'billing_clearance' => $billingClearance,
            ], 402);
        }

        $classObj = \App\Models\StudentClass::with('section')->find($resolvedClassId);
        $className = $classObj?->name ?? (DB::table('student_classes')->where('id', $student->level_id)->value('name') ?? 'Class');
        $sectionId = $classObj?->section_id ?: $student->section_id;

        $affectiveDomains = $repo->getAffectiveDomains($studentId, $schoolId);
        $psychomotorDomains = $repo->getPsychomotorDomains($studentId, $schoolId);

        $displayOptions = array_merge(
            ResultTemplateSetting::DEFAULT_DISPLAY_OPTIONS,
            is_array($templateSetting['display_options'] ?? null) ? $templateSetting['display_options'] : []
        );

        // Resolve section/term report column rules (exact match with ShowResult.tsx)
        $activeColumns = ResultTemplateSetting::DEFAULT_REPORT_COLUMN_OPTIONS;
        $rules = is_array($displayOptions['report_column_rules'] ?? null) ? $displayOptions['report_column_rules'] : [];
        $matchedRules = collect($rules)
            ->filter(function ($rule) use ($sectionId, $term) {
                if (!is_array($rule)) {
                    return false;
                }
                $ruleSection = $rule['section_id'] ?? 'all';
                $sectionMatches = $ruleSection === 'all' || (string) $ruleSection === (string) $sectionId;
                $ruleTerm = strtolower(trim((string) ($rule['term'] ?? 'all')));
                $termMatches = $ruleTerm === 'all' || $ruleTerm === strtolower(trim((string) $term));
                return $sectionMatches && $termMatches;
            })
            ->sortBy(function ($rule) {
                $sectionScore = (($rule['section_id'] ?? 'all') === 'all') ? 0 : 2;
                $termScore = strtolower(trim((string) ($rule['term'] ?? 'all'))) === 'all' ? 0 : 1;
                return $sectionScore + $termScore;
            });

        foreach ($matchedRules as $rule) {
            if (is_array($rule['columns'] ?? null)) {
                $activeColumns = array_merge($activeColumns, $rule['columns']);
            }
        }

        // Parse CA scores for each subject (matching ShowResult.tsx::parseCA)
        $parseCA = function ($raw): array {
            if ($raw === null || $raw === '') {
                return [];
            }
            if (is_array($raw)) {
                return array_map(fn ($x) => (float) ($x ?? 0), array_values($raw));
            }
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return array_map(fn ($x) => (float) ($x ?? 0), array_values($decoded));
                }
            }
            return is_numeric($raw) ? [(float) $raw] : [];
        };

        $maxCaColumns = 0;
        foreach ($subjectsOut as &$subRow) {
            $caArr = $parseCA($subRow['ca'] ?? ($subRow['ca_total'] ?? null));
            if (empty($caArr) && isset($subRow['ca_total']) && is_numeric($subRow['ca_total'])) {
                $caArr = [(float) $subRow['ca_total']];
            }
            $subRow['ca_array'] = $caArr;
            if (count($caArr) > $maxCaColumns) {
                $maxCaColumns = count($caArr);
            }
            $isAbsentSub = ($subRow['grade'] ?? '') === 'ABS' || strtolower((string)($subRow['remark'] ?? '')) === 'absent';
            $subRow['exam_val'] = $isAbsentSub ? 'ABS' : ($subRow['exam'] ?? ($subRow['exam_score'] ?? ''));
            $subRow['total_val'] = ($isAbsentSub && empty($subRow['total'])) ? 'ABS' : ($subRow['total'] ?? ($subRow['total_score'] ?? ''));
        }
        unset($subRow);

        if ($maxCaColumns === 0) {
            $maxCaColumns = 1;
        }
        $caColumnValue = (int) round(40 / $maxCaColumns);

        // Compute Subject Performance & Result Analytics (matching ShowResult.tsx lines 622-639)
        $performanceColors = ['#2563eb', '#16a34a', '#f59e0b', '#dc2626', '#7c3aed', '#0891b2'];
        $analyticColors = ['#0f766e', '#9333ea', '#ea580c', '#0284c7', '#be123c', '#4f46e5'];

        $performanceRows = collect($subjectsOut)
            ->map(function ($s) {
                $tot = max(0, min(100, (float) ($s['total_val'] ?? 0)));
                $grade = strtoupper(trim((string) ($s['grade'] ?? 'N/A')));
                return [
                    'name' => $s['subject_name'] ?? 'Subject',
                    'total' => round($tot),
                    'grade' => $grade !== '' ? $grade : 'N/A',
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        $topPerformanceRows = array_slice($performanceRows, 0, 6);
        foreach ($topPerformanceRows as $idx => &$pRow) {
            $pRow['color'] = $performanceColors[$idx % count($performanceColors)];
        }
        unset($pRow);

        $gradeCounts = [];
        foreach ($performanceRows as $pRow) {
            $g = $pRow['grade'];
            if ($g !== 'N/A' && $g !== '-') {
                $letter = substr($g, 0, 1);
                $gradeCounts[$letter] = ($gradeCounts[$letter] ?? 0) + 1;
            }
        }
        ksort($gradeCounts);

        $totalSubjectsCount = max(count($performanceRows), 1);
        $analyticsRows = [];
        $aIdx = 0;
        foreach ($gradeCounts as $gradeLetter => $cnt) {
            $analyticsRows[] = [
                'label' => "{$gradeLetter} grades",
                'value' => (string) $cnt,
                'percent' => (int) round(($cnt / $totalSubjectsCount) * 100),
                'color' => $analyticColors[$aIdx % count($analyticColors)],
            ];
            $aIdx++;
        }

        $presentNum = (float) ($averageData['no_present'] ?? 0);
        $openNum = (float) ($averageData['school_open'] ?? 0);
        $attendancePercent = $openNum > 0 ? (int) round(($presentNum / $openNum) * 100) : 0;
        if (!empty($displayOptions['show_attendance'])) {
            $analyticsRows[] = [
                'label' => 'Attendance',
                'value' => "{$attendancePercent}%",
                'percent' => max(0, min(100, $attendancePercent)),
                'color' => $analyticColors[$aIdx % count($analyticColors)],
            ];
        }

        // Color helpers for DomPDF compatibility
        $primaryColor = $templateSetting['primary_color'] ?: ($school?->primary_color ?: '#0d47a1');
        $secondaryColor = $templateSetting['secondary_color'] ?: ($school?->secondary_color ?: '#ffc107');
        $backgroundColor = $templateSetting['background_color'] ?: ($school?->background_color ?: '#ffffff');

        $mixHexWithWhite = function (string $color, int $whitePercent = 82): string {
            $hex = ltrim(trim($color), '#');
            if (strlen($hex) !== 6) {
                return '#f8fafc';
            }
            $ratio = max(0, min(100, $whitePercent)) / 100;
            $r = (int) round(hexdec(substr($hex, 0, 2)) * (1 - $ratio) + 255 * $ratio);
            $g = (int) round(hexdec(substr($hex, 2, 2)) * (1 - $ratio) + 255 * $ratio);
            $b = (int) round(hexdec(substr($hex, 4, 2)) * (1 - $ratio) + 255 * $ratio);
            return sprintf('#%02x%02x%02x', $r, $g, $b);
        };

        $getTextColor = function (string $bg): string {
            $hex = ltrim(trim($bg), '#');
            if (strlen($hex) !== 6) {
                return '#ffffff';
            }
            $r = hexdec(substr($hex, 0, 2));
            $g = hexdec(substr($hex, 2, 2));
            $b = hexdec(substr($hex, 4, 2));
            $yiq = ($r * 299 + $g * 587 + $b * 114) / 1000;
            return $yiq >= 140 ? '#111827' : '#ffffff';
        };

        $headerTextColor = $getTextColor($primaryColor);
        $secondaryTintBg = $mixHexWithWhite($secondaryColor, 82);
        $primarySoftBorder = $mixHexWithWhite($primaryColor, 45);

        // Generate Verification QR Code SVG base64
        $qrCodeBase64 = null;
        if (!empty($displayOptions['show_qr_code'])) {
            try {
                $qrPayload = json_encode([
                    'studentId' => $student->id,
                    'reg_no' => $student->reg_no,
                    'term' => (string) $term,
                    'session' => (string) $session,
                ]);
                $verifyUrl = url('/verify-result') . '?data=' . urlencode((string) $qrPayload)
                    . '&reg_no=' . urlencode((string) $student->reg_no)
                    . '&term=' . urlencode((string) $term)
                    . '&session=' . urlencode((string) $session);
                $svg = \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(90)->margin(1)->generate($verifyUrl);
                $qrCodeBase64 = 'data:image/svg+xml;base64,' . base64_encode((string) $svg);
            } catch (\Throwable $e) {
                $defaultQr = public_path('media/result/default-qrcode.svg');
                if (file_exists($defaultQr)) {
                    $qrCodeBase64 = 'data:image/svg+xml;base64,' . base64_encode(file_get_contents($defaultQr));
                }
            }
        }

        $payload = [
            'source' => $source,
            'school_info' => [
                'name' => $school?->school_name ?? 'GradeQuest School',
                'address' => $school?->address ?? '',
                'phone' => $school?->phone ?? '',
                'email' => $school?->email ?? '',
                'motto' => $school?->motto ?? '',
                'logo' => $logoBase64,
                'principal_signature' => $sigBase64,
                'stamp' => $stampBase64,
            ],
            'template_key' => $templateSetting['template_key'] ?? 'classic_academic',
            'primary_color' => $primaryColor,
            'secondary_color' => $secondaryColor,
            'background_color' => $backgroundColor,
            'header_text_color' => $headerTextColor,
            'secondary_tint_bg' => $secondaryTintBg,
            'primary_soft_border' => $primarySoftBorder,
            'font_family' => $templateSetting['font_family'] ?? 'Arial',
            'display_options' => $displayOptions,
            'active_columns' => $activeColumns,
            'user' => [
                'firstname' => $student->firstname,
                'surname' => $student->surname,
                'third_name' => $student->third_name ?? '',
                'reg_no' => $student->reg_no,
                'sex' => $student->sex ?? 'N/A',
                'dob' => $student->dob ?? 'N/A',
            ],
            'user_photo_base64' => $photoBase64,
            'class_name' => $className,
            'term' => $term,
            'session' => $session,
            'average' => $averageData,
            'term_result' => $subjectsOut,
            'max_ca_columns' => $maxCaColumns,
            'ca_column_value' => $caColumnValue,
            'top_performance_rows' => $topPerformanceRows,
            'analytics_rows' => $analyticsRows,
            'affective_domains' => $affectiveDomains,
            'psychomotor_domains' => $psychomotorDomains,
            'qr_code_base64' => $qrCodeBase64,
        ];

        $cleanName = preg_replace('/[^A-Za-z0-9_-]/', '_', "{$student->firstname}_{$student->surname}");
        $cleanTerm = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$term);
        $cleanSession = preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$session);
        $filename = "ReportCard_{$cleanName}_{$cleanTerm}_{$cleanSession}.pdf";

        $pdf = app('dompdf.wrapper');
        $dompdfOptions = $pdf->getDomPDF()->getOptions();
        $dompdfOptions->setIsRemoteEnabled(true);
        $dompdfOptions->addAllowedProtocol('data://');
        $dompdfOptions->addAllowedProtocol('file://');
        $dompdfOptions->addAllowedProtocol('http://');
        $dompdfOptions->addAllowedProtocol('https://');

        $pdf->loadView('pdf.student-report-card', $payload)
            ->setPaper('a4', 'portrait');

        return $pdf->download($filename);
    }
}
