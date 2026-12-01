<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Services\ReleaseService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves staged agent installer packages over mTLS (:8443) to authenticated enrolled agents
 * (BUG-08.1, docs/PROTOCOL.md). Filenames are strictly allow-listed and streamed from disk.
 */
class ReleaseController extends Controller
{
    public function show(string $file, ReleaseService $releases): BinaryFileResponse
    {
        abort_unless((bool) preg_match(ReleaseService::FILE_REGEX, $file), 422, 'invalid release filename');

        $path = $releases->resolveReleaseFile($file);
        abort_if($path === null, 404, 'release file not found');

        return response()->file($path, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$file.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
