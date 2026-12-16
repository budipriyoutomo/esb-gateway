# TODO — Sinkronisasi Master Data DB 1 → DB 2

Rencana kerja untuk menyalin master data dari satu koneksi ESB ke koneksi lain, dengan
**operator yang memilih Create atau Update** untuk tiap data. Keputusan dan alasannya ada
di **ADR-036** (`DECISIONS.md`); fondasinya (koneksi bernama, run, resolver referensi,
aturan kirim) dari **ADR-035** dan `TODO-sync-transaksi.md`.

Status: `[ ]` belum, `[~]` sedang dikerjakan, `[x]` selesai, `[!]` terblokir (butuh
jawaban ESB/bisnis).

---

## 0. Aturan main

### 0.1 Berlaku dari `TODO-sync-transaksi.md` §0.1–0.2

- TDD: **test gagal dulu**, baru implementasi. Commit dilakukan user per fase.
- Write ke ESB **tidak pernah di-retry otomatis**. Klasifikasi respons hanya dari `code`.
- Koneksi selain `default` tidak pernah fallback ke `.env`/config.
- Token, credential, dan isi payload tidak masuk log, audit row, atau pesan error.
- Checks per fase: `php artisan test`, `pint --test`, `phpstan analyse`,
  `tsc --noEmit`, `vp check`, `npm run build`. Setelah fase: update
  `docs/project-state.md` dan centang di file ini.

### 0.2 Khusus master sync (ADR-036)

- **Gateway tidak pernah memilih aksi.** Operator memilih **Create** atau **Update**
  per data, setelah melihat data sumber, data tujuan yang cocok, dan daftar field yang
  berubah (lama → baru) beserta penjelasan aksinya.
- Pencocokan lewat **kunci alami** (kode/nama), tidak pernah lewat ID sumber.
- **Semua data disalin** (termasuk kontak, rekening bank, kode produk supplier).
- **Pricelist di-authorize otomatis** setelah dibuat di DB 2.
- **Tidak pernah menghapus, menonaktifkan, atau me-restore** data di DB 2.
- Tidak ada cascade antar modul: dependensi yang belum ada di DB 2 → `blocked`.
  Urutan: Supplier Category → Supplier → Pricelist; Customer → Customer Pricelist.
- Transaksi dan master tidak dicampur dalam satu run.

### 0.3 Hasil perbandingan dan status (`sync_master_records`)

Hasil bandingkan (`comparison`), dihitung ulang setiap validasi:

| Hasil | Arti | Aksi yang ditawarkan |
|---|---|---|
| `new` | Kunci tidak ada di DB 2 | Create |
| `different` | Tepat satu data DB 2 dengan kunci sama, ada field berbeda | Update, atau Create (dengan peringatan duplikat) |
| `same` | Tepat satu cocok, tidak ada beda | — |
| `ambiguous` | Lebih dari satu data DB 2 dengan kunci sama | — (bereskan di DB 2) |
| `blocked` | Referensi di dalam data tidak cocok | — (alasan lengkap ditampilkan) |

Status kirim (`status`):

```
pulled ──bandingkan──► compared ──operator pilih aksi──► sending ──► synced
                                                            ├──► failed       (ESB menolak; boleh dicoba lagi)
                                                            └──► unconfirmed  (tidak jelas; run berhenti; operator menyelesaikan)
```

`synced` + sumber berubah saat tarik berikutnya → kembali `compared` (bisa di-update lagi).

---

## Fase M0 — Keputusan

- [x] Modul awal: Supplier Category, Supplier, Pricelist, Customer, Customer Pricelist
      (owner, 2026-12-08).
- [x] Create/Update dipilih operator, dengan keterangan dan data yang jelas (owner,
      2026-12-08).
- [x] Semua data disalin (owner, 2026-12-08).
- [x] Pricelist di-authorize otomatis (owner, 2026-12-08).
- [x] DB 1/DB 2 parent–child saat ini, tetapi nantinya hanya `db_prod` → push/pull ESB
      tidak dipakai (owner, 2026-12-08).
