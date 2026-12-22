# Multisite feasibility report

Status: report only, as briefed. No code changes. Date: 2026-12-22.

## Today

- SiteCourier refuses to run on multisite. `Plugin::problems()` adds a hard `multisite` problem, so no hooks run and the admin shows "SiteCourier does not support multisite yet". `Jobs::prepare` also refuses when either peer reports `multisite` in `op_info`. Diagnostics lists "Single site (multisite unsupported)".
- `Db::foreign_prefixes()` already treats `wp_2_…` as another install's prefix and never touches it. On a network's main site that would protect the subsites, but the whole plugin is blocked before that matters.

## What multisite changes

| Area | Single site | Multisite |
|---|---|---|
| Tables | `{prefix}*` | Network tables under the base prefix (`blogs`, `site`, `sitemeta`, `signups`, `registration_log`, `blog_versions`), the main site's tables under the base prefix, each subsite under `{base}{N}_` |
| Users | `users`, `usermeta` belong to the site | `users` and `usermeta` are shared by every subsite. Roles live in `{base}{N}_capabilities` / `{base}{N}_user_level` meta keys |
| Uploads | `wp-content/uploads` | Main site in `uploads`, subsites in `uploads/sites/N` |
| Addresses | `home`, `siteurl` | Also `domain` + `path` per row in `blogs` and `site`; subdomain or subdirectory install; constants in `wp-config.php` (`DOMAIN_CURRENT_SITE`, `PATH_CURRENT_SITE`, `SUBDOMAIN_INSTALL`) |
| Plugins | `active_plugins` option | Also network-activated plugins in `sitemeta.active_sitewide_plugins` |
| Who may act | `manage_options` (filterable) | Super admin (`manage_network`) for anything that touches network tables |

## Scenarios

| # | Scenario | Feasible? | Why |
|---|---|---|---|
| A | Whole network → whole network | **Yes, best first step** | Same structure on both sides. Copy every table under the base prefix and the whole `uploads` folder. IDs stay identical because both users tables are replaced as a whole, so rule 4 is not at risk. Needs: network activation and a Network Admin page; a super-admin capability check; address replacement for every `blogs.domain/path` and `site.domain/path`, not only `home`; refuse when one side is a subdomain install and the other a subdirectory install (the `wp-config.php` constants cannot be changed by a plugin; rule 10). |
| B | One subsite → single site (extract) | **Yes, second step** | Copy the `{base}{N}_*` tables, renamed to the destination prefix, plus `users`/`usermeta` filtered to users who have a role on site N. Rename the `{base}{N}_capabilities` keys. Move `uploads/sites/N` to `uploads` and rewrite those URLs. The destination's users table is replaced as a whole, so there are no ID collisions. The filtered user copy has to be done on the source in PHP, never with SQL sent by the remote side (security invariant). |
| C | Single site → new subsite in a network | **Not recommended** | The network's shared `users` table already holds other users. Imported user IDs collide with them, so every user reference must be remapped: `post_author`, `comments.user_id`, `usermeta`, and any plugin table with a user column. Plugin columns are unknown, so this cannot be made safe in general (rules 4 and 5). |
| D | Subsite → subsite (same or another network) | **Not recommended** | Same user-ID problem as C, plus blog IDs referenced in network tables. |
| E | Content sync (ADR-014) for one subsite | **Possible later** | Sync already remaps IDs by path keys, and it works on one site's posts. It would need `switch_to_blog()` around the scan and apply, and a user mapping by login/email for authors. This is the safe way to move content between subsites, instead of C and D. |

## What stays the same

Staging tables followed by one `RENAME`, the snapshot backup before every write, HMAC-signed ops with scopes, resumable jobs, and the refusal of serialized objects all carry over unchanged. Backups of a network are larger (all subsites), so the free-space check matters more.

## Risks

- **Data loss on the network** if a subsite job ever touches network tables or another subsite's prefix. Mitigation: one helper that returns the exact table list for a job's scope, plus a test that a subsite job never names another prefix.
- **Lock-out**: replacing `users` on a network logs out every super admin. The relogin token flow already exists for pulls and would need to work in Network Admin.
- **Domain mapping plugins** keep their own tables and options. They are copied, but their domains are not rewritten. Warn instead of guessing.
- **Scale**: networks with thousands of subsites mean thousands of tables. The per-table job state and `information_schema` queries would need a check at 10,000 tables.

## Recommendation

1. Keep multisite blocked in the next release.
2. If the owner wants it, build A (whole network ↔ whole network) as its own release with its own ADR, e2e suites on a Docker network pair (subdirectory and subdomain) and a threat-model update. Rough size: similar to the 0.4.0 sync work.
3. Then B (subsite extract).
4. Use sync (E) for content between subsites; do not build C or D.

Decision needed from the owner before any code: whether to do step 2 at all.
