<?php

namespace App\Console\Commands;

use App\Jobs\PollPosConnection;
use App\Models\Payment;
use App\Models\PosConnection;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Pos\Hub;
use App\Services\Access;
use App\Services\Billing;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * المهام الدورية. تمر على المنشآت واحدة واحدة داخل سياقها؛ لا يوجد استعلام عابر للمنشآت.
 */
class Tick extends Command
{
    protected $signature = 'hader:tick {task : billing | payments | pos | prune}';

    protected $description = 'مهام حاضر نداء الدورية';

    public function handle(Billing $billing): int
    {
        $failed = 0;
        foreach (Tenancy::all() as $id) {
            try {
                Tenancy::run($id, fn () => match ($this->argument('task')) {
                    'billing' => $this->billing($billing, $id),
                    'payments' => $this->payments($billing),
                    'pos' => $this->pos($id),
                    'prune' => $this->prune($id),
                });
            } catch (\Throwable $e) {
                // تعطل منشأة لا يوقف البقية.
                report($e);
                $failed++;
            }
        }
        if ($this->argument('task') === 'prune') {
            DB::table('sessions')->where('last_activity', '<', now()->subDays(2)->timestamp)->delete();
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function billing(Billing $billing, string $id): void
    {
        $t = Tenant::find($id);
        if (! $t || $t->status !== 'active') {
            return;
        }
        $sub = Subscription::where('tenant_id', $id)->first();
        $state = Access::state($t, $sub);
        $days = Access::daysLeft($t);
        $marks = (array) Settings::get('reminder_days');

        if ($state === 'trial' && ! $sub && in_array($days, $marks, true)) {
            $this->once($billing, $id, "trial_reminder_{$days}", 'تنتهي تجربتك قريبًا',
                "بقي {$days} من أيام تجربة حاضر نداء. اختر باقتك من صفحة الاشتراك حتى لا تتوقف الخدمة.");
        }
        if ($state === 'expired' && ! $sub && $t->trial_ends_at) {
            $this->once($billing, $id, 'trial_ended', 'انتهت تجربتك المجانية', 'انتهت التجربة. بياناتك محفوظة؛ اختر باقة لاستئناف الخدمة.');
        }
        if (! $sub) {
            return;
        }
        $end = $sub->ends_at->toDateString();
        if ($state === 'active') {
            if ($sub->ends_at->lte(now()->addDay()) && $billing->autoRenew($t, $sub) === 'paid') {
                return;
            }
            if (! $sub->cancel_at_period_end && ! $sub->auto_renew && in_array($days, $marks, true)) {
                $this->once($billing, $id, "renew_reminder_{$end}_{$days}", 'اشتراكك ينتهي قريبًا', "بقي {$days} من أيام اشتراكك. جدّد من صفحة الاشتراك.");
            }

            return;
        }
        if ($state === 'grace') {
            if ($billing->autoRenew($t, $sub) === 'paid') {
                return;
            }
            $sub->update(['status' => 'past_due']);
            $this->once($billing, $id, "grace_{$end}", 'اشتراكك متأخر', "انتهت مدة اشتراكك. الخدمة مستمرة خلال فترة سماح {$days} يوم.");
        } elseif ($state === 'expired') {
            $sub->update(['status' => $sub->cancel_at_period_end ? 'canceled' : 'expired', 'auto_renew' => false]);
            $this->once($billing, $id, "expired_{$end}", 'انتهى اشتراكك', 'توقفت الخدمات المدفوعة. بياناتك محفوظة ويمكنك الاشتراك في أي وقت.');
        }
    }

    /** يرسل الإشعار مرة واحدة لكل مفتاح. */
    private function once(Billing $billing, string $tenantId, string $type, string $subject, string $body): void
    {
        if (! DB::table('subscription_events')->where('type', $type)->exists()) {
            $billing->event($tenantId, $type);
            $billing->notify($tenantId, $subject, $body);
        }
    }

    /** مطابقة المدفوعات المعلقة إن ضاع الإشعار. */
    private function payments(Billing $billing): void
    {
        foreach (Payment::where('status', 'pending')->get() as $p) {
            $status = $billing->settle($p);
            if ($status === 'pending' && $p->created_at->lt(now()->subDays(2))) {
                $p->update(['status' => 'expired']);
            }
        }
    }

    private function pos(string $id): void
    {
        foreach (PosConnection::whereNotIn('status', ['disabled', 'disconnected'])->get(['id', 'provider', 'settings', 'failures', 'last_error_at']) as $c) {
            if (! Hub::make($c->provider)->polls($c)) {
                continue;
            }
            // تباعد متزايد عند الفشل المتكرر (دقيقة لكل فشل).
            if ($c->failures && $c->last_error_at?->gt(now()->subMinutes($c->failures))) {
                continue;
            }
            PollPosConnection::dispatch($id, $c->id);
        }
    }

    private function prune(string $id): void
    {
        DB::table('verification_codes')->where('expires_at', '<', now()->subDay())->delete();
        DB::table('push_subscriptions')->where('created_at', '<', now()->subDays(3))->delete();
        DB::table('pos_events')->where('created_at', '<', now()->subDays(30))->delete();
        DB::table('pos_connection_logs')->where('created_at', '<', now()->subDays(90))->delete();
        Tenant::where('id', $id)->where('status', 'pending')->where('created_at', '<', now()->subHours(48))->delete();
    }
}
