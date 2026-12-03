<?php

namespace App\Domains\System\Http\Controllers;

use App\Domains\System\Services\SystemHealthService;
use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SystemHealthController extends Controller
{
    public function __construct(
        private readonly SystemHealthService $healthService,
        private readonly WhatsappAccountSessionService $sessionService,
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

        $stats = $this->healthService->syncAllSessions($this->sessionService);

        if ($stats['failed'] > 0) {
            return back()->with(
                'error',
                "Sinkronisasi selesai sebagian: {$stats['synced']} sesi berhasil, {$stats['failed']} sesi gagal dihubungi di WAHA.",
            );
        }

        return back()->with('success', "Sinkronisasi status {$stats['synced']} sesi WAHA berhasil dijalankan.");
    }
}
