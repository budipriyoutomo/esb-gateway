# Prompt uji staging (Claude in Chrome)

Prompt untuk agent browser yang menjalankan uji staging master sync (`TODO-master-sync.md`
Fase M5) dan transaction sync (`TODO-sync-transaksi.md` Fase 4–5). Asumsinya pengguna sudah
login di gateway staging. Ganti `<URL_GATEWAY_STAGING>` dan, kalau ada,
`<URL_ERP_DB2_STAGING>` sebelum dipakai. Hasil laporan agent dicatat di
`docs/project-state.md` dan ADR-036 bagian "Decided since".

````text
Kamu menguji fitur sinkronisasi ERP Gateway di STAGING lewat Google Chrome. Aku sudah
login di gateway (akun Super Admin) dan, kalau tersedia, di web ERP DB 2 staging. Tugasmu
menjalankan langkah uji di bawah, mencatat hasilnya, lalu memberi laporan. Kodenya tidak
perlu diubah.

URL
- Gateway staging: <URL_GATEWAY_STAGING>
  - ESB Connections: /esb-connections
  - Master sync:     /master-sync
  - Transaction sync:/transaction-sync
- Web ERP DB 2 staging (opsional, untuk cek hasil langsung): <URL_ERP_DB2_STAGING>

ATURAN KESELAMATAN (wajib, berlaku sepanjang uji)
1. Sebelum menekan tombol apa pun yang menulis (Send, Create, Update, Send ready
   documents, Settle), baca dialog konfirmasinya. Lanjut HANYA bila koneksi tujuan
   adalah `db2` dan environment-nya staging. Kalau tertulis production atau ragu: BERHENTI dan
   tanya aku.
2. Kirim sesedikit mungkin: master = 1 create + 1 update per modul; transaksi = 1
   dokumen dulu, baru 10, baru satu periode, dan hanya setelah aku setuju di tiap tahap.
3. Jangan pernah menekan Send dua kali untuk data yang sama karena gagal atau lambat. Write
   tidak di-retry. Kalau hasilnya `unconfirmed`: berhenti, catat, laporkan. Jangan tekan
   "I have checked db2" / "It is in db2" / "Not in db2" tanpa izinku.
4. Jangan menghapus, menonaktifkan, atau mengedit data apa pun di web ERP. Di sana kamu
   hanya membaca.
5. Jangan menyalin token, password, atau isi lengkap payload ke laporan. Cukup nomor
   dokumen, kode/nama data, status, dan pesan error.
6. Kalau muncul dialog login, CAPTCHA, atau halaman error 500: berhenti dan lapor.

LANGKAH 0 — Prasyarat
- Buka /esb-connections. Pastikan koneksi `default` dan `db2` aktif, `db2` menunjuk host
  staging, lalu jalankan probe/test untuk `db2`. Catat hasilnya (hijau/merah + pesan).
  Kalau merah, berhenti di sini.

BAGIAN A — Master sync (/master-sync)
Urutan modul (ikuti dependensi): Supplier Category → Supplier → Pricelist → Customer →
Customer Pricelist. Untuk tiap modul:
A1. Pilih jenis, sumber = default, tujuan = db2, tekan "Pull and compare". Tunggu sampai
    run selesai (halaman refresh sendiri). Catat jumlah per hasil: new / different / same
    / ambiguous / blocked, plus jumlah `duplicate` kalau ada.
A2. Buka 3 data `blocked` (kalau ada). Catat alasannya, lalu nilai apakah alasannya masuk akal
    (mis. kategori/COA/produk memang tidak ada di db2).
A3. Buka 2 data `ambiguous` (kalau ada). Catat kunci yang bentrok.
A4. CREATE: pilih SATU data `new`, buka detailnya, periksa data sumber, lalu tekan
    Create. Catat status akhir (synced / failed + pesan / unconfirmed) dan target id.
