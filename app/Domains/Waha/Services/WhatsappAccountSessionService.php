<?php

namespace App\Domains\Waha\Services;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Validation\ValidationException;
use Throwable;

class WhatsappAccountSessionService
{
    public function __construct(
        private readonly WahaGatewayInterface $gateway,
    ) {}

    public function createAccount(
        User $actor,
        string $label,
        string $sessionName,
        ?string $expectedPhoneE164 = null,
        ?string $ipAddress = null,
    ): WhatsappAccount {
        $account = WhatsappAccount::create([
            'label' => $label,
            'waha_session_name' => $sessionName,
            'expected_phone_e164' => $expectedPhoneE164,
            'connection_status' => WhatsappAccount::STATUS_STARTING,
            'requires_manual_verification' => true,
        ]);

        try {
            $info = $this->gateway->createAndStartSession($sessionName);
            $account->update([
                'connection_status' => $info->status,
                'connected_wa_id' => $info->connectedWaId,
                'connected_phone_e164' => $info->connectedPhoneE164,
                'last_seen_at' => now('UTC'),
            ]);
        } catch (Throwable) {
            $account->update(['connection_status' => WhatsappAccount::STATUS_DISCONNECTED]);
        }

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'account.created',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'waha_session_name' => $sessionName,
                'expected_phone_e164' => $expectedPhoneE164,
            ],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $account->refresh();
    }

    public function fetchQrCode(User $actor, WhatsappAccount $account, ?string $ipAddress = null): WahaQrCode
    {
        $qr = $this->gateway->getQrCode($account->waha_session_name);

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'session.qr_viewed',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'waha_session_name' => $account->waha_session_name,
                'mime_type' => $qr->mimeType,
            ],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $qr;
    }

    public function syncSessionStatus(WhatsappAccount $account, ?User $actor = null, ?string $ipAddress = null): WhatsappAccount
    {
        $info = $this->gateway->getSession($account->waha_session_name);

        if (
            $info->status === WhatsappAccount::STATUS_WORKING
            && $account->expected_phone_e164 !== null
            && $info->connectedPhoneE164 !== null
            && $info->connectedPhoneE164 !== $account->expected_phone_e164
        ) {
            try {
                $this->gateway->stopSession($account->waha_session_name);
            } catch (Throwable) {
                // Always persist identity_mismatch lock even if stopSession fails.
            }

            try {
                $this->gateway->logoutSession($account->waha_session_name);
            } catch (Throwable) {
                // Best-effort cleanup of wrong-phone credentials in WAHA.
            }

            $account->update([
                'connection_status' => WhatsappAccount::STATUS_IDENTITY_MISMATCH,
                'connected_wa_id' => $info->connectedWaId,
                'connected_phone_e164' => $info->connectedPhoneE164,
                'requires_manual_verification' => true,
                'last_seen_at' => now('UTC'),
            ]);

            AuditLog::create([
                'actor_user_id' => $actor?->id,
                'whatsapp_account_id' => $account->id,
                'action' => 'session.identity_mismatch',
                'subject_type' => WhatsappAccount::class,
                'subject_id' => $account->id,
                'metadata' => [
                    'expected_phone_e164' => $account->expected_phone_e164,
                    'connected_phone_e164' => $info->connectedPhoneE164,
                ],
                'ip_address' => $ipAddress,
                'created_at' => now('UTC'),
            ]);

            return $account->refresh();
        }

        // If WAHA reports WORKING without a verifiable phone when expected_phone_e164 is set, preserve manual lock.
        $requiresVerification = $account->requires_manual_verification;
        $nextStatus = $info->status;

        if (
            $info->status === WhatsappAccount::STATUS_WORKING
            && $account->expected_phone_e164 !== null
            && $info->connectedPhoneE164 === null
        ) {
            $requiresVerification = true;
        }

        // Preserve identity_mismatch lock across stopped/disconnected sync polls so wrong-phone webhook blocking never drops.
        if ($account->connection_status === WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
            $verifiedMatchingPhone = $info->status === WhatsappAccount::STATUS_WORKING
                && $account->expected_phone_e164 !== null
                && $info->connectedPhoneE164 === $account->expected_phone_e164;

            if (! $verifiedMatchingPhone) {
                $nextStatus = WhatsappAccount::STATUS_IDENTITY_MISMATCH;
                $requiresVerification = true;
            }
        }

        // Crucially NEVER clear requires_manual_verification automatically during sync.
        $account->update([
            'connection_status' => $nextStatus,
            'connected_wa_id' => $info->connectedWaId ?? $account->connected_wa_id,
            'connected_phone_e164' => $info->connectedPhoneE164 ?? $account->connected_phone_e164,
            'requires_manual_verification' => $requiresVerification,
            'last_seen_at' => now('UTC'),
        ]);

        return $account->refresh();
    }

    public function confirmAndActivate(User $actor, WhatsappAccount $account, ?string $ipAddress = null): WhatsappAccount
    {
        // Always sync live status from WAHA first so stale post-restore DB rows cannot bypass verification.
        try {
            $account = $this->syncSessionStatus($account, $actor, $ipAddress);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'session' => 'Gagal memverifikasi status sesi secara langsung ke WAHA.',
            ]);
        }

        if ($account->connection_status !== WhatsappAccount::STATUS_WORKING || $account->connected_phone_e164 === null) {
            throw ValidationException::withMessages([
                'session' => 'Sesi harus berstatus WORKING dengan nomor WhatsApp terdeteksi sebelum diaktifkan.',
            ]);
        }

        if (
            $account->expected_phone_e164 !== null
            && $account->expected_phone_e164 !== $account->connected_phone_e164
        ) {
            throw ValidationException::withMessages([
                'session' => 'Identitas nomor tersambung tidak cocok dengan nomor bisnis yang diharapkan.',
            ]);
        }

        $account->update([
            'expected_phone_e164' => $account->connected_phone_e164,
            'requires_manual_verification' => false,
        ]);

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'session.verified_and_activated',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'verified_phone_e164' => $account->connected_phone_e164,
            ],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $account->refresh();
    }

    public function reconnectSession(User $actor, WhatsappAccount $account, ?string $ipAddress = null): WhatsappAccount
    {
        // If session was mismatched or failed, wipe stale/wrong-phone WAHA auth state before recreating.
        if (in_array($account->connection_status, [
            WhatsappAccount::STATUS_IDENTITY_MISMATCH,
            WhatsappAccount::STATUS_FAILED,
        ], true)) {
            try {
                $this->gateway->logoutSession($account->waha_session_name);
            } catch (Throwable) {
                // Proceed to recreate session even if old session is already gone.
            }
        }

        $info = $this->gateway->createAndStartSession($account->waha_session_name);

        $account->update([
            'connection_status' => $info->status,
            'connected_wa_id' => $info->connectedWaId,
            'connected_phone_e164' => $info->connectedPhoneE164,
            'requires_manual_verification' => true,
            'last_seen_at' => now('UTC'),
        ]);

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'session.reconnected',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'waha_session_name' => $account->waha_session_name,
                'status' => $info->status,
            ],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $account->refresh();
    }

    public function resetSession(User $actor, WhatsappAccount $account, ?string $ipAddress = null): WhatsappAccount
    {
        try {
            $this->gateway->logoutSession($account->waha_session_name);
        } catch (Throwable) {
            // Proceed to recreate clean WAHA session even if old session was already deleted/revoked.
        }

        $info = $this->gateway->createAndStartSession($account->waha_session_name);

        $account->update([
            'connection_status' => $info->status,
            'connected_wa_id' => null,
            'connected_phone_e164' => null,
            'requires_manual_verification' => true,
            'last_seen_at' => now('UTC'),
        ]);

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'session.reset',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => [
                'waha_session_name' => $account->waha_session_name,
                'status' => $info->status,
            ],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $account->refresh();
    }

    public function logoutAndDisconnect(User $actor, WhatsappAccount $account, ?string $ipAddress = null): WhatsappAccount
    {
        try {
            $this->gateway->logoutSession($account->waha_session_name);
        } catch (Throwable) {
            // Proceed to lock local state even if WAHA session already stopped.
        }

        $account->update([
            'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
            'connected_wa_id' => null,
            'connected_phone_e164' => null,
            'requires_manual_verification' => true,
        ]);

        AuditLog::create([
            'actor_user_id' => $actor->id,
            'whatsapp_account_id' => $account->id,
            'action' => 'session.logged_out',
            'subject_type' => WhatsappAccount::class,
            'subject_id' => $account->id,
            'metadata' => ['waha_session_name' => $account->waha_session_name],
            'ip_address' => $ipAddress,
            'created_at' => now('UTC'),
        ]);

        return $account->refresh();
    }
}
