<?php

// منشأة تجريبية لاختبار المتصفح المحلي (tests/e2e/experience.cjs). لا تعمل خارج البيئة المحلية.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->environment('local', 'testing')) {
    fwrite(STDERR, "local only\n");
    exit(1);
}

use App\Models\Branch;
use App\Models\PosConnection;
use App\Services\Registration;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$stamp = substr((string) hrtime(true), -7);
$password = 'E2e-'.Str::random(16).'1a';
$registration = app(Registration::class);
[$tenant, $user] = $registration->register([
    // التجربة المجانية مرة لكل اسم وجوال وبريد: نجعلها فريدة في كل تشغيل.
    'name' => "مقهى الواحة $stamp", 'trade_name' => 'مقهى الواحة '.substr($stamp, -3), 'owner_name' => 'مالك', 'email' => "cx$stamp@example.test",
    'phone' => '05'.str_pad((string) ($stamp % 100000000), 8, '0', STR_PAD_LEFT), 'password' => $password,
    'activity_type' => 'cafe', 'branch_name' => 'العليا', 'city' => 'الرياض',
]);
Tenancy::set($tenant->id);
DB::table('verification_codes')->where('user_id', $user->id)->update(['code_hash' => hmac('code:'.$user->id.':123456')]);
$registration->verify($user, '123456');
if (! App\Services\Access::operational(App\Models\Tenant::findOrFail($tenant->id))) {
    fwrite(STDERR, "no trial\n");
    exit(1);
}
$branch = Branch::firstOrFail();
$key = 'hc_'.Str::random(40);
PosConnection::create([
    'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'provider' => 'custom',
    'public_id' => (string) Str::uuid(), 'api_key_hash' => hash('sha256', $key),
]);

echo json_encode([
    'email' => "cx$stamp@example.test", 'password' => $password, 'key' => $key, 'tenant' => $tenant->id,
    'stand' => $branch->public_token, 'screen' => $branch->screen_token,
]);
