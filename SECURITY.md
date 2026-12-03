# Security Policy

## Supported versions
| Version | Supported |
|---|---|
| 0.1.x | Yes (pre-release; fixes land on `main`) |

## Reporting a vulnerability
Please **do not open a public issue**. Use GitHub's private vulnerability reporting ("Security" tab → "Report a vulnerability") on this repository.
Include affected version, steps to reproduce, and impact. We aim to acknowledge within 5 working days and to ship a fix for Critical/High issues before disclosure. Credit is given unless you ask otherwise.

## Security practices
- Threat model: `THREAT_MODEL.md`. Audit results: `SECURITY_AUDIT.md`.
- No runtime dependencies; dev dependencies checked with `composer audit`.
- Every commit is scanned with gitleaks; no secrets, dumps or backups belong in the repository.
- Administrator-only access enforced server-side on every route; site-to-site calls are HMAC-signed, scoped, time-limited and replay-protected.
- Releases are blocked while any known Critical or High finding is open.

## If a secret is committed
Stop the release, revoke/rotate the credential, remove it, assess and rewrite history if needed, and document the incident in `SECURITY_AUDIT.md`.
