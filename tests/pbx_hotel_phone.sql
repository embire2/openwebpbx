-- Run only against an empty, isolated PostgreSQL database.
\set ON_ERROR_STOP on
CREATE TABLE v_domains(domain_uuid uuid PRIMARY KEY,domain_enabled boolean);
CREATE TABLE v_pbx_restore(domain_uuid uuid PRIMARY KEY,config jsonb);
CREATE TABLE v_pbx_tenants(tenant_uuid uuid PRIMARY KEY,enabled boolean NOT NULL);
CREATE TABLE v_pbx_services(tenant_uuid uuid, domain_uuid uuid);
CREATE TABLE v_pbx_staff_roles(role text);
CREATE TABLE v_extensions(extension_uuid uuid PRIMARY KEY,domain_uuid uuid,extension text,enabled boolean);
\ir ../app/pbx_setup/resources/jobs.sql
\ir ../app/pbx_setup/resources/hotel-front-desk.sql
\ir ../app/pbx_setup/resources/hotel-phone.sql
-- Reapplying a migration must preserve configuration and remain valid.
\ir ../app/pbx_setup/resources/hotel-phone.sql

INSERT INTO v_domains
SELECT (CASE n WHEN 1 THEN '10000000' ELSE '20000000' END||'-0000-4000-8000-000000000000')::uuid,true
FROM generate_series(1,2) n;
INSERT INTO v_extensions
SELECT ('10000000-0000-4000-8000-00000000000'||i)::uuid,'10000000-0000-4000-8000-000000000000',
       'room-phone-'||i,true FROM generate_series(1,3) i;
INSERT INTO v_extensions VALUES('20000000-0000-4000-8000-000000000001','20000000-0000-4000-8000-000000000000','other-room-phone',true);
INSERT INTO v_pbx_restore VALUES
('10000000-0000-4000-8000-000000000000',$json$
{"timezone":"Africa/Johannesburg","users":{
  "100":{"enabled":true,"auth_id":"room-phone-1","extension_uuid":"10000000-0000-4000-8000-000000000001"},
  "101":{"enabled":true,"auth_id":"room-phone-2","extension_uuid":"10000000-0000-4000-8000-000000000002"},
  "200":{"enabled":true,"auth_id":"room-phone-3","extension_uuid":"10000000-0000-4000-8000-000000000003"}
}}$json$),
('20000000-0000-4000-8000-000000000000',$json$
{"timezone":"America/New_York","users":{
  "100":{"enabled":true,"auth_id":"other-room-phone","extension_uuid":"20000000-0000-4000-8000-000000000001"}
}}$json$);
INSERT INTO v_pbx_hotel_rooms(domain_uuid,number,room_name,occupied,checked_in_at,stay_uuid) VALUES
('10000000-0000-4000-8000-000000000000','100','Guest room',true,now(),'10000000-1111-4000-8000-000000000001'),
('10000000-0000-4000-8000-000000000000','101','Vacant room',false,NULL,NULL),
('20000000-0000-4000-8000-000000000000','100','Other room',true,now(),'20000000-1111-4000-8000-000000000001');
INSERT INTO v_pbx_hotel_phone_settings VALUES
('10000000-0000-4000-8000-000000000000','*88001','*88002','{10000000-0000-4000-8000-000000000003}'),
('20000000-0000-4000-8000-000000000000','*88001','','{}');

BEGIN;
DO $test$
DECLARE
 main constant uuid := '10000000-0000-4000-8000-000000000000';
 other constant uuid := '20000000-0000-4000-8000-000000000000';
 guest constant uuid := '10000000-0000-4000-8000-000000000001';
 staff constant uuid := '10000000-0000-4000-8000-000000000003';
 dial_session uuid := gen_random_uuid();
 time_digits text := to_char((statement_timestamp() AT TIME ZONE 'Africa/Johannesburg')+interval '1 hour','HH24MI');
 room record;
 reviewed record;
 proposed record;
