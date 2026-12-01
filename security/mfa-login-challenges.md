# API MFA Login Challenges

## Configuration

API MFA login challenges expire after five minutes by default. Set `MFA_LOGIN_CHALLENGE_LIFETIME` to a positive number of seconds to change this lifetime. The service owner must approve the lifetime and rollout policy before production rollout.

Generate an independent 32-byte signing key with `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'`. Store the output in the secret manager as `MFA_LOGIN_CHALLENGE_KEY` and provide the same value to every API instance. Do not reuse `APP_KEY` or commit the secret to source control. Missing or invalid signing configuration prevents MFA challenge issuance and completion.

## Initial rollout

1. Confirm that the challenge table, user recovery-code updates, and Sanctum token writes use the same transactional database connection on the deployed database engine.
2. Apply the challenge schema before deploying application code that uses it.
3. Provision the same dedicated signing key and approved lifetime on every API instance.
4. Switch challenge issuers and verifiers together so no instance accepts the legacy signing key or uses legacy multi-use completion behavior.
5. Ask clients to start a fresh password login when an in-flight challenge is rejected after the cutover.

A coordinated signing-key cutover invalidates in-flight challenges signed with the previous key. Those challenges cannot complete after the cutover; users must start password login again.

## Rotation

For routine rotation, choose a deployment window, provision a new independently generated key on every API instance, and switch issuers and verifiers together. This policy intentionally rejects all challenges issued before the switch. Clients must restart password login after a rejected challenge.

For emergency rotation, replace the key on every API instance as one coordinated change, verify that challenge completion uses only the new key, and require clients to restart any rejected login. Revoke affected Sanctum tokens separately if the incident requires it; signing-key rotation does not revoke existing access tokens.

Rollback must keep single-use challenge enforcement enabled. Roll back application code only to a version that verifies the dedicated key, checks persisted challenge state, and consumes the challenge atomically. Do not restore legacy completion behavior or accept the old key as a fallback. If no compatible version is available, disable MFA challenge completion until a compatible release is deployed.

## Verification before rollout

Use the same database engine and transaction configuration as deployment. Run two independent connections against one challenge and verify that exactly one completion succeeds and exactly one Sanctum token is stored. Also race two distinct challenges that use the same recovery code and verify that only one succeeds. Force a token write failure and verify that the challenge remains unconsumed and its recovery code remains usable before expiry.

Confirm that the challenge store, user rows, recovery-code updates, and Sanctum token table participate in one transaction on the deployed connection. SQLite-only results do not establish race behavior for MySQL, MariaDB, PostgreSQL, or SQL Server.
