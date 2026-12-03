<?php

namespace Tests\Feature\Domains\Contacts;

use App\Domains\Contacts\Services\WahaContactSyncService;
use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Domains\Waha\Data\WahaChatEntry;
use App\Domains\Waha\Data\WahaContactEntry;
use App\Domains\Waha\Data\WahaLidMapping;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\AuditLog;
use App\Models\ConsentHistory;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WahaContactSyncTest extends TestCase
{
    use RefreshDatabase;

    private function makeWorkingAccount(string $label = 'CS 1', string $session = 'rajahemat_cs_1', string $phone = '+628110000001'): WhatsappAccount
    {
        return WhatsappAccount::create([
            'label' => $label,
            'waha_session_name' => $session,
            'expected_phone_e164' => $phone,
            'connected_phone_e164' => $phone,
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
    }

    /**
     * @param  list<WahaContactEntry>  $contacts
     * @param  list<WahaChatEntry>  $chats
     * @param  list<WahaLidMapping>  $lids
     */
    private function bindFakeDirectory(
        array $contacts = [],
        array $chats = [],
        array $lids = [],
        bool $ignoreOffset = false,
    ): void {
        $this->app->instance(WahaContactDirectoryInterface::class, new class($contacts, $chats, $lids, $ignoreOffset) implements WahaContactDirectoryInterface
        {
            public function __construct(
                private readonly array $contacts,
                private readonly array $chats,
                private readonly array $lids,
                private readonly bool $ignoreOffset,
            ) {}

            public function listContacts(string $sessionName, int $limit = 500, int $offset = 0): array
            {
                return $this->ignoreOffset
                    ? array_slice($this->contacts, 0, $limit)
                    : array_slice($this->contacts, $offset, $limit);
            }

            public function listChats(string $sessionName, int $limit = 500, int $offset = 0): array
            {
                return $this->ignoreOffset
                    ? array_slice($this->chats, 0, $limit)
                    : array_slice($this->chats, $offset, $limit);
            }

            public function listLids(string $sessionName, int $limit = 1000, int $offset = 0): array
            {
                return $this->ignoreOffset
                    ? array_slice($this->lids, 0, $limit)
                    : array_slice($this->lids, $offset, $limit);
            }
        });
    }

    public function test_preview_merges_contacts_chats_and_lids_filters_noise_and_classifies_existing_status(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        // Existing opted_out contact (must be locked & defaultSelected = false)
        $optedOut = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000002@c.us',
            'phone_e164' => '+628120000002',
            'display_name' => 'Nama Rapih Owner',
            'tags' => ['lama'],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $optedOut->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'revoked_at' => now('UTC'),
        ]);

        // Existing unknown contact
        $existingUnknown = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000003@c.us',
            'phone_e164' => '+628120000003',
            'display_name' => null,
            'tags' => ['reseller'],
        ]);

        $this->bindFakeDirectory(
            contacts: [
                new WahaContactEntry('628120000001@c.us', '+628120000001', 'Pelanggan Baru', 'PB', false, false, true),
                new WahaContactEntry('628120000002@c.us', '+628120000002', 'Opt Out WA', null, false, false, true),
                new WahaContactEntry('628120000009@c.us', '+628120000009', 'Bukan Kontak HP', null, false, false, false),
                new WahaContactEntry('628110000001@c.us', '+628110000001', 'Nomor Sendiri', null, true, false, true),
                new WahaContactEntry('12036301@g.us', null, 'Grup Toko', null, false, true, false),
                new WahaContactEntry('status@broadcast', null, 'Status', null, false, false, false),
                new WahaContactEntry('628120000004@c.us', '+628120000004', null, 'Tanpa Flag MyContact', false, false, null),
            ],
            chats: [
                new WahaChatEntry('628120000001@c.us', 'Chat Name Lower Prio', 1764680400),
                new WahaChatEntry('628120000003@c.us', 'Ibu Sari', 1764680500),
                new WahaChatEntry('111222333@lid', 'Pelanggan LID Terpetakan', 1764680600),
                new WahaChatEntry('999888777@lid', 'Pelanggan LID Buntu', 1764680700),
                new WahaChatEntry('12036399@g.us', 'Grup Chat', 1764680800),
                new WahaChatEntry('12345@newsletter', 'Saluran WA', 1764680900),
            ],
            lids: [
                new WahaLidMapping('111222333@lid', '+628120000005', '628120000005@c.us'),
            ],
        );

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_BOTH);

        $this->assertNotEmpty($preview->syncToken);
        $this->assertFalse($preview->truncated);
        $this->assertCount(5, $preview->items);

        $byKey = [];
        foreach ($preview->items as $item) {
            $byKey[$item->key] = $item;
        }

        // Merged from both contacts + chats, saved contact name takes precedence
        $this->assertArrayHasKey('628120000001', $byKey);
        $this->assertSame('Pelanggan Baru', $byKey['628120000001']->displayName);
        $this->assertEqualsCanonicalizing(['wa-kontak', 'wa-chat'], $byKey['628120000001']->sourceTags);
        $this->assertSame('new', $byKey['628120000001']->matchStatus);
        $this->assertTrue($byKey['628120000001']->defaultSelected);

        // Existing opted_out is unchecked by default
        $this->assertArrayHasKey('628120000002', $byKey);
        $this->assertSame('existing_opted_out', $byKey['628120000002']->matchStatus);
        $this->assertFalse($byKey['628120000002']->defaultSelected);

        // Existing unknown from chats
        $this->assertArrayHasKey('628120000003', $byKey);
        $this->assertSame('existing_unknown', $byKey['628120000003']->matchStatus);
        $this->assertSame(['wa-chat'], $byKey['628120000003']->sourceTags);

        // Nullable isMyContact included
        $this->assertArrayHasKey('628120000004', $byKey);
        $this->assertSame('Tanpa Flag MyContact', $byKey['628120000004']->displayName);

        // Resolved LID from chats included with externalLid preserved
        $this->assertArrayHasKey('628120000005', $byKey);
        $this->assertSame('111222333@lid', $byKey['628120000005']->externalLid);
        $this->assertSame('Pelanggan LID Terpetakan', $byKey['628120000005']->displayName);

        // Explicit isMyContact=false excluded
        $this->assertArrayNotHasKey('628120000009', $byKey);

        // Skipped stats verified
        $this->assertSame(2, $preview->skippedStats['groups']);
        $this->assertSame(2, $preview->skippedStats['non_personal']);
        $this->assertSame(1, $preview->skippedStats['self']);
        $this->assertSame(1, $preview->skippedStats['unresolved_lid']);
        $this->assertSame(1, $preview->skippedStats['not_saved_contact']);
    }

    public function test_commit_persists_only_selected_protects_opted_out_merges_tags_and_consumes_token(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        $optedOut = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000002@c.us',
            'phone_e164' => '+628120000002',
            'display_name' => 'Nama Asli Owner',
            'tags' => ['existing-tag'],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $optedOut->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'revoked_at' => now('UTC'),
        ]);

        // Existing unmerged @lid contact that will be upgraded cleanly without unique collision
        $lidOnly = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '111222333@lid',
            'external_lid' => '111222333@lid',
            'phone_e164' => null,
            'identity_needs_review' => true,
            'display_name' => null,
            'tags' => ['inbox'],
        ]);

        $this->bindFakeDirectory(
            contacts: [
                new WahaContactEntry('628120000001@c.us', '+628120000001', 'Pelanggan Dipilih', null, false, false, true),
                new WahaContactEntry('628120000002@c.us', '+628120000002', 'Nama Baru WA', null, false, false, true),
                new WahaContactEntry('628120000099@c.us', '+628120000099', 'Keluarga Tidak Dipilih', null, false, false, true),
            ],
            chats: [
                new WahaChatEntry('111222333@lid', 'Pelanggan LID', 1764680600),
            ],
            lids: [
                new WahaLidMapping('111222333@lid', '+628120000005', '628120000005@c.us'),
            ],
        );

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_BOTH);

        // Select 628120000001 (new), 628120000002 (tampered opted_out), 628120000005 (existing @lid)
        // Deliberately omit 628120000099 (family)
        $result = $service->commit(
            actor: $owner,
            syncToken: $preview->syncToken,
            accountId: $account->id,
            selectedKeys: ['628120000001', '628120000002', '628120000005'],
            markOptedIn: true,
            extraTagsRaw: 'Promo Desember, VIP',
            ipAddress: '127.0.0.1',
        );

        $this->assertSame(1, $result->created);
        $this->assertSame(2, $result->updated);
        $this->assertSame(2, $result->optedInApplied);
        $this->assertSame(1, $result->skippedOptedOut);

        // Unselected contact NOT saved
        $this->assertDatabaseMissing('contacts', ['phone_e164' => '+628120000099']);

        // New contact saved with tags + opted_in + waha_sync source + consent history
        $created = Contact::where('phone_e164', '+628120000001')->firstOrFail();
        $this->assertSame('Pelanggan Dipilih', $created->display_name);
        $this->assertEqualsCanonicalizing(['wa-kontak', 'promo desember', 'vip'], $created->tags);
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $created->consent->status);
        $this->assertSame(ContactConsent::SOURCE_WAHA_SYNC, $created->consent->source);
        $this->assertSame(1, ConsentHistory::where('contact_consent_id', $created->consent->id)->count());

        // Opted-out contact MUST remain opted_out and keep Owner's display_name
        $optedOut->refresh();
        $this->assertSame('Nama Asli Owner', $optedOut->display_name);
        $this->assertEqualsCanonicalizing(['existing-tag', 'wa-kontak', 'promo desember', 'vip'], $optedOut->tags);
        $this->assertSame(ContactConsent::STATUS_OPTED_OUT, $optedOut->consent->status);

        // @lid contact upgraded cleanly with phone_e164 and identity_needs_review=false
        $lidOnly->refresh();
        $this->assertSame('+628120000005', $lidOnly->phone_e164);
        $this->assertFalse($lidOnly->identity_needs_review);
        $this->assertSame('Pelanggan LID', $lidOnly->display_name);
        $this->assertEqualsCanonicalizing(['inbox', 'wa-chat', 'promo desember', 'vip'], $lidOnly->tags);
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $lidOnly->consent->status);

        // AuditLog recorded without PII
        $audit = AuditLog::where('action', 'contacts.waha_synced')->firstOrFail();
        $this->assertSame(1, $audit->metadata['created']);
        $this->assertSame(1, $audit->metadata['skipped_opted_out']);

        // Reusing the same sync_token MUST fail (one-time use)
        $this->expectException(ValidationException::class);
        $service->commit($owner, $preview->syncToken, $account->id, ['628120000001'], true, '');
    }

    public function test_commit_rejects_cross_user_or_cross_account_token_replay_and_unverified_account(): void
    {
        $ownerA = User::factory()->owner()->create();
        $ownerB = User::factory()->owner()->create();
        $accountA = $this->makeWorkingAccount('CS A', 'cs_a', '+628110000001');
        $accountB = $this->makeWorkingAccount('CS B', 'cs_b', '+628110000002');
        $unverified = WhatsappAccount::create([
            'label' => 'Belum Verifikasi',
            'waha_session_name' => 'cs_unverified',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => true,
        ]);

        $this->bindFakeDirectory(
            contacts: [new WahaContactEntry('628120000001@c.us', '+628120000001', 'Satu', null, false, false, true)],
        );

        $service = app(WahaContactSyncService::class);

        // Unverified account rejected on preview
        try {
            $service->preview($ownerA, $unverified, WahaContactSyncService::SOURCE_CONTACTS);
            $this->fail('Expected ValidationException for unverified account.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $preview = $service->preview($ownerA, $accountA, WahaContactSyncService::SOURCE_CONTACTS);

        // Cross-user replay rejected
        try {
            $service->commit($ownerB, $preview->syncToken, $accountA->id, ['628120000001'], true, '');
            $this->fail('Expected ValidationException for cross-user token replay.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Cross-account replay rejected
        try {
            $service->commit($ownerA, $preview->syncToken, $accountB->id, ['628120000001'], true, '');
            $this->fail('Expected ValidationException for cross-account token replay.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_preview_stops_safely_when_waha_ignores_offset_pagination(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        // Build exactly 500 unique contacts (a full page) where fake WAHA ignores offset
        $contacts = [];
        for ($i = 1; $i <= 500; $i++) {
            $digits = '62812'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $contacts[] = new WahaContactEntry("{$digits}@c.us", "+{$digits}", "Pelanggan {$i}", null, false, false, true);
        }

        $this->bindFakeDirectory(contacts: $contacts, ignoreOffset: true);

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_CONTACTS);

        $this->assertCount(500, $preview->items);
        $this->assertFalse($preview->truncated);
    }

    public function test_commit_avoids_unique_collision_when_both_phone_and_lid_contacts_exist(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        $phoneContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000005@c.us',
            'phone_e164' => '+628120000005',
            'display_name' => 'Kontak HP',
            'tags' => ['existing'],
        ]);

        $separateLid = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '111222333@lid',
            'external_lid' => '111222333@lid',
            'phone_e164' => null,
            'identity_needs_review' => true,
            'tags' => [],
        ]);

        $this->bindFakeDirectory(
            chats: [new WahaChatEntry('111222333@lid', 'LID Chat', 1764680600)],
            lids: [new WahaLidMapping('111222333@lid', '+628120000005', '628120000005@c.us')],
        );

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_CHATS);

        $result = $service->commit($owner, $preview->syncToken, $account->id, ['628120000005'], true, '');

        $this->assertSame(0, $result->created);
        $this->assertSame(1, $result->updated);
        $this->assertSame(ContactConsent::STATUS_OPTED_IN, $phoneContact->fresh()->consent->status);
        $this->assertNull($separateLid->fresh()->phone_e164);
    }

    public function test_http_endpoints_enforce_owner_rbac_handle_waha_errors_and_complete_preview_commit_flow(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();
        $account = $this->makeWorkingAccount();
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $state = new \stdClass;
        $state->shouldFail = false;

        $this->app->instance(WahaContactDirectoryInterface::class, new class($state) implements WahaContactDirectoryInterface
        {
            public function __construct(private readonly \stdClass $state) {}

            public function listContacts(string $sessionName, int $limit = 500, int $offset = 0): array
            {
                if ($this->state->shouldFail) {
                    throw new WahaClientException('WAHA API error (500): Internal error', 500);
                }

                return $offset === 0 ? [
                    new WahaContactEntry('628120000011@c.us', '+628120000011', 'Ibu Rina', null, false, false, true),
                    new WahaContactEntry('628120000012@c.us', '+628120000012', 'Pak Dedi', null, false, false, true),
                ] : [];
            }

            public function listChats(string $sessionName, int $limit = 500, int $offset = 0): array
            {
                return [];
            }

            public function listLids(string $sessionName, int $limit = 1000, int $offset = 0): array
            {
                return [];
            }
        });

        // Admin receives 403
        $this->actingAs($admin)
            ->postJson('/contacts/waha-sync/preview', [
                'whatsapp_account_id' => $account->id,
                'source' => 'both',
            ])
            ->assertStatus(403);

        $this->actingAs($admin)
            ->post('/contacts/waha-sync/commit', [
                'whatsapp_account_id' => $account->id,
                'sync_token' => 'fake',
                'selected_keys' => ['628120000001'],
            ])
            ->assertStatus(403);

        // Owner preview -> commit happy path
        $previewRes = $this->actingAs($owner)
            ->postJson('/contacts/waha-sync/preview', [
                'whatsapp_account_id' => $account->id,
                'source' => 'contacts',
            ])
            ->assertOk()
            ->assertJsonPath('counts.total', 2)
            ->assertJsonPath('counts.new', 2);

        $token = (string) $previewRes->json('sync_token');
        $this->assertNotEmpty($token);

        $this->actingAs($owner)
            ->post('/contacts/waha-sync/commit', [
                'whatsapp_account_id' => $account->id,
                'sync_token' => $token,
                'selected_keys' => ['628120000011'],
                'mark_opted_in' => true,
                'extra_tags' => 'promo-lebaran',
            ])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHas('syncSummary.created', 1);

        $this->assertDatabaseHas('contacts', ['phone_e164' => '+628120000011']);
        $this->assertDatabaseMissing('contacts', ['phone_e164' => '+628120000012']);

        // WAHA client failure returns 502 with friendly error
        $state->shouldFail = true;

        $this->actingAs($owner)
            ->postJson('/contacts/waha-sync/preview', [
                'whatsapp_account_id' => $account->id,
                'source' => 'contacts',
            ])
            ->assertStatus(502)
            ->assertJsonStructure(['message']);
    }

    public function test_contacts_index_paginates_50_per_page_and_exposes_can_sync_flag(): void
    {
        $owner = User::factory()->owner()->create();
        $working = $this->makeWorkingAccount('CS Aktif', 'cs_aktif', '+628110000001');
        $disconnected = WhatsappAccount::create([
            'label' => 'CS Mati',
            'waha_session_name' => 'cs_mati',
            'connection_status' => WhatsappAccount::STATUS_DISCONNECTED,
            'requires_manual_verification' => false,
        ]);

        for ($i = 1; $i <= 55; $i++) {
            $digits = '62813'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            Contact::create([
                'whatsapp_account_id' => $working->id,
                'external_chat_id' => "{$digits}@c.us",
                'phone_e164' => "+{$digits}",
                'display_name' => "Kontak {$i}",
                'tags' => [],
            ]);
        }

        $this->actingAs($owner)
            ->get('/contacts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contacts/Index')
                ->has('contacts', 50)
                ->where('pagination.current_page', 1)
                ->where('pagination.last_page', 2)
                ->where('pagination.total', 55)
                ->where('pagination.per_page', 50)
                ->where('accounts.0.can_sync', true)
                ->where('accounts.1.can_sync', false)
            );

        $this->actingAs($owner)
            ->get('/contacts?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contacts/Index')
                ->has('contacts', 5)
                ->where('pagination.current_page', 2)
                ->where('pagination.total', 55)
            );
    }

    public function test_split_opted_out_lid_row_blocks_opt_in_on_matching_phone_row(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        // Phone row with unknown consent
        $phoneContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628120000055@c.us',
            'phone_e164' => '+628120000055',
            'display_name' => 'Pelanggan Split',
            'tags' => [],
        ]);

        // Separate unmerged @lid row for the SAME customer that opted out via STOP
        $lidContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '555666777@lid',
            'external_lid' => '555666777@lid',
            'phone_e164' => null,
            'identity_needs_review' => true,
            'tags' => [],
        ]);
        ContactConsent::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $lidContact->id,
            'status' => ContactConsent::STATUS_OPTED_OUT,
            'source' => ContactConsent::SOURCE_INBOUND_OPT_OUT,
            'revoked_at' => now('UTC'),
        ]);

        $this->bindFakeDirectory(
            contacts: [
                // Even if WAHA puts LID digits in phoneE164 hint & uses :0 device suffix, must resolve via $lidMap
                new WahaContactEntry('555666777:0@lid', '+555666777000', 'Pelanggan Split WA', null, false, false, true),
                // Unnamed contact with null isMyContact must be skipped
                new WahaContactEntry('628120000088@c.us', '+628120000088', null, null, false, false, null),
            ],
            lids: [
                new WahaLidMapping('555666777@lid', '+628120000055', '628120000055@c.us'),
            ],
        );

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_CONTACTS);

        $this->assertCount(1, $preview->items);
        $this->assertSame('628120000055', $preview->items[0]->key);
        $this->assertSame(WahaContactSyncService::MATCH_EXISTING_OPTED_OUT, $preview->items[0]->matchStatus);
        $this->assertFalse($preview->items[0]->defaultSelected);
        $this->assertSame(1, $preview->skippedStats['not_saved_contact']);

        // Even if forced in selected_keys with markOptedIn=true, phone row MUST NOT become opted_in
        $result = $service->commit($owner, $preview->syncToken, $account->id, ['628120000055'], true, '');
        $this->assertSame(0, $result->optedInApplied);
        $this->assertSame(1, $result->skippedOptedOut);
        $this->assertNull($phoneContact->fresh()->consent);
    }

    public function test_commit_with_mark_opted_in_false_and_preview_truncation_cap(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeWorkingAccount();

        $contacts = [];
        for ($i = 1; $i <= WahaContactSyncService::MAX_PREVIEW_ITEMS + 2; $i++) {
            $digits = '62814'.str_pad((string) $i, 8, '0', STR_PAD_LEFT);
            $contacts[] = new WahaContactEntry("{$digits}@c.us", "+{$digits}", "Kontak {$i}", null, false, false, true);
        }

        $this->bindFakeDirectory(contacts: $contacts);

        $service = app(WahaContactSyncService::class);
        $preview = $service->preview($owner, $account, WahaContactSyncService::SOURCE_CONTACTS);

        $this->assertCount(WahaContactSyncService::MAX_PREVIEW_ITEMS, $preview->items);
        $this->assertTrue($preview->truncated);

        // Commit 1 contact with markOptedIn = false
        $firstKey = $preview->items[0]->key;
        $result = $service->commit($owner, $preview->syncToken, $account->id, [$firstKey], false, 'segmen-baru');

        $this->assertSame(1, $result->created);
        $this->assertSame(0, $result->optedInApplied);
        $saved = Contact::where('phone_e164', '+'.$firstKey)->firstOrFail();
        $this->assertNull($saved->consent);
        $this->assertEqualsCanonicalizing(['wa-kontak', 'segmen-baru'], $saved->tags);
    }
}
