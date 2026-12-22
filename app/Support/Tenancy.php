<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/** يضبط app.tenant_id على اتصال التطبيق؛ سياسات RLS تعتمد عليه، وغيابه يعني صفر صفوف. */
final class Tenancy
{
    private static ?string $id = null;

    public static function id(): ?string
    {
        return self::$id;
    }

    public static function set(?string $id): void
    {
        DB::statement("select set_config('app.tenant_id', ?, false)", [$id ?? '']);
        self::$id = $id;
    }

    public static function run(string $id, Closure $fn): mixed
    {
        $previous = self::$id;
        self::set($id);
        try {
            return $fn();
        } finally {
            self::set($previous);
        }
    }

    /** يحدد المنشأة عبر دالة SECURITY DEFINER ضيقة (hc_lookup_*). */
    public static function lookup(string $function, string $value): ?string
    {
        abort_unless(preg_match('/^hc_lookup_[a-z_]+$/', $function) === 1, 500);

        return DB::selectOne("select {$function}(?) as id", [$value])->id;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return array_column(DB::select('select hc_tenant_ids() as id'), 'id');
    }
}
