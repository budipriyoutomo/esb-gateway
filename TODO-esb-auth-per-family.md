# TODO — Credential ESB per Family (ADR-039)

Rencana kerja agar gateway mengirim credential yang benar untuk setiap host ESB:
`core` memakai access token hasil login, `fnb_backend` memakai static token dari PIC,
dan `pos` memakai Basic auth backend. Keputusan, alasan, dan tabel dari vendor ada di
**ADR-039** (`DECISIONS.md`). Baca juga `AGENT.md`, `docs/project-state.md`,
`docs/05-api-integration.md` (Authentication), dan `TODO-modules.md` §0 sebelum
mengambil item apa pun.

Status: `[ ]` belum, `[~]` sedang dikerjakan, `[x]` selesai, `[!]` terblokir (butuh
jawaban ESB/bisnis).

---

## 0. Aturan main

### 0.1 Berlaku dari `TODO-modules.md`

- Alur TDD per slice: **test gagal dulu**, jalankan dan pastikan merah karena alasan yang
  benar, baru implementasi sampai hijau, lalu refactor.
- Klasifikasi respons ESB hanya dari field `code`.
- Checks sebelum fase dianggap selesai: `php artisan test`, `pint --test`,
  `phpstan analyse`, `tsc --noEmit`, `vp check`, `npm run build`.
- Commit dilakukan user per fase. Setelah fase selesai, update `docs/project-state.md`
  dan centang item di file ini.

### 0.2 Khusus fitur ini

- **Perilaku hari ini tidak boleh berubah saat deploy.** Semua family non-Core
  berstatus `inherit` sampai operator mengubahnya. Setiap fase wajib punya test regresi
  "`fnb_backend` tanpa credential sendiri tetap mengirim token Core".
- **Hanya satu sesi login per credential** (ADR-009). `login` hanya boleh di row
  `esb.auth.family`. Cache key `esb:token:{env}` dan `esb:token:{name}:{env}` tidak
  berubah.
- **Koneksi bernama tidak pernah fallback** ke `default`, `.env`, atau
  `config/esb.php` (ADR-035). Untuk koneksi bernama, `inherit` berarti row `core` milik
  koneksi itu sendiri.
- Static token, username/password Basic, dan header `Authorization` **tidak pernah**
  masuk log, audit row, pesan exception, atau props Inertia.
- Credential `static_token`/`basic` yang ditolak **tidak di-retry dan tidak memicu
  login**.

---

## Fase 0 — Konfirmasi (tanpa kode, tidak memblokir Fase 1–5)

Fase 1–5 bisa dikerjakan sekarang karena default-nya `inherit`. Fase 6 butuh jawaban
ini.

- [!] Static token `fnb_backend` dari PIC project, untuk staging dan production.
- [!] Apakah `fnb_backend` menerima access token login Core (`[ESB-011]`, ADR-022 Open).
  Kalau ya, `inherit` boleh tetap dipakai.
- [!] Backend username/password untuk `pos`: satu per company atau per cabang?
- [!] Base URL `pos` untuk staging INT (masih TBD di `docs/05-api-integration.md`).

---

## Fase 1 — Model credential per family (resolver + config + migrasi data)

Tujuan: `EsbConnectionResolver::auth(EsbFamily $family)` mengembalikan credential yang
efektif untuk family itu. Belum ada request yang berubah.

**Test dulu** (`tests/Unit/Integrations/ESB/EsbAuthMechanismTest.php`,
`tests/Feature/Integrations/ESB/EsbCredentialResolutionTest.php`):

- [x] Enum `EsbAuthMechanism`: `login`, `static_token`, `basic`, `inherit`;
      `tryFrom` untuk nilai lama (`static_token`, `login`) tetap jalan.
- [x] `default`, row `core` = `login` → `auth(Core)` mengembalikan username/password row.
- [x] `default`, tanpa row `fnb_backend` → `auth(FnbBackend)` = credential `core`
      (**regresi**).
- [x] `default`, row `fnb_backend` = `inherit` → credential `core`.
- [x] `default`, row `fnb_backend` = `static_token` berisi token → token itu, bukan
      punya `core`.
- [x] `default`, row `pos` = `basic` → username/password row `pos`.
- [x] `default`, tanpa row `fnb_backend`, tapi `ESB_AUTH_FNB_BACKEND_MECHANISM=static_token`
      dan `ESB_AUTH_FNB_BACKEND_STATIC_TOKEN` diisi → dari config. Row tetap menang atas
      config, per field (ADR-018).
