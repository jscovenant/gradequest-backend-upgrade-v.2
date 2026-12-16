<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CbtExamSchedule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'exam_date' => 'date:Y-m-d',
    ];

    public function getExamDateAttribute($value): ?string
    {
        if (! $value) {
            return null;
        }

        return substr((string) $value, 0, 10);
    }

    public function startDateTime(string $tz = 'Africa/Lagos'): ?Carbon
    {
        $date = $this->exam_date;
        if (! $date) {
            return null;
        }
        $time = $this->starts_at ? substr((string) $this->starts_at, 0, 8) : '00:00:00';

        return Carbon::parse("{$date} {$time}", $tz);
    }

    public function endDateTime(string $tz = 'Africa/Lagos'): ?Carbon
    {
        $date = $this->exam_date;
        if (! $date) {
            return null;
        }
        $time = $this->ends_at ? substr((string) $this->ends_at, 0, 8) : '23:59:59';

        return Carbon::parse("{$date} {$time}", $tz);
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CbtExam::class, 'exam_id');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(SchoolSetting::class, 'school_id');
    }
}
