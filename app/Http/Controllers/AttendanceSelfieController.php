<?php

namespace App\Http\Controllers;

use App\Models\EmployeeAttendance;
use App\Models\User;
use App\Services\DailyAttendanceMonitoringService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AttendanceSelfieController extends Controller
{
    /** @var array<string,string> */
    private const ALLOWED_MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __invoke(
        Request $request,
        EmployeeAttendance $attendance,
        string $type,
        DailyAttendanceMonitoringService $service,
    ): StreamedResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $service->sessionDetail($actor, $attendance->id);

        $metadata = match ($type) {
            'check-in' => [
                'disk' => $attendance->check_in_selfie_disk,
                'path' => $attendance->check_in_selfie_path,
                'mime_type' => $attendance->check_in_selfie_mime_type,
                'deleted_at' => $attendance->check_in_selfie_deleted_at,
            ],
            'check-out' => [
                'disk' => $attendance->check_out_selfie_disk,
                'path' => $attendance->check_out_selfie_path,
                'mime_type' => $attendance->check_out_selfie_mime_type,
                'deleted_at' => $attendance->check_out_selfie_deleted_at,
            ],
            default => abort(404),
        };
        $expectedDisk = (string) config('attendance.selfie.disk', 'local');
        $path = $metadata['path'];
        $disk = $metadata['disk'];

        abort_unless(
            $metadata['deleted_at'] === null
                && is_string($path)
                && is_string($disk)
                && $disk === $expectedDisk
                && $this->isManagedPath($path),
            404,
        );

        $storage = Storage::disk($disk);

        try {
            abort_unless($storage->exists($path), 404);
            $detectedMime = $storage->mimeType($path);
        } catch (Throwable) {
            abort(404);
        }

        abort_unless(
            is_string($detectedMime)
                && isset(self::ALLOWED_MIME_EXTENSIONS[$detectedMime])
                && $metadata['mime_type'] === $detectedMime,
            404,
        );

        $filename = 'selfie-absensi-'.$attendance->id.'-'.$type.'.'.self::ALLOWED_MIME_EXTENSIONS[$detectedMime];

        return $storage->response($path, $filename, [
            'Content-Type' => $detectedMime,
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function isManagedPath(string $path): bool
    {
        $prefix = trim((string) config('attendance.selfie.prefix', 'attendance/selfies'), '/').'/';

        return str_starts_with($path, $prefix)
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\')
            && ! str_contains($path, "\0");
    }
}