- [x] Koneksi bernama `db2`, row `fnb_backend` = `inherit` → credential row `core`
      **milik `db2`**, tidak pernah milik `default` atau config.
- [x] Koneksi bernama tanpa row `core` → `EsbConfigurationException` (tidak berubah).
- [x] Row non-auth-family dengan `login` → `EsbConfigurationException` dengan pesan
      yang menyebut ADR-009 (tidak diam-diam login dua kali).
- [x] Migrasi data: row lama `fnb_backend`/`pos`/`voucher` (`static_token`/`login`)
      menjadi `inherit`, dan `credentials`-nya dikosongkan. Row `core` tidak disentuh.
      Test migrasi `up()` pada data seed.

**Implementasi:**

- [x] `app/Integrations/ESB/Auth/EsbAuthMechanism.php` (enum).
- [x] `config/esb.php`: `auth.families.{fnb_backend,pos,voucher}` dari env
      `ESB_AUTH_{FAMILY}_*`, lalu `.env.example`.
- [x] `EsbConnectionResolver::auth(?EsbFamily $family = null)`. Tanpa argumen berarti
      auth family, jadi `TokenManager` tidak berubah. Hasilnya punya key `family`: family
      pemilik credential (`core` kalau diwarisi). `authFamily()` jadi publik.
- [x] Migrasi data `..._set_non_auth_family_esb_connections_to_inherit.php`.

---

**Ikut dikerjakan di Fase 1** (dipindah dari Fase 4). Setelah migrasi, row non-Core
bernilai `inherit`, dan form lama menolak nilai itu (422), sehingga row tidak bisa diedit:

- [x] `UpdateEsbConnectionRequest`: mekanisme per family lewat
      `EsbAuthMechanism::valuesFor()`. `login` ditolak di non-Core, `inherit` ditolak di
      Core, `basic` wajib username/password (write-only seperti `login`).
- [x] `SaveEsbConnection::mergeCredentials`: `basic` menyimpan username/password,
      `inherit` tidak menyimpan apa pun.
- [x] `EsbConnectionInspector`: row non-Core yang belum ada default ke `inherit` (dulu
      `static_token`). Prop baru `authMechanisms`.
- [x] UI form: opsi select dari `authMechanisms`, plus catatan untuk `inherit`.

Checks 2026-12-21: `php artisan test` 2627 test, 1 gagal karena `ViteException` (build
berjalan bersamaan; dijalankan ulang sendiri lulus 19/19). `pint --test`,
`phpstan analyse`, `tsc --noEmit`, `vp check`, `npm run build`, dan vitest pages
(280 test) lulus.

## Fase 2 — `TokenManager` memasang credential per family

Tujuan: satu titik yang mengubah credential menjadi header, per family.

**Test dulu** (`tests/Feature/Integrations/ESB/TokenManagerTest.php`, tambah):

- [x] `authorize($req, Core)` dengan `login` → `Authorization: Bearer {access}`. Satu
      login, di-cache di `esb:token:{env}` (key **tidak berubah**, regresi).
- [x] `authorize($req, FnbBackend)` dengan `inherit` → token Core yang sama. Tidak ada
      login kedua (assert `Http::assertSentCount`).
- [x] `authorize($req, FnbBackend)` dengan `static_token` → `Bearer {static}`. Tidak
      ada panggilan `/auth/login`.
- [x] `authorize($req, Pos)` dengan `basic` → `Basic base64(user:pass)`. Tidak ada login.
- [x] `static_token` kosong → `EsbConfigurationException` yang menyebut family dan
      tempat memperbaikinya (env untuk `default`, nama koneksi untuk yang bernama).
- [x] `basic` tanpa username atau password → `EsbConfigurationException`.
- [x] `forget(FnbBackend)` dengan `inherit` → cache sesi Core dihapus.
      `forget(FnbBackend)` dengan `static_token` → cache sesi Core **tetap ada**.
- [x] Pesan exception tidak pernah memuat token, username, atau password.

**Implementasi:**

- [x] `TokenManager::authorize(PendingRequest $request, EsbFamily $family): PendingRequest`.
- [x] `TokenManager::forget(EsbFamily $family)`.
- [x] `token()` lama dipertahankan sebagai token auth family (Core) sampai Fase 3
      memindahkan semua pemanggil, lalu dihapus di Fase 3. `forget()` tanpa argumen
      tetap membuang sesi Core.
- [x] Pesan error menyebut family dan nama env per family (`ESB_AUTH_{FAMILY}_*`; Core
      tetap `ESB_STATIC_TOKEN`/`ESB_USERNAME`/`ESB_PASSWORD`), atau nama koneksi untuk
      koneksi bernama. `TokenManager::authFamily()` sekarang memakai
      `EsbConnectionResolver::authFamily()`.

