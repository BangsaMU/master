# sso

Integrasikan CLAY dengan fitur Master data V 0.0.2

Update:
- add global api get tabel
- add global api get tabel with join 
- add replace id tag return field &set[id]=name
- bug fix sync tabel
- add tabel user dan priority sync.
- add master prject CRUD
- update master employe skema add blood_type

buat config baru di file laravel config/database.php

'db_master' => [
    'driver' => 'mysql',
    'url' => env('DATABASE_URL_MASTER'),
    'host' => env('DB_HOST_MASTER', '127.0.0.1'),
    'port' => env('DB_PORT_MASTER', '3306'),
    'database' => env('DB_DATABASE_MASTER', 'forge'),
    'username' => env('DB_USERNAME_MASTER', 'forge'),
    'password' => env('DB_PASSWORD_MASTER', ''),
    'unix_socket' => env('DB_SOCKET_MASTER', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => false,
    'engine' => null,
    'options' => extension_loaded('pdo_mysql') ? array_filter([
        PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
    ]) : [],
],


sesuaikan namanya dengan config di model

## Export Tabel & CRUD Generik (sejak v1.1.101, backport v2.4.10)

- `master/get{table}/export`: hanya tabel `MasterCrudConfig.EXPORT_TABLES` (nama tabel => daftar permission baca, salah
  satu cukup); tabel lain 404, user tanpa `is_admin` / permission itu 403. Kolom `password`, `remember_token`,
  `api_token` + `SELECT2_HIDDEN_COLUMNS` tidak ikut. App yang mengekspor tabel lain wajib menambahkannya; override di
  app mengganti seluruh daftar.
- `crud/{table}`: hanya tabel `MasterCrudConfig.CRUD_TABLES` dan hanya `is_admin`; default kosong = semua 404.
  Constructor `CrudTabelController` tidak lagi menjalankan query sebelum middleware `auth` (dulu injeksi SQL tanpa login).

## Route Perawatan `/optimize` dan `/composer` Wajib Admin (sejak v3.6.3, backport v2.4.12, v1.2.15, v1.1.102)

Sebelumnya kedua route hanya memakai middleware `web`. Cek login di dalam `/composer` hanya menutup halaman bantuan,
jadi **tamu** bisa menjalankan `?update=1`, `?install=1`, `?require=vendor/paket`, `?remove=vendor/paket`,
`?autoload=1`, dan `/optimize` (`?clear=1`). `composer require` paket buatan orang lain = kode orang itu berjalan di server.

- `/optimize` dan `/composer`: `web` + `auth` + `can:{ability}`. Ability dari `MASTER_MAINTENANCE_ABILITY`
  (config `MasterConfig.maintenance.ability`, default `is_admin`; Gate atau permission Spatie), mis. `is_root` di SPB.
  Tamu diarahkan ke login, user tanpa ability 403. Aplikasi yang belum punya permission itu: semua user 403 (aman).
- `mud-master` dan `master/mud-view` (halaman uji paket): wajib login.
- Skrip deploy tidak perlu route ini: `php artisan optimize:clear` dari CLI + reload php-fpm (opcache).

```dotenv
# ability untuk /optimize dan /composer (default is_admin)
MASTER_MAINTENANCE_ABILITY=is_admin
```

## Keamanan API Generik (sejak v2.4.5, backport v1.1.103)

Sebelumnya `api/get{tabel}byparams` dan `api/get*byparams` ada di grup `api` tanpa auth: tamu bisa membaca tabel apa
pun, termasuk `password` + `api_token` `master_user` (`set[field][]=password`), dan `POST api/sync-master` menimpa
tabel master lokal dari isi request tanpa token.

- **Select2 wajib login**: route `api/get*byparams` memakai `MasterCrudConfig.SELECT2_MIDDLEWARE` (default `web` + `auth`;
  tamu dapat 401 JSON / redirect login). Dropdown yang dipanggil lintas aplikasi (tanpa session) perlu diatur sendiri,
  mis. `['api']` = publik lagi, batas tabel/kolom di bawah tetap berlaku.
- **Kolom rahasia** (`TableAccessPolicy`): `password`, `remember_token`, `api_token` + `SELECT2_HIDDEN_COLUMNS` tidak
  pernah keluar, dan dipakai di parameter apa pun (`set`, `search`, `where`, `find_in_set`, `not_null`, `order`,
  `group`, `join`) langsung 403. `set[field]=*` = semua kolom kecuali kolom rahasia.
- **Tabel**: `sessions`, `*token*`, `password_reset*`, `jobs`, `failed_jobs`, `cache*`, `migrations`, `telescope_*`, dll.
  selalu ditolak (+ `SELECT2_DENY_TABLES`). `SELECT2_TABLES` (pola `Str::is`, mis. `['master_*', 'terms']`) membatasi
  tabel select2 dan tabel `join[...]`; kosong = semua tabel lain boleh. Disarankan diisi di app.
- Pemisah `set[text][<pemisah>]` sekarang dikutip PDO (dulu ditempel mentah ke SQL).
- `api/get-{tabel}/{id}` dan `api/getMaster-{tabel}/{id}`: token `md5("{id}:{SsoConfig.main.KEY}")` dicek `hash_equals`,
  `KEY` kosong selalu ditolak, kolom rahasia dibuang, tabel daftar tolak tidak bisa dibaca.
- `POST api/sync-master/{tabel}/{id}`: rows dari request hanya dipakai bila header `X-Master-Sync-Token` = `MASTER_SYNC_TOKEN`
  (config `MasterConfig.SYNC_TOKEN`). Tanpa token valid, webhook hanya menarik ulang baris `{id}` dari `db_master`
  (seperti `api/master-{tabel}/{id}`); tabel wajib di `MASTER_TABEL`, id wajib angka. App tanpa koneksi `db_master`
  wajib memasang token di app dan di pengirim webhook.

```dotenv
# token webhook POST api/sync-master (kosong = rows dari request diabaikan, baris ditarik dari db_master)
MASTER_SYNC_TOKEN=
```
