/*
 * Review with:
 * SELECT entity_type, HEX(entity_oid) AS entity_oid, issue_code
 * FROM axxdep_v3_migration_issue ORDER BY entity_type, entity_oid, issue_code;
 *
 * This report contains only identifiers and reason codes. Unsupported or unsafe
 * conversions are not activated; review the original settings and save an
 * explicitly supported pipeline/configuration. Do not copy secrets to the report.
 */
-- UP

CREATE TABLE axxdep_v3_migration_issue (
    entity_type VARCHAR(24) NOT NULL,
    entity_oid BINARY(16) NOT NULL,
    issue_code VARCHAR(64) NOT NULL,
    PRIMARY KEY (entity_type, entity_oid, issue_code)
) ENGINE=InnoDB;

-- Retain pre-v3 text, including non-canonical and invalid JSON, for manual
-- migration and rollback. The original host config is never edited in place.
ALTER TABLE axxdep_host
    CHANGE COLUMN deploy_config trash_deploy_config_v2 MEDIUMTEXT NULL,
    ADD COLUMN deploy_config MEDIUMTEXT NULL;

-- JSON operations only see an already validated document or NULL. This also
-- makes this migration independent of the SQL optimizer's predicate order.
CREATE TEMPORARY TABLE axxdep_v3_variant_stage AS
SELECT v.oid,
       CASE
           WHEN p.oid IS NULL THEN 'missing_project'
           WHEN COALESCE(TRIM(p.build_recipe), '') = '' THEN 'missing_build_recipe'
           WHEN BINARY p.build_recipe = 'CloneLocal' THEN 'unsupported_clone_build'
           WHEN BINARY p.build_recipe = 'CustomBuild' THEN 'unsupported_custom_build'
           WHEN BINARY p.build_recipe NOT IN ('ComposerInstall', 'ComposerInstallAssetFix') THEN 'unknown_build_recipe'
           WHEN v.prototype_file IS NOT NULL OR v.config_uxon IS NOT NULL THEN 'existing_build_pipeline_config'
           ELSE NULL
       END AS recipe_issue,
       CASE WHEN BINARY p.build_recipe = 'ComposerInstallAssetFix' THEN 1 ELSE 0 END AS asset_fix,
       CASE WHEN JSON_VALID(v.composer_json) THEN v.composer_json ELSE NULL END AS composer,
       CASE WHEN JSON_VALID(v.composer_auth_json) THEN v.composer_auth_json ELSE NULL END AS auth,
       CASE WHEN COALESCE(v.composer_auth_json, '') NOT REGEXP '^[[:space:]]*$' THEN 1 ELSE 0 END AS has_auth
FROM axxdep_build_variant v
LEFT JOIN axxdep_project p ON p.oid = v.project_oid;

ALTER TABLE axxdep_v3_variant_stage ADD PRIMARY KEY (oid);

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'build_variant', oid, recipe_issue FROM axxdep_v3_variant_stage WHERE recipe_issue IS NOT NULL;

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'build_variant', oid, 'invalid_composer_json' FROM axxdep_v3_variant_stage
WHERE COALESCE(JSON_TYPE(composer), '') <> 'OBJECT' AND recipe_issue IS NULL;

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'build_variant', oid, 'invalid_composer_auth' FROM axxdep_v3_variant_stage
WHERE has_auth = 1 AND COALESCE(JSON_TYPE(auth), '') <> 'OBJECT' AND recipe_issue IS NULL;

