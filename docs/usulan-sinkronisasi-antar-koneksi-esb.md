# Usulan: Kirim & Sinkronisasi Transaksi Antar Dua Database ESB

**Status:** Usulan — belum diputuskan, belum ada kode
**Tanggal:** 2026-12-04 (revisi 1: cakupan diubah dari master data ke transaksi)
**Terkait:** ADR-006, ADR-009, ADR-010, ADR-016, ADR-017, ADR-018, ADR-020, ADR-021, ADR-025

---

## 1. Ringkasan

Kebutuhan: mengirim dan menyinkronkan **transaksi** dari **DB 1** (diakses dengan
**API token 1**) ke **DB 2** (diakses dengan **API token 2**). Struktur keduanya sama dan
**master data di kedua database sudah sama**, jadi master data tidak perlu disinkronkan.

**Jawaban singkat: bisa, untuk sebagian jenis transaksi.** Pengirimannya tetap lewat API,
bukan koneksi langsung ke database. Gateway sudah punya adapter ESB yang bisa **membaca**
semua transaksi yang ada di modulnya, dan bisa **membuat** sebagian di antaranya
(Purchase Request, dokumen inventori, Memorial Journal, Disbursement). Purchase Order,
Purchase Invoice, dan Simple Purchase **belum punya endpoint create** di adapter, jadi
belum bisa dikirim ke DB 2 (lihat §7).

Pekerjaannya terbagi dua:

1. **Fondasi multi-koneksi** — gateway bisa memilih "pakai token 1" atau "pakai token 2"
   per panggilan. Saat ini seluruh gateway terikat pada satu token.
2. **Mesin sinkronisasi transaksi** — baca dokumen dari DB 1, terjemahkan referensi
   master data ke DB 2, buat dokumen di DB 2, catat pasangan nomor dokumennya, dan cegah
   dokumen yang sama terkirim dua kali.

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

**Rekomendasi: Opsi A.**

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
- Menjalankan sinkronisasi: permission baru `esb-sync.run`; melihat riwayat:
  `esb-sync.view`.
- Token kedua tidak pernah dikirim ke frontend, log, atau audit.

---

## 6. Desain Sinkronisasi Transaksi

### 6.1 Alur satu kali sinkronisasi

```
Operator pilih: jenis transaksi + periode tanggal + cabang (+ status)
        │
        ▼
[1] Baca daftar dokumen dari DB 1 (read → boleh retry)
        │
        ▼
[2] Buang yang sudah tercatat di sync_documents (sudah pernah terkirim)
        │
        ▼
[3] Untuk tiap dokumen: baca detail, terjemahkan referensi master data ke ID DB 2
        │  → hasil: SIAP / REFERENSI TIDAK DITEMUKAN / SUDAH ADA DI DB 2
        ▼
[4] Pratinjau ke operator (tidak ada yang ditulis ke ESB sebelum ini)
        │
        ▼  (operator konfirmasi)
[5] Job antrean: buat dokumen di DB 2 satu per satu
        │  (write → tidak di-retry otomatis, ADR-021)
        ▼
[6] Opsional: approve dokumen di DB 2 (§6.6)
        │
        ▼
[7] Catat pasangan nomor DB 1 ↔ DB 2, hasil per dokumen, dan audit log
```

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
  tetap **memverifikasi** di langkah [3] bahwa ID itu di DB 2 menunjuk ke kode yang sama,
  supaya kesalahan asumsi tidak menghasilkan transaksi ke produk/cabang yang salah.
- **ID berbeda, kode sama**: setiap ID diterjemahkan lewat kode (cabang, lokasi, produk,
  supplier, purpose, currency). Hasil terjemahan disimpan di tabel `sync_reference_map`
  agar tidak membaca ulang master data di setiap dokumen.

Jika satu referensi saja tidak ditemukan di DB 2, dokumen itu **tidak dikirim** dan
ditandai "referensi tidak ditemukan: produk ABC-001". Dokumen tidak pernah dikirim dengan
referensi tebakan.

### 6.4 Tabel baru

**`sync_documents`** — pasangan dokumen DB 1 ↔ DB 2

| Kolom | Catatan |
|-------|---------|
| `document_type` | mis. `purchase-request`, `goods-transfer-request`, `memorial-journal` |
| `source_connection`, `target_connection` | mis. `default`, `db2` |
| `source_number` | nomor dokumen di DB 1 |
| `target_number` | nomor dokumen di DB 2 (null sampai diketahui) |
| `status` | `pending`, `sent`, `approved`, `unknown`, `failed`, `skipped` |
| `source_fingerprint` | hash isi dokumen DB 1 saat dikirim, untuk mendeteksi perubahan setelahnya |
| `last_error` | pesan error ESB, tanpa data sensitif |
| `sent_at`, `approved_at` | |
| unique | `(document_type, source_connection, target_connection, source_number)` |

