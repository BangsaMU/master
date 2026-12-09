<?php

namespace Bangsamu\Master\Contracts;

use Illuminate\Http\Request;

/**
 * Penentu lingkup stamp untuk api/getcurrentuser bawaan paket: dari request viewer (token, file_name) dan user,
 * stamp lingkup mana yang ditawarkan di toolbar. Didaftarkan lewat AnnotationConfig.stamps.SCOPE_RESOLVER.
 */
interface AnnotationStampScopeResolver
{
    /**
     * @return array{0: string, 1: string}|null [scope, scope_key], null = tidak ada stamp untuk dokumen ini
     */
    public function resolve(Request $request, ?object $user): ?array;
}
