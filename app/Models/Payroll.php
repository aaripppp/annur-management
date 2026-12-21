<?php

namespace App\Models;

use App\Enums\PayrollPaymentStatus;
use App\Enums\PayrollStatus;
use Database\Factories\PayrollFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payroll extends Model
{
    /** @use HasFactory<PayrollFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'period_year',
        'period_month',
        'period_start_date',
        'period_end_date',
        'employee_number',
        'employee_name',
        'position',
        'employee_joined_at',
        'primary_unit_id',
        'primary_unit_code',
        'primary_unit_name',
        'status',
        'payment_status',
        'total_earnings',
        'total_deductions',
        'net_amount',
        'bank_name',
        'bank_account_number',
        'bank_account_holder_name',
        'bank_snapshot_at',
        'finalized_at',
        'finalized_by',
        'paid_at',
        'paid_by',
        'published_at',
        'published_by',
    ];

    protected $hidden = [
        'bank_account_number',
        'bank_account_holder_name',
    ];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer',
            'period_month' => 'integer',
            'period_start_date' => 'date',
            'period_end_date' => 'date',
            'employee_joined_at' => 'date',
            'status' => PayrollStatus::class,
            'payment_status' => PayrollPaymentStatus::class,
            'total_earnings' => 'decimal:2',
            'total_deductions' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'bank_account_number' => 'encrypted',
            'bank_account_holder_name' => 'encrypted',
            'bank_snapshot_at' => 'datetime',
            'finalized_at' => 'datetime',
            'paid_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<SchoolUnit, $this> */
    public function primaryUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class, 'primary_unit_id');
    }

    /** @return HasMany<PayrollItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
