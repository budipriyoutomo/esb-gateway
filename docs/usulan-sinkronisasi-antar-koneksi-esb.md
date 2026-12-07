# Usulan: Kirim & Sinkronisasi Transaksi Antar Dua Database ESB

**Status:** Usulan — belum diputuskan, belum ada kode
**Tanggal:** 2026-12-04 (revisi 1: cakupan diubah dari master data ke transaksi)
**Revisi 2 (2026-12-07):** data ditampung dulu di PostgreSQL gateway, lalu didorong ke
DB 2 (§6). Koreksi §7: ESB mendokumentasikan create untuk PO, PI, dan Simple Purchase.
**Rencana kerja:** [`TODO-sync-transaksi.md`](../TODO-sync-transaksi.md)
**Terkait:** ADR-006, ADR-009, ADR-010, ADR-016, ADR-017, ADR-018, ADR-020, ADR-021, ADR-025

---

## 1. Ringkasan

Kebutuhan: mengirim dan menyinkronkan **transaksi** dari **DB 1** (diakses dengan
**API token 1**) ke **DB 2** (diakses dengan **API token 2**). Struktur keduanya sama dan
**master data di kedua database sudah sama**, jadi master data tidak perlu disinkronkan.

**Jawaban singkat: bisa.** Pengirimannya tetap lewat API, bukan koneksi langsung ke
database. Gateway sudah punya adapter ESB yang bisa **membaca** semua transaksi yang ada
di modulnya, dan bisa **membuat** sebagian di antaranya (Purchase Request, dokumen
inventori, Memorial Journal, Disbursement). Untuk Purchase Order, Purchase Invoice, dan
Simple Purchase, ESB mendokumentasikan endpoint create-nya, tetapi **adapter gateway
belum dibuat** (lihat §7).

Pekerjaannya terbagi tiga:

1. **Fondasi multi-koneksi** — gateway bisa memilih "pakai token 1" atau "pakai token 2"
   per panggilan. Saat ini seluruh gateway terikat pada satu token.
2. **Tarik & tampung** — dokumen DB 1 ditarik dengan token 1 dan disimpan sebagai salinan
   di PostgreSQL gateway, lengkap dengan status per dokumen.
3. **Validasi & dorong** — referensi master data dicek ke DB 2, lalu dokumen dibuat di
   DB 2 dengan token 2. Pasangan nomor dokumen dicatat, dan dokumen yang sama tidak bisa
   terkirim dua kali.

---

## 2. Asumsi (perlu dikonfirmasi)

| # | Asumsi | Kenapa penting |
|---|--------|----------------|
| A1 | DB 1 dan DB 2 diakses lewat **host ESB yang sama**, dibedakan hanya oleh token. | Jika host-nya beda, base URL juga harus per koneksi. Desainnya tetap sama. |
| A2 | Token 1 dan token 2 adalah **static token**, bukan login username/password. | Login punya aturan satu sesi per kredensial (ADR-009); dua kredensial berarti dua cache token. |
| A3 | Arah sinkronisasi **satu arah**: DB 1 → DB 2. | Dua arah butuh aturan konflik dan pencegahan loop. |
| A4 | Master data "sama" berarti **kodenya sama**. Apakah **ID internal**-nya juga sama belum diketahui. | Dokumen transaksi dikirim ke ESB dengan **ID numerik** (`branchId`, `productDetailId`, `supplierId`, `locationId`, `purposeId`, `currencyId`). Jika ID beda, setiap referensi harus diterjemahkan (§6.3). |
| A5 | DB 2 adalah entitas/database terpisah, bukan cadangan DB 1. Transaksi yang di-approve di DB 2 boleh menghasilkan jurnal akuntansi di DB 2. | Jika DB 2 nantinya dikonsolidasi dengan DB 1, transaksi akan terhitung dua kali. |

---

## 3. Kondisi Saat Ini — Kenapa Belum Bisa Langsung

Gateway saat ini dirancang untuk **satu kredensial ESB per instalasi**:

