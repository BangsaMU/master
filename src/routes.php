<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/* halaman uji paket: hanya untuk user login (dulu terbuka dan menampilkan APP_CODE) */
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('mud-master', function () {
        // dd(config());
        $value = config('MasterConfig.main.APP_CODE');
        echo 'Hello from the master package!'.json_encode($value);
    });

    Route::prefix('master')->get('mud-view', function () {
        return view('master::mud');
    });
});

Route::middleware(['web', 'auth'])->prefix('redis')->name('redis.')->group(function () {
    Route::get('/inspector', [\Bangsamu\Master\Controllers\RedisInspectorController::class, 'index'])->name('inspector');
});

Route::middleware(['web', 'auth'])->prefix('support')->name('support.')->group(function () {
    Route::get('ticket-email', [\Bangsamu\Master\Controllers\SupportTicketController::class, 'ticketEmail'])
        ->name('ticket-email');
    Route::get('ticket-email/{id?}', [\Bangsamu\Master\Controllers\SupportTicketController::class, 'ticketEmailView'])
        ->name('ticket-email.view');
    Route::post('ticket-store', [\Bangsamu\Master\Controllers\SupportTicketController::class, 'ticketStore'])
        ->name('ticket-store');
});

// Master Sync & WebSocket Channel Auth Endpoints
Route::middleware(['web', 'auth'])->prefix('master-sync')->name('master.sync.')->group(function () {
    Route::post('sync', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'sync'])->name('sync');
    Route::post('sync-items', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'syncItems'])->name('items');
    Route::match(['get', 'post'], 'catch-up', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'catchUp'])->name('catch-up');
    Route::get('allowed-tables', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'allowedTables'])->name('allowed-tables');
    Route::post('channel-auth', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'channelAuth'])->name('channel-auth');
});

/* versi api dari master-sync/* di atas: sama-sama wajib login (dulu terbuka: tamu bisa memicu sync / soft delete
   baris master lokal). Listener browser memakai route master.sync.*; tidak ada pemanggil server-ke-server. */
Route::middleware(['web', 'auth'])->prefix('api/master-sync')->name('api.master.sync.')->group(function () {
    // nama per route (dulu keempatnya bernama 'api.master.sync.' sehingga tidak bisa dibedakan, mis. di activity log)
    Route::post('sync', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'sync'])->name('sync');
    Route::post('sync-items', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'syncItems'])->name('items');
    Route::match(['get', 'post'], 'catch-up', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'catchUp'])->name('catch-up');
    Route::get('allowed-tables', [\Bangsamu\Master\Controllers\MasterSyncController::class, 'allowedTables'])->name('allowed-tables');
});

/*
 * "Edit di Master Data" tanpa login ulang (Services\MasterLaunchToken). Nama route sengaja bukan master.* supaya tidak
 * ikut middleware izin tulis master di aplikasi.
 *  - klien: master-launch/go/{slug}/{id?} membuat token dan POST otomatis ke hub;
 *  - hub (MASTER_HUB=true): POST master-launch menerima token. Tanpa CSRF karena dikirim dari aplikasi lain; token
 *    bertanda tangan Ed25519, berlaku singkat, sekali pakai.
 */
Route::middleware(['web', 'auth'])->get('master-launch/go/{slug}/{id?}', [\Bangsamu\Master\Controllers\MasterLaunchController::class, 'go'])
    ->where('slug', '[a-z-]+')->name('master-launch.go');
Route::middleware(['web', 'throttle:30,1'])->post('master-launch', [\Bangsamu\Master\Controllers\MasterLaunchController::class, 'receive'])
    ->withoutMiddleware(array_values(array_filter([
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        'App\Http\Middleware\VerifyCsrfToken',
    ], 'class_exists')))
    ->name('master-launch.receive');
Route::middleware(['web', 'auth'])->get('master-launch/back', [\Bangsamu\Master\Controllers\MasterLaunchController::class, 'back'])
    ->name('master-launch.back');

