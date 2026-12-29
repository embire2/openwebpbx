-- Disposable PostgreSQL only. Exercise the same SQL as the carrier-leg hooks.
\set ON_ERROR_STOP on
BEGIN;
CREATE SCHEMA combined_minute_fixture;
SET LOCAL search_path=combined_minute_fixture;
SET LOCAL plpgsql.check_asserts=on;
CREATE TABLE v_domains(domain_uuid uuid PRIMARY KEY);
CREATE TABLE v_pbx_restore(domain_uuid uuid PRIMARY KEY,config jsonb NOT NULL);
\ir ../app/pbx_setup/resources/user-minutes.sql

-- Reproduce the pre-upgrade check and an existing usage row with its receipt.
ALTER TABLE v_pbx_user_minutes DROP CONSTRAINT openweb_user_minutes_pool_v2,
    ADD CONSTRAINT v_pbx_user_minutes_pool_check CHECK(pool IN ('national','international'));
INSERT INTO v_domains VALUES (gen_random_uuid());
INSERT INTO v_pbx_restore SELECT domain_uuid,jsonb_build_object('timezone','Africa/Johannesburg','users',
    jsonb_build_object('1000',jsonb_build_object('extension_uuid',gen_random_uuid(),'enabled',true,
        'national_minutes',10,'international_minutes',5))) FROM v_domains;
