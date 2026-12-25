<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ThrItem extends Model
{
    protected $fillable = [
        'thr_transaction_id', 'payroll_component_id', 'component_key',
        'component_code', 'component_name', 'sort_order', 'amount',
    ];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<ThrTransaction, $this> */
    public function thrTransaction(): BelongsTo
    {
        return $this->belongsTo(ThrTransaction::class);
    }

    /** @return BelongsTo<PayrollComponent, $this> */
    public function payrollComponent(): BelongsTo
    {
        return $this->belongsTo(PayrollComponent::class);
    }
}