Route::middleware(['web', 'auth'])->prefix('master')->name('master.')->group(function () {
    // Route::get('user', [\Bangsamu\Master\Controllers\UserController::class, 'index'])->name('user.index');

    // Import dengan preview (upload -> preview -> commit) untuk master yang terdaftar di MasterImportService::DEFINITIONS
    // where() regex, bukan whereIn(), supaya kompatibel Laravel 8
    // Route lama `{modul}/import` (nama route tetap, mis. master.item-code.import) juga masuk ke preview: dulu langsung
    // menyimpan lewat Imports\Master\*Import tanpa preview, activity log, maupun saklar MasterImportSettings (item code
    // membuat UoM/PCA/Category/Item Group otomatis). Hanya employee (tanpa definisi preview) yang tetap import langsung.
    $importEntities = implode('|', array_map('preg_quote', array_keys(\Bangsamu\Master\Services\Import\MasterImportService::DEFINITIONS)));
    Route::post('import/{entity}/preview', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])
        ->where('entity', $importEntities)->name('import.preview');
    Route::get('import/{entity}/preview/{token}', [\Bangsamu\Master\Controllers\MasterImportController::class, 'show'])
        ->where('entity', $importEntities)->whereUuid('token')->name('import.show');
    Route::post('import/{entity}/commit/{token}', [\Bangsamu\Master\Controllers\MasterImportController::class, 'commit'])
        ->where('entity', $importEntities)->whereUuid('token')->name('import.commit');

    Route::get('category/importtemplate', [\Bangsamu\Master\Controllers\CategoryController::class, 'importtemplate'])->name('category.importtemplate');
    Route::resource('category', \Bangsamu\Master\Controllers\CategoryController::class);
    Route::post('category/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'category')->name('category.import');

    Route::resource('company', \Bangsamu\Master\Controllers\CompanyController::class);
    Route::post('company/import', [\Bangsamu\Master\Controllers\CompanyController::class, 'import'])->name('company.import');
    Route::post('company/{id}/update-template-json', [\Bangsamu\Master\Controllers\CompanyController::class, 'updateTemplateJson'])->name('company.update_template_json');

    // Route::resource('company', \Bangsamu\Master\Controllers\CompanyController::class);
    Route::get('department/importtemplate', [\Bangsamu\Master\Controllers\DepartmentController::class, 'importtemplate'])->name('department.importtemplate');
    Route::resource('department', \Bangsamu\Master\Controllers\DepartmentController::class);
    Route::post('department/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'department')->name('department.import');

    Route::get('item-code/export', [\Bangsamu\Master\Controllers\ItemCodeController::class, 'export'])->name('item-code.export');
    Route::get('item-code/importtemplate', [\Bangsamu\Master\Controllers\ItemCodeController::class, 'importtemplate'])->name('item-code.importtemplate');
    Route::resource('item-code', \Bangsamu\Master\Controllers\ItemCodeController::class);
    Route::post('item-code/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'item-code')->name('item-code.import');

    Route::get('item-group/importtemplate', [\Bangsamu\Master\Controllers\ItemGroupController::class, 'importtemplate'])->name('item-group.importtemplate');
    Route::resource('item-group', \Bangsamu\Master\Controllers\ItemGroupController::class);
    Route::post('item-group/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'item-group')->name('item-group.import');

    Route::get('location/importtemplate', [\Bangsamu\Master\Controllers\LocationController::class, 'importtemplate'])->name('location.importtemplate');
    Route::resource('location', \Bangsamu\Master\Controllers\LocationController::class);
    Route::post('location/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'location')->name('location.import');

    Route::get('vendor/importtemplate', [\Bangsamu\Master\Controllers\VendorController::class, 'importtemplate'])->name('vendor.importtemplate');
    Route::resource('vendor', \Bangsamu\Master\Controllers\VendorController::class);
    Route::post('vendor/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'vendor')->name('vendor.import');

    Route::get('pca/importtemplate', [\Bangsamu\Master\Controllers\PcaController::class, 'importtemplate'])->name('pca.importtemplate');
    Route::resource('pca', \Bangsamu\Master\Controllers\PcaController::class);
    Route::post('pca/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'pca')->name('pca.import');

    Route::get('project/importtemplate', [\Bangsamu\Master\Controllers\ProjectController::class, 'importtemplate'])->name('project.importtemplate');
    Route::post('project/{id}/owner-detail', [\Bangsamu\Master\Controllers\ProjectController::class, 'createOwnerDetail'])->where('id', '[0-9]+')->name('project.owner-detail');
    // Pindah pemilik project (admin Master Data, hub): ProjectOwnerDetail::transferOwner
    Route::post('project/{id}/transfer-owner', [\Bangsamu\Master\Controllers\ProjectController::class, 'transferOwner'])->where('id', '[0-9]+')->name('project.transfer-owner');
    Route::resource('project', \Bangsamu\Master\Controllers\ProjectController::class);
    Route::post('project/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'project')->name('project.import');

    // Route::resource('project2', \Bangsamu\Master\Controllers\ProjectController2::class);
    // Route::post('project2/import', [\Bangsamu\Master\Controllers\ProjectController2::class, 'import'])->name('project2.import');

    Route::get('project-detail/importtemplate', [\Bangsamu\Master\Controllers\ProjectDetailController::class, 'importtemplate'])->name('project-detail.importtemplate');
    // baris yang company-nya terhapus / tidak ada di master: pindah ke company aktif (admin hub, pengecualian N2)
    Route::post('project-detail/{id}/move-company', [\Bangsamu\Master\Controllers\ProjectDetailController::class, 'moveCompany'])->where('id', '[0-9]+')->name('project-detail.move-company');
    Route::resource('project-detail', \Bangsamu\Master\Controllers\ProjectDetailController::class);
    Route::post('project-detail/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'project-detail')->name('project-detail.import');

    Route::get('uom/importtemplate', [\Bangsamu\Master\Controllers\UomController::class, 'importtemplate'])->name('uom.importtemplate');
    Route::resource('uom', \Bangsamu\Master\Controllers\UomController::class);
    Route::post('uom/import', [\Bangsamu\Master\Controllers\MasterImportController::class, 'preview'])->defaults('entity', 'uom')->name('uom.import');

    Route::resource('priority', \Bangsamu\Master\Controllers\PriorityController::class);

    // Route::resource('mcu', \Bangsamu\Master\Controllers\McuController::class);
    // Route::post('mcu/store-json', [\Bangsamu\Master\Controllers\McuController::class, 'storeJson'])->name('mcu.store.json');
    // Route::post('mcu/import', [\Bangsamu\Master\Controllers\McuController::class, 'import'])->name('mcu.import');

    Route::post('employee/extract-ktp', [\Bangsamu\Master\Controllers\EmployeeController::class, 'extractKtp'])->name('employee.extract_ktp');
    Route::resource('employee', \Bangsamu\Master\Controllers\EmployeeController::class);
    Route::post('employee/import', [\Bangsamu\Master\Controllers\EmployeeController::class, 'import'])->name('employee.import');

    // Pulihkan data terhapus (admin, baris bertanda Terhapus di daftar master; lihat MasterTrash)
    foreach (\Bangsamu\Master\Controllers\MasterRestoreController::MODULES as $restoreSlug) {
        Route::post($restoreSlug.'/{id}/restore', [\Bangsamu\Master\Controllers\MasterRestoreController::class, 'restore'])
            ->defaults('slug', $restoreSlug)->where('id', '[0-9]+')->name($restoreSlug.'.restore');
    }

    Route::get('get{table}/export', [\Bangsamu\Master\Controllers\ExportController::class, 'export'])->name('table.export');

    // belum test Route::resource('report', \Bangsamu\Master\Controllers\ReportController::class);

});

Route::middleware(['web', 'auth'])->prefix('crud')->name('crud.')->group(function () {
    // AURO CRUD Tabel
    Route::get('{table}', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'index'])
        ->name('index'); // List all

    Route::get('{table}/create', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'create'])
        ->name('create'); // Form create

    Route::post('{table}', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'store'])
        ->name('store'); // Handle form submission

    Route::get('{table}/{id}', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'show'])
        ->name('show'); // View a single row

    Route::get('{table}/{id}/edit', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'edit'])
        ->name('edit'); // Form edit

    Route::put('{table}/{id}', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'update'])
        ->name('update'); // Handle update submission

    Route::delete('{table}/{id}', [\Bangsamu\Master\Controllers\CrudTabelController::class, 'destroy'])
        ->name('destroy'); // Handle delete

});

Route::prefix('api')
    ->middleware(['api'])->group(function () {
        // Route::get('get-ip',  [Bangsamu\Master\Controllers\MasterCrulController::class, 'getIp'])
        //     ->name('get-ip');

        /* untuk webhook update dari master */
        Route::post('/sync-master/{tabel?}/{id?}', [\Bangsamu\Master\Controllers\MasterController::class, 'syncTabel'])
            ->name('sync-master');
        /* untuk manual get sync ke DB master */
        Route::get('/master-{tabel}/{id?}', [\Bangsamu\Master\Controllers\MasterController::class, 'tabel'])
            ->name('master-tabel');
        /* untuk get lokal DB */
        Route::get('/get-{tabel}/{id?}', [\Bangsamu\Master\Controllers\MasterController::class, 'getTabel'])
            ->name('get-tabel');
        /* untuk get Master DB */
        Route::get('/getMaster-{tabel}/{id?}', [\Bangsamu\Master\Controllers\MasterController::class, 'getMaster'])
            ->name('get-Mastertabel');

        /* user status sync from master-data UserStatusSyncService */
        Route::match(['get', 'post'], 'user/status', [\Bangsamu\Master\Controllers\UserController::class, 'syncStatus'])
            ->name('api.user.sync_status');
        Route::match(['get', 'post'], 'user/set-status', [\Bangsamu\Master\Controllers\UserController::class, 'syncStatus'])
            ->name('api.user.set_status');
        Route::match(['get', 'post'], 'setUser.php', [\Bangsamu\Master\Controllers\UserController::class, 'syncStatus'])
            ->name('api.user.set_user_legacy');
    });

/*
 * dropdown select2 / list data master: wajib login (dulu grup api tanpa auth, siapa saja bisa membaca tabel apa pun
 * termasuk password + api_token master_user). Middleware bisa diganti lewat MasterCrudConfig.SELECT2_MIDDLEWARE;
 * batas tabel/kolom (TableAccessPolicy) tetap berlaku.
 */
Route::prefix('api')
    ->middleware(config('MasterCrudConfig.SELECT2_MIDDLEWARE', ['web', 'auth']))->group(function () {
        /* list data master */
        Route::get('getitemcodebyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getItemCodeByParams'])
            ->name('getitemcodebyparams');
        Route::get('getuombyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getUomByParams'])
            ->name('getuombyparams');
        Route::get('getpcabyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getPcaByParams'])
            ->name('getpcabyparams');
        Route::get('getcategorybyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getCategoryByParams'])
            ->name('getcategorybyparams');
        Route::get('getitemgroupbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getItemGroupByParams'])
            ->name('getitemgroupbyparams');
        Route::get('getprojectbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getProjectByParams'])
            ->name('getprojectbyparams');
        Route::get('getdepartmentbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getDepartmentByParams'])
            ->name('getdepartmentbyparams');
        Route::get('getjobpositionbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getJobPositionByParams'])
            ->name('getjobpositionbyparams');
        Route::get('jobposition/getbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getJobPositionByParams'])
            ->name('jobposition.getbyparams');
        Route::get('getjobPositionlistbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getJobPositionListByParams'])
            ->name('getjobPositionlistbyparams');
        Route::get('jobpositionList/getbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getJobPositionListByParams'])
            ->name('jobpositionList.getbyparams');

        Route::get('getlocationbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getLocationByParams'])
            ->name('getlocationbyparams');
        Route::get('getemployeebyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getEmployeeByParams'])
            ->name('getemployeebyparams');
        Route::get('getbrandbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getBrandByParams'])
            ->name('getbrandbyparams');
        Route::get('getvendorbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getVendorByParams'])
            ->name('getvendorbyparams');
        Route::get('getappsbyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getAppsByParams'])
            ->name('getappsbyparams');
        Route::get('getcompanybyparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getCompanyByParams'])
            ->name('getcompanybyparams');

        /* global select2 dari tabel */
        Route::get('get{tabel}byparams', [\Bangsamu\Master\Controllers\ApiController::class, 'getTabelByParams'])
            ->name('get{tabel}byparams');
    });