Unique key inilah yang mencegah satu dokumen DB 1 dikirim dua kali.

**`sync_reference_map`** — hanya jika ID master berbeda (§6.3)

| Kolom | Catatan |
|-------|---------|
| `reference_type` | `branch`, `location`, `product_detail`, `supplier`, `purpose`, `currency`, `coa` |
| `source_id`, `target_id`, `code` | |

**`sync_runs`** — satu baris per eksekusi: siapa, jenis transaksi, filter periode/cabang,
mode (pratinjau/eksekusi), jumlah terkirim/dilewati/gagal, waktu.

Catatan ADR-016/017: `sync_transactions` di ADR-016 ditahan sampai ada provider kedua.
Kebutuhan ini **bukan provider kedua**: ini provider yang sama (ESB) dengan dua koneksi.
Tabel di atas sengaja diberi nama dan cakupan sendiri. Keputusan ini perlu dicatat sebagai
ADR baru (§10).

### 6.5 Mencegah duplikasi

Untuk transaksi, duplikasi berarti stok atau jurnal tercatat dua kali, jadi ini bagian
paling penting dari desain.

1. **Unique key di `sync_documents`**: baris dibuat dengan status `pending` *sebelum*
   request create dikirim. Dua job yang sama tidak bisa sama-sama lolos.
2. **Tidak ada retry otomatis untuk create** (ADR-021). ESB tidak mendokumentasikan
   idempotency key.
3. **Timeout atau respons tidak jelas saat create** → status `unknown`, bukan `failed`.
   Dokumen `unknown` tidak dikirim ulang otomatis. Gateway mencari dokumen di DB 2
   berdasarkan penanda `[SYNC DB1: …]` di notes (jika endpoint list mendukung pencarian
   itu; pertanyaan T4), atau operator memeriksa manual lalu menandai "sudah ada" atau
   "kirim ulang".
4. **Satu run per jenis transaksi + koneksi dalam satu waktu** (lock).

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

Perubahan dideteksi lewat `source_fingerprint`. Menghapus atau membatalkan transaksi yang
sudah berdampak ke stok/jurnal terlalu berisiko untuk dilakukan otomatis.

### 6.8 Rantai dokumen

Beberapa transaksi merujuk dokumen lain:

- Goods Transfer Request → Goods Delivery → Goods Receipt
- Purchase Request → Purchase Order → Goods Receipt → Purchase Invoice

Dokumen turunan hanya bisa dikirim jika dokumen asalnya sudah ada di DB 2, dan nomor
asalnya diterjemahkan lewat `sync_documents`. Karena **Purchase Order belum bisa dibuat
lewat API** (§7), rantai pembelian terputus di PO. Goods Receipt yang merujuk PO dan
Purchase Invoice belum bisa disinkronkan sampai ada endpoint create PO dari ESB.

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
| Goods Delivery | ✅ | ⚠️ | ✅ | ✅ | Kemungkinan merujuk Transfer Request; perlu verifikasi isi body |
| Goods Receipt | ✅ | ⚠️ | ✅ | ✅ | Bisa merujuk PO atau Delivery; jika merujuk PO, terhalang (§6.8) |
| Item Journal | ✅ | ✅ | ✅ | ✅ | Langsung memengaruhi stok |
| Simple Transfer | ✅ | ✅ (juga via import) | ✅ | ✅ | |
| Memorial Journal | ✅ | ✅ `createJournal` | ✅ | ✅ | Langsung memengaruhi buku besar |
| Disbursement | ✅ | ✅ `createDisbursement` (juga via import) | ✅ | ✅ | Ada lampiran; tidak disinkron di fase awal |
| Purchase Order | ✅ | ❌ | ❌ | ✅ | Tidak ada endpoint create di adapter |
| Purchase Invoice | ✅ | ❌ | ❌ | ✅ | Tidak ada endpoint create di adapter |
| Simple Purchase | ✅ | ❌ | ❌ | ✅ | Tidak ada endpoint create di adapter |
| Sales (POS) | — | ✅ `pushSalesData` | — | — | Sudah ada jalur kirim; sumbernya dari POS, bukan dibaca dari DB 1 |

Sumber: kontrak di `app/Integrations/Contracts/`. ❌ berarti gateway belum
mengimplementasikannya. Perlu dicek ke katalog ESB (`docs/esb/`) atau ke tim ESB apakah
endpoint create-nya memang ada (pertanyaan T2). Hak token 2 untuk setiap create dan
approve juga harus diuji.

