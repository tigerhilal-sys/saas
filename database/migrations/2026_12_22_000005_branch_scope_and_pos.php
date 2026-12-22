<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 1) عزل الفرع داخل المنشأة على مستوى PostgreSQL (app.branch_id / app.role / app.user_id).
 * 2) إبطال الجلسات: users.session_version.
 * 3) نموذج ربط الكاشير: موصلات تُفعّلها المنصة، وسجل اتصال لكل منشأة وفرع.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        ALTER TABLE users ADD COLUMN session_version integer NOT NULL DEFAULT 0;

        -- فارغ = بلا تقييد (المالك، المهام المجدولة، الصفحات العامة). 0 = لا فرع إطلاقًا.
        CREATE OR REPLACE FUNCTION hc_branch() RETURNS bigint LANGUAGE sql STABLE AS
            $$ SELECT nullif(current_setting('app.branch_id', true), '')::bigint $$;
        CREATE OR REPLACE FUNCTION hc_role() RETURNS text LANGUAGE sql STABLE AS
            $$ SELECT coalesce(current_setting('app.role', true), '') $$;
        CREATE OR REPLACE FUNCTION hc_user() RETURNS bigint LANGUAGE sql STABLE AS
            $$ SELECT nullif(current_setting('app.user_id', true), '')::bigint $$;

        -- سياسات مقيِّدة: تُضاف فوق عزل المنشأة (AND) ولا توسّعه.
        CREATE POLICY branch_scope ON branches AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR id = hc_branch());
        CREATE POLICY branch_scope ON orders AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch());
        CREATE POLICY branch_scope ON ratings AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch());
        CREATE POLICY branch_scope ON pos_connections AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch());

        -- الجداول التابعة ترث فرع أصلها (الاستعلام الفرعي نفسه خاضع للسياسة).
        CREATE POLICY branch_scope ON order_events AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id))
            WITH CHECK (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id));
        CREATE POLICY branch_scope ON notifications AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id))
            WITH CHECK (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id));
        CREATE POLICY branch_scope ON push_subscriptions AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id))
            WITH CHECK (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM orders o WHERE o.id = order_id));
        CREATE POLICY branch_scope ON pos_events AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM pos_connections c WHERE c.id = connection_id))
            WITH CHECK (hc_branch() IS NULL OR EXISTS (SELECT 1 FROM pos_connections c WHERE c.id = connection_id));

        -- موظفو الفرع فقط، وصف المستخدم نفسه دائمًا.
        CREATE POLICY branch_scope ON users AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch() OR id = hc_user())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch() OR (id = hc_user() AND branch_id IS NULL));

        -- غير المالك لا يمنح أدوارًا إدارية ولا ينقل نفسه، والكاشير والمطبخ لا يعدلون غيرهم.
        CREATE OR REPLACE FUNCTION hc_guard_users() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF hc_role() IN ('', 'owner') THEN
                RETURN coalesce(NEW, OLD);
            END IF;
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'permission denied: only the owner deletes users';
            END IF;
            IF TG_OP = 'INSERT' THEN
                IF hc_role() <> 'manager' OR NEW.role NOT IN ('cashier', 'kitchen') THEN
                    RAISE EXCEPTION 'permission denied: cannot create this user';
                END IF;
                RETURN NEW;
            END IF;
            IF OLD.id = hc_user() THEN
                IF NEW.role IS DISTINCT FROM OLD.role OR NEW.branch_id IS DISTINCT FROM OLD.branch_id
                    OR NEW.is_active IS DISTINCT FROM OLD.is_active THEN
                    RAISE EXCEPTION 'permission denied: cannot change own role or branch';
                END IF;
            ELSIF hc_role() <> 'manager' OR OLD.role NOT IN ('cashier', 'kitchen') OR NEW.role NOT IN ('cashier', 'kitchen') THEN
                RAISE EXCEPTION 'permission denied: cannot change this user';
            END IF;
            RETURN NEW;
        END $$;
        CREATE TRIGGER users_guard BEFORE INSERT OR UPDATE OR DELETE ON users FOR EACH ROW EXECUTE FUNCTION hc_guard_users();

        -- إعدادات المنشأة والفوترة للمالك وحده. (مشغّل لا سياسة: حتى يبقى SELECT FOR UPDATE متاحًا.)
        CREATE OR REPLACE FUNCTION hc_owner_only() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF hc_role() NOT IN ('', 'owner') THEN
                RAISE EXCEPTION 'permission denied: owner only on %', TG_TABLE_NAME;
            END IF;
            RETURN coalesce(NEW, OLD);
        END $$;
        CREATE TRIGGER tenants_owner_only BEFORE UPDATE OR DELETE ON tenants FOR EACH ROW EXECUTE FUNCTION hc_owner_only();
        CREATE TRIGGER subscriptions_owner_only BEFORE INSERT OR UPDATE ON subscriptions FOR EACH ROW EXECUTE FUNCTION hc_owner_only();
        CREATE TRIGGER payments_owner_only BEFORE INSERT OR UPDATE ON payments FOR EACH ROW EXECUTE FUNCTION hc_owner_only();
        CREATE POLICY owner_read ON payments AS RESTRICTIVE FOR SELECT TO hc_app USING (hc_role() IN ('', 'owner'));
        CREATE POLICY owner_read ON invoices AS RESTRICTIVE FOR SELECT TO hc_app USING (hc_role() IN ('', 'owner'));

        -- مدير مسجل بلا فرع: يُربط تلقائيًا إن كان للمنشأة فرع واحد، وإلا يبقى بلا وصول حتى يحدده المالك.
        UPDATE users u SET branch_id = (SELECT min(b.id) FROM branches b WHERE b.tenant_id = u.tenant_id)
            WHERE u.role = 'manager' AND u.branch_id IS NULL
              AND (SELECT count(*) FROM branches b WHERE b.tenant_id = u.tenant_id) = 1;

        -- ===== موصلات الكاشير على مستوى المنصة =====
        CREATE TABLE pos_providers (
            provider text PRIMARY KEY,
            is_enabled boolean NOT NULL DEFAULT false,
            mode text NOT NULL DEFAULT 'sandbox' CHECK (mode IN ('sandbox', 'production')),
            credentials text,
            updated_at timestamptz NOT NULL DEFAULT now()
        );
        INSERT INTO pos_providers (provider, is_enabled) VALUES
            ('custom', true), ('webhook', true), ('odoo', true), ('square', true);
        GRANT SELECT ON pos_providers TO hc_app;
        GRANT SELECT, INSERT, UPDATE ON pos_providers TO hc_platform;

        ALTER TABLE pos_connections DROP CONSTRAINT pos_connections_status_check;
        ALTER TABLE pos_connections ADD CONSTRAINT pos_connections_status_check
            CHECK (status IN ('pending', 'connected', 'error', 'disabled', 'disconnected'));

        -- سجل الاتصال: لا يحمل بيانات عملاء؛ الرسائل منقّاة في التطبيق.
        CREATE TABLE pos_connection_logs (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            branch_id bigint NOT NULL,
            connection_id bigint,
            provider text NOT NULL,
            event text NOT NULL,
            code text,
            message text,
            created_at timestamptz NOT NULL DEFAULT now(),
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE CASCADE,
            FOREIGN KEY (tenant_id, connection_id) REFERENCES pos_connections (tenant_id, id) ON DELETE SET NULL (connection_id)
        );
        CREATE INDEX pos_connection_logs_recent ON pos_connection_logs (tenant_id, id DESC);
        ALTER TABLE pos_connection_logs ENABLE ROW LEVEL SECURITY;
        CREATE POLICY tenant_isolation ON pos_connection_logs TO hc_app
            USING (tenant_id = hc_tenant()) WITH CHECK (tenant_id = hc_tenant());
        CREATE POLICY branch_scope ON pos_connection_logs AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch());
        GRANT SELECT, INSERT, DELETE ON pos_connection_logs TO hc_app;
        GRANT USAGE, SELECT ON SEQUENCE pos_connection_logs_id_seq TO hc_app;
        -- المنصة ترى الحدث ورمز الخطأ فقط، بلا نص.
        CREATE POLICY platform_read ON pos_connection_logs FOR SELECT TO hc_platform USING (true);
        GRANT SELECT (id, tenant_id, connection_id, provider, event, code, created_at) ON pos_connection_logs TO hc_platform;
        SQL);
    }
};
