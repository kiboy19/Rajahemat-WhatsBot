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
        $sessionName = trim((string) env('RAJAHEMAT_SESSION', 'rajahematbot'));

        $account = WhatsappAccount::query()
            ->where('waha_session_name', $sessionName)
            ->first();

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

        DB::transaction(function () use ($account): void {
            // 1. Templates & operational guards
            $account->update([
                'timezone' => 'Asia/Jakarta',
                'stale_message_minutes' => 15,
                'fallback_repeat_limit' => 2,
                'closed_message_template' => implode("\n", [
                    'Halo Kak! Terima kasih sudah menghubungi *Official Rajahemat* — Your Friendly Digital Companion 👑',
                    '',
                    'Saat ini kami sedang *di luar jam operasional*.',
                    '🕒 Jam Layanan Admin (WIB):',
                    '• Setiap Hari (Senin – Minggu): 08.00 – 22.00 WIB',
                    '',
                    'Pesan Kakak sudah masuk dan akan segera kami balas di jam operasional berikutnya.',
                    'Jika mau langsung order (ChatGPT Plus atau Booster Sosmed), silakan tulis kebutuhan Kakak di sini ya agar langsung kami prioritaskan saat buka 🙌',
                    '',
                    '📸 Instagram: @officialrajahemat',
                ]),
                'fallback_message_template' => implode("\n", [
                    'Halo Kak! Mohon maaf, asisten otomatis *Official Rajahemat* belum memahami pesan tersebut 🙏',
                    '',
                    'Supaya lebih cepat, Kakak bisa:',
                    '• Ketik *MENU* untuk melihat daftar harga ChatGPT Plus & Booster Sosmed',
                    '• Ketik nama platform (*TikTok*, *Instagram*, *Facebook*, *YouTube*, *Shopee*, atau *ChatGPT*)',
                    '• Ketik *ADMIN* jika ingin langsung order atau konsultasi dengan tim kami',
                ]),
                'admin_handoff_message' => implode("\n", [
                    'Siap Kak! Percakapan ini sudah kami teruskan ke *Admin Official Rajahemat* 👑',
                    '',
                    'Sambil menunggu balasan Admin, Kakak bisa langsung kirim format order berikut ya:',
                    '• Layanan / Produk: (mis. ChatGPT Plus / TikTok Followers Indo)',
                    '• Jumlah Order:',
                    '• Link / Username (khusus Booster):',
                    '',
                    'Mohon tunggu sebentar, Admin kami segera melayani Kakak 🙏',
                ]),
            ]);

            // 2. Weekly WIB shifts: Monday-Sunday (0..6) 08:00 - 22:00
            $account->businessHours()->delete();
            for ($day = 0; $day <= 6; $day++) {
                $account->businessHours()->create([
                    'day_of_week' => $day,
                    'start_time' => '08:00:00',
                    'end_time' => '22:00:00',
                    'is_active' => true,
                ]);
            }

            // 3. Holidays: 30 Dec 2026 - 1 Jan 2027
            $holidays = [
                ['holiday_date' => '2026-12-30', 'name' => 'Libur Akhir Tahun'],
                ['holiday_date' => '2026-12-31', 'name' => 'Libur Akhir Tahun'],
                ['holiday_date' => '2027-01-01', 'name' => 'Libur Tahun Baru 2027'],
            ];
            foreach ($holidays as $h) {
                $account->holidays()->updateOrCreate(
                    ['holiday_date' => $h['holiday_date']],
                    [
                        'name' => $h['name'],
                        'custom_message' => "Halo Kak! *Official Rajahemat* sedang {$h['name']}. Pesan Kakak tetap kami catat dan akan segera diproses saat kami buka kembali pada 2 Januari 2027 pukul 08.00 WIB 🙏",
                        'reopen_date' => '2027-01-02',
                        'reopen_note' => 'Buka kembali 2 Januari 2027 pukul 08.00 WIB',
                        'is_active' => true,
                    ],
                );
            }

            // 4. Catalog items (36 services, product_url = null for direct WA selling)
            $account->catalogItems()->delete();
            $catalogRows = $this->catalogDefinitions();
            foreach ($catalogRows as $row) {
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
                'body_template' => "Halo Kak! Selamat datang di *Official Rajahemat* — Your Friendly Digital Companion 👑\n\nSilakan balas dengan *angka pilihan* di bawah ini:",
                'action_type' => MenuNode::ACTION_SUBMENU,
                'sort_order' => 0,
                'is_root' => true,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '1',
                'title' => 'Promo ChatGPT AI Plus Private 🔥',
                'action_type' => MenuNode::ACTION_SHOW_CATALOG_CATEGORY,
                'target_category' => 'Aplikasi Premium',
                'sort_order' => 1,
                'is_root' => false,
                'is_active' => true,
            ]);

            $boosterSubmenu = MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '2',
                'title' => 'Pricelist Booster Sosial Media 🚀',
                'body_template' => 'Pilih platform sosial media yang ingin Kakak boost (Update Harga 2 Nov 2026):',
                'action_type' => MenuNode::ACTION_SUBMENU,
                'sort_order' => 2,
                'is_root' => false,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '3',
                'title' => 'Cara Order & Ketentuan Garansi',
                'body_template' => implode("\n", [
                    '*Cara Order & Ketentuan Garansi Official Rajahemat* 👑',
                    '',
                    '1. Pilih layanan dari menu atau ketik nama layanan yang diinginkan.',
                    '2. Ketik *ADMIN* atau balas *"Saya mau min"* lalu kirim jumlah order & link/username (khusus Booster, pastikan akun *tidak di-private*).',
                    '3. Lakukan pembayaran sesuai instruksi Admin, pesanan langsung kami proses.',
                    '',
                    '*Ketentuan Garansi:*',
                    '• ChatGPT AI Plus Private: Garansi *1 Minggu* (Fresh Bill, Private).',
                    '• Booster Sosmed (TikTok, IG, FB, Shopee, YT Views/Likes): Garansi *1 Bulan Refill*.',
                    '• YouTube Subscribers Real World: Garansi *7 Hari Refill*.',
                    '',
                    '📸 @officialrajahemat',
                ]),
                'action_type' => MenuNode::ACTION_STATIC_REPLY,
                'sort_order' => 3,
                'is_root' => false,
                'is_active' => true,
            ]);

            MenuNode::create([
                'whatsapp_account_id' => $account->id,
                'parent_id' => $rootMenu->id,
                'option_key' => '4',
                'title' => 'Hubungi Admin / Order Sekarang',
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

            // 6. Keyword Rules (26 rules, zero collision with reserved commands)
            $keywords = [
                [
                    'keyword' => 'saya mau min',
                    'match_type' => KeywordRule::MATCH_CONTAINS,
                    'priority' => 5,
                    'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN,
                    'response_text' => "Siap Kak! 🔥 Terima kasih sudah minat *Promo ChatGPT AI Plus Private* (Rp100.000/bln, min. 5 akun Rp95.000/akun).\n\nAdmin *Official Rajahemat* segera membalas — boleh langsung info mau order berapa akun ya Kak 🙏",
                ],
                ['keyword' => 'mau order', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 10, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'mau beli', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 12, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'order', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 15, 'action_type' => KeywordRule::ACTION_HANDOFF_ADMIN],
                ['keyword' => 'chatgpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 20, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Aplikasi Premium'],
                ['keyword' => 'chat gpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 21, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Aplikasi Premium'],
                ['keyword' => 'gpt', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 22, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Aplikasi Premium'],
                ['keyword' => 'ai plus', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 23, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Aplikasi Premium'],
                ['keyword' => 'promo', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 25, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Aplikasi Premium'],
                ['keyword' => 'tiktok', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 30, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster TikTok'],
                ['keyword' => 'instagram', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 31, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Instagram'],
                ['keyword' => 'ig', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 32, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Instagram'],
                ['keyword' => 'facebook', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 33, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Facebook'],
                ['keyword' => 'fb', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 34, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Facebook'],
                ['keyword' => 'youtube', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 35, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster YouTube'],
                ['keyword' => 'yt', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 36, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster YouTube'],
                ['keyword' => 'shopee', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 37, 'action_type' => KeywordRule::ACTION_SHOW_CATALOG_CATEGORY, 'target_category' => 'Booster Shopee'],
                ['keyword' => 'booster', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 40, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $boosterSubmenu->id],
                ['keyword' => 'followers', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 41, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $boosterSubmenu->id],
                ['keyword' => 'pricelist', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 42, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'harga', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 43, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                [
                    'keyword' => 'garansi',
                    'match_type' => KeywordRule::MATCH_CONTAINS,
                    'priority' => 45,
                    'action_type' => KeywordRule::ACTION_STATIC_REPLY,
                    'response_text' => implode("\n", [
                        '*Ketentuan Garansi Official Rajahemat* 👑',
                        '• ChatGPT AI Plus Private: Garansi *1 Minggu* (Fresh Bill).',
                        '• Booster Sosmed (TikTok, IG, FB, Shopee, YT Views/Likes): Garansi *1 Bulan Refill*.',
                        '• YouTube Subscribers Real World: Garansi *7 Hari Refill*.',
                        '',
                        'Ketik *MENU* untuk cek daftar harga atau *ADMIN* untuk klaim garansi/order.',
                    ]),
                ],
                ['keyword' => 'halo', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 50, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'hai', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 51, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'p', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 52, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'assalamualaikum', 'match_type' => KeywordRule::MATCH_CONTAINS, 'priority' => 53, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
                ['keyword' => 'min', 'match_type' => KeywordRule::MATCH_EXACT, 'priority' => 54, 'action_type' => KeywordRule::ACTION_OPEN_MENU_NODE, 'target_menu_node_id' => $rootMenu->id],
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
            "Konfigurasi & 36 produk katalog Official Rajahemat berhasil diterapkan dan diterbitkan (v{$snapshot->version}) untuk akun '{$account->label}' ({$account->waha_session_name})."
        );
    }

    /**
     * @return list<array{category: string, sort_order: int, name: string, short_description: string}>
     */
    private function catalogDefinitions(): array
    {
        return [
            // Aplikasi Premium (1)
            [
                'category' => 'Aplikasi Premium',
                'sort_order' => 1,
                'name' => 'ChatGPT AI Plus Private (1 Bulan)',
                'short_description' => 'Promo Rp100.000 (Normal Rp140.000, Hemat Rp40.000) · Grosir min. 5 akun: Rp95.000/akun · Fresh Bill, Plan Plus, Mode Chat/Work/Codex, Thinking Light/Medium · Garansi 1 Minggu. Balas "Saya mau min" untuk order!',
            ],

            // Booster TikTok (11)
            ['category' => 'Booster TikTok', 'sort_order' => 1, 'name' => 'TikTok Followers Real World', 'short_description' => 'Rp60.000 / 1.000 Followers · Min. Order: 100 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 2, 'name' => 'TikTok Followers Real Indonesia', 'short_description' => 'Rp160.000 / 1.000 Followers · Min. Order: 100 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 3, 'name' => 'TikTok Likes Real World', 'short_description' => 'Rp25.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 4, 'name' => 'TikTok Likes Real Indonesia', 'short_description' => 'Rp35.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 5, 'name' => 'TikTok Views Real World', 'short_description' => 'Rp1.200 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 6, 'name' => 'TikTok Views Real Indonesia', 'short_description' => 'Rp3.000 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 7, 'name' => 'TikTok Shares Real World', 'short_description' => 'Rp7.000 / 1.000 Shares · Min. Order: 1.000 Shares · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 8, 'name' => 'TikTok Shares Real Indonesia', 'short_description' => 'Rp9.000 / 1.000 Shares · Min. Order: 1.000 Shares · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 9, 'name' => 'TikTok Saves Real World', 'short_description' => 'Rp2.500 / 1.000 Saves · Min. Order: 1.000 Saves · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 10, 'name' => 'TikTok Saves Real Indonesia', 'short_description' => 'Rp4.000 / 1.000 Saves · Min. Order: 1.000 Saves · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster TikTok', 'sort_order' => 11, 'name' => 'TikTok Kustom Komentar Real Buzzer Indonesia', 'short_description' => 'Rp900.000 / 1.000 Komentar · Min. Order: 10 Komentar · Garansi: 1 Bulan Refill'],

            // Booster Instagram (13)
            ['category' => 'Booster Instagram', 'sort_order' => 1, 'name' => 'Instagram Followers Real World', 'short_description' => 'Rp45.000 / 1.000 Followers · Min. Order: 100 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 2, 'name' => 'Instagram Followers Real Indonesia', 'short_description' => 'Rp130.000 / 1.000 Followers · Min. Order: 1.000 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 3, 'name' => 'Instagram Likes Real World', 'short_description' => 'Rp15.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 4, 'name' => 'Instagram Likes Real Indonesia', 'short_description' => 'Rp65.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 5, 'name' => 'Instagram Views Real World', 'short_description' => 'Rp800 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 6, 'name' => 'Instagram Views Real Indonesia', 'short_description' => 'Rp1.500 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 7, 'name' => 'Instagram Repost Real World', 'short_description' => 'Rp15.000 / 1.000 Repost · Min. Order: 100 Repost · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 8, 'name' => 'Instagram Repost Real Indonesia', 'short_description' => 'Rp20.000 / 1.000 Repost · Min. Order: 100 Repost · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 9, 'name' => 'Instagram Saves Real World', 'short_description' => 'Rp7.000 / 1.000 Saves · Min. Order: 1.000 Saves · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 10, 'name' => 'Instagram Saves Real Indonesia', 'short_description' => 'Rp8.000 / 1.000 Saves · Min. Order: 1.000 Saves · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 11, 'name' => 'Instagram Story Views Real World', 'short_description' => 'Rp6.000 / 1.000 Story · Min. Order: 100 Story Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 12, 'name' => 'Instagram Story Views Real Indonesia', 'short_description' => 'Rp8.000 / 1.000 Story · Min. Order: 100 Story Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Instagram', 'sort_order' => 13, 'name' => 'Instagram Kustom Komentar Real Buzzer Indonesia', 'short_description' => 'Rp900.000 / 1.000 Komentar · Min. Order: 10 Komentar · Garansi: 1 Bulan Refill'],

            // Booster Facebook (4)
            ['category' => 'Booster Facebook', 'sort_order' => 1, 'name' => 'Facebook Followers Page/Profile Real World', 'short_description' => 'Rp15.000 / 1.000 Followers · Min. Order: 100 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Facebook', 'sort_order' => 2, 'name' => 'Facebook Post Likes Real World', 'short_description' => 'Rp15.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Facebook', 'sort_order' => 3, 'name' => 'Facebook Video Views Real World', 'short_description' => 'Rp2.000 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Facebook', 'sort_order' => 4, 'name' => 'Facebook Kustom Komentar Real Buzzer Indonesia', 'short_description' => 'Rp1.300.000 / 1.000 Komentar · Min. Order: 10 Komentar · Garansi: 1 Bulan Refill'],

            // Booster YouTube (4)
            ['category' => 'Booster YouTube', 'sort_order' => 1, 'name' => 'YouTube Subscribers Real World', 'short_description' => 'Rp250.000 / 1.000 Subscribers · Min. Order: 100 Subscribers · Garansi: 7 Hari Refill'],
            ['category' => 'Booster YouTube', 'sort_order' => 2, 'name' => 'YouTube Views Real World', 'short_description' => 'Rp55.000 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster YouTube', 'sort_order' => 3, 'name' => 'YouTube Likes Real World', 'short_description' => 'Rp35.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster YouTube', 'sort_order' => 4, 'name' => 'YouTube Likes Real Indonesia', 'short_description' => 'Rp55.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],

            // Booster Shopee (3)
            ['category' => 'Booster Shopee', 'sort_order' => 1, 'name' => 'Shopee Followers Real Indonesia', 'short_description' => 'Rp25.000 / 1.000 Followers · Min. Order: 100 Followers · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Shopee', 'sort_order' => 2, 'name' => 'Shopee Video Likes Real Indonesia', 'short_description' => 'Rp20.000 / 1.000 Likes · Min. Order: 100 Likes · Garansi: 1 Bulan Refill'],
            ['category' => 'Booster Shopee', 'sort_order' => 3, 'name' => 'Shopee Video Views Real Organic World', 'short_description' => 'Rp2.500 / 1.000 Views · Min. Order: 1.000 Views · Garansi: 1 Bulan Refill'],
        ];
    }
}
