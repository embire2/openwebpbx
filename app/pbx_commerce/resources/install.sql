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
CREATE TABLE IF NOT EXISTS v_pbx_commerce_checkouts (
    checkout_uuid uuid PRIMARY KEY,
    tenant_uuid uuid NOT NULL REFERENCES v_pbx_commerce_subscriptions(tenant_uuid),
    provider text NOT NULL CHECK (provider IN ('paypal','paymento')),
    mode text NOT NULL CHECK (mode IN ('hosted','card','saved')),
    save_payment boolean NOT NULL DEFAULT false,
    currency char(3) NOT NULL CHECK (currency='USD'),
    amount_cents integer NOT NULL CHECK (amount_cents BETWEEN 1 AND 100000000),
    provider_order_id text,
    checkout_url text,
    client_metadata_id char(32),
    payment_id text UNIQUE REFERENCES v_pbx_commerce_payments(payment_id),
    state text NOT NULL DEFAULT 'open' CHECK (state IN ('open','paid','reversed','expired')),
    request_started_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (provider,provider_order_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS v_pbx_commerce_checkout_open_idx
    ON v_pbx_commerce_checkouts(tenant_uuid) WHERE state='open';
CREATE INDEX IF NOT EXISTS v_pbx_commerce_paid_period_idx
    ON v_pbx_commerce_payments(tenant_uuid,period_start,period_end) WHERE status='paid';

CREATE TABLE IF NOT EXISTS v_pbx_commerce_vault (
    tenant_uuid uuid PRIMARY KEY REFERENCES v_pbx_commerce_subscriptions(tenant_uuid),
    encrypted_token text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('card','paypal')),
    brand text,
    last_digits char(4),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS v_pbx_commerce_payment_inbox (
    provider text NOT NULL CHECK (provider IN ('paypal','paymento')),
    event_id text NOT NULL,
    event jsonb NOT NULL,
    received_at timestamptz NOT NULL DEFAULT now(),
    next_attempt timestamptz NOT NULL DEFAULT now(),
    attempts int NOT NULL DEFAULT 0,
    handled_at timestamptz,
    PRIMARY KEY (provider,event_id)
);
CREATE INDEX IF NOT EXISTS v_pbx_commerce_payment_inbox_retry_idx
    ON v_pbx_commerce_payment_inbox(next_attempt,received_at) WHERE handled_at IS NULL;
CREATE TABLE IF NOT EXISTS v_pbx_commerce_sessions (
    session_uuid uuid PRIMARY KEY,
    tenant_uuid uuid NOT NULL REFERENCES v_pbx_commerce_subscriptions(tenant_uuid),
    user_uuid uuid NOT NULL REFERENCES v_users(user_uuid),
    token_hash char(64) NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL
);
CREATE INDEX IF NOT EXISTS v_pbx_commerce_sessions_owner_idx ON v_pbx_commerce_sessions(tenant_uuid,created_at);
-- The installation owns the one carrier registration. No SIP secrets are stored here.
CREATE TABLE IF NOT EXISTS v_pbx_porta_primary (
    singleton boolean PRIMARY KEY DEFAULT true CHECK(singleton),
    domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid),
    gateway_uuid uuid NOT NULL UNIQUE REFERENCES v_gateways(gateway_uuid),
    trunk_id text NOT NULL, customer_id bigint NOT NULL CHECK(customer_id>0),
    account_id bigint NOT NULL CHECK(account_id>0),
    enabled boolean NOT NULL DEFAULT false,
    checked_at timestamptz,
    last_error text
);
CREATE TABLE IF NOT EXISTS v_pbx_porta_numbers (
    did text PRIMARY KEY CHECK(did ~ '^\+2787[0-9]{7}$'),
    provider_id bigint NOT NULL UNIQUE CHECK(provider_id>0),
    gateway_uuid uuid NOT NULL REFERENCES v_pbx_porta_primary(gateway_uuid),
    state text NOT NULL CHECK(state IN ('claiming','linking','available','assigned','review')),
    verified_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now(),
    request_uuid uuid UNIQUE,
    target_domain uuid REFERENCES v_domains(domain_uuid),
    rule_uuid uuid UNIQUE,
    bundle_uuid uuid REFERENCES v_pbx_commerce_bundles(bundle_uuid),
    CHECK ((state='assigned')=(request_uuid IS NOT NULL)),
    CHECK ((target_domain IS NULL)=(rule_uuid IS NULL)),
    CHECK (state='assigned' OR (target_domain IS NULL AND bundle_uuid IS NULL)),
    CHECK (state<>'assigned' OR target_domain IS NOT NULL OR bundle_uuid IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS v_pbx_porta_numbers_stock ON v_pbx_porta_numbers(state,created_at,did);
ALTER TABLE v_pbx_commerce_signups ADD COLUMN IF NOT EXISTS preferred_did text;
ALTER TABLE v_pbx_commerce_subscriptions ADD COLUMN IF NOT EXISTS preferred_did text;
COMMIT;
