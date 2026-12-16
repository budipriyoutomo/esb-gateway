# TODO — Sinkronisasi Transaksi DB 1 → DB 2 (Tarik, Tampung, Dorong)

Rencana kerja untuk menarik transaksi dari DB 1 (token 1), menampungnya di PostgreSQL
gateway, lalu mendorongnya ke DB 2 (token 2). Desain lengkap, alasan, dan risiko ada di
[`docs/usulan-sinkronisasi-antar-koneksi-esb.md`](docs/usulan-sinkronisasi-antar-koneksi-esb.md)
(selanjutnya: **Usulan**). Baca `AGENT.md`, `docs/project-state.md`, Usulan, dan
`TODO-modules.md` §0 sebelum mengambil item apa pun.

Status: `[ ]` belum, `[~]` sedang dikerjakan, `[x]` selesai, `[!]` terblokir (butuh
jawaban ESB/bisnis).

---

## 0. Aturan main

### 0.1 Berlaku dari `TODO-modules.md`

- Alur TDD per slice (§0.1 di sana): **test gagal dulu**, baru implementasi.
- Write ke ESB **tidak pernah di-retry otomatis**; read boleh retry.
- Klasifikasi respons ESB hanya dari field `code`.
- Permission baru **Super Admin saja** sampai bisnis memutuskan role lain.
- Checks sebelum fase dianggap selesai: `php artisan test`, `pint --test`,
  `phpstan analyse`, `tsc --noEmit`, `vp check`, `npm run build`.
- Commit dilakukan user per fase. Setelah fase selesai: update `docs/project-state.md`
  dan centang item di file ini.

### 0.2 Khusus fitur ini

- **Koneksi `default` tidak boleh berubah perilakunya.** Setiap fase yang menyentuh
  resolver/token/client wajib punya test regresi untuk `default`.
- **Koneksi selain `default` tidak pernah fallback** ke `.env`/`config/esb.php`. Tidak ada
  baris atau baris nonaktif → `EsbConfigurationException` (ADR-020).
- **Salinan dokumen di gateway tidak bisa diedit.** Yang bisa diubah operator hanya
  pemetaan referensi dan penandaan manual dokumen `unconfirmed`.
- **Tidak pernah menghapus atau membatalkan** dokumen di DB 2 secara otomatis.
- **Nomor dokumen DB 2** selalu diambil dari `sync_documents.target_number`, tidak pernah
  dari nomor DB 1.
- Token, credential, dan isi `payload` tidak pernah masuk log, audit row, atau pesan
  error.

### 0.3 Status dokumen (`sync_documents.status`)

```
pulled ──validasi──► ready ──dorong──► sending ──► synced ──(opsional)──► approved
   │                   │                  │
   │                   ▼                  ├──► failed       (ESB menolak; boleh dikirim ulang setelah diperbaiki)
   │                blocked               └──► unconfirmed  (tidak jelas; run berhenti; perlu tindakan operator)
   ▼
changed_at_source  (hash DB 1 berubah; wajib tarik ulang + validasi ulang)
```

`sending` yang tertinggal (worker mati) diperlakukan sebagai `unconfirmed`.

---

## Fase 0 — Keputusan (tanpa kode)

Tidak ada kode yang ditulis sebelum minimal item bertanda ⭐ terjawab.

- [x] ⭐ **B1** Apakah ID master (cabang, lokasi, produk, supplier, purpose, currency) di
      DB 2 **sama** dengan DB 1, atau hanya kodenya yang sama? → **dijawab 2026-12-07:
      cocokkan lewat kode** (ID sumber tidak pernah dipercaya di tujuan). ADR-035.
- [x] ⭐ **B2** Urutan prioritas jenis transaksi. → **dijawab 2026-12-07: Purchase
      Request, lalu Memorial Journal, lalu Disbursement.** Berikutnya belum ditentukan.
      ADR-035.
- [x] ⭐ **B4** Dokumen di DB 2 dibiarkan draft, atau di-approve otomatis? → **dijawab
      2026-12-07: ikuti status DB 1** (yang `Authorized` di sumber di-authorize juga di
      DB 2). ADR-035.
- [ ] ⭐ **B5** Untuk apa DB 2 dipakai (laporan, konsolidasi, entitas lain)?
- [x] **B3** Status dokumen DB 1 yang ditarik. → **dijawab 2026-12-07: semua status**
      (status sumber tidak dicek saat validasi). ADR-035.
