-- PBX-owned monthly usage. Policies live on the user in v_pbx_restore.
-- A tenant configuration restore must not rewind usage or repeat notifications.
-- Keep the immutable extension identity even when the same number is reissued.
CREATE TABLE IF NOT EXISTS v_pbx_user_minutes (
    domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
    extension_uuid uuid NOT NULL,
    pool text NOT NULL CONSTRAINT openweb_user_minutes_pool_v2 CHECK (pool IN ('national','international','combined')),
    period_start date NOT NULL CHECK (extract(day FROM period_start) = 1),
    owner_number text NOT NULL CHECK (owner_number ~ '^[0-9]{2,10}$'),
    used_seconds integer NOT NULL DEFAULT 0 CHECK (used_seconds >= 0),
    lease_uuid uuid UNIQUE,
    leg_uuid uuid UNIQUE,
    limit_minutes integer NOT NULL CHECK (limit_minutes BETWEEN 1 AND 999999),
    reserved_seconds integer CHECK (reserved_seconds > 0),
    reserved_at timestamptz,
    answered_at timestamptz,
    PRIMARY KEY (domain_uuid, extension_uuid, pool, period_start),
    CHECK ((lease_uuid IS NULL) = (leg_uuid IS NULL)),
    CHECK ((lease_uuid IS NULL) = (reserved_seconds IS NULL)),
    CHECK ((lease_uuid IS NULL) = (reserved_at IS NULL)),
    CHECK (answered_at IS NULL OR reserved_at IS NOT NULL),
    CHECK (reserved_seconds IS NULL OR used_seconds + reserved_seconds <= limit_minutes * 60)
);

-- Older installations have the automatically named two-pool constraint.
-- Replace it atomically, preserving every existing balance, lease and receipt.
DO $migration$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='v_pbx_user_minutes'::regclass
                    AND conname='openweb_user_minutes_pool_v2') THEN
        ALTER TABLE v_pbx_user_minutes
            DROP CONSTRAINT IF EXISTS v_pbx_user_minutes_pool_check,
            ADD CONSTRAINT openweb_user_minutes_pool_v2 CHECK (pool IN ('national','international','combined'));
    END IF;
END
$migration$;

CREATE INDEX IF NOT EXISTS ix_pbx_user_minutes_active
    ON v_pbx_user_minutes(domain_uuid,extension_uuid,pool) WHERE lease_uuid IS NOT NULL;

