-- Hosted call allowances. A PBX without a policy row keeps its existing routing.
CREATE TABLE IF NOT EXISTS v_pbx_hosted_call_plans (
    domain_uuid uuid PRIMARY KEY REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
    active boolean NOT NULL DEFAULT true,
    period_start timestamptz NOT NULL DEFAULT now(),
    period_end timestamptz,
    seconds_limit integer,
    outbound_concurrent integer NOT NULL CHECK (outbound_concurrent BETWEEN 1 AND 4),
    porta_gateway_uuid uuid NOT NULL,
    uncapped_gateway_uuid uuid,
    caller_id_number text NOT NULL CHECK (caller_id_number ~ '^(\+27|27|0)[1-9][0-9]{8}$'),
    number_format text NOT NULL DEFAULT 'e164' CHECK (number_format IN ('e164','international','national')),
    CHECK (period_end IS NULL OR period_end > period_start),
    CHECK (seconds_limit IS NULL OR seconds_limit BETWEEN 0 AND 30000),
    CHECK ((seconds_limit IS NULL) = (uncapped_gateway_uuid IS NOT NULL)),
    CHECK (uncapped_gateway_uuid IS DISTINCT FROM porta_gateway_uuid)
);

CREATE TABLE IF NOT EXISTS v_pbx_hosted_outbound_leases (
    lease_uuid uuid PRIMARY KEY,
    domain_uuid uuid NOT NULL REFERENCES v_pbx_hosted_call_plans(domain_uuid) ON DELETE CASCADE,
    period_start timestamptz NOT NULL,
    leg_uuid uuid NOT NULL UNIQUE,
    gateway_uuid uuid NOT NULL,
    destination text NOT NULL CHECK (destination ~ '^\+27([1-7][0-9]|8[1-47])[0-9]{7}$'),
    reserved_seconds integer CHECK (reserved_seconds IS NULL OR reserved_seconds BETWEEN 1 AND 30000),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    answered_at timestamptz,
    finished_at timestamptz,
    charged_seconds integer CHECK (charged_seconds IS NULL OR charged_seconds BETWEEN 0 AND 30000),
    CHECK ((finished_at IS NULL) = (charged_seconds IS NULL)),
    CHECK (charged_seconds IS NULL OR (reserved_seconds IS NULL AND charged_seconds=0) OR charged_seconds<=reserved_seconds)
);
CREATE INDEX IF NOT EXISTS ix_pbx_hosted_outbound_leases_period
    ON v_pbx_hosted_outbound_leases(domain_uuid,period_start);
CREATE INDEX IF NOT EXISTS ix_pbx_hosted_outbound_leases_active
    ON v_pbx_hosted_outbound_leases(domain_uuid,created_at) WHERE finished_at IS NULL;

-- Current-period spend and outstanding reservations are separate. Active legs
-- from an earlier billing period still occupy a concurrency slot.
CREATE OR REPLACE FUNCTION openweb_hosted_outbound_usage(p_domain uuid)
RETURNS TABLE(remaining_seconds integer,available_seconds integer,used_seconds integer,
    outbound_in_use integer,outbound_concurrent integer)
LANGUAGE SQL STABLE AS $$
    SELECT CASE WHEN p.seconds_limit IS NOT NULL THEN greatest(p.seconds_limit-s.used,0) END,
        CASE WHEN p.seconds_limit IS NOT NULL THEN greatest(p.seconds_limit-s.used-a.held,0) END,
        s.used, a.calls, p.outbound_concurrent
    FROM v_pbx_hosted_call_plans p
    CROSS JOIN LATERAL (
        SELECT coalesce(sum(l.charged_seconds),0)::integer AS used
        FROM v_pbx_hosted_outbound_leases l
        WHERE l.domain_uuid=p.domain_uuid AND l.period_start=p.period_start
    ) s
    CROSS JOIN LATERAL (
        SELECT coalesce(sum(l.reserved_seconds) FILTER (WHERE l.period_start=p.period_start),0)::integer AS held,
            count(*)::integer AS calls
        FROM v_pbx_hosted_outbound_leases l WHERE l.domain_uuid=p.domain_uuid AND l.finished_at IS NULL
    ) a
    WHERE p.domain_uuid=p_domain
$$;

-- Serialize each new call with renewals and other admissions to this PBX.
-- A finite balance is held before any carrier attempt. Calls can never spend
-- the same seconds, even if separate FreeSWITCH workers offer them together.
CREATE OR REPLACE FUNCTION openweb_hosted_outbound_reserve(p_domain uuid,p_lease uuid,p_leg uuid,
    p_gateway uuid,p_number text)
