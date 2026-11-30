BEGIN;

ALTER TABLE v_pbx_resource_plans ADD COLUMN IF NOT EXISTS team_tier text
 CHECK (team_tier IN ('standard','premium'));

CREATE TABLE IF NOT EXISTS v_pbx_team_admin_orders (
 request_uuid uuid PRIMARY KEY,
 domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
 requested_by uuid REFERENCES v_users(user_uuid) ON DELETE SET NULL,
 idempotency_key text NOT NULL CHECK (idempotency_key ~ '^[A-Za-z0-9_-]{8,100}$'),
 team_tier text NOT NULL CHECK (team_tier IN ('standard','premium')),
 eligible_seats integer NOT NULL CHECK (eligible_seats >= 2),
 monthly_amount_cents integer NOT NULL CHECK (monthly_amount_cents = 1000),
 currency text NOT NULL CHECK (currency = 'USD'),
 status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','cancelled')),
 created_at timestamptz NOT NULL DEFAULT now(),
 approved_at timestamptz,
 approved_by uuid REFERENCES v_users(user_uuid) ON DELETE SET NULL,
 cancelled_at timestamptz,
 cancelled_by uuid REFERENCES v_users(user_uuid) ON DELETE SET NULL,
 UNIQUE (domain_uuid,idempotency_key)
);

CREATE UNIQUE INDEX IF NOT EXISTS openweb_team_admin_live_order
 ON v_pbx_team_admin_orders(domain_uuid) WHERE status IN ('pending','approved');
CREATE INDEX IF NOT EXISTS openweb_team_admin_order_history
 ON v_pbx_team_admin_orders(domain_uuid,created_at DESC);

COMMIT;
