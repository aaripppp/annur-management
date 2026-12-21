<?php

namespace App\Enums;

enum AttendanceSource: string
{
    case RegularSchedule = 'regular_schedule';

    case SelectedShift = 'selected_shift';
}
