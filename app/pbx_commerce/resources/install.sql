BEGIN;
ALTER TABLE v_pbx_api_registrations ADD COLUMN IF NOT EXISTS registration_flow text NOT NULL DEFAULT 'tenant';

CREATE TABLE IF NOT EXISTS v_pbx_commerce_channels (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    template_uuid uuid REFERENCES v_pbx_templates(template_uuid),
    signup_enabled boolean NOT NULL DEFAULT false
);
ALTER TABLE v_pbx_commerce_channels ADD COLUMN IF NOT EXISTS billing_review_required boolean NOT NULL DEFAULT false;
INSERT INTO v_pbx_commerce_channels(singleton) VALUES (true) ON CONFLICT DO NOTHING;

CREATE TABLE IF NOT EXISTS v_pbx_commerce_bundles (
    bundle_uuid uuid PRIMARY KEY,
    label text NOT NULL UNIQUE,
    sealed_carriers text NOT NULL,
    porta_identity char(64) UNIQUE NOT NULL,
    uncapped_identity char(64) UNIQUE,
    number_format text NOT NULL DEFAULT 'e164' CHECK (number_format IN ('e164','international','national')),
    enabled boolean NOT NULL DEFAULT true,
    added_at timestamptz NOT NULL DEFAULT now()
);
ALTER TABLE v_pbx_commerce_bundles ADD COLUMN IF NOT EXISTS plan_code text
    CHECK (plan_code IN ('free','starter','pro','unlimited-10','unlimited-20','unlimited-50','unlimited-100'));
CREATE TABLE IF NOT EXISTS v_pbx_commerce_numbers (
    did text PRIMARY KEY CHECK (did ~ '^\+27[1-8][0-9]{8}$'),
    bundle_uuid uuid NOT NULL REFERENCES v_pbx_commerce_bundles(bundle_uuid) ON DELETE RESTRICT,
    ordinal smallint NOT NULL CHECK (ordinal IN (1,2)),
    UNIQUE (bundle_uuid,ordinal)
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_signups (
    registration_uuid uuid PRIMARY KEY REFERENCES v_pbx_api_registrations(registration_uuid) ON DELETE CASCADE,
    plan_code text NOT NULL CHECK (plan_code IN ('free','starter','pro','unlimited-10','unlimited-20','unlimited-50','unlimited-100'))
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_subscriptions (
    tenant_uuid uuid PRIMARY KEY REFERENCES v_pbx_tenants(tenant_uuid),
    domain_uuid uuid UNIQUE REFERENCES v_domains(domain_uuid),
    service_uuid uuid UNIQUE REFERENCES v_pbx_services(service_uuid),
    bundle_uuid uuid UNIQUE REFERENCES v_pbx_commerce_bundles(bundle_uuid),
    plan_code text NOT NULL CHECK (plan_code IN ('free','starter','pro','unlimited-10','unlimited-20','unlimited-50','unlimited-100')),
    state text NOT NULL CHECK (state IN ('awaiting_inventory','awaiting_payment','ready','active','suspended')),
    checkout_uuid uuid UNIQUE NOT NULL,
    checkout_id text UNIQUE, checkout_url text, membership_id text UNIQUE,
    paid_from timestamptz, paid_until timestamptz,
    runtime_ready boolean NOT NULL DEFAULT false,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_payments (
    payment_id text PRIMARY KEY,
    tenant_uuid uuid NOT NULL REFERENCES v_pbx_commerce_subscriptions(tenant_uuid),
    received_at timestamptz NOT NULL DEFAULT now(),
    period_start timestamptz NOT NULL, period_end timestamptz NOT NULL,
    status text NOT NULL CHECK (status IN ('paid','reversed'))
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_events (
    event_id text PRIMARY KEY,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_sessions (
    session_uuid uuid PRIMARY KEY,
    tenant_uuid uuid NOT NULL REFERENCES v_pbx_commerce_subscriptions(tenant_uuid),
    user_uuid uuid NOT NULL REFERENCES v_users(user_uuid),
    token_hash char(64) NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL
);
CREATE INDEX IF NOT EXISTS v_pbx_commerce_sessions_owner_idx ON v_pbx_commerce_sessions(tenant_uuid,created_at);
COMMIT;
