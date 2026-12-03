<?php

namespace App\Domains\System\Http\Controllers;

use App\Domains\System\Services\SystemHealthService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Inertia\Inertia;
use Inertia\Response;

class SystemHealthController extends Controller
{
    public function __construct(
        private readonly SystemHealthService $healthService,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()?->isOwner() === true, 403);

        return Inertia::render('Health/Index', [
            'health' => $this->healthService->snapshot(),
        ]);
    }

    public function syncSessions(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isOwner() === true, 403);

        Artisan::call('waha:sync-health');

        return back()->with('success', 'Sinkronisasi status sesi WAHA selesai dijalankan.');
    }
}