- [x] ADR-036 ditulis.
- [x] Modul master berikutnya: **Document Template** (owner, 2026-12-16).
- [x] Update pricelist: edit pricelist aktif (`PUT /pricelist/{id}`) (owner, 2026-12-09).
- [x] Supplier `greetingID` dan `PATCH` tanpa `supplierBank[]` (open-questions 2.8):
      owner, 2026-12-09 — greeting disalin apa adanya, update mengirim semua rekening,
      paymentID tidak disalin. **Diganti 2026-12-14** (owner): create menyalin paymentID
      sumber bila 1 (cash) / 2 (credit), selain itu `blocked` — db_prod menolak supplier
      tanpa paymentID ("PaymentID data is not found"). Payment juga ikut
      dibandingkan dan Update mengirim milik sumber (owner, 2026-12-14).
- [ ] Lampiran supplier bisa diunduh dari sumber? (Sementara tidak disalin.)

---

## Fase M1 — Fondasi ✅ (2026-12-09)

- [x] Migration `2026_12_09_100000_create_sync_master_tables`: `sync_master_runs`,
      `sync_master_records` (kunci, payload + hash, `comparison`, `draft`, `target_id`,
      `target_snapshot`, `differences`, `notes`, `block_reasons`, `compared_hash`,
      `status`, `chosen_action`, `last_error`; unique
      `(master_type, source, target, source_key)`), `sync_master_record_events`
      (append-only).
      **Beda dari rencana:** run master punya tabel sendiri (`sync_master_runs`), bukan
      kolom `master_type` di `sync_runs` — enum cast `document_type` di `SyncRun` dan
      daftar run halaman transaksi tetap tidak tercampur.
- [x] Enum `SyncMasterType`, `SyncMasterStep`, `SyncMasterStatus`,
      `SyncMasterComparison` (`actions()`), `SyncMasterAction`.
- [x] Kontrak `App\Sync\Masters\SyncableMaster` (`listPage`, `fetch`, `key`, `label`,
      `fingerprint`, `resolve`, `findOnTarget`, `differences`, `create`, `update`) +
      registry `SyncMasterTypes`. `afterCreate` untuk authorize pricelist ditunda sampai
      modul Pricelist (ADR-015).
- [x] `StartMasterSyncRun`: satu run per `(jenis, source, target)`, cache lock atomik.
- [x] Permission `master-sync.view`, `master-sync.run` (Super Admin); audit
      `master-sync.pull-requested`, `master-sync.compare-requested`,
      `master-sync.record-sent`, `master-sync.record-unconfirmed`,
      `master-sync.record-settled`.

## Fase M2 — Tarik + Bandingkan + Halaman ✅ (2026-12-09)

- [x] `PullSyncMasters` (action + job): semua halaman list sumber; kunci kosong
      dilewati; sama → tidak disentuh; berubah → payload diganti, kembali `pulled`
      (perbandingan dihapus), juga setelah `synced`; berubah saat `sending`/
      `unconfirmed` → ditahan, hanya event `source_changed`. Pull selesai →
      job `CompareSyncMasters`.
- [x] `CompareSyncMasters` (action + job, hanya GET): data **nonaktif di sumber** →
      `blocked` (sync tidak membuat/mengubah data nonaktif); `resolve()` gagal →
      `blocked`; 0 / 1 / >1 kandidat → `new` / `same`|`different` / `ambiguous`.
      Catatan target (mis. nonaktif di db2, tidak di-restore) disimpan di `notes`.
      `compared_hash` atas hasil yang dilihat operator.
- [x] Halaman `master-sync/index`: pilih jenis + sumber + tujuan, "Pull and compare",
      "Compare again", filter per hasil, kolom aksi yang tersedia, riwayat run,
      refresh otomatis saat run berjalan. Sidebar "Master sync".
