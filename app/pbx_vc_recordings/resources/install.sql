CREATE TABLE IF NOT EXISTS v_pbx_vc_recording_settings (
    domain_uuid uuid PRIMARY KEY REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
    recipient text NOT NULL,
    revision uuid NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS v_pbx_vc_recording_deliveries (
    domain_uuid uuid NOT NULL REFERENCES v_domains(domain_uuid) ON DELETE CASCADE,
    recording_uuid uuid NOT NULL,
    revision uuid NOT NULL,
    queue_uuid uuid NOT NULL,
    token_hash char(64) NOT NULL UNIQUE,
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (domain_uuid, recording_uuid)
);

CREATE INDEX IF NOT EXISTS pbx_vc_recording_expiry
    ON v_pbx_vc_recording_deliveries(expires_at);

CREATE INDEX IF NOT EXISTS pbx_vc_recording_cdr
    ON v_xml_cdr(domain_uuid, end_stamp DESC, xml_cdr_uuid DESC)
    WHERE right(record_path, 14) = '/vc-recordings';
