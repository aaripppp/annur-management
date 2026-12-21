<?php

namespace App\Models;

use App\Enums\EmploymentType;
use Database\Factories\ScheduleTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ScheduleTemplate extends Model
{
    /** @use HasFactory<ScheduleTemplateFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'school_unit_id',
        'employment_type',
        'position_hint',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'employment_type' => EmploymentType::class,
            'is_active' => 'boolean',
        ];
    }

    /** @param Builder<ScheduleTemplate> $query */
    public function scopeEligibleForApplication(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    /** @return HasMany<ScheduleTemplateDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(ScheduleTemplateDay::class)->orderBy('weekday');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
