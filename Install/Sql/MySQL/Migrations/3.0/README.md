# Deployer v3 migration

Back up the database and rehearse the upgrade on a separate copy before running
the app installer. Apply the storage migration before the backfill. Do not retry
a partially applied backfill in place: MySQL/MariaDB schema changes can commit
independently. Restore the backup before retrying.

After upgrading, inspect the report:

```sql
SELECT entity_type, HEX(entity_oid) AS entity_oid, issue_code
FROM axxdep_v3_migration_issue
ORDER BY entity_type, entity_oid, issue_code;
```

The report is an upgrade-time snapshot, not a live validation result. It contains
record IDs and reason codes, not configuration values. To resolve a flagged
variant or host, review its original data in the `trash_*` columns and explicitly
save a supported pipeline and corrected UXON in its editor. If there is no
replacement for a custom recipe, port it first. Do not run records with missing
pipeline selections. An Azure host needs an explicit `app_service_name`; do not
infer it from the installation URL. Owners must resolve conflicting `config` and
`default_app_config` values themselves. Keep access to the original configuration
columns restricted: they may contain credentials.

Release retention defaults to the legacy effective value of 4 when not
overridden. The retired relative release path is not mapped. Hosts with a
nonempty relative release path are blocked from automatic selection: migrate
their releases, shared files, web-server mappings and `current` link on a
staging copy before selecting a pipeline. The fixed layout uses `releases`,
`shared`, `current` and the public `exface` link directly under the host
installation root. Confirm `current` and `exface` are links or absent, never
real directories containing data. Configure web-server routing separately;
the v3 package does not regenerate the legacy root `.htaccess` or `web.config`.
Hosts with an empty legacy path receive their migrated settings but must also
select the prototype explicitly after inspection (`verify_fixed_release_layout`).
Use the former project recipe in `trash_deployment_recipe` as the selection guide.

Existing build and
deployment history is left unchanged; `ota_available = NULL` allows legacy
artifact lookup. The migrations do not activate on-demand deployment.

The legacy OTA protocol has no per-attempt callback ID. Keep only one running
updater for a host. An interrupted update can keep its package selected ahead
of newer publications. Before clearing a stuck run, stop or confirm termination
of the old updater so it cannot send late callbacks, then mark the run failed.

New packages are served through an authenticated Deployer facade route.
They can contain application secrets; deny direct web access to the `.packages`
directory under every project and restrict filesystem permissions to the
Deployer service account, including with Windows ACLs. Verify this explicitly
under IIS and nginx; Apache's stock Workbench rules already deny dot paths.

For rollback, prefer restoring the pre-upgrade backup. The SQL down migrations
restore the old configuration columns and retain v3 data under `trash_*` names;
records created on v3 still need manual v2 configuration. Reconcile retained
`trash_*` data before attempting another down migration.
