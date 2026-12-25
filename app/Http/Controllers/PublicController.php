<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Access;
use App\Services\Push;
use App\Services\QrSessions;
use App\Support\Experience;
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

        return [$tenant, $order, Branch::findOrFail($order->branch_id)];
    }

    /** رابط التتبع مؤقت. */
    private function linkExpired(Order $order): bool
    {
        return $order->created_at->lt(now()->subDays(2));
    }

    public function track(Request $request, string $token)
    {
        [$tenant, $order, $branch] = $this->tracked($token);
        // بعد انتهاء الرابط نعيد العميل لصفحة المنشأة، لا لصفحة خطأ (التطبيق المثبّت يفتح آخر رابط).
        if ($this->linkExpired($order)) {
            return redirect()->route('qr.home', $branch->public_token);
        }
        $request->session()->put("qr_order.{$branch->id}", $order->id);
        $finished = in_array($order->status, ['delivered', 'cancelled'], true);

        return view('customer.track', [
            'tenant' => $tenant, 'order' => $order, 'branch' => $branch, 'token' => $token,
            'vapid' => Push::configured() && Experience::get($tenant, 'push_enabled') && ! $finished ? config('hader.vapid.public') : null,
            'install' => Experience::get($tenant, 'pwa_install') && ! $finished,
            'thanks' => Experience::get($tenant, 'text_thanks'),
            'rated' => DB::table('ratings')->where('order_id', $order->id)->exists(),
        ]);
    }

    public function trackStatus(string $token)
    {
        [, $order] = $this->tracked($token);
        abort_if($this->linkExpired($order), 410);

        return response()->json(['status' => $order->status, 'label' => STATUS_AR[$order->status], 'calls' => $order->call_count])
            ->header('Cache-Control', 'no-store');
    }

    public function manifest(string $token)
    {
        $this->tracked($token);

        return $this->webManifest(route('track', $token, false));
    }

    public function branchManifest(string $token)
    {
        $this->branchPage($token);

        return $this->webManifest(route('qr.home', $token, false));
    }

    /** معرّف ثابت: تطبيق واحد باسم حاضر نداء مهما تغير رابط البداية. */
    private function webManifest(string $start)
    {
        $icon = fn (string $file, int $size, string $purpose = 'any') => [
            'src' => "/assets/{$file}.png", 'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => $purpose,
        ];

        return response()->json([
            'id' => '/?app=hader-call', 'name' => 'حاضر نداء', 'short_name' => 'حاضر',
            'start_url' => $start, 'scope' => '/', 'display' => 'standalone', 'lang' => 'ar', 'dir' => 'rtl',
            'background_color' => '#FAF5EC', 'theme_color' => '#2A1A12',
            'icons' => [$icon('icon-192', 192), $icon('icon-512', 512), $icon('icon-maskable-512', 512, 'maskable')],
        ])->header('Content-Type', 'application/manifest+json');
    }

    public function subscribe(Request $request, string $token)
    {
        [$tenant, $order] = $this->tracked($token);
        abort_if($this->linkExpired($order), 410);
        abort_unless(Experience::get($tenant, 'push_enabled'), 403, 'الإشعارات غير مفعلة لهذه المنشأة.');
        abort_if(in_array($order->status, ['delivered', 'cancelled'], true), 422, 'انتهى الطلب.');
        $d = $request->validate([
            'endpoint' => ['required', 'string', 'max:800'],
            'keys.p256dh' => ['required', 'string', 'max:200'], 'keys.auth' => ['required', 'string', 'max:100'],
        ]);
        abort_unless(Push::allowedEndpoint($d['endpoint']), 422, 'خدمة إشعارات غير معروفة.');
        $others = DB::table('push_subscriptions')->where('order_id', $order->id)->where('endpoint', '<>', $d['endpoint'])->count();
        abort_if($others >= 5, 429);
        DB::table('push_subscriptions')->updateOrInsert(
            ['order_id' => $order->id, 'endpoint' => $d['endpoint']],
            ['tenant_id' => $order->tenant_id, 'public_key' => $d['keys']['p256dh'], 'auth_token' => $d['keys']['auth']],
        );

        return response()->json(['ok' => true]);
    }

    public function rate(Request $request, string $token)
    {
        [, $order, $branch] = $this->tracked($token);
        abort_if($this->linkExpired($order), 410);
        abort_unless(in_array($order->status, ['ready', 'called', 'delivered'], true), 422);
        $d = $request->validate(['stars' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:500']]);
        DB::table('ratings')->insertOrIgnore([
            'tenant_id' => $order->tenant_id, 'order_id' => $order->id, 'branch_id' => $order->branch_id,
            'stars' => $d['stars'], 'comment' => $d['comment'] ?? null,
        ]);

        return $order->status === 'delivered'
            ? redirect()->route('qr.home', $branch->public_token)->with('ok', 'شكرًا لتقييمك 🌟')
            : redirect()->route('track', $token);
    }

    /** @return array{0: Tenant, 1: Branch} */
    private function branchPage(string $token): array
    {
        $tenant = $this->enter('hc_lookup_branch', $token);

        return [$tenant, Branch::where('public_token', $token)->firstOrFail()];
    }

    /** طلب هذا الجهاز الجاري في الفرع، إن وُجد. */
    private function remembered(Request $request, Branch $branch): ?Order
    {
        $id = $request->session()->get("qr_order.{$branch->id}");

        return $id ? Order::where('id', $id)->where('branch_id', $branch->id)->whereNotIn('status', ['delivered', 'cancelled'])
            ->where('created_at', '>', now()->subDays(2))->first() : null;
    }

    /** رابط رمز الستاند الثابت: إن كانت مهلة فاتورة مفتوحة ربطنا الجوال بها. */
    public function branch(Request $request, string $token, QrSessions $sessions)
    {
        [$tenant, $branch] = $this->branchPage($token);
        $smart = Access::operational($tenant) && Experience::get($tenant, 'qr_smart');
        $session = $smart ? $sessions->active($branch) : null;
        $mine = $smart ? $this->remembered($request, $branch) : null;

        return $this->branchView($tenant, $branch, [
            'claim' => $session?->public_id,
            // جهاز معه طلب جارٍ لا يربط غيره تلقائيًا (زر الرجوع أو إعادة التحميل).
            'auto' => $session && (! $mine || $mine->id === $session->order_id),
            'mine' => $mine, 'smart' => $smart,
        ]);
    }

    /** الصفحة الرئيسية للمنشأة: لا تربط أي طلب أبدًا، وإليها يعود العميل بعد الاستلام. */
    public function home(Request $request, string $token)
    {
        [$tenant, $branch] = $this->branchPage($token);
        $smart = Access::operational($tenant) && Experience::get($tenant, 'qr_smart');

        return $this->branchView($tenant, $branch, [
            'claim' => null, 'auto' => false, 'mine' => $smart ? $this->remembered($request, $branch) : null, 'smart' => $smart,
        ]);
    }

    private function branchView(Tenant $tenant, Branch $branch, array $data)
    {
        return response()->view('customer.branch', $data + [
            'tenant' => $tenant, 'branch' => $branch,
            'open' => Access::operational($tenant) && $tenant->setting('number_lookup', true),
            'install' => (bool) Experience::get($tenant, 'pwa_install'),
            'window' => (int) Experience::get($tenant, 'qr_window'),
        ])->header('Cache-Control', 'no-store');
    }

    public function claim(Request $request, string $token, QrSessions $sessions)
    {
        [$tenant, $branch] = $this->branchPage($token);
        abort_unless(Access::operational($tenant) && Experience::get($tenant, 'qr_smart'), 404);
        $id = (string) $request->input('session');
        $order = $sessions->claim($branch, $id);
        if (! $order) {
            // إعادة إرسال من الجهاز الذي ربط فعلًا.
            if ($request->session()->get('qr_claimed') === $id && $mine = $this->remembered($request, $branch)) {
                return redirect()->route('track', $mine->trackingToken(), 303);
            }

            return redirect()->route('qr.home', $token)->with('error',
                'تعذر الربط: انتهت مهلة المسح أو استُخدم الرمز. طلبك محفوظ وسيُنادى عليك كالمعتاد.');
        }
        $request->session()->put(["qr_order.{$branch->id}" => $order->id, 'qr_claimed' => $id]);

        return redirect()->route('track', $order->trackingToken(), 303);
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