| Komponen | Perilaku sekarang | Hambatan |
|----------|-------------------|----------|
| `config/esb.php` → `auth` | Satu `ESB_STATIC_TOKEN` / satu username-password. | Tidak ada tempat untuk token kedua. |
| `esb_connections` (ADR-018) | Unik per `(family, environment)`. | Tidak bisa ada dua baris Core di environment yang sama. |
| `EsbConnectionResolver::auth()` | Mengembalikan **satu** set kredensial untuk seluruh instalasi. | Tidak bisa diminta "kredensial koneksi X". |
| `TokenManager` | Satu cache key token (`esb:token:…`). | Dua kredensial login akan saling menimpa cache. |
| `EsbClient` dan semua `*Client` | Di-resolve dari container tanpa parameter koneksi. | Satu instance selalu memakai koneksi yang sama. |
| `IntegrationLog`, `EsbContext` | Mencatat family, path, status. | Tidak mencatat koneksi mana yang dipakai. |

Semua adapter transaksi (`PurchaseRequestClient`, `InventoryDocumentClient`,
`MemorialJournalClient`, `DisbursementClient`, dll.) **bisa dipakai ulang apa adanya**.
Yang perlu diubah hanya lapisan bawah: resolver, token manager, dan client.

---

## 4. Opsi yang Dipertimbangkan

### Opsi A — Koneksi bernama di dalam satu gateway (direkomendasikan)

Tambahkan konsep **koneksi bernama** (mis. `default`, `db2`), masing-masing dengan token
sendiri. Kode sinkronisasi meminta adapter untuk koneksi tertentu:

```php
$source = $adapters->for('default')->make(PurchaseRequestSource::class); // token 1
$target = $adapters->for('db2')->make(PurchaseRequestSource::class);     // token 2
```

- **Kelebihan:** memakai ulang semua adapter, mapper, error handling, retry, logging, dan
  write guard (ADR-021) yang sudah teruji. Satu tempat audit.
- **Kekurangan:** menyentuh lapisan inti ESB. Perlu test regresi bahwa koneksi `default`
  tidak berubah perilakunya.

### Opsi B — Dua instalasi gateway, saling panggil lewat API

- **Kekurangan:** dua deployment, dua database, dua set user, dan gateway belum punya
  inbound API untuk transaksi selain penerimaan sales (ADR-022). Lebih mahal dari Opsi A.

### Opsi C — Replikasi langsung database ke database

- **Ditolak.** Gateway tidak punya akses langsung ke database ESB. Menulis langsung ke
  tabel transaksi ERP melewati validasi, penomoran, approval, dan posting jurnal ESB, dan
  melanggar ADR-006. Untuk transaksi, risikonya jauh lebih besar daripada untuk master
  data: saldo stok dan buku besar bisa rusak tanpa jejak.

### Opsi D — Export dari DB 1, import file ke DB 2

Import yang sudah ada mencakup `SimpleTransfers` dan `Disbursements`
(`MasterDataImportSource`). Bisa dipakai sebagai jalur manual sementara untuk dua jenis
itu, tetapi tanpa pemetaan nomor dokumen dan tanpa pencegahan duplikat.

### Opsi E — Fitur push/pull bawaan ESB

ESB punya endpoint `/push` dan `/pull` antar parent dan child company (mis.
`/product/category/push`, `/accounting/coa/push`, `/units/push`). Semuanya untuk
**master data**, tidak ada untuk transaksi. Jadi fitur ini tidak menjawab kebutuhan ini.
Fitur ini baru relevan kalau DB 1 dan DB 2 memang parent/child company di ESB dan master
data suatu saat perlu disamakan lagi (pertanyaan T8).

**Rekomendasi: Opsi A, dengan data ditampung dulu di PostgreSQL gateway** (§6).
Pendekatan ini sama dengan pola yang sudah terbukti di project ini: ADR-023 (import
Document Template: ditampung, divalidasi, lalu dikirim) dan ADR-032 (Closing Recap:
ditampung, lalu operator mengirim).

---

## 5. Desain Fondasi Multi-Koneksi

### 5.1 Model data

Tambahkan kolom `connection` ke `esb_connections`:

| Kolom | Tipe | Catatan |
|-------|------|---------|
| `connection` | string, default `'default'` | Baris yang sudah ada otomatis menjadi `default`. |
| unique | `(connection, family, environment)` | Menggantikan unique `(family, environment)`. |

Aturan:

- Koneksi `default` berperilaku **persis seperti sekarang**, termasuk fallback ke
  `config/esb.php` dan `.env`.
