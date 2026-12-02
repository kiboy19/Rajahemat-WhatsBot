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
        } catch (Throwable) {
            return back()->with('error', 'Gagal memulai ulang sesi WAHA.');
        }

        return back()->with('success', 'Sesi WAHA dimulai ulang. Pindai QR lalu konfirmasi identitas nomor.');
    }

    public function logout(Request $request, WhatsappAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $this->sessionService->logoutAndDisconnect($request->user(), $account, $request->ip());

        return back()->with('success', 'Sesi WhatsApp telah diputuskan.');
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
}
