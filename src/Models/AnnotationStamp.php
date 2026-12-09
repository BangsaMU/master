<?php

namespace Bangsamu\Master\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Stamp gambar viewer annotation milik satu lingkup (scope + scope_key, mis. "project" + "21332"). Tersimpan di
 * database dan disk app pemasang; lihat AnnotationStampService.
 *
 * @property int $id
 * @property string $scope
 * @property string $scope_key
 * @property string $label
 * @property string $disk
 * @property string $path
 * @property string $mime_type
 * @property int|null $width
 * @property int|null $height
 * @property string|null $source
 * @property bool $is_active
 * @property int $sort_order
 * @property int|null $created_by
 */
class AnnotationStamp extends Model
{
    protected $table = 'annotation_stamps';

    protected $guarded = ['id'];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'created_by' => 'integer',
    ];

    public function scopeForScope(Builder $query, string $scope, string $scopeKey): Builder
    {
        return $query->where('scope', $scope)->where('scope_key', $scopeKey);
    }
}
