<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Access;
use App\Services\Push;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublicController
{
    public function landing()
    {
        $published = (bool) Settings::get('pricing_published');

        return view('public.landing', [
            'plans' => $published ? Plan::where('is_active', true)->orderBy('sort')->get() : collect(),
            'trialDays' => Settings::get('trial_days'),
            'vat' => Settings::get('seller_vat_number') ? (Settings::get('prices_include_vat') ? 'الأسعار شاملة ضريبة القيمة المضافة 15%' : 'تضاف ضريبة القيمة المضافة 15%') : null,
        ]);
    }

    /** لون هوية المنشأة كملف CSS: سياسة CSP تمنع الأنماط المضمنة. */
    public function brand(string $color)
    {
        return response(":root{--brand:#{$color}}", 200, ['Content-Type' => 'text/css', 'Cache-Control' => 'public, max-age=86400']);
    }

    /** يحدد المنشأة من رمز عام ثم يضبط سياقها. */
    private function enter(string $function, string $value): Tenant
    {
        $id = Tenancy::lookup($function, $value);
        abort_unless($id !== null, 404);
        Tenancy::set($id);
        $tenant = Tenant::findOrFail($id);
        abort_if(in_array($tenant->status, ['suspended', 'pending'], true), 404);

        return $tenant;
    }

    /** @return array{0: Tenant, 1: Order, 2: Branch} */
    private function tracked(string $token): array
    {
        $hash = hash('sha256', $token);
        $tenant = $this->enter('hc_lookup_tracking', $hash);
        $order = Order::where('tracking_hash', $hash)->firstOrFail();
        // رابط التتبع مؤقت.
        abort_if($order->created_at->lt(now()->subDays(2)), 410, 'انتهت صلاحية رابط المتابعة.');

        return [$tenant, $order, Branch::findOrFail($order->branch_id)];
    }

    public function track(string $token)
    {
        [$tenant, $order, $branch] = $this->tracked($token);

        return view('customer.track', [
            'tenant' => $tenant, 'order' => $order, 'branch' => $branch, 'token' => $token,
            'vapid' => Push::configured() ? config('hader.vapid.public') : null,
            'rated' => DB::table('ratings')->where('order_id', $order->id)->exists(),
        ]);
    }

    public function trackStatus(string $token)
    {
        [, $order] = $this->tracked($token);

        return response()->json(['status' => $order->status, 'label' => STATUS_AR[$order->status], 'calls' => $order->call_count])
            ->header('Cache-Control', 'no-store');
    }

    public function manifest(string $token)
    {
        [$tenant, $order] = $this->tracked($token);

        return response()->json([
            'name' => "طلب {$order->number} — {$tenant->trade_name}", 'short_name' => "طلب {$order->number}",
            'start_url' => route('track', $token, false), 'scope' => '/', 'display' => 'standalone', 'lang' => 'ar', 'dir' => 'rtl',
            'background_color' => '#ffffff', 'theme_color' => $tenant->setting('brand_color', '#4A2F1F'),
            'icons' => [['src' => '/assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png']],
        ])->header('Content-Type', 'application/manifest+json');
    }

    public function subscribe(Request $request, string $token)
    {
        [, $order] = $this->tracked($token);
        $d = $request->validate([
            'endpoint' => ['required', 'string', 'max:800'],
            'keys.p256dh' => ['required', 'string', 'max:200'], 'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        abort_unless(Push::allowedEndpoint($d['endpoint']), 422, 'خدمة إشعارات غير معروفة.');
        abort_if(DB::table('push_subscriptions')->where('order_id', $order->id)->count() >= 5, 429);
        DB::table('push_subscriptions')->updateOrInsert(
            ['order_id' => $order->id, 'endpoint' => $d['endpoint']],
            ['tenant_id' => $order->tenant_id, 'public_key' => $d['keys']['p256dh'], 'auth_token' => $d['keys']['auth']],
        );

        return response()->json(['ok' => true]);
    }

    public function rate(Request $request, string $token)
    {
        [, $order] = $this->tracked($token);
        abort_unless(in_array($order->status, ['ready', 'called', 'delivered'], true), 422);
        $d = $request->validate(['stars' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:500']]);
        DB::table('ratings')->insertOrIgnore([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'branch_id' => $order->branch_id,
            'stars' => $d['stars'], 'comment' => $d['comment'] ?? null,
        ]);

        return redirect()->route('track', $token);
    }

    public function branch(string $token)
    {
        $tenant = $this->enter('hc_lookup_branch', $token);
        $branch = Branch::where('public_token', $token)->firstOrFail();

        return view('customer.branch', ['tenant' => $tenant, 'branch' => $branch, 'open' => Access::operational($tenant) && $tenant->setting('number_lookup', true)]);
    }

    public function find(Request $request, string $token)
    {
        $tenant = $this->enter('hc_lookup_branch', $token);
        abort_unless(Access::operational($tenant) && $tenant->setting('number_lookup', true), 404);
        $branch = Branch::where('public_token', $token)->firstOrFail();
        $request->validate(['number' => ['required', 'string', 'max:20']]);
        $order = Order::where('branch_id', $branch->id)->where('business_date', now()->toDateString())
            ->where('number', trim($request->input('number')))->whereNotIn('status', ['delivered', 'cancelled'])->first();
        if (! $order) {
            throw ValidationException::withMessages(['number' => 'لا يوجد طلب نشط بهذا الرقم.']);
        }

        return redirect()->route('track', $order->trackingToken());
    }

    private function screenBranch(string $token): array
    {
        $tenant = $this->enter('hc_lookup_screen', $token);
        abort_unless(Access::operational($tenant), 402, 'انتهى الاشتراك.');

        return [$tenant, Branch::where('screen_token', $token)->firstOrFail()];
    }

    public function screen(string $token)
    {
        [$tenant, $branch] = $this->screenBranch($token);

        return view('customer.screen', compact('tenant', 'branch', 'token'));
    }

    public function screenData(string $token)
    {
        [, $branch] = $this->screenBranch($token);
        $rows = Order::where('branch_id', $branch->id)->where('business_date', '>=', now()->subDay()->toDateString())
            ->whereIn('status', ['preparing', 'ready', 'called'])->where('updated_at', '>', now()->subHours(3))
            ->orderByDesc('last_called_at')->orderBy('id')->limit(60)->get(['number', 'status', 'call_count', 'last_called_at']);

        return response()->json([
            'called' => $rows->whereIn('status', ['called', 'ready'])->values()->map(fn ($o) => [
                'n' => $o->number, 'key' => $o->number.':'.$o->call_count, 'called' => $o->status === 'called']),
            'preparing' => $rows->where('status', 'preparing')->pluck('number')->values(),
        ])->header('Cache-Control', 'no-store');
    }
}
