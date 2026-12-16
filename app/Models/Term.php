<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Term extends Model
{
    protected $guarded = [];

    protected $casts = [
        'archived_at' => 'datetime',
    ];

    protected $appends = ['is_current'];

    public function getIsCurrentAttribute(): bool
    {
        return strtolower((string) ($this->status ?? '')) === 'active';
    }
 
    use BelongsToSchool;
    use HasFactory;

    
     public function feeTypes()
    {
        return $this->hasMany(FeeType::class, 'term_id');
    }
}
