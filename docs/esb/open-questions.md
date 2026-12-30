# Pertanyaan untuk Tim ESB — Integrasi ERP Gateway

Tanggal: 22 Oktober 2026
Dari: Tim ERP Gateway (Maharasa)

Dokumen ini berisi pertanyaan tentang API ESB Core dan ESB OMS yang belum terjawab di
dokumentasi. Setiap pertanyaan menyebut endpoint, apa yang kami lihat di dokumentasi, dan
jawaban yang kami butuhkan. Mohon jawaban dicantumkan langsung di bawah nomor pertanyaan
(contoh payload request/response sangat membantu).

Prioritas: **A** = memblokir fitur yang sedang dikerjakan, **B** = memblokir fitur
berikutnya, **C** = konfirmasi asumsi yang sudah kami pakai.

---

## 1. Umum (berlaku untuk banyak endpoint)

**1.1 [A] Format parameter query multi-value.**
Beberapa endpoint list menerima filter berupa array (mis. `branchIDs`, akun, cost center,
project di `/accounting/general-journal`). Format mana yang diterima:
`branchIDs=1&branchIDs=2`, `branchIDs[]=1&branchIDs[]=2`, atau `branchIDs=1,2`?

**1.2 [A] Arti `/common/status/mapping`.**
Status mana yang berlaku untuk dokumen mana? Secara khusus: untuk tiap dokumen di bawah,
status apa saja yang menerima **authorize**, **reject**, dan **delete**, dan status apa yang
berarti "menunggu approval":
Purchase Request, Purchase Order, Purchase Invoice, Simple Purchase, Goods Transfer Request,
Goods Delivery, Goods Receipt, Item Journal, Simple Transfer, Disbursement, Memorial Journal.
Apakah list dokumen-dokumen tersebut bisa difilter berdasarkan status?

**1.3 [C] Upload attachment — field `existing`.**
Upload attachment Goods Delivery, Item Journal, Simple Transfer, dan Disbursement
mendokumentasikan field `existing` (URL attachment lama yang dipertahankan).
- Format nilainya apa (URL penuh, path, atau ID)? Dikirim sebagai `existing[]`?
- Bila `existing` tidak dikirim, apakah attachment lama dihapus?
- Upload Goods Transfer Request tidak punya `existing`: apakah upload **menambah** atau
  **mengganti** attachment lama?

**1.4 [C] URL file export/attachment.**
Respons export dan attachment mengembalikan URL file dengan key dan host yang tidak konsisten
antar endpoint. Apakah ada format baku? (Catatan: untuk export kami akan membuat CSV sendiri di
gateway, jadi ini hanya untuk menampilkan attachment.)

---

## 2. Master Data

**2.1 [B] Product — pending vs temp.**
Apa beda produk "pending" (`GET /product/pending/list`) dengan produk "temp"
(`GET /product/temp`)? `PATCH /product/authorize` dan `/product/reject` berlaku untuk yang
mana? Siapa yang biasanya mengotorisasi?

**2.2 [C] Sub Category — filter category dan status.**
- Apakah `/product/sub-category` bisa difilter berdasarkan category? Row list tidak membawa
  `categoryID`.
- `PUT` sub-category tanpa `flagActive`: apakah status aktif direset?

**2.3 [C] Unit — `refTaxID`.**
Bila `PUT /units/{id}` dikirim tanpa `refTaxID`, apakah referensi pajak yang ada dihapus?

**2.4 [B] Pricelist — ID list vs detail.**
Row list pricelist aktif membawa `ID` ("pricelist detail row ID"), sedangkan detail dan
`PUT /pricelist/{pricelistID}` meminta `pricelistID` ("master pricelist ID"). Apakah nilainya
sama? Jika tidak, bagaimana mendapatkan `pricelistID` dari row list?
Juga: apakah `POST /pricelist` **selalu** menghasilkan pricelist temp (perlu authorize)?
*Sementara (2026-12-09, master sync Pricelist, `[ESB-075]`):* detail `GET /pricelist/{id}`
berisi satu `productDetailID`, jadi diasumsikan `ID` list = `pricelistID`. Sebelum setiap
`PUT` gateway membaca detail dengan id itu dan tidak mengirim apa pun bila supplier,
produk, atau currency-nya berbeda. Create master sync = temp + authorize otomatis.