- [ ] **B6** Tanggal mulai; perlu backfill transaksi lama?
- [ ] **B7** Frekuensi: manual, tiap jam, tiap malam?
- [ ] **B8** Semua cabang atau cabang tertentu?
- [ ] **B9** Retensi salinan setelah `synced`.
- [ ] ⭐ **T1** (ESB) DB 1 dan DB 2 di host yang sama, dibedakan token saja?
- [x] ⭐ **T6** (ESB) Token 2 punya hak create (dan approve, jika B4) untuk jenis yang dipilih?
      → **dikonfirmasi** pemilik bisnis 2026-12-07.
- [ ] **T3** (ESB) Nomor dokumen bisa ditentukan pengirim?
- [ ] **T4** (ESB) Endpoint list bisa mencari berdasarkan notes/reference?
- [ ] **T5** (ESB) Ada webhook atau filter "diubah sejak"?
- [ ] **T7** (ESB) Batas rate per token?
- [ ] **T8** (ESB) DB 1/DB 2 parent–child company?
- [x] Tulis **ADR-035** — "Koneksi ESB bernama dan sinkronisasi transaksi antar database
      lewat tampungan gateway" (skill `adr-writer`). Wajib mencatat:
  - kenapa ini **bukan** provider kedua, sehingga gate ADR-017 untuk `sync_transactions`
    tidak dibuka; tabel `sync_*` di sini punya cakupan sendiri;
  - amandemen ADR-009 (satu token per instalasi → satu token per koneksi) dan ADR-018
    (unique `(family, environment)` → `(connection, family, environment)`);
  - keputusan B1, B3, B4 yang sudah dijawab. → **tercatat** di ADR-035 "Decided since"
    (beserta B2, T6, aturan kirim, dan tiap jenis transaksi). Jawaban berikutnya
    (B5–B9, T1, T3–T8) ditambahkan di sana juga.
- [x] Update `docs/04-functional-requirements.md`: modul baru "Sinkronisasi Transaksi"
      ✅ 2026-12-08 (§7 "Transaction Sync"; modul provider bergeser ke §8).

---

## Fase 1 — Fondasi multi-koneksi ✅ (2026-12-07)

Tujuan: token 2 bisa disimpan, dites, dan dipakai, tanpa mengubah apa pun untuk koneksi
`default`. Belum ada sinkronisasi. Usulan §5.

### 1.1 Database & model

- [x] Test: migrasi menambah `esb_connections.connection` (default `'default'`); baris
      lama otomatis `default`; unique `(connection, family, environment)`; dua baris Core
      di environment yang sama dengan `connection` berbeda diterima.
- [x] Migration + `EsbConnection` (`connection` fillable, scope `forConnection()`).
- [x] Test + migration: `integration_logs.connection` (nullable; null = `default`).

### 1.2 Resolver

- [x] Test `EsbConnectionResolver`:
  - tanpa nama koneksi → perilaku sekarang, semua test lama tetap hijau;
  - koneksi `db2` aktif → base URL + kredensial dari baris `db2`;
  - koneksi `db2` tidak ada / nonaktif → `EsbConfigurationException`, **tanpa** fallback;
  - `auth()` untuk `db2` tidak pernah mengambil kredensial dari `default` atau `.env`;
  - cache per `connection@family@environment` tidak tercampur.
- [x] Implementasi: `EsbConnectionResolver::forConnection(string $name): self` (instance
      baru, immutable). Tanpa nama = `default`.

### 1.3 Token

- [x] Test `TokenManager`:
  - cache key dan lock key menyertakan nama koneksi; `default` tetap memakai key lama
    (atau migrasi key terdokumentasi) supaya token yang sedang di-cache tidak hilang
    saat deploy;
  - login `db2` tidak menimpa token `default`;
  - `forget()` di `db2` tidak menghapus token `default`.
- [x] Implementasi.

### 1.4 Client & factory adapter

- [x] Test `EsbClient`: `EsbContext` dan `IntegrationLog` mencatat `connection`; request
      `db2` memakai bearer token 2.
- [x] Test factory: `EsbAdapters::for('db2')->make(PurchaseRequestSource::class)` →
      `PurchaseRequestClient` yang client-nya memakai koneksi `db2`; binding lama di
      `AppServiceProvider` tetap `default`.
- [x] Implementasi `App\Integrations\ESB\EsbAdapters` + `EsbConnectionScope`
      (`EsbAdapters::for('db2')->make(...)`), tercatat di ADR-035.
- [x] Test arsitektur: controller yang sudah ada tidak berubah perilaku (jalankan suite
      penuh).

