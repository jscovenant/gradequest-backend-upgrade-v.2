<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CbtQuestion extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'marks' => 'decimal:2',
        'correct_answer' => 'array',
        'metadata' => 'array',
        'sub_questions' => 'array',
    ];

    protected $appends = [
        'diagram_url',
        'sub_questions',
    ];

    public function getDiagramUrlAttribute(): ?string
    {
        $direct = $this->attributes['diagram_url'] ?? null;
        if (is_string($direct) && trim($direct) !== '') {
            return trim($direct);
        }
        $meta = is_array($this->metadata) ? $this->metadata : [];
        $url = $meta['diagram_url'] ?? $meta['image_url'] ?? null;
        if (is_string($url) && trim($url) !== '') {
            return trim($url);
        }
        $html = (string) ($this->question_text ?? '');
        if ($html !== '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public function getSubQuestionsAttribute(): array
    {
        $direct = $this->attributes['sub_questions'] ?? null;
        if (is_array($direct)) {
            return $this->formatSubQuestionsArray($direct);
        }
        if (is_string($direct) && trim($direct) !== '') {
            $decoded = json_decode($direct, true);
            if (is_array($decoded)) {
                return $this->formatSubQuestionsArray($decoded);
            }
        }
        $meta = is_array($this->metadata) ? $this->metadata : [];
        $sub = $meta['sub_questions'] ?? [];
        if (is_string($sub)) {
            $decoded = json_decode($sub, true);
            return is_array($decoded) ? $this->formatSubQuestionsArray($decoded) : [];
        }
        return is_array($sub) ? $this->formatSubQuestionsArray($sub) : [];
    }

    private function formatSubQuestionsArray(array $items): array
    {
        return collect($items)
            ->filter(fn ($item) => is_array($item) && ! empty($item['question_text']))
            ->values()
            ->map(fn ($item, int $index) => [
                'id' => $item['id'] ?? ('sub_' . ($index + 1)),
                'label' => (string) ($item['label'] ?? chr(97 + $index)),
                'question_text' => (string) ($item['question_text'] ?? ''),
                'marks' => (float) ($item['marks'] ?? 0),
                'sort_order' => (int) ($item['sort_order'] ?? ($index + 1)),
            ])
            ->sortBy('sort_order')
            ->values()
            ->all();
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(CbtExam::class, 'exam_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(CbtExamSection::class, 'section_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(CbtQuestionGroup::class, 'question_group_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(CbtQuestionOption::class, 'question_id')->orderBy('sort_order');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(CbtAnswer::class, 'question_id');
    }
}