**2.5 [B] Food Cost Calculator — `POST /food-cost-calculator`.**
Dokumentasi menyebutnya "Create a bill of materials". Apakah ini hanya kalkulasi (tidak
menyimpan apa pun) atau membuat/mengubah BOM? Mohon contoh request/response dan efek
sampingnya.

**2.6 [B] Chart of Account.**
- List `GET /accounting/coa` hanya akun aktif. Bagaimana membaca akun nonaktif? Apakah
  `/accounting/coa/index` untuk itu?
- Bagaimana menentukan parent akun? Field parent tidak ada di skema.
- Create: `coaNo` "ignored on create" — bagaimana nomor akun ditentukan?
- Detail tidak membawa `currencyID`: apakah update tanpa field ini mengubah currency?

**2.7 [B] Payment Method.**
- Apakah ada endpoint create/update payment method (Core atau OMS)?
- Endpoint list memakai HTTP Basic `backend_username:backend_password`. Mohon kredensial untuk
  staging dan production, serta host staging untuk family `pos`.
- Push Sales menolak nama yang tidak dikenal (staging, 2026-12-30: "Payment Method not found",
  "Visit Purpose not found"). Mohon daftar nama persis keduanya, dan apakah bisa dibuat lewat API.
*Sementara (ADR-046, keputusan owner):* nama ESB diisi manual di gateway per payment method dan
visit purpose; sales dengan nama yang belum diisi ditahan.