### 1.5 Layar ESB Connections

- [x] Test feature: daftar koneksi per nama; buat koneksi baru butuh
      `esb-connections.manage`; token write-only (tidak pernah ada di props/response);
      audit row mencatat field yang berubah, bukan nilainya.
- [x] Test: probe per koneksi (ADR-014); probe `db2` memakai token 2.
- [x] UI: pilihan koneksi + "New connection", teks bahwa koneksi bernama tidak pernah
      fallback, tombol "Use the default connection's host" (asumsi A1). Belum ada test
      komponen untuk halaman ini (halaman lain juga belum punya; ADR-024 baru untuk
      komponen bersama).
- [x] `app:check-production-readiness`: cek **setiap** koneksi aktif. Test: install
      non-produksi dengan `db2` menunjuk host produksi → gagal.
- [x] Update `docs/05-api-integration.md` (bagian autentikasi) dan
      `docs/07-database-design.md`.

---

## Fase 2 — Tampungan + Tarik (satu jenis: Purchase Request) ✅ (2026-12-07)

Tujuan: dokumen DB 1 tersimpan di gateway dan terlihat di halaman. **Tidak ada write ke
ESB.** Usulan §6.1 langkah 1, §6.4.

### 2.1 Tabel

- [x] Migration `2026_12_07_100000_create_sync_tables`: `sync_runs`, `sync_documents`
      (+ kolom `latest_source_hash` untuk perubahan sumber setelah salinan tak boleh
      diganti), `sync_document_events` (append-only; model menolak update/delete).
- [x] Enum di `app/Sync/`: `SyncDocumentStatus`, `SyncDocumentType`, `SyncStep`,
      `SyncRunStatus`.

### 2.2 Tarik

- [x] Kontrak `App\Sync\SyncableDocument` + registry `SyncDocumentTypes`;
      `Types\PurchaseRequestSync` lewat `PurchaseRequestSource` pada koneksi sumber
      (`EsbAdapters::for()`).
- [x] Hash hanya atas field yang akan dikirim (`fingerprint()`): stok, saran, min/max,
      nomor PO/transfer turunan, editor, dan status **tidak** dihitung.
- [x] `App\Actions\TransactionSync\PullSyncDocuments` + test
      (`tests/Feature/TransactionSync/PullSyncDocumentsTest.php`, 17 test):
  - semua halaman list; filter periode + cabang (`branch_ids`);
  - baru → `pulled`; sama → tidak berubah (status sumber tetap disegarkan);
  - berubah & belum terkirim (`pulled`/`ready`/`blocked`/`failed`) → diganti, `pulled`;
  - berubah & sudah terkirim (`synced`/`approved`) → `changed_at_source`, salinan
    disimpan, payload baru di event; berubah saat `sending`/`unconfirmed` → status
    tetap, event dicatat; perubahan yang sama dicatat sekali;
  - error ESB → run `stopped`, yang sudah ditarik tetap; > 500 dokumen → berhenti
    sebelum membaca detail;
  - hanya koneksi sumber yang dipanggil.
- [x] Job `App\Jobs\PullSyncDocuments` (`tries = 1`; `failed()` menandai run
      `stopped`). Satu run `running` per `(document_type, source, target)`, dicek di
      controller dalam transaksi.
- [x] Permission: `transaction-sync.view`, `transaction-sync.run` (Super Admin saja).
- [x] `AuditAction::TransactionSyncPullRequested`. Hasil per dokumen ada di
      `sync_document_events`, bukan di audit log.
- [x] Status B3: semua dokumen dalam filter ditarik dan status sumber disimpan apa
      adanya. B3 dijawab "semua status", jadi tidak ada saringan status (Fase 3).

### 2.3 Halaman

- [x] `TransactionSyncController` + `PullTransactionsRequest` (periode maks 31 hari,
      target ≠ sumber, nama koneksi valid). Test:
      `tests/Feature/TransactionSync/TransactionSyncPageTest.php` (11 test).
- [x] `transaction-sync/index` (form tarik, filter status, daftar dokumen, riwayat run,
      refresh otomatis saat run berjalan) dan `transaction-sync/show` (payload
      read-only, riwayat event). Tidak ada route tulis untuk dokumen.
- [x] Sidebar "Transaction sync" (System) + test komponen
      `resources/js/pages/transaction-sync/index.test.tsx`.
