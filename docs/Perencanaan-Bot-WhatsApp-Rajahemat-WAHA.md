# Perencanaan Pengembangan Bot WhatsApp Bisnis Rajahemat dengan WAHA

**Status dokumen** · Rancangan pengembangan  
**Tanggal** · 2 Desember 2026

## 1. Latar belakang dan tujuan

Rajahemat membutuhkan satu dashboard untuk mengelola beberapa nomor WhatsApp bisnis. Setiap nomor dapat menjalankan jam operasional, balasan otomatis, dan menu layanan sendiri. Admin bisa menangani percakapan dari inbox serta mengirim promo teks atau gambar kepada kontak yang telah menyetujui penerimaan promosi.

WAHA menjadi penghubung antara WhatsApp dan aplikasi. Setiap nomor dihubungkan sebagai satu sesi melalui QR perangkat tertaut. Laravel mengelola aturan bisnis, inbox, antrean pengiriman, dan jadwal. Target uji awal adalah dua nomor, satu alur produk yang lengkap, satu inbox bersama, dan satu kampanye kecil dengan penerima uji yang telah memberi izin.

## 2. Ruang lingkup

| Cakupan versi pertama | Pengembangan lanjutan |
| --- | --- |
| Dashboard privat, pengelolaan multi-nomor, pemindaian QR, dan status sesi | Beberapa bisnis dalam satu instalasi dengan organisasi terpisah |
| Jam kerja mingguan, balasan di luar jam kerja dan hari libur, keyword, dan fallback | Impor kalender hari libur dan aturan keyword lebih kompleks |
| Menu teks bernomor dengan submenu, kembali, menu utama, dan hubungi admin | Komponen interaktif WhatsApp setelah dukungan engine dan klien teruji |
| Inbox chat pribadi, penugasan admin, dan pengambilalihan percakapan | Analitik respons, catatan internal, dan template balasan admin |
| Katalog sederhana untuk satu alur produk, jawaban umum, dan tautan produk | Integrasi stok, pembayaran, dan sistem pesanan |
| Broadcast teks atau satu gambar dengan caption, langsung atau terjadwal sekali | Jadwal berulang dan laporan kampanye lintas periode |

Asumsi rancangan awal adalah satu organisasi Rajahemat, dua peran dashboard, dan kampanye yang memakai satu nomor pengirim. Satu kontak dapat memiliki percakapan dengan lebih dari satu nomor Rajahemat. Setiap percakapan tetap menyimpan status menu dan penanggung jawabnya sendiri.

## 3. User story dan kriteria penerimaan

| ID | Sebagai pengguna, saya ingin… | Kriteria penerimaan |
| --- | --- | --- |
| US-01 | Sebagai pemilik, menghubungkan dan memberi label pada beberapa nomor WhatsApp. | Dua nomor tampil dengan identitas dan status sesi masing-masing. Putusnya salah satu sesi tidak menghentikan sesi lain. |
| US-02 | Sebagai pemilik, mengatur respons berdasarkan jam operasional dan hari libur. | Pesan yang masuk saat buka, tutup, dan libur mengikuti aturan yang diterbitkan untuk nomor tersebut. Hari libur dapat memiliki pesan dan tanggal buka kembali sendiri. |
| US-03 | Sebagai pelanggan, mengetik kata kunci untuk menemukan produk atau informasi. | Keyword aktif membuka jawaban atau menu terkait. Pesan yang tidak cocok mendapat arahan sesuai aturan fallback. |
| US-04 | Sebagai pelanggan, membuka submenu dan kembali ke menu sebelumnya. | Pilihan angka mengikuti menu yang sedang aktif. Pelanggan dapat kembali satu tingkat, kembali ke awal, dan meminta admin. |
| US-05 | Sebagai admin, melihat percakapan dan mengambil alih dari bot. | Admin dapat memfilter inbox berdasarkan nomor, membalas dari nomor terkait, dan mengaktifkan kembali bot untuk percakapan tersebut. |
| US-06 | Sebagai pemilik, membuat kampanye teks atau gambar. | Dashboard menampilkan preview, nomor pengirim, jumlah penerima yang memenuhi syarat, dan daftar tujuan sebelum konfirmasi. |
| US-07 | Sebagai pemilik, mengirim kampanye sekarang atau menjadwalkannya. | Jadwal tampil dalam WIB. Kampanye berstatus terjadwal dapat dibatalkan sebelum pengiriman dan hasil dicatat per penerima. |
| US-08 | Sebagai pelanggan, berhenti menerima pesan promosi. | Setelah opt-out tercatat, sistem mengecualikan kontak dari kampanye berikutnya serta tujuan terjadwal yang masih menunggu. Pelanggan tetap bisa menggunakan layanan chat. |

