<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * يضبط app.tenant_id على اتصال التطبيق؛ سياسات RLS تعتمد عليه، وغيابه يعني صفر صفوف.
 * وبعد المصادقة يضبط نطاق المستخدم (الدور والفرع) فتقيده قاعدة البيانات نفسها.
 */
final class Tenancy
{
    private static ?string $id = null;

    /** @var array{0:string,1:string,2:string} role, branch_id, user_id */
    private static array $scope = ['', '', ''];

    public static function id(): ?string
    {
        return self::$id;
    }

    /** يغيّر المنشأة ويمسح نطاق المستخدم السابق دائمًا. */
    public static function set(?string $id): void
    {
        self::apply($id, ['', '', '']);
    }

    public static function actAs(User $user): void
    {
        $branch = $user->branchScope();
        self::apply(self::$id, [$user->role, $branch === null ? '' : (string) $branch, (string) $user->id]);
    }

    /** مهمة خلفية في سياق منشأة: بلا نطاق مستخدم، ثم يعود السياق السابق كما كان. */
    public static function run(string $id, Closure $fn): mixed
    {
        [$previous, $scope] = [self::$id, self::$scope];
        self::set($id);
        try {
            return $fn();
        } finally {
            self::apply($previous, $scope);
        }
    }

    /** عدّ الحدود على مستوى المنشأة كلها (الباقة) دون كشف صفوف للمستخدم المقيد. */
    public static function unscoped(Closure $fn): mixed
    {
        return self::$id === null ? $fn() : self::run(self::$id, $fn);
    }

    /** @param array{0:string,1:string,2:string} $scope */
    private static function apply(?string $id, array $scope): void
    {
        DB::statement("select set_config('app.tenant_id', ?, false), set_config('app.role', ?, false),
            set_config('app.branch_id', ?, false), set_config('app.user_id', ?, false)", [$id ?? '', ...$scope]);
        self::$id = $id;
        self::$scope = $scope;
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