---

Checks 2026-12-21: `TokenManagerTest` 22 test (+10, ditulis merah dulu), `pint --test`,
`phpstan analyse` lulus. Frontend tidak berubah.

## Fase 3 — `EsbClient` memakai credential family yang dipanggil

**Test dulu** (`tests/Feature/Integrations/ESB/EsbClientTest.php`,
`SalesDataClientTest.php`, `NamedEsbConnectionTest.php`):

- [x] GET ke `Core` → header Bearer login.
- [x] GET ke `FnbBackend`, row `inherit` → header Bearer login yang sama (**regresi**
      untuk `MasterMenuClient`, `MenuCategoryClient`, `PromotionClient`,
      `SalesDataClient`, `LookupClient`).
- [x] GET ke `FnbBackend`, row `static_token` → Bearer static. `Core` di request yang
      sama tetap memakai login.
- [x] POST ke `Pos`, row `basic` → header Basic.
- [x] `FnbBackend` dengan `static_token` dijawab `EC03100001`/HTTP 401 →
      `EsbAuthenticationException`, **tanpa retry, tanpa `/auth/login`**, dan sesi Core
      di cache tidak dihapus.
- [x] `FnbBackend` dengan `inherit` dijawab `EC03100001` → sesi Core dilupakan, sama
      seperti hari ini (**regresi**).
- [x] `integration_logs` untuk ketiga mekanisme tidak memuat `Authorization`, token, atau
      password (cari string credential di semua kolom).
- [x] Koneksi bernama: `EsbAdapters::for('db2')` + `fnb_backend` `static_token` →
      token milik `db2`.

**Implementasi:**

- [x] `EsbClient::dispatch()`: ganti `Http::withToken($this->tokenManager->token())`
      dengan `$this->tokenManager->authorize(Http::acceptJson(), $family)`.
- [x] Penanganan 401: `forget($family)`. Retry dengan sesi baru hanya kalau mekanisme
      efektifnya `login`/`inherit`.
- [x] ~~Hapus `TokenManager::token()` dan `auth()` tanpa argumen.~~ **Tidak dihapus.**
      Keduanya sekarang berarti auth family (sesi login Core). `token()` adalah API sesi
      ADR-009 yang dipakai 17 test lock/refresh. Tidak ada lagi kode app yang memanggil
      `token()`; semua request lewat `authorize()`. Probe dan `EsbConnectionScope` tidak
      perlu diubah karena lewat `EsbClient`.
- [x] `TokenManager::forget()` mengembalikan `bool`: apakah credential-nya sesi login,
      sehingga retry ada gunanya.
- [x] **Perubahan perilaku:** Core dengan `static_token` yang ditolak `EC03100001` tidak
      lagi di-retry sekali (dulu 2 request, sekarang 1). Test
      `a_persistent_authentication_failure_gives_up` dipindah ke `login`, dan
      `a_rejected_static_token_is_not_retried` ditambahkan.

---

Checks 2026-12-21: `EsbClientTest` +8 dan `NamedEsbConnectionTest` +1, ditulis merah
dulu. Test ESB/koneksi lulus 501/501. `pint --test` dan `phpstan` lulus.

## Fase 4 — Layar & form koneksi ESB

**Test dulu** (`tests/Feature/EsbConnections/EsbConnectionManagementTest.php`,
`NamedEsbConnectionManagementTest.php`):

- [x] Row `core`: `auth_mechanism` hanya menerima `login` dan `static_token`. *(Fase 1)*
- [x] Row non-Core: menerima `inherit`, `static_token`, `basic`. `login` ditolak 422
      *(Fase 1)*, dengan pesan yang menjelaskan alasannya (satu sesi per akun). `inherit`
      di Core juga mendapat pesan sendiri.
- [x] `basic` tanpa username/password tersimpan → 422. Edit berikutnya dengan field
      kosong mempertahankan nilai tersimpan (write-only, sama seperti `login`). *(Fase 1)*
- [x] Ganti `static_token` → `inherit` menghapus token tersimpan dari `credentials`. *(Fase 1)*
- [x] Ganti `basic` → `static_token` menghapus username/password tersimpan.
- [x] Props Inertia hanya berisi `authMechanism` dan flag `hasCredential`, tidak pernah
      nilai credential.
- [x] Audit row `esb-connection.updated` mencatat mekanisme lama → baru, tanpa nilai
      credential, dan menyebut nama koneksi.