/* local user resource: respons berisi email + api_token user, jadi wajib login (dulu di grup api tanpa auth) */
Route::prefix('api')->middleware(['web', 'auth'])->group(function () {
    Route::get('users', [\Bangsamu\Master\Controllers\UserController::class, 'index'])
        ->name('api.user.index');
    Route::get('users/{id}', [\Bangsamu\Master\Controllers\UserController::class, 'show'])
        ->name('api.user.show');
});

Route::match(['get', 'post'], 'setUser.php', [\Bangsamu\Master\Controllers\UserController::class, 'syncStatus'])
    ->name('user.set_user_root_legacy');

Route::prefix('api')->group(function () {
    /* annotation untuk paraf dan signature */
    Route::post('setAnnotationId', [\Bangsamu\Master\Controllers\ApiAnnotationController::class, 'setAnnotationId'])->name('setAnnotationId');
    Route::get('getcurrentuser', [\Bangsamu\Master\Controllers\ApiAnnotationController::class, 'getcurrentuser'])->name('getcurrentuser');
    Route::get('getSignature', [\Bangsamu\Master\Controllers\ApiAnnotationController::class, 'getSignature'])->name('getSignature');
    Route::get('getParaf', [\Bangsamu\Master\Controllers\ApiAnnotationController::class, 'getParaf'])->name('getParaf');
    /* gambar stamp per lingkup (URL bertanda tangan dari AnnotationStampService, lihat docs/annotation-stamp.md) */
    Route::get('annotation-stamp/{stamp}', [\Bangsamu\Master\Controllers\AnnotationStampController::class, 'image'])
        ->whereNumber('stamp')
        ->name('annotation.stamp.image');
});

