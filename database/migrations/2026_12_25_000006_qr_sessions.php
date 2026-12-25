<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** جلسات ربط الجوال من رمز الستاند، ومنع تكرار الإشعار لنفس الحدث. إضافة فقط. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE qr_sessions (
            id bigserial PRIMARY KEY,
            public_id uuid NOT NULL DEFAULT gen_random_uuid() UNIQUE,
            tenant_id uuid NOT NULL,
            branch_id bigint NOT NULL,
            order_id bigint NOT NULL,
            status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'claimed', 'expired')),
            expires_at timestamptz NOT NULL,
            claimed_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE CASCADE,
            FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE CASCADE
        );
        -- ستاند واحد لكل فرع: جلسة فعّالة واحدة على الأكثر.
        CREATE UNIQUE INDEX qr_sessions_one_active ON qr_sessions (branch_id) WHERE status = 'active';
        CREATE INDEX qr_sessions_order ON qr_sessions (order_id);

        ALTER TABLE qr_sessions ENABLE ROW LEVEL SECURITY;
        CREATE POLICY tenant_isolation ON qr_sessions TO hc_app
            USING (tenant_id = hc_tenant()) WITH CHECK (tenant_id = hc_tenant());
        CREATE POLICY branch_scope ON qr_sessions AS RESTRICTIVE TO hc_app
            USING (hc_branch() IS NULL OR branch_id = hc_branch())
            WITH CHECK (hc_branch() IS NULL OR branch_id = hc_branch());
        GRANT SELECT, INSERT, UPDATE, DELETE ON qr_sessions TO hc_app;
        GRANT USAGE, SELECT ON SEQUENCE qr_sessions_id_seq TO hc_app;

        -- حدث الإشعار (called:2، ready …): إشعار واحد لكل حدث وقناة.
        ALTER TABLE notifications ADD COLUMN event text;
        CREATE UNIQUE INDEX notifications_once ON notifications (order_id, channel, event);
        SQL);
    }
};