UPDATE axxdep_build_variant v
JOIN axxdep_v3_variant_stage s ON s.oid = v.oid
LEFT JOIN axxdep_v3_migration_issue i ON i.entity_type = 'build_variant' AND i.entity_oid = v.oid
SET v.prototype_file = 'axenox/deployer/Pipelines/Build/ComposerInstall.php',
    v.config_uxon = CASE
        WHEN JSON_LENGTH(s.auth) > 0 AND s.asset_fix = 1
            THEN JSON_OBJECT('composer_json', JSON_EXTRACT(s.composer, '$'),
                             'composer_auth', JSON_EXTRACT(s.auth, '$'),
                             'asset_packagist_cache_fix', JSON_EXTRACT('true', '$'))
        WHEN JSON_LENGTH(s.auth) > 0
            THEN JSON_OBJECT('composer_json', JSON_EXTRACT(s.composer, '$'),
                             'composer_auth', JSON_EXTRACT(s.auth, '$'))
        WHEN s.asset_fix = 1
            THEN JSON_OBJECT('composer_json', JSON_EXTRACT(s.composer, '$'),
                             'asset_packagist_cache_fix', JSON_EXTRACT('true', '$'))
        ELSE JSON_OBJECT('composer_json', JSON_EXTRACT(s.composer, '$'))
    END
WHERE i.entity_oid IS NULL;

DROP TEMPORARY TABLE axxdep_v3_variant_stage;

CREATE TEMPORARY TABLE axxdep_v3_host_stage AS
SELECT h.oid,
       CASE
           WHEN p.oid IS NULL THEN 'missing_project'
           WHEN COALESCE(TRIM(p.deployment_recipe), '') = '' THEN 'missing_deploy_recipe'
           WHEN BINARY p.deployment_recipe IN ('LocalBldSshInstall', 'LocalBldSshInstallWait', 'LocalBldSshSelfExtractor')
               THEN 'unsupported_ssh_deploy'
           WHEN BINARY p.deployment_recipe = 'CustomDeploy' THEN 'unsupported_custom_deploy'
           WHEN BINARY p.deployment_recipe NOT IN (
               'LocalBldUsbSelfExtractor', 'LocalBldAzureAppServiceManualInstall',
               'LocalBldUpdaterPush', 'LocalBldUpdaterPull', 'LocalBldUpdaterCron'
           ) THEN 'unknown_deploy_recipe'
           WHEN h.prototype_file IS NOT NULL THEN 'existing_deploy_pipeline'
           WHEN COALESCE(TRIM(h.path_rel_to_releases), '') <> '' THEN 'retired_relative_release_layout'
           ELSE NULL
       END AS recipe_issue,
       p.deployment_recipe AS recipe,
       CASE
           WHEN COALESCE(h.trash_deploy_config_v2, '') REGEXP '^[[:space:]]*$' THEN '{}'
           WHEN JSON_VALID(h.trash_deploy_config_v2) THEN h.trash_deploy_config_v2
           ELSE NULL
       END AS config
FROM axxdep_host h
LEFT JOIN axxdep_project p ON p.oid = h.project_oid;

ALTER TABLE axxdep_v3_host_stage ADD PRIMARY KEY (oid);

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, recipe_issue FROM axxdep_v3_host_stage WHERE recipe_issue IS NOT NULL;

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, 'invalid_deploy_config' FROM axxdep_v3_host_stage
WHERE COALESCE(JSON_TYPE(config), '') <> 'OBJECT' AND recipe_issue IS NULL;

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, 'conflicting_config_keys' FROM axxdep_v3_host_stage
WHERE recipe_issue IS NULL AND JSON_TYPE(config) = 'OBJECT'
  AND JSON_CONTAINS_PATH(config, 'all', '$.config', '$.default_app_config')
  AND BINARY JSON_EXTRACT(config, '$.config') <> BINARY JSON_EXTRACT(config, '$.default_app_config');

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, 'unknown_deploy_config_key' FROM axxdep_v3_host_stage
WHERE recipe_issue IS NULL AND JSON_TYPE(config) = 'OBJECT'
  AND JSON_LENGTH(JSON_REMOVE(config, '$.config', '$.default_app_config',
      '$.keep_releases', '$.local_vendors', '$.local_packages', '$.shared_dirs',
      '$.copy_dirs', '$.php_memory_limit', '$.app_service_name',
      '$.relative_deploy_path', '$.path_rel_to_releases')) > 0;

