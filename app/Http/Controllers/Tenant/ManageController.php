<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Branch;
use App\Models\Order;
use App\Models\User;
use App\Services\Access;
use App\Support\Audit;
use App\Support\Sessions;
use App\Support\Tenancy;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Request;
use App\Support\Experience;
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
        $today = $this->scoped($request, Order::where('business_date', now()->toDateString()));

        return view('app.dashboard', [
            'counts' => (clone $today)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'total' => (clone $today)->count(),
            'avgPrep' => (clone $today)->whereNotNull('ready_at')->selectRaw('avg(extract(epoch from ready_at - received_at)) as s')->value('s'),
            'stars' => $this->scoped($request, DB::table('ratings')->where('created_at', '>', now()->subDays(30)))->avg('stars'),
            'checklist' => ! $request->user()->hasRole('owner') ? [] : [
                'أضف موظفيك' => [User::count() > 1, route('app.staff')],
                'اطبع رمز QR للفرع' => [(bool) $this->tenant($request)->onboarded_at || Order::exists(), route('app.qr')],
                'اربط نظام الكاشير (اختياري)' => [DB::table('pos_connections')->exists(), route('app.pos')],
                'أنشئ أول طلب' => [Order::exists(), route('app.orders')],
            ],
        ]);
    }

    public function branches(Request $request)
    {
        return view('app.branches', [
            'branches' => $this->scoped($request, Branch::orderBy('id'), 'id')->get(),
            'max' => Access::plan($this->tenant($request))?->max_branches,
        ]);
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
        $branch = $this->scoped($request, Branch::query(), 'id')->findOrFail($id);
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
            'users' => $this->scoped($request, User::orderBy('id'))->get(),
            'branches' => $this->scoped($request, Branch::orderBy('id'), 'id')->get(),
            'max' => Access::plan($this->tenant($request))?->max_staff,
            'roles' => $this->assignableRoles($request),
        ]);
    }

    private function assignableRoles(Request $request): array
    {
        return $request->user()->hasRole('owner') ? ['manager', 'cashier', 'kitchen'] : ['cashier', 'kitchen'];
    }

    /**
     * فرع الموظف المسموح: المدير لا يضيف ولا ينقل إلا داخل فرعه (ويُملأ تلقائيًا)،
     * والمدير المعيَّن يجب أن يُربط بفرع.
     */
    private function staffBranch(Request $request, string $role, ?int $requested): ?int
    {
        $scope = $request->user()->branchScope();
        if ($scope !== null) {
            abort_if($scope === 0, 403, 'لم يُحدَّد لك فرع. راجع مالك المنشأة.');
            if ($requested !== null && $requested !== $scope) {
                throw ValidationException::withMessages(['branch_id' => 'لا يمكنك التعيين إلا في فرعك.']);
            }

            return $scope;
        }
        if ($requested === null && $role === 'manager') {
            $branches = Branch::pluck('id');
            if ($branches->count() !== 1) {
                throw ValidationException::withMessages(['branch_id' => 'المدير يجب أن يُربط بفرع محدد.']);
            }

            return $branches->first();
        }

        return $requested;
    }

    public function storeStaff(Request $request)
    {
        $tenant = $this->tenant($request);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'email' => ['required', 'email', 'max:150'],
            'password' => ['required', Password::min(8)->letters()->numbers(), 'max:72'],
            'role' => ['required', Rule::in($this->assignableRoles($request))],
            'branch_id' => ['nullable', 'integer', Rule::in($this->scoped($request, Branch::query(), 'id')->pluck('id'))],
        ]);
        $d['email'] = Str::lower($d['email']);
        $d['branch_id'] = $this->staffBranch($request, $d['role'], isset($d['branch_id']) ? (int) $d['branch_id'] : null);
        if (Tenancy::lookup('hc_lookup_login', $d['email'])) {
            throw ValidationException::withMessages(['email' => 'البريد مستخدم.']);
        }
        DB::transaction(function () use ($tenant, $d) {
            DB::select('select id from tenants where id = ? for update', [$tenant->id]);
            if (! Access::canAddStaff($tenant)) {
                throw ValidationException::withMessages(['name' => 'بلغت حد الموظفين في باقتك.']);
            }
            User::create($d + ['tenant_id' => $tenant->id]);
        });
        Audit::log('staff.created', ['role' => $d['role'], 'branch' => $d['branch_id']]);

        return back()->with('ok', 'أضيف الموظف.');
    }

    public function updateStaff(Request $request, int $id)
    {
        // موظف فرع آخر غير موجود بالنسبة للمدير.
        $user = $this->scoped($request, User::query())->findOrFail($id);
        abort_unless(in_array($user->role, $this->assignableRoles($request), true), 403);
        $d = $request->validate([
            'role' => ['required', Rule::in($this->assignableRoles($request))],
            'branch_id' => ['nullable', 'integer', Rule::in($this->scoped($request, Branch::query(), 'id')->pluck('id'))],
            'password' => ['nullable', Password::min(8)->letters()->numbers(), 'max:72'],
        ]);
        $branch = $this->staffBranch($request, $d['role'], isset($d['branch_id']) ? (int) $d['branch_id'] : null);
        $active = $request->boolean('is_active');
        if ($active && ! $user->is_active && ! Access::canAddStaff($this->tenant($request))) {
            throw ValidationException::withMessages(['role' => 'بلغت حد الموظفين في باقتك.']);
        }
        // أي تغيير يمس صلاحيته أو دخوله يُخرجه من كل أجهزته.
        $revoke = ! $active || ! empty($d['password']) || $user->role !== $d['role'] || $user->branch_id !== $branch;
        DB::transaction(function () use ($user, $d, $branch, $active, $revoke) {
            $user->update(['role' => $d['role'], 'branch_id' => $branch, 'is_active' => $active]
                + (empty($d['password']) ? [] : ['password' => $d['password']]));
            if ($revoke) {
                Sessions::revoke($user);
            }
        });
        Audit::log('staff.updated', ['id' => $id, 'role' => $d['role'], 'branch' => $branch, 'active' => $active, 'sessions_revoked' => $revoke]);

        return back()->with('ok', 'حُفظ.');
    }

    public static function qrSvg(string $data): string
    {
        return (new QRCode(new QROptions(['outputBase64' => true, 'addQuietzone' => true])))->render($data);
    }

    public function qr(Request $request)
    {
        $tenant = $this->tenant($request);
        if (! $tenant->onboarded_at && $request->user()->hasRole('owner')) {
            $tenant->update(['onboarded_at' => now()]);
        }

        return view('app.qr', ['branches' => $this->branchesFor($request)]);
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

    public function experience(Request $request)
    {
        $tenant = $this->tenant($request);
        $values = collect(Experience::DEFAULTS)->map(fn ($v, $k) => Experience::get($tenant, $k))->all();

        return view('app.experience', ['v' => $values]);
    }

    public function saveExperience(Request $request)
    {
        $d = $request->validate([
            'qr_window' => ['required', 'integer', 'between:5,300'],
            'text_called' => ['nullable', 'string', 'max:140'], 'text_update' => ['nullable', 'string', 'max:140'],
            'text_thanks' => ['nullable', 'string', 'max:140'],
        ]);
        foreach (Experience::DEFAULTS as $key => $default) {
            if (is_bool($default)) {
                $d[$key] = $request->boolean($key);
            }
        }
        $d['qr_window'] = (int) $d['qr_window'];
        $t = $this->tenant($request);
        $t->update(['settings' => array_merge($t->settings, $d)]);

        return back()->with('ok', 'حُفظت إعدادات تجربة العميل.');
    }

    private function reportQuery(Request $request): array
    {
        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'branch' => ['nullable', 'integer']]);
        $from = $request->input('from') ?: now()->subDays(29)->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        // طلب تقرير فرع خارج الصلاحية يُرفض صراحة.
        if ($request->filled('branch')) {
            abort_unless($this->scoped($request, Branch::query(), 'id')->whereKey($request->integer('branch'))->exists(), 404);
        }
        $q = $this->scoped($request, Order::whereBetween('business_date', [$from, $to]))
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
            'from' => $from, 'to' => $to, 's' => $summary, 'branches' => $this->scoped($request, Branch::orderBy('id'), 'id')->get(),
            'days' => (clone $q)->selectRaw('business_date, count(*) as n')->groupBy('business_date')->orderByDesc('business_date')->limit(62)->get(),
            'notifications' => $this->scoped($request, DB::table('notifications')->join('orders', 'orders.id', '=', 'notifications.order_id'), 'orders.branch_id')
                ->when($request->integer('branch'), fn ($q, $b) => $q->where('orders.branch_id', $b))
                ->whereBetween('notifications.created_at', [$from, Carbon::parse($to)->addDay()])
                ->selectRaw('notifications.channel, notifications.status, count(*) as n')
                ->groupBy('notifications.channel', 'notifications.status')->get(),
        ]);
    }

    public function reportsCsv(Request $request)
    {
        [$q] = $this->reportQuery($request);
        // تُجلب قبل البث: سياق المنشأة مضبوط على هذا الطلب.
        $rows = $q->orderBy('id')->limit(20000)->get();
        $names = $this->scoped($request, Branch::query(), 'id')->pluck('name', 'id');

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
            'avg' => $this->scoped($request, DB::table('ratings'))->avg('stars'),
            'ratings' => $this->scoped($request, DB::table('ratings'), 'ratings.branch_id')->join('orders', 'orders.id', '=', 'ratings.order_id')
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
        if (! empty($d['password'])) {
            // تبقى هذه الجلسة وحدها؛ كل ما عداها يُلغى الآن.
            $request->session()->regenerate();
            Sessions::revoke($user, $request->session()->getId());
            $request->session()->put(['sv' => $user->session_version, 'password_hash_web' => $user->getAuthPassword()]);
        }

        return back()->with('ok', 'حُفظ.');
    }
}
