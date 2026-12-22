<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** إبطال فوري لكل جلسات موظف ورموز دخوله، على كل الأجهزة. */
final class Sessions
{
    /**
     * يرفع نسخة الجلسة (تُفحص في كل طلب مهما كان مخزن الجلسات)، ويبدّل رمز «تذكرني»،
     * ويحذف صفوف الجلسات. $keep يبقي جلسة صاحب التغيير نفسه.
     */
    public static function revoke(User $user, ?string $keep = null): void
    {
        DB::table('users')->where('id', $user->id)->update([
            'session_version' => DB::raw('session_version + 1'), 'remember_token' => Str::random(60),
        ]);
        $user->setRawAttributes((array) DB::table('users')->where('id', $user->id)->first(), true);

        DB::table(config('session.table'))->where('user_id', $user->id)
            ->when($keep, fn ($q) => $q->where('id', '<>', $keep))->delete();
    }
}
