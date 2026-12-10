<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\AgentRelease;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReleaseDownloadController extends Controller
{
    public function __invoke(AgentRelease $release): StreamedResponse
    {
        abort_unless($release->active && Storage::disk('local')->exists($release->path), 404);

        return Storage::disk('local')->download($release->path, basename($release->path), [
            'Content-Type' => 'application/octet-stream',
            'X-Gatekin-Sha256' => $release->sha256,
        ]);
    }
}