- Koneksi selain `default` **hanya** didefinisikan lewat baris database, tanpa fallback.
  Jika barisnya tidak ada atau nonaktif, panggilan gagal dengan
  `EsbConfigurationException`. Sejalan dengan ADR-020: jangan diam-diam mengirim ke DB 1
  saat operator meminta DB 2.
- Kredensial tetap terenkripsi dan write-only (ADR-018).

### 5.2 Perubahan kode inti

| Kelas | Perubahan |
|-------|-----------|
| `EsbConnectionResolver` | Menerima nama koneksi; cache per `connection@family@environment`. Tanpa nama = `default`. |
| `TokenManager` | Cache key dan lock key menyertakan nama koneksi: `esb:token:{connection}:…`. |
| `EsbClient` | Dibuat per koneksi; `EsbContext` dan `IntegrationLog` mencatat `connection`. |
| Baru: factory adapter per koneksi | `$adapters->for('db2')->make(...)`. Binding yang ada di `AppServiceProvider` tetap menunjuk ke `default`. |
| `integration_logs` | Tambah kolom `connection`. |
| Halaman ESB Connections | Pilihan koneksi; probe per koneksi (ADR-014). |
| `app:check-production-readiness` | Mengecek **setiap** koneksi aktif. |

Controller dan halaman yang sudah ada tidak perlu diubah: mereka terus memakai `default`.

### 5.3 Keamanan

- Membuat/mengubah koneksi: `esb-connections.manage` (sudah ada).
- Menjalankan sinkronisasi: permission baru `transaction-sync.run`; melihat riwayat:
  `transaction-sync.view`.
- Token kedua tidak pernah dikirim ke frontend, log, atau audit.

---

## 6. Desain Sinkronisasi Transaksi

### 6.1 Alur: tarik → tampung → validasi → dorong

```
DB 1 ──(token 1, baca)──► TARIK ──► PostgreSQL gateway ──► VALIDASI ──► DORONG ──(token 2, tulis)──► DB 2
```

| Langkah | Dipicu oleh | Koneksi | Yang terjadi | Status dokumen setelahnya |
|---------|-------------|---------|--------------|---------------------------|
| **1. Tarik** | Operator memilih jenis + periode + cabang; job antrean | token 1, hanya baca | Baca list + detail dari DB 1. Simpan salinan isi dokumen (JSON) + hash. Dokumen yang sudah pernah ditarik dengan hash sama dilewati; hash berbeda → ditandai `changed_at_source`. | `pulled` |
| **2. Validasi** | Otomatis setelah tarik, atau tombol "Validasi ulang"; job antrean | token 2, hanya baca | Cek setiap referensi (cabang, lokasi, produk, supplier, purpose, currency, COA) di DB 2 (§6.3). Untuk dokumen turunan, cek dokumen asalnya sudah `synced` (§6.8). | `ready` atau `blocked` (dengan semua alasan) |
| **3. Pratinjau** | Operator membuka halaman | tidak ada panggilan ESB | Tampilkan dari data lokal: jumlah `ready`/`blocked`/`synced`, alasan per dokumen. | — |
| **4. Dorong** | Operator menekan "Kirim"; job antrean | token 2, tulis | Dokumen `ready` dibuat di DB 2 satu per satu, sesuai urutan tanggal. Write tidak di-retry otomatis (ADR-021). | `synced`, `failed`, atau `unconfirmed` (run **berhenti**, seperti ADR-023) |
| **5. Approve** (opsional, §6.6) | Sesuai keputusan B4 | token 2, tulis | Approve dokumen di DB 2 lewat endpoint decide. | `approved` |

Aturan salinan di gateway:

- **Salinan tidak bisa diedit.** Isinya persis yang ditarik dari DB 1. Kalau operator bisa
  mengubahnya, DB 2 akan berbeda dari DB 1 tanpa jejak. Yang bisa diubah operator hanya
  pemetaan referensi (§6.3), dan itu pun hanya kalau ID master ternyata berbeda.
- **Disimpan sebagai JSON canonical, bukan tiruan tabel ESB.** Satu tabel header + satu
  kolom `payload` (jsonb) berisi DTO canonical yang sudah ada (mis. `PurchaseRequest`,
  `InventoryDocument`). Tidak dibuat tabel relasional per jenis transaksi, supaya gateway
  tidak ikut menanggung setiap perubahan struktur ESB.
