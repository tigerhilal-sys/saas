<?php

namespace App\Jobs;

use App\Models\PosConnection;
use App\Models\Tenant;
use App\Pos\Hub;
use App\Pos\Providers;
use App\Services\Access;
use App\Support\Tenancy;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** مهمة مستقلة لكل اتصال: تعطل مزود لا يوقف البقية. */
class PollPosConnection implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 120;

    public function __construct(public string $tenantId, public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(Hub $hub): void
    {
        Tenancy::run($this->tenantId, function () use ($hub) {
            $c = PosConnection::find($this->connectionId);
            $tenant = Tenant::findOrFail($this->tenantId);
            if (! $c || in_array($c->status, ['disabled', 'disconnected'], true)
                || ! Access::operational($tenant) || ! Providers::usable($tenant, $c->provider)) {
                return;
            }
            try {
                $result = Hub::make($c->provider)->poll($c);
                foreach ($result['orders'] as $order) {
                    $hub->ingest($c, $order);
                }
                $c->update(['cursor' => $result['cursor']]);
                $hub->succeeded($c);
            } catch (\Throwable $e) {
                $hub->failed($c, $e);
            }
        });
    }
}