- [x] Pemilih cabang di form tarik ✅ 2026-12-08. Daftar cabang aktif dibaca dari
      koneksi sumber (`GET /branch`, token koneksi itu) lewat prop Inertia `optional`
      `sourceBranches`, hanya saat tombol "Choose branches" ditekan
      (`?branches_from=`); kunjungan biasa tetap tanpa panggilan ESB. Gagal baca →
      pesan aman + "Try again". Ganti koneksi sumber mengosongkan pilihan; jenis yang
      tidak bisa difilter cabang (Memorial Journal) tidak menampilkan pemilih.
      Test: `TransactionSyncPageTest` (6 test baru), `index.test.tsx` (6 test baru).

---

## Fase 3 — Validasi + Pratinjau ✅ (2026-12-07)

Tujuan: setiap dokumen `ready` atau `blocked` dengan alasan jelas. **Tidak ada write ke
ESB** (hanya read ke DB 1 dan DB 2). Usulan §6.3.

- [x] B1 = **cocokkan lewat kode**; B3 = **semua status**. Dicatat di ADR-035.
- [x] `App\Sync\ReferenceResolver` (per run, baca tiap daftar sekali):
  - cabang → **kode cabang** (`GET /branch`, tanpa beda huruf besar/kecil dan spasi);
  - request template → **nama template** di cabang tujuan (`GET /document-template/list`);
    template yang sudah nonaktif di sumber **dibuang**: PR dikirim tanpa template dan
    barisnya dicocokkan seperti baris tanpa template (owner, 2026-12-16);
  - baris → **kode produk + satuan + nama request process** di template tujuan
    (`GET /purchase/purchase-request/template-details`), yang sekaligus memberi
    `productDetailId` dan `requestProcessId` DB 2. Nama process baris sumber diambil
    dari template sumber; bila baris itu sudah tidak ada di template sumber, process
    **tidak ditebak** (blocked).
- [x] Migration `2026_12_07_110000_add_validation_to_sync_tables`: `sync_reference_map`
      (pasangan koneksi, `reference_type`, `source_key`, `matched_on`, `target_id`,
      `target_label`, unique) untuk cabang dan template; `sync_documents.validated_hash`.
      Hanya kecocokan yang berhasil yang disimpan. Tombol "Reload mapping and validate".
      Baris template tidak disimpan (dibaca ulang tiap validasi).
- [x] `ValidateSyncDocuments` (action + job). Test:
      `tests/Feature/TransactionSync/ValidateSyncDocumentsTest.php` (29 test):
  - semua referensi cocok → `ready`, `resolved_payload` = `PurchaseRequestDraft` dengan
    ID DB 2 + penanda `[SYNC <sumber>: <nomor>]` di notes;
  - tidak cocok → `blocked`, `block_reasons` berisi **semua** alasan (cabang, template,
    tiap baris, qty ≤ 0, notes > 1000 karakter, tanpa template, tanpa tanggal);
  - `sending`, `synced`, `unconfirmed`, `approved`, `changed_at_source` tidak disentuh;
    `failed` divalidasi ulang;
  - event `validated` hanya bila status, alasan, atau draft berubah;
  - hanya GET; DB 2 dibaca dengan token DB 2; error ESB menghentikan run.
- [x] Validasi otomatis setelah tarik yang `finished` (bukan yang `stopped`), plus
      tombol "Validate again" (`transaction-sync.validate`, audit
      `transaction-sync.validate-requested`).
- [x] `StartSyncRun`: satu run per `(document_type, source, target)` apa pun langkahnya,
      dijaga cache lock atomik + cek di transaksi (menggantikan `lockForUpdate` Fase 2,
      yang tidak mengunci apa pun saat belum ada baris).
- [x] Halaman: tombol Validate again / Reload mapping, run validasi di riwayat, detail
      dokumen menampilkan "What db2 will receive" (draft dengan ID DB 2) dan alasan
      `blocked`.
- [!] **Cost center dan project**: belum ada adapter dan contoh respons ESB (ADR-019),
      jadi dokumen yang mengisinya `blocked` dengan alasan "not supported yet".
- [x] **Dokumen tanpa template header** (2026-12-08, temuan staging): PR Central Kitchen
      tidak punya template header, tapi tiap baris menyebut `requestTemplateID`-nya
      sendiri. Baris kini dicocokkan lewat template barisnya (atau template header bila
      baris tidak punya); baris dari beberapa template boleh.