- **Sebelum dorong, salinan dicek masih segar.** Jika dokumen di DB 1 berubah setelah
  ditarik (status `changed_at_source`), dokumen itu harus ditarik ulang dan divalidasi
  ulang sebelum boleh dikirim.
- **Hanya dokumen final yang ditarik** (default: approved di DB 1, keputusan B3).

Keuntungan dibanding langsung DB 1 → DB 2:

- Jika DB 2 atau token 2 bermasalah, data yang sudah ditarik tetap aman; dorong bisa
  diulang tanpa menarik ulang.
- Pratinjau dibaca dari data lokal: cepat dan tidak membebani ESB.
- Ada bukti persis apa yang dikirim ke DB 2, untuk audit dan penelusuran selisih.
- Status per dokumen jelas: mana yang berhasil, gagal, atau perlu dicek.

### 6.2 Identitas dokumen

- Kunci sinkronisasi adalah **nomor dokumen di DB 1** (mis. nomor PR, nomor transfer).
- DB 2 akan memberi **nomor dokumennya sendiri**. Gateway tidak bisa memaksakan nomor
  yang sama kecuali ESB mendukungnya (pertanyaan T3).
- Nomor DB 1 ditulis ke field **notes/reference** dokumen di DB 2, mis.
  `[SYNC DB1: PR-2026-00123]`. Tujuannya dua: orang di DB 2 bisa menelusuri asal
  dokumen, dan gateway bisa mencari dokumen itu jika status pengirimannya tidak jelas
  (§6.5).

### 6.3 Penerjemahan referensi master data

Draft transaksi dikirim ke ESB dengan ID numerik, contohnya:

| Draft | Referensi |
|-------|-----------|
| `PurchaseRequestDraft` | `branchId`, baris: produk, template, cost center, project |
| `InventoryDraft` / `InventoryDraftLine` | `branchId`, `locationId`, `destinationBranchId`, `destinationLocationId`, `productDetailId`, `purposeId` |
| `MemorialJournalDraftLine` | `branchId`, `coaNo`, `currencyId` |
| `DisbursementDraft` | `branchId`, `currencyId`, `cashBankCoaNo`, `supplierId` |

Dua kemungkinan, tergantung jawaban pertanyaan B1:

- **ID di DB 1 dan DB 2 sama** (DB 2 hasil salinan DB 1): ID dikirim apa adanya. Gateway
  tetap **memverifikasi** saat Validasi (§6.1 langkah 2) bahwa ID itu di DB 2 menunjuk ke kode yang sama,
  supaya kesalahan asumsi tidak menghasilkan transaksi ke produk/cabang yang salah.
- **ID berbeda, kode sama**: setiap ID diterjemahkan lewat kode (cabang, lokasi, produk,
  supplier, purpose, currency). Hasil terjemahan disimpan di tabel `sync_reference_map`
  agar tidak membaca ulang master data di setiap dokumen.

Jika satu referensi saja tidak ditemukan di DB 2, dokumen itu **tidak dikirim** dan
ditandai "referensi tidak ditemukan: produk ABC-001". Dokumen tidak pernah dikirim dengan
referensi tebakan.

### 6.4 Tabel baru

**`sync_documents`** — salinan dokumen DB 1 dan pasangannya di DB 2

| Kolom | Catatan |
|-------|---------|
| `document_type` | mis. `purchase-request`, `goods-transfer-request`, `memorial-journal` |
| `source_connection`, `target_connection` | mis. `default`, `db2` |
| `source_number` | nomor dokumen di DB 1 |
| `source_date`, `source_branch_code`, `source_status` | untuk filter dan urutan kirim |
| `payload` | jsonb — DTO canonical hasil tarik; tidak bisa diedit |
| `payload_hash` | SHA-256 dari `payload`, untuk mendeteksi perubahan di DB 1 |
| `resolved_payload` | jsonb — draft siap kirim setelah referensi diterjemahkan ke ID DB 2 |
| `status` | `pulled`, `ready`, `blocked`, `sending`, `synced`, `failed`, `unconfirmed`, `approved`, `changed_at_source` |
| `block_reasons` | jsonb — semua alasan `blocked` |
| `target_number` | nomor dokumen di DB 2 (null sampai diketahui) |
| `last_error` | pesan error ESB, tanpa data sensitif |
| `pulled_at`, `validated_at`, `sent_at`, `approved_at` | |
| `sync_run_id` | run terakhir yang menyentuh dokumen ini |
| unique | `(document_type, source_connection, target_connection, source_number)` |

