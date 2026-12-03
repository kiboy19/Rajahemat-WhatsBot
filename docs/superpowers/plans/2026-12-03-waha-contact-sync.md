# WAHA Contact Sync (Preview & Select) Implementation Plan

> **For agentic workers:** Implementing inline task-by-task using TDD (RED → GREEN → VERIFY) with frequent commits.

**Goal:** Enable Owners to extract/sync contacts from connected WAHA GOWS WhatsApp sessions (Saved Contacts, 1-on-1 Chats, or Both) via a 2-step Preview & Select flow backed by 30-minute Redis cache, plus server-side pagination on `/contacts`.

**Architecture:** Segregate directory read endpoints (`listContacts`, `listChats`, `listLids`) into `WahaContactDirectoryInterface` implemented by `WahaHttpClient` (leaving existing `WahaGatewayInterface` fakes untouched). `WahaContactSyncService` handles WAHA pagination, filtering (groups/broadcasts/self/unresolved `@lid`), E.164 deduplication, DB matching, Redis preview caching (`waha_contact_sync:{token}`, TTL 30m), and transactional chunked commits preserving `opted_out` compliance. `ContactController` exposes Owner-only preview/commit routes and paginates `/contacts` (50/page); `WahaSyncModal.tsx` renders the searchable/filterable selection UI.

**Tech Stack:** Laravel 13, PHP 8.4, PostgreSQL 16, Redis 7 (`Cache`), Inertia.js v3, React 19, TypeScript, Tailwind CSS v4.

**Spec:** `docs/superpowers/specs/2026-12-03-waha-contact-sync-design.md`

## Global Constraints
- Owner-only (`ContactPolicy::manage`); Admin receives `403`.
- Only accounts with `canSendOutbound()` (`connection_status === 'working' && !requires_manual_verification`) may sync.
- Zero new database migrations/tables; add `ContactConsent::SOURCE_WAHA_SYNC = 'waha_sync'`.
- Hard compliance guard: `opted_out` contacts MUST NEVER be flipped to `opted_in`.
- Hard cap: 5,000 unique valid contacts per preview; pagination loop guard against non-paginating WAHA versions.
- Never log raw PII (names/phones) or `WAHA_API_KEY`.
- Preserve `contacts` Inertia prop as array of rows; add sibling `pagination` prop so existing tests stay green.

## Review Focus
1. **WAHA ignoring `offset` query param:** If a WAHA GOWS build returns the same page repeatedly for `offset=0, 500`, the loop must detect identical page signatures and stop instead of looping forever.
2. **Existing `@lid` contact upgraded safely without unique-key collision:** If an account already has an unmerged `@lid` contact AND a separate phone contact for the same person, commit must match the phone contact and never collide on `unique(whatsapp_account_id, phone_e164)`.
3. **Cross-user / cross-account `sync_token` replay (IDOR):** Committing a `sync_token` created by Owner A from Owner B, or passing a different `whatsapp_account_id`, or reusing an already-committed token, must be rejected.
4. **WAHA `listLids` returning `404` or `isMyContact` omitted:** Sync must degrade gracefully (`listLids` returns `[]`; `isMyContact === null` treated as allowed for `contacts` source, while explicit `false` is skipped).
5. **Opted-out contact forced in `selected_keys`:** Even if a tampered request includes an `opted_out` contact key with `mark_opted_in=true`, backend must keep `opted_out` untouched and increment `skipped_opted_out`.

---

### Task 1: WAHA Contact Directory Contract, DTOs, and `WahaHttpClient` Implementation
- Create: `app/Domains/Waha/Contracts/WahaContactDirectoryInterface.php`
- Create: `app/Domains/Waha/Data/WahaContactEntry.php`, `WahaChatEntry.php`, `WahaLidMapping.php`
- Modify: `app/Domains/Waha/Services/WahaHttpClient.php`, `app/Providers/AppServiceProvider.php`
- Test: `tests/Unit/Domains/Waha/WahaHttpClientTest.php` (unit tests for `listContacts`, `listChats`, `listLids`, 404 tolerance, API key redaction, `_serialized` ID fallback)

### Task 2: `WahaContactSyncService` (Preview + Redis Cache + Transactional Commit)
- Modify: `app/Models/ContactConsent.php` (add `SOURCE_WAHA_SYNC = 'waha_sync'`)
- Create: `app/Domains/Contacts/Data/WahaSyncPreviewItem.php`, `WahaSyncPreviewResult.php`, `WahaSyncCommitResult.php`
- Create: `app/Domains/Contacts/Services/WahaContactSyncService.php`
- Test: `tests/Feature/Domains/Contacts/WahaContactSyncTest.php` (all preview/commit rules, Review Focus items 1–5)

### Task 3: `ContactController`, Routes, and `/contacts` Pagination
- Modify: `routes/web.php` (`POST /contacts/waha-sync/preview` with `throttle:10,1`, `POST /contacts/waha-sync/commit`)
- Modify: `app/Domains/Contacts/Http/Controllers/ContactController.php` (`previewWahaSync`, `commitWahaSync`, `paginate(50)->withQueryString()` + `pagination` prop + `can_sync` + `syncSummary`)
- Test: HTTP feature tests in `tests/Feature/Domains/Contacts/WahaContactSyncTest.php` (RBAC 403 for Admin, Owner preview JSON + commit redirect/flash, pagination page 1/2, existing `ContactsAndCampaignsHttpTest` green)

### Task 4: Contacts Frontend UI (`WahaSyncModal.tsx` + `Contacts/Index.tsx` + Pagination)
- Create: `resources/js/Components/Contacts/WahaSyncModal.tsx`
- Modify: `resources/js/Pages/Contacts/Index.tsx` (WAHA sync card, modal trigger, `syncSummary` banner, pagination bar, `waha_sync` consent source display)
- Verify: `npx.cmd tsc --noEmit`, `npm.cmd run build`

### Task 5: Full Verification, Branch Review, & Merge to `main`
- Run full test suite `php artisan test --do-not-cache-result`
- Run `npx.cmd tsc --noEmit` & `npm.cmd run build`
- Perform final code review check, merge to `main`, verify clean `main`.
