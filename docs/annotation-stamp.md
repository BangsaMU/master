# Stamp Gambar per Lingkup untuk Viewer Annotation (sejak v3.28.0 / v2.5.0, opt-in)

Tool **Stamp** di viewer annotation (meindo-annotation) menawarkan gambar stamp milik satu lingkup, misalnya
stamp per proyek seperti "Approved", "Approved with Comments", atau logo klien. Ini pengganti stamp proyek DMS
lama (`ts_projects.project_stamp`).

- **Gambar disimpan di app masing-masing** (disk app, tabel `annotation_stamps` di database app). Tidak ada
  penyimpanan lintas app; yang dipakai bersama hanya kode paket ini dan bentuk endpoint-nya.
- Server annotation hanya menerima **daftar stamp** lewat respons `api/getcurrentuser` (field `user.stamps`) dan
  **memuat gambar** lewat URL di daftar itu. Anotasi Stamp menyimpan URL tersebut sebagai isinya, sama dengan
  anotasi Signature/Paraf.
- Gambar stamp **tidak pernah diganti**. Dokumen yang sudah dibubuhi stamp harus tetap tampil sama. Untuk gambar
  baru, tambah stamp baru lalu nonaktifkan yang lama. Stamp nonaktif tidak muncul di toolbar, tetapi gambarnya tetap
  bisa dimuat anotasi lama.
- Hanya user yang boleh membubuhkan anotasi (`permission = true`) yang ditawari stamp.

## Aktivasi

1. `.env` app:

   | Env | Default | Keterangan |
   |---|---|---|
   | `ANNOTATION_STAMPS_ENABLED` | `false` | `true` = migration tabel `annotation_stamps` ikut `php artisan migrate` dan fitur aktif |
   | `ANNOTATION_STAMPS_DISK` | `local` | disk penyimpanan gambar (disk privat; gambar disajikan lewat endpoint bertanda tangan) |
   | `ANNOTATION_STAMPS_DIRECTORY` | `annotation-stamps` | folder di disk; gambar disimpan di `{folder}/{scope}/{scope_key}/{uuid}.png` |
   | `ANNOTATION_STAMPS_BASE_URL` | kosong (`url('/')`) | URL app yang bisa dijangkau server annotation, bila berbeda dari `APP_URL` |
   | `ANNOTATION_STAMPS_MAX_KB` | `2048` | ukuran file maksimal |

   Bila `config/AnnotationConfig.php` app punya key `stamps` sendiri, key itu menggantikan seluruh key `stamps`
   paket (merge config Laravel hanya satu tingkat), jadi tulis semua opsi yang dibutuhkan.
2. `php artisan migrate`.
3. Sediakan halaman kelola stamp di app (lihat "Mengelola stamp"). Paket tidak menyediakan UI karena hak akses
   kelola stamp berbeda per app.
4. Kirim daftar stamp ke viewer:
   - App yang memakai `api/getcurrentuser` bawaan paket: buat kelas yang mengimplementasikan
     `Bangsamu\Master\Contracts\AnnotationStampScopeResolver` (dari `file_name` / token / user menentukan
     `[scope, scope_key]`), lalu isi `AnnotationConfig.stamps.SCOPE_RESOLVER` dengan nama kelasnya.
   - App yang punya `getcurrentuser` sendiri: tambahkan
     `'stamps' => app(AnnotationStampService::class)->toolbar($scope, $scopeKey)` di objek `user` respons,
     hanya untuk user yang boleh membubuhkan anotasi.
5. Server annotation harus versi yang mengenal tipe anotasi `Stamp`. Server lama mengabaikan field `stamps`.

## Mengelola stamp (`Bangsamu\Master\Services\AnnotationStampService`)

| Method | Keterangan |
|---|---|
| `store($scope, $scopeKey, $label, $file, $createdBy = null, $source = null)` | simpan stamp baru dari `UploadedFile` atau path file lokal. Hanya PNG/JPEG (dicek dari isi file, bukan ekstensi). `$source` = asal impor; impor ulang dengan `$source` sama mengembalikan stamp yang sudah ada |
| `forScope($scope, $scopeKey, $activeOnly = true)` | daftar model stamp untuk halaman kelola |
| `rename($stamp, $label)` | ganti nama di toolbar |
| `setActive($stamp, $active)` | tampilkan/sembunyikan di toolbar |
| `toolbar($scope, $scopeKey)` | isi field `user.stamps`: `[{id, label, url, width, height}]` |
| `url($stamp)` | URL gambar untuk server annotation |

`store()` melempar `InvalidArgumentException` berisi pesan untuk user bila file atau isian tidak valid.

## Endpoint gambar

`GET api/annotation-stamp/{stamp}` (route `annotation.stamp.image`): URL bertanda tangan relatif tanpa kedaluwarsa,
tanpa session. Tanda tangan relatif membuat URL tetap sah bila server annotation memanggil app lewat host lain.
Parameter tampilan `reSize`, `currentTime`, `position` diabaikan saat cek tanda tangan. Tanda tangan salah = 403,
gambar tidak ada = 404. Respons memakai `Cache-Control: public, max-age=31536000, immutable` karena gambar tidak
pernah berubah.
