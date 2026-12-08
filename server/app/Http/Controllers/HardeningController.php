<?php

namespace App\Http\Controllers;

use App\Models\Computer;
use App\Support\Hardening;
use Inertia\Inertia;
use Inertia\Response;

class HardeningController extends Controller
{
    public function index(): Response
    {
        $computers = Computer::orderBy('hostname')->get()->map(fn (Computer $c) => [
            'id' => $c->id,
            'hostname' => $c->hostname,
            'os' => $c->os,
            'results' => Hardening::results($c->hardening),
            'reported' => $c->hardening !== null,
        ]);

        return Inertia::render('hardening/index', [
            'checks' => collect(Hardening::definitions())->map(fn (array $d, string $key) => ['key' => $key, ...$d])->values(),
            'computers' => $computers,
        ]);
    }
}
