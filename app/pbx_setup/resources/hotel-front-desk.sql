BEGIN;
ALTER TABLE v_pbx_staff_roles DROP CONSTRAINT IF EXISTS v_pbx_staff_roles_role_check;
ALTER TABLE v_pbx_staff_roles ADD CONSTRAINT v_pbx_staff_roles_role_check
 CHECK (role IN ('user','receptionist','housekeeping','supervisor','department_admin','manager','owner'));

ALTER TABLE v_pbx_hotel_rooms ADD COLUMN IF NOT EXISTS stay_uuid uuid;

-- Prior releases leave stay_uuid out of their inserts and updates. Preserve
-- the stay boundary if their web code runs after this migration or a rollback.
CREATE OR REPLACE FUNCTION openweb_hotel_room_stay()
RETURNS trigger LANGUAGE plpgsql AS $stay$
BEGIN
 IF NOT NEW.occupied THEN
  NEW.stay_uuid := NULL;
 ELSIF NEW.stay_uuid IS NULL THEN
  NEW.stay_uuid := gen_random_uuid();
 ELSIF TG_OP='UPDATE' THEN
  IF NEW.stay_uuid IS NOT DISTINCT FROM OLD.stay_uuid AND
     (NOT OLD.occupied OR NEW.checked_in_at IS DISTINCT FROM OLD.checked_in_at) THEN
   NEW.stay_uuid := gen_random_uuid();
  END IF;
 END IF;
 RETURN NEW;
END
$stay$;
CREATE OR REPLACE TRIGGER openweb_hotel_room_stay
 BEFORE INSERT OR UPDATE OF occupied,checked_in_at,stay_uuid ON v_pbx_hotel_rooms
 FOR EACH ROW EXECUTE FUNCTION openweb_hotel_room_stay();

UPDATE v_pbx_hotel_rooms SET stay_uuid=NULL WHERE NOT occupied AND stay_uuid IS NOT NULL;
UPDATE v_pbx_hotel_rooms SET stay_uuid=gen_random_uuid() WHERE occupied AND stay_uuid IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS openweb_hotel_active_stay ON v_pbx_hotel_rooms(domain_uuid,stay_uuid)
 WHERE stay_uuid IS NOT NULL;

ALTER TABLE v_pbx_jobs ADD COLUMN IF NOT EXISTS hotel_stay_uuid uuid;
UPDATE v_pbx_jobs AS j SET hotel_stay_uuid=r.stay_uuid
 FROM v_pbx_hotel_rooms AS r
 WHERE j.kind='wakeup' AND j.hotel_stay_uuid IS NULL AND j.domain_uuid=r.domain_uuid
   AND j.target_number=r.number AND r.occupied AND r.checked_in_at IS NOT NULL
   AND j.created_at>=r.checked_in_at;
CREATE INDEX IF NOT EXISTS openweb_hotel_recent_events
 ON v_pbx_hotel_events(domain_uuid,created_at DESC,event_uuid DESC);
COMMIT;
