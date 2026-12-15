-- Run with psql -v ON_ERROR_STOP=1 -f tests/pbx_hosted_outbound.sql.
-- A private schema and a rollback leave any other database state untouched.
BEGIN;
CREATE SCHEMA hosted_outbound_fixture;
SET LOCAL search_path=hosted_outbound_fixture;
CREATE TABLE v_domains(domain_uuid uuid PRIMARY KEY);
CREATE TABLE v_gateways(gateway_uuid uuid PRIMARY KEY,domain_uuid uuid REFERENCES v_domains,enabled text);
\ir ../app/pbx_hosted/resources/call-policy.sql

DO $$
DECLARE
    subscriber uuid := gen_random_uuid();
    uncapped uuid := gen_random_uuid();
    other_subscriber uuid := gen_random_uuid();
    porta uuid := gen_random_uuid();
    other_porta uuid := gen_random_uuid();
    other_subscriber_porta uuid := gen_random_uuid();
    vox uuid := gen_random_uuid();
    lease uuid := gen_random_uuid();
    leg uuid := gen_random_uuid();
    prior_leg uuid := gen_random_uuid();
    prior_lease uuid := gen_random_uuid();
    cycle timestamptz := now()-interval '1 month';
    number text := '+27821234567';
    foreign_number text := '+442079460012';
    outcome record;
    in_use integer;