Unique key inilah yang mencegah satu dokumen DB 1 ditampung atau dikirim dua kali. Status
diubah ke `sending` dalam transaksi database **sebelum** request create dikirim, sehingga
dua job tidak bisa mengirim dokumen yang sama.

**`sync_document_events`** — riwayat per dokumen (ditarik, divalidasi, dikirim, gagal,
ditandai manual oleh operator), untuk audit. Tidak pernah diubah atau dihapus.

**`sync_reference_map`** — hanya jika ID master berbeda (§6.3)

| Kolom | Catatan |
|-------|---------|
| `reference_type` | `branch`, `location`, `product_detail`, `supplier`, `purpose`, `currency`, `coa` |
| `source_id`, `target_id`, `code` | |

**`sync_runs`** — satu baris per eksekusi: siapa, langkah (`pull`/`validate`/`push`),
jenis transaksi, filter periode/cabang, jumlah per status hasil, waktu mulai/selesai,
alasan berhenti.

**Retensi:** `payload` berisi data keuangan. Perlu aturan berapa lama disimpan
(pertanyaan B9), dan backup database gateway ikut berisi data transaksi ini.

Catatan ADR-016/017: `sync_transactions` di ADR-016 ditahan sampai ada provider kedua.
Kebutuhan ini **bukan provider kedua**: ini provider yang sama (ESB) dengan dua koneksi.
Tabel di atas sengaja diberi nama dan cakupan sendiri. Keputusan ini perlu dicatat sebagai
ADR baru (§10).

### 6.5 Mencegah duplikasi

Untuk transaksi, duplikasi berarti stok atau jurnal tercatat dua kali, jadi ini bagian
paling penting dari desain.

1. **Unique key di `sync_documents`**: status diubah ke `sending` dalam transaksi
   database *sebelum* request create dikirim. Dua job yang sama tidak bisa sama-sama
   lolos.
2. **Tidak ada retry otomatis untuk create** (ADR-021). ESB tidak mendokumentasikan
   idempotency key.
3. **Timeout atau respons tidak jelas saat create** → status `unconfirmed`, bukan
   `failed`, dan run **berhenti** (pola ADR-023). Dokumen `unconfirmed` tidak dikirim
   ulang otomatis. Gateway mencari dokumen di DB 2 berdasarkan penanda `[SYNC DB1: …]`
   di notes (jika endpoint list mendukung pencarian itu; pertanyaan T4), atau operator
   memeriksa manual lalu menandai "sudah ada di DB 2" (isi nomor DB 2) atau "belum ada,
   boleh kirim ulang". Penandaan manual dicatat di `sync_document_events` dan audit log.
4. **Satu run per jenis transaksi + koneksi dalam satu waktu** (lock).
5. **Dokumen `sending` yang tertinggal** (worker mati di tengah jalan) diperlakukan sama
   dengan `unconfirmed`, tidak pernah kembali ke `ready` secara otomatis.

### 6.6 Status dan approval

Dokumen yang dibuat lewat API biasanya masuk ke DB 2 sebagai draft/menunggu approval.
Pilihan (keputusan bisnis, pertanyaan B4):

| Pilihan | Perilaku |
|---------|----------|
| **a. Biarkan draft** (aman, direkomendasikan untuk awal) | Orang di DB 2 yang meng-approve. Gateway hanya mengirim. |
| **b. Ikuti status DB 1** | Jika di DB 1 sudah approved, gateway juga meng-approve di DB 2 lewat endpoint decide yang sudah ada (`decidePurchaseRequest`, `decideDocument`, `decideJournal`, `decideDisbursement`). Token 2 harus punya hak approve, dan approval itu tercatat atas nama akun integrasi. |

Yang disinkronkan sebaiknya hanya dokumen DB 1 yang **sudah final** (approved), supaya
dokumen yang masih bisa berubah atau dibatalkan tidak ikut terkirim.

