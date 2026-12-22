<?php

namespace App\Pos;

use App\Models\PosConnection;

/** مزود يدعم OAuth: صاحب المنشأة يوافق من حسابه لدى المزود دون أن يرى أحد كلمة مروره. */
interface OAuthConnector
{
    public function authorizeUrl(string $state, string $redirectUri): string;

    /** @return array{credentials: array<string,mixed>, settings: array<string,mixed>} */
    public function exchange(string $code, string $redirectUri): array;

    /** @return array<string,string> معرّف الموقع => اسمه */
    public function locations(PosConnection $c): array;

    /** إلغاء التفويض لدى المزود عند فصل الربط. */
    public function revoke(PosConnection $c): void;
}
