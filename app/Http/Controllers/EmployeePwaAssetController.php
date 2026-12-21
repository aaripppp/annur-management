<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EmployeePwaAssetController extends Controller
{
    public function manifest(): Response
    {
        return $this->textFile('pegawai/manifest.webmanifest', 'application/manifest+json; charset=UTF-8');
    }

    public function serviceWorker(): Response
    {
        return $this->textFile('pegawai/sw.js', 'text/javascript; charset=UTF-8', 'no-cache');
    }

    public function offline(): Response
    {
        return $this->textFile('pegawai/offline.html', 'text/html; charset=UTF-8');
    }

    public function icon(string $filename): BinaryFileResponse
    {
        abort_unless(in_array($filename, [
            'icon-192.png',
            'icon-512.png',
            'icon-maskable-512.png',
            'apple-touch-icon.png',
        ], true), 404);

        return response()->file(public_path('pegawai/icons/'.$filename), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function textFile(
        string $relativePath,
        string $contentType,
        string $cacheControl = 'public, max-age=86400',
    ): Response {
        return response(file_get_contents(public_path($relativePath)), 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