---

## 8. Risiko dan Batasan

| Risiko | Dampak | Mitigasi |
|--------|--------|----------|
| Dokumen terkirim dua kali | Stok/jurnal dobel di DB 2 | Unique key, status `unknown`, tanpa retry write (§6.5) |
| Asumsi "ID sama" ternyata salah | Transaksi masuk ke produk/cabang yang salah | Verifikasi ID ↔ kode di pratinjau (§6.3) |
| Referensi tidak ada di DB 2 | Dokumen tidak bisa dibuat | Ditahan dengan alasan jelas; tidak pernah ditebak |
| Dokumen DB 1 berubah/dibatalkan setelah terkirim | DB 2 tidak sesuai | Hanya kirim dokumen final; deteksi fingerprint; penanganan manual (§6.7) |
| Approval otomatis di DB 2 | Posting jurnal/stok tanpa pemeriksaan manusia | Default "biarkan draft" (§6.6) |
| Periode DB 2 sudah closing | Dokumen ditolak | Ditandai gagal; operator membuka periode atau memutuskan lain |
| PO/PI/Simple Purchase tidak bisa dibuat | Rantai pembelian tidak tersinkron | Tunggu jawaban tim ESB (T2) |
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

**Untuk tim ESB**

- **T1.** Apakah DB 1 dan DB 2 ada di host/base URL yang sama, dan token yang membedakan
  database-nya?
- **T2.** Apakah ada endpoint create untuk Purchase Order, Purchase Invoice, dan Simple
  Purchase?
- **T3.** Bisakah nomor dokumen ditentukan oleh pengirim, atau selalu dibuat otomatis
  oleh ESB?
- **T4.** Apakah endpoint list bisa mencari berdasarkan notes/reference? Ini diperlukan
  untuk memeriksa dokumen berstatus `unknown`.
- **T5.** Apakah ada webhook atau filter "diubah sejak" untuk sinkron inkremental?
- **T6.** Apakah token 2 punya hak create dan approve untuk transaksi yang dipilih?
- **T7.** Apakah ada batas rate request per token?

---

## 10. Rencana Bertahap

| Fase | Isi | Hasil yang bisa dipakai |
|------|-----|------------------------|
| 0 | Jawab pertanyaan §9 (minimal B1, B2, B4, B5, T1, T6). Tulis ADR baru tentang koneksi ESB bernama dan sinkronisasi transaksi. | Keputusan tercatat |
| 1 | Fondasi multi-koneksi (§5). Tanpa perubahan perilaku untuk `default`. | Token 2 bisa disimpan dan dites konektivitasnya |
| 2 | Penerjemahan/verifikasi referensi master data + mode **pratinjau** untuk satu jenis transaksi prioritas (mis. Purchase Request). | Operator melihat dokumen mana yang siap dikirim dan mana yang referensinya tidak cocok, tanpa risiko |
| 3 | Pengiriman untuk jenis pertama: `sync_documents`, pencegahan duplikat, status `unknown`, audit. Dokumen dibiarkan draft di DB 2. | Transaksi pertama tersinkron |
| 4 | Jenis transaksi berikutnya sesuai prioritas B2; rantai dokumen (§6.8) | Cakupan bertambah |
| 5 | Approval otomatis (jika dipilih di B4), deteksi perubahan, penjadwalan, notifikasi gagal | Sinkron rutin |

Setiap fase dikerjakan dengan TDD, termasuk test regresi bahwa koneksi `default` tidak
berubah perilakunya, dan di-commit per fase.

---

## 11. Kesimpulan

Sinkronisasi transaksi DB 1 → DB 2 **memungkinkan** untuk Purchase Request, dokumen
inventori (transfer, item journal, simple transfer, dan kemungkinan delivery/receipt),
Memorial Journal, dan Disbursement, karena adapter gateway sudah bisa membuat dokumen
tersebut. Purchase Order, Purchase Invoice, dan Simple Purchase **belum bisa** sampai
endpoint create-nya dipastikan ada di ESB.

Hambatan teknis utamanya adalah gateway yang saat ini hanya mengenal satu token. Risiko
bisnis utamanya adalah dokumen dobel dan referensi yang salah. Desain ini menanganinya
dengan pratinjau, verifikasi referensi, satu catatan per dokumen sumber, dan tanpa
pengiriman ulang otomatis.

Pertanyaan paling menentukan sebelum mulai: **B1** (apakah ID master sama), **B2**
(transaksi mana dulu), dan **B4/B5** (apakah dokumen di DB 2 perlu di-approve, dan untuk
apa DB 2 dipakai).
