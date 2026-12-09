<?php

/*
|--------------------------------------------------------------------------
| Default "launch token" untuk viewer annotation
|--------------------------------------------------------------------------
| File ini di-merge ke config('AnnotationConfig') milik app. Sengaja HANYA
| berisi key 'launch' supaya key 'main' (URL, VALIDATE_SESSION, dst) milik app
| tidak tertimpa. Semua opsi opt-in: default = perilaku lama (token md5(email)).
*/

return [
    'launch' => [
        /* legacy = link viewer memakai md5(email) seperti sebelumnya, launch = link lewat route annotation.open + token terenkripsi */
        'TOKEN_MODE' => env('ANNOTATION_TOKEN_MODE', 'legacy'),
        /* hanya berlaku di mode launch: masih terima token lama (api_token / md5(email)) selama masa transisi */
        'ACCEPT_LEGACY_TOKEN' => env('ANNOTATION_ACCEPT_LEGACY_TOKEN', true),
        /* umur token launch dalam menit */
        'TOKEN_TTL' => env('ANNOTATION_TOKEN_TTL', 120),
        /* cek session id di token masih aktif di session store app (butuh SESSION_DRIVER server-side: redis, file, database) */
        'CHECK_SESSION' => env('ANNOTATION_TOKEN_CHECK_SESSION', true),
        /* getSignature / getParaf: URL gambar (berisi token launch) disimpan permanen di anotasi, jadi token asli
           tetap diterima setelah kedaluwarsa / session berakhir. false = cek sama ketatnya dengan getcurrentuser */
        'IMAGE_TOKEN_PERMANENT' => env('ANNOTATION_IMAGE_TOKEN_PERMANENT', true),
        /* host tambahan (dipisah koma) yang boleh dipakai di file_url / callback, selain host app sendiri */
        'ALLOWED_HOSTS' => env('ANNOTATION_ALLOWED_HOSTS', ''),
    ],

    /*
    | Stamp gambar per lingkup (mis. per proyek) untuk tool Stamp viewer annotation. Gambar disimpan di disk app ini
    | sendiri (tidak dibagi lintas app); yang dipakai bersama hanya kode endpoint-nya. Opt-in: tabel annotation_stamps
    | baru dibuat `php artisan migrate` bila ENABLED = true. Lihat docs/annotation-stamp.md.
    */
    'stamps' => [
        'ENABLED' => env('ANNOTATION_STAMPS_ENABLED', false),
        /* disk dan folder penyimpanan gambar stamp milik app */
        'DISK' => env('ANNOTATION_STAMPS_DISK', 'local'),
        'DIRECTORY' => env('ANNOTATION_STAMPS_DIRECTORY', 'annotation-stamps'),
        /* URL dasar app yang dijangkau server annotation untuk memuat gambar; kosong = url('/') */
        'BASE_URL' => env('ANNOTATION_STAMPS_BASE_URL'),
        /* ukuran file gambar maksimal (KB) */
        'MAX_KB' => env('ANNOTATION_STAMPS_MAX_KB', 2048),
        /* kelas Bangsamu\Master\Contracts\AnnotationStampScopeResolver untuk api/getcurrentuser bawaan paket;
           null = getcurrentuser paket tidak mengirim stamp (app yang punya getcurrentuser sendiri memanggil
           AnnotationStampService::toolbar()) */
        'SCOPE_RESOLVER' => null,
    ],
];
