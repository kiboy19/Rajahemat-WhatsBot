# Desain Fitur: Ekstrak & Sinkronisasi Kontak dari WhatsApp (WAHA GOWS)

**Tanggal:** 2026-12-03  
**Status:** Disetujui & Diimplementasikan  
**Target Branch:** `feat/waha-contact-sync`

---

## 1. Tujuan & Alasan (Intent & Why)

Saat ini kontak di Rajahemat hanya masuk melalui **pesan masuk (webhook)** atau **impor file CSV manual** di halaman Kontak (`/contacts`). Ketika Owner ingin mengirimkan **Broadcast pesan promosi** ke pelanggan yang sudah ada di HP WhatsApp Bisnis (kontak tersimpan maupun pelanggan yang pernah chat sebelumnya), Owner terpaksa mengekspor kontak dari HP ke CSV terlebih dulu.

Fitur ini menambahkan alur **Ekstrak & Sinkronisasi Kontak langsung dari sesi WAHA GOWS** dengan **Pratinjau & Seleksi 2 Langkah**, sehingga Owner dapat menarik kandidat kontak dari nomor WA terhubung, **membuang nomor pribadi/keluarga/supplier** sebelum disimpan, lalu langsung menyiapkannya sebagai audiens Broadcast (`Opt-In` + tag) tanpa merusak aturan kepatuhan `Opt-Out`.

---

## 2. Ruang Lingkup (Goals, Non-Goals, Anti-Goals)

### Goals
1. Owner dapat menarik kandidat kontak dari akun WhatsApp yang berstatus `working` dan sudah terverifikasi (`requires_manual_verification = false`).
2. Owner dapat memilih sumber ekstraksi:
   - **Kontak Tersimpan** (`contacts`) — `GET /api/contacts/all`
   - **Riwayat Chat 1-on-1** (`chats`) — `GET /api/{session}/chats`
   - **Keduanya** (`both`) — gabungan deduplikasi dengan label sumber `wa-kontak`, `wa-chat`, atau keduanya.
3. Resolver otomatis memanfaatkan `GET /api/{session}/lids` untuk memetakan `@lid` → nomor telepon E.164 bila tersedia di WAHA.
4. **Pratinjau & Seleksi sebelum Simpan (Opsi 2):**
   - Hasil tarikan disimpan sementara di **Redis** (`sync_token`, TTL 30 menit, scoped ke `actor_user_id` + `whatsapp_account_id`).
   - Owner dapat mencari, memfilter (mis. hanya kontak baru / sumber), mencentang atau membuang centang nomor yang tidak diinginkan, mengisi tag tambahan opsional, dan memilih apakah kontak terpilih ditandai sebagai `Opt-In`.
   - Saat klik **Simpan Kontak Terpilih**, hanya ID yang dipilih Owner yang disimpan ke PostgreSQL dalam batch transaksi (chunk 200).
5. Menambahkan **paginasi server-side** (50 kontak/halaman) + total hitungan pada halaman `/contacts` (menggantikan batas hardcoded `limit(200)`).

### Non-Goals
- Sinkronisasi otomatis terjadwal (cron) di latar belakang — sinkronisasi dipicu manual saat Owner menyiapkan broadcast.
- Mengimpor pesan riwayat chat ke Inbox (`conversations`/`messages`) — fitur ini khusus kontak & izin promosi.
- Mengimpor peserta grup (`@g.us`) atau saluran/status (`@newsletter`, `@broadcast`).
- Akses untuk role `admin` — tetap **Owner-only** mengikuti `ContactPolicy`.

