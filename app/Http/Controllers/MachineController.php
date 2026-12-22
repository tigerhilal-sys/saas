<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPosEvent;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PosConnection;
use App\Models\Tenant;
use App\Payments\Gateways;
use App\Payments\InvalidSignature;
use App\Pos\Hub;
use App\Pos\NormalizedOrder;
use App\Pos\Providers;
use App\Services\Access;
use App\Services\Billing;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MachineController
{
    public function payment(Request $request, string $driver, Billing $billing)
    {
        Tenancy::set(null);
        abort_unless(isset(Gateways::available()[$driver]) && PaymentGateway::where('driver', $driver)->exists(), 404);
        try {
            $event = Gateways::make($driver)->webhook($request);
        } catch (InvalidSignature) {
            Log::warning('payment webhook: invalid signature', ['gateway' => $driver, 'ip' => $request->ip()]);

            return response()->json(['message' => 'invalid signature'], 401);
        }
        PaymentGateway::where('driver', $driver)->update(['last_webhook_at' => now()]);

        $tenantId = ($event['reference'] ? Tenancy::lookup('hc_lookup_payment', $event['reference']) : null)
            ?? ($event['gateway_id'] ? Tenancy::lookup('hc_lookup_gateway_payment', $event['gateway_id']) : null);
        $key = ['gateway' => $driver, 'event_key' => $event['event']];
        DB::table('payment_webhooks')->insertOrIgnore($key + ['signature_ok' => true, 'reference' => $event['reference']]);
        if (DB::table('payment_webhooks')->where($key)->value('result') === 'paid') {
            return response()->json(['message' => 'duplicate']);
        }
        if (! $tenantId) {
            return response()->json(['message' => 'unknown reference'], 202);
        }

        $status = Tenancy::run($tenantId, function () use ($event, $driver, $billing) {
            $payment = Payment::where('gateway', $driver)->where(fn ($q) => $q->where('reference', $event['reference'])
                ->orWhere('gateway_payment_id', $event['gateway_id']))->first();

            return $payment ? $billing->settle($payment) : 'unknown';
        });
        DB::table('payment_webhooks')->where($key)->update(['result' => $status]);

        // غير محسوم بعد: نطلب من البوابة إعادة الإرسال.
        return response()->json(['status' => $status], in_array($status, ['pending', 'created'], true) ? 503 : 200);
    }

    public function pos(Request $request, string $publicId)
    {
        $tenantId = Tenancy::lookup('hc_lookup_pos', $publicId);
        abort_unless($tenantId !== null, 404);
        Tenancy::set($tenantId);
        $c = PosConnection::where('public_id', $publicId)->firstOrFail();
        abort_if(in_array($c->status, ['disabled', 'disconnected'], true), 403);
        abort_unless(Providers::usable(Tenant::findOrFail($tenantId), $c->provider), 403);
        $connector = Hub::make($c->provider);
        if (! $connector->verify($request, $c)) {
            return response()->json(['message' => 'invalid signature'], 401);
        }
        $payload = json_decode($request->getContent(), true);
        abort_unless(is_array($payload) && strlen($request->getContent()) <= 262144, 422);
        if (! Access::operational(Tenant::findOrFail($tenantId))) {
            return response()->json(['message' => 'subscription inactive'], 402);
        }
        $dedupe = $connector->dedupeKey($request);
        $inserted = DB::table('pos_events')->insertOrIgnore([
            'tenant_id' => $tenantId, 'connection_id' => $c->id, 'dedupe_key' => $dedupe, 'payload' => json_encode($payload),
        ]);
        if ($inserted) {
            $id = DB::table('pos_events')->where('connection_id', $c->id)->where('dedupe_key', $dedupe)->value('id');
            ProcessPosEvent::dispatch($tenantId, $id);
        }

        return response()->json(['accepted' => true, 'duplicate' => ! $inserted], 202);
    }

    /** يصادق مفتاح API ويضبط المنشأة. */
    private function connection(Request $request): PosConnection
    {
        $hash = hash('sha256', (string) $request->bearerToken());
        $tenantId = Tenancy::lookup('hc_lookup_api_key', $hash);
        abort_unless($tenantId !== null, 401, 'invalid api key');
        Tenancy::set($tenantId);
        $c = PosConnection::where('api_key_hash', $hash)->firstOrFail();
        abort_if(in_array($c->status, ['disabled', 'disconnected'], true), 403, 'connection disabled');
        $tenant = Tenant::findOrFail($tenantId);
        abort_unless(Access::operational($tenant), 402, 'subscription inactive');
        abort_unless(Providers::usable($tenant, $c->provider), 403, 'integration not available');

        return $c;
    }

    public function ping(Request $request)
    {
        $c = $this->connection($request);
        (new Hub)->succeeded($c);

        return response()->json(['ok' => true]);
    }

    public function store(Request $request, Hub $hub)
    {
        $c = $this->connection($request);
        $d = $request->validate([
            'external_id' => ['required', 'string', 'max:100'], 'number' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'in:received,preparing,ready'], 'customer.phone' => ['nullable', 'string', 'max:20'],
            'customer.name' => ['nullable', 'string', 'max:80'], 'items' => ['nullable', 'array', 'max:50'],
            'items.*.name' => ['required', 'string', 'max:100'], 'items.*.qty' => ['nullable', 'integer', 'min:1', 'max:999'],
        ]);
        $existed = Order::where('pos_connection_id', $c->id)->where('external_id', $d['external_id'])->exists();
        $items = isset($d['items']) ? array_map(fn ($i) => ['name' => $i['name'], 'qty' => (int) ($i['qty'] ?? 1)], $d['items']) : null;
        $order = $hub->ingest($c, new NormalizedOrder($d['external_id'], $d['number'] ?? null, $d['status'] ?? null,
            $d['customer']['phone'] ?? null, $d['customer']['name'] ?? null, $items));
        $hub->succeeded($c);

        return response()->json($this->present($order), $existed ? 200 : 201);
    }

    public function show(Request $request, string $externalId)
    {
        $c = $this->connection($request);

        return response()->json($this->present(Order::where('pos_connection_id', $c->id)->where('external_id', $externalId)->firstOrFail()));
    }

    public function status(Request $request, string $externalId, Hub $hub)
    {
        $c = $this->connection($request);
        $d = $request->validate(['status' => ['required', 'in:preparing,ready,delivered,cancelled']]);
        $order = Order::where('pos_connection_id', $c->id)->where('external_id', $externalId)->firstOrFail();
        $order = $hub->ingest($c, new NormalizedOrder($externalId, $order->number, $d['status']));
        $hub->succeeded($c);

        return response()->json($this->present($order));
    }

    private function present(Order $o): array
    {
        return ['external_id' => $o->external_id, 'number' => $o->number, 'status' => $o->status, 'tracking_url' => $o->trackingUrl()];
    }
}
