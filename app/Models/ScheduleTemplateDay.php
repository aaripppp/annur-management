<?php

namespace App\Models;

use Database\Factories\ScheduleTemplateDayFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class ScheduleTemplateDay extends Model
{
    /** @use HasFactory<ScheduleTemplateDayFactory> */
    use HasFactory;

    protected $fillable = [
        'schedule_template_id',
        'weekday',
        'is_working_day',
        'school_unit_id',
        'work_shift_id',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'is_working_day' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ScheduleTemplateDay $day): void {
            if ($day->weekday < 1 || $day->weekday > 7) {
                throw new InvalidArgumentException('Hari template harus menggunakan ISO weekday 1 sampai 7.');
            }

            if ($day->is_working_day !== ($day->work_shift_id !== null)) {
                throw new InvalidArgumentException('Hari kerja template wajib memiliki shift dan hari libur tidak boleh memiliki shift.');
            }
        });
    }

    /** @return BelongsTo<ScheduleTemplate, $this> */
    public function scheduleTemplate(): BelongsTo
    {
        return $this->belongsTo(ScheduleTemplate::class);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    /** @return BelongsTo<WorkShift, $this> */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }
}
