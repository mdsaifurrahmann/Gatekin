<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class InstallScriptController extends Controller
{
    public function macos(): Response
    {
        return $this->script('macos.sh', 'text/x-shellscript');
    }

    public function windows(): Response
    {
        return $this->script('windows.ps1', 'text/plain');
    }

    private function script(string $file, string $type): Response
    {
        $body = str_replace(
            '__DOWNLOAD_URL__',
            rtrim((string) config('gatekin.agent_download_url'), '/'),
            (string) file_get_contents(resource_path("install/{$file}")),
        );

        return response($body, 200, [
            'Content-Type' => "{$type}; charset=utf-8",
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
