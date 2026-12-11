# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

`mercator-netbox` is a Laravel Zero 12 CLI application that performs **one-way synchronisation from NetBox → Mercator** (cartographie du SI). It reads NetBox through its REST API with a read-only token and creates/updates objects in Mercator through its REST API. It is the sibling of `mercator-glpi` (same architecture, same Mercator client).

Conventions: code and identifiers in English; comments, log messages, CLI output and README in French. License GPL.

## Non-negotiable rules

- **Never write to NetBox.** `NetboxClient` only issues GET requests (a test enforces it); the token is read-only. The only writes to NetBox are the dev seed scripts (`./netbox.sh seed`, `seed-extras`) on the local Docker instance.
- **The NetBox id lives in `ext_refs` only** (`{NETBOX}<id>`, or a per-model tag on shared endpoints), never in `description`.
- **Never destroy other sources' data**: `ext_refs` from other sources (`{GLPI}…`) are preserved in place, Mercator objects tagged only by another source are never cleaned, relations to non-NetBox objects are kept when merging links.
- **No secrets in the repo**: `.env` and `.netbox-token` are git-ignored; tokens are never logged.
- **No real network calls in tests.**
- **Report divergences** (Mercator API behaviour, NetBox data quirks) instead of silently working around them.
- Mercator object names: **max 64 characters** (verified on the live API; Mercator's request files use `max:64` since 2026.12.10, except roles and perimeters) and unique per perimeter.

## Commands

```bash
php application netbox:sync                      # all types, imposed order
php application netbox:sync --type=sites,racks   # some types (order stays imposed)
php application netbox:sync --dry-run            # no writes to Mercator
php application netbox:sync --site=dm-akron --tenant=initech --perimeter=2

./vendor/bin/pest                                # tests
./vendor/bin/pest tests/Unit/PrefixTreeTest.php  # one file
./vendor/bin/pint                                # code style
```

CI (`.github/workflows/tests.yml`) runs `pint --test` and `pest` on PHP 8.3 and 8.4, plus a production install (`--no-dev`) and smoke test on PHP 8.2, for every pull request and push to `main`.

PHP versions: the connector runs on **PHP ≥ 8.2**; dev tools (Pest 4, Pint) need 8.3. `composer.json` pins `config.platform.php` to 8.3.0 so the lock never pulls a runtime dependency that drops 8.2 (Symfony 8 requires 8.4) — do not remove it, and keep the PHP 8.2 CI job green.

Types (in `SyncPlan::ORDER`): `tenant_groups`, `tenants`, `owner_groups`, `owners`, `sites`, `locations`, `racks`, `networks` (opt-in), `vlans`, `subnetworks`, nine device types (`physical_switches` … `workstations`), `clusters`, `logical_servers`, `vm_links`, `cluster_links`, `physical_links`.

## Docker (local NetBox and Mercator)

Always go through the scripts: they take a per-project `flock` (`/tmp/docker-compose-<project>.lock`, shared with mercator-glpi's `mercator.sh`). Never run raw `docker compose` lifecycle commands on these stacks, and ask before restarting a stack that looks down: another session may be using it.

```bash
./netbox.sh start | stop | status | logs | url | token | seed | seed-extras
./mercator.sh start | stop | status | logs | update
```

NetBox: http://localhost:8001 (`admin`/`admin`), demo data from `netbox-demo-data` (`seed`), plus `seed-extras` (cluster hypervisors, VM hosts, owners — absent from the demo data). Mercator: http://localhost:8000 (`admin@admin.com`/`password`).

## Configuration

`.env.sample` lists everything; all config goes through `config/netbox.php`. Notable keys: `NETBOX_URL`, `NETBOX_TOKEN` (v2 `nbt_<key>.<secret>` or v1), `NETBOX_SITES` / `NETBOX_TENANTS` / `NETBOX_TAGS` (scope filters), `NETBOX_ALLOWED_STATUSES[_<FAMILY>]` (`_CABLES` does **not** inherit the global list), `NETBOX_DEVICE_ROLES_<TYPE>` (device routing by role slug/name), `NETBOX_SYNC_NETWORKS`, `NETBOX_SYNC_POWER_CABLES`, `NETBOX_ORPHANS=delete|old|keep`, `MERCATOR_URL` / `MERCATOR_LOGIN` / `MERCATOR_PASSWORD`, `MERCATOR_PERIMETER_ID`, `SYNC_DRY_RUN`, `LOG_LEVEL`.

## Architecture

Strategy pattern: a `SyncHandler` + pure Mapper per type, one central `NetboxSyncService`.

```
NetboxSyncCommand        — CLI, options, $handlers / $links maps, output, stats
SyncPlan                 — imposed order, opt-in types, implicit links in partial runs
DeviceRoleRouter         — singleton: role → device type, conflicts, unrouted devices
NetboxSyncService        — read NetBox, filter, reconcile, create/update, ext_refs,
                           perimeter_id, owner_id/responsible_id, dry-run, orphans
  ├── Handlers/          — one per NetBox model (Devices/, Entities/ subfolders)
  ├── Mappers/           — pure field mapping (Concerns: AppendsUnmappedFields,
  │                        ResolvesLocation, WarnsUnresolvedReferences)
  ├── Contracts/         — SyncHandler + optional capability interfaces (below)
  └── Concerns/          — AppliesOwnership, ComparesMercatorValues,
                           FiltersMercatorPerimeter, ReadsNetboxExtRefs
PrefixTree               — closest enclosing prefix per VRF, linear (≤32/128 lookups each)
Links/                   — VmLinkSyncService, ClusterLinkSyncService, PhysicalLinkSyncService
NetboxClient             — GET only, pagination via `next`, retry 429/5xx, per-run cache
MercatorClient           — Mercator REST (Bearer), same as mercator-glpi + get(endpoint, id)
```

### Sync algorithm (`NetboxSyncService::sync`)

1. Read NetBox with `netboxQueryParams() + netboxScopeParams()`; **status is filtered client-side** (NetBox answers 400 to a status that is not a valid choice for the model), then `filterItem()`.
2. If scope filters are active, a **probe** reads the whole collection with `fields=PROBE_FIELDS` to know which tagged Mercator objects are merely out of scope (kept) and to compute homonyms over the full population. If a handler needs a new field for homonym labels or `prepareContext()`, add it to `PROBE_FIELDS`.
3. Sort by `_depth` (parents first).
4. Read Mercator (404 → `endpoint_missing`), build reference indexes (`sites`, `buildings`, `bays`, `vlans`, `subnetworks`, `networks`, `entities`), merged with `runRefs` — references created earlier **in the same run**, including dry-run negative ids (`-netboxId`).
5. Per item: map → normalise name (≤64) → homonym suffix → match by tag, else by name among objects not tagged by this handler → `reserveName()` (adds `(#id)` rather than risking a 422) → ext_refs (tag replaced in place) → perimeter → **skip if unchanged** (`ComparesMercatorValues`: Mercator wraps descriptions in `<p>` via HTMLPurifier) → update / create → index the new reference.
6. Orphans per `NETBOX_ORPHANS`: tagged → delete; untagged → `[OLD] name`; other sources and out-of-scope objects untouched; untagged objects untouched when scope filters are active. `ReportsOrphans` handlers (entities) only log.

### Optional handler contracts

`SupportsCustomExtRefsTag` (per-model tag, entities), `DisambiguatesHomonymNames` (`homonymLabels()`), `RestrictsNameFallback`, `SupportsBayResolution` / `SupportsVlanResolution` / `SupportsNetworkResolution` (load that index for the mapper), `PreparesContext` (data computed over the whole population, e.g. prefix parents), `YieldsSharedRecords` (shared entity: lower-priority model only adds its tag, so nothing ping-pongs), `ReportsOrphans`.

### Key behaviours

- **Entities**: tenant groups, tenants, owner groups, owners → Mercator `entities`, tags `{NETBOX-TENANTGROUP|TENANT|OWNERGROUP|OWNER}`; same-name tenant and owner share one entity. They run **first**: every other endpoint gets `owner_id` ← tenant, `responsible_id` ← owner (`AppliesOwnership`, tag only; `null` when NetBox has none; key omitted + one warning when the entity is missing; description fallback on a Mercator without these fields, detected per endpoint).
- **Devices**: `dcim/devices` read once (client cache) and routed to nine endpoints by role; a role routed to two types is a FAILURE; types without routed roles are skipped; unrouted devices reported once.
- **Links**: Mercator replaces a relation wholesale when its key is sent. `MergesNetboxRelations` GETs the record, replaces only links to `{NETBOX}`-tagged targets, keeps others, PUTs only on change (with `name`). `cluster_links` writes on the physical server side (a Mercator cluster record does not expose its servers via the API).
- **Physical links** (cables): matched by tag only (no name), breakout pairs tagged `{NETBOX-CABLE-<n>}<id>`; all 24 end fields sent (null except resolved ends); circuits and (by default) power cables skipped.
- **Never send** a VLAN's or network's `subnetworks` list: Mercator would reassign all subnets. The link is the subnet's `vlan_id` / `network_id`.
- `network_id` is only sent once networks are "managed" (a tagged network exists or `NETBOX_SYNC_NETWORKS=true`).

## Adding a new type

1. Mapper in `app/Services/Netbox/Mappers/` (`map(array $item, array $context): array`, use `AppendsUnmappedFields`; never set `ext_refs`, `perimeter_id`, `owner_id`, `responsible_id`).
2. Handler in `app/Services/Netbox/Handlers/` implementing `SyncHandler` (+ optional contracts). No container registration needed (autowiring).
3. Add the type to `SyncPlan::ORDER` (and `OPT_IN` if needed) and to `NetboxSyncCommand::$handlers`; `SyncPlanTest` checks both agree.
4. Add the NetBox model to the token's View permission in `./netbox.sh token` and the README.
5. Tests with real fixtures captured from the dev NetBox (`tests/Fixtures/netbox_*.json`), then a dry-run, a real run and a second run (expect 0 changes) on the dev stacks.

## Tests

Pest, with in-memory doubles in `tests/Support/`: `FakeNetboxClient` (responses as arrays or `callable(params)`, records calls) and `FakeMercatorClient` (enforces name uniqueness per perimeter → 422, stores relations, 404 for `missing` endpoints, records `writes`). `NetboxClient`/`MercatorClient` are tested with `Http::fake()`. `phpunit.xml` sets `LOG_CHANNEL=discard`; `captureLogs()` collects log records. Fixtures are real NetBox 4.7.6 responses.
