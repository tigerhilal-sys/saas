<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Order;
use App\Services\Orders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends TenantController
{
    public function __construct(private Orders $orders) {}

    /** RLS يحجب منشآت أخرى؛ وهذا يحجب فروعًا لا تخص الموظف. */
    private function find(Request $request, int $id): Order
    {
        $order = Order::findOrFail($id);
        abort_unless($this->branchesFor($request)->contains('id', $order->branch_id), 404);

        return $order;
    }

    private function boardData(Request $request, array $statuses): array
    {
        $branch = $this->currentBranch($request);
        $rows = Order::where('branch_id', $branch->id)->whereIn('status', $statuses)
            ->where('created_at', '>', now()->subHours(24))->orderBy('received_at')->limit(300)->get();
        $notes = DB::table('notifications')->whereIn('order_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('order_id');

        $qr = DB::table('qr_sessions')->whereIn('order_id', $rows->pluck('id'))->orderBy('id')
            ->selectRaw("order_id, status = 'claimed' as claimed, status = 'active' and expires_at > clock_timestamp() as open")
            ->get()->groupBy('order_id');

        return ['branch' => $branch, 'groups' => $rows->groupBy('status'), 'statuses' => $statuses, 'notes' => $notes, 'qr' => $qr];
    }

    public function index(Request $request)
    {
        return view('app.orders', $this->boardData($request, ['received', 'preparing', 'ready', 'called']) + ['branches' => $this->branchesFor($request)]);
    }

    public function board(Request $request)
    {
        return view('app.partials.board', $this->boardData($request, ['received', 'preparing', 'ready', 'called']));
    }

    public function kitchen(Request $request)
    {
        return view('app.kitchen', $this->boardData($request, ['received', 'preparing']) + ['branches' => $this->branchesFor($request)]);
    }

    public function kitchenBoard(Request $request)
    {
        return view('app.partials.board', $this->boardData($request, ['received', 'preparing']) + ['kitchen' => true]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'branch' => ['required', 'integer'], 'number' => ['nullable', 'string', 'max:20', 'regex:/^[\pL\pN\- ]+$/u'],
            'phone' => ['nullable', 'string', 'max:20', fn ($a, $v, $fail) => saudi_phone($v) ?: $fail('رقم الجوال غير صحيح.')],
        ]);
        $branch = $this->branchesFor($request)->firstWhere('id', (int) $d['branch']) ?? abort(404);
        $order = $this->orders->create($this->tenant($request), $branch, [
            'source' => 'manual', 'number' => $d['number'] ?? null, 'phone' => $d['phone'] ?? null,
        ]);

        return $request->expectsJson()
            ? response()->json(['id' => $order->id, 'number' => $order->number, 'url' => route('app.orders.show', $order->id)])
            : redirect()->route('app.orders.show', $order->id);
    }

    public function show(Request $request, int $id)
    {
        $order = $this->find($request, $id);

        return view('app.order', [
            'order' => $order,
            'events' => DB::table('order_events')->where('order_id', $order->id)->orderBy('id')->get(),
            'notes' => DB::table('notifications')->where('order_id', $order->id)->orderBy('id')->get(),
        ]);
    }

    public function status(Request $request, int $id)
    {
        $d = $request->validate(['status' => ['required', 'in:preparing,ready,delivered,cancelled']]);
        $order = $this->find($request, $id);
        // المطبخ يجهّز فقط؛ لا يسلّم ولا يلغي.
        abort_if($request->user()->hasRole('kitchen') && ! in_array($d['status'], ['preparing', 'ready'], true), 403);
        $this->orders->transition($order, $d['status']);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back();
    }

    public function call(Request $request, int $id)
    {
        $order = $this->find($request, $id);
        $this->orders->call($this->tenant($request), $order);
        $message = "نودي الطلب {$order->number}.";

        return $request->expectsJson() ? response()->json(['ok' => true, 'message' => $message]) : back()->with('ok', $message);
    }

    public function screens(Request $request)
    {
        return view('app.screens', ['branches' => $this->branchesFor($request)]);
    }
}