Route::middleware(['web', 'auth'])->group(function () {
    // untuk kebutuhan app annotation get sesion
    Route::get('getcurrentuser', [\Bangsamu\Master\Controllers\ApiAnnotationController::class, 'getcurrentuser'])->middleware('auth')->name('getcurrentuser.async');
    // buka viewer annotation dengan token launch (lihat docs/annotation-launch-token.md)
    Route::get('annotation/open', [\Bangsamu\Master\Controllers\AnnotationLaunchController::class, 'open'])->name('annotation.open');
    Route::get('get-ip2', [Bangsamu\Master\Controllers\MasterController::class, 'getIp'])
        ->name('get-ip2');
});

Route::get('session-crul', [Bangsamu\Master\Controllers\MasterCrulController::class, 'masterCrul'])
    ->name('session-crul');

/* route perawatan: wajib login + ability MasterConfig.maintenance.ability (default is_admin). Dulu hanya `web`, dan cek
   login di closure /composer hanya menutup halaman bantuan: tamu bisa menjalankan ?update, ?require=vendor/paket,
   ?remove dan /optimize tanpa login. */
Route::middleware(['web', 'auth', 'can:'.(config('MasterConfig.maintenance.ability') ?: 'is_admin')])->group(function () {
    Route::get('/optimize', function (Request $request) {

        try {
            $exitCode = $request->clear ? Artisan::call('optimize:clear') : Artisan::call('optimize');
            $output = Artisan::output();
        } catch (\Throwable $e) {
            $exitCode = 1;
            $output = $e->getMessage();
        }

        if (function_exists('opcache_reset')) {
            $opcacheReset = @opcache_reset();
            $output .= "\nOpcache reset: ".($opcacheReset ? 'success' : 'failed');
        }

        if ($exitCode == 0) {
            return "<pre>Optimize successfully $output</pre>";
        } else {
            return "<pre>Optimize failed $output</pre>";
        }

        return "<pre>$output</pre>";

    });

    Route::get('/composer', function (Request $request) {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '-1');

        $composerBin = 'composer';
        if (is_executable('/usr/bin/composer')) {
            $composerBin = '/usr/bin/composer';
        } elseif (is_executable('/usr/local/bin/composer')) {
            $composerBin = '/usr/local/bin/composer';
        }

        $command = null;
        $action = null;

        if ($request->has('update')) {
            $action = 'update';
            $updateVal = $request->get('update');
            if ($updateVal === '1' || $updateVal === 'true' || empty($updateVal)) {
                $command = [$composerBin, 'update', '--no-interaction'];
            } else {
                $command = [$composerBin, 'update', $updateVal, '--no-interaction'];
            }
        } elseif ($request->has('install') || $request->has('instal')) {
            $action = 'install';
            $command = [$composerBin, 'install', '--no-interaction'];
        } elseif ($request->has('require')) {
            $action = 'require';
            $package = $request->get('require');
            $command = [$composerBin, 'require', $package, '--no-interaction'];
        } elseif ($request->has('remove')) {
            $action = 'remove';
            $package = $request->get('remove');
            $command = [$composerBin, 'remove', $package, '--no-interaction'];
        } elseif ($request->has('autoload') || $request->has('dump-autoload')) {
            $action = 'dump-autoload';
            $command = [$composerBin, 'dump-autoload', '--no-interaction'];
        }

        if (! $command) {
            if (! auth()->check()) {
                abort(404);
            }

            return "<pre>Composer Management Route\n\n".
                "Available parameters:\n".
                "  - ?update=1               : Run composer update\n".
                "  - ?update=vendor/package  : Run composer update for specific package\n".
                "  - ?install=1 / ?instal=1  : Run composer install\n".
                "  - ?require=vendor/package : Run composer require vendor/package\n".
                "  - ?remove=vendor/package  : Run composer remove vendor/package\n".
                "  - ?autoload=1             : Run composer dump-autoload\n".
                '</pre>';
        }

        $env = [
            'COMPOSER_HOME' => sys_get_temp_dir().'/.composer',
            'COMPOSER_MEMORY_LIMIT' => '-1',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => getenv('HOME') ?: sys_get_temp_dir(),
        ];

        try {
            $process = new \Symfony\Component\Process\Process(
                $command,
                base_path(),
                $env,
                null,
                600
            );

            $process->run();
            $output = $process->getOutput().$process->getErrorOutput();
            $exitCode = $process->getExitCode();
        } catch (\Throwable $e) {
            $output = $e->getMessage();
            $exitCode = 1;
        }

        $opcacheStatus = '';
        if (function_exists('opcache_reset')) {
            $opcacheReset = @opcache_reset();
            $opcacheStatus = "\nOpcache reset: ".($opcacheReset ? 'success' : 'failed');
        }

        $statusText = ($exitCode === 0) ? 'successfully' : 'failed';
        $cmdString = implode(' ', $command);

        return "<pre>Composer Command: {$cmdString}\nStatus: {$statusText} (Exit Code: {$exitCode}){$opcacheStatus}\n\n".
            htmlspecialchars($output, ENT_QUOTES, 'UTF-8').
            '</pre>';
    });
});

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/profile', [Bangsamu\Master\Controllers\ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [Bangsamu\Master\Controllers\ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [Bangsamu\Master\Controllers\ProfileController::class, 'destroy'])->name('profile.destroy');
});

// =======================================

Route::middleware(['web'])->group(function () {
    Route::get('/dynamic-logo.png', [\Bangsamu\Master\Controllers\DynamicAssetController::class, 'logo'])->name('dynamic.logo');
    Route::get('/dynamic-favicon.ico', [\Bangsamu\Master\Controllers\DynamicAssetController::class, 'favicon'])->name('dynamic.favicon');
});
