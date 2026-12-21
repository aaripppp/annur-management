<?php

namespace App\Models;

use Database\Factories\EmployeeUnitFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class EmployeeUnit extends Model
{
    /** @use HasFactory<EmployeeUnitFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'school_unit_id',
        'effective_from',
        'effective_until',
        'is_primary',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'effective_until' => 'date',
            'is_primary' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (EmployeeUnit $assignment): void {
            if ($assignment->effective_until !== null && ! $assignment->effective_until->gt($assignment->effective_from)) {
                throw new InvalidArgumentException('Tanggal akhir penempatan harus setelah tanggal mulai.');
            }
        });
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }
}
