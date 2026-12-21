<?php

namespace App\Models;

use Database\Factories\EmployeeBankAccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeBankAccount extends Model
{
    /** @use HasFactory<EmployeeBankAccountFactory> */
    use HasFactory;

    protected $fillable = [
        'employee_id',
        'bank_name',
        'account_number',
        'account_holder_name',
        'is_active',
    ];

    protected $hidden = [
        'account_number',
        'account_holder_name',
    ];

    protected function casts(): array
    {
        return [
            'account_number' => 'encrypted',
            'account_holder_name' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
