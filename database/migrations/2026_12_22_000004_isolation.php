<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** جداول تشغيلية: لا يملك دور المنصة أي صلاحية عليها. */
    private const OPERATIONAL = [
        'customers', 'orders', 'order_events', 'notifications', 'push_subscriptions',
        'ratings', 'pos_events', 'verification_codes',
    ];

    /** جداول معزولة بالمنشأة وتقرأ المنصة منها ما يلزم إدارة الاشتراكات. */
    private const SHARED = [
        'users', 'branches', 'pos_connections', 'subscriptions', 'payments', 'invoices', 'subscription_events',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION hc_tenant() RETURNS uuid LANGUAGE sql STABLE AS
            $$ SELECT nullif(current_setting('app.tenant_id', true), '')::uuid $$;
        SQL);

        foreach ([...self::OPERATIONAL, ...self::SHARED] as $table) {
            DB::unprepared("
                ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON {$table} TO hc_app
                    USING (tenant_id = hc_tenant()) WITH CHECK (tenant_id = hc_tenant());
                GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO hc_app;
            ");
        }

        DB::unprepared(<<<'SQL'
        ALTER TABLE tenants ENABLE ROW LEVEL SECURITY;
        CREATE POLICY tenant_isolation ON tenants TO hc_app USING (id = hc_tenant()) WITH CHECK (id = hc_tenant());
        GRANT SELECT, INSERT, UPDATE, DELETE ON tenants TO hc_app;
        -- لا يُحذف من دور التطبيق إلا تسجيل لم يكتمل التحقق منه.
        CREATE POLICY pending_only ON tenants AS RESTRICTIVE FOR DELETE TO hc_app USING (status = 'pending');

        GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO hc_app;
        GRANT SELECT, INSERT, UPDATE, DELETE ON sessions, cache, cache_locks, jobs, failed_jobs TO hc_app;
        GRANT SELECT, INSERT ON trial_claims TO hc_app;
        GRANT SELECT ON plans, coupons, platform_settings, payment_gateways TO hc_app;
        GRANT UPDATE (last_success_at, last_error, last_error_at, last_webhook_at, updated_at) ON payment_gateways TO hc_app;
        GRANT SELECT, INSERT, UPDATE ON payment_webhooks TO hc_app;
        REVOKE DELETE ON subscriptions, payments, invoices, subscription_events FROM hc_app;
        REVOKE UPDATE ON invoices, subscription_events FROM hc_app;

        -- سجل التدقيق: إضافة وقراءة فقط.
        ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY;
        CREATE POLICY app_insert ON audit_logs FOR INSERT TO hc_app
            WITH CHECK (tenant_id IS NULL OR tenant_id = hc_tenant());
        CREATE POLICY app_read ON audit_logs FOR SELECT TO hc_app USING (tenant_id = hc_tenant());
        CREATE POLICY platform_insert ON audit_logs FOR INSERT TO hc_platform WITH CHECK (true);
        CREATE POLICY platform_read ON audit_logs FOR SELECT TO hc_platform USING (true);
        GRANT SELECT, INSERT ON audit_logs TO hc_app, hc_platform;
        GRANT USAGE, SELECT ON SEQUENCE audit_logs_id_seq TO hc_platform;

        -- ===== دور المنصة (لوحة المالك) =====
        GRANT SELECT, INSERT, UPDATE, DELETE ON platform_admins, platform_settings, plans, coupons, payment_gateways TO hc_platform;
        GRANT USAGE, SELECT ON SEQUENCE platform_admins_id_seq, plans_id_seq, coupons_id_seq, payment_gateways_id_seq TO hc_platform;
        GRANT SELECT ON payment_webhooks TO hc_platform;

        CREATE POLICY platform_read ON tenants FOR SELECT TO hc_platform USING (true);
        CREATE POLICY platform_update ON tenants FOR UPDATE TO hc_platform USING (true) WITH CHECK (true);
        GRANT SELECT (id, name, trade_name, activity_type, contact_email, contact_phone, status, verified_at,
                      trial_starts_at, trial_ends_at, onboarded_at, created_at) ON tenants TO hc_platform;
        GRANT UPDATE (status, trial_ends_at, updated_at) ON tenants TO hc_platform;

        CREATE POLICY platform_read ON subscriptions FOR SELECT TO hc_platform USING (true);
        CREATE POLICY platform_read ON payments FOR SELECT TO hc_platform USING (true);
        CREATE POLICY platform_read ON invoices FOR SELECT TO hc_platform USING (true);
        CREATE POLICY platform_read ON subscription_events FOR SELECT TO hc_platform USING (true);
        GRANT SELECT (id, tenant_id, plan_id, period, status, starts_at, ends_at, cancel_at_period_end, auto_renew, gateway, created_at)
            ON subscriptions TO hc_platform;
        GRANT SELECT ON payments, invoices, subscription_events TO hc_platform;

        -- أعمدة محددة فقط: لا رموز ولا مفاتيح ولا كلمات مرور.
        CREATE POLICY platform_read ON branches FOR SELECT TO hc_platform USING (true);
        GRANT SELECT (id, tenant_id, is_active, created_at) ON branches TO hc_platform;
        CREATE POLICY platform_read ON pos_connections FOR SELECT TO hc_platform USING (true);
        GRANT SELECT (id, tenant_id, provider, status, last_success_at, last_error_at, created_at) ON pos_connections TO hc_platform;
        -- من المستخدمين: مالك المنشأة وحده، للتواصل.
        CREATE POLICY platform_read ON users FOR SELECT TO hc_platform USING (role = 'owner');
        GRANT SELECT (id, tenant_id, name, email, phone, role) ON users TO hc_platform;

        -- مؤشرات مجمعة غير تعريفية: أعداد على مستوى المنصة كلها دون أي تفصيل لمنشأة.
        CREATE OR REPLACE FUNCTION hc_platform_usage() RETURNS TABLE (orders_30d bigint, calls_30d bigint)
            LANGUAGE sql SECURITY DEFINER SET search_path = public AS $$
            SELECT count(*), coalesce(sum(call_count), 0) FROM orders WHERE created_at > now() - interval '30 days'
        $$;
        REVOKE ALL ON FUNCTION hc_platform_usage() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION hc_platform_usage() TO hc_platform;
        SQL);

        // دوال ضيقة لتحديد المنشأة قبل ضبط السياق (دخول، رابط تتبع، مفتاح API، Webhook).
        $lookups = [
            'hc_lookup_login(p text)' => ['SELECT tenant_id FROM users WHERE lower(email) = lower(p)'],
            'hc_lookup_phone(p text)' => ['SELECT id FROM tenants WHERE contact_phone = p'],
            'hc_lookup_branch(p text)' => ['SELECT tenant_id FROM branches WHERE public_token = p AND is_active'],
            'hc_lookup_screen(p text)' => ['SELECT tenant_id FROM branches WHERE screen_token = p AND is_active'],
            'hc_lookup_tracking(p text)' => ['SELECT tenant_id FROM orders WHERE tracking_hash = p'],
            'hc_lookup_api_key(p text)' => ['SELECT tenant_id FROM pos_connections WHERE api_key_hash = p'],
            'hc_lookup_pos(p text)' => ['SELECT tenant_id FROM pos_connections WHERE public_id::text = p'],
            'hc_lookup_payment(p text)' => ['SELECT tenant_id FROM payments WHERE reference = p'],
            'hc_lookup_gateway_payment(p text)' => ['SELECT tenant_id FROM payments WHERE gateway_payment_id = p LIMIT 1'],
        ];
        foreach ($lookups as $signature => [$sql]) {
            $name = strtok($signature, '(');
            DB::unprepared("
                CREATE OR REPLACE FUNCTION {$signature} RETURNS uuid LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS \$\$ {$sql} \$\$;
                REVOKE ALL ON FUNCTION {$name}(text) FROM PUBLIC;
                GRANT EXECUTE ON FUNCTION {$name}(text) TO hc_app;
            ");
        }

        // للمهام المجدولة: معرّفات المنشآت فقط، بلا أي بيانات.
        DB::unprepared(<<<'SQL'
        CREATE OR REPLACE FUNCTION hc_tenant_ids() RETURNS SETOF uuid LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
            $$ SELECT id FROM tenants $$;
        REVOKE ALL ON FUNCTION hc_tenant_ids() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION hc_tenant_ids() TO hc_app;

        CREATE OR REPLACE FUNCTION hc_coupon_uses(p bigint) RETURNS bigint LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS
            $$ SELECT count(*) FROM payments WHERE coupon_id = p AND status = 'paid' $$;
        REVOKE ALL ON FUNCTION hc_coupon_uses(bigint) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION hc_coupon_uses(bigint) TO hc_app;

        -- الفواتير وسجل التدقيق غير قابلة للتعديل أو الحذف حتى لمالك الجداول.
        CREATE OR REPLACE FUNCTION hc_immutable() RETURNS trigger LANGUAGE plpgsql AS
            $$ BEGIN RAISE EXCEPTION '% is append-only', TG_TABLE_NAME; END $$;
        CREATE TRIGGER invoices_immutable BEFORE UPDATE OR DELETE ON invoices FOR EACH ROW EXECUTE FUNCTION hc_immutable();
        CREATE TRIGGER audit_immutable BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION hc_immutable();
        SQL);
    }
};
