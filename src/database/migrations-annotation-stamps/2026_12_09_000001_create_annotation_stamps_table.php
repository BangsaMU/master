<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * annotation_stamps: stamp gambar per lingkup (mis. scope "project" + kode proyek) untuk tool Stamp viewer annotation.
 * Hanya dimuat bila AnnotationConfig.stamps.ENABLED = true (lihat MasterPackageServiceProvider). Gambar tidak pernah
 * diganti (anotasi yang sudah dibubuhkan memuat gambar lewat id), jadi tidak ada kolom versi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('annotation_stamps')) {
            return;
        }

        Schema::create('annotation_stamps', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 50);
            $table->string('scope_key', 100);
            $table->string('label', 150);
            $table->string('disk', 50);
            $table->string('path', 500);
            $table->string('mime_type', 100);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            // asal gambar bila hasil impor (mis. "dms-lama:awc2.png"), supaya impor ulang tidak membuat duplikat
            $table->string('source', 191)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['scope', 'scope_key', 'is_active'], 'annotation_stamps_scope_index');
            $table->unique(['scope', 'scope_key', 'source'], 'annotation_stamps_source_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annotation_stamps');
    }
};