### 6.7 Perubahan dan pembatalan setelah terkirim

| Kejadian di DB 1 setelah dokumen terkirim | Usulan perilaku |
|------------------------------------------|-----------------|
| Dokumen diubah, dokumen DB 2 masih draft | Kirim update (adapter punya update untuk PR, inventori, memorial journal, disbursement) |
| Dokumen diubah, dokumen DB 2 sudah approved | **Tidak** diubah otomatis. Ditandai "berbeda dari sumber" untuk ditangani manual |
| Dokumen dibatalkan/dihapus di DB 1 | **Tidak** dihapus otomatis di DB 2. Ditandai untuk ditangani manual |

Perubahan dideteksi saat tarik ulang, dengan membandingkan `payload_hash`. Menghapus atau membatalkan transaksi yang
sudah berdampak ke stok/jurnal terlalu berisiko untuk dilakukan otomatis.

### 6.8 Rantai dokumen

Beberapa transaksi merujuk dokumen lain:

- Goods Transfer Request → Goods Delivery → Goods Receipt
- Purchase Request → Purchase Order → Goods Receipt → Purchase Invoice

ESB membuat Goods Delivery dan Goods Receipt **dari nomor dokumen referensi**
(`POST /inventory/goods-delivery/{refNum}`, `POST /inventory/goods-receipt/{refNum}`).
Jadi dokumen turunan hanya bisa dikirim jika dokumen asalnya sudah `synced` di DB 2, dan
`{refNum}` diisi dengan **nomor DB 2** dari `sync_documents.target_number`, bukan nomor
DB 1. Validasi (§6.1 langkah 2) menandai dokumen turunan `blocked` dengan alasan
"dokumen asal X belum terkirim" sampai syarat ini terpenuhi.

Akibatnya urutan dorong per rantai wajib: Transfer Request → Delivery → Receipt, dan
PR → PO → Receipt → Purchase Invoice. Rantai pembelian baru bisa lengkap setelah adapter
create PO dan PI dibangun (§7).

### 6.9 Periode dan tanggal

- Tanggal dokumen DB 1 dipertahankan apa adanya di DB 2.
- Jika periode di DB 2 sudah ditutup (closing), ESB akan menolak. Dokumen ditandai
  `failed` dengan pesan error ESB, bukan dipindah ke tanggal lain.

### 6.10 Pemicu

| Fase | Pemicu |
|------|--------|
| Awal | Manual: operator memilih jenis + periode + cabang, menekan "Pratinjau", lalu "Kirim". |
| Lanjutan | Terjadwal (mis. tiap jam/malam) untuk dokumen approved sejak run terakhir. |

Sinkron real-time membutuhkan webhook atau filter "diubah sejak" dari ESB (pertanyaan
T5). Tanpa itu, sinkron terjadwal berbasis periode tanggal adalah batas yang realistis.

---

## 7. Kemampuan per Jenis Transaksi (berdasarkan adapter yang sudah ada)

| Transaksi | Baca dari DB 1 | Buat di DB 2 | Update | Approve | Catatan |
|-----------|:--:|:--:|:--:|:--:|---------|
| Purchase Request | ✅ | ✅ `createPurchaseRequest` | ✅ | ✅ | Mengembalikan nomor dokumen |
| Goods Transfer Request | ✅ | ✅ `createDocument` | ✅ | ✅ | |
| Goods Delivery | ✅ | ⚠️ | ✅ | ✅ | ESB: dibuat dari `{refNum}` (Transfer Request). Perlu dicek apakah `createDocument` sudah memakai path dengan `{refNum}` |
| Goods Receipt | ✅ | ⚠️ | ✅ | ✅ | ESB: dibuat dari `{refNum}` (PO atau Delivery). Sama seperti di atas (§6.8) |
| Item Journal | ✅ | ✅ | ✅ | ✅ | Langsung memengaruhi stok |
| Simple Transfer | ✅ | ✅ (juga via import) | ✅ | ✅ | |
| Memorial Journal | ✅ | ✅ `createJournal` | ✅ | ✅ | Langsung memengaruhi buku besar |
| Disbursement | ✅ | ✅ `createDisbursement` (juga via import) | ✅ | ✅ | Ada lampiran; tidak disinkron di fase awal |
| Purchase Order | ✅ | 🔧 | 🔧 | ✅ | ESB: `POST /purchase/purchase-order`, `PUT …/{purchaseNum}`. Adapter belum dibuat |
| Purchase Invoice | ✅ | 🔧 | 🔧 | ✅ | ESB: `POST /purchase/purchase-invoices`, `PUT …/{purchaseInvoiceNum}`. Adapter belum dibuat |
| Simple Purchase | ✅ | 🔧 | 🔧 | ✅ | ESB: `POST /purchase/simple-purchase`, `PUT …/{cashPurchaseNum}`. Adapter belum dibuat |
| Sales (POS) | — | ✅ `pushSalesData` | — | — | Sudah ada jalur kirim; sumbernya dari POS, bukan dibaca dari DB 1 |