## 4. User requirements

| ID | Kebutuhan | Prioritas |
| --- | --- | --- |
| UR-01 | Pemilik menghubungkan, melihat status, dan menautkan ulang nomor WhatsApp melalui dashboard. | Wajib |
| UR-02 | Pemilik mengelola jam kerja, tanggal libur, keyword, dan menu secara terpisah per nomor. | Wajib |
| UR-03 | Pelanggan dapat menerima balasan sesuai jadwal, mencari informasi lewat keyword, dan menavigasi menu bertingkat dengan teks. | Wajib |
| UR-04 | Admin mempunyai inbox bersama, dapat mengambil alih percakapan, serta membalas dari nomor penerima pesan. | Wajib |
| UR-05 | Pemilik dapat menyiapkan, meninjau, mengirim, menjadwalkan, dan membatalkan broadcast teks atau gambar. | Wajib |
| UR-06 | Pemilik dapat mengelola persetujuan promosi dan melihat hasil kampanye per penerima. | Wajib |
| UR-07 | Pemilik dapat memelihara informasi produk sederhana dan menghubungkannya ke pilihan menu atau respons keyword. | Wajib |

## 5. Software requirements

### 5.1 Persyaratan fungsional

| ID | Persyaratan sistem | Kebutuhan terkait |
| --- | --- | --- |
| FR-01 | Buat pemetaan unik antara nomor bisnis dan sesi WAHA. Tampilkan QR dengan akses pemilik serta status siap, perlu dipindai, atau terputus. Saat sesi tersambung, periksa identitas nomor sebelum mengaktifkan pengiriman. | UR-01 |
| FR-02 | Terima webhook WAHA melalui endpoint internal. Verifikasi HMAC atas body mentah, kenali sesi, lalu simpan atau deduplikasi event sebelum mengembalikan respons sukses. Proses evaluasi pesan di worker. | UR-01, UR-03, UR-04 |
| FR-03 | Urutkan evaluasi pesan dalam percakapan yang sama. Simpan state menu per sesi dan kontak. Cegah pesan keluar dari WAHA memicu auto-reply, termasuk pantulan balasan bot dan admin. | UR-03, UR-04 |
| FR-04 | Sediakan jadwal mingguan dengan beberapa rentang per hari, tanggal libur dengan pesan khusus, dan perintah menu. Simpan konfigurasi per nomor dan validasi konflik jadwal, keyword, serta tujuan submenu sebelum diterbitkan. | UR-02, UR-03 |
| FR-05 | Tampilkan percakapan dan pesan masuk maupun keluar di inbox. Terapkan mode Bot atau Admin per percakapan. Periksa ulang mode sebelum worker mengirim balasan bot. | UR-04 |
| FR-06 | Buat draf kampanye dengan satu sesi pengirim, teks atau gambar dan caption, serta penerima bertag atau dipilih manual. Dedup penerima per kampanye. Saat konfirmasi, simpan snapshot konten, pengirim, waktu, dan daftar penerima. | UR-05, UR-06 |
| FR-07 | Daftarkan kampanye langsung atau terjadwal di PostgreSQL. Saat jatuh tempo, scheduler melepas pekerjaan ke antrean. Worker membaca ulang status kampanye, sesi, dan izin promosi sebelum memulai kirim per penerima. | UR-05, UR-06 |
| FR-08 | Catat hasil per penerima dan ID pesan WAHA bila tersedia. Hubungkan event acknowledgment bila didukung engine. Batasi percobaan ulang pada kegagalan yang diketahui belum mengirim pesan. | UR-06 |
| FR-09 | Simpan status persetujuan promosi per kontak dan nomor bisnis, termasuk waktu dan sumber persetujuan. Proses perintah berhenti, misalnya `STOP`, sebelum aturan balasan lain. | UR-06 |
| FR-10 | Simpan item katalog dengan nama, deskripsi singkat, status aktif, dan tautan opsional. Menu dan keyword dapat menampilkan item atau kategori yang masih aktif. | UR-02, UR-07 |

