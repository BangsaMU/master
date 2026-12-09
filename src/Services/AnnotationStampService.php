<?php

namespace Bangsamu\Master\Services;

use Bangsamu\Master\Contracts\AnnotationStampScopeResolver;
use Bangsamu\Master\Models\AnnotationStamp;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Stamp gambar per lingkup (mis. per proyek) untuk tool Stamp viewer annotation, seperti stamp proyek DMS lama.
 *
 * - Gambar disimpan di disk app pemasang (AnnotationConfig.stamps.DISK), tidak dibagi lintas app. Yang dipakai bersama
 *   hanya kode ini dan endpoint gambarnya (route annotation.stamp.image).
 * - Gambar sebuah stamp tidak pernah diganti: anotasi Stamp yang sudah dibubuhkan menyimpan URL gambar (berisi id),
 *   jadi mengganti gambar akan mengubah dokumen yang sudah ditandai. Untuk gambar baru, tambah stamp baru dan
 *   nonaktifkan yang lama; stamp nonaktif tidak ditawarkan di toolbar tetapi gambarnya tetap bisa dimuat.
 * - URL gambar bertanda tangan tanpa kedaluwarsa (relatif, jadi tetap sah bila server annotation memanggil app lewat
 *   host lain), sama dengan URL tanda tangan/paraf yang tersimpan di anotasi.
 */
class AnnotationStampService
{
    /** Format yang bisa digambar viewer dan semua mesin ekspor PDF server annotation. */
    public const MIME_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    /** Parameter tampilan yang mungkin ditambahkan server annotation ke URL gambar, di luar tanda tangan URL. */
    public const DISPLAY_QUERY = ['reSize', 'currentTime', 'position'];

