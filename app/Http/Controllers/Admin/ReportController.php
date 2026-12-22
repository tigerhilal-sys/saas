<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Tenant\ManageController;
use App\Models\Invoice;
use App\Services\Billing;
use App\Support\Audit;
use App\Support\Settings;
use App\Pos\Connector;
use App\Pos\Hub;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** قراءة إدارية فقط، عبر دور hc_platform الذي لا يملك صلاحية على البيانات التشغيلية. */
class ReportController
{
    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection('platform');
    }

    private function tenantQuery(): Builder
    {
        $grace = (int) Settings::get('grace_days', 'platform');
        $state = "CASE WHEN t.status = 'suspended' THEN 'suspended' WHEN t.status = 'pending' THEN 'pending'
            WHEN s.ends_at > now() THEN 'active' WHEN t.trial_ends_at > now() THEN 'trial'
            WHEN s.id IS NOT NULL AND NOT s.cancel_at_period_end AND s.ends_at + make_interval(days => {$grace}) > now() THEN 'grace'
            ELSE 'expired' END";

        $inner = $this->db()->table('tenants as t')
            ->leftJoin('users as u', fn ($j) => $j->on('u.tenant_id', '=', 't.id')->where('u.role', 'owner'))
            ->leftJoin('subscriptions as s', 's.tenant_id', '=', 't.id')
            ->leftJoin('plans as p', 'p.id', '=', 's.plan_id')
            ->select('t.id', 't.name', 't.trade_name', 't.activity_type', 't.contact_email', 't.contact_phone', 't.created_at',
                't.trial_starts_at', 't.trial_ends_at', 'u.name as owner_name', 'p.name as plan_name', 'p.id as plan_id',
                's.period', 's.starts_at', 's.ends_at')
            ->selectRaw("$state as state")
            ->selectRaw('(select count(*) from branches b where b.tenant_id = t.id) as branches')
            ->selectRaw("(select string_agg(c.provider || ':' || c.status, ', ' order by c.id) from pos_connections c where c.tenant_id = t.id) as pos")
            ->selectRaw('(select y.status from payments y where y.tenant_id = t.id order by y.id desc limit 1) as last_payment_status')
            ->selectRaw('(select y.reference from payments y where y.tenant_id = t.id order by y.id desc limit 1) as last_payment_ref');

        return $this->db()->query()->fromSub($inner, 'x');
    }

    private function filtered(Request $request): Builder
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'plan' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:100']]);
        $q = $this->tenantQuery();
        if ($term = trim((string) $request->input('q'))) {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('trade_name', 'ilike', $like)
                ->orWhere('contact_email', 'ilike', $like)->orWhere('contact_phone', 'ilike', $like)->orWhere('owner_name', 'ilike', $like));
        }

        return $q->when($request->input('state'), fn ($q, $v) => $q->where('state', $v))
            ->when($request->input('plan'), fn ($q, $v) => $q->where('plan_id', $v))
            ->when($request->input('from'), fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($request->input('to'), fn ($q, $v) => $q->where('created_at', '<', Carbon::parse($v)->addDay()))
            ->orderByDesc('created_at');
    }

    public function dashboard()
    {
        $states = $this->tenantQuery()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state');
        $paid = $this->db()->table('payments')->where('status', 'paid');
        // الإيراد الشهري المتكرر: السنوي مقسومًا على 12.
        $mrr = $this->db()->table('subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.ends_at', '>', now())
            ->selectRaw("coalesce(sum(case when s.period = 'yearly' then p.price_yearly / 12 else p.price_monthly end), 0) as v")->value('v');

        return view('admin.dashboard', [
            'states' => $states, 'mrr' => (int) $mrr,
            'revenueTotal' => (int) (clone $paid)->sum('total'),
            'revenueMonth' => (int) (clone $paid)->where('paid_at', '>=', now()->startOfMonth())->sum('total'),
            'usage' => $this->db()->selectOne('select * from hc_platform_usage()'),
            'review' => $this->db()->table('payments')->where('status', 'review')->count(),
            'published' => (bool) Settings::get('pricing_published', 'platform'),
        ]);
    }

    public function tenants(Request $request)
    {
        return view('admin.tenants', [
            'tenants' => $this->filtered($request)->paginate(50)->withQueryString(),
            'plans' => $this->db()->table('plans')->orderBy('sort')->get(),
        ]);
    }

    private function csv(string $name, array $head, iterable $rows)
    {
        Audit::log('admin.export', ['file' => $name]);

        return response()->streamDownload(function () use ($head, $rows) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $head, escape: '');
            foreach ($rows as $r) {
                fputcsv($f, array_map('csv_safe', $r), escape: '');
            }
            fclose($f);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function tenantsCsv(Request $request)
    {
        $rows = $this->filtered($request)->get()->map(fn ($t) => [$t->name, $t->trade_name, $t->owner_name, $t->contact_email, $t->contact_phone,
            dt($t->created_at), STATE_AR[$t->state], $t->plan_name, dt($t->starts_at), dt($t->ends_at), dt($t->trial_ends_at), $t->branches, $t->pos]);

        return $this->csv('tenants.csv', ['المنشأة', 'الاسم التجاري', 'المسؤول', 'البريد', 'الجوال', 'التسجيل', 'الحالة', 'الباقة', 'بداية الاشتراك', 'نهايته', 'نهاية التجربة', 'الفروع', 'POS'], $rows);
    }

    public function tenant(string $id)
    {
        $t = $this->tenantQuery()->where('id', $id)->first() ?? abort(404);
        $db = $this->db();

        return view('admin.tenant', [
            't' => $t,
            'payments' => $db->table('payments')->where('tenant_id', $id)->orderByDesc('id')->limit(30)->get(),
            'invoices' => $db->table('invoices')->where('tenant_id', $id)->orderByDesc('id')->limit(30)->get(),
            'events' => $db->table('subscription_events')->where('tenant_id', $id)->orderByDesc('id')->limit(30)->get(),
            'pos' => $db->table('pos_connections')->where('tenant_id', $id)->get(['provider', 'status', 'last_success_at', 'last_error_at']),
        ]);
    }

    /** إدارة اشتراك فقط: إيقاف/تفعيل أو تمديد تجربة. لا تعديل لبيانات تشغيلية. */
    public function updateTenant(Request $request, string $id)
    {
        $d = $request->validate(['action' => ['required', 'in:suspend,activate,extend_trial'], 'days' => ['nullable', 'integer', 'between:1,90'], 'reason' => ['required', 'string', 'max:200']]);
        $t = $this->db()->table('tenants')->where('id', $id)->first(['id', 'status', 'verified_at', 'trial_ends_at']) ?? abort(404);
        abort_if($t->status === 'pending', 422, 'المنشأة لم تُتحقق بعد.');
        $values = match ($d['action']) {
            'suspend' => ['status' => 'suspended'],
            'activate' => ['status' => 'active'],
            'extend_trial' => ['trial_ends_at' => (Carbon::parse($t->trial_ends_at ?? now())->max(now()))->addDays((int) ($d['days'] ?? 7))],
        };
        $this->db()->table('tenants')->where('id', $id)->update($values + ['updated_at' => now()]);
        Audit::log('admin.tenant_'.$d['action'], ['reason' => $d['reason'], 'days' => $d['days'] ?? null], $id);

        return back()->with('ok', 'تم.');
    }

    private function subscriptionQuery(Request $request): Builder
    {
        return $this->db()->table('subscriptions as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->join('plans as p', 'p.id', '=', 's.plan_id')
            ->select('t.id as tenant_id', 't.name', 'p.name as plan_name', 's.period', 's.status', 's.starts_at', 's.ends_at', 's.cancel_at_period_end', 's.auto_renew')
            ->when($request->input('show') === 'ending', fn ($q) => $q->whereBetween('s.ends_at', [now(), now()->addDays(14)]))
            ->when($request->input('show') === 'ended', fn ($q) => $q->where('s.ends_at', '<', now()))
            ->orderBy('s.ends_at');
    }

    public function subscriptions(Request $request)
    {
        return view('admin.subscriptions', ['subs' => $this->subscriptionQuery($request)->paginate(50)->withQueryString()]);
    }

    public function subscriptionsCsv(Request $request)
    {
        $rows = $this->subscriptionQuery($request)->get()->map(fn ($s) => [$s->name, $s->plan_name, Billing::PERIODS[$s->period], $s->status, dt($s->starts_at), dt($s->ends_at), $s->cancel_at_period_end ? 'نعم' : 'لا']);

        return $this->csv('subscriptions.csv', ['المنشأة', 'الباقة', 'الدورة', 'الحالة', 'من', 'إلى', 'ملغى التجديد'], $rows);
    }

    public function payments(Request $request)
    {
        return view('admin.payments', ['payments' => $this->db()->table('payments as y')->join('tenants as t', 't.id', '=', 'y.tenant_id')
            ->select('y.*', 't.name')->when($request->input('status'), fn ($q, $v) => $q->where('y.status', $v))
            ->orderByDesc('y.id')->paginate(50)->withQueryString()]);
    }

    public function invoices()
    {
        return view('admin.invoices', ['invoices' => $this->db()->table('invoices')->orderByDesc('id')->paginate(50)]);
    }

    public function invoice(int $id)
    {
        $invoice = Invoice::on('platform')->findOrFail($id);

        return view('shared.invoice', ['invoice' => $invoice, 'back' => route('admin.invoices'),
            'qr' => $invoice->qr ? ManageController::qrSvg($invoice->qr) : null]);
    }

    public function pos()
    {
        $rows = $this->db()->table('pos_providers')->get()->keyBy('provider');
        $plans = $this->db()->table('plans')->orderBy('sort')->get(['name', 'features']);
        $providers = [];
        foreach (Hub::CONNECTORS as $key => $class) {
            $row = $rows->get($key);
            $saved = $row?->credentials ? array_keys(json_decode(Crypt::decryptString($row->credentials), true)) : [];
            $providers[$key] = [
                'class' => $class, 'available' => $class::AVAILABILITY === Connector::AVAILABILITY,
                'enabled' => (bool) $row?->is_enabled, 'mode' => $row->mode ?? 'sandbox', 'saved' => $saved,
                'plans' => $plans->filter(function ($p) use ($key) {
                    $f = json_decode($p->features, true);

                    return ! empty($f['pos']) && (! isset($f['pos_providers']) || in_array($key, $f['pos_providers'], true));
                })->pluck('name')->implode('، '),
            ];
        }

        return view('admin.pos', [
            'providers' => $providers,
            // أحداث ورموز أخطاء فقط: لا نصوص ولا بيانات عملاء.
            'errors_log' => $this->db()->table('pos_connection_logs as l')->join('tenants as t', 't.id', '=', 'l.tenant_id')
                ->whereIn('l.event', ['error', 'auto_disabled', 'revoke_failed'])->orderByDesc('l.id')->limit(50)
                ->get(['t.id as tenant_id', 't.name', 'l.provider', 'l.event', 'l.code', 'l.created_at']),
            'summary' => $this->db()->table('pos_connections')->selectRaw('provider, status, count(*) as n')->groupBy('provider', 'status')->orderBy('provider')->get(),
            'broken' => $this->db()->table('pos_connections as c')->join('tenants as t', 't.id', '=', 'c.tenant_id')
                ->whereIn('c.status', ['error', 'disabled'])->orderByDesc('c.last_error_at')->limit(100)
                ->get(['t.id as tenant_id', 't.name', 'c.provider', 'c.status', 'c.last_success_at', 'c.last_error_at']),
        ]);
    }

    public function revenue()
    {
        $paid = $this->db()->table('payments as y')->where('y.status', 'paid');

        return view('admin.revenue', [
            'months' => (clone $paid)->selectRaw("to_char(date_trunc('month', paid_at), 'YYYY-MM') as month, count(*) as n, sum(net) as net, sum(vat) as vat, sum(total) as total")
                ->groupBy('month')->orderByDesc('month')->limit(24)->get(),
            'byPlan' => (clone $paid)->leftJoin('plans as p', 'p.id', '=', 'y.plan_id')
                ->selectRaw("coalesce(p.name, 'رسائل SMS') as plan, count(*) as n, sum(y.total) as total")->groupBy('plan')->get(),
        ]);
    }

    public function audit(Request $request)
    {
        return view('admin.audit', ['logs' => $this->db()->table('audit_logs')
            ->when($request->input('action'), fn ($q, $v) => $q->where('action', 'like', addcslashes($v, '%_\\').'%'))
            ->orderByDesc('id')->paginate(100)->withQueryString()]);
    }
}
