<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Access;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BillingTest extends TestCase
{
    private function sub(object $t): ?Subscription
    {
        $this->inTenant($t);

        return Subscription::first();
    }

    private function webhook(Payment $p, string $id = 'evt-1', ?string $secret = null)
    {
        $body = json_encode(['id' => $id, 'reference' => $p->reference]);

        return $this->call('POST', '/webhooks/payments/simulator', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIMULATOR_SIGNATURE' => hash_hmac('sha256', $body, $secret ?? 'sim-secret'),
        ], content: $body);
    }

    public function test_04_plan_quotes_and_unpublished_prices_block_checkout(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        Settings::set('pricing_published', false);
        $this->loginAs($t->owner)->get('/app/billing')->assertSee('لم تُنشر الأسعار')->assertDontSee('129.00');
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly'])->assertSessionHasErrors('plan');
        $this->get('/')->assertSee('تُعلن الأسعار قريبًا');
        Settings::set('pricing_published', true);
        $this->loginAs($t->owner)->get('/app/billing')->assertSee('129.00');
        $this->get('/')->assertSee('<b>59</b>', false);
    }

    public function test_05_successful_payment_activates_after_server_verification_and_issues_tax_invoice(): void
    {
        $this->simulatorGateway();
        Settings::set('seller_vat_number', '300000000000003');
        $t = $this->makeTenant();

        $p = $this->pay($t);
        $this->assertSame('paid', $p->status);
        $this->assertSame([12900, 1935, 14835], [$p->net, $p->vat, $p->total]);
        $sub = $this->sub($t);
        $this->assertSame('active', $sub->status);
        // الاشتراك أثناء التجربة لا يُهدر أيامها.
        $this->assertTrue($sub->ends_at->equalTo($t->tenant->trial_ends_at->copy()->addMonthNoOverflow()));
        $invoice = Invoice::sole();
        $this->assertTrue($invoice->is_tax_invoice);
        $this->assertSame(14835, $invoice->total);
        $tlv = base64_decode($invoice->qr);
        $this->assertStringContainsString('300000000000003', $tlv);
        $this->assertStringContainsString('148.35', $tlv);
        $this->loginAs($t->owner)->get('/app/billing/invoices/'.$invoice->id)->assertOk()->assertSee('فاتورة ضريبية مبسطة');
    }

    public function test_05b_no_vat_without_registration_and_return_url_alone_proves_nothing(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('basic')->id, 'period' => 'yearly']);
        $this->inTenant($t);
        $p = Payment::sole();
        $this->assertSame([0, 52900], [$p->vat, $p->total]);
        // زيارة رابط الرجوع بلا دفع، حتى بمعاملات تدّعي النجاح، لا تفعّل شيئًا.
        $this->loginAs($t->owner)->get("/app/billing/return/{$p->reference}?status=paid&result=paid")->assertRedirect('/app/billing');
        $this->assertNull($this->sub($t));
        $this->assertSame('pending', $p->fresh()->status);
    }

    public function test_06_failed_payment_changes_nothing(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $p = $this->pay($t, result: 'failed');
        $this->assertSame('failed', $p->status);
        $this->assertNull($this->sub($t));
        $this->assertSame(0, Invoice::count());
    }

    public function test_07_repeated_and_forged_webhooks(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly']);
        $this->inTenant($t);
        $p = Payment::sole();
        \App\Payments\Simulator::decide($p, 'paid');

        $this->webhook($p, secret: 'wrong')->assertStatus(401);
        $this->assertNull($this->sub($t));

        $this->webhook($p)->assertOk()->assertJson(['status' => 'paid']);
        $ends = $this->sub($t)->ends_at;
        $this->webhook($p)->assertOk()->assertJson(['message' => 'duplicate']);
        $this->webhook($p, 'evt-2')->assertOk();
        $this->inTenant($t);
        app(\App\Services\Billing::class)->settle($p->fresh());

        $this->assertTrue($this->sub($t)->ends_at->equalTo($ends), 'لا تمديد مكرر');
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, DB::table('subscription_events')->where('type', 'new')->count());
    }

    public function test_07b_amount_mismatch_is_held_for_review(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly']);
        $this->inTenant($t);
        $p = Payment::sole();
        \App\Payments\Simulator::decide($p, 'paid', 100);
        $this->webhook($p)->assertOk()->assertJson(['status' => 'review']);
        $this->assertNull($this->sub($t));
        $this->assertSame(0, Invoice::count());
    }

    public function test_08_cancel_keeps_service_until_period_end_then_stops(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->pay($t);
        $this->loginAs($t->owner)->post('/app/billing/cancel')->assertRedirect();
        $this->assertTrue($this->sub($t)->cancel_at_period_end);
        $this->travel(45)->days();
        $this->assertSame('active', Access::state($t->tenant->fresh()));
        $this->travel(20)->days();
        $this->inTenant($t);
        $this->assertSame('expired', Access::state($t->tenant->fresh()), 'لا فترة سماح لمن ألغى');
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->assertSame('canceled', $this->sub($t)->status);
    }

    public function test_09_renewal_extends_from_current_end_and_grace_applies(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->pay($t);
        $first = $this->sub($t)->ends_at;
        $this->travelTo($first->copy()->addDays(2));
        $this->inTenant($t);
        $this->assertSame('grace', Access::state($t->tenant->fresh()));
        $p = $this->pay($t);
        $this->assertSame('renew', $p->purpose);
        $this->assertTrue($this->sub($t)->ends_at->equalTo($first->copy()->addMonthNoOverflow()));
        $this->travel(60)->days();
        $this->assertSame('expired', Access::state($t->tenant->fresh()));
    }

    public function test_09b_auto_renew_only_with_consent_and_failures_are_handled(): void
    {
        $this->simulatorGateway();
        $consent = $this->makeTenant();
        $noConsent = $this->makeTenant();
        $this->pay($consent, extra: ['auto_renew' => '1']);
        $this->pay($noConsent);
        $first = $this->sub($consent)->ends_at;
        $other = $this->sub($noConsent)->ends_at;
        $this->assertTrue($this->sub($consent)->auto_renew);
        $this->assertFalse($this->sub($noConsent)->auto_renew);

        $this->travelTo($first->copy()->subHours(5));
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->assertTrue($this->sub($consent)->ends_at->greaterThan($first));
        $this->assertTrue($this->sub($noConsent)->ends_at->equalTo($other));

        $this->sub($consent)->update(['card_token' => 'simtok_declined']);
        $second = $this->sub($consent)->ends_at;
        $this->travelTo($second->copy()->subHours(5));
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->artisan('hader:tick billing')->assertSuccessful();
        $this->assertSame(1, $this->sub($consent)->renew_failures, 'محاولة واحدة في اليوم');
        $this->assertTrue($this->sub($consent)->ends_at->equalTo($second));
    }

    public function test_upgrade_credits_unused_time_and_downgrade_waits_for_renewal(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->travel(31)->days();
        $this->pay($t, 'basic');
        $this->travel(15)->days();
        $up = $this->pay($t, 'pro');
        $this->assertSame('upgrade', $up->purpose);
        $this->assertTrue($up->credit > 2500 && $up->credit < 3300, "credit={$up->credit}");
        $this->assertSame(12900 - $up->credit, $up->total);
        $this->assertSame($this->plan('pro')->id, $this->sub($t)->plan_id);

        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('basic')->id, 'period' => 'monthly'])
            ->assertRedirect(route('app.billing', ['done' => 'downgrade']));
        $this->assertSame($this->plan('pro')->id, $this->sub($t)->plan_id);
        $this->assertSame($this->plan('basic')->id, $this->sub($t)->next_plan_id);
    }

    public function test_downgrade_refused_when_usage_exceeds_limits(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->pay($t, 'pro');
        $this->loginAs($t->owner)->post('/app/branches', ['name' => 'ثانٍ', 'city' => 'الرياض'])->assertSessionHasNoErrors();
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('basic')->id, 'period' => 'monthly'])->assertSessionHasErrors('plan');
    }

    public function test_coupons_and_automatic_promotions(): void
    {
        $this->simulatorGateway();
        Coupon::on('platform')->create(['code' => 'WELCOME20', 'type' => 'percent', 'value' => 20, 'max_redemptions' => 1]);
        Coupon::on('platform')->create(['code' => 'PROMO', 'type' => 'fixed', 'value' => 1000, 'auto_apply' => true, 'period' => 'monthly']);
        Coupon::on('platform')->create(['code' => 'FREE', 'type' => 'percent', 'value' => 100]);
        $a = $this->makeTenant();
        $b = $this->makeTenant();
        $this->assertSame(10320, $this->pay($a, extra: ['coupon' => 'welcome20'])->total);
        $this->loginAs($b->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly', 'coupon' => 'WELCOME20'])
            ->assertSessionHasErrors('coupon');
        $this->assertSame(11900, $this->pay($b)->total, 'العرض التلقائي');
        $free = $this->pay($this->makeTenant(), 'basic', 'monthly', extra: ['coupon' => 'FREE']);
        $this->assertSame(['paid', 0], [$free->status, $free->total]);
    }

    public function test_sms_pack_adds_credits(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/billing/sms')->assertRedirect();
        $this->inTenant($t);
        $p = Payment::sole();
        $this->loginAs($t->owner)->post('/app/billing/simulator/'.$p->reference, ['result' => 'paid']);
        $this->loginAs($t->owner)->get('/app/billing/return/'.$p->reference);
        $this->assertSame(500, $t->tenant->fresh()->sms_credits);
    }

    public function test_sms_pack_is_not_sold_while_sms_is_not_configured(): void
    {
        config(['hader.sms.driver' => 'none']);
        \App\Support\Settings::set('pricing_published', true);
        $t = $this->makeTenant();
        $this->loginAs($t->owner)->post('/app/billing/sms')->assertSessionHasErrors('plan');
        $this->loginAs($t->owner)->get('/app/billing')->assertOk()->assertDontSee('/app/billing/sms');
    }

    public function test_credit_never_exceeds_what_was_paid_when_subscribing_during_trial(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $trialEnd = $t->tenant->trial_ends_at;
        $this->pay($t, 'pro');
        $up = $this->pay($t, 'enterprise');

        $this->assertSame('upgrade', $up->purpose);
        $this->assertSame(12900, $up->credit);
        $this->assertSame(39900 - 12900, $up->total);
        // الترقية أثناء التجربة لا تأكل أيامها.
        $this->assertTrue($this->sub($t)->starts_at->equalTo($trialEnd));
        $this->assertTrue($this->sub($t)->ends_at->equalTo($trialEnd->copy()->addMonthNoOverflow()));
    }

    public function test_upgrade_is_refused_rather_than_silently_dropping_leftover_credit(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->travel(31)->days();
        $this->pay($t, 'basic', 'yearly');
        $this->travel(5)->days();
        $this->loginAs($t->owner)->post('/app/billing/checkout', ['plan' => $this->plan('pro')->id, 'period' => 'monthly'])
            ->assertSessionHasErrors('plan');
        $up = $this->pay($t, 'pro', 'yearly');
        $this->assertSame('paid', $up->status);
        $this->assertSame(129000 - $up->credit, $up->total);
    }

    public function test_paying_after_an_extended_trial_starts_a_fresh_period(): void
    {
        $this->simulatorGateway();
        $t = $this->makeTenant();
        $this->travel(31)->days();
        $this->pay($t, 'basic');
        $this->travel(90)->days();
        $this->inTenant($t);
        $t->tenant->update(['trial_ends_at' => now()->addDays(7)]);
        $p = $this->pay($t, 'basic');
        $this->assertSame('new', $p->purpose);
        $this->assertTrue($this->sub($t)->ends_at->isFuture());
    }
}
