<?php

namespace Tests\Feature\Domains\Inbox;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2SchemaAndModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_access_all_accounts_while_admin_is_restricted_to_assigned_pivot(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->admin()->create();

        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);

        $admin->assignedWhatsappAccounts()->attach($accountA->id);

        $this->assertTrue($owner->isOwner());
        $this->assertFalse($owner->isAdmin());
        $this->assertTrue($owner->canAccessWhatsappAccount($accountA));
        $this->assertTrue($owner->canAccessWhatsappAccount($accountB));

        $this->assertTrue($admin->isAdmin());
        $this->assertFalse($admin->isOwner());
        $this->assertTrue($admin->canAccessWhatsappAccount($accountA));
        $this->assertFalse($admin->canAccessWhatsappAccount($accountB));
    }

    public function test_contacts_allows_multiple_null_phone_e164_but_rejects_duplicate_phone_or_chat_id_per_account(): void
    {
        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);

        Contact::create([
            'whatsapp_account_id' => $accountA->id,
            'external_chat_id' => '1001@lid',
            'external_lid' => '1001@lid',
            'phone_e164' => null,
        ]);

        Contact::create([
            'whatsapp_account_id' => $accountA->id,
            'external_chat_id' => '1002@lid',
            'external_lid' => '1002@lid',
            'phone_e164' => null,
        ]);

        Contact::create([
            'whatsapp_account_id' => $accountA->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);

        // Same phone on different account is allowed
        Contact::create([
            'whatsapp_account_id' => $accountB->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);

        $this->assertSame(4, Contact::count());

        // Duplicate phone on same account rejected
        $this->expectException(QueryException::class);

        Contact::create([
            'whatsapp_account_id' => $accountA->id,
            'external_chat_id' => '9999@lid',
            'phone_e164' => '+6281234567890',
        ]);
    }

    public function test_messages_allows_multiple_pending_null_provider_ids_but_rejects_duplicate_provider_id_per_account(): void
    {
        $account = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '62812@c.us',
            'phone_e164' => '+62812',
        ]);
        $conversation = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Pesan 1',
            'provider_message_id' => null,
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Pesan 2',
            'provider_message_id' => null,
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Masuk',
            'provider_message_id' => 'prov_msg_1',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);

        $this->assertSame(3, Message::count());

        $this->expectException(QueryException::class);

        Message::create([
            'conversation_id' => $conversation->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'body' => 'Duplikat',
            'provider_message_id' => 'prov_msg_1',
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);
    }
}