- [x] **PR tanpa template sama sekali** (2026-12-16, owner memilih opsi b): baris tanpa
      template dicocokkan lewat **kode produk + satuan** (`ReferenceResolver::productDetail`)
      dan `requestProcessID` sumber **disalin apa adanya** (enum vendor 0–3, diasumsikan
      sama di semua company). Baris tanpa template dan tanpa process → `blocked`. Draft
      dikirim tanpa `requestTemplateID` (spec: wajib hanya bila `isTemplate`).
      **Cek saat kirim pertama**: apakah db_prod menerima PR tanpa template (produk
      harus "requestable" di cabang itu) dan apakah process id-nya benar.
- [x] **Unit inactive** (2026-12-16, temuan production: EC0024 "PACK @ 10 PCS" inactive
      di kedua DB tapi masih dipakai PR/PO): `ReferenceResolver::productDetail()` kini
      mencocokkan unit aktif dulu, lalu unit **inactive** dengan nama yang sama. Berlaku
      untuk semua sync yang mencocokkan produk lewat kode + satuan. Pesan "has no unit"
      kini juga menyebut unit inactive. Picker/import template tetap hanya unit aktif
      (`ProductUnits::$inactiveUnits` terpisah). Apakah ERP menerima unit inactive pada
      dokumen baru: diputuskan ERP saat kirim (ditolak → `failed`, bisa dicoba lagi).
- [~] Dicoba ke staging 2026-12-08: tarik + validasi saja (tanpa kirim), 6 jenis. Hasil di
      `docs/project-state.md` "Update 2026-12-08 (3)".

---

## Fase 4 — Dorong (Purchase Request) ✅ (2026-12-07, belum diuji di staging)

Tujuan: dokumen `ready` dibuat di DB 2, dan di-authorize bila sumbernya `Authorized` (B4).
Usulan §6.5–6.6.

- [x] T6 dikonfirmasi; B4 = ikuti status DB 1.
- [x] `PushSyncDocuments` (action + job). Test:
      `tests/Feature/TransactionSync/PushSyncDocumentsTest.php` (18 test):
  - hanya `ready` milik pasangan, urut `source_date` lalu `source_number`, maks
    `MAX_DOCUMENTS` = 100 per run;
  - status → `sending` di-commit **sebelum** request; dokumen yang sama tidak pernah
    dibuat dua kali;
  - `validated_hash` ≠ `payload_hash` → dilewati (`skipped`);
  - sukses → `synced`, `target_number`, event `sent`, audit
    `transaction-sync.document-sent` atas nama user yang menekan "Send";
  - ditolak untuk dokumen itu (`EsbValidationException`, `EsbBusinessRejectionException`,
    `EsbNotFoundException`) → `failed`, `last_error` dari field error ESB; run lanjut;
  - timeout / error server / sukses tanpa nomor → `unconfirmed`, audit
    `transaction-sync.document-unconfirmed` (correlation id), run **berhenti**;
  - ditolak karena token/hak/konfigurasi → kembali `ready`, run berhenti;
  - tidak ada retry write; tidak ada panggilan ke koneksi sumber; lewat
    `GuardedEsbWrite` (lock per dokumen).
- [x] Authorize (B4): setelah create, setiap `synced` yang sumbernya `Authorized` dan
      `last_error` kosong di-authorize → `approved`. Ditolak → tetap `synced` + alasan
      (`approve_failed`); tanpa jawaban → tetap `synced` + "unknown"
      (`approve_unconfirmed`). Keduanya tidak dicoba lagi otomatis.
- [x] Job `failed()` → dokumen `sending` milik run itu jadi `unconfirmed`. Command
      `transaction-sync:settle-stale` (tiap 15 menit): `sending` > 60 menit →
      `unconfirmed`.
- [x] Penanganan manual `unconfirmed` (`transaction-sync.run`, event + audit
      `transaction-sync.document-marked`):
  - "It is in db2" + nomor DB 2 → `synced` (authorize menyusul di push berikutnya);
  - "Not in db2, send again" → `ready` (draft masih cocok) atau `pulled` (validasi ulang).
- [x] `failed` → "Validate again" (Fase 3) mengembalikannya ke `ready`/`blocked`.
- [x] Satu run per pasangan (pull/validate/push) lewat `StartSyncRun`.
- [x] Halaman: tombol "Send ready documents" dengan konfirmasi yang menyebut koneksi tujuan
      dan environment-nya; halaman dokumen menampilkan hasil + aksi "Settle this send".
- [ ] T4: tombol "Cari di DB 2" berdasarkan penanda notes (belum; butuh konfirmasi bahwa
      list PR bisa dicari berdasarkan notes).