Sumber: kontrak di `app/Integrations/Contracts/` dan katalog `docs/esb/esb-core-endpoints.md`.
🔧 berarti endpoint ESB terdokumentasi tetapi adapter gateway belum dibuat. Membuatnya
mengikuti alur slice S3 di `TODO-modules.md` §0.1: kontrak `[ESB-0xx]`, fixture, test,
lalu adapter. Hak token 2 untuk setiap create dan approve juga harus diuji.

---

## 8. Risiko dan Batasan

| Risiko | Dampak | Mitigasi |
|--------|--------|----------|
| Dokumen terkirim dua kali | Stok/jurnal dobel di DB 2 | Unique key, status `unconfirmed`, tanpa retry write (§6.5) |
| Asumsi "ID sama" ternyata salah | Transaksi masuk ke produk/cabang yang salah | Verifikasi ID ↔ kode di pratinjau (§6.3) |
| Referensi tidak ada di DB 2 | Dokumen tidak bisa dibuat | Ditahan dengan alasan jelas; tidak pernah ditebak |
| Dokumen DB 1 berubah/dibatalkan setelah terkirim | DB 2 tidak sesuai | Hanya kirim dokumen final; deteksi fingerprint; penanganan manual (§6.7) |
| Approval otomatis di DB 2 | Posting jurnal/stok tanpa pemeriksaan manusia | Default "biarkan draft" (§6.6) |
| Periode DB 2 sudah closing | Dokumen ditolak | Ditandai gagal; operator membuka periode atau memutuskan lain |
| Adapter create PO/PI/Simple Purchase belum ada | Rantai pembelian belum tersinkron | Bangun adapter-nya (endpoint ESB terdokumentasi, §7) |
| Salinan di gateway basi | Dokumen versi lama terkirim ke DB 2 | Hanya tarik dokumen final; cek hash sebelum dorong; `changed_at_source` (§6.1) |
| Data keuangan tersimpan di gateway | Ikut ke backup; kebocoran berdampak lebih besar | Aturan retensi (B9); akses halaman dibatasi permission |
| DB 2 dikonsolidasi dengan DB 1 | Transaksi terhitung dua kali | Konfirmasi asumsi A5 |
| Token 2 menunjuk lingkungan yang salah | Transaksi uji masuk produksi | Readiness check per koneksi, label lingkungan, konfirmasi eksplisit |
| Volume besar | Run lama; rate limit ESB tidak terdokumentasi | Job antrean per dokumen, jeda antar request, bisa dilanjutkan |

---

## 9. Pertanyaan Terbuka

**Untuk pemilik bisnis**

- **B1.** Apakah DB 2 hasil salinan DB 1, sehingga **ID** produk, cabang, lokasi, supplier
  juga sama? Atau hanya **kode**-nya yang sama?
- **B2.** Transaksi apa saja yang perlu disinkronkan, dan mana yang paling mendesak?
- **B3.** Status apa yang dikirim: hanya yang sudah approved di DB 1, atau semua?
- **B4.** Di DB 2, dokumen dibiarkan draft atau langsung di-approve (§6.6)?
- **B5.** Kenapa DB 2 perlu salinan transaksi? Laporan, konsolidasi, cadangan, atau
  operasional entitas lain? Jawabannya menentukan apakah approval dan posting jurnal di
  DB 2 diinginkan.