### Anti-Goals (Kegagalan Mutlak)
- **TIDAK PERNAH** mengubah status kontak yang sudah `opted_out` kembali menjadi `opted_in` lewat sinkronisasi (kepatuhan R-08).
- **TIDAK PERNAH** memasukkan grup (`@g.us`), status/channel, nomor WA sendiri (`isMe` / `connected_phone_e164`), atau nomor tak valid ke daftar kontak Broadcast.
- **TIDAK PERNAH** mengizinkan ekstraksi dari akun yang `identity_mismatch`, belum terverifikasi, atau terputus.
- **TIDAK PERNAH** membiarkan satu Owner mengakses `sync_token` milik Owner lain atau mengganti akun target saat commit.
- **TIDAK PERNAH** mencatat daftar nomor/nama mentah pelanggan atau `WAHA_API_KEY` ke log aplikasi.

---

## 3. Batasan Teknis (Constraints)

- **VPS 3,8 GB RAM berbagi dengan Bot Telegram:** Tidak menambah container, tidak menambah tabel staging permanen di PostgreSQL, dan menjaga penggunaan memori tetap ringan.
- **WAHA Core Engine `GOWS` (`devlikeapro/waha:gows`):**
  - Mendukung `GET /api/contacts/all?session=...`, `GET /api/{session}/chats`, dan `GET /api/{session}/lids`.
  - Pagination dilakukan bertahap (mis. `limit=500`, `offset=0, 500, ...`) dengan batas aman **maksimal 5.000 kandidat unik** per tarikan agar bebas risiko HTTP timeout maupun OOM.
  - Jika endpoint tertentu mengembalikan struktur field yang sedikit berbeda antar versi GOWS (mis. `id` string atau object `_serialized`, `name` vs `pushname` vs `shortName`), parser harus defensif dan toleran.
- **Skema Database Eksisting (Nol Migrasi Baru):**
  - Tabel `contacts` memiliki `unique(whatsapp_account_id, external_chat_id)` dan `unique(whatsapp_account_id, phone_e164)`.
  - Tabel `contact_consents.source` bertipe `varchar(40)` → menambah konstanta `ContactConsent::SOURCE_WAHA_SYNC = 'waha_sync'`.

---

## 4. Pendekatan yang Dipertimbangkan & Dipilih (Approaches)

| Pendekatan | Ringkasan | Trade-off | Status |
| --- | --- | --- | --- |
| **A. Tarik Langsung + Cache Pratinjau Redis (TTL 30 Menit)** | Server mengambil data WAHA langsung saat klik Pratinjau, menyaring/deduplikasi, menyimpannya ke Redis dengan `sync_token`, lalu Commit hanya mengirim ID terpilih dari browser. | Sangat ringan untuk VPS 3,8 GB, nol tabel DB baru, payload commit sangat kecil, validasi integritas di server. Batas aman 5.000 kontak/tarikan agar tidak HTTP timeout. | **Dipilih oleh Pemilik** |
| **B. Queue Worker + Tabel Staging PostgreSQL** | Tarikan diproses async di `worker-high` ke 2 tabel staging baru + polling status + pruner retensi. | Tahan >10.000 kontak & tahan refresh berjam-jam, namun kompleksitas tinggi (2 tabel, job, polling, pruner) dan berlebihan untuk skala UMKM. | Ditolak |
| **C. Tanpa Cache Server (Kirim JSON Penuh ke Browser lalu POST Balik)** | Browser menyimpan seluruh array kontak dan mengirim ulang semuanya saat klik Simpan. | Payload POST besar saat ribuan kontak (rawan limit Nginx/PHP), perlu validasi ulang dari nol. | Ditolak |

---

## 5. Rancangan Teknis Detail (Pendekatan A)

### 5.1 Ekstensi WAHA Gateway (`app/Domains/Waha/`)

Menambahkan 3 DTO ringan dan 3 method pada `WahaGatewayInterface` + `WahaHttpClient`:

- **DTO baru:**
  - `WahaContactEntry(string $id, ?string $phoneE164, ?string $name, ?string $pushName, bool $isMe, bool $isGroup, bool $isMyContact)`
  - `WahaChatEntry(string $id, ?string $name, ?int $lastMessageTimestampUtc)`
  - `WahaLidMapping(string $lid, ?string $phoneE164, ?string $chatId)`