- [x] Halaman `master-sync/show`: data sumber vs db2 berdampingan (field berbeda
      ditandai), tabel field yang berubah (lama → baru), penjelasan tiap aksi dari server
      (`describeAction`), peringatan duplikat untuk Create pada `different`, dialog
      konfirmasi yang menyebut environment, riwayat event.
- [x] Test: `MasterSyncPageTest` (10), `show.test.tsx` (4).
- [x] Test komponen `index.tsx` (`index.test.tsx`, 6) — 2026-12-09.

## Fase M3 — Kirim ✅ (2026-12-09)

- [x] `SendSyncMaster` (sinkron, per data): run `send` sendiri; bandingkan ulang
      tepat sebelum kirim → hash beda dari yang dilihat operator = `Stale`, tidak
      dikirim; aksi tidak ditawarkan = `NotAllowed`; `sending` di-commit sebelum write;
      tanpa retry; tidak jelas atau create tanpa id → `unconfirmed`; ditolak
      (validasi/bisnis/not found) → `failed` dengan pesan per field ESB; ditolak karena
      token/hak/konfigurasi → status dikembalikan. Sukses → `synced`, `target_id`,
      perbandingan dianggap `same` sampai dibandingkan ulang.
- [x] Penyelesaian manual `unconfirmed`: "I have checked db2" → kembali `pulled`;
      perbandingan berikutnya menunjukkan apakah write terjadi (tidak perlu operator
      memasukkan id).
- [x] Kirim beberapa data terpilih sekaligus ✅ 2026-12-09: centang di daftar →
      **Create** (hanya hasil `new`) atau **Update** (hanya `different`); Create pada
      `different` tetap satu per satu (peringatan duplikat). Maks 50 per kirim, satu
      pasangan koneksi, satu run `send`. Tiap data dibandingkan ulang dengan hash yang
      ditampilkan daftar; berhenti pada `unconfirmed`/terhenti/busy pertama, sisanya
      `not_sent`. `SendSyncMaster::handleMany()`, route `master-sync.send-many`.
      Test: `MasterSyncBulkSendTest` (7), `index.test.tsx`.
- [x] Kunci yang muncul dua kali di sumber dalam satu tarik: baris pertama dipakai,
      berikutnya dihitung `duplicate` + event `source_duplicate` (2026-12-09).
- [x] ~~Data DB 2 yang dibuat/di-update dicatat di `sync_reference_map`~~ — **tidak
      diperlukan** (diputuskan 2026-12-10). Supplier yang dibuat master sync membawa
      kode sumber, jadi `ReferenceResolver::supplier()` menemukannya sendiri lewat kode
      saat transaksi pertama divalidasi dan mengingatnya; pencocokan yang gagal tidak
      disimpan. Kalau master sync menulis ke peta, pencocokan berdasarkan nama (untuk
      supplier tanpa kode) ikut masuk ke sync transaksi, padahal B1 = match by code.

## Fase M4 — Modul (satu commit per modul, urutan sesuai dependensi)

- [x] **Supplier Category** ✅ 2026-12-09 — kunci: nama tanpa beda huruf besar/kecil
      dan spasi ganda; beda ejaan saja → `different` (Update menyamakan ejaan). List sumber
      sudah berisi data lengkap (tanpa baca detail); list db2 dibaca utuh sekali per run.
      Test: `SupplierCategoryMasterSyncTest` (16).