-- The legacy Azure instructions used a placeholder rather than a stored name.
-- Do not infer the SCM destination from the installation URL (custom domains).
INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, 'missing_azure_app_service_name' FROM axxdep_v3_host_stage
WHERE recipe_issue IS NULL AND JSON_TYPE(config) = 'OBJECT'
  AND BINARY recipe = 'LocalBldAzureAppServiceManualInstall'
  AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(config, '$.app_service_name')), '') IN ('', 'null');

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', oid, 'invalid_deploy_config_settings' FROM axxdep_v3_host_stage
WHERE recipe_issue IS NULL AND JSON_TYPE(config) = 'OBJECT'
AND (
    COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.config')), 'NULL') NOT IN ('OBJECT', 'NULL')
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.default_app_config')), 'NULL') NOT IN ('OBJECT', 'NULL')
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.local_vendors')), 'ARRAY') <> 'ARRAY'
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.local_packages')), 'ARRAY') <> 'ARRAY'
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.shared_dirs')), 'ARRAY') <> 'ARRAY'
    OR COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.copy_dirs')), 'ARRAY') <> 'ARRAY'
    OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(config, '$.php_memory_limit')), '2G') <> '2G'
    OR (JSON_CONTAINS_PATH(config, 'one', '$.app_service_name') AND (
        BINARY recipe <> 'LocalBldAzureAppServiceManualInstall'
        OR JSON_TYPE(JSON_EXTRACT(config, '$.app_service_name')) <> 'STRING'
        OR JSON_UNQUOTE(JSON_EXTRACT(config, '$.app_service_name')) NOT REGEXP '^[A-Za-z0-9][A-Za-z0-9-]{0,58}[A-Za-z0-9]$'
    ))
    OR CASE
        WHEN COALESCE(JSON_TYPE(JSON_EXTRACT(config, '$.keep_releases')), 'NULL') = 'NULL' THEN 0
        WHEN JSON_TYPE(JSON_EXTRACT(config, '$.keep_releases')) NOT IN ('INTEGER', 'STRING') THEN 1
        WHEN JSON_UNQUOTE(JSON_EXTRACT(config, '$.keep_releases')) = '-1' THEN 0
        WHEN JSON_UNQUOTE(JSON_EXTRACT(config, '$.keep_releases')) NOT REGEXP '^[1-9][0-9]{0,9}$' THEN 1
        ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(config, '$.keep_releases')) AS UNSIGNED) > 2147483647
       END
);

-- Surface project selections with no variant/host to carry a migrated selector.
INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'project', p.oid, 'build_recipe_without_variant'
FROM axxdep_project p LEFT JOIN axxdep_build_variant v ON v.project_oid = p.oid
WHERE v.oid IS NULL AND COALESCE(TRIM(p.build_recipe), '') <> '';

INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'project', p.oid, 'deploy_recipe_without_host'
FROM axxdep_project p LEFT JOIN axxdep_host h ON h.project_oid = p.oid
WHERE h.oid IS NULL AND COALESCE(TRIM(p.deployment_recipe), '') <> '';

UPDATE axxdep_host h
JOIN axxdep_v3_host_stage s ON s.oid = h.oid
LEFT JOIN axxdep_v3_migration_issue i ON i.entity_type = 'host' AND i.entity_oid = h.oid
SET h.prototype_file = CONCAT('axenox/deployer/Pipelines/Deploy/', s.recipe, '.php'),
    h.deploy_config = JSON_SET(
        JSON_REMOVE(
            CASE WHEN JSON_TYPE(JSON_EXTRACT(s.config, '$.default_app_config')) = 'OBJECT'
                       AND NOT JSON_CONTAINS_PATH(s.config, 'one', '$.config')
                 THEN JSON_SET(s.config, '$.config', JSON_EXTRACT(s.config, '$.default_app_config'))
                 WHEN JSON_TYPE(JSON_EXTRACT(s.config, '$.config')) = 'NULL'
                 THEN JSON_REMOVE(s.config, '$.config')
                 ELSE s.config
            END,
            '$.default_app_config', '$.relative_deploy_path', '$.path_rel_to_releases'
        ),
        '$.keep_releases',
        CASE WHEN COALESCE(JSON_TYPE(JSON_EXTRACT(s.config, '$.keep_releases')), 'NULL') = 'NULL'
             THEN 4 ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(s.config, '$.keep_releases')) AS SIGNED) END
    )