- **Method pada `WahaGatewayInterface`:**
  - `listContacts(string $sessionName, int $limit = 500, int $offset = 0): array` → `GET /api/contacts/all?session={session}&limit={limit}&offset={offset}`
  - `listChats(string $sessionName, int $limit = 500, int $offset = 0): array` → `GET /api/{session}/chats?limit={limit}&offset={offset}`
  - `listLids(string $sessionName, int $limit = 1000, int $offset = 0): array` → `GET /api/{session}/lids?limit={limit}&offset={offset}` (toleran 404/unsupported → kembalikan `[]` tanpa menggagalkan sync).

Catatan defensif pagination: hentikan loop jika halaman mengembalikan `[]`, `< $limit` item, halaman berulang identik (jika versi WAHA mengabaikan `offset`), atau total sudah menyentuh batas aman `5.000`.

### 5.2 Layanan Sinkronisasi (`app/Domains/Contacts/Services/WahaContactSyncService.php`)

Dua operasi utama:

#### A. `preview(User $actor, WhatsappAccount $account, string $source): WahaSyncPreviewResult`
1. Validasi akun: wajib `$account->canSendOutbound()` (`connection_status === 'working' && ! $account->requires_manual_verification`); jika tidak, lempar `ValidationException`.
2. Tarik peta LID (`listLids`) dalam mode best-effort untuk melengkapi resolusi `@lid` → `phone_e164`.
3. Tarik data sesuai `$source` (`contacts`, `chats`, atau `both`):
   - **Filter otomatis & statistik dilewati (`skipped_stats`):**
     - `groups`: ID berakhiran `@g.us` atau `isGroup === true`.
     - `non_personal`: `@broadcast`, `@newsletter`, `status@broadcast`.
     - `self`: `isMe === true` atau nomor sama dengan `$account->connected_phone_e164` / `$account->expected_phone_e164`.
     - `unresolved_lid`: ID `@lid` yang tidak punya padanan nomor telepon di peta LID.
     - `invalid_phone`: gagal normalisasi ke format E.164 valid (`^\+[1-9]\d{7,14}$`).
   - Untuk sumber `contacts`, prioritaskan kontak tersimpan (`isMyContact === true`, atau fallback jika field `isMyContact` tidak dikirim WAHA GOWS maka semua kontak personal valid yang punya `name`/`pushName`).
   - Deduplikasi berdasarkan `phone_e164` dengan `key` deterministik (mis. `phone_e164` tanpa `+`, contoh `6281234567890`).
   - Jika nomor ditemukan di kedua sumber (`contacts` & `chats`), gabungkan `source_tags = ['wa-kontak', 'wa-chat']` dan pilih nama terbaik (prioritas: `name` dari kontak tersimpan → `name` chat → `pushName`).
4. Cocokkan batch kandidat terhadap tabel `contacts` + `contact_consents` milik `$account->id` (pencocokan via `phone_e164`, `external_chat_id`, atau `external_lid`):
   - Tentukan `match_status` per item:
     - `new` (belum ada di DB)
     - `existing_unknown` (sudah ada, izin `unknown`)
     - `existing_opted_in` (sudah ada, izin `opted_in`)
     - `existing_opted_out` (sudah ada, izin `opted_out` — **terkunci**)
   - Tentukan default centang di UI: `default_selected = ($matchStatus !== 'existing_opted_out')` (atau saat filter "Hanya Baru" dipakai di UI).
5. Simpan payload kanonik pratinjau ke Redis cache dengan kunci `waha_contact_sync:{token}` (UUID v4) berisi `{ user_id, whatsapp_account_id, source, created_at, truncated, items_by_key }` dengan **TTL 30 menit**.
6. Kembalikan DTO `WahaSyncPreviewResult` berisi `sync_token`, `expires_at`, `truncated`, `skipped_stats`, `counts` (total, new, existing, opted_out), dan daftar `items` untuk ditampilkan di modal pratinjau.