    public function enabled(): bool
    {
        return filter_var(config('AnnotationConfig.stamps.ENABLED', false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Stamp satu lingkup, urut seperti di toolbar.
     *
     * @return Collection<int, AnnotationStamp>
     */
    public function forScope(string $scope, string $scopeKey, bool $activeOnly = true): Collection
    {
        return AnnotationStamp::query()
            ->forScope($scope, $scopeKey)
            ->when($activeOnly, fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Daftar stamp aktif untuk field `stamps` respons api/getcurrentuser (dibaca server annotation).
     *
     * @return list<array{id: int, label: string, url: string, width: int|null, height: int|null}>
     */
    public function toolbar(string $scope, string $scopeKey): array
    {
        return $this->forScope($scope, $scopeKey)
            ->map(fn (AnnotationStamp $stamp): array => [
                'id' => $stamp->id,
                'label' => $stamp->label,
                'url' => $this->url($stamp),
                'width' => $stamp->width,
                'height' => $stamp->height,
            ])
            ->values()
            ->all();
    }

    /**
     * Field `stamps` untuk api/getcurrentuser bawaan paket. null = field tidak dikirim (fitur mati atau app tidak
     * memasang AnnotationStampScopeResolver); user tanpa izin membubuhkan anotasi mendapat daftar kosong.
     *
     * @return list<array{id: int, label: string, url: string, width: int|null, height: int|null}>|null
     */
    public function forViewer(Request $request, ?object $user, bool $permission): ?array
    {
        $resolverClass = config('AnnotationConfig.stamps.SCOPE_RESOLVER');
        if (! $this->enabled() || ! is_string($resolverClass) || $resolverClass === '') {
            return null;
        }
        if (! $permission) {
            return [];
        }

        $resolver = app($resolverClass);
        if (! $resolver instanceof AnnotationStampScopeResolver) {
            throw new InvalidArgumentException("{$resolverClass} harus mengimplementasikan ".AnnotationStampScopeResolver::class.'.');
        }
        $scope = $resolver->resolve($request, $user);

        return $scope === null ? [] : $this->toolbar($scope[0], $scope[1]);
    }

    /**
     * Simpan stamp baru dari file upload atau path file lokal. Dengan $source (asal impor), stamp yang sudah pernah
     * diimpor dari sumber yang sama dikembalikan apa adanya, jadi impor ulang tidak membuat duplikat.
     *
     * @throws InvalidArgumentException isi tidak valid (bukan PNG/JPEG, terlalu besar, label/lingkup kosong)
     */
    public function store(string $scope, string $scopeKey, string $label, UploadedFile|string $file, ?int $createdBy = null, ?string $source = null): AnnotationStamp
    {
        [$scope, $scopeKey] = $this->validScope($scope, $scopeKey);
        $label = $this->validLabel($label);

        if ($source !== null) {
            $existing = AnnotationStamp::query()->forScope($scope, $scopeKey)->where('source', $source)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $bytes = is_string($path) && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('File gambar stamp tidak bisa dibaca.');
        }

        $maxKb = (int) config('AnnotationConfig.stamps.MAX_KB', 2048);
        if (strlen($bytes) > $maxKb * 1024) {
            throw new InvalidArgumentException("Ukuran gambar stamp maksimal {$maxKb} KB.");
        }

        $mimeType = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $size = @getimagesizefromstring($bytes);
        if (! isset(self::MIME_EXTENSIONS[$mimeType]) || $size === false) {
            throw new InvalidArgumentException('Gambar stamp harus PNG atau JPEG.');
        }

        $disk = (string) config('AnnotationConfig.stamps.DISK', 'local');
        $directory = trim((string) config('AnnotationConfig.stamps.DIRECTORY', 'annotation-stamps'), '/');
        $storedPath = $directory.'/'.$scope.'/'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $scopeKey).'/'.Str::uuid().'.'.self::MIME_EXTENSIONS[$mimeType];
        if (! Storage::disk($disk)->put($storedPath, $bytes)) {
            throw new InvalidArgumentException('Gambar stamp gagal disimpan.');
        }

        return AnnotationStamp::query()->create([
            'scope' => $scope,
            'scope_key' => $scopeKey,
            'label' => $label,
            'disk' => $disk,
            'path' => $storedPath,
            'mime_type' => $mimeType,
            'width' => $size[0],
            'height' => $size[1],
            'source' => $source,
            'is_active' => true,
            'sort_order' => (int) AnnotationStamp::query()->forScope($scope, $scopeKey)->max('sort_order') + 1,
            'created_by' => $createdBy,
        ]);
    }

    /**
     * Ganti nama stamp di toolbar (gambar tidak berubah, lihat keterangan kelas).
     */
    public function rename(AnnotationStamp $stamp, string $label): AnnotationStamp
    {
        $stamp->update(['label' => $this->validLabel($label)]);

        return $stamp;
    }

    /**
     * Tampilkan/sembunyikan stamp di toolbar. Gambar stamp nonaktif tetap bisa dimuat anotasi yang sudah ada.
     */
    public function setActive(AnnotationStamp $stamp, bool $active): AnnotationStamp
    {
        $stamp->update(['is_active' => $active]);

        return $stamp;
    }

    /**
     * URL gambar stamp untuk server annotation (disimpan sebagai isi anotasi Stamp).
     */
    public function url(AnnotationStamp $stamp): string
    {
        $path = URL::signedRoute('annotation.stamp.image', ['stamp' => $stamp->id], null, false);
        $base = (string) config('AnnotationConfig.stamps.BASE_URL');

        return rtrim($base !== '' ? $base : url('/'), '/').$path;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function validScope(string $scope, string $scopeKey): array
    {
        $scope = trim($scope);
        $scopeKey = trim($scopeKey);
        if (preg_match('/^[a-z0-9_-]{1,50}$/', $scope) !== 1 || $scopeKey === '' || mb_strlen($scopeKey) > 100) {
            throw new InvalidArgumentException('Lingkup stamp tidak valid.');
        }

        return [$scope, $scopeKey];
    }

    private function validLabel(string $label): string
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 150) {
            throw new InvalidArgumentException('Nama stamp wajib diisi, maksimal 150 karakter.');
        }

        return $label;
    }
}