A5. UPDATE: pilih SATU data `different`, periksa tabel field berubah (lama → baru), lalu
    tekan Update. Catat status akhir dan field yang ditolak ERP (kalau ada).
A6. Tekan "Compare again". Data dari A4 dan A5 sekarang harus `same`. Catat kalau tidak.
A7. Kalau web ERP DB 2 tersedia: cari data A4 dan A5 di sana, lalu cocokkan field utamanya.

Cek khusus per modul:
- Supplier: apakah greeting kontak di db2 benar (greetingID sama antar company)?
  Apakah rekening bank pada update menempel ke baris yang benar (bankID = ID baris)?
  Lampiran memang tidak ikut, jadi itu bukan error.
- Pricelist: setelah create, apakah langsung jadi proposal lalu ter-authorize? Catat nomor
  proposal. Pada update, apakah id dari list diterima oleh PUT (tidak ditolak "not found"
  atau "price differs")?
- Customer: apakah kontak, cabang, dan rekening db2 yang sudah ada tetap utuh setelah update?
- Customer Pricelist: bila ada harga untuk customer + produk + currency yang sama dengan
  tanggal berbeda, apakah ERP menerima baris kedua? Lihat juga kolom currency di detail:
  isinya nama atau sign?

BAGIAN B — Transaction sync (/transaction-sync)
Urutan jenis: Purchase Request, Memorial Journal, Disbursement, Goods Transfer Request,
Item Journal, Simple Transfer, lalu rantai GTR → Goods Delivery → Goods Receipt, lalu
Purchase Order, Purchase Invoice, Simple Purchase.
Untuk tiap jenis:
B1. Tarik satu hari + satu cabang (sumber default, tujuan db2). Pilih hari yang
    kemungkinan hanya berisi 1 dokumen `ready` setelah validasi.
B2. Catat jumlah per status (ready / blocked / dll.). Buka 1 dokumen `ready`, periksa
    "What db2 will receive" (cabang, template, produk berisi ID db2 yang masuk akal).
    Buka sampai 3 dokumen `blocked`, lalu catat alasannya.
B3. Kalau tepat 1 dokumen `ready`: MINTA IZINKU, lalu tekan "Send ready documents".
    Catat status (synced/approved/failed/unconfirmed), target_number, dan pesan error.
B4. Tekan Send sekali lagi. Pastikan tidak ada dokumen kedua (tidak ada yang `ready` yang
    terkirim ulang). Kalau web ERP tersedia, pastikan di db2 hanya ada 1 dokumen dengan
    penanda `[SYNC ...]` di notes, statusnya sesuai sumber (Authorized ikut authorized), dan
    baris-barisnya benar.
B5. Berhenti. Tanya aku sebelum lanjut ke 10 dokumen atau satu periode.

Cek khusus:
- Item Journal / Simple Transfer: apakah ada yang blocked karena kode produk tidak
  terbaca? Apakah create Simple Transfer menghasilkan nomor (bukan unconfirmed)? Apakah
  nama purpose IJ cocok? Apa nama status IJ setelah authorize?
- Rantai GTR → GD → GR: kirim GTR, lalu "Validate again" untuk GD (harus jadi ready),
  kirim, lalu ulangi untuk GR. Apakah create GR mengembalikan nomor?
- Catat semua nama status sumber yang ternyata beda dari "Authorized".

FORMAT LAPORAN
1. Ringkasan satu paragraf: apa yang lolos, apa yang gagal, apa yang berhenti.
2. Tabel per modul/jenis: | Modul | Hasil tarik/validasi (jumlah) | Create | Update/Send |
   Status akhir | Nomor/ID db2 | Pesan error | Catatan |
3. Daftar "beda dari asumsi": tiap poin cek khusus di atas dijawab ya/tidak/belum bisa dicek,
   beserta buktinya (nomor dokumen / nama data).
4. Daftar data `unconfirmed` (kalau ada) yang menunggu keputusanku.
5. Alasan `blocked` yang paling sering muncul, dikelompokkan.
````
