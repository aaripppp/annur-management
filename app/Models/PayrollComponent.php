<?php

namespace App\Models;

use App\Enums\PayrollCalculationMethod;
use App\Enums\PayrollComponentType;
use Database\Factories\PayrollComponentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollComponent extends Model
{
    /** @use HasFactory<PayrollComponentFactory> */
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'type',
        'calculation_method',
        'tu_can_input_quantity',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'type' => PayrollComponentType::class,
            'calculation_method' => PayrollCalculationMethod::class,
            'tu_can_input_quantity' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<EmployeePayrollComponent, $this> */
    public function employeeConfigurations(): HasMany
    {
        return $this->hasMany(EmployeePayrollComponent::class);
    }

    /** @return HasMany<PayrollItem, $this> */
    public function payrollItems(): HasMany
    {
        return $this->hasMany(PayrollItem::class);
    }

    /** @return HasMany<ThrItem, $this> */
    public function thrItems(): HasMany
    {
        return $this->hasMany(ThrItem::class);
    }
}
