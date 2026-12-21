<?php

namespace App\Enums;

enum PayrollPaymentStatus: string
{
    case Unpaid = 'unpaid';

    case Paid = 'paid';
}
