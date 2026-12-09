<?php

namespace Bangsamu\Master\Tests\Feature;

use App\Models\User;
use Bangsamu\Master\Contracts\AnnotationStampScopeResolver;
use Bangsamu\Master\Models\AnnotationStamp;
use Bangsamu\Master\Services\AnnotationStampService;
use Bangsamu\Master\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class AnnotationStampTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const MIGRATIONS = __DIR__.'/../../src/database/migrations-annotation-stamps';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        $app['config']->set('AnnotationConfig.stamps.ENABLED', true);
        $app['config']->set('AnnotationConfig.stamps.BASE_URL', 'http://172.18.0.1:8080');
    }

    protected function defineDatabaseMigrations()
    {
        parent::defineDatabaseMigrations();

        foreach (glob(self::MIGRATIONS.'/*.php') as $file) {
            (include $file)->up();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function stamps(): AnnotationStampService
    {
        return app(AnnotationStampService::class);
    }

    private function png(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stamp');
        file_put_contents($path, base64_decode(self::PNG));

        return $path;
    }

    /**
     * Path relatif URL gambar (tanpa BASE_URL) untuk dipanggil lewat test HTTP.
     */
    private function imagePath(AnnotationStamp $stamp): string
    {
        return substr($this->stamps()->url($stamp), strlen('http://172.18.0.1:8080'));
    }

    public function test_stamp_table_migration_is_loaded_only_when_enabled(): void
    {
        $this->assertContains(realpath(self::MIGRATIONS), array_map('realpath', app('migrator')->paths()));
    }

    public function test_stored_stamp_is_saved_on_the_app_disk_and_offered_with_a_signed_url(): void
    {
        $stamp = $this->stamps()->store('project', '21332', ' Approved with comments ', UploadedFile::fake()->createWithContent('awc.png', base64_decode(self::PNG)), 7);
        $this->stamps()->store('project', '99999', 'Proyek lain', $this->png());

        Storage::disk('local')->assertExists($stamp->path);
        $this->assertStringStartsWith('annotation-stamps/project/21332/', $stamp->path);
        $this->assertSame(['Approved with comments', 'image/png', 1, 1, 7], [$stamp->label, $stamp->mime_type, $stamp->width, $stamp->height, $stamp->created_by]);

        $toolbar = $this->stamps()->toolbar('project', '21332');
        $this->assertCount(1, $toolbar);
        $this->assertSame(['id' => $stamp->id, 'label' => 'Approved with comments', 'width' => 1, 'height' => 1], array_diff_key($toolbar[0], ['url' => true]));
        $this->assertStringStartsWith('http://172.18.0.1:8080/api/annotation-stamp/'.$stamp->id.'?signature=', $toolbar[0]['url']);
    }

    public function test_only_png_and_jpeg_images_within_the_size_limit_are_accepted(): void
    {
        $svg = tempnam(sys_get_temp_dir(), 'stamp');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $jpeg = tempnam(sys_get_temp_dir(), 'stamp');
        imagejpeg(imagecreatetruecolor(4, 3), $jpeg);

        $gif = tempnam(sys_get_temp_dir(), 'stamp');
        imagegif(imagecreatetruecolor(2, 2), $gif);

        foreach ([$svg, UploadedFile::fake()->createWithContent('stamp.png', (string) file_get_contents($gif))] as $file) {
            try {
                $this->stamps()->store('project', '21332', 'Ditolak', $file);
                $this->fail('Gambar tidak valid diterima.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('PNG atau JPEG', $e->getMessage());
            }
        }

        config(['AnnotationConfig.stamps.MAX_KB' => 0]);
        $this->expectExceptionMessage('maksimal 0 KB');
        try {
            $this->stamps()->store('project', '21332', 'Terlalu besar', $this->png());
        } finally {
            config(['AnnotationConfig.stamps.MAX_KB' => 2048]);
            $this->assertSame([4, 3, 'image/jpeg'], (fn (AnnotationStamp $s): array => [$s->width, $s->height, $s->mime_type])($this->stamps()->store('project', '21332', 'JPEG', $jpeg)));
            $this->assertSame(1, AnnotationStamp::query()->count());
        }
    }

    public function test_importing_the_same_source_again_returns_the_existing_stamp(): void
    {
        $first = $this->stamps()->store('project', '21332', 'AWC', $this->png(), source: 'dms-lama:awc2.png');
        $again = $this->stamps()->store('project', '21332', 'AWC baru', $this->png(), source: 'dms-lama:awc2.png');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, AnnotationStamp::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_image_endpoint_serves_the_signed_stamp_even_after_it_is_deactivated(): void
    {
        $stamp = $this->stamps()->store('project', '21332', 'AWC', $this->png());
        $path = $this->imagePath($stamp);

        $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($path.'&reSize=100')->assertOk();
        $this->get(str_replace('annotation-stamp/'.$stamp->id, 'annotation-stamp/'.($stamp->id + 1), $path))->assertForbidden();
        $this->get('/api/annotation-stamp/'.$stamp->id)->assertForbidden();

        $this->stamps()->setActive($stamp, false);
        $this->assertSame([], $this->stamps()->toolbar('project', '21332'));
        $this->get($path)->assertOk();

        Storage::disk('local')->delete($stamp->path);
        $this->get($path)->assertNotFound();
    }

    public function test_getcurrentuser_offers_the_resolved_scope_stamps_to_users_who_may_annotate(): void
    {
        $user = User::create(['name' => 'Budi', 'email' => 'budi@meindo.test']);
        $stamp = $this->stamps()->store('project', '21332', 'AWC', $this->png());
        $url = '/api/getcurrentuser?token='.md5($user->email).'&file_name=';

        $this->getJson($url.'X')->assertOk()->assertJsonMissingPath('user.stamps');

        config(['AnnotationConfig.stamps.SCOPE_RESOLVER' => FixedProjectStampResolver::class]);
        $this->getJson($url.'21332_DOC-001')
            ->assertOk()
            ->assertJsonPath('user.stamps.0.id', $stamp->id)
            ->assertJsonPath('user.stamps.0.url', $this->stamps()->url($stamp));
        $this->getJson($url.'tanpa-proyek')->assertOk()->assertJsonPath('user.stamps', []);

        // user yang tidak boleh membubuhkan anotasi (step routing tidak aktif) tidak ditawari stamp
        $request = Request::create($url.'21332_DOC-001');
        $this->assertSame([], $this->stamps()->forViewer($request, $user, false));
        $this->assertCount(1, $this->stamps()->forViewer($request, $user, true));
    }
}

/**
 * Resolver contoh: kode proyek = bagian file_name sebelum "_".
 */
class FixedProjectStampResolver implements AnnotationStampScopeResolver
{
    public function resolve(Request $request, ?object $user): ?array
    {
        $parts = explode('_', (string) $request->query('file_name'), 2);

        return count($parts) === 2 ? ['project', $parts[0]] : null;
    }
}