- [x] **Supplier** ✅ 2026-12-09 — kunci: kode (tanpa beda huruf besar/kecil), atau nama.
      Detail sumber dibaca per supplier. Referensi db2: kategori lewat nama, COA hutang &
      uang muka harus aktif dengan nomor sama, kode produk supplier: kode produk sumber
      dicari di `product-detail/browse` (lewat nama) lalu dicocokkan kode + satuan di db2.
      Keputusan owner: greetingID disalin apa adanya; paymentID tidak disalin (create
      — **diganti 2026-12-14: create & update menyalin 1/2 dari sumber dan payment ikut dibandingkan, selain itu
      blocked**; create
      kosong, update memakai milik db2); update mengirim semua baris (kontak lewat nama,
      rekening lewat nomor, kode produk lewat product detail db2) + baris yang hanya ada
      di db2. Create tanpa id → list db2 dibaca ulang. Adapter `[ESB-076]`. Test:
      `SupplierMasterSyncTest` (8) + 1 di `MasterSyncPageTest`. Cek di staging: greetingID
      sama antar company, `bankID` = ID baris, lampiran tidak disalin.
- [x] **Pricelist** ✅ 2026-12-09 — kunci: kode supplier + kode produk + satuan + sign
      currency + tanggal harga. Kode supplier & sign currency dibaca dari lookup masing-
      masing sisi (nama bisa beda antar DB); supplier tanpa kode → kunci nama (lalu
      blocked; sejak 2026-12-14 dicocokkan lewat nama, ADR-038). Referensi db2: supplier lewat kode, currency lewat sign, produk lewat kode +
      satuan, cabang spesifik lewat kode ("semua cabang" tetap semua). Tanpa expire date →
      blocked. Create = `POST /pricelist` → proposal baru (dibaca sebelum & sesudah) →
      **authorize otomatis**; tidak ketemu / lebih dari satu / authorize gagal →
      `unconfirmed` dengan nomor proposal (tidak dihapus). Update = `PUT /pricelist/{id}`
      ([ESB-075]) setelah `GET /pricelist/{id}` memastikan id itu membuka harga yang sama
      (open-questions 2.4); beda → tidak dikirim. Test: `PricelistMasterSyncTest` (12) + 1
      di `MasterSyncPageTest`, `PricelistMapperTest` (+2). Cek di staging: id list = id
      PUT, dan apakah `POST /pricelist` selalu jadi proposal.
- [x] **Customer** ✅ 2026-12-09 — kunci: kode (tanpa beda huruf besar/kecil), atau nama
      bila tanpa kode. Client baru `CustomerClient` ([ESB-074], juga modul Master data
      Customer). Detail sumber dibaca per customer. Referensi db2: kategori lewat nama,
      sales rep lewat kode, COA piutang harus aktif dengan nomor sama; `greetingID` kontak
      disalin apa adanya. Update: baris sumber dengan id baris db2 yang cocok (kontak &
      cabang lewat nama, rekening lewat nomor) + baris yang hanya ada di db2 dipertahankan
      (tidak pernah menghapus). Test: `CustomerMasterSyncTest` (7).
- [x] **Customer Pricelist** ✅ 2026-12-09 — kunci: nama customer + kode produk +
      satuan + currency + tanggal harga (yang dibawa list kedua sisi; sumber hanya dibaca
      dari list). Tanggal harga ikut kunci: harga tanggal lain = baris baru (Create).
      Update mengubah harga + tanggal kedaluwarsa. Referensi db2: customer lewat nama
      (`ReferenceResolver::customerNamed`, list customer db2 dibaca per halaman), produk
      lewat kode + satuan, currency lewat nama/sign. ERP tidak mengembalikan id saat
      create → list db2 dibaca ulang; tepat satu baris = id baru, selain itu
      `unconfirmed`. Test: `CustomerPricelistMasterSyncTest` (10) + 1 di
      `MasterSyncPageTest`. Cek di staging: apakah ERP menerima dua baris customer +
      produk + currency dengan tanggal berbeda, dan apakah `currencyName` di list berisi
      nama atau sign.