### 5.2 Persyaratan nonfungsional

| Aspek | Ketentuan |
| --- | --- |
| Akses | Pemilik mengelola sesi, aturan, kampanye, dan pengguna. Admin inbox melihat dan membalas nomor yang ditugaskan. Terapkan otorisasi di server untuk tiap operasi. |
| Keamanan | Sajikan dashboard melalui HTTPS. Tempatkan WAHA, PostgreSQL, Redis, dan webhook di jaringan internal. Simpan API key, kunci HMAC, serta data sesi sebagai rahasia dan batasi akses QR serta media. |
| Privasi | Simpan pesan dan media sesuai kebutuhan operasional. Batasi akses file gambar dan hindari isi chat, QR, serta rahasia di log. Tentukan retensi pesan dan media sebelum rilis. |
| Keandalan | Simpan draf, konfirmasi kampanye, dan status per tujuan secara transaksional. Gunakan klaim atomik dan deduplikasi event untuk mengendalikan pekerjaan paralel serta restart. |
| Pemulihan | Pantau kesehatan sesi, jalannya scheduler, antrean, dan error webhook. Cadangkan PostgreSQL dan media. Uji pemulihan basis data, lalu verifikasi setiap sesi yang dipulihkan sebelum aktif kembali. |
| Waktu | Simpan timestamp dalam UTC dan tampilkan jadwal serta batas operasional memakai `Asia/Jakarta`. Simpan waktu pesan dari provider agar pesan terlambat tidak diproses sebagai pesan baru. |

### 5.3 Model data

| Entitas | Isi utama |
| --- | --- |
| Pengguna dan akses nomor | Peran pemilik atau admin, penugasan per nomor |
| Akun WhatsApp | Label, identitas nomor, nama sesi WAHA, status koneksi, konfigurasi aktif |
| Jadwal operasional dan hari libur | Hari, rentang jam, tanggal pengecualian, respons, dan informasi buka kembali |
| Menu, pilihan, dan keyword | Menu induk, pilihan angka, target submenu atau tindakan, keyword yang sudah dinormalisasi, dan prioritas |
| Produk | Nama, kategori, deskripsi, tautan, dan status aktif |
| Kontak dan persetujuan promosi | Identitas chat, nomor bisnis terkait, status izin, sumber, timestamp, dan histori perubahan |
| Percakapan dan pesan | Akun, chat, admin, mode, state menu, isi atau referensi media, ID provider, dan status pesan |
| Kampanye dan penerima | Konten, media, pengirim, waktu kirim, snapshot penerima, status pengiriman, ID pesan provider, dan hasil upaya |
| Event webhook dan audit | Identitas event bila tersedia, sesi, jenis, waktu, status pemrosesan, dan perubahan penting |

Gunakan identitas chat yang diberikan WAHA sebagai referensi di dalam sesi, serta ID internal untuk relasi aplikasi. Uji format ID dan pencocokan kontak pada engine yang dipilih sebelum membuat aturan normalisasi nomor.

## 6. Core features dan aturan operasional

### 6.1 Auto-reply dan prioritas aturan

| Urutan evaluasi | Perilaku |
| --- | --- |
| 1. Kelayakan pesan | Hanya pesan masuk baru dari chat pribadi. Abaikan event duplikat, chat grup, status, serta pesan keluar. |
| 2. Opt-out promosi | Catat perintah berhenti segera. Kirim konfirmasi singkat satu kali untuk perubahan status tersebut. |
| 3. Mode Admin | Simpan pesan di inbox. Selama admin memegang percakapan, hentikan auto-reply layanan. |
| 4. Hari libur atau di luar jam kerja | Hari libur mengalahkan jadwal mingguan. Kirim pemberitahuan sesuai kondisi, maksimal sekali per percakapan sepanjang periode tutup yang sama. Pesan berikutnya tetap masuk inbox. |
| 5. Navigasi menu | Proses perintah global seperti `MENU`, `KEMBALI`, atau `ADMIN`, lalu pilihan angka sesuai submenu aktif. |
| 6. Keyword | Cocokkan teks tanpa membedakan kapitalisasi setelah spasi dirapikan. Gunakan kecocokan persis sebagai default. |
| 7. Fallback | Arahkan pelanggan ke menu atau admin. Untuk pilihan angka yang keliru, tampilkan pilihan menu aktif. Batasi pengulangan fallback pada pesan berturut-turut. |

