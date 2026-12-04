# Architecture Decision Records

Format: decision · alternatives · why.

## ADR-001 Plain PHP plugin, zero runtime dependencies
Alternatives: Composer libraries (phpseclib, Action Scheduler, a ZIP library).
Why: the plugin can read and replace a whole site; every dependency is attack surface and a supply-chain risk. PHP's `hash_hmac`, `random_bytes`, `openssl_*` and WordPress APIs cover everything needed. Dev-only tools (PHPUnit, PHPCS) live in `require-dev` and never ship.

## ADR-002 Minimum PHP 7.4, WordPress 6.2, MySQL 5.7 / MariaDB 10.3
Alternatives: PHP 8.1+.
Why: shared hosts still run 7.4; nothing we need requires 8.x. Tested in PHP 8.1 containers and linted on 7.4. Multisite is **not supported in v1** (activation is blocked network-wide).

## ADR-003 No build step for the admin UI (vanilla JS + CSS)
Alternatives: React/TypeScript via `@wordpress/scripts` or Vite.
Why: a build chain adds hundreds of npm packages for one admin screen; shipping readable source keeps the plugin auditable by its users (a stated goal). Uses `wp.apiFetch` from core. Revisit if the UI grows past what one module can hold.

## ADR-004 The reachable site is always the server; the driver is always the HTTP client
Alternatives: relay server, built-in tunnel, browser-mediated transfer.
Why: covers all required source/destination pairs (localhost included) with no third party and no inbound port. Relays would create a mandatory external service. Tunnels are documented as optional.

## ADR-005 Shared-secret HMAC request signing, secret chosen by the requester and approved by the owner
Alternatives: WordPress Application Passwords; asymmetric keys (sodium/ECDH); OAuth.
Why: Application Passwords grant a full user session and ride on Basic auth; we need scoped, revocable, machine-only access. `ext-sodium` is missing on some hosts. HMAC-SHA256 with `hash_equals`, timestamps and a nonce table is a standard construction (no custom crypto). The secret travels once, over HTTPS, inside the pairing request and is useless until the owner approves.

## ADR-006 Secrets encrypted at rest with AES-256-GCM, key derived from WordPress salts
Why: protects secrets in DB dumps/backups that leave the server without wp-config. Consequence (documented): rotating `AUTH_KEY`/`SECURE_AUTH_KEY` breaks connections; re-pair.

## ADR-007 No SQL dumps; structured schema + JSON rows + temp tables + atomic RENAME
Alternatives: mysqldump/SQL file import (Duplicator/AIOWPM style).
Why: executing SQL from another server is remote code execution by another name. Structured schema lets the receiver build DDL from validated parts; rows go through prepared inserts. Temp tables + one `RENAME TABLE` statement mean a failed import never touches live tables, and the renamed originals are a free, instant backup.

## ADR-008 No archives; per-file chunked transfer with manifests
Alternatives: ZIP/custom archive.
Why: removes ZIP-slip, zip-bomb and big-archive memory issues; per-file manifests make resume and diffing natural. Cost: more HTTP requests (mitigated by batching small files).

## ADR-009 Own serialized-string walker instead of `unserialize()`
Alternatives: `unserialize()` + recursive replace + `serialize()` (WP-CLI approach).
Why: rows can come from a remote site; `unserialize()` on untrusted data allows object injection. A tokenizer that only rewrites string tokens and their byte lengths is safe and preserves unknown classes byte-for-byte.

## ADR-010 Job runner on own table, ticked by browser, WP-Cron and WP-CLI
Alternatives: Action Scheduler; long requests.
Why: no dependency; short budgeted steps survive shared hosting limits; three tick sources share one engine.

## ADR-011 Capability `manage_options` (filterable via `sitecourier_capability`), enforced in every route callback
Why: spec requires administrators only; a dedicated custom cap would need role management UI. Every admin route uses one `permission_callback`; remote routes never accept cookie auth.

## ADR-012 Test harness: Docker Compose with two real WordPress sites
Why: honest end-to-end evidence. `site-b` plays "local": it can reach `site-a` but `site-a` cannot reach it. Plain HTTP + private Docker IPs are allowed there only via `SITECOURIER_ALLOWED_HOSTS` in the harness wp-config.

## ADR-013 Synchronization scoped to posts/pages/CPT content with conflict detection
Why: generic bidirectional DB sync is unsafe (IDs, WooCommerce orders). v1 supports a clearly defined subset and warns elsewhere.
