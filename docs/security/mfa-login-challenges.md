# API MFA login challenges

Challenges expire after five minutes. Set `MFA_LOGIN_CHALLENGE_LIFETIME` to a positive number of seconds to change the limit.

Generate a dedicated 32-byte key:

```sh
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

Store it as `MFA_LOGIN_CHALLENGE_KEY` in the secret manager and use the same value on every API instance. Never commit it or reuse `APP_KEY`. Without a valid key, challenges cannot be issued or completed.

## Rollout and rotation

1. Confirm challenge records, recovery-code updates, and Sanctum token writes share one transaction on the deployment database.
2. Apply the challenge schema, then configure the same key and lifetime on every API instance.
3. Switch all challenge issuers and verifiers together. Do not accept the old key or allow challenge reuse.
4. Tell clients to restart password login if a challenge is rejected.

Changing the key invalidates in-flight challenges. Routine and emergency rotation both require a new key on every instance at once. Rotation does not revoke existing Sanctum tokens; revoke those separately if needed.

Keep single-use checks during rollback. Roll back only to code that verifies the dedicated key and consumes stored challenge state atomically. Otherwise, disable MFA challenge completion until compatible code is available.

## Verify before rollout

Use the deployment database engine and transaction settings:

- Race two completions of one challenge. Exactly one should succeed and create one token.
- Race two challenges using the same recovery code. Only one should succeed.
- Force a token write failure. The challenge must remain unused and the recovery code usable until expiry.

SQLite results do not verify race behavior on MySQL, MariaDB, PostgreSQL, or SQL Server.
