<?php

namespace App\Domains\Waha\Http\Controllers;

use App\Domains\Waha\Services\WhatsappAccountSessionService;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class WhatsappAccountController extends Controller
{
    public function __construct(
        private readonly WhatsappAccountSessionService $sessionService,
    ) {}

    public function index(): Response
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $accounts = WhatsappAccount::query()
            ->with('assignedAdmins:id,name,email')
            ->orderBy('label')
            ->get()
            ->map(fn (WhatsappAccount $a): array => [
                'id' => $a->id,
                'label' => $a->label,
                'waha_session_name' => $a->waha_session_name,
                'expected_phone_e164' => $a->expected_phone_e164,
                'connected_phone_e164' => $a->connected_phone_e164,
                'connection_status' => $a->connection_status,
                'requires_manual_verification' => $a->requires_manual_verification,
                'can_send_outbound' => $a->canSendOutbound(),
                'last_seen_at' => $a->last_seen_at?->toIso8601String(),
                'assigned_admin_ids' => $a->assignedAdmins->pluck('id')->values()->all(),
                'broadcast_delay_min_sec' => $a->broadcast_delay_min_sec,
                'broadcast_delay_max_sec' => $a->broadcast_delay_max_sec,
                'broadcast_batch_size' => $a->broadcast_batch_size,
                'broadcast_batch_cooldown_min_sec' => $a->broadcast_batch_cooldown_min_sec,
                'broadcast_batch_cooldown_max_sec' => $a->broadcast_batch_cooldown_max_sec,
                'broadcast_hourly_limit' => $a->broadcast_hourly_limit,
                'broadcast_daily_limit' => $a->broadcast_daily_limit,
                'broadcast_window_start' => substr((string) ($a->broadcast_window_start ?: '08:00:00'), 0, 5),
                'broadcast_window_end' => substr((string) ($a->broadcast_window_end ?: '20:30:00'), 0, 5),
                'broadcast_circuit_breaker_threshold' => $a->broadcast_circuit_breaker_threshold,
            ]);

        $admins = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'is_active']);

        return Inertia::render('Accounts/Index', [
            'accounts' => $accounts,
            'admins' => $admins,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'waha_session_name' => ['required', 'string', 'regex:/^[a-z0-9_-]{3,64}$/', 'unique:whatsapp_accounts,waha_session_name'],
            'expected_phone_e164' => ['nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
        ]);

        $this->sessionService->createAccount(
            actor: $request->user(),
            label: $data['label'],
            sessionName: $data['waha_session_name'],
            expectedPhoneE164: $data['expected_phone_e164'] ?? null,
            ipAddress: $request->ip(),
        );

        return redirect()->route('accounts.index')->with('success', 'Akun WhatsApp berhasil dibuat. Pindai QR untuk menautkan perangkat.');
    }

    public function qr(Request $request, WhatsappAccount $account): JsonResponse
    {
        Gate::authorize('viewQr', $account);

        try {
            $qr = $this->sessionService->fetchQrCode($request->user(), $account, $request->ip());
        } catch (Throwable) {
            return response()->json(['message' => 'QR belum tersedia dari WAHA. Pastikan sesi berstatus SCAN_QR.'], 503);
        }

        return response()->json([
            'mime_type' => $qr->mimeType,
            'base64_data' => $qr->base64Data,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function sync(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        try {
            $synced = $this->sessionService->syncSessionStatus($account, $request->user(), $request->ip());
        } catch (Throwable) {
            return back()->with('error', 'Gagal menyinkronkan status sesi dari WAHA.');
        }

        if ($synced->connection_status === WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
            return back()->with('error', 'PERINGATAN: Nomor WhatsApp tersambung tidak sesuai dengan nomor terdaftar. Sesi dihentikan otomatis.');
        }

        return back()->with('success', 'Status sesi berhasil disinkronkan.');
    }

    public function verify(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('verify', $account);

        $this->sessionService->confirmAndActivate($request->user(), $account, $request->ip());

        return back()->with('success', 'Identitas nomor terverifikasi dan pengiriman aktif.');
    }

    public function start(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        try {
            $this->sessionService->reconnectSession($request->user(), $account, $request->ip());
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal memulai ulang sesi WAHA: '.$e->getMessage());
        }

        return back()->with('success', 'Sesi WAHA dimulai ulang. Tunggu 2–3 detik lalu klik Tampilkan QR.');
    }

    public function reset(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        try {
            $this->sessionService->resetSession($request->user(), $account, $request->ip());
        } catch (Throwable $e) {
            return back()->with('error', 'Gagal mereset sesi WAHA: '.$e->getMessage());
        }

        return back()->with('success', 'Sesi WAHA lama dihapus bersih & sesi baru dibuat. Klik Tampilkan QR untuk scan ulang.');
    }

    public function logout(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $this->sessionService->logoutAndDisconnect($request->user(), $account, $request->ip());

        return back()->with('success', 'Sesi WhatsApp telah diputuskan dan dibersihkan dari WAHA.');
    }

    public function syncAdmins(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('assignAdmins', $account);

        $data = $request->validate([
            'admin_ids' => ['present', 'array'],
            'admin_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $validAdminIds = User::query()
            ->where('role', User::ROLE_ADMIN)
            ->whereIn('id', $data['admin_ids'])
            ->pluck('id')
            ->all();

        $account->assignedAdmins()->sync($validAdminIds);

        AuditLog::create([
            'actor_user_id' => $request->user()->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'account.admins_assigned',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => ['admin_ids' => $data['admin_ids']],
            'ip_address' => $request->ip(),
            'created_at' => now('UTC'),
        ]);

        return back()->with('success', 'Penugasan admin untuk nomor ini diperbarui.');
    }

    public function updatePacing(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $data = $request->validate([
            'broadcast_delay_min_sec' => ['required', 'integer', 'min:15', 'max:300'],
            'broadcast_delay_max_sec' => ['required', 'integer', 'gte:broadcast_delay_min_sec', 'max:600'],
            'broadcast_batch_size' => ['required', 'integer', 'min:5', 'max:50'],
            'broadcast_batch_cooldown_min_sec' => ['required', 'integer', 'min:180', 'max:3600'],
            'broadcast_batch_cooldown_max_sec' => ['required', 'integer', 'gte:broadcast_batch_cooldown_min_sec', 'max:7200'],
            'broadcast_hourly_limit' => ['required', 'integer', 'min:5', 'max:120'],
            'broadcast_daily_limit' => ['nullable', 'integer', 'min:0', 'max:50000'],
            'broadcast_window_start' => ['required', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/'],
            'broadcast_window_end' => ['required', 'string', 'regex:/^(?:(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?|24:00(?::00)?)$/'],
            'broadcast_circuit_breaker_threshold' => ['required', 'integer', 'min:2', 'max:10'],
        ]);

        $startNorm = strlen($data['broadcast_window_start']) === 5 ? $data['broadcast_window_start'].':00' : $data['broadcast_window_start'];
        $endNorm = strlen($data['broadcast_window_end']) === 5 ? $data['broadcast_window_end'].':00' : $data['broadcast_window_end'];

        if (strcmp($startNorm, $endNorm) >= 0) {
            return back()->withErrors(['broadcast_window_end' => 'Jam selesai kirim harus lebih besar dari jam mulai kirim.']);
        }

        $account->update([
            'broadcast_delay_min_sec' => (int) $data['broadcast_delay_min_sec'],
            'broadcast_delay_max_sec' => (int) $data['broadcast_delay_max_sec'],
            'broadcast_batch_size' => (int) $data['broadcast_batch_size'],
            'broadcast_batch_cooldown_min_sec' => (int) $data['broadcast_batch_cooldown_min_sec'],
            'broadcast_batch_cooldown_max_sec' => (int) $data['broadcast_batch_cooldown_max_sec'],
            'broadcast_hourly_limit' => (int) $data['broadcast_hourly_limit'],
            'broadcast_daily_limit' => (int) ($data['broadcast_daily_limit'] ?? 0),
            'broadcast_window_start' => $startNorm,
            'broadcast_window_end' => $endNorm,
            'broadcast_circuit_breaker_threshold' => (int) $data['broadcast_circuit_breaker_threshold'],
        ]);

        AuditLog::create([
            'actor_user_id' => $request->user()->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'account.pacing_updated',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'delay' => "{$data['broadcast_delay_min_sec']}-{$data['broadcast_delay_max_sec']}s",
                'batch_size' => (int) $data['broadcast_batch_size'],
                'cooldown' => "{$data['broadcast_batch_cooldown_min_sec']}-{$data['broadcast_batch_cooldown_max_sec']}s",
                'hourly_limit' => (int) $data['broadcast_hourly_limit'],
                'daily_limit' => (int) ($data['broadcast_daily_limit'] ?? 0),
                'window' => "{$startNorm}-{$endNorm}",
                'circuit_breaker' => (int) $data['broadcast_circuit_breaker_threshold'],
            ],
            'ip_address' => $request->ip(),
            'created_at' => now('UTC'),
        ]);

        return back()->with('success', 'Pengaturan Pacing & Kuota pengiriman berhasil diperbarui.');
    }
}
