<?php

namespace App\Models;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use Database\Factories\PayrollItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollItem extends Model
{
    /** @use HasFactory<PayrollItemFactory> */
    use HasFactory;

    protected $fillable = [
        'payroll_id',
        'payroll_component_id',
        'component_code',
        'component_name',
        'component_type',
        'calculation_method',
        'sort_order',
        'tu_can_input_quantity',
        'quantity',
        'rate',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'component_type' => PayrollComponentType::class,
            'calculation_method' => PayrollCalculationMethod::class,
            'sort_order' => 'integer',
            'tu_can_input_quantity' => 'boolean',
            'quantity' => 'decimal:2',
            'rate' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Payroll, $this> */
    public function payroll(): BelongsTo
    {
        return $this->belongsTo(Payroll::class);
    }

    /** @return BelongsTo<PayrollComponent, $this> */
    public function payrollComponent(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class);
    }
}
