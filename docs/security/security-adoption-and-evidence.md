# Security adoption and evidence

Use this guide to put the starter kit's security controls into operation and record what you verify. The code and tests support technical controls; they do not establish compliance or production readiness. Verify each control in your own environment.

## Adopt the controls

### Production setup

- Set `APP_ENV=production`, `APP_DEBUG=false`, and the public HTTPS `APP_URL`; cache configuration. Check TLS, proxy trust, and response headers at the deployed edge using [production transport and session security](production-transport-and-session.md).
- Set exact CORS origins and Sanctum stateful hosts. Test allowed and denied origins, cookies, CSRF, API requests, and preflight requests.
- Store application and service secrets in your secret manager. Restrict and encrypt session storage and backups. Plan for existing sessions before enabling session encryption.
- Expose only `public/` through the web server. Keep remote Artisan HTTP operations disabled in production.

### Privileges and credentials

- Name the people or teams who approve, review, and remove administrators. Provision verified identities through `AUTH_SUPER_USER_IDS` or the documented Shield roles; public registration must not grant privilege.
- Keep `ADMIN_PANEL_RESTRICT_ACCESS=true` unless an owner approves the weaker admission checks. Enroll administrators in MFA and store recovery codes securely. Review access after identity or environment changes.
- Choose and record the API token lifetime. It defaults to 24 hours; scoped tokens are required for integrations that write. Follow [API authentication and account access](api-authentication-and-access.md) when replacing legacy wildcard tokens or reviewing revocation.
- Configure `MFA_LOGIN_CHALLENGE_KEY` on every instance, separately from `APP_KEY`. Assign an owner for rotation; rotation invalidates in-flight challenges, not existing API tokens. See [API MFA login challenges](mfa-login-challenges.md).

### Audit events

- Choose log retention, access, forwarding, alert destinations, and response owners. Retain `info` messages on the configured default log channel, and forward events by matching the `security.event` message; follow [security event logging](security-event-logging.md).
- In a disposable environment, verify a successful and failed event, test alert delivery, and confirm independent monitoring detects an interruption. Keep a separate protected record of infrastructure and allowlist changes, which app events cannot attribute.

### Backup and restore

- Choose the database, encrypted off-site destination, password custody, retention, schedule, notification route, and recovery operators. Use separate write and read-only recovery credentials. Configure and monitor backups using [backups and restore](../operations/backups.md).
- Restore an archive retrieved from the isolated destination into empty disposable targets. Verify a synthetic database record, public and private media hashes, and public, denied unauthenticated, and authorized private-media access.
- Record the archive time, database engine, commands, duration, recovery time and data loss, results, and open risks. The repository's restore exercise is still unverified; no off-site archive has been retrieved and checked.

### Releases

- Run the [release security gate](release-security-gate.md) on a clean checkout at the reviewed tag. Review its evidence before signing; a failed check blocks archive creation.
- Rehearse [release deployment and recovery](release-deployment-and-recovery.md) in a disposable Laravel/database environment. Verify signature rejection, staging and migration failures, and rollback to schema-compatible code.
- Do not deploy with real data until restore and migration recovery are verified. Code rollback does not undo database migrations.

## Control and evidence map

Annex A references are topic pointers only. Applicability and effectiveness must be assessed by the organization.

| Control area | Starter kit support | Downstream evidence and owner work |
|---|---|---|
| Administrator provisioning and review (A.8.2, A.5.18) | Panel admission checks; [API access guide](api-authentication-and-access.md). | Keep approved administrator records and periodic access reviews. The application owner approves grants and removals. |
| Resource access restrictions (A.8.3) | Policies restrict access to application resources; [API access guide](api-authentication-and-access.md). | Keep authorization test results and access policy reviews. The application owner defines resource access rules. |
| Tokens and MFA (A.8.5, A.8.26) | Bounded tokens, credential revocation, and single-use challenges; [API access](api-authentication-and-access.md), [MFA challenges](mfa-login-challenges.md). | Record lifetime, key custody/rotation, revocation checks, and database-engine challenge tests. The security owner approves exceptions. |
| Configuration and transport (A.8.9, A.8.20, A.8.21) | Production, session, and CORS guidance; [transport guide](production-transport-and-session.md). | Keep effective settings, edge/proxy and cookie test results. The infrastructure owner secures DNS, TLS, hosts, and network boundaries. |
| Audit events (A.8.15, A.8.16) | Structured events exclude secrets; [event logging guide](security-event-logging.md). | Keep redacted event samples, alert results, retention, and access settings. The operations owner monitors and responds. |
| Backup and recovery (A.8.13, A.5.30) | Protected backup and restore procedure; [backup guide](../operations/backups.md). | Keep off-site retrieval and restore results, record/media checks, and recovery time. The recovery owner selects provider, retention, and RPO/RTO. |
| Release integrity (A.8.19, A.8.32) | Signed staged releases and rollback procedure; [deployment guide](release-deployment-and-recovery.md). | Keep artifact digest and disposable failure-drill results. The release owner protects signing infrastructure and defines migration recovery. |
| Security checks (A.8.8, A.8.25, A.8.29) | Tests, dependency audits, and redacted secret scan; [release gate](release-security-gate.md). | Keep tagged commit, check results, findings, and approved exceptions with expiry. Maintainers resolve findings and protect the build process. |

## Applicability record

Keep one row per control in the organization's register. Use `not assessed`, `planned`, `implemented`, or `verified`; approve and explain any `not applicable` decision.

| Control | Applicable? and rationale | Owner | Status | Evidence and date | Gap, approval, and review date |
|---|---|---|---|---|---|
|  |  |  |  |  |  |

## Risk record

Assess residual risk using the organization's method. Assign an owner and due date, or record who accepted the risk and when it must be reviewed.

| Risk and impact | Existing support | Likelihood / impact | Owner | Treatment or acceptance and date | Evidence |
|---|---|---|---|---|---|
| Off-site archive may not restore | Encrypted backup and restore procedure | Assess locally |  | Complete isolated restore | Restore record |

## Verification record

Use synthetic data and disposable environments. Redact secrets and personal data from stored evidence.

| Control/check | Environment and date | Command or exercise | Result and evidence link | Operator / reviewer | Limitation or follow-up owner |
|---|---|---|---|---|---|
|  |  |  |  |  |  |

## Open gaps and decisions

- Backup restore from an isolated off-site destination has not been demonstrated.
- Migration compatibility and recovery drills remain unverified.
- Owners still need to decide token lifetimes, administrator provisioning and recovery, log retention and forwarding, backup provider and RPO/RTO, and deployment infrastructure.
- The repository has no live deployment. Edge security, organizational controls, full control applicability, and conformity were not assessed.
