<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // كل جدول تشغيلي يحمل tenant_id، والمراجع بينها مركبة (tenant_id, id)
        // لأن فحوص المفاتيح الأجنبية لا تمر على RLS.
        DB::unprepared(<<<'SQL'
        CREATE TABLE tenants (
            id uuid PRIMARY KEY,
            name text NOT NULL,
            trade_name text NOT NULL,
            activity_type text NOT NULL,
            contact_email text NOT NULL,
            contact_phone text NOT NULL,
            status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','active','suspended')),
            verified_at timestamptz,
            trial_starts_at timestamptz,
            trial_ends_at timestamptz,
            terms_accepted_at timestamptz,
            onboarded_at timestamptz,
            settings jsonb NOT NULL DEFAULT '{}',
            sms_credits integer NOT NULL DEFAULT 0 CHECK (sms_credits >= 0),
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        );

        -- تبقى بعد حذف المنشأة لمنع تكرار التجربة. القيم مختزلة بـ HMAC ولا تحوي بيانات صريحة.
        CREATE TABLE trial_claims (
            fingerprint text PRIMARY KEY,
            kind text NOT NULL,
            tenant_id uuid,
            created_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE branches (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            name text NOT NULL,
            city text NOT NULL,
            public_token text NOT NULL UNIQUE,
            screen_token text NOT NULL UNIQUE,
            is_active boolean NOT NULL DEFAULT true,
            counter_date date,
            counter_value integer NOT NULL DEFAULT 0,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (tenant_id, id)
        );

        CREATE TABLE users (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            branch_id bigint,
            name text NOT NULL,
            email text NOT NULL,
            phone text,
            password text NOT NULL,
            role text NOT NULL CHECK (role IN ('owner','manager','cashier','kitchen')),
            is_active boolean NOT NULL DEFAULT true,
            remember_token text,
            last_login_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (tenant_id, id),
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
        );
        CREATE UNIQUE INDEX users_email ON users (lower(email));

        CREATE TABLE customers (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            phone text NOT NULL,
            phone_hash text NOT NULL,
            name text,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (tenant_id, id),
            UNIQUE (tenant_id, phone_hash)
        );

        CREATE TABLE pos_connections (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            branch_id bigint NOT NULL,
            provider text NOT NULL,
            public_id uuid NOT NULL UNIQUE,
            status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','connected','error','disabled')),
            credentials text,
            api_key_hash text UNIQUE,
            settings jsonb NOT NULL DEFAULT '{}',
            cursor text,
            failures integer NOT NULL DEFAULT 0,
            last_success_at timestamptz,
            last_error text,
            last_error_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (tenant_id, id),
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE CASCADE
        );

        CREATE TABLE orders (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            branch_id bigint NOT NULL,
            customer_id bigint,
            pos_connection_id bigint,
            external_id text,
            number text NOT NULL,
            business_date date NOT NULL,
            source text NOT NULL CHECK (source IN ('manual','pos','api')),
            status text NOT NULL DEFAULT 'received'
                CHECK (status IN ('received','preparing','ready','called','delivered','cancelled')),
            items jsonb,
            tracking_hash text NOT NULL UNIQUE,
            call_count integer NOT NULL DEFAULT 0,
            received_at timestamptz NOT NULL DEFAULT now(),
            preparing_at timestamptz,
            ready_at timestamptz,
            called_at timestamptz,
            last_called_at timestamptz,
            delivered_at timestamptz,
            cancelled_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (tenant_id, id),
            UNIQUE (branch_id, business_date, number),
            UNIQUE (pos_connection_id, external_id),
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE CASCADE,
            FOREIGN KEY (tenant_id, customer_id) REFERENCES customers (tenant_id, id),
            FOREIGN KEY (tenant_id, pos_connection_id) REFERENCES pos_connections (tenant_id, id)
        );
        CREATE INDEX orders_board ON orders (tenant_id, branch_id, status, received_at);
        CREATE INDEX orders_date ON orders (tenant_id, business_date);

        CREATE TABLE order_events (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL,
            order_id bigint NOT NULL,
            user_id bigint,
            type text NOT NULL,
            meta jsonb NOT NULL DEFAULT '{}',
            created_at timestamptz NOT NULL DEFAULT now(),
            FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE CASCADE
        );
        CREATE INDEX order_events_order ON order_events (order_id);

        CREATE TABLE notifications (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL,
            order_id bigint NOT NULL,
            channel text NOT NULL CHECK (channel IN ('push','sms')),
            status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','failed','skipped')),
            detail text,
            created_at timestamptz NOT NULL DEFAULT now(),
            sent_at timestamptz,
            FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE CASCADE
        );
        CREATE INDEX notifications_order ON notifications (order_id);
        CREATE INDEX notifications_sms ON notifications (tenant_id, channel, created_at);

        CREATE TABLE push_subscriptions (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL,
            order_id bigint NOT NULL,
            endpoint text NOT NULL,
            public_key text NOT NULL,
            auth_token text NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (order_id, endpoint),
            FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE CASCADE
        );

        CREATE TABLE ratings (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL,
            order_id bigint NOT NULL UNIQUE,
            branch_id bigint NOT NULL,
            stars smallint NOT NULL CHECK (stars BETWEEN 1 AND 5),
            comment text,
            created_at timestamptz NOT NULL DEFAULT now(),
            FOREIGN KEY (tenant_id, order_id) REFERENCES orders (tenant_id, id) ON DELETE CASCADE,
            FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE CASCADE
        );

        CREATE TABLE pos_events (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL,
            connection_id bigint NOT NULL,
            dedupe_key text NOT NULL,
            payload jsonb NOT NULL,
            status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','processed','ignored','failed')),
            error text,
            created_at timestamptz NOT NULL DEFAULT now(),
            processed_at timestamptz,
            UNIQUE (connection_id, dedupe_key),
            FOREIGN KEY (tenant_id, connection_id) REFERENCES pos_connections (tenant_id, id) ON DELETE CASCADE
        );

        CREATE TABLE verification_codes (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
            user_id bigint NOT NULL,
            purpose text NOT NULL,
            code_hash text NOT NULL,
            attempts smallint NOT NULL DEFAULT 0,
            expires_at timestamptz NOT NULL,
            created_at timestamptz NOT NULL DEFAULT now(),
            FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id) ON DELETE CASCADE
        );
        SQL);
    }
};