- **B6.** Mulai dari tanggal berapa? Apakah transaksi lama juga perlu dikirim (backfill)?
- **B7.** Seberapa sering: manual, tiap jam, atau tiap malam?
- **B8.** Apakah semua cabang dikirim, atau hanya cabang tertentu?
- **B9.** Berapa lama salinan transaksi disimpan di database gateway setelah berhasil
  terkirim?

**Untuk tim ESB**

- **T1.** Apakah DB 1 dan DB 2 ada di host/base URL yang sama, dan token yang membedakan
  database-nya?
- ~~**T2.** Apakah ada endpoint create untuk Purchase Order, Purchase Invoice, dan Simple
  Purchase?~~ Terjawab dari katalog: ada (§7).
- **T3.** Bisakah nomor dokumen ditentukan oleh pengirim, atau selalu dibuat otomatis
  oleh ESB?
- **T4.** Apakah endpoint list bisa mencari berdasarkan notes/reference? Ini diperlukan
  untuk memeriksa dokumen berstatus `unconfirmed`.
- **T5.** Apakah ada webhook atau filter "diubah sejak" untuk sinkron inkremental?
- **T6.** Apakah token 2 punya hak create dan approve untuk transaksi yang dipilih?
- **T7.** Apakah ada batas rate request per token?
- **T8.** Apakah DB 1 dan DB 2 berstatus parent/child company di ESB? Jika ya, fitur
  `/push`–`/pull` bawaan ESB bisa dipakai untuk menjaga master data tetap sama (Opsi E).

---

## 10. Rencana Bertahap

Rincian tugas per fase ada di [`TODO-sync-transaksi.md`](../TODO-sync-transaksi.md).

| Fase | Isi | Hasil yang bisa dipakai |
|------|-----|------------------------|
| 0 | Jawab pertanyaan §9 (minimal B1, B2, B4, B5, T1, T6). Tulis ADR baru. | Keputusan tercatat |
| 1 | Fondasi multi-koneksi (§5). Tanpa perubahan perilaku untuk `default`. | Token 2 bisa disimpan dan dites konektivitasnya |
| 2 | Tabel tampung + **Tarik** untuk satu jenis transaksi prioritas (mis. Purchase Request). | Dokumen DB 1 tersimpan di gateway dan terlihat di halaman |
| 3 | **Validasi** referensi ke DB 2 + pratinjau. | Operator melihat mana yang `ready` dan `blocked`, tanpa menulis ke ESB |
| 4 | **Dorong** untuk jenis pertama: pencegahan duplikat, `unconfirmed`, penandaan manual, audit. Dokumen dibiarkan draft di DB 2. | Transaksi pertama tersinkron |
| 5 | Jenis transaksi berikutnya sesuai B2, termasuk rantai dokumen (§6.8) dan adapter create PO/PI/Simple Purchase. | Cakupan bertambah |
| 6 | Approve otomatis (jika B4 memilih), deteksi perubahan, penjadwalan, notifikasi, retensi. | Sinkron rutin |

Setiap fase dikerjakan dengan TDD, termasuk test regresi bahwa koneksi `default` tidak
berubah perilakunya, dan di-commit per fase.

---

## 11. Kesimpulan

Sinkronisasi transaksi DB 1 → DB 2 **memungkinkan**. Purchase Request, dokumen inventori,
Memorial Journal, dan Disbursement bisa langsung memakai adapter yang ada. Purchase
Order, Purchase Invoice, dan Simple Purchase butuh adapter create baru, tetapi endpoint
ESB-nya sudah terdokumentasi.

Data ditarik dulu ke PostgreSQL gateway, divalidasi, lalu didorong ke DB 2. Hambatan
teknis utamanya adalah gateway yang saat ini hanya mengenal satu token. Risiko bisnis
utamanya adalah dokumen dobel dan referensi yang salah. Desain ini menanganinya dengan
salinan yang tidak bisa diedit, verifikasi referensi, satu baris per dokumen sumber,
status `unconfirmed` yang menghentikan run, dan tanpa pengiriman ulang otomatis.

Pertanyaan paling menentukan sebelum mulai: **B1** (apakah ID master sama), **B2**
(transaksi mana dulu), dan **B4/B5** (apakah dokumen di DB 2 perlu di-approve, dan untuk
apa DB 2 dipakai).
