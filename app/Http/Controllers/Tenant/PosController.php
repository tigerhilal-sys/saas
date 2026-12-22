<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Branch;
use App\Models\PosConnection;
use App\Pos\Connector;
use App\Pos\Hub;
use App\Pos\OAuthConnector;
use App\Pos\PosError;
use App\Pos\Providers;
use App\Pos\SafeUrl;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «أنظمة الكاشير» داخل المنشأة. المالك يربط ويختبر ويفصل؛ المدير يطّلع على حالة فرعه.
 * بيانات الاعتماد تُكتب ولا تُعاد إلى المتصفح أبدًا.
 */
class PosController extends TenantController
{
    public function index(Request $request)
    {
        $tenant = $this->tenant($request);
        $connectors = [];
        foreach (Hub::CONNECTORS as $key => $class) {
            $available = $class::AVAILABILITY === Connector::AVAILABILITY;
            $connectors[$key] = [
                'class' => $class,
                'available' => $available,
                'enabled' => $available && Providers::enabled($key),
                'in_plan' => Providers::inPlan($tenant, $key),
                'oauth' => Providers::oauthReady($key),
            ];
        }
        $connections = $this->scoped($request, PosConnection::orderBy('id'))->get();

        return view('app.pos', [
            'connectors' => $connectors,
            'connections' => $connections,
            'branches' => $this->branchesFor($request),
            'events' => DB::table('pos_events')->whereIn('connection_id', $connections->pluck('id'))->orderByDesc('id')->limit(20)->get(),
            'logs' => $this->scoped($request, DB::table('pos_connection_logs'))->orderByDesc('id')->limit(30)->get(),
            'selected' => $request->query('provider'),
            'owner' => $request->user()->hasRole('owner'),
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        $request->validate(['provider' => ['required', Rule::in(array_keys(Hub::CONNECTORS))], 'branch' => ['required', 'integer']]);
        $provider = $request->input('provider');
        $this->assertUsable($request, $provider);
        $branch = $this->branch($request);
        [$values, $once] = $this->credentialsFrom($request, $provider);

        $c = PosConnection::create($values + [
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'provider' => $provider, 'public_id' => (string) Str::uuid(),
        ]);
        Hub::log($c, 'linked');
        Audit::log('pos.created', ['provider' => $provider, 'id' => $c->id, 'branch' => $branch->id]);

        return redirect()->route('app.pos')->with('ok', 'أُنشئ الاتصال. لا يُعد متصلًا حتى ينجح اختباره.')->with('secrets', $once);
    }

    /** إعادة الربط بمفاتيح جديدة لنفس الفرع. المفاتيح السابقة تتوقف فورًا. */
    public function reconnect(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        $this->assertUsable($request, $c->provider);
        [$values, $once] = $this->credentialsFrom($request, $c->provider);
        $c->update($values + ['status' => 'pending', 'failures' => 0, 'cursor' => null, 'last_success_at' => null, 'last_error' => null]);
        Hub::log($c, 'reconnected');
        Audit::log('pos.reconnected', ['provider' => $c->provider, 'id' => $c->id]);

        return redirect()->route('app.pos')->with('ok', 'أُعيد الربط. اختبره للتأكد من عمله.')->with('secrets', $once);
    }

    public function disconnect(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        $connector = Hub::make($c->provider);
        $warning = null;
        if ($connector instanceof OAuthConnector) {
            try {
                $connector->revoke($c);
            } catch (\Throwable $e) {
                [$code] = Hub::safeError($e);
                Hub::log($c, 'revoke_failed', $code, 'تعذر إلغاء التفويض لدى المزود. ألغه من حسابك لديه.');
                $warning = ' لكن تعذر إلغاء التفويض لدى المزود؛ ألغه من حسابك لديه.';
            }
        }
        $c->update([
            'status' => 'disconnected', 'credentials' => null, 'api_key_hash' => null, 'cursor' => null,
            'failures' => 0, 'last_error' => null,
        ]);
        Hub::log($c, 'disconnected');
        Audit::log('pos.disconnected', ['provider' => $c->provider, 'id' => $c->id]);

        return back()->with('ok', 'فُصل الربط وحُذفت مفاتيحه.'.$warning);
    }

    public function test(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        $this->assertUsable($request, $c->provider);
        if (in_array($c->status, ['disabled', 'disconnected'], true)) {
            return back()->with('error', $c->status === 'disabled' ? 'فعّل الاتصال أولًا ثم اختبره.' : 'الربط مفصول. أعد الربط أولًا.');
        }

        return $this->runTest($c);
    }

    /**
     * لا يصير «متصلًا» إلا باختبار فعلي للمزود. الأنظمة الواردة (API وWebhook)
     * دليلها الوحيد طلب موثّق يصل، فيعرض الاختبار آخر ما وصل دون تغيير الحالة.
     */
    private function runTest(PosConnection $c)
    {
        $hub = new Hub;
        $connector = Hub::make($c->provider);
        try {
            $message = $connector->testConnection($c);
        } catch (\Throwable $e) {
            if (! $connector::activeTest()) {
                return back()->with('error', 'فشل الاختبار: '.Hub::safeError($e)[1]);
            }

            return back()->with('error', 'فشل الاختبار: '.$hub->failed($c, $e));
        }
        if ($connector::activeTest()) {
            $hub->succeeded($c);
            Hub::log($c, 'test_ok');
        }

        return back()->with('ok', $message);
    }

    public function toggle(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        if ($c->status === 'disconnected') {
            return back()->with('error', 'الربط مفصول. استخدم «إعادة الربط».');
        }
        $c->update(['status' => $c->status === 'disabled' ? 'pending' : 'disabled', 'failures' => 0]);
        Hub::log($c, $c->status === 'disabled' ? 'paused' : 'resumed');
        Audit::log('pos.toggled', ['id' => $id, 'status' => $c->status]);

        return back()->with('ok', 'حُفظ.');
    }

    public function location(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        $this->assertUsable($request, $c->provider);
        $connector = Hub::make($c->provider);
        abort_unless($connector instanceof OAuthConnector, 404);
        $request->validate(['location_id' => ['required', 'string', 'max:100']]);
        try {
            $locations = $connector->locations($c);
        } catch (\Throwable $e) {
            return back()->with('error', (new Hub)->failed($c, $e));
        }
        $location = $request->input('location_id');
        if (! isset($locations[$location])) {
            throw ValidationException::withMessages(['location_id' => 'الموقع ليس من حسابك.']);
        }
        $c->update(['settings' => array_merge($c->settings, ['location_id' => $location, 'locations' => $locations]), 'cursor' => null]);

        return $this->runTest($c);
    }

    public function destroy(Request $request, int $id)
    {
        $c = $this->connection($request, $id);
        DB::transaction(function () use ($c) {
            DB::table('orders')->where('pos_connection_id', $c->id)->update(['pos_connection_id' => null]);
            Hub::log($c, 'deleted');
            $c->delete();
        });
        Audit::log('pos.deleted', ['id' => $id]);

        return back()->with('ok', 'حُذف الاتصال.');
    }

    /** يبدأ موافقة OAuth: الحالة عشوائية، لمرة واحدة، ومربوطة بجلسة المالك وفرعه. */
    public function oauthStart(Request $request, string $provider)
    {
        $this->assertUsable($request, $provider);
        abort_unless(Providers::oauthReady($provider), 404);
        $connection = $request->filled('connection') ? $this->connection($request, $request->integer('connection')) : null;
        abort_if($connection && $connection->provider !== $provider, 404);
        $branch = $connection ? $connection->branch_id : $this->branch($request)->id;

        $state = Str::random(40);
        $request->session()->put('pos_oauth', [
            'state' => $state, 'provider' => $provider, 'branch' => $branch, 'connection' => $connection?->id,
            'user' => $request->user()->id, 'auto_call' => $request->boolean('auto_call'), 'expires' => now()->addMinutes(10)->getTimestamp(),
        ]);

        return redirect()->away(Hub::make($provider)->authorizeUrl($state, route('app.pos.oauth.callback', $provider)));
    }

    public function oauthCallback(Request $request, string $provider)
    {
        $pending = $request->session()->pull('pos_oauth');
        abort_unless(
            is_array($pending) && $pending['provider'] === $provider && $pending['user'] === $request->user()->id
            && $pending['expires'] >= now()->getTimestamp() && hash_equals($pending['state'], (string) $request->query('state')),
            403, 'طلب الربط منتهي أو غير صالح. ابدأ من صفحة أنظمة الكاشير.');
        $this->assertUsable($request, $provider);
        $code = (string) $request->query('code');
        if ($code === '' || $request->query('error')) {
            return redirect()->route('app.pos')->with('error', 'لم تكتمل الموافقة لدى المزود.');
        }
        $connector = Hub::make($provider);
        abort_unless($connector instanceof OAuthConnector, 404);
        try {
            $result = $connector->exchange($code, route('app.pos.oauth.callback', $provider));
        } catch (\Throwable $e) {
            return redirect()->route('app.pos')->with('error', 'تعذر الربط: '.Hub::safeError($e)[1]);
        }

        $values = [
            'credentials' => $result['credentials'],
            'settings' => $result['settings'] + ['auto_call' => $pending['auto_call']],
            'status' => 'pending', 'failures' => 0, 'cursor' => null, 'last_success_at' => null, 'last_error' => null, 'api_key_hash' => null,
        ];
        if ($pending['connection']) {
            $c = $this->connection($request, $pending['connection']);
            $c->update($values);
            Hub::log($c, 'reconnected');
        } else {
            $c = PosConnection::create($values + [
                'tenant_id' => $this->tenant($request)->id, 'branch_id' => $pending['branch'],
                'provider' => $provider, 'public_id' => (string) Str::uuid(),
            ]);
            Hub::log($c, 'linked');
        }
        Audit::log('pos.oauth_linked', ['provider' => $provider, 'id' => $c->id]);

        try {
            $locations = $connector->locations($c);
        } catch (\Throwable $e) {
            return redirect()->route('app.pos')->with('error', 'تمت الموافقة لكن تعذر جلب المواقع: '.(new Hub)->failed($c, $e));
        }
        $c->update(['settings' => $c->settings + ['locations' => $locations] + (count($locations) === 1 ? ['location_id' => (string) array_key_first($locations)] : [])]);
        if (count($locations) !== 1) {
            return redirect()->route('app.pos')->with('ok', 'تمت الموافقة. اختر موقع المزود المقابل لهذا الفرع.');
        }
        $this->runTest($c);

        return redirect()->route('app.pos');
    }

    private function connection(Request $request, int $id): PosConnection
    {
        return $this->scoped($request, PosConnection::query())->findOrFail($id);
    }

    private function branch(Request $request): Branch
    {
        return $this->branchesFor($request)->firstWhere('id', $request->integer('branch')) ?? abort(404);
    }

    /** يُفرض في الخادم عند كل إجراء: تنفيذ معتمد، وتفعيل المنصة، وضمن الباقة. */
    private function assertUsable(Request $request, string $provider): void
    {
        $class = Hub::CONNECTORS[$provider] ?? abort(404);
        $reason = match (true) {
            $class::AVAILABILITY !== Connector::AVAILABILITY => 'هذا التكامل غير متاح بعد.',
            ! Providers::enabled($provider) => 'هذا النظام غير مفعّل في المنصة حاليًا.',
            ! Providers::inPlan($this->tenant($request), $provider) => 'ربط هذا النظام غير متاح في باقتك الحالية.',
            default => null,
        };
        if ($reason) {
            throw ValidationException::withMessages(['provider' => $reason]);
        }
    }

    /** @return array{0: array<string,mixed>, 1: array<string,string>} قيم الاتصال، وأسرار تُعرض مرة واحدة */
    private function credentialsFrom(Request $request, string $provider): array
    {
        $class = Hub::CONNECTORS[$provider];
        $credentials = [];
        $settings = ['auto_call' => $request->boolean('auto_call')];
        foreach ($class::fields() as $name => $field) {
            $value = trim((string) $request->input("f.$name"));
            if ($value === '' && ($field['required'] ?? false)) {
                throw ValidationException::withMessages(["f.$name" => 'حقل مطلوب: '.$field['label']]);
            }
            if (($field['type'] ?? '') === 'password') {
                $credentials[$name] = Str::limit($value, 500, '');
            } else {
                $settings[$name] = Str::limit($value, 200, '');
            }
        }
        if ($provider === 'odoo') {
            try {
                SafeUrl::check($settings['url']);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['f.url' => $e->getMessage()]);
            }
        }

        // الأسرار المولدة تُعرض مرة واحدة فقط.
        $once = [];
        $apiKeyHash = null;
        if ($provider === 'custom') {
            $once['API Key'] = $key = 'hc_'.Str::random(40);
            $apiKeyHash = hash('sha256', $key);
        }
        if ($provider === 'webhook') {
            $once['Webhook Secret'] = $credentials['secret'] = 'whsec_'.Str::random(40);
        }

        return [['credentials' => $credentials, 'settings' => $settings, 'api_key_hash' => $apiKeyHash], $once];
    }
}
