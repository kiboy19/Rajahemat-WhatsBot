<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Contracts\OptOutCommandHandlerInterface;
use App\Domains\Automation\Data\AutoReplyDecision;
use App\Domains\Automation\Jobs\SendBotReplyJob;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\KeywordRule;
use App\Models\Message;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AutoReplyEngine
{
    private const STOP_COMMANDS = ['stop', 'berhenti', 'unsub', 'unsubscribe'];

    public function __construct(
        private readonly OptOutCommandHandlerInterface $optOutHandler,
        private readonly AccountConfigPublisher $publisher,
        private readonly ScheduleEvaluator $scheduleEvaluator,
        private readonly MenuNavigator $menuNavigator,
        private readonly KeywordMatcher $keywordMatcher,
    ) {}

    public function evaluateAndQueue(
        WhatsappAccount $account,
        Contact $contact,
        Conversation $conversation,
        Message $inboundMessage,
        bool $deferDispatch = false,
    ): AutoReplyDecision {
        // Stage 1: Eligibility & normalization
        if ($inboundMessage->direction !== Message::DIRECTION_INBOUND || $inboundMessage->sender_type !== Message::SENDER_CUSTOMER) {
            return new AutoReplyDecision('ineligible');
        }

        $normalized = KeywordRule::normalize((string) ($inboundMessage->body ?? ''));
        $stopToken = trim(preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $normalized) ?? '');

        // Stage 2: Opt-out command (runs BEFORE stale, admin mode, and closed hours!)
        if ($stopToken !== '' && in_array($stopToken, self::STOP_COMMANDS, true)) {
            $confirmation = $this->optOutHandler->handleOptOut($account, $contact, $inboundMessage);
            if ($confirmation !== null && $account->canSendOutbound()) {
                return $this->queueBotDecision('opt_out', $account, $conversation, $confirmation, allowInAdminMode: true, deferDispatch: $deferDispatch);
            }

            return new AutoReplyDecision('opt_out');
        }

        // Guard: Account must be able to send and have a published snapshot
        if (! $account->canSendOutbound()) {
            return new AutoReplyDecision('skipped_account_not_ready');
        }

        $snapshot = $this->publisher->getActiveSnapshotPayload($account);
        if ($snapshot === null) {
            return new AutoReplyDecision('skipped_no_published_config');
        }

        // Stage 3: Stale message guard (R-09) & Admin mode silence
        $nowUtc = CarbonImmutable::now('UTC');
        $staleLimitSec = max(1, (int) $account->stale_message_minutes) * 60;
        $msgTime = $inboundMessage->provider_timestamp ?? $nowUtc;
        if (($nowUtc->getTimestamp() - $msgTime->getTimestamp()) > $staleLimitSec) {
            return new AutoReplyDecision('skipped_stale');
        }

        if ($conversation->mode === Conversation::MODE_ADMIN) {
            return new AutoReplyDecision('skipped_admin_mode');
        }

        // Stage 4: Holiday & Out-of-Hours (WIB) with 1-per-closed-window deduplication
        $schedule = $this->scheduleEvaluator->evaluate($snapshot, $nowUtc, $account->timezone ?: 'Asia/Jakarta');
        if (! $schedule->isOpen) {
            if ($schedule->windowKey !== null && $conversation->last_closed_notice_key === $schedule->windowKey) {
                return new AutoReplyDecision('closed_already_notified');
            }

            $conversation->update(['last_closed_notice_key' => $schedule->windowKey]);

            return $this->queueBotDecision($schedule->reason, $account, $conversation, (string) $schedule->replyText, deferDispatch: $deferDispatch);
        }

        // Entering open hours clears previous closed-window dedup key
        if ($conversation->last_closed_notice_key !== null) {
            $conversation->update(['last_closed_notice_key' => null]);
        }

        // Captionless media (empty normalized text) skips directly to Stage 7 controlled fallback
        if ($normalized !== '') {
            // Stage 5: Menu navigation
            $menuResult = $this->menuNavigator->handle($account, $snapshot, $conversation->current_menu_node_id, $normalized);
            if ($menuResult['matched']) {
                return $this->applyActionOutcome(
                    stage: 'menu',
                    account: $account,
                    conversation: $conversation,
                    replyText: (string) $menuResult['reply_text'],
                    nextMenuNodeId: $menuResult['next_menu_node_id'],
                    handoffAdmin: $menuResult['handoff_admin'],
                    deferDispatch: $deferDispatch,
                );
            }

            // Stage 6: Keyword matching
            $keywordResult = $this->keywordMatcher->match($account, $snapshot, $normalized);
            if ($keywordResult !== null) {
                return $this->applyActionOutcome(
                    stage: 'keyword',
                    account: $account,
                    conversation: $conversation,
                    replyText: $keywordResult['reply_text'],
                    nextMenuNodeId: $keywordResult['next_menu_node_id'] ?? $conversation->current_menu_node_id,
                    handoffAdmin: $keywordResult['handoff_admin'],
                    deferDispatch: $deferDispatch,
                );
            }

            // Wrong numeric choice inside an active menu -> show active menu options (counted toward fallback cap)
            if ($menuResult['invalid_numeric_option'] && $menuResult['reply_text'] !== null) {
                return $this->handleFallback($account, $conversation, $nowUtc, $menuResult['reply_text'], $deferDispatch);
            }
        }

        // Stage 7: Controlled fallback with 30-minute anti-spam repeat cap
        $fallbackText = (string) ($snapshot['templates']['fallback_message']
            ?? 'Maaf, pesan Anda belum kami kenali. Ketik MENU untuk melihat pilihan atau ADMIN untuk bantuan.');

        return $this->handleFallback($account, $conversation, $nowUtc, $fallbackText, $deferDispatch);
    }

    private function applyActionOutcome(
        string $stage,
        WhatsappAccount $account,
        Conversation $conversation,
        string $replyText,
        ?int $nextMenuNodeId,
        bool $handoffAdmin,
        bool $deferDispatch = false,
    ): AutoReplyDecision {
        if ($handoffAdmin) {
            $conversation->update([
                'mode' => Conversation::MODE_ADMIN,
                'mode_version' => $conversation->mode_version + 1,
                'current_menu_node_id' => null,
                'consecutive_fallback_count' => 0,
            ]);

            AuditLog::create([
                'whatsapp_account_id' => $account->id,
                'action' => 'conversation.handoff_requested',
                'subject_type' => Conversation::class,
                'subject_id' => $conversation->id,
                'metadata' => ['stage' => $stage],
                'created_at' => now('UTC'),
            ]);

            return $this->queueBotDecision('handoff_admin', $account, $conversation->fresh(), $replyText, allowInAdminMode: true, deferDispatch: $deferDispatch);
        }

        $conversation->update([
            'current_menu_node_id' => $nextMenuNodeId,
            'consecutive_fallback_count' => 0,
        ]);

        return $this->queueBotDecision($stage, $account, $conversation->fresh(), $replyText, deferDispatch: $deferDispatch);
    }

    private function handleFallback(
        WhatsappAccount $account,
        Conversation $conversation,
        CarbonImmutable $nowUtc,
        string $replyText,
        bool $deferDispatch = false,
    ): AutoReplyDecision {
        $limit = max(1, (int) $account->fallback_repeat_limit);
        $withinWindow = $conversation->last_fallback_at !== null
            && ($nowUtc->getTimestamp() - $conversation->last_fallback_at->getTimestamp()) <= 1800;

        $nextCount = $withinWindow ? ($conversation->consecutive_fallback_count + 1) : 1;

        if ($nextCount > $limit) {
            $conversation->update([
                'consecutive_fallback_count' => $nextCount,
                'last_fallback_at' => $nowUtc,
            ]);

            return new AutoReplyDecision('fallback_suppressed');
        }

        $conversation->update([
            'consecutive_fallback_count' => $nextCount,
            'last_fallback_at' => $nowUtc,
        ]);

        return $this->queueBotDecision('fallback', $account, $conversation->fresh(), $replyText, deferDispatch: $deferDispatch);
    }

    private function queueBotDecision(
        string $stage,
        WhatsappAccount $account,
        Conversation $conversation,
        string $replyText,
        bool $allowInAdminMode = false,
        bool $deferDispatch = false,
    ): AutoReplyDecision {
        $msg = DB::transaction(function () use ($account, $conversation, $replyText, $allowInAdminMode, $deferDispatch): Message {
            $now = now('UTC');
            $msg = Message::create([
                'conversation_id' => $conversation->id,
                'whatsapp_account_id' => $account->id,
                'direction' => Message::DIRECTION_OUTBOUND,
                'sender_type' => Message::SENDER_BOT,
                'body' => $replyText,
                'delivery_status' => Message::STATUS_PENDING,
                'provider_timestamp' => $now,
                'created_at' => $now,
            ]);

            $conversation->update([
                'last_message_at' => $now,
                'last_message_preview' => Str::limit(trim($replyText), 240),
            ]);

            if (! $deferDispatch) {
                SendBotReplyJob::dispatch($msg->id, $conversation->mode_version, $allowInAdminMode)
                    ->onQueue('inbound')
                    ->afterCommit();
            }

            return $msg;
        });

        return new AutoReplyDecision(
            stage: $stage,
            outboundMessageId: $msg->id,
            dispatchModeVersion: $deferDispatch ? $conversation->mode_version : null,
            dispatchAllowInAdminMode: $allowInAdminMode,
        );
    }
}
