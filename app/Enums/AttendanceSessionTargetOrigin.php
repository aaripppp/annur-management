<?php

namespace App\Enums;

enum AttendanceSessionTargetOrigin: string
{
    case ActualAttendance = 'actual_attendance';

    case ResolvedSchedule = 'resolved_schedule';

    case AssignedRoster = 'assigned_roster';
}
