<?php

namespace App\Domains\Waha\Http\Controllers;

use App\Domains\Waha\Jobs\ProcessWahaEventJob;
use App\Domains\Waha\Services\WahaPayloadNormalizer;
use App\Http\Controllers\Controller;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WahaWebhookController extends Controller
{
    public function __construct(
        private readonly WahaPayloadNormalizer $normalizer,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $decoded = json_decode($request->getContent(), true);
        $rawPayload = is_array($decoded) ? $decoded : [];

        $normalized = $this->normalizer->normalize($rawPayload);

        $account = $normalized->sessionName !== ''
            ? WhatsappAccount::query()->where('waha_session_name', $normalized->sessionName)->first()
            : null;

        $status = $this->determineInitialStatus($account, $normalized->isIgnored);

        $inserted = WebhookEvent::query()->insertOrIgnore([
            'whatsapp_account_id' => $account?->id,
            'waha_session_name' => $normalized->sessionName !== '' ? $normalized->sessionName : 'unknown',
            'event_type' => $normalized->eventType,
            'dedup_key' => $normalized->dedupKey,
            'payload_meta' => json_encode($normalized->toSafeMetadata(), JSON_THROW_ON_ERROR),
            'processing_status' => $status,
            'received_at' => now('UTC'),
        ]);

        if ($inserted === 0) {
            return response()->json(['status' => 'duplicate']);
        }

        if ($status === WebhookEvent::STATUS_RECEIVED) {
            $eventId = (int) WebhookEvent::query()
                ->where('dedup_key', $normalized->dedupKey)
                ->value('id');

            ProcessWahaEventJob::dispatch($eventId, $normalized)->onQueue('inbound');
        }

        return response()->json(['status' => $status]);
    }

    private function determineInitialStatus(?WhatsappAccount $account, bool $isIgnored): string
    {
        if ($account !== null && $account->connection_status === WhatsappAccount::STATUS_IDENTITY_MISMATCH) {
            return WebhookEvent::STATUS_IGNORED_IDENTITY_MISMATCH;
        }

        if ($isIgnored) {
            return WebhookEvent::STATUS_IGNORED;
        }

        return WebhookEvent::STATUS_RECEIVED;
    }
}
