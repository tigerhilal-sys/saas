<?php

namespace App\Jobs;

use App\Models\PosConnection;
use App\Models\Tenant;
use App\Pos\Hub;
use App\Pos\Providers;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProcessPosEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(public string $tenantId, public int $eventId) {}

    public function handle(Hub $hub): void
    {
        Tenancy::run($this->tenantId, function () use ($hub) {
            $event = DB::table('pos_events')->where('id', $this->eventId)->whereIn('status', ['queued', 'failed'])->first();
            $c = $event ? PosConnection::find($event->connection_id) : null;
            if (! $c || in_array($c->status, ['disabled', 'disconnected'], true)
                || ! Providers::usable(Tenant::findOrFail($this->tenantId), $c->provider)) {
                return;
            }
            $set = fn (string $status, ?string $error = null) => DB::table('pos_events')->where('id', $event->id)
                ->update(['status' => $status, 'error' => $error, 'processed_at' => now()]);
            try {
                $orders = Hub::make($c->provider)->parse(json_decode($event->payload, true), $c);
                foreach ($orders as $order) {
                    $hub->ingest($c, $order);
                }
                $set($orders ? 'processed' : 'ignored');
                // إشعار لا يخص هذا الفرع لا يثبت أن الربط يعمل.
                if ($orders) {
                    $hub->succeeded($c);
                }
            } catch (ValidationException $e) {
                $set('ignored', Str::limit($e->getMessage(), 300));
            } catch (\Throwable $e) {
                $set('failed', $hub->failed($c, $e));
                throw $e;
            }
        });
    }
}