- [ ] Belum ada cara ulang authorize dari layar untuk `approve_failed`/`approve_unconfirmed`;
      orang di DB 2 meng-authorize langsung.
- [ ] **Uji coba di staging** dengan token 2 staging: 1 dokumen, lalu 10, lalu satu
      periode. Catat hasilnya di `docs/project-state.md`. Dijalankan user (sesi agent
      tidak punya akses staging). Langkah:
  1. Pastikan koneksi `db2` di layar ESB Connections menunjuk host **staging** dan probe
     hijau. `php artisan app:check-production-readiness` harus lolos.
  2. Tarik PR satu hari, satu cabang. Periksa halaman dokumen: "What db2 will receive"
     berisi ID DB 2 yang benar (cabang, template, produk), dan alasan `blocked` masuk
     akal.
  3. Bila belum ada cabang/master yang cocok, siapkan di DB 2 staging (kode cabang,
     nama template, kode produk + satuan sama), lalu "Reload mapping and validate".
  4. Kirim **1 dokumen** (periode/cabang yang hanya berisi 1 dokumen `ready`). Cek di DB 2:
     nomor sama dengan `target_number`, isi baris benar, notes berisi `[SYNC …]`,
     status authorize sesuai sumber (B4).
  5. Tekan "Send" sekali lagi: harus tidak ada dokumen kedua di DB 2.
  6. Ulangi untuk ±10 dokumen, lalu satu periode penuh. Catat jumlah `failed` /
     `unconfirmed` beserta pesan ESB-nya.
  7. Ulangi langkah 2–6 untuk Memorial Journal, Disbursement, Goods Transfer Request
     (GTR yang berasal dari PR: kirim PR-nya dulu), Item Journal, dan Simple Transfer.
     Khusus dua yang terakhir, periksa:
     - apakah detail IJ/ST dari ESB membawa `productCode` (asumsi: tidak, sehingga kode
       dibaca dari `/product/{productID}` atau `/product/browse-transfer` sumber);
     - apakah respons create ST membawa `simpleTransferNum` (kalau tidak → `unconfirmed`);
     - nama purpose IJ sama di kedua database;
     - nama status IJ setelah authorize (`Waiting For Approval` / `Approved`).
  8. Catat hal yang ternyata beda dari asumsi (nama status `Authorized`, satuan, batas
     notes, nomor dokumen dari respons create) di `docs/project-state.md`.

---

## Fase 5 — Jenis transaksi berikutnya

Kerjakan sesuai urutan **B2**. Tiap jenis = satu slice: registry tarik + resolver
referensi + draft builder + test Fase 2–4 untuk jenis itu.

### 5.1 Pakai adapter yang sudah ada

- [x] Memorial Journal (`MemorialJournalSource::createJournal`) ✅ 2026-12-07
      (`App\Sync\Types\MemorialJournalSync`, `MemorialJournalSyncTest`). Per baris:
      cabang lewat kode, currency lewat sign, `coaNo` harus akun aktif di DB 2. Tarik tidak
      bisa difilter cabang (cabang ada di baris). Baris dengan cost center/project
      di-block. Belum diuji di staging.
- [x] Disbursement (`DisbursementSource::createDisbursement`) ✅ 2026-12-07
      (`App\Sync\Types\DisbursementSync`, `DisbursementSyncTest`). Cabang lewat kode,
      currency lewat sign, supplier lewat kode, akun baris dan `cashBankCoaNo` harus aktif
      di DB 2; data bank ikut terkirim. Lampiran dan pembayaran terkait **tidak**
      disinkron. Cost center/project di-block. Belum diuji di staging.
- [x] Goods Transfer Request (`InventoryDocumentSource::createDocument`) ✅ 2026-12-08
      (`App\Sync\Types\GoodsTransferRequestSync`, `GoodsTransferRequestSyncTest`, 19
      test). Cabang asal/tujuan lewat kode, lokasi asal lewat nama di cabang tujuan
      (`location`), produk lewat kode + satuan (`/product/list` + `/product/{id}`). GTR
      dari PR menunjuk nomor PR di DB 2, jadi PR-nya harus sudah terkirim dulu (kalau
      belum, `blocked`). GTR aset, cost center, dan project di-block. Authorize bila
      sumber `Authorized`/`Delivering`/`Finished`. Belum diuji di staging.