- [x] **Document Template** ✅ 2026-12-16 — kunci: nama (tanpa beda huruf besar/kecil dan
      spasi ganda; ERP menolak nama ganda). Detail sumber dibaca per template. Referensi
      db2: cabang & cabang tujuan lewat kode, produk lewat kode + satuan (kode dari baris,
      atau dari `GET /product/{id}` sumber), purpose lewat nama, supplier lewat kode (tanpa kode → lewat nama, ADR-038,
      owner 2026-12-16),
      currency lewat sign. `requestProcessID` (0–3) dan `mode` (+/−) disalin apa adanya
      (enum vendor, sama di semua company). Cost center → `blocked` (belum ada adapter,
      sama seperti PR sync). Dua baris yang jadi product detail db2 yang sama → `blocked`.
      Template **nonaktif di sumber** (owner, 2026-12-16): tidak di-blocked; Create membuatnya
      nonaktif di db2, Update tetap memakai status aktif template db2 (tidak pernah menonaktifkan).
      Create = `POST /document-template`; id dari result bila ada, selain itu list db2
      dibaca ulang (tepat satu = id, selain itu `unconfirmed`). Update =
      `PUT /document-template/{id}` (adapter baru, [ESB-016]) yang **mempertahankan**
      cabang, produk, cost center, dan supplier/currency/tujuan/flag yang hanya ada di db2
      (PUT mengganti seluruh template; sync tidak pernah menghapus). Template sumber
      nonaktif → `blocked` (aturan umum). Test: `DocumentTemplateMasterSyncTest` (14) + 1
      di `MasterSyncPageTest`, `DocumentTemplateMapperTest` (+2). Cek di staging: key id
      di result create, apakah PUT tanpa `supplierID` mengosongkannya, apakah ERP menerima
      baris dengan `requestTemplateDetailName` kosong.
- [x] **Unit of Measure** ✅ 2026-12-16 (owner) — kunci: nama unit (tanpa beda huruf
      besar/kecil dan spasi ganda; "PACK @ 10 PC" ≠ "PACK @ 10 PCS"). Payload dari baris
      list sumber (tanpa baca detail). Referensi db2: metric lewat nama
      (`ReferenceResolver::metric`), reference tax code lewat kode
      (`ReferenceResolver::referenceTaxCode`, `GET /common/reftax` — kode satuan pajak,
      **bukan** tarif pajak). Tanpa metric → blocked; tanpa reference tax code → boleh.
      Create = `POST /units` (tanpa id) → list db2 dibaca ulang; Update = `PUT /units/{id}`
      setelah detail db2 dibaca; reference tax db2 dipertahankan bila sumber kosong.
      Unit nonaktif di sumber → blocked (aturan umum). Test:
      `UnitOfMeasureMasterSyncTest` (12), `UnitOfMeasureMapperTest` (+1).
- [x] **Branch** ✅ 2026-12-16 (owner) — **hanya membandingkan**: ESB tidak punya API
      create/update branch ([ESB-051]), jadi tidak ada aksi yang ditawarkan dan
      `create()`/`update()` melempar `SyncMasterNotWritten`. Kunci: kode branch
      (`ReferenceResolver::normalise`); branch tanpa kode → `no-code:{id}`, blocked.
      Pencocokan sama dengan sync transaksi (`ReferenceResolver::targetBranchByCode`):
      tepat satu branch **aktif** db2 dengan kode itu → `same` (nama lain = catatan);
      tidak ada / hanya nonaktif / >1 aktif → `blocked` dengan alasan dan apa yang harus
      dilakukan manual di db2. Status branch = ada/tidaknya di `GET /branch?flagActive=1`.
      Test: `BranchMasterSyncTest` (11).
- [ ] Modul berikutnya sesuai keputusan owner.

## Fase M5 — Uji staging dan dokumentasi

- [ ] Uji tiap modul di staging: tarik → bandingkan → create satu, update satu.
- [ ] Catat kunci yang ternyata tidak cocok, field yang ditolak ERP, dan perilaku update
      di `docs/project-state.md` + ADR-036 "Decided since".
- [x] `docs/04-functional-requirements.md`: bagian 7b Master Data Sync (2026-12-09);
      `docs/05`: `[ESB-075]` untuk detail + PUT pricelist.
