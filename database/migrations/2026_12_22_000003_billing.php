<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
        CREATE TABLE subscriptions (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL UNIQUE REFERENCES tenants(id) ON DELETE RESTRICT,
            plan_id bigint NOT NULL REFERENCES plans(id),
            period text NOT NULL CHECK (period IN ('monthly','yearly')),
            status text NOT NULL CHECK (status IN ('active','past_due','canceled','expired')),
            starts_at timestamptz NOT NULL,
            ends_at timestamptz NOT NULL,
            paid_net integer NOT NULL DEFAULT 0,
            cancel_at_period_end boolean NOT NULL DEFAULT false,
            next_plan_id bigint REFERENCES plans(id),
            next_period text CHECK (next_period IN ('monthly','yearly')),
            auto_renew boolean NOT NULL DEFAULT false,
            auto_renew_consent_at timestamptz,
            gateway text,
            card_token text,
            renew_failures integer NOT NULL DEFAULT 0,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE payments (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE RESTRICT,
            reference text NOT NULL UNIQUE,
            purpose text NOT NULL CHECK (purpose IN ('new','renew','upgrade','sms_pack')),
            plan_id bigint REFERENCES plans(id),
            period text CHECK (period IN ('monthly','yearly')),
            coupon_id bigint REFERENCES coupons(id),
            list_price integer NOT NULL,
            discount integer NOT NULL DEFAULT 0,
            credit integer NOT NULL DEFAULT 0,
            net integer NOT NULL,
            vat_rate numeric(5,2) NOT NULL DEFAULT 0,
            vat integer NOT NULL DEFAULT 0,
            total integer NOT NULL CHECK (total >= 0),
            currency char(3) NOT NULL DEFAULT 'SAR',
            gateway text NOT NULL,
            mode text NOT NULL,
            gateway_payment_id text,
            checkout_url text,
            auto_renew boolean NOT NULL DEFAULT false,
            status text NOT NULL DEFAULT 'created'
                CHECK (status IN ('created','pending','paid','failed','expired','review','refunded')),
            failure_reason text,
            paid_at timestamptz,
            created_at timestamptz NOT NULL DEFAULT now(),
            updated_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (gateway, gateway_payment_id)
        );
        CREATE INDEX payments_tenant ON payments (tenant_id, created_at);

        CREATE TABLE payment_webhooks (
            id bigserial PRIMARY KEY,
            gateway text NOT NULL,
            event_key text NOT NULL,
            signature_ok boolean NOT NULL,
            reference text,
            result text,
            created_at timestamptz NOT NULL DEFAULT now(),
            UNIQUE (gateway, event_key)
        );

        CREATE SEQUENCE IF NOT EXISTS invoice_number_seq;
        CREATE TABLE invoices (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE RESTRICT,
            payment_id bigint NOT NULL UNIQUE REFERENCES payments(id),
            number text NOT NULL UNIQUE,
            uuid uuid NOT NULL UNIQUE,
            is_tax_invoice boolean NOT NULL,
            seller jsonb NOT NULL,
            buyer jsonb NOT NULL,
            lines jsonb NOT NULL,
            net integer NOT NULL,
            vat_rate numeric(5,2) NOT NULL,
            vat integer NOT NULL,
            total integer NOT NULL,
            qr text,
            issued_at timestamptz NOT NULL DEFAULT now()
        );

        CREATE TABLE subscription_events (
            id bigserial PRIMARY KEY,
            tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE RESTRICT,
            type text NOT NULL,
            meta jsonb NOT NULL DEFAULT '{}',
            created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX subscription_events_tenant ON subscription_events (tenant_id, created_at);

        CREATE TABLE audit_logs (
            id bigserial PRIMARY KEY,
            tenant_id uuid,
            actor_type text NOT NULL,
            actor_id bigint,
            action text NOT NULL,
            meta jsonb NOT NULL DEFAULT '{}',
            ip text,
            created_at timestamptz NOT NULL DEFAULT now()
        );
        CREATE INDEX audit_logs_created ON audit_logs (created_at);
        CREATE INDEX audit_logs_tenant ON audit_logs (tenant_id, created_at);
        SQL);
    }
};