Aturan awal memakai jadwal hari libur dan luar jam untuk menghentikan balasan layanan lainnya selama tutup. Admin tetap bisa membalas dari inbox. Jam buka memakai batas mulai inklusif dan batas tutup eksklusif. Rentang yang melintasi tengah malam dapat diatur dalam dua bagian pada dua hari yang berurutan.

### 6.2 Menu bertingkat dan katalog

| Posisi | Contoh isi | Navigasi |
| --- | --- | --- |
| Menu utama | `1` Lihat produk · `2` Cara pemesanan · `3` Bantuan | Ketik `MENU` untuk kembali ke sini. |
| Menu produk | `1` Kategori pertama · `2` Kategori kedua · `0` Kembali | `0` atau `KEMBALI` kembali ke menu induk. |
| Detail produk | Nama, keterangan singkat, dan tautan jika tersedia | `ADMIN` membuat permintaan bantuan dan mengalihkan mode percakapan ke Admin. |

Setelah admin mengembalikan percakapan ke bot, reset state ke menu utama untuk pesan masuk berikutnya. Jika menu aktif dihapus atau dinonaktifkan setelah konfigurasi diterbitkan, arahkan pelanggan kembali ke menu utama saat navigasi berikutnya.

### 6.3 Inbox admin

Inbox menampilkan nomor penerima, kontak, pesan terakhir, admin yang menangani, dan mode percakapan. Admin dapat memfilter per nomor dan mengambil alih dari halaman chat. Pesan yang sudah diserahkan oleh worker ke WAHA dapat tetap muncul sesaat setelah pengambilalihan. Untuk pesan yang masih menunggu di antrean, worker memeriksa mode terbaru sebelum mengirim.

### 6.4 Broadcast

- Kampanye menggunakan satu nomor pengirim dan satu konten berupa teks saja atau gambar dengan caption.
- Saat memilih penerima, dashboard menghitung kontak yang mempunyai persetujuan aktif untuk nomor pengirim. Saat dikirim, worker memeriksa ulang izin agar opt-out setelah penjadwalan tetap berlaku.
- Pengiriman langsung masuk antrean setelah konfirmasi. Jadwal sekali kirim dijalankan oleh Laravel Scheduler di server. Tetapkan batas waktu akhir kampanye saat penjadwalan agar pesan yang kehilangan relevansi tidak dikirim otomatis setelah masa gangguan.
- Dashboard dapat menjeda pekerjaan yang masih menunggu atau membatalkan penerima yang belum mulai diproses. Untuk kiriman yang sudah diajukan ke WAHA, dashboard menampilkan hasil aktual saat tersedia.
- Batasi jumlah pekerjaan berjalan per nomor agar inbox dan balasan layanan tetap responsif. Kampanye yang ditahan karena sesi putus menunggu keputusan pemilik dan masa berlaku kampanye tetap diperiksa.

## 7. Alur kerja sistem

### 7.1 Menghubungkan nomor

1. Pemilik membuat akun WhatsApp baru di dashboard dan memberi label bisnis.
2. Laravel membuat sesi WAHA untuk akun tersebut. Pemilik memindai QR melalui perangkat tertaut pada WhatsApp.
3. Laravel menyinkronkan status dan mencocokkan identitas nomor setelah sesi siap.
4. Pemilik menerbitkan jadwal kerja, daftar hari libur, aturan keyword, dan menu bagi nomor itu.
5. Jika sesi putus, dashboard menampilkan nomor yang terdampak. Worker menahan pengiriman baru dari sesi tersebut. Setelah sesi pulih, pemilik dapat melanjutkan siaran yang belum kedaluwarsa, dan balasan otomatis yang sudah kedaluwarsa dilewati.

### 7.2 Menerima dan membalas chat

