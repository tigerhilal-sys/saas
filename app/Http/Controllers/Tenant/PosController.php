<?php

namespace App\Http\Controllers\Tenant;

use App\Models\PosConnection;
use App\Pos\Connector;
use App\Pos\Hub;
use App\Pos\SafeUrl;
use App\Services\Access;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PosController extends TenantController
{
    public function index(Request $request)
    {
        return view('app.pos', [
            'connectors' => Hub::CONNECTORS,
            'connections' => PosConnection::orderBy('id')->get(),
            'branches' => $this->branchesFor($request),
            'events' => DB::table('pos_events')->orderByDesc('id')->limit(20)->get(),
            'allowed' => Access::hasFeature($this->tenant($request), 'pos'),
            'selected' => $request->query('provider'),
        ]);
    }

    public function store(Request $request)
    {
        $tenant = $this->tenant($request);
        if (! Access::hasFeature($tenant, 'pos')) {
            throw ValidationException::withMessages(['provider' => 'ربط أنظمة الكاشير غير متاح في باقتك الحالية.']);
        }
        $request->validate(['provider' => ['required', Rule::in(array_keys(Hub::CONNECTORS))], 'branch' => ['required', 'integer']]);
        $provider = $request->input('provider');
        $class = Hub::CONNECTORS[$provider];
        if ($class::AVAILABILITY !== Connector::AVAILABILITY) {
            throw ValidationException::withMessages(['provider' => 'هذا التكامل غير متاح بعد.']);
        }
        $branch = $this->branchesFor($request)->firstWhere('id', $request->integer('branch')) ?? abort(404);

        $credentials = [];
        $settings = ['auto_call' => $request->boolean('auto_call')];
        foreach ($class::fields() as $name => $field) {
            $value = trim((string) $request->input("f.$name"));
            if ($value === '' && ($field['required'] ?? false)) {
                throw ValidationException::withMessages(["f.$name" => 'حقل مطلوب: '.$field['label']]);
            }
            if (($field['type'] ?? '') === 'password') {
                $credentials[$name] = $value;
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
        $c = PosConnection::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'provider' => $provider,
            'public_id' => (string) Str::uuid(), 'credentials' => $credentials, 'settings' => $settings, 'api_key_hash' => $apiKeyHash,
        ]);
        Audit::log('pos.created', ['provider' => $provider, 'id' => $c->id]);

        return redirect()->route('app.pos')->with('ok', 'أُنشئ الاتصال. اختبره للتأكد من عمله.')->with('secrets', $once);
    }

    public function test(Request $request, int $id)
    {
        $c = PosConnection::findOrFail($id);
        $hub = new Hub;
        try {
            $message = Hub::make($c->provider)->testConnection($c);
            $hub->succeeded($c);

            return back()->with('ok', $message);
        } catch (\Throwable $e) {
            // المزودات الواردة "لم يصلنا شيء بعد" ليست عطلًا.
            if (! in_array($c->provider, ['custom', 'webhook'], true)) {
                $hub->failed($c, $e->getMessage());
            }

            return back()->with('error', 'فشل الاختبار: '.Str::limit($e->getMessage(), 200));
        }
    }

    public function toggle(int $id)
    {
        $c = PosConnection::findOrFail($id);
        $c->update(['status' => $c->status === 'disabled' ? 'pending' : 'disabled', 'failures' => 0]);
        Audit::log('pos.toggled', ['id' => $id, 'status' => $c->status]);

        return back()->with('ok', 'حُفظ.');
    }

    public function destroy(int $id)
    {
        $c = PosConnection::findOrFail($id);
        DB::transaction(function () use ($c) {
            DB::table('orders')->where('pos_connection_id', $c->id)->update(['pos_connection_id' => null]);
            $c->delete();
        });
        Audit::log('pos.deleted', ['id' => $id]);

        return back()->with('ok', 'حُذف الاتصال.');
    }
}
