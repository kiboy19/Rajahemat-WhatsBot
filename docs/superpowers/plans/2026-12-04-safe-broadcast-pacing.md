# Tahap 1: Safe Broadcast Pacing (5-Layer Outbound Pacing Engine) Implementation Plan

> **For agentic workers:** Implementing inline task-by-task using TDD (RED → GREEN → VERIFY) with frequent commits.

**Goal:** Build the shared 5-layer `OutboundPacingService` (micro-delay triangular jitter, batch cooldown via `next_dispatch_at`, combined per-account hourly/daily quotas, WIB quiet hours, and resumable circuit breaker), integrate it into `Campaigns`, upgrade audience quality (`{nama}`, opt-out footer, `warm_days`, `frequency_cap_days`), and add Dashboard Pacing Presets UI.

**Architecture:** New `app/Domains/Outbound/` domain holds `OutboundPacingService` + DTOs (`PacingPreCheckDecision`, `PostSendPacingPlan`) so Tahap 2 (`GroupForwarding`) plugs into the exact same quota/cooldown/circuit-breaker/lock engine without code duplication. `campaigns.next_dispatch_at` decouples long defers (batch cooldown, hourly wait, overnight WIB wait) from Redis delayed jobs so `campaigns:tick` wakes runs reliably on schedule even across worker restarts.

**Tech Stack:** Laravel 13, PHP 8.4/8.5, PostgreSQL 16, Redis 7, Inertia.js v3, React 19, TypeScript, Tailwind CSS v4.

**Spec:** `docs/superpowers/specs/2026-12-04-safe-pacing-and-group-forwarding-design.md` (Section 5.1)

## Global Constraints
- Owner-only (`WhatsappAccountPolicy::manage`, `CampaignPolicy::manage`).
- Minimum safe pacing floors enforced in validation (`delay_min >= 15`, `batch_size 5..50`, `cooldown_min >= 180`, `hourly 5..120`, `daily 10..500`, `daily >= hourly`).
- Preserve all existing campaign regression tests (R-01..R-12): note existing tests that run campaigns outside WIB `08:00–20:30` or with small delays must stay compatible or explicitly configure account pacing in test setup!
- Never freeze `Carbon::now()` inside `Cache::lock()->block()` tests (use `nowUtc` argument on `OutboundPacingService` and `CampaignOrchestratorService`!).

## Review Focus
1. **Resuming after `circuit_breaker_high_failure_rate`:** `resume()` sets `consecutive_failures = 0` AND `circuit_breaker_reset_at = now('UTC')`; failure rate only counts recipients processed since `circuit_breaker_reset_at` (prevents infinite re-pause loop).
2. **`next_dispatch_at` anti-premature-rekick:** `CampaignOrchestratorService::rekickStalledRunningCampaigns()` MUST NOT dispatch when `next_dispatch_at > now`, AND MUST dispatch due runs once `next_dispatch_at <= now` even if `claimed_at` is older than 120s.
3. **Existing tests running at any wall-clock UTC hour:** Default `broadcast_window_start` / `broadcast_window_end` (`08:00:00`–`20:30:00` WIB) could pause existing `CampaignExecutionAndAckTest` or `CriticalRegressionMatrixTest` when PHPUnit runs at night WIB! Therefore, check how `WhatsappAccount` defaults interact with existing tests (either make quiet hours configurable with `00:00:00`–`24:00:00` opt-in OR update existing campaign test fixtures OR check `testing` behavior — cleanest: keep production defaults `08:00:00`–`20:30:00` on the DB migration and explicitly set `00:00:00`–`24:00:00` in existing unit/feature tests that don't test quiet hours, so production ALWAYS gets safe `08:00–20:30 WIB` by default!).
4. **Daily quota `DEFER` until tomorrow `broadcast_window_start` WIB** vs **Circuit Breaker `PAUSE`**: Daily quota sets `next_dispatch_at` to tomorrow's `broadcast_window_start` WIB (auto-continues cleanly if `< expires_at`), while Circuit Breaker pauses manually (`status = paused`, pending recipients → `paused`).
5. **Personalization `{nama}` fallback & Opt-Out footer idempotency:** Empty/null `display_name` falls back to `'Kak'`; `{nama}`/`{NAMA}` both replaced; opt-out footer is NOT duplicated if body already mentions `STOP`.

---

### Task 1: Schema Migration & Model Updates (`whatsapp_accounts`, `campaigns`)
- Create: `database/migrations/2026_12_04_500001_add_safe_pacing_columns_to_accounts_and_campaigns.php`
- Modify: `app/Models/WhatsappAccount.php`, `app/Models/Campaign.php`

### Task 2: `OutboundPacingService` & Unit Tests (TDD)
- Create: `app/Domains/Outbound/Data/PacingPreCheckDecision.php`, `PostSendPacingPlan.php`
- Create: `app/Domains/Outbound/Services/OutboundPacingService.php`
- Test: `tests/Unit/Domains/Outbound/OutboundPacingServiceTest.php`

### Task 3: Integrate Pacing + Audience Quality into Campaigns Domain
- Modify: `app/Domains/Campaigns/Services/CampaignLifecycleService.php` (`warm_days`, `frequency_cap_days`, 72h default `expires_at`, `append_opt_out_footer`, `resume()` resets `consecutive_failures` & sets `circuit_breaker_reset_at` & clears `next_dispatch_at`)
- Modify: `app/Domains/Campaigns/Jobs/ProcessCampaignNextRecipientJob.php` (`OutboundPacingService`, `{nama}`, opt-out footer, `next_dispatch_at` long-defer vs short-delay, `consecutive_failures`, `batch_sent_count`)
- Modify: `app/Domains/Campaigns/Services/CampaignOrchestratorService.php` (`next_dispatch_at`-aware wake-up & stall check)
- Test: `tests/Feature/Domains/Campaigns/SafeBroadcastPacingTest.php`

### Task 4: Controllers, Routes, & Frontend UI (Pacing Presets + Warm Filter + Cooldown Status)
- Modify: `routes/web.php` (`PATCH /accounts/{account}/pacing`)
- Modify: `app/Domains/Waha/Http/Controllers/WhatsappAccountController.php` (`updatePacing`, expose pacing fields)
- Modify: `app/Domains/Campaigns/Http/Controllers/CampaignController.php` (`warm_days`, `frequency_cap_days`, `append_opt_out_footer`, expose `next_dispatch_at` & `pacing_status_note` & account pacing summary)
- Create: `resources/js/components/PacingSettingsModal.tsx`
- Modify: `resources/js/pages/Accounts/Index.tsx`, `resources/js/pages/Campaigns/Create.tsx`, `resources/js/pages/Campaigns/Show.tsx`

### Task 5: Full Verification, Branch Review, & Merge Tahap 1 to `main`
- Run full `php artisan test --do-not-cache-result`, `npx.cmd tsc --noEmit`, `npm.cmd run build`
- Review diff, fix any findings, merge to `main`.