1. WhatsApp menerima pesan, lalu WAHA mengirim event ke webhook Laravel.
2. Laravel memverifikasi sumber dan menyimpan event secara idempoten. Worker memperbarui inbox dan mengambil kunci percakapan agar state menu diproses berurutan.
3. Worker menilai izin promosi, mode percakapan, kalender, menu, dan keyword menurut urutan aturan.
4. Ketika ada respons, aplikasi menyimpan rencana balasan, memeriksa kembali mode percakapan serta sesi, lalu mengirim lewat WAHA. Inbox mencatat hasil pengiriman.

### 7.3 Menjalankan kampanye

1. Pemilik memilih nomor pengirim, menyusun konten, memilih audiens, dan meninjau preview.
2. Setelah konfirmasi, aplikasi menyimpan snapshot kampanye. Scheduler menjadikan pekerjaan layak diproses saat waktunya tiba.
3. Worker mengklaim tujuan per penerima, membaca ulang status kampanye, izin, dan sesi, lalu mengirim lewat WAHA. Status kampanye diringkas dari hasil tiap penerima.
4. Pemilik meninjau kesalahan dan dapat mengulang pengiriman ke penerima yang sudah dipastikan gagal sebelum pesan dikirim.

| Status penerima | Arti |
| --- | --- |
| Menunggu | Penerima tercatat dan belum diklaim worker. |
| Tertahan | Sesi atau kampanye sedang dijeda. |
| Diproses | Worker sudah mengklaim tujuan dan sedang menangani pengiriman. |
| Diajukan ke WAHA | API mengembalikan hasil penerimaan pengiriman. |
| Terkonfirmasi | Event yang tersedia mengonfirmasi status pengiriman atau penerimaan. Simpan tingkat acknowledgment yang dilaporkan. |
| Gagal | Aplikasi mempunyai bukti pengiriman gagal. Catat penyebabnya. |
| Perlu diperiksa | Koneksi terputus atau timeout setelah permintaan sehingga hasil belum diketahui. Tahan pengiriman ulang sampai ada bukti. |
| Dilewati atau dibatalkan | Kontak tidak lagi memenuhi syarat, batas waktu habis, atau pemilik menghentikan tugas sebelum mulai dikirim. |

## 8. Tech stack

| Lapisan | Pilihan | Peran |
| --- | --- | --- |
| Backend | Laravel | Autentikasi, otorisasi, webhook, aturan bisnis, inbox, kampanye, dan audit |
| Dashboard | React + Inertia.js | Antarmuka untuk nomor, QR, menu, inbox, dan kampanye dalam satu proyek Laravel |
| Integrasi WhatsApp | WAHA Core, self-hosted | Sesi per nomor, QR, pengiriman teks dan gambar, serta event pesan dan sesi |
| Database | PostgreSQL | Sumber data untuk konfigurasi, percakapan, snapshot kampanye, dan status per penerima |
| Antrean dan penguncian | Redis + Laravel Queue | Worker balasan dan broadcast, kunci percakapan, serta kontrol konkurensi per sesi |
| Jadwal | Laravel Scheduler | Melepas kampanye saat jatuh tempo serta memeriksa pekerjaan tertahan atau kedaluwarsa |
| Media | Volume privat atau object storage kompatibel S3 | Penyimpanan gambar dan akses terbatas untuk preview serta pengiriman |
| Deployment | Docker Compose pada VPS, reverse proxy HTTPS | Menjalankan dashboard, worker, scheduler, WAHA, PostgreSQL, dan Redis dengan volume persisten |

