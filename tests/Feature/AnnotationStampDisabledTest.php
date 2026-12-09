<?php

namespace Bangsamu\Master\Tests\Feature;

use App\Models\User;
use Bangsamu\Master\Tests\TestCase;

/**
 * Fitur stamp mati (bawaan): tidak ada migration tabel stamp dan respons getcurrentuser tidak berubah.
 */
class AnnotationStampDisabledTest extends TestCase
{
    public function test_disabled_stamps_add_no_migration_and_no_getcurrentuser_field(): void
    {
        config(['AnnotationConfig.stamps.SCOPE_RESOLVER' => FixedProjectStampResolver::class]);
        $user = User::create(['name' => 'Budi', 'email' => 'budi@meindo.test']);

        $this->assertFalse((bool) config('AnnotationConfig.stamps.ENABLED'));
        $this->assertNotContains(
            realpath(__DIR__.'/../../src/database/migrations-annotation-stamps'),
            array_map('realpath', app('migrator')->paths())
        );
        $this->getJson('/api/getcurrentuser?token='.md5($user->email).'&file_name=21332_DOC-001')
            ->assertOk()
            ->assertJsonMissingPath('user.stamps');
    }
}