-- A threshold is earned atomically with the debit. The mail service later
-- converts each receipt into one global queue row in its own transaction.
CREATE TABLE IF NOT EXISTS v_pbx_user_minute_alerts (
    domain_uuid uuid NOT NULL,
    extension_uuid uuid NOT NULL,
    pool text NOT NULL,
    period_start date NOT NULL,
    threshold smallint NOT NULL CHECK (threshold IN (80,95,100)),
    limit_minutes integer NOT NULL CHECK (limit_minutes BETWEEN 1 AND 999999),
    reached_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    queued_at timestamptz,
    queue_uuid uuid,
    PRIMARY KEY (domain_uuid,extension_uuid,pool,period_start,threshold),
    FOREIGN KEY (domain_uuid,extension_uuid,pool,period_start)
        REFERENCES v_pbx_user_minutes ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS ix_pbx_user_minute_alerts_due
    ON v_pbx_user_minute_alerts(reached_at) WHERE queued_at IS NULL;

-- Only connected provider time counts. An active call is displayed with
-- completed seconds. At hangup bill the final fraction as one second.
CREATE OR REPLACE VIEW v_pbx_user_minute_balance AS
    SELECT m.*, used_seconds + CASE WHEN answered_at IS NULL THEN 0
        ELSE least(reserved_seconds,greatest(0,floor(extract(epoch FROM clock_timestamp()-answered_at))))::integer
        END AS live_seconds
    FROM v_pbx_user_minutes m;

CREATE OR REPLACE FUNCTION openweb_user_minutes_period(p_zone text,p_at timestamptz DEFAULT clock_timestamp())
RETURNS date LANGUAGE SQL STABLE STRICT AS $$
    SELECT date_trunc('month',p_at AT TIME ZONE p_zone)::date
$$;

-- Re-read the authoritative limit and timezone while serializing with admin
-- edits. Each pending call holds the remaining seconds of its own pool only.
CREATE OR REPLACE FUNCTION openweb_user_minutes_reserve(
    p_domain uuid,p_extension uuid,p_number text,p_pool text,p_lease uuid,p_leg uuid)
RETURNS TABLE(decision text,allowed_seconds integer)
LANGUAGE plpgsql AS $$
DECLARE
    account jsonb;
    zone text;
    minutes integer;
    period date;
    usage v_pbx_user_minutes%ROWTYPE;
BEGIN
    SELECT config->'users'->p_number,coalesce(nullif(config->>'timezone',''),'UTC')
        INTO account,zone FROM v_pbx_restore WHERE domain_uuid=p_domain FOR SHARE;
    IF p_pool IS NULL OR p_pool NOT IN ('national','international','combined')
       OR account->>'extension_uuid' IS DISTINCT FROM p_extension::text
       OR account->>'enabled' IS DISTINCT FROM 'true' THEN
        RETURN QUERY SELECT 'unavailable'::text,NULL::integer; RETURN;
    END IF;
    -- A stale dial plan or old caller passing a category must use the same
    -- locked row as every other attempt under a combined policy.
    IF account->>'combined_minutes' IS NOT NULL THEN
        IF account->>'national_minutes' IS NOT NULL OR account->>'international_minutes' IS NOT NULL THEN
            RETURN QUERY SELECT 'unavailable'::text,NULL::integer; RETURN;
        END IF;
        p_pool := 'combined';
    END IF;
    IF coalesce(account->>(p_pool||'_minutes'),'') !~ '^[0-9]{1,6}$' THEN
        RETURN QUERY SELECT 'unavailable'::text,NULL::integer; RETURN;
    END IF;
    minutes := (account->>(p_pool||'_minutes'))::integer;
    IF minutes=0 THEN RETURN QUERY SELECT 'exhausted'::text,0; RETURN; END IF;
    period := openweb_user_minutes_period(zone);
    -- Keep a prior policy's live reservation intact after a mode change.
    -- Independent national and international calls can still run concurrently.
    IF EXISTS (SELECT 1 FROM v_pbx_user_minutes WHERE domain_uuid=p_domain
        AND extension_uuid=p_extension AND period_start=period AND lease_uuid IS NOT NULL
        AND pool<>p_pool AND (p_pool='combined' OR pool='combined')) THEN
        RETURN QUERY SELECT 'busy'::text,0; RETURN;
    END IF;
    INSERT INTO v_pbx_user_minutes(domain_uuid,extension_uuid,pool,period_start,owner_number,limit_minutes)
        VALUES (p_domain,p_extension,p_pool,period,p_number,minutes) ON CONFLICT DO NOTHING;
    SELECT * INTO STRICT usage FROM v_pbx_user_minutes WHERE domain_uuid=p_domain
        AND extension_uuid=p_extension AND pool=p_pool AND period_start=period FOR UPDATE;
    IF usage.lease_uuid IS NOT NULL THEN
        RETURN QUERY SELECT 'busy'::text,0; RETURN;
    END IF;
    IF usage.used_seconds>=minutes*60 THEN
        RETURN QUERY SELECT 'exhausted'::text,0; RETURN;
    END IF;
    UPDATE v_pbx_user_minutes SET owner_number=p_number,limit_minutes=minutes,
        lease_uuid=p_lease,leg_uuid=p_leg,reserved_at=clock_timestamp(),
        reserved_seconds=minutes*60-used_seconds
        WHERE domain_uuid=p_domain AND extension_uuid=p_extension AND pool=p_pool AND period_start=period;
    RETURN QUERY SELECT 'admitted'::text,minutes*60-usage.used_seconds;
END
$$;

CREATE OR REPLACE FUNCTION openweb_user_minutes_answer(p_domain uuid,p_lease uuid,p_leg uuid)
RETURNS TABLE(confirmed boolean,allowed_seconds integer)
LANGUAGE plpgsql AS $$
DECLARE
    usage v_pbx_user_minutes%ROWTYPE;
    started timestamptz;
    zone text;
    decision text;
BEGIN
    SELECT coalesce(nullif(config->>'timezone',''),'UTC') INTO zone
        FROM v_pbx_restore WHERE domain_uuid=p_domain FOR SHARE;
    IF NOT FOUND THEN RETURN; END IF;
    SELECT * INTO usage FROM v_pbx_user_minutes WHERE domain_uuid=p_domain
        AND lease_uuid=p_lease AND leg_uuid=p_leg AND answered_at IS NULL FOR UPDATE;
    IF NOT FOUND THEN RETURN; END IF;
    started := clock_timestamp();
    IF usage.reserved_at < started-interval '3 minutes' THEN RETURN; END IF;

    -- The answer month owns the entire call. Ringing through midnight must
    -- not spend last month's minutes or double-book the new month's balance.
    IF usage.period_start<>openweb_user_minutes_period(zone,started) THEN
        UPDATE v_pbx_user_minutes SET lease_uuid=NULL,leg_uuid=NULL,reserved_seconds=NULL,reserved_at=NULL
            WHERE domain_uuid=p_domain AND lease_uuid=p_lease AND leg_uuid=p_leg;
        SELECT r.decision INTO decision FROM openweb_user_minutes_reserve(
            p_domain,usage.extension_uuid,usage.owner_number,usage.pool,p_lease,p_leg) r;
        IF decision IS DISTINCT FROM 'admitted' THEN RETURN; END IF;
    END IF;
    RETURN QUERY UPDATE v_pbx_user_minutes SET answered_at=started
        WHERE domain_uuid=p_domain AND lease_uuid=p_lease AND leg_uuid=p_leg
          AND answered_at IS NULL RETURNING true,reserved_seconds;
END
$$;

-- The mail worker checks active calls too. The same receipt key applies if
-- the call ends during the check or a single call crosses multiple levels.
CREATE OR REPLACE FUNCTION openweb_user_minutes_capture(p_domain uuid DEFAULT NULL,p_lease uuid DEFAULT NULL)
RETURNS void LANGUAGE SQL VOLATILE AS $$
    INSERT INTO v_pbx_user_minute_alerts(domain_uuid,extension_uuid,pool,period_start,threshold,limit_minutes)
    SELECT m.domain_uuid,m.extension_uuid,m.pool,m.period_start,t.threshold,m.limit_minutes
        FROM v_pbx_user_minute_balance m CROSS JOIN (VALUES(80),(95),(100)) t(threshold)
        WHERE m.lease_uuid IS NOT NULL AND m.answered_at IS NOT NULL
          AND (p_domain IS NULL OR m.domain_uuid=p_domain) AND (p_lease IS NULL OR m.lease_uuid=p_lease)
          AND m.live_seconds::bigint*100 >= m.limit_minutes::bigint*60*t.threshold
        ORDER BY m.domain_uuid,m.extension_uuid,m.pool,m.period_start,t.threshold
        ON CONFLICT DO NOTHING
$$;

CREATE OR REPLACE FUNCTION openweb_user_minutes_finish(p_domain uuid,p_lease uuid,p_leg uuid)
RETURNS boolean LANGUAGE plpgsql AS $$
DECLARE
    usage v_pbx_user_minutes%ROWTYPE;
BEGIN
    -- The native hangup, bridge completion and orphan recovery paths may race.
    -- Clear the lease in the same operation as the debit. Only one can win.
    SELECT * INTO usage FROM v_pbx_user_minutes WHERE domain_uuid=p_domain
        AND lease_uuid=p_lease AND leg_uuid=p_leg FOR UPDATE;
    IF NOT FOUND THEN RETURN false; END IF;
    IF usage.answered_at IS NULL THEN
        UPDATE v_pbx_user_minutes SET lease_uuid=NULL,leg_uuid=NULL,reserved_seconds=NULL,reserved_at=NULL
            WHERE domain_uuid=p_domain AND lease_uuid=p_lease AND leg_uuid=p_leg;
        RETURN true;
    END IF;
    UPDATE v_pbx_user_minutes
        SET used_seconds=used_seconds+
              least(reserved_seconds,greatest(1,ceil(extract(epoch FROM clock_timestamp()-answered_at))))::integer,
            lease_uuid=NULL,leg_uuid=NULL,reserved_seconds=NULL,reserved_at=NULL,answered_at=NULL
        WHERE domain_uuid=p_domain AND lease_uuid=p_lease AND leg_uuid=p_leg
        RETURNING * INTO usage;
    INSERT INTO v_pbx_user_minute_alerts(domain_uuid,extension_uuid,pool,period_start,threshold,limit_minutes)
        SELECT usage.domain_uuid,usage.extension_uuid,usage.pool,usage.period_start,t.threshold,usage.limit_minutes
        FROM (VALUES(80),(95),(100)) t(threshold)
        WHERE usage.used_seconds::bigint*100 >= usage.limit_minutes::bigint*60*t.threshold
        ON CONFLICT DO NOTHING;
    RETURN true;
END
$$;
