<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StudentResultV2 extends Model
{
    use HasFactory;

    protected $table = 'student_results_v2';

    protected $casts = [
        'meta_json' => 'array',
    ];

    public function subjectResults()
    {
        return $this->hasMany(SubjectResultV2::class, 'student_result_id');
    }

    public function batch()
    {
        return $this->belongsTo(ResultBatch::class, 'batch_id');
    }

    public function student()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function hasNonEmptyCaRaw(mixed $caRaw): bool
    {
        if ($caRaw === null) {
            return false;
        }

        if (is_string($caRaw)) {
            $trimmed = trim($caRaw);
            if ($trimmed === '' || $trimmed === '[]' || $trimmed === '{}' || strtolower($trimmed) === 'null') {
                return false;
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $caRaw = $decoded;
            } else {
                return true;
            }
        }

        if (!is_array($caRaw)) {
            return false;
        }

        foreach ($caRaw as $val) {
            if ($val !== null && $val !== '' && is_numeric($val)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether a subject_results_v2 row reflects actual teacher input
     * rather than only a CBT objective auto-sync placeholder.
     */
    public static function hasTeacherEnteredSubjectScore(object $row): bool
    {
        if (!empty($row->not_offering)) {
            return false;
        }

        if (($row->ca_total ?? null) !== null && trim((string) $row->ca_total) !== '') {
            return true;
        }

        if (self::hasNonEmptyCaRaw($row->ca_raw ?? null)) {
            return true;
        }

        if (property_exists($row, 'theory') && $row->theory !== null && trim((string) $row->theory) !== '') {
            return true;
        }

        $hasCbtObj = property_exists($row, 'cbt_obj') && $row->cbt_obj !== null && trim((string) $row->cbt_obj) !== '';
        $examStr = trim((string) ($row->exam ?? ''));
        $hasExam = $examStr !== '' && is_numeric($examStr);
        $totalStr = trim((string) ($row->total ?? ''));
        $hasTotal = $totalStr !== '' && is_numeric($totalStr);
        $isAbsent = strtoupper(trim((string) ($row->grade ?? ''))) === 'ABS';

        if (!$hasCbtObj) {
            return $hasExam || $hasTotal || $isAbsent;
        }

        if ($hasExam) {
            return abs((float) $examStr - (float) $row->cbt_obj) > 0.009;
        }

        return false;
    }

    /**
     * SQL expression checking whether a student_results_v2 row (via alias $srAlias)
     * has teacher-entered results or has been computed (not merely CBT auto-synced).
     */
    public static function teacherEnteredWhereSql(string $srAlias = 'student_results_v2'): string
    {
        $subjTable = 'subject_results_v2';
        $hasCbtObj = Schema::hasColumn($subjTable, 'cbt_obj');
        $hasTheory = Schema::hasColumn($subjTable, 'theory');
        $hasNotOffering = Schema::hasColumn($subjTable, 'not_offering');
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $numType = $isSqlite ? 'REAL' : 'DECIMAL(10,2)';

        $conditions = [
            "subj.ca_total IS NOT NULL",
            "(subj.ca_raw IS NOT NULL AND TRIM(subj.ca_raw) NOT IN ('', '[]', '{}', 'null'))",
        ];

        if ($hasTheory) {
            $conditions[] = "subj.theory IS NOT NULL";
        }

        $manualExamOrTotal = "(TRIM(COALESCE(subj.exam, '')) <> '' OR TRIM(COALESCE(subj.total, '')) <> '' OR UPPER(TRIM(COALESCE(subj.grade, ''))) = 'ABS')";

        if ($hasCbtObj) {
            $conditions[] = "(subj.cbt_obj IS NULL AND {$manualExamOrTotal})";
            $conditions[] = "(subj.cbt_obj IS NOT NULL AND CASE WHEN TRIM(COALESCE(subj.exam, '')) <> '' AND UPPER(TRIM(COALESCE(subj.exam, ''))) <> 'ABS' THEN ABS(CAST(subj.exam AS {$numType}) - CAST(subj.cbt_obj AS {$numType})) ELSE 0 END > 0.009)";
        } else {
            $conditions[] = $manualExamOrTotal;
        }

        $notOfferingGuard = $hasNotOffering ? "AND COALESCE(subj.not_offering, 0) = 0" : '';
        $subjSql = implode(' OR ', $conditions);

        return "({$srAlias}.computed_at IS NOT NULL OR EXISTS (SELECT 1 FROM {$subjTable} as subj WHERE subj.student_result_id = {$srAlias}.id {$notOfferingGuard} AND ({$subjSql})))";
    }

    public static function applyTeacherEnteredFilter($query, string $srAlias = 'student_results_v2')
    {
        return $query->whereRaw(self::teacherEnteredWhereSql($srAlias));
    }

    public static function applyPendingOrCbtOnlyFilter($query, string $srAlias = 'sr')
    {
        $sql = self::teacherEnteredWhereSql($srAlias);

        return $query->where(function ($q) use ($srAlias, $sql) {
            $q->whereNull("{$srAlias}.id")
              ->orWhereRaw("NOT ({$sql})");
        });
    }
}
