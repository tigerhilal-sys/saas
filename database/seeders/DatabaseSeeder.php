<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * مسودة الباقات من دراسة السوق (docs/PRICING.md). لا تظهر للعملاء
 * إلى أن يعتمدها مالك المنصة بتفعيل «نشر الأسعار» من الإعدادات.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $db = DB::connection('platform');
        $plans = [
            ['basic', 'الأساسية', 'لفرع واحد', 5900, 52900, 1, 5, 0, false],
            ['pro', 'الاحترافية', 'للمطاعم النشطة وربط الكاشير', 12900, 129000, 3, 20, 200, true],
            ['enterprise', 'المؤسسية', 'للسلاسل متعددة الفروع', 39900, 399000, 10, 60, 1000, true],
        ];
        foreach ($plans as $i => [$code, $name, $desc, $m, $y, $branches, $staff, $sms, $pos]) {
            $db->table('plans')->insertOrIgnore([
                'code' => $code, 'name' => $name, 'description' => $desc, 'price_monthly' => $m, 'price_yearly' => $y,
                'max_branches' => $branches, 'max_staff' => $staff, 'sms_month' => $sms,
                'features' => json_encode(['pos' => $pos, 'reports_export' => true]), 'sort' => $i + 1,
            ]);
        }
    }
}