RETURNS TABLE(decision text,allowed_seconds integer)
LANGUAGE plpgsql AS $$
DECLARE
    plan v_pbx_hosted_call_plans%ROWTYPE;
    usage record;
    seconds integer;
BEGIN
    SELECT * INTO plan FROM v_pbx_hosted_call_plans WHERE domain_uuid=p_domain FOR UPDATE;
    IF NOT FOUND THEN RETURN QUERY SELECT 'unavailable'::text,NULL::integer; RETURN; END IF;
    IF NOT plan.active OR plan.period_start > clock_timestamp()
        OR (plan.period_end IS NOT NULL AND plan.period_end <= clock_timestamp()) THEN
        RETURN QUERY SELECT 'inactive'::text,NULL::integer; RETURN;
    END IF;
    IF coalesce(plan.uncapped_gateway_uuid,plan.porta_gateway_uuid) IS DISTINCT FROM p_gateway
        OR p_number IS NULL OR p_number !~ '^\+27([1-7][0-9]|8[1-47])[0-9]{7}$'
        OR NOT EXISTS (SELECT 1 FROM v_gateways g WHERE g.gateway_uuid=p_gateway
            AND g.domain_uuid=p_domain AND g.enabled='true') THEN
        RETURN QUERY SELECT 'route_blocked'::text,NULL::integer; RETURN;
    END IF;
    SELECT * INTO usage FROM openweb_hosted_outbound_usage(p_domain);
    IF usage.outbound_in_use>=plan.outbound_concurrent THEN
        RETURN QUERY SELECT 'busy'::text,NULL::integer; RETURN;
    END IF;
    seconds := usage.available_seconds;
    IF seconds=0 THEN RETURN QUERY SELECT 'exhausted'::text,NULL::integer; RETURN; END IF;
    INSERT INTO v_pbx_hosted_outbound_leases(lease_uuid,domain_uuid,period_start,leg_uuid,gateway_uuid,destination,reserved_seconds)
    VALUES(p_lease,p_domain,plan.period_start,p_leg,p_gateway,p_number,seconds);
    RETURN QUERY SELECT 'admitted'::text,seconds;
END
$$;

CREATE OR REPLACE FUNCTION openweb_hosted_outbound_answer(p_domain uuid,p_lease uuid,p_leg uuid)
RETURNS TABLE(confirmed boolean,allowed_seconds integer)
LANGUAGE plpgsql AS $$
BEGIN
    -- Duplicate answer events cannot re-arm the timer with a fresh allowance.
    RETURN QUERY UPDATE v_pbx_hosted_outbound_leases l
        SET answered_at=clock_timestamp()
        FROM v_pbx_hosted_call_plans p
        WHERE l.domain_uuid=p_domain AND p.domain_uuid=p_domain AND l.lease_uuid=p_lease AND l.leg_uuid=p_leg
          AND p.active AND p.period_start<=clock_timestamp() AND (p.period_end IS NULL OR p.period_end>clock_timestamp())
          AND coalesce(p.uncapped_gateway_uuid,p.porta_gateway_uuid)=l.gateway_uuid
          AND l.finished_at IS NULL AND l.answered_at IS NULL
          AND l.created_at>=clock_timestamp()-interval '3 minutes'
        RETURNING true,l.reserved_seconds;
END
$$;

CREATE OR REPLACE FUNCTION openweb_hosted_outbound_finish(p_domain uuid,p_lease uuid,p_leg uuid)
RETURNS boolean
LANGUAGE plpgsql AS $$
BEGIN
    -- Lock the plan first, as admission does. After a crash, the first
    -- observation of the missing channel bounds the unknown hangup time.
    PERFORM 1 FROM v_pbx_hosted_call_plans WHERE domain_uuid=p_domain FOR UPDATE;
    IF NOT FOUND THEN RETURN false; END IF;
    UPDATE v_pbx_hosted_outbound_leases l
    SET finished_at=clock_timestamp(),
        charged_seconds=CASE
            WHEN l.reserved_seconds IS NULL OR l.answered_at IS NULL THEN 0
            ELSE least(l.reserved_seconds,greatest(1,ceil(extract(epoch FROM clock_timestamp()-l.answered_at))))::integer END
    WHERE l.domain_uuid=p_domain AND l.lease_uuid=p_lease AND l.leg_uuid=p_leg AND l.finished_at IS NULL;
    RETURN FOUND;
END
$$;
