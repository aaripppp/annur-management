<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class AttendanceSessionTargetResolution
{
    public const STATE_RESOLVED = 'resolved';

    public const STATE_NO_SCHEDULE = 'no_schedule';

    public const STATE_SELECTED_SHIFT_UNRESOLVED = 'selected_shift_unresolved';

    /**
     * @param  list<ResolvedAttendanceSessionTarget>  $targets
     */
    public function __construct(
        public int $employeeId,
        public CarbonImmutable $workDate,
        public string $state,
        public array $targets,
    ) {
        if (! in_array($state, [
            self::STATE_RESOLVED,
            self::STATE_NO_SCHEDULE,
            self::STATE_SELECTED_SHIFT_UNRESOLVED,
        ], true)) {
            throw new InvalidArgumentException('State resolusi target sesi tidak valid.');
        }

        if (($state === self::STATE_RESOLVED) !== ($targets !== [])) {
            throw new InvalidArgumentException('State resolved harus memiliki target dan state lainnya harus kosong.');
        }

        $identityKeys = [];

        foreach ($targets as $resolvedTarget) {
            if ($resolvedTarget->target->employeeId !== $employeeId
                || ! $resolvedTarget->target->workDate->isSameDay($workDate)) {
                throw new InvalidArgumentException('Target sesi tidak sesuai pegawai atau tanggal resolusi.');
            }

            $identityKey = $resolvedTarget->target->identityKey();

            if (isset($identityKeys[$identityKey])) {
                throw new InvalidArgumentException('Resolusi target sesi mengandung occurrence duplikat.');
            }

            $identityKeys[$identityKey] = true;
        }
    }

    public function hasTargets(): bool
    {
        return $this->targets !== [];
    }

    public function hasUnresolvedSelectedShiftRequirement(): bool
    {
        return $this->state === self::STATE_SELECTED_SHIFT_UNRESOLVED;
    }
}