#### B. `commit(User $actor, string $syncToken, int $accountId, array $selectedKeys, bool $markOptedIn, string $extraTagsRaw, ?string $ipAddress): WahaSyncCommitResult`
1. Ambil payload dari Redis key `waha_contact_sync:{token}`:
   - Jika tidak ditemukan/kedaluwarsa → `ValidationException` ("Sesi pratinjau sudah kedaluwarsa, silakan tarik pratinjau ulang.").
   - Verifikasi `$payload['user_id'] === $actor->id` dan `$payload['whatsapp_account_id'] === $accountId` (cegah IDOR/cross-account tampering).
2. Pastikan akun masih aktif (`canSendOutbound()`).
3. Filter `$selectedKeys` hanya yang benar-benar ada di `$payload['items_by_key']` (dedup). Jika kosong → `ValidationException`.
4. Parse `$extraTagsRaw` (koma atau `|`, lowercase, maks 50 karakter per tag, unik).
5. Dalam `DB::transaction`, proses per **chunk 200 item**:
   - Ambil kontak eksisting untuk `whatsapp_account_id` (by `phone_e164`, `external_chat_id`, dan `external_lid`) + lock `contact_consents` (`lockForUpdate()`).
   - **Buat atau perbarui `Contact`:**
     - Jika belum ada: buat dengan `external_chat_id = "{digits}@c.us"`, `phone_e164`, `external_lid` (jika diketahui), `display_name`, `tags = array_values(array_unique([...source_tags, ...extra_tags]))`.
     - Jika sudah ada (termasuk jika ketemu lewat `external_lid` tanpa `phone_e164`):
       - Gabungkan tag secara non-destruktif (`existing_tags + source_tags + extra_tags`).
       - Isi `phone_e164` jika masih kosong (dan tidak bentrok dengan baris lain) serta set `identity_needs_review = false` bila tadinya `@lid` murni.
       - Isi `external_lid` jika masih kosong dan tersedia.
       - Isi `display_name` jika saat ini kosong (jangan menimpa nama yang sudah dirapikan Owner di dashboard).
   - **Terapkan izin promosi (jika `$markOptedIn === true`):**
     - **HARD GUARD:** Jika `$consent->status === 'opted_out'`, **lewati perubahan izin**, naikkan `$skippedOptedOut++`, jangan ubah consent maupun buat history opt-in.
     - Jika consent belum ada atau berstatus `unknown`: buat/update menjadi `opted_in` dengan `source = ContactConsent::SOURCE_WAHA_SYNC`, `consented_at = $now`, `updated_by_user_id = $actor->id`, dan catat `ConsentHistory` (`note`: *"Disinkronkan dari WhatsApp (sumber: ...) oleh {actor->name}."*).
6. Catat `AuditLog` (`action = 'contacts.waha_synced'`, `metadata` berisi ringkasan angka & `source`, tanpa PII).
7. Hapus key Redis `waha_contact_sync:{token}` setelah commit sukses (one-time use) dan kembalikan `WahaSyncCommitResult`.

### 5.3 Endpoint HTTP & Routing (`routes/web.php` + `ContactController`)

Semua di bawah middleware `['auth', 'active']` dan `Gate::authorize('manage', Contact::class)` (Owner-only):

- `POST /contacts/waha-sync/preview` → `ContactController::previewWahaSync` (mengembalikan JSON pratinjau; rate-limited mis. `throttle:10,1` agar tidak spam WAHA).
- `POST /contacts/waha-sync/commit` → `ContactController::commitWahaSync` (Inertia redirect `back()` dengan flash `success` + `syncSummary`, sama persis dengan pola `importSummary` pada Impor CSV).
- `GET /contacts` → `ContactController::index` ditingkatkan dari `limit(200)` menjadi `paginate(50)->withQueryString()` + mengirim metadata paginasi (`current_page`, `last_page`, `per_page`, `total`, `from`, `to`) serta `can_sync` (`connection_status === 'working' && !requires_manual_verification`) pada daftar `accounts`.

### 5.4 Antarmuka Pengguna (`resources/js/Pages/Contacts/Index.tsx`)

