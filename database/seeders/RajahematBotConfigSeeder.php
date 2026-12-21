<?php

namespace Database\Seeders;

use App\Domains\Automation\Services\AccountConfigPublisher;
use App\Models\CatalogItem;
use App\Models\KeywordRule;
use App\Models\MenuNode;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RajahematBotConfigSeeder extends Seeder
{
    public function run(): void
    {
        $envSession = env('RAJAHEMAT_SESSION');
        $sessionName = is_string($envSession) && trim($envSession) !== ''
            ? trim($envSession)
            : 'ariel';

        $account = WhatsappAccount::query()
            ->where('waha_session_name', $sessionName)
            ->first();

        if ($account === null && ($envSession === null || trim((string) $envSession) === '')) {
            $account = WhatsappAccount::query()
                ->where('label', 'RajahematUtama')
                ->first();
        }

        if ($account === null && WhatsappAccount::query()->count() === 1) {
            $account = WhatsappAccount::query()->first();
        }

        if ($account === null) {
            throw new RuntimeException(
                "Akun WhatsApp dengan sesi '{$sessionName}' tidak ditemukan. Jalankan dengan RAJAHEMAT_SESSION=<nama_sesi>."
            );
        }

        $owner = User::query()
            ->where('role', User::ROLE_OWNER)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($owner === null) {
            throw new RuntimeException('Akun Owner aktif tidak ditemukan untuk menerbitkan konfigurasi bot.');
        }

        $orderGuideText = implode("\n", [
            '*Cara Order & Ketentuan Garansi — Official Rajahemat* 👑',
            '',
            '*Cara Order Langsung di WhatsApp:*',
            '1. Pilih layanan dari *MENU* atau ketik nama produk/platform.',
            '2. Ketik *ADMIN* (atau *ORDER*), lalu kirim nama layanan, jumlah order, dan link/username (khusus Booster, pastikan akun *tidak di-private*).',
            '3. Selesaikan pembayaran sesuai arahan Admin, pesanan langsung kami proses.',
            '',
            '*Ketentuan Garansi:*',
            '• *ChatGPT Plus Private (1 Bulan):* Garansi akun *7 Hari* (100% Private, 30 Hari).',
            '• *Booster Sosmed (TikTok, IG, FB, Shopee, YT Views/Likes):* Garansi *1 Bulan Refill*.',
            '• *YouTube Subscribers Real World:* Garansi *7 Hari Refill*.',
            '',
            'Siap order sekarang? Langsung ketik *ADMIN* di chat ini ya Kak 🙌',
        ]);

        $garansiText = implode("\n", [
            '*Ketentuan Garansi Official Rajahemat* 👑',
            '',
            '• *ChatGPT Plus Private (1 Bulan):* Garansi akun *7 Hari* (100% Private, durasi 30 hari).',
            '• *Booster Sosmed (TikTok, IG, FB, Shopee, YT Views/Likes):* Garansi *1 Bulan Refill*.',
            '• *YouTube Subscribers Real World:* Garansi *7 Hari Refill*.',
            '',
            'Ketik *MENU* untuk cek daftar harga atau *ADMIN* untuk order / klaim garansi langsung di WhatsApp ini.',
        ]);

        DB::transaction(function () use ($account, $orderGuideText, $garansiText): void {
            // 1. Templates & operational guards (100% WhatsApp closing, zero website URLs)
            $account->update([
                'timezone' => 'Asia/Jakarta',
                'stale_message_minutes' => 15,
                'fallback_repeat_limit' => 2,
                'closed_message_template' => implode("\n", [
                    'Halo Kak! Terima kasih sudah menghubungi *Official Rajahemat* 👑',
                    '',
                    'Saat ini kami sedang *di luar jam operasional*.',
                    '🕒 *Jam Layanan (WIB):*',
                    '• Senin – Jumat: 08.00 – 22.00 WIB',
                    '• Sabtu – Minggu: 10.00 – 18.00 WIB',
                    '',
                    'Pesan Kakak sudah masuk dan akan segera kami balas saat kami buka.',
                    'Kalau mau langsung order *ChatGPT Plus Private* atau *Booster Sosmed*, silakan tulis pesanan Kakak di sini agar langsung kami prioritaskan saat jam kerja dimulai 🙏',
                ]),
                'fallback_message_template' => implode("\n", [
                    'Halo Kak! Mohon maaf, asisten otomatis *Official Rajahemat* belum memahami pesan tersebut 🙏',
                    '',
                    'Supaya lebih cepat, Kakak bisa:',
                    '• Ketik *MENU* untuk lihat katalog ChatGPT Plus & Booster Sosmed',
                    '• Ketik nama layanan (*ChatGPT*, *TikTok*, *Instagram*, *Facebook*, *YouTube*, *Shopee*)',
                    '• Ketik *ADMIN* untuk langsung order atau tanya ke tim kami',
                ]),
                'admin_handoff_message' => implode("\n", [
                    'Siap Kak! Percakapan ini sudah kami sambungkan ke *Admin Official Rajahemat* 👑',
                    '',
                    'Sambil menunggu balasan Admin, Kakak bisa langsung kirim format order di chat ini ya:',
                    '• *Produk / Layanan:* (mis. ChatGPT Plus Private / TikTok Followers Indo)',
                    '• *Jumlah Order:*',
                    '• *Link / Username:* (khusus Booster Sosmed, pastikan akun publik)',
                    '',
                    'Mohon tunggu sebentar, Admin kami segera membalas Kakak 🙏',
                ]),
            ]);

            // 2. Weekly WIB shifts: Mon-Fri (1..5) 08:00-22:00, Sat (6) & Sun (0) 10:00-18:00
            $account->businessHours()->delete();
            $weeklyShifts = [
                0 => ['10:00:00', '18:00:00'], // Minggu
                1 => ['08:00:00', '22:00:00'], // Senin
                2 => ['08:00:00', '22:00:00'], // Selasa
                3 => ['08:00:00', '22:00:00'], // Rabu
                4 => ['08:00:00', '22:00:00'], // Kamis
                5 => ['08:00:00', '22:00:00'], // Jumat
                6 => ['10:00:00', '18:00:00'], // Sabtu
            ];
            foreach ($weeklyShifts as $day => [$start, $end]) {
                $account->businessHours()->create([
                    'day_of_week' => $day,
                    'start_time' => $start,
                    'end_time' => $end,
                    'is_active' => true,
                ]);
            }

            // 3. Holidays: dikosongkan sesuai instruksi operasional saat ini
            $account->holidays()->delete();

            // 4. Catalog items (36 services: 1 Produk Digital + 35 Booster Sosmed Update 21 Des 2026)
            $account->catalogItems()->delete();
            foreach ($this->catalogDefinitions() as $row) {
                CatalogItem::create([
                    'whatsapp_account_id' => $account->id,
                    'category' => $row['category'],
                    'name' => $row['name'],
                    'short_description' => $row['short_description'],
                    'product_url' => null,
                    'sort_order' => $row['sort_order'],
                    'is_active' => true,
                ]);
            }

            // 5. Multi-level Menu Nodes (2 levels, 10 nodes)
            $account->keywordRules()->delete();
            $account->menuNodes()->delete();

            $rootMenu = MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => null,
                'option_key' => 'root',
                'title' => 'Menu Utama Official Rajahemat',
                'body_template' => implode("\n", [
                    'Halo Kak! Selamat datang di *Official Rajahemat* — Your Friendly Digital Companion 👑',
                    '',
                    'Semua pemesanan diproses langsung di chat WhatsApp ini. Silakan balas dengan *angka pilihan* di bawah:',
                ]),
                'action_type' => MenuNode::ACTION_SUBMENU,
                'sort_order' => 0,
                'is_root' => true,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '1',
                'title' => 'Produk Digital — ChatGPT Plus Private 🔥',
                'action_type' => MenuNode::ACTION_SHOW_CATALOG_CATEGORY,
                'target_category' => 'Produk Digital',
                'sort_order' => 1,
                'is_root' => false,
                'is_active' => true,
            ]);

            $boosterSubmenu = MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '2',
                'title' => 'Pricelist Booster Sosial Media 🚀',
                'body_template' => 'Pilih platform sosial media yang ingin Kakak boost *(Update Pricelist 21 Desember 2026)*:',
                'action_type' => MenuNode::ACTION_SUBMENU,
                'sort_order' => 2,
                'is_root' => false,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '3',
                'title' => 'Cara Order & Ketentuan Garansi 🛡️',
                'body_template' => $orderGuideText,
                'action_type' => MenuNode::ACTION_STATIC_REPLY,
                'sort_order' => 3,
                'is_root' => false,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '4',
                'title' => 'Order Sekarang / Hubungi Admin 👑',
                'action_type' => MenuNode::ACTION_HANDOFF_ADMIN,
                'sort_order' => 4,
                'is_root' => false,
                'is_active' => true,
            ]);

            $boosterChildren = [
                ['1', 'TikTok Booster (11 Layanan)', 'Booster TikTok', 1],
                ['2', 'Instagram Booster (13 Layanan)', 'Booster Instagram', 2],
                ['3', 'Facebook Booster (4 Layanan)', 'Booster Facebook', 3],
                ['4', 'YouTube Booster (4 Layanan)', 'Booster YouTube', 4],
                ['5', 'Shopee Booster (3 Layanan)', 'Booster Shopee', 5],
            ];
            foreach ($boosterChildren as [$key, $title, $category, $sort]) {
                MenuNode::create([
                    'whatsapp_account_id' => $account->id,
                    'parent_id' => $boosterSubmenu->id,
                    'option_key' => $key,
                    'title' => $title,
                    'action_type' => MenuNode::ACTION_SHOW_CATALOG_CATEGORY,
                    'target_category' => $category,
                    'sort_order' => $sort,
                    'is_root' => false,
                    'is_active' => true,
                ]);
            }

            // 6. Keyword Rules (37 rules, zero collision with AccountConfigValidator::RESERVED_COMMANDS)
            $keywords = [
                // Fast-track closing / handoff
                [
                    'keyword' => 'saya mau min',
                    'match_type' => KeywordRule::MATCH_CONTAINS,
                    'priority' => 5,
                    'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN,
                    'response_text' => implode("\n", [
                        'Siap Kak! Terima kasih sudah minat order di *Official Rajahemat* 👑',
                        '',
                        'Percakapan ini langsung kami teruskan ke Admin. Boleh sekalian tulis di sini ya Kak:',
                        '• *Produk / Layanan:* (mis. ChatGPT Plus Private 1 Bulan — Rp100.000)',
                        '• *Jumlah Order:*',
                        '• *Link / Username:* (jika order Booster Sosmed)',
                        '',
                        'Admin kami segera memproses pesanan Kakak 🙏',
                    ]),
                ],
                ['keyword' => 'mau order', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 10, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'mau beli', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 11, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'mau pesan', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 12, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'order', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 14, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'beli', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 15, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'pesan', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 16, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'format order', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 18, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],

                // Produk Digital (ChatGPT Plus Private)
                ['keyword' => 'chatgpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 20, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],
                ['keyword' => 'chat gpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 21, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],
                ['keyword' => 'gpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 22, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],
                ['keyword' => 'produk digital', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 23, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],
                ['keyword' => 'aplikasi premium', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 24, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],
                ['keyword' => 'promo', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 25, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Produk Digital'],

                // Platform Booster Sosmed
                ['keyword' => 'tiktok', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 30, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster TikTok'],
                ['keyword' => 'tt', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 31, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster TikTok'],
                ['keyword' => 'instagram', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 32, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Instagram'],
                ['keyword' => 'ig', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 33, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Instagram'],
                ['keyword' => 'facebook', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 34, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Facebook'],
                ['keyword' => 'fb', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 35, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Facebook'],
                ['keyword' => 'youtube', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 36, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster YouTube'],
                ['keyword' => 'yt', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 37, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster YouTube'],
                ['keyword' => 'shopee', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 38, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Shopee'],

                // Booster & Pricelist umum
                ['keyword' => 'booster', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 40, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $boosterSubmenu->id],
                ['keyword' => 'followers', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 41, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $boosterSubmenu->id],
                ['keyword' => 'follower', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 42, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $boosterSubmenu->id],
                ['keyword' => 'pricelist', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 43, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'harga', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 44, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'list', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 45, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],

                // Info & Garansi
                ['keyword' => 'garansi', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 50, 'action_type' => KeywordRule::ACTION_STATIC_REPLY, 'response_text' => $garansiText],
                ['keyword' => 'refill', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 51, 'action_type' => KeywordRule::ACTION_STATIC_REPLY, 'response_text' => $garansiText],
                ['keyword' => 'cara order', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 52, 'action_type' => KeywordRule::ACTION_STATIC_REPLY, 'response_text' => $orderGuideText],

                // Sapaan pembuka
                ['keyword' => 'halo', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 60, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'hai', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 61, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'p', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 62, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'min', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 63, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'assalamualaikum', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 64, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
            ];

            foreach ($keywords as $kw) {
                KeywordRule::create([
                    'whatsapp_account_id' => $account->id,
                    'normalized_keyword' => KeywordRule::normalize($kw['keyword']),
                    'match_type' => $kw['match_type'],
                    'priority' => $kw['priority'],
                    'action_type' => $kw['action_type'],
                    'response_text' => $kw['response_text'] ?? null,
                    'target_menu_node_id' => $kw['target_menu_node_id'] ?? null,
                    'target_category' => $kw['target_category'] ?? null,
                    'is_active' => true,
                ]);
            }
        });

        // Validate & Publish live snapshot immediately
        $snapshot = app(AccountConfigPublisher::class)->publish($owner, $account->fresh());

        $this->command?->info(
            "Konfigurasi & 36 produk katalog Official Rajahemat (Update 21 Des 2026) berhasil diterapkan dan diterbitkan (v{$snapshot->version}) untuk akun '{$account->label}' ({$account->waha_session_name})."
        );
    }

    /**
     * @return list<array{category: string, sort_order: int, name: string, short_description: string}>
     */
    private function catalogDefinitions(): array
    {
        $booster = static fn (string $category, int $sort, string $name, string $price, string $unit, string $minOrder, string $warranty): array => [
            'category' => $category,
            'sort_order' => $sort,
            'name' => $name,
            'short_description' => "💰 *{$price}* / {$unit}\n📌 Min. Order: {$minOrder} · 🛡️ Garansi: {$warranty}",
        ];

        return [
            // Produk Digital (1)
            [
                'category' => 'Produk Digital',
                'sort_order' => 1,
                'name' => 'ChatGPT Plus Private 1 Bulan Bergaransi',
                'short_description' => implode("\n", [
                    '💰 Harga: *Rp100.000*',
                    '• Plan: Plus',
                    '• Akses: 100% Private',
                    '• Durasi: 30 Hari',
                    '• Model AI: Terbaru ChatGPT',
                    '• Garansi Akun: 7 Hari',
                    '👉 Mau order? Balas *ORDER* atau *ADMIN* di chat ini.',
                ]),
            ],

            // Booster TikTok (11) — Update 21 Desember 2026
            $booster('Booster TikTok', 1, 'TikTok Followers Real World', 'Rp80.000', '1.000 Followers', '100 Followers', '1 Bulan Refill'),
            $booster('Booster TikTok', 2, 'TikTok Followers Real Indonesia', 'Rp170.000', '1.000 Followers', '100 Followers', '1 Bulan Refill'),
            $booster('Booster TikTok', 3, 'TikTok Likes Real World', 'Rp25.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster TikTok', 4, 'TikTok Likes Real Indonesia', 'Rp45.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster TikTok', 5, 'TikTok Views Real World', 'Rp1.600', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster TikTok', 6, 'TikTok Views Real Indonesia', 'Rp3.500', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster TikTok', 7, 'TikTok Shares Real World', 'Rp7.000', '1.000 Shares', '1.000 Shares', '1 Bulan Refill'),
            $booster('Booster TikTok', 8, 'TikTok Shares Real Indonesia', 'Rp9.000', '1.000 Shares', '1.000 Shares', '1 Bulan Refill'),
            $booster('Booster TikTok', 9, 'TikTok Saves Real World', 'Rp2.500', '1.000 Saves', '1.000 Saves', '1 Bulan Refill'),
            $booster('Booster TikTok', 10, 'TikTok Saves Real Indonesia', 'Rp4.000', '1.000 Saves', '1.000 Saves', '1 Bulan Refill'),
            $booster('Booster TikTok', 11, 'TikTok Kustom Komentar Real Buzzer Indonesia', 'Rp900.000', '1.000 Komentar', '10 Komentar', '1 Bulan Refill'),

            // Booster Instagram (13) — Update 21 Desember 2026
            $booster('Booster Instagram', 1, 'Instagram Followers Real World', 'Rp70.000', '1.000 Followers', '100 Followers', '1 Bulan Refill'),
            $booster('Booster Instagram', 2, 'Instagram Followers Real Indonesia', 'Rp130.000', '1.000 Followers', '1.000 Followers', '1 Bulan Refill'),
            $booster('Booster Instagram', 3, 'Instagram Likes Real World', 'Rp15.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster Instagram', 4, 'Instagram Likes Real Indonesia', 'Rp65.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster Instagram', 5, 'Instagram Views Real World', 'Rp800', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster Instagram', 6, 'Instagram Views Real Indonesia', 'Rp1.500', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster Instagram', 7, 'Instagram Repost Real World', 'Rp15.000', '1.000 Repost', '100 Repost', '1 Bulan Refill'),
            $booster('Booster Instagram', 8, 'Instagram Repost Real Indonesia', 'Rp20.000', '1.000 Repost', '100 Repost', '1 Bulan Refill'),
            $booster('Booster Instagram', 9, 'Instagram Saves Real World', 'Rp7.000', '1.000 Saves', '1.000 Saves', '1 Bulan Refill'),
            $booster('Booster Instagram', 10, 'Instagram Saves Real Indonesia', 'Rp8.000', '1.000 Saves', '1.000 Saves', '1 Bulan Refill'),
            $booster('Booster Instagram', 11, 'Instagram Story Views Real World', 'Rp6.000', '1.000 Story', '100 Story Views', '1 Bulan Refill'),
            $booster('Booster Instagram', 12, 'Instagram Story Views Real Indonesia', 'Rp8.000', '1.000 Story', '100 Story Views', '1 Bulan Refill'),
            $booster('Booster Instagram', 13, 'Instagram Kustom Komentar Real Buzzer Indonesia', 'Rp900.000', '1.000 Komentar', '10 Komentar', '1 Bulan Refill'),

            // Booster Facebook (4) — Update 21 Desember 2026
            $booster('Booster Facebook', 1, 'Facebook Followers Page/Profile Real World', 'Rp15.000', '1.000 Followers', '100 Followers', '1 Bulan Refill'),
            $booster('Booster Facebook', 2, 'Facebook Post Likes Real World', 'Rp15.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster Facebook', 3, 'Facebook Video Views Real World', 'Rp2.000', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster Facebook', 4, 'Facebook Kustom Komentar Real Buzzer Indonesia', 'Rp1.300.000', '1.000 Komentar', '10 Komentar', '1 Bulan Refill'),

            // Booster YouTube (4) — Update 21 Desember 2026
            $booster('Booster YouTube', 1, 'YouTube Subscribers Real World', 'Rp400.000', '1.000 Subscribers', '100 Subscribers', '7 Hari Refill'),
            $booster('Booster YouTube', 2, 'YouTube Views Real World', 'Rp55.000', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
            $booster('Booster YouTube', 3, 'YouTube Likes Real World', 'Rp35.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster YouTube', 4, 'YouTube Likes Real Indonesia', 'Rp70.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),

            // Booster Shopee (3) — Update 21 Desember 2026
            $booster('Booster Shopee', 1, 'Shopee Followers Real Indonesia', 'Rp25.000', '1.000 Followers', '100 Followers', '1 Bulan Refill'),
            $booster('Booster Shopee', 2, 'Shopee Video Likes Real Indonesia', 'Rp20.000', '1.000 Likes', '100 Likes', '1 Bulan Refill'),
            $booster('Booster Shopee', 3, 'Shopee Video Views Real Organic World', 'Rp2.500', '1.000 Views', '1.000 Views', '1 Bulan Refill'),
        ];
    }
}