- [x] Item Journal ✅ 2026-12-08 (`App\Sync\Types\ItemJournalSync`,
      `ItemJournalSyncTest`, 16 test). Cabang lewat kode, lokasi lewat nama di cabang
      DB 2, purpose lewat nama (`purpose`), produk lewat kode + satuan. Baris jurnal
      tidak membawa kode produk, jadi kodenya dibaca dulu dari produk sumber
      (`GET /product/{productID}`). Qty boleh negatif (seperti form), HPP ikut, tanggal di
      masa depan di-block. Request template jurnal **tidak** dibawa. Tarik per cabang
      (`branchID`). Authorize bila sumber `Authorized`/`Waiting For Approval`/`Approved`.
      Belum diuji di staging.
- [x] Simple Transfer ✅ 2026-12-08 (`App\Sync\Types\SimpleTransferSync`,
      `SimpleTransferSyncTest`, 13 test). Lokasi asal/tujuan lewat nama di cabang DB 2
      yang cocok lewat kode. Baris tidak membawa kode maupun productID, jadi kodenya
      dibaca dari `GET /product/browse-transfer?branchID=<cabang asal>` di sumber. List
      tidak bisa difilter cabang: baris dicocokkan lewat nama cabang asal. Produk yang
      sama di dua baris diizinkan (ERP mengizinkan). Aset, cost center, project di-block.
      Authorize hanya bila sumber `Authorized`. Respons create hanya terdokumentasi "map
      of strings": kalau tanpa `simpleTransferNum` → `unconfirmed`. Belum diuji di staging.

### 5.2 Dokumen turunan (rantai, Usulan §6.8)

- [x] `InventoryDocumentClient::createDocument` untuk Goods Delivery dan Goods Receipt ✅
      2026-12-08. Sebelumnya belum ada (`LogicException`). Sekarang path
      `POST /inventory/goods-delivery/{refNum}` / `POST /inventory/goods-receipt/{refNum}`
      dari `InventoryCarryOver::$referenceNumber`, body sesuai spec ([ESB-035]).
      `updateDocument` menolak keduanya.
- [x] Validasi: dokumen asal harus sudah terkirim (`synced` / `approved` /
      `changed_at_source`), dan `{refNum}` = `target_number` dokumen asal
      (`ReferenceResolver::sentDocument`). Bila asal belum terkirim → `blocked` "… has
      not been sent to db2 yet: send it first, then validate again".
- [x] Goods Delivery (asal: Transfer Request) ✅ 2026-12-08 (`GoodsDeliverySync`,
      `GoodsDeliverySyncTest`, 10 test). Cabang/lokasi asal, produk lewat kode + satuan,
      catatan baris ikut. GD selain dari Transfer Request di-block. Aset, multi-address,
      kedaluwarsa, cost center, project di-block. Authorize bila sumber `Authorized` /
      `Finished`. Belum diuji di staging.
- [x] Goods Receipt (asal: Delivery) ✅ 2026-12-08 (`GoodsReceiptSync`,
      `GoodsReceiptSyncTest`, 8 test). Cabang/lokasi penerima. Baris juga membawa
      `productID` target. GR dari PO menunggu PO terkirim (sejak 5.3). Respons create tanpa
      `goodsReceiptNum` → `unconfirmed`. Authorize bila sumber `Authorized` / `Received`
      / `Finished` / `Invoice` / `Closed`. Belum diuji di staging.
- [ ] Kedaluwarsa (batch `expiredDate`) belum dibawa; dokumen yang memakainya di-block.
      Perlu jawaban vendor (open-questions 3.1/3.2) atau contoh respons nyata.
- [ ] Uji staging: GTR → GD → GR berurutan (kirim GTR dulu, validasi ulang GD, dst.).
      Cek `transType` GR dari GD dan apakah create GR mengembalikan nomor.

### 5.3 Adapter create baru (endpoint ESB terdokumentasi, adapter belum ada)

Masing-masing mengikuti alur slice S3 `TODO-modules.md` §0.1, dimulai dari entri
kontrak di `docs/05-api-integration.md` (nomor berikutnya: **`[ESB-074]`**).

- [x] Purchase Order ✅ 2026-12-08: adapter create ([ESB-071],
      `PurchaseOrderSource::createPurchaseOrder`), tanpa form gateway, dan sinkronisasi
      (`PurchaseOrderSync`, `PurchaseOrderSyncTest`, 10 test). Cabang dan supplier lewat
      kode, currency lewat sign, produk lewat kode + satuan. Harga, diskon, PPN, dan DPP
      disalin. PR asal harus sudah terkirim; nomor PR target ikut di
      `purchaseRequestNums`. Cost center, project, dan cabang supplier di-block; PIC
      supplier tidak dibawa. Authorize bila sumber `Authorized`/`Finished`/`Closed`
      (TBD). GR dari PO kini menunggu PO terkirim, lalu menunjuk nomor PO target.
      Update PO (`PUT …/{purchaseNum}`) belum dibuat. Belum diuji di staging.
