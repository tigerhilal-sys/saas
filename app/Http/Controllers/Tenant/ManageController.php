<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use App\Services\Access;
use App\Support\Audit;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ManageController extends TenantController
{
    public function dashboard(Request $request)
    {
        $today = Order::where('business_date', now()->toDateString());

        return view('app.dashboard', [
            'counts' => (clone $today)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'total' => (clone $today)->count(),
            'avgPrep' => (clone $today)->whereNotNull('ready_at')->selectRaw('avg(extract(epoch from ready_at - received_at)) as s')->value('s'),
            'stars' => DB::table('ratings')->where('created_at', '>', now()->subDays(30))->avg('stars'),
            'checklist' => [
                'أضف موظفيك' => [User::count() > 1, route('app.staff')],
                'اطبع رمز QR للفرع' => [(bool) $this->tenant($request)->onboarded_at || Order::exists(), route('app.qr')],
                'اربط نظام الكاشير (اختياري)' => [DB::table('pos_connections')->exists(), route('app.pos')],
                'أنشئ أول طلب' => [Order::exists(), route('app.orders')],
            ],
        ]);
    }

    public function branches(Request $request)
    {
        return view('app.branches', ['branches' => Branch::orderBy('id')->get(), 'max' => Access::plan($this->tenant($request))?->max_branches]);
    }

    public function storeBranch(Request $request)
    {
        abort_unless($request->user()->hasRole('owner'), 403);
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'city' => ['required', 'string', 'max:60']]);
        DB::transaction(function () use ($request, $d) {
            $t = $this->tenant($request);
            DB::select('select id from tenants where id = ? for update', [$t->id]);
            if (! Access::canAddBranch($t)) {
                throw ValidationException::withMessages(['name' => 'بلغت حد الفروع في باقتك. رقِّ الباقة لإضافة المزيد.']);
            }
            Branch::create($d + ['tenant_id' => $t->id, 'public_token' => Str::random(24), 'screen_token' => Str::random(32)]);
        });
        Audit::log('branch.created', ['name' => $d['name']]);

        return back()->with('ok', 'أضيف الفرع.');
    }

    public function updateBranch(Request $request, int $id)
    {
        $branch = Branch::findOrFail($id);
        if ($request->input('action') === 'rotate') {
            $branch->update(['screen_token' => Str::random(32)]);
            Audit::log('branch.screen_rotated', ['id' => $id]);

            return back()->with('ok', 'غُيّر رابط شاشة النداء؛ الرابط القديم لم يعد يعمل.');
        }
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'city' => ['required', 'string', 'max:60']]);
        $active = $request->boolean('is_active');
        if ($active !== $branch->is_active) {
            abort_unless($request->user()->hasRole('owner'), 403);
            if ($active && ! Access::canAddBranch($this->tenant($request))) {
                throw ValidationException::withMessages(['name' => 'بلغت حد الفروع في باقتك.']);
            }
        }
        $branch->update($d + ['is_active' => $active]);

        return back()->with('ok', 'حُفظ.');
    }

    public function staff(Request $request)
    {
        return view('app.staff', [
            'users' => User::orderBy('id')->get(), 'branches' => Branch::orderBy('id')->get(),
            'max' => Access::plan($this->tenant($request))?->max_staff,
            'roles' => $this->assignableRoles($request),
        ]);
    }

    private function assignableRoles(Request $request): array
    {
        return $request->user()->hasRole('owner') ? ['manager', 'cashier', 'kitchen'] : ['cashier', 'kitchen'];
    }

    public function storeStaff(Request $request)
    {
        $tenant = $this->tenant($request);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'email' => ['required', 'email', 'max:150'],
            'password' => ['required', Password::min(8)->letters()->numbers(), 'max:72'],
            'role' => ['required', Rule::in($this->assignableRoles($request))],
            'branch_id' => ['nullable', 'integer', Rule::in(Branch::pluck('id'))],
        ]);
        $d['email'] = Str::lower($d['email']);
        if (\App\Support\Tenancy::lookup('hc_lookup_login', $d['email'])) {
            throw ValidationException::withMessages(['email' => 'البريد مستخدم.']);
        }
        DB::transaction(function () use ($tenant, $d) {
            DB::select('select id from tenants where id = ? for update', [$tenant->id]);
            if (! Access::canAddStaff($tenant)) {
                throw ValidationException::withMessages(['name' => 'بلغت حد الموظفين في باقتك.']);
            }
            User::create($d + ['tenant_id' => $tenant->id]);
        });
        Audit::log('staff.created', ['role' => $d['role']]);

        return back()->with('ok', 'أضيف الموظف.');
    }

    public function updateStaff(Request $request, int $id)
    {
        $user = User::findOrFail($id);
        abort_unless(in_array($user->role, $this->assignableRoles($request), true), 403);
        $d = $request->validate([
            'role' => ['required', Rule::in($this->assignableRoles($request))],
            'branch_id' => ['nullable', 'integer', Rule::in(Branch::pluck('id'))],
            'password' => ['nullable', Password::min(8)->letters()->numbers(), 'max:72'],
        ]);
        $active = $request->boolean('is_active');
        if ($active && ! $user->is_active && ! Access::canAddStaff($this->tenant($request))) {
            throw ValidationException::withMessages(['role' => 'بلغت حد الموظفين في باقتك.']);
        }
        $user->update(['role' => $d['role'], 'branch_id' => $d['branch_id'] ?? null, 'is_active' => $active]
            + (empty($d['password']) ? [] : ['password' => $d['password']]));
        if (! $active || ! empty($d['password'])) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        Audit::log('staff.updated', ['id' => $id, 'role' => $d['role'], 'active' => $active]);

        return back()->with('ok', 'حُفظ.');
    }

    public static function qrSvg(string $data): string
    {
        return (new QRCode(new QROptions(['outputBase64' => true, 'addQuietzone' => true])))->render($data);
    }

    public function qr(Request $request)
    {
        $tenant = $this->tenant($request);
        if (! $tenant->onboarded_at) {
            $tenant->update(['onboarded_at' => now()]);
        }

        return view('app.qr', ['branches' => Branch::where('is_active', true)->orderBy('id')->get()]);
    }

    public function identity(Request $request)
    {
        return view('app.identity');
    }

    public function saveIdentity(Request $request)
    {
        $d = $request->validate([
            'trade_name' => ['required', 'string', 'max:80'], 'brand_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'welcome' => ['nullable', 'string', 'max:140'], 'numbering' => ['required', 'in:daily,continuous'],
            // لا SVG: قد يحمل سكربتات.
            'logo' => ['nullable', 'file', 'mimetypes:image/png,image/jpeg,image/webp', 'max:200', 'dimensions:max_width=1000,max_height=1000'],
        ]);
        $t = $this->tenant($request);
        $settings = array_merge($t->settings, [
            'brand_color' => $d['brand_color'], 'welcome' => $d['welcome'] ?? '', 'numbering' => $d['numbering'],
            'sms_enabled' => $request->boolean('sms_enabled'), 'number_lookup' => $request->boolean('number_lookup'),
        ]);
        if ($file = $request->file('logo')) {
            $settings['logo'] = 'data:'.$file->getMimeType().';base64,'.base64_encode($file->get());
        } elseif ($request->boolean('remove_logo')) {
            unset($settings['logo']);
        }
        $t->update(['trade_name' => $d['trade_name'], 'settings' => $settings]);

        return back()->with('ok', 'حُفظت الهوية والإعدادات.');
    }

    private function reportQuery(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'branch' => ['nullable', 'integer']]);
        $from = $request->input('from') ?: now()->subDays(29)->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        $q = Order::whereBetween('business_date', [$from, $to])
            ->when($request->integer('branch'), fn ($q, $b) => $q->where('branch_id', $b));

        return [$q, $from, $to];
    }

    public function reports(Request $request)
    {
        [$q, $from, $to] = $this->reportQuery($request);
        $summary = (clone $q)->selectRaw("count(*) as total, count(*) filter (where status='cancelled') as cancelled,
            count(*) filter (where source<>'manual') as from_pos, coalesce(sum(call_count),0) as calls,
            avg(extract(epoch from ready_at - received_at)) as prep,
            avg(extract(epoch from delivered_at - called_at)) as pickup")->first();

        return view('app.reports', [
            'from' => $from, 'to' => $to, 's' => $summary, 'branches' => Branch::orderBy('id')->get(),
            'days' => (clone $q)->selectRaw('business_date, count(*) as n')->groupBy('business_date')->orderByDesc('business_date')->limit(62)->get(),
            'notifications' => DB::table('notifications')->whereBetween('created_at', [$from, Carbon::parse($to)->addDay()])
                ->selectRaw('channel, status, count(*) as n')->groupBy('channel', 'status')->get(),
        ]);
    }

    public function reportsCsv(Request $request)
    {
        [$q] = $this->reportQuery($request);
        // تُجلب قبل البث: سياق المنشأة مضبوط على هذا الطلب.
        $rows = $q->orderBy('id')->limit(20000)->get();
        $names = Branch::pluck('name', 'id');

        return response()->streamDownload(function () use ($rows, $names) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['التاريخ', 'الفرع', 'رقم الطلب', 'المصدر', 'الحالة', 'الاستلام', 'الجاهزية', 'التسليم', 'مرات النداء'], escape: '');
            foreach ($rows as $o) {
                fputcsv($f, array_map('csv_safe', [$o->business_date, $names[$o->branch_id] ?? '', $o->number, $o->source,
                    STATUS_AR[$o->status], dt($o->received_at), dt($o->ready_at), dt($o->delivered_at), $o->call_count]), escape: '');
            }
            fclose($f);
        }, 'orders.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function ratings(Request $request)
    {
        return view('app.ratings', [
            'avg' => DB::table('ratings')->avg('stars'),
            'ratings' => DB::table('ratings')->join('orders', 'orders.id', '=', 'ratings.order_id')
                ->join('branches', 'branches.id', '=', 'ratings.branch_id')
                ->select('ratings.*', 'orders.number', 'branches.name as branch')->orderByDesc('ratings.id')->paginate(30),
        ]);
    }

    public function account(Request $request)
    {
        return view('app.account');
    }

    public function saveAccount(Request $request)
    {
        $user = $request->user();
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'current_password' => ['required_with:password', 'nullable', 'string'],
            'password' => ['nullable', 'confirmed', Password::min(8)->letters()->numbers(), 'max:72'],
        ]);
        if (! empty($d['password'])) {
            if (! Hash::check($d['current_password'] ?? '', $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'كلمة المرور الحالية غير صحيحة.']);
            }
            $user->password = $d['password'];
            Audit::log('password.changed');
        }
        $user->name = $d['name'];
        $user->save();
        // يبقي هذه الجلسة، ويُسقط غيرها عبر auth.session.
        $request->session()->put('password_hash_web', $user->getAuthPassword());

        return back()->with('ok', 'حُفظ.');
    }
}
