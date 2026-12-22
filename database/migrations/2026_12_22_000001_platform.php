<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE platform_admins (
            id bigserial PRIMARY KEY,
            name text NOT NULL,
            email text NOT NULL,
            password text NOT NULL,
            totp_secret text,
            totp_confirmed_at timestamptz,
            totp_last_step bigint,
            is_active boolean NOT NULL DEFAULT true,
            last_login_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE UNIQUE INDEX platform_admins_email ON platform_admins (lower(email));

        CREATE TABLE platform_settings (
            key text PRIMARY KEY,
            value jsonb NOT NULL,
            updated_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE plans (
            id bigserial PRIMARY KEY,
            code text NOT NULL UNIQUE,
            name text NOT NULL,
            description text,
            price_monthly integer NOT NULL CHECK (price_monthly >= 0),
            price_yearly integer NOT NULL CHECK (price_yearly >= 0),
            max_branches integer NOT NULL CHECK (max_branches > 0),
            max_staff integer NOT NULL CHECK (max_staff > 0),
            max_orders_month integer CHECK (max_orders_month > 0),
            sms_month integer NOT NULL DEFAULT 0 CHECK (sms_month >= 0),
            features jsonb NOT NULL DEFAULT '{}',
            is_active boolean NOT NULL DEFAULT true,
            sort integer NOT NULL DEFAULT 0,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE coupons (
            id bigserial PRIMARY KEY,
            code text NOT NULL,
            description text,
            type text NOT NULL CHECK (type IN ('percent','fixed')),
            value integer NOT NULL CHECK (value > 0),
            auto_apply boolean NOT NULL DEFAULT false,
            plan_id bigint REFERENCES plans(id),
            period text CHECK (period IN ('monthly','yearly')),
            starts_at timestamptz,
            ends_at timestamptz,
            max_redemptions integer,
            is_active boolean NOT NULL DEFAULT true,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            CHECK (type <> 'percent' OR value <= 100)
        );
        CREATE UNIQUE INDEX coupons_code ON coupons (upper(code));

        CREATE TABLE payment_gateways (
            id bigserial PRIMARY KEY,
            driver text NOT NULL UNIQUE,
            is_enabled boolean NOT NULL DEFAULT false,
            is_default boolean NOT NULL DEFAULT false,
            mode text NOT NULL DEFAULT 'sandbox' CHECK (mode IN ('sandbox','production')),
            credentials_sandbox text,
            credentials_production text,
            connection_ok boolean,
            connection_checked_at timestamptz,
            last_success_at timestamptz,
            last_error text,
            last_error_at timestamptz,
            last_webhook_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE UNIQUE INDEX payment_gateways_one_default ON payment_gateways (is_default) WHERE is_default;

        CREATE TABLE sessions (
            id varchar(255) PRIMARY KEY,
            user_id bigint,
            ip_address varchar(45),
            user_agent text,
            payload text NOT NULL,
            last_activity integer NOT NULL
        );
        CREATE INDEX sessions_last_activity ON sessions (last_activity);
        CREATE TABLE cache (key varchar(255) PRIMARY KEY, value text NOT NULL, expiration bigint NOT NULL);
        CREATE TABLE cache_locks (key varchar(255) PRIMARY KEY, owner varchar(255) NOT NULL, expiration bigint NOT NULL);
        CREATE TABLE jobs (
            id bigserial PRIMARY KEY, queue varchar(255) NOT NULL, payload text NOT NULL,
            attempts smallint NOT NULL, reserved_at integer, available_at integer NOT NULL, created_at integer NOT NULL
        );
        CREATE INDEX jobs_queue ON jobs (queue);
        CREATE TABLE failed_jobs (
            id bigserial PRIMARY KEY, uuid varchar(255) NOT NULL UNIQUE, connection text NOT NULL,
            queue text NOT NULL, payload text NOT NULL, exception text NOT NULL, failed_at timestamptz NOT NULL DEFAULT now()
        );
        SQL);
    }
};