WHERE i.entity_oid IS NULL;

-- A migrated selector is not permission to change the host's public link.
-- Leave selection disabled until the operator verifies the actual host layout.
INSERT INTO axxdep_v3_migration_issue (entity_type, entity_oid, issue_code)
SELECT 'host', h.oid, 'verify_fixed_release_layout'
FROM axxdep_host h
JOIN axxdep_v3_host_stage s ON s.oid = h.oid
WHERE s.recipe_issue IS NULL AND h.prototype_file IS NOT NULL;

UPDATE axxdep_host h
JOIN axxdep_v3_migration_issue i ON i.entity_type = 'host' AND i.entity_oid = h.oid
    AND i.issue_code = 'verify_fixed_release_layout'
SET h.prototype_file = NULL;

DROP TEMPORARY TABLE axxdep_v3_host_stage;

-- Only source settings are retired; attempt history and its snapshots remain.
ALTER TABLE axxdep_host
    CHANGE COLUMN path_rel_to_releases trash_path_rel_to_releases VARCHAR(100) NOT NULL DEFAULT '';
ALTER TABLE axxdep_project
    CHANGE COLUMN deployment_recipe trash_deployment_recipe VARCHAR(100) NULL,
    CHANGE COLUMN deployment_recipe_custom_path trash_deployment_recipe_custom_path VARCHAR(100) NULL,
    CHANGE COLUMN build_recipe trash_build_recipe VARCHAR(100) NULL,
    CHANGE COLUMN build_recipe_custom_path trash_build_recipe_custom_path VARCHAR(100) NULL;
ALTER TABLE axxdep_build_variant
    CHANGE COLUMN composer_json trash_composer_json LONGTEXT NULL,
    CHANGE COLUMN composer_auth_json trash_composer_auth_json LONGTEXT NULL;

-- DOWN

-- Preserve v3 configuration/evidence, and restore the original v2 sources.
-- Rows created after the upgrade never had v2 recipes or Composer settings;
-- they must be configured manually before being run on v2.
RENAME TABLE axxdep_v3_migration_issue TO trash_axxdep_v3_migration_issue;
ALTER TABLE axxdep_host
    CHANGE COLUMN deploy_config trash_deploy_config_v3 MEDIUMTEXT NULL,
    CHANGE COLUMN trash_deploy_config_v2 deploy_config MEDIUMTEXT NULL,
    CHANGE COLUMN trash_path_rel_to_releases path_rel_to_releases VARCHAR(100) NOT NULL DEFAULT '';
UPDATE axxdep_project SET trash_deployment_recipe = '' WHERE trash_deployment_recipe IS NULL;
UPDATE axxdep_project SET trash_build_recipe = '' WHERE trash_build_recipe IS NULL;
ALTER TABLE axxdep_project
    CHANGE COLUMN trash_deployment_recipe deployment_recipe VARCHAR(100) NOT NULL,
    CHANGE COLUMN trash_deployment_recipe_custom_path deployment_recipe_custom_path VARCHAR(100) NULL,
    CHANGE COLUMN trash_build_recipe build_recipe VARCHAR(100) NOT NULL,
    CHANGE COLUMN trash_build_recipe_custom_path build_recipe_custom_path VARCHAR(100) NULL;
UPDATE axxdep_build_variant SET trash_composer_json = '' WHERE trash_composer_json IS NULL;
ALTER TABLE axxdep_build_variant
    CHANGE COLUMN trash_composer_json composer_json LONGTEXT NOT NULL,
    CHANGE COLUMN trash_composer_auth_json composer_auth_json LONGTEXT NULL;