1. **Kartu "Sinkronisasi Kontak dari WhatsApp"** (berdampingan/sejajar rapi dengan kartu Impor CSV di atas tabel Kontak):
   - Pilih **Nomor WhatsApp** (menampilkan status koneksi; akun non-`working` atau belum verifikasi dinonaktifkan dengan keterangan singkat).
   - Pilih **Sumber Data**: `Keduanya (Kontak + Chat)` *(default)*, `Kontak Tersimpan di HP`, atau `Riwayat Chat 1-on-1`.
   - Tombol **Tarik Pratinjau dari WhatsApp** (loading state jelas: *"Menarik data dari WhatsApp..."*).
   - Menampilkan **Ringkasan Sinkronisasi Terakhir** (`syncSummary`) setelah commit berhasil.
2. **Modal Pratinjau & Seleksi Kontak** (terbuka otomatis saat pratinjau berhasil):
   - **Header & Ringkasan:** Jumlah kandidat valid, jumlah baru, jumlah sudah ada, jumlah `Opt-Out` terkunci, serta info ringkas item otomatis dilewati (grup, nomor sendiri, `@lid` tanpa nomor). Peringatan halus jika hasil terpotong batas aman 5.000.
   - **Toolbar Filter Pratinjau (instan di client):**
     - Pencarian nama / nomor telepon.
     - Filter status: `Semua`, `Hanya Kontak Baru`, `Sudah Ada`.
     - Filter sumber: `Semua Sumber`, `Kontak HP`, `Riwayat Chat`.
     - Tombol cepat: `Pilih Semua yang Tampil` / `Hapus Pilihan yang Tampil`.
   - **Tabel Daftar Kandidat (scrollable):**
     - Checkbox per baris (baris `Opt-Out` otomatis tidak dicentang & diberi badge `Opt-Out · Dilindungi`).
     - Nama, Nomor E.164, Badge Sumber (`wa-kontak`, `wa-chat`), Badge Status di Sistem.
   - **Footer Commit:**
     - Input opsional **Tag Tambahan** (contoh: `promo-ramadan`, pisahkan koma/`|`).
     - Checkbox: **"Tandai kontak terpilih sebagai Opt-In (siap terima broadcast)"** *(default dicentang; kontak `Opt-Out` tetap terkunci)*.
     - Penghitung real-time: *"Terpilih: X kontak"* + tombol **Simpan X Kontak Terpilih**.
3. **Kontrol Paginasi** di bagian bawah tabel Kontak utama (Menampilkan X–Y dari Z kontak + tombol Sebelumnya/Berikutnya).

---

## 6. Yang Diserahkan ke Implementor (Left to the Builder)

- Penamaan internal method helper dan struktur komponen React pendukung (mis. memisahkan `WahaSyncModal.tsx` di `resources/js/Components/Contacts/` agar `Contacts/Index.tsx` tetap rapi).
- Detail pesan error ramah pengguna dalam Bahasa Indonesia saat WAHA timeout / error 5xx / 404.
- Pengaturan unit & feature test lengkap menggunakan fake `WahaGatewayInterface` (termasuk pengujian kepatuhan `opted_out`, isolasi `sync_token` antar-user/antar-akun, deduplikasi `contacts` + `chats` + `@lid`, filter grup/self, paginasi `/contacts`, serta penolakan akun non-`working` dan role `admin`).

---

## 7. Rencana Verifikasi

- Feature tests baru (`tests/Feature/WahaContactSyncTest.php`) menguji seluruh skenario happy-path, edge case, keamanan RBAC/IDOR, kepatuhan `opted_out`, dan paginasi `/contacts`.
- Unit test parser WAHA di `WahaHttpClientTest` untuk `listContacts`, `listChats`, `listLids` (termasuk pagination loop guard & toleransi 404).
- Seluruh regression suite eksisting (`php artisan test --do-not-cache-result`), `npx.cmd tsc --noEmit`, dan `npm.cmd run build` wajib hijau 100%.