- [x] Purchase Invoice ✅ 2026-12-08: adapter create ([ESB-072],
      `PurchaseInvoiceSource::createPurchaseInvoice`), tanpa form gateway, dan
      sinkronisasi (`PurchaseInvoiceSync`, `PurchaseInvoiceSyncTest`, 11 test). Create
      tanpa cabang (ERP mengikuti referensi). Supplier lewat kode, currency lewat sign,
      produk lewat kode + satuan, akun biaya harus aktif di DB 2. Tiap baris menunjuk GR
      (atau PO bila `refNum` = nomor PO baris) yang harus sudah terkirim; nomor target-nya
      dikirim. Harga, diskon, angka pajak, dan total disalin nama ke nama (open-questions
      3.2b). Pajak tambahan (`taxID`) dicocokkan lewat nama + tarif (sejak Simple
      Purchase). Cost center, project, dan `unverifiedDetails` di-block. Authorize bila
      `Authorized`/`Paid`/`Closed` (TBD). Update PI belum dibuat. Belum diuji di staging.
- [x] Simple Purchase ✅ 2026-12-08: adapter create ([ESB-073],
      `SimplePurchaseSource::createSimplePurchase`), tanpa form gateway, dan sinkronisasi
      (`SimplePurchaseSync`, `SimplePurchaseSyncTest`, 13 test). Cabang lewat kode,
      lokasi lewat nama di cabang DB 2, supplier lewat kode, currency lewat sign, produk
      lewat kode + satuan, pajak lewat nama + tarif (`ReferenceResolver::tax`, baru).
      Tunai: akun kas harus aktif di DB 2; kredit: tanpa akun. Akun biaya harus aktif.
      Selalu dikirim `flagDraft` 1, lalu authorize bila sumber
      `Authorized`/`Paid`/`Closed` (TBD). `mode` 1 bila ada baris, 2 bila hanya biaya.
      Cost center, project, dan kedaluwarsa di-block; PIC supplier dan pembayaran tidak
      dibawa. Update belum dibuat. Belum diuji di staging.
- [x] Ketiganya terdaftar di sinkronisasi (registry + resolver + test). Fase 5.3
      selesai.

---

## Fase 6 — Operasional rutin

- [ ] Approve otomatis (hanya jika **B4** memilihnya): test bahwa hanya dokumen yang
      approved di DB 1 yang di-approve di DB 2, lewat endpoint decide yang ada; status
      `approved`; gagal approve tidak mengubah `synced`.
- [ ] Perubahan setelah terkirim (Usulan §6.7): `changed_at_source` + DB 2 masih draft →
      aksi "Kirim update" (update endpoint); DB 2 sudah approved → hanya ditandai.
- [ ] Penjadwalan (**B7**): scheduler menjalankan tarik → validasi → dorong untuk filter
      tersimpan; dorong terjadwal berhenti pada `unconfirmed` pertama dan memberi
      notifikasi.
- [ ] Notifikasi kegagalan (`failed`, `unconfirmed`, run berhenti) ke Super Admin.
- [ ] Retensi (**B9**): command pembersih `payload` untuk dokumen `synced`/`approved`
      lebih tua dari N hari; baris dan event tetap ada.
- [ ] Dashboard ringkas: jumlah per status per jenis, run terakhir, dokumen tertahan
      terlama.
- [ ] `docs/11-logging-monitoring.md`: metrik dan alert sinkronisasi.

---

## 7. Urutan pengerjaan yang disarankan

1. Fase 0 (⭐ dulu) → ADR-035.
2. Fase 1 penuh. Commit.
3. Fase 2 untuk Purchase Request. Commit.
4. Fase 3. Commit.
5. Fase 4 + uji coba staging. Commit.
6. Fase 5 per jenis transaksi, satu commit per jenis.
7. Fase 6 sesuai kebutuhan.

## 8. Pertanyaan terbuka

Dikelola di Usulan §9. Saat terjawab, catat jawabannya di Fase 0 file ini (centang +
satu baris jawaban) dan di ADR-035.

Master data (supplier, customer, pricelist, dst.) direncanakan terpisah di
`TODO-master-sync.md` (ADR-036).