BEGIN
 ASSERT openweb_hotel_phone_access(main,'*88001',guest,'100','room-phone-1')='wake';
 ASSERT openweb_hotel_phone_access(main,'*88002',staff,'200','room-phone-3')='housekeeping';
 ASSERT openweb_hotel_phone_access(other,'*88002',staff,'200','room-phone-3') IS NULL;
 ASSERT openweb_hotel_phone_access(main,'*88001',guest,'100','forged-id')='denied';
 ASSERT openweb_hotel_phone_access(other,'*88001',guest,'100','room-phone-1')='denied';
 ASSERT openweb_hotel_phone_access(main,'*88002',guest,'100','room-phone-1')='denied';
 ASSERT openweb_hotel_phone_access(main,'*88000',guest,'100','room-phone-1') IS NULL;
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','review','101','','','',dial_session))='denied';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001','10000000-0000-4000-8000-000000000002','101',
       'room-phone-2','review','101','','','',dial_session))='vacant';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','quote','100','2461','','',dial_session))='invalid';

 SELECT * INTO proposed FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','quote','100',time_digits,'','',dial_session);
 ASSERT proposed.outcome='wake_quote' AND proposed.local_digits=time_digits AND proposed.stay='10000000-1111-4000-8000-000000000001';
 ASSERT to_char(to_timestamp(proposed.ticket::float8) AT TIME ZONE 'Africa/Johannesburg','HH24MI')=time_digits;
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','schedule','100',time_digits,'bad_ticket',proposed.stay,dial_session))='changed';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','schedule','100',
     time_digits,proposed.ticket,proposed.stay,dial_session))='saved';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','schedule','100',
     time_digits,proposed.ticket,proposed.stay,dial_session))='already_set';
 SELECT * INTO reviewed FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','review','100','','','',dial_session);
 ASSERT reviewed.outcome='wake_found' AND reviewed.local_digits=time_digits;
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','cancel','100','',
     reviewed.ticket,'10000000-1111-4000-8000-000000000002',dial_session))='changed';
 UPDATE v_pbx_jobs SET state='calling' WHERE job_uuid=reviewed.ticket::uuid;
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','cancel','100','',
     reviewed.ticket,reviewed.stay,dial_session))='changed';
 UPDATE v_pbx_jobs SET state='waiting' WHERE job_uuid=reviewed.ticket::uuid;
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','cancel','100','',
     reviewed.ticket,reviewed.stay,dial_session))='cancelled';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88001',guest,'100','room-phone-1','review','100','','','',dial_session))='no_wake';
 ASSERT (SELECT count(*) FROM v_pbx_jobs WHERE domain_uuid=main AND kind='wakeup')=1;

 SELECT * INTO room FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','room','100','','','',dial_session);
 ASSERT room.outcome='room_found';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','room','999','','','',dial_session))='unknown_room';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','status','100','9',room.ticket,room.stay,dial_session))='invalid';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','status','100','2','stale',room.stay,dial_session))='changed';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','status','100','2',room.ticket,room.stay,dial_session))='saved';
 ASSERT (SELECT outcome FROM openweb_hotel_phone_action(main,'*88002',staff,'200','room-phone-3','status','100','2',room.ticket,room.stay,dial_session))='saved';
 ASSERT (SELECT room_status FROM v_pbx_hotel_rooms WHERE domain_uuid=main AND number='100')='dirty';
 ASSERT (SELECT room_status FROM v_pbx_hotel_rooms WHERE domain_uuid=other AND number='100')='clean';
 ASSERT (SELECT count(*) FROM v_pbx_hotel_events WHERE domain_uuid=main AND action='phone_room_status')=1;
 ASSERT (SELECT count(*) FROM v_pbx_hotel_events WHERE domain_uuid=main AND action LIKE 'phone_wake_%')=2;
 UPDATE v_extensions SET enabled=false WHERE extension_uuid=staff;
 ASSERT openweb_hotel_phone_access(main,'*88002',staff,'200','room-phone-3')='denied';
 UPDATE v_domains SET domain_enabled=false WHERE domain_uuid=main;
 ASSERT openweb_hotel_phone_access(main,'*88001',guest,'100','room-phone-1')='denied';
END
$test$;
ROLLBACK;
