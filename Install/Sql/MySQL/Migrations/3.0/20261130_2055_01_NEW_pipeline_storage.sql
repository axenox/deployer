-- UP

ALTER TABLE axxdep_host
    ADD COLUMN prototype_file VARCHAR(255) NULL;
ALTER TABLE axxdep_build_variant
    ADD COLUMN prototype_file VARCHAR(255) NULL,
    ADD COLUMN config_uxon LONGTEXT NULL;
ALTER TABLE axxdep_deployment
    ADD COLUMN artifact_file VARCHAR(255) NULL,
    ADD COLUMN ota_available TINYINT(1) NULL;

-- DOWN

-- Keep settings and historical attempt metadata for inspection after rollback.
ALTER TABLE axxdep_host
    CHANGE COLUMN prototype_file trash_prototype_file VARCHAR(255) NULL;
ALTER TABLE axxdep_build_variant
    CHANGE COLUMN prototype_file trash_prototype_file VARCHAR(255) NULL,
    CHANGE COLUMN config_uxon trash_config_uxon LONGTEXT NULL;
ALTER TABLE axxdep_deployment
    CHANGE COLUMN artifact_file trash_artifact_file VARCHAR(255) NULL,
    CHANGE COLUMN ota_available trash_ota_available TINYINT(1) NULL;