- [x] Probe `fnb_backend` dengan `static_token` memakai token itu.

**Implementasi:**

- [x] `UpdateEsbConnectionRequest`: rule mekanisme per family, dan aturan `required`
      untuk `basic`. *(Fase 1)*
- [x] `SaveEsbConnection::mergeCredentials`: `basic` menyimpan `username`/`password`,
      `inherit` menyimpan kosong. *(Fase 1)*
- [x] `EsbConnectionInspector`: default `inherit` dan `authMechanisms` *(Fase 1)*. Prop
      `effectiveAuth {mechanism, inherited, error}`. Kolom Credential di tabel
      menampilkan "Same as core: …", atau "Unusable credential setting" dengan alasannya
      di tooltip.
- [x] UI (`resources/js`): pilihan mekanisme per family *(Fase 1)*, teks bantuan per
      family (`FAMILY_AUTH_HINT`), dan label "Backend username/password" untuk `basic`.

---

**Ditemukan dan diperbaiki di Fase 4:**
- [x] `SaveEsbConnection`/`RevertEsbConnection` dulu membuang sesi Core setiap kali
      credential row **mana pun** berubah. Sekarang hanya kalau row-nya auth family
      (Core), dan juga kalau `auth_mechanism`-nya berubah. Mengganti token FnB tidak lagi
      memaksa login Core (ADR-009).
- [x] Audit `esb-connection.updated` mencatat `auth_mechanism: {from, to}`.

Checks 2026-12-21: test koneksi dan ESB lulus 198/198 (+7 test baru, dan 1 test diubah
untuk memeriksa isi pesan). `pint --test`, `phpstan`, `tsc --noEmit`, `vp check`,
`npm run build`, dan vitest pages (280) lulus. Suite lengkap: lihat
`docs/project-state.md`.

## Fase 5 — Production readiness

**Test dulu** (`tests/Feature/Hardening/ProductionReadinessTest.php`):

- [x] `core` dengan `static_token` → dilaporkan (vendor: Core hanya menerima token login).
- [x] Family dengan `static_token`/`basic` tanpa credential → dilaporkan, per koneksi.
- [x] Family non-auth dengan `login` (data lama yang lolos) → dilaporkan.
- [x] `inherit` dengan `core` yang lengkap → lolos (**regresi**: deployment hari ini
      tetap hijau).

**Implementasi:**

- [x] `CheckProductionReadinessCommand`: cek per `(connection, family)` di environment
      yang dikonfigurasi.

---

**Ikut dikerjakan di Fase 5:**
- [x] Peringatan lama "pakai login? minta static API key" dihapus, karena bertentangan
      dengan vendor (Core hanya menerima token login). Komentar di `TokenManager`,
      `config/esb.php`, `.env.example`, `docs/05`, dan ADR-009 Open disesuaikan.
- [x] **Regresi dari Fase 3 diperbaiki.** `GeneralLedgerTest::a_failed_read_is_retried_as_a_read`
      gagal (502) di suite lengkap. Vendor juga memakai `EC03100001` untuk "Internal
      Server Error". Read dengan credential yang tidak bisa diperbarui sekarang tetap
      di-retry kalau `EC03100001` datang dengan HTTP 5xx. `EC03100001` dengan 401/200 tidak
      di-retry, dan write tidak pernah di-retry. +2 test di `EsbClientTest`.

Catatan: core default yang berasal dari env tetap diperiksa `checkEsbCredentials()`.
Pemeriksaan baru hanya menambahkan peringatan "static token di Core" untuk core itu.
`ProductionReadinessTest` +8.

Checks 2026-12-21: suite lengkap `php artisan test` 2663 test, 0 gagal. `pint --test`
dan `phpstan` lulus.

## Fase 6 — Verifikasi staging & dokumen (butuh jawaban Fase 0)

- [ ] Staging: set static token `fnb_backend` lewat layar koneksi. Probe hijau. Lookup
      menu, menu category, dan promotion berhasil. Push sales staging berhasil.
- [ ] Staging: kembalikan ke `inherit` dan catat apakah `fnb_backend` menerima token
      Core (menjawab `[ESB-011]`).
- [ ] `docs/05-api-integration.md`: tabel credential per family di bagian Authentication,
      plus `[ESB-AUTH-002]` (refresh sudah jelas).
- [ ] `docs/06-authentication-authorization.md`, `docs/10-security.md`: jenis secret baru
      (Basic backend credential).
- [ ] ADR-022 Open dan ADR-039 Open: tutup item yang sudah terjawab.
- [ ] `docs/project-state.md`: update handoff.