**2.8 [B] Supplier — create/update.**
- `greetingID` (PIC) wajib, tetapi tidak ada endpoint daftar greeting. Dari mana nilainya?
- `PATCH /supplier/{id}` tanpa `supplierBank[]`: apakah data rekening bank lama dihapus?
*Sementara (2026-12-09, master sync Supplier, `[ESB-076]`, keputusan owner):* greetingID
disalin apa adanya; update selalu mengirim semua rekening (sumber + yang hanya ada di
db2) dengan `bankID` baris db2 — diasumsikan `bankID` = ID baris; `paymentID` tidak
pernah disalin (create kosong, update memakai milik db2).
*Diganti 2026-12-14 (owner):* db_prod menolak create tanpa `paymentID` ("PaymentID data is
not found"). Create kini menyalin `paymentID` sumber bila 1 (cash) / 2 (credit), selain itu
blocked; payment ikut dibandingkan dan update mengirim milik sumber. Mohon konfirmasi vendor: `paymentID` supplier =
1 Cash / 2 Credit yang sama dengan customer & transaksi (bukan payment method POS)?

**2.9 [B] Customer — create/update** (2026-12-09, `[ESB-074]`).
- `greetingID` (PIC) wajib dan tidak ada endpoint daftar. *Sementara:* daftar dipegang
  owner di `ESB_CUSTOMER_GREETINGS`. Apakah ID greeting sama di semua company (master
  sync menyalinnya apa adanya)?
- `PUT /customer/{id}`: field opsional yang **tidak dikirim** — dikosongkan atau
  dipertahankan? Gateway tidak mengirim field kosong.
- Apakah wajib tepat satu PIC `flagDefault = 1`?
- `POST /customer`: bentuk `result` — `{customerID: n}` (asumsi) atau angka saja?

---

## 3. Inventory

**3.1 [B] Goods Delivery — create dari referensi.**
`GET /inventory/goods-delivery/create/{refNum}` lalu `POST /{refNum}`:
- Dokumen apa saja yang valid sebagai `refNum` (Goods Transfer Request? Sales Order?)?
- Cara mengisi batch/tanggal kedaluwarsa, aset, dan multi-address per baris?
- *Sementara (sinkronisasi transaksi, 2026-12-08):* hanya GD dengan `transType`
  "Transfer Request" yang dibawa. Kedaluwarsa, aset, dan multi-address di-block.

**3.2 [B] Goods Receipt — create dari referensi.**
`initialize` lalu `POST /{refNum}`: `refNum` yang valid (Purchase Order? Goods Delivery?
Product Sales Return?) dan cara mengisi kedaluwarsa serta aset. Apakah ada endpoint
attachment untuk Goods Receipt? Nilai `transType` apa yang dipakai GR dari Goods
Delivery? Apakah respons create membawa `goodsReceiptNum` (dokumentasi: "left empty on
create")? *Sementara (sinkronisasi transaksi, 2026-12-08):* GR dengan `transType`
selain "Purchase Order" dianggap penerimaan GD dan `refNum` dianggap nomor GD. GR tanpa
nomor di respons create menjadi `unconfirmed`.

**3.2a [B] Purchase Order — create (sinkronisasi transaksi, 2026-12-08).**
- Detail PO menulis `vat` sebagai "VAT flag" bertipe number, sedangkan create meminta
  0/1. Apakah detail berisi tarif (mis. 11) atau flag? Apakah ERP menghitung ulang
  `vatValue`/`dppValue` dari harga?
- Nama status PO setelah authorize (sebagian diterima, selesai, ditutup)? Yang
  terdokumentasi hanya 1 New, 2 Rejected, 3 Authorized.

**3.2b [B] Purchase Invoice — create (sinkronisasi transaksi, 2026-12-08).**
- Spec create menulis `vatTotal` "stored in column vatValue" dan `vatValue` "stored in
  column vat", sedangkan detail mengembalikan `vat` (boolean), `vatValue`, dan
  `vatTotal`. Field detail mana yang harus dikirim ke field create mana? Gateway saat
  ini menyalin nama ke nama.
- Apakah ERP menghitung ulang `referenceTotal`/`costTotal`/`invoiceTotal` dan PPN, atau
  menyimpan angka yang dikirim?
- Baris yang ditagih langsung dari PO (tanpa GR): apakah `refNum` berisi nomor PO?
  Gateway menganggap begitu bila `refNum` sama dengan `purchaseNumber`.
- Nama status PI (setelah authorize, dibayar sebagian/lunas, ditutup)? Tidak ada yang
  terdokumentasi; gateway menganggap `Authorized`/`Paid`/`Closed` sudah terotorisasi.
- Apa itu `unverifiedDetails` dan bagaimana mengirimnya pada create? Saat ini PI yang
  memilikinya di-block.

**3.2c [B] Simple Purchase — create (sinkronisasi transaksi, 2026-12-08).**
- Detail tidak mengembalikan `mode` (1 item, 2 biaya). Gateway memakai 1 bila ada baris,
  2 bila hanya biaya. Benar? Apakah mode 1 boleh membawa `simplePurchaseCosts` juga?
- Di detail, `vat` adalah "VAT amount" dan `vatValue` "VAT value". Apa bedanya, dan
  apakah ERP menghitung ulang dari `taxID`/`taxRate`?
- Nama status setelah authorize (dibayar, ditutup)? Hanya `Authorized` (3) yang terlihat.
- Tax tidak punya kode. Gateway mencocokkan lewat nama + tarif. Apakah ada kode/ID global
  yang sama antar company (mis. hasil `/tax/push`)?

**3.3 [C] Nomor dokumen di respons create.**
Dokumentasi create Goods Transfer Request dan Simple Transfer menulis respons sebagai "map
string". Key apa yang berisi nomor dokumen baru?

---

## 4. Finance & Accounting

**4.1 [C] Disbursement create.**
Dokumentasi menyebut "returns the new disbursementNum" tetapi contoh respons `{}`. Apakah
`result.disbursementNum` selalu dikirim?

**4.2 [B] Memorial Journal — `GET /access`.**
Apa nama parameter query untuk nomor jurnal? "Current user" di sini adalah user API gateway
(satu kredensial bersama). Apakah hasilnya tetap bermakna?

**4.3 [B] Memorial Journal — `form-upload` / `upload`.**
Dokumentasi menulis body sebagai JSON satu baris Excel, bukan file multipart. Mohon nama
field, apakah file dikirim sebagai multipart, dan arti `typeID` (debit/kredit?).

**4.4 [C] Memorial Journal — baris & gambar.**
- Apakah satu baris boleh berisi debit **dan** kredit sekaligus?
- `asset-images`: upload menambah atau mengganti gambar lama? Batas ukuran dan tipe file?

**4.5 [B] Cost center & project.**
Apakah ada endpoint list cost center dan project (untuk picker di Disbursement dan Memorial
Journal)?

---

## 5. POS (OMS)

**5.1 [B] Menu Extra.**
Dokumentasi `create-menu` / `update-menu` memuat `menuExtras[]` secara nested. Mohon
konfirmasi bahwa tidak ada endpoint terpisah untuk menu extra, dan bahwa extra yang tidak
dikirim saat `update-menu` akan dihapus.

**5.1a [B] Create / update menu (`create-menu`, `update-menu`).**
- `flagSeparatePrintPackage`, `flagSeparateTaxCalculation`, dan `checkerList` wajib di body,
  tetapi tidak ada di respons `get-menu`. Bagaimana membaca nilai saat ini sebelum update,
  agar update tidak menimpanya?
- `get-menu` mengembalikan `categoryDetail` (nama), sedangkan body meminta
  `menuCategoryDetailID`. Bagaimana mendapatkan ID-nya dari data menu?
- `salesAccount`, `cogsAccount`, `discountAccount` didokumentasikan sebagai "Account
  Description" (String(20)). Nilai apa yang valid, dan dari endpoint mana daftarnya?
- `updateCheckerAndStation: false` — apakah checker/station yang ada tetap dipertahankan?
- `menuPackages[]`, `menuIcons[]`, `menuTags[]`, `relatedMenus[]` yang tidak dikirim saat
  update: dihapus atau dipertahankan?

**5.2 [C] Menu Category — update.**
- Field yang tidak ada di respons list (alias ESB Order, image URL,
  `themeOptionCategoryOnPos`) dan karena itu tidak kami kirim saat update: apakah nilai lama
  dipertahankan?
- Category detail yang tidak dikirim saat update: dihapus?
- Apakah `get-menu-category` bisa difilter per ID?

**5.3 [B] Promotion.**
- Apakah ada endpoint update dan nonaktifkan promosi?
- Apa arti "ESO" (mis. "Discount (%) ESO")?
- Tipe data: boolean dikirim `"Yes"/"No"` atau `true/false`? `applyTo` label atau integer?
  `visitPurposeID` integer atau string?
- `GET /extv1/promotion` mengembalikan array tanpa envelope, dan 401 dengan `code: 0`. Apakah
  ini perilaku tetap?
- Apakah ada endpoint list untuk payment method ESB Order, visit purpose, employee group, dan
  BIN (saat ini diketik manual)?
- Visit purpose `[ESB-052]`: satu-satunya list (OMS `get-visit-purpose`) memakai Basic auth
  backend POS. Apakah ada versi ESB Core (bearer token)? Sementara itu, gateway menyimpan
  daftar visit purpose sendiri.

**Branch `[ESB-051]`.**
- `GET /branch/list`: bentuk baris `data[]` tidak didokumentasikan (contoh `result: null`).
  Mohon skema barisnya agar paging bisa dilakukan di ESB.
- `GET /branch?flagActive=0`: apakah sudah mengembalikan branch nonaktif, atau perlu
  `flagIncludeNotActive=1` juga?
- Apakah ada endpoint nama untuk `branchTypeID`, `brandID`, dan `timezoneID`?

## 6. Purchase — laporan PR Outstanding

Diamati di staging (2026-10-28), mohon dikonfirmasi:

**6.1 [B] `POST /purchase/request-monitoring`.**
- `sumQty` kami baca sebagai **sisa qty PR yang belum dibuatkan PO** (10 dari 11 item PR
  yang sebagian sudah di-PO: `sumQty = qty PR − qty PO`; satu-satunya selisih adalah PO
  gabungan beberapa PR). Benar?
- Respons memakai bentuk terpaginasi, tetapi `page`/`limit` diabaikan dan semua baris
  dikembalikan (`page: 0`, `limit: 0`, 1668 baris untuk 10 branch). Apakah ada batas jumlah
  baris?
- `requestProcessID`: 1 = "- ALL -", 2 = Purchase, 3 = Transfer. Apa arti "- ALL -" —
  item yang boleh diproses sebagai PO maupun transfer?

**6.2 [B] `GET /purchase/purchase-order`.**
- Status yang terlihat: 3 Authorized, 4 Receiving, 8 Finished, 25 Closed. Apakah ada status
  lain untuk PO yang sudah di-authorize?
- `purchaseRequestNums` berisi nomor PR dipisah koma. Untuk PO gabungan, apakah ada cara
  mengetahui baris PO berasal dari PR yang mana?
- `purchaseDetails[].detailQty` didokumentasikan sebagai "Qty already received", tetapi di
  staging (2026-11-19) nilainya selalu sama dengan `convertionQty`, baik sudah ada GR
  maupun belum. Apa arti sebenarnya? Gateway menghitung qty diterima dari baris GR.
- Apakah `requestQty` selalu dalam satuan PO? Terlihat satu baris `qty` 300,
  `requestQty` 9000.
- Qty diterima dihitung saat GR di-authorize (konfirmasi
  bisnis 2026-10-28).

## 7. Production — Simple Manufacturing

**7.1 [B] Nomor dokumen.** Contoh di dokumentasi adalah `SM202212310001 - 4` (dengan spasi
dan tanda hubung). Apakah nomor asli memang berbentuk seperti itu, atau hanya
`SM202212310001`?

**7.2 [B] Create dengan beberapa BOM.** `POST /production/simple-manufacturing/assembly`
(dan varian lainnya) menerima `simpleManufacturingDetails[]` (satu per BOM) tetapi hanya
mengembalikan satu `simpleManufacturingNum`, sedangkan detail dan update berisi satu BOM.
Apakah beberapa detail menghasilkan beberapa dokumen? Nomor mana yang dikembalikan? Gateway
saat ini selalu mengirim satu detail.

**7.3 [B] Tipe BOM.** List BOM (`GET /product/bom`) memakai `bomTypeID` dengan contoh `3`,
sedangkan simple manufacturing memakai 1 = Assembly, 2 = Disassembly. Apakah nilainya sama?
BOM tipe mana yang boleh dipakai untuk assembly / disassembly?

**7.4 [B] Varian costing.** Endpoint `-actual` hanya tersedia bila setting material usage =
Actual Costing. Adakah endpoint untuk membaca setting itu, agar form tidak perlu menebak?

**7.5 [B] Template upload.** Adakah endpoint untuk mengunduh template Excel
`/production/simple-manufacturing/upload`?

## 8. Sales — Simple Sales

**8.1 [B] Total dan pajak.** `POST/PUT /sales/simple-product-sales` menandai `total`,
`vatTotal`, `vatValue` dan `taxRate` per baris sebagai opsional. Gateway hanya mengirim
`taxID` (ERP yang menghitung). Apakah ERP menghitung total baris, PPN, dan total dokumen
sendiri bila field itu tidak dikirim? Bila tidak, rumus apa yang harus dipakai (diskon
sebelum/sesudah pajak, pembulatan)?

**8.2 [B] Status yang boleh dihapus.** `DELETE /sales/simple-product-sales/{num}` tidak
menyebut status. Apakah dokumen Authorized boleh dihapus? Rejected?

**8.3 [B] Update menghapus field?** `PUT` "replaces the header and items". Bila
`customerBranchID` / `salesRepID` tidak dikirim, apakah nilainya dikosongkan? Bila
`simpleProductSalesVat` tidak dikirim, apakah data fasilitas PPN terhapus? (Gateway
mengirim balik data PPN milik dokumen.)

**8.4 [B] Payment ID.** `paymentID` hanya didokumentasikan "Allowed values: 1, 2". Kami
memakai arti dari master customer (1 = cash, 2 = credit). Benar?

**8.5 [B] Template upload.** Adakah endpoint untuk mengunduh template Excel
`/sales/simple-product-sales/upload`?

---

## 9. Finance — Receipt & Intercash

Ditambahkan 4 Desember 2026, dari dokumen OpenAPI ESB Core. Belum dicoba di staging.

**9.1 [B] Receipt — status.** Filter list `/receipt` mendokumentasikan 1 New, 2 Rejected,
3 Authorized, 38 Waiting For Approval, 53 Approved. Status mana yang menerima
`authorize`, `reject`, `PUT` (edit), dan `DELETE`? Apa beda Approved (53) dengan
Authorized (3)?

**9.2 [C] Receipt — detail tanpa nama status / branch.** `GET /receipt/{num}` hanya
mengirim `statusID` dan `branchID` (list mengirim `statusName` dan `branchName`). Apakah
bisa ditambahkan? Sementara gateway memakai tabel status di atas dan lookup branch.

**9.3 [B] Receipt — update.** `PUT /receipt/{num}`: baris tidak punya ID, jadi kami anggap
semua baris diganti. Bila `additionalInfo` / `reference` / `customerID` tidak dikirim,
apakah nilainya dikosongkan?

**9.4 [C] Receipt — amount baris.** `receiptDetail[].amount` tidak ditandai wajib. Apakah
baris tanpa amount, amount 0, atau amount negatif diterima?

**9.5 [B] Receipt — attachment.** `POST /receipt/{num}/attachment`: format field
`existing` (satu field per URL, atau daftar JSON?). Apakah upload tanpa `existing`
mengganti semua lampiran lama? Tidak ada operasi hapus lampiran.

**9.6 [B] Receipt — template import.** Adakah endpoint untuk mengunduh template Excel
`POST /receipt/import`?

**9.7 [B] Intercash — status.** Filter list hanya mendokumentasikan 1 New dan 3 Authorized.
Status apa yang diberikan `reject`? Status mana yang menerima `PUT` dan `DELETE`?

**9.8 [B] Intercash — biaya lain dan mata uang.** `amount` dalam mata uang sumber? Apakah
`otherExpenses` mengurangi jumlah yang diterima tujuan atau ditambahkan ke sumber? Apakah
`otherExpensesCoaNo` wajib bila `otherExpenses` > 0? Bagaimana `destinationTotal` dihitung
dari `amount`, `sourceRate`, `destinationRate`?

**9.9 [C] Intercash — akun.** Apakah `sourceCoaNo` / `destinationCoaNo` harus akun kas/bank
(`/accounting/coa/cash-bank`) milik branch tersebut? Apakah akun sumber boleh sama dengan
akun tujuan?

**9.10 [B] Intercash — attachment.** `PATCH /intercash/{num}/attachment`: `existing`
didokumentasikan sebagai "file IDs", tetapi detail hanya mengirim `imageUrls`. ID apa yang
dimaksud?

---

Terima kasih. Kontak teknis: Budi Priyo Utomo.

## Pricelist creates refused as "invalid JSON syntax" (2026-12-14, production)

`POST /customer-pricelist` and `POST /pricelist` on production (`services.esb.co.id/core`)
answer HTTP 400, `EC03100003`, `"invalid JSON syntax please check your payload"`,
`errors: null`, for bodies that match the vendor OpenAPI schema field for field:

```json
{"customerID":1,"currencyID":1,"priceDate":"2026-10-01","expireDate":"2026-12-07","formDetail":[{"productDetailID":1129,"price":19000}]}
{"supplierID":74,"currencyID":1,"priceDate":"2026-10-01","expireDate":"2026-12-31","branchIDs":[],"pricelistDetails":[{"productDetailID":386,"price":50000}]}
```

Sent by `EsbClient` as JSON, like the supplier and customer writes. Ruled out: a whole price
as `19000.0` (refused the same as `19000`).

**Answered for `POST /pricelist` (2026-12-15).** The ESB Core web app's own request:

```json
{"priceDate":"2026-12-15","expireDate":"2026-12-15T00:00:00Z","supplierID":1,"currencyID":1,"pricelistDetails":[{"productDetailID":1077,"price":1000}],"branchIDs":[1]}
```

`expireDate` is RFC3339 (a Go `time.Time`), `priceDate` a bare date, although the spec
documents both as `YYYY-MM-DD`. The gateway sends `expireDate` as `YYYY-MM-DDT00:00:00Z`
on both creates (`Concerns\WritesEsbDates`). `priceDate` stays `YYYY-MM-DD` on
`POST /pricelist`: sent as RFC3339 it was refused with a field error, "PricelistRequest.
PriceDate: priceDate does not implement 'YYYY-MM-DD' date format" (2026-12-15) — which
also shows the body now decodes, so the RFC3339 `expireDate` is accepted.

Still open:
- `POST /customer-pricelist`: still refused (2026-12-15) with `expireDate` as RFC3339 and
  `priceDate` bare. The gateway now sends **both** dates as RFC3339 — a guess, not seen.
  Confirm with a real create, or capture the web app's request.
- The updates (`PUT /pricelist/{id}`, `PATCH /customer-pricelist/{id}`) still send a
  bare-date `expireDate`. Change them only if production refuses them the same way.