BEGIN
    INSERT INTO v_domains VALUES (subscriber),(uncapped),(other_subscriber);
    INSERT INTO v_gateways VALUES (porta,subscriber,'true'),(other_porta,uncapped,'true'),(vox,uncapped,'true'),
        (other_subscriber_porta,other_subscriber,'true');
    INSERT INTO v_pbx_hosted_call_plans(domain_uuid,period_start,seconds_limit,outbound_concurrent,
        porta_gateway_uuid,uncapped_gateway_uuid,caller_id_number)
    VALUES (subscriber,cycle,600,1,porta,NULL,'0871234567'),
        (uncapped,cycle,NULL,4,other_porta,vox,'0871234568'),
        (other_subscriber,cycle,600,1,other_subscriber_porta,NULL,'0871234569');

    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,other_porta,number);
    ASSERT outcome.decision='route_blocked','cross-tenant gateway admitted';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,porta,'+27861234567');
    ASSERT outcome.decision='route_blocked','service number admitted';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,porta,'+442012345678');
    ASSERT outcome.decision='route_blocked','international number admitted';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,porta,number);
    ASSERT outcome.decision='admitted' AND outcome.allowed_seconds=600,'initial Free allowance';
    SELECT * INTO outcome FROM openweb_hosted_outbound_usage(subscriber);
    ASSERT outcome.remaining_seconds=600 AND outcome.available_seconds=0 AND outcome.outbound_in_use=1;
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,number);
    ASSERT outcome.decision='busy','second finite leg admitted';
    ASSERT NOT openweb_hosted_outbound_finish(uncapped,lease,leg),'foreign tenant settled lease';
    ASSERT openweb_hosted_outbound_finish(subscriber,lease,leg),'missed call did not return the hold';
    ASSERT NOT openweb_hosted_outbound_finish(subscriber,lease,leg),'double settlement';
    SELECT * INTO outcome FROM openweb_hosted_outbound_usage(subscriber);
    ASSERT outcome.used_seconds=0 AND outcome.available_seconds=600 AND outcome.outbound_in_use=0;

    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,prior_lease,prior_leg,porta,number);
    ASSERT outcome.decision='admitted';
    SELECT * INTO outcome FROM openweb_hosted_outbound_answer(subscriber,prior_lease,prior_leg);
    ASSERT outcome.confirmed AND outcome.allowed_seconds=600;
    ASSERT NOT EXISTS(SELECT 1 FROM openweb_hosted_outbound_answer(subscriber,prior_lease,prior_leg));
    UPDATE v_pbx_hosted_outbound_leases SET answered_at=clock_timestamp()-interval '20 seconds' WHERE lease_uuid=prior_lease;
    ASSERT openweb_hosted_outbound_finish(subscriber,prior_lease,prior_leg);
    SELECT * INTO outcome FROM openweb_hosted_outbound_usage(subscriber);
    ASSERT outcome.used_seconds BETWEEN 20 AND 21 AND outcome.available_seconds=600-outcome.used_seconds;

    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,number);
    ASSERT outcome.decision='admitted' AND outcome.allowed_seconds BETWEEN 579 AND 580;
    UPDATE v_pbx_hosted_call_plans SET period_start=clock_timestamp()-interval '1 second' WHERE domain_uuid=subscriber;
    SELECT * INTO outcome FROM openweb_hosted_outbound_usage(subscriber);
    ASSERT outcome.used_seconds=0 AND outcome.available_seconds=600 AND outcome.outbound_in_use=1;
    UPDATE v_pbx_hosted_call_plans SET period_end=clock_timestamp()-interval '0.5 second' WHERE domain_uuid=subscriber;
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,number);
    ASSERT outcome.decision='inactive';
    UPDATE v_pbx_hosted_call_plans SET period_end=NULL,seconds_limit=0 WHERE domain_uuid=subscriber;
    UPDATE v_pbx_hosted_outbound_leases SET finished_at=clock_timestamp(),charged_seconds=0
        WHERE domain_uuid=subscriber AND finished_at IS NULL;
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,number);
    ASSERT outcome.decision='exhausted';

    UPDATE v_pbx_hosted_call_plans SET seconds_limit=600 WHERE domain_uuid=subscriber;
    INSERT INTO v_pbx_hosted_porta_destinations VALUES
        (subscriber,foreign_number,clock_timestamp()+interval '30 seconds'),
        (uncapped,foreign_number,clock_timestamp()+interval '30 seconds'),
        (subscriber,'+442079460013',clock_timestamp()-interval '1 second');
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,'+442079460013');
    ASSERT outcome.decision='route_blocked','expired quote was used';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(other_subscriber,gen_random_uuid(),gen_random_uuid(),other_subscriber_porta,foreign_number);
    ASSERT outcome.decision='route_blocked','another PBX inherited the quote';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(uncapped,gen_random_uuid(),gen_random_uuid(),vox,foreign_number);
    ASSERT outcome.decision='route_blocked','Vox must stay domestic after a Porta quote';
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(uncapped,gen_random_uuid(),gen_random_uuid(),other_porta,foreign_number);
    ASSERT outcome.decision='route_blocked','unlimited PBX must not spend against Porta';
    lease := gen_random_uuid(); leg := gen_random_uuid();
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,porta,foreign_number);
    ASSERT outcome.decision='admitted' AND outcome.allowed_seconds BETWEEN 28 AND 30,'quote deadline must cap reservation';
    UPDATE v_pbx_hosted_porta_destinations q SET expires_at=clock_timestamp()-interval '1 second'
        WHERE q.domain_uuid=subscriber AND q.number=foreign_number;
    ASSERT NOT EXISTS(SELECT 1 FROM openweb_hosted_outbound_answer(subscriber,lease,leg)),'quote expired while ringing';
    ASSERT openweb_hosted_outbound_finish(subscriber,lease,leg);
    UPDATE v_pbx_hosted_porta_destinations q SET expires_at=clock_timestamp()+interval '1 hour'
        WHERE q.domain_uuid=subscriber AND q.number=foreign_number;
    lease := gen_random_uuid(); leg := gen_random_uuid();
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,lease,leg,porta,foreign_number);
    ASSERT outcome.decision='admitted' AND outcome.allowed_seconds=600,'foreign calls use the same 600-second balance';
    UPDATE v_pbx_hosted_porta_destinations q SET expires_at=clock_timestamp()+interval '10 seconds'
        WHERE q.domain_uuid=subscriber AND q.number=foreign_number;
    SELECT * INTO outcome FROM openweb_hosted_outbound_answer(subscriber,lease,leg);
    ASSERT outcome.confirmed AND outcome.allowed_seconds BETWEEN 8 AND 10,'answer must shorten timer to new quote deadline';
    UPDATE v_pbx_hosted_outbound_leases SET answered_at=clock_timestamp()-interval '4 seconds' WHERE lease_uuid=lease;
    ASSERT openweb_hosted_outbound_finish(subscriber,lease,leg);
    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(subscriber,gen_random_uuid(),gen_random_uuid(),porta,number);
    ASSERT outcome.decision='admitted' AND outcome.allowed_seconds BETWEEN 595 AND 596,'international and domestic allowances must share debit';

    SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(uncapped,gen_random_uuid(),gen_random_uuid(),other_porta,number);
    ASSERT outcome.decision='route_blocked','unlimited plans must use the approved uncapped gateway';
    FOR slots IN 1..4 LOOP
        UPDATE v_pbx_hosted_call_plans SET outbound_concurrent=slots WHERE domain_uuid=uncapped;
        FOR i IN 1..slots LOOP
            SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(uncapped,gen_random_uuid(),gen_random_uuid(),vox,number);
            ASSERT outcome.decision='admitted' AND outcome.allowed_seconds IS NULL;
        END LOOP;
        SELECT * INTO outcome FROM openweb_hosted_outbound_reserve(uncapped,gen_random_uuid(),gen_random_uuid(),vox,number);
        ASSERT outcome.decision='busy';
        SELECT outbound_in_use INTO in_use FROM openweb_hosted_outbound_usage(uncapped);
        ASSERT in_use=slots;
        FOR outcome IN SELECT lease_uuid,leg_uuid FROM v_pbx_hosted_outbound_leases WHERE domain_uuid=uncapped AND finished_at IS NULL LOOP
            ASSERT openweb_hosted_outbound_finish(uncapped,outcome.lease_uuid,outcome.leg_uuid);
        END LOOP;
    END LOOP;
END
$$;
ROLLBACK;