INSERT INTO v_pbx_user_minutes(domain_uuid,extension_uuid,owner_number,pool,period_start,limit_minutes,used_seconds)
    SELECT domain_uuid,(config#>>'{users,1000,extension_uuid}')::uuid,'1000','national',
        openweb_user_minutes_period('Africa/Johannesburg'),10,480 FROM v_pbx_restore;
INSERT INTO v_pbx_user_minute_alerts(domain_uuid,extension_uuid,pool,period_start,threshold,limit_minutes)
    SELECT domain_uuid,extension_uuid,pool,period_start,80,limit_minutes FROM v_pbx_user_minutes;
\ir ../app/pbx_setup/resources/user-minutes.sql
\ir ../app/pbx_setup/resources/user-minutes.sql

DO $$
DECLARE
    d uuid;
    x uuid;
    l uuid:=gen_random_uuid();
    b uuid:=gen_random_uuid();
    r record;
    split jsonb;
    shared jsonb;
    spent integer;
    month_start date:=openweb_user_minutes_period('Africa/Johannesburg');
BEGIN
    SELECT domain_uuid,(config#>>'{users,1000,extension_uuid}')::uuid,config INTO STRICT d,x,split FROM v_pbx_restore;
    shared:=jsonb_set(split #- '{users,1000,national_minutes}' #- '{users,1000,international_minutes}',
                       '{users,1000,combined_minutes}','500');
    ASSERT (SELECT used_seconds=480 FROM v_pbx_user_minutes),'upgrade lost the existing balance';
    ASSERT (SELECT threshold=80 FROM v_pbx_user_minute_alerts),'upgrade lost the threshold';
    ASSERT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='v_pbx_user_minutes'::regclass
                  AND conname='openweb_user_minutes_pool_v2' AND convalidated);
    BEGIN
        UPDATE v_pbx_user_minutes SET pool='other';
        RAISE EXCEPTION 'invalid pool accepted';
    EXCEPTION WHEN check_violation THEN NULL;
    END;
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','combined',l,b);
    ASSERT r.decision='unavailable','stale combined policy should fail closed';
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','national',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=120,'old policy still enforced';
    UPDATE v_pbx_restore SET config=shared;
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','international',gen_random_uuid(),gen_random_uuid());
    ASSERT r.decision='busy','in-flight split lease must survive a policy change';
    ASSERT openweb_user_minutes_finish(d,l,b);

    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','national',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=30000,'Voice 500 covers 30000 seconds';
    ASSERT (SELECT pool='combined' FROM v_pbx_user_minutes WHERE lease_uuid=l);
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','international',gen_random_uuid(),gen_random_uuid());
    ASSERT r.decision='busy','international and national calls cannot double-spend';
    UPDATE v_pbx_restore SET config=split;
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','international',gen_random_uuid(),gen_random_uuid());
    ASSERT r.decision='busy','in-flight combined lease must survive a policy change';
    UPDATE v_pbx_restore SET config=shared;
    ASSERT NOT openweb_user_minutes_finish(gen_random_uuid(),l,b),'foreign domain released a lease';
    ASSERT openweb_user_minutes_finish(d,l,b),'unanswered lease should release its budget';

    l:=gen_random_uuid(); b:=gen_random_uuid();
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','combined',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=30000,'unanswered calls must not spend minutes';
    -- Simulate ringing over a month boundary without changing the machine clock.
    UPDATE v_pbx_user_minutes SET period_start=(period_start-interval '1 month')::date,
        used_seconds=123,reserved_seconds=29877 WHERE lease_uuid=l;
    SELECT * INTO STRICT r FROM openweb_user_minutes_answer(d,l,b);
    ASSERT r.confirmed AND r.allowed_seconds=30000,'combined allowance must renew at answer';
    ASSERT (SELECT used_seconds=123 AND lease_uuid IS NULL FROM v_pbx_user_minutes
        WHERE pool='combined' AND period_start<month_start),'prior usage or reservation changed';
    UPDATE v_pbx_user_minutes SET answered_at=clock_timestamp()-interval '24000 seconds' WHERE lease_uuid=l;
    PERFORM openweb_user_minutes_capture(d,l);
    ASSERT (SELECT count(*)=1 FROM v_pbx_user_minute_alerts WHERE pool='combined' AND threshold=80);
    ASSERT openweb_user_minutes_finish(d,l,b) AND NOT openweb_user_minutes_finish(d,l,b),'only one successful debit';
    SELECT used_seconds INTO STRICT spent FROM v_pbx_user_minutes WHERE pool='combined' AND period_start=month_start;
    ASSERT spent BETWEEN 24000 AND 24002;
    l:=gen_random_uuid(); b:=gen_random_uuid();
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','international',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=30000-spent,'international call must see shared remaining time';
    SELECT * INTO STRICT r FROM openweb_user_minutes_answer(d,l,b);
    ASSERT r.allowed_seconds=30000-spent,'actual timer must use remaining balance';
    UPDATE v_pbx_user_minutes SET answered_at=clock_timestamp()-interval '6100 seconds' WHERE lease_uuid=l;
    ASSERT openweb_user_minutes_finish(d,l,b);
    ASSERT (SELECT live_seconds=30000 FROM v_pbx_user_minute_balance
        WHERE pool='combined' AND period_start=month_start),'combined debit must stop at 500 minutes';
    ASSERT (SELECT array_agg(threshold::int ORDER BY threshold)=ARRAY[80,95,100]
        FROM v_pbx_user_minute_alerts WHERE pool='combined'),'one alert at each shared threshold';
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','national',gen_random_uuid(),gen_random_uuid());
    ASSERT r.decision='exhausted','domestic call after international debit';
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','international',gen_random_uuid(),gen_random_uuid());
    ASSERT r.decision='exhausted','international call after shared exhaustion';

    UPDATE v_pbx_restore SET config=jsonb_set(shared,'{users,1000,combined_minutes}','501');
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','combined',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=60,'limit edit reset shared usage';
    ASSERT openweb_user_minutes_finish(d,l,b);
    UPDATE v_pbx_restore SET config=jsonb_set(shared,'{users,1000,combined_minutes}','0');
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','combined',l,b);
    ASSERT r.decision='exhausted','zero means blocked';
    UPDATE v_pbx_restore SET config=jsonb_set(shared,'{users,1000,national_minutes}','10');
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','national',l,b);
    ASSERT r.decision='unavailable','conflicting policies must fail closed';
    UPDATE v_pbx_restore SET config=split;
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','national',l,b);
    ASSERT r.decision='admitted' AND r.allowed_seconds=120,'restoring split policy must retain original usage';
    ASSERT openweb_user_minutes_finish(d,l,b);
    UPDATE v_pbx_restore SET config=shared;
    SELECT * INTO STRICT r FROM openweb_user_minutes_reserve(d,x,'1000','combined',l,b);
    ASSERT r.decision='exhausted','restoring combined policy must retain original usage';
END
$$;
ROLLBACK;