Dokumentasi WAHA menyebut fitur multi-sesi dan media tersedia di WAHA Core sejak versi 2026.6.1. Pilih dan kunci versi image setelah pengujian. Bandingkan kandidat engine berdasarkan kestabilan dua sesi, pengiriman gambar dengan caption, ketepatan event masuk dan keluar, serta hasil setelah restart. Dokumentasi WAHA menjelaskan bahwa payload dapat berbeda antar-engine. [WAHA Core dan Plus](https://waha.devlike.pro/docs/how-to/waha-plus/) · [Engine WAHA](https://waha.devlike.pro/docs/engines/).

## 9. Tahapan pengembangan dan kriteria rilis

| Tahap | Pekerjaan | Kriteria selesai |
| --- | --- | --- |
| 1. Uji integrasi WAHA | Nyalakan dua sesi uji, pindai QR, terima webhook, kirim teks dan gambar, uji restart serta QR ulang. | Kedua sesi dapat mengirim dan menerima dengan identitas yang benar. Event duplikat, pesan keluar, dan payload media dapat dikenali. |
| 2. Dashboard dan inbox | Bangun login, hak akses, halaman akun, inbox, dan pengambilalihan percakapan. | Admin dapat memfilter serta membalas dari nomor yang benar. Admin yang tidak ditugaskan tidak bisa membuka inbox nomor itu. |
| 3. Auto-reply, menu, dan katalog | Bangun konfigurasi per nomor serta satu alur produk lengkap. | Skenario jam buka, batas jam, hari libur, keyword, pilihan salah, submenu, kembali, fallback, dan mode Admin lulus. |
| 4. Kampanye | Tambahkan opt-in, opt-out, preview, jadwal WIB, pengiriman teks/gambar, pembatalan, dan status per penerima. | Kampanye uji kecil berjalan. Audiens duplikat, STOP setelah jadwal, dua worker, dan kegagalan satu penerima ditangani sesuai rancangan. |
| 5. Rilis terbatas | Uji pemulihan backup, status sesi, dan penghentian siaran. Jalankan pilot pada nomor uji sebelum nomor utama. | Pemilik bisa memulihkan layanan, meninjau hasil ambigu, serta menghentikan pekerjaan tertunda. |

Skenario regresi utama mencakup webhook ganda, crash setelah request kirim, restart scheduler saat jadwal jatuh tempo, sesi putus di tengah kampanye, opt-out saat pekerjaan masih menunggu, dan admin mengambil alih saat balasan bot masih antre.

## 10. Risiko dan keputusan sebelum implementasi

| Risiko atau keputusan | Penanganan |
| --- | --- |
| WAHA adalah konektor tidak resmi. Perubahan WhatsApp dapat memutus sesi, mengubah perilaku, atau memicu pembatasan akun. | Uji dengan nomor nonutama, siapkan prosedur layanan manual, dan masukkan koneksi ulang serta pengujian ulang ke prosedur pembaruan. |
| Format pesan dan acknowledgment dapat berbeda antar-engine. | Kunci versi image dan engine berdasarkan hasil tahap pertama. Simpan status yang didukung oleh bukti pengiriman. |
| Timeout dapat terjadi setelah pesan sudah dikirim. | Tandai hasil sebagai perlu diperiksa. Cocokkan dengan event atau riwayat yang tersedia sebelum mengirim ulang. |
| Izin kontak dapat berubah antara konfirmasi dan eksekusi. | Simpan riwayat persetujuan dan periksa ulang sebelum tiap pengiriman. |
| Jam operasional, daftar hari libur, jumlah penerima pilot, dan masa berlaku kampanye belum ditetapkan. | Sediakan sebagai konfigurasi. Gunakan data uji sampai pemilik menetapkan nilai operasional. |

## 11. Kesimpulan

Pengembangan dimulai dari pembuktian dua sesi WAHA, lalu berfokus pada inbox dan auto-reply per nomor. Setelah pelanggan dapat menelusuri menu produk dan admin dapat mengambil alih percakapan, tambahkan broadcast teks atau gambar dengan jadwal WIB, pemeriksaan persetujuan per penerima, dan riwayat yang menunjukkan hasil pengiriman.

## Referensi teknis

- [WAHA Sessions](https://waha.devlike.pro/docs/how-to/sessions/) dan [Quick Start](https://waha.devlike.pro/docs/overview/quick-start/) untuk sesi, QR, dan koneksi awal.
- [WAHA Receive Messages](https://waha.devlike.pro/docs/how-to/receive-messages/) dan [Send Messages](https://waha.devlike.pro/docs/how-to/send-messages/) untuk event pesan, acknowledgment, teks, dan media.
- [WAHA Configuration](https://waha.devlike.pro/docs/how-to/config/) dan [Security](https://waha.devlike.pro/docs/how-to/security/) untuk HMAC webhook dan pembatasan akses jaringan.
- [WAHA Introduction](https://waha.devlike.pro/docs/overview/introduction/) untuk status proyek sebagai konektor tidak resmi.
