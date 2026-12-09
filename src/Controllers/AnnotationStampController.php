<?php

namespace Bangsamu\Master\Controllers;

use Bangsamu\Master\Models\AnnotationStamp;
use Bangsamu\Master\Services\AnnotationStampService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gambar stamp untuk viewer dan ekspor PDF server annotation (URL dari AnnotationStampService::url()).
 */
class AnnotationStampController extends Controller
{
    public function image(Request $request, int $stamp): Response
    {
        abort_unless(URL::hasValidSignature($request, false, AnnotationStampService::DISPLAY_QUERY), 403, 'Tautan stamp tidak valid.');

        $model = AnnotationStamp::query()->find($stamp);
        abort_if($model === null || ! Storage::disk($model->disk)->exists($model->path), 404, 'Gambar stamp tidak ditemukan.');

        // gambar stamp tidak pernah diganti (lihat AnnotationStampService), jadi boleh disimpan lama di cache browser
        return Storage::disk($model->disk)->response($model->path, basename($model->path), [
            'Content-Type' => $model->mime_type,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
