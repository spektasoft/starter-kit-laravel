# Security event logging

Security events use the `security.event` message and include an action, outcome, target type and ID, UTC timestamp, and actor ID when known. A related ID may be included. Never log credentials, tokens, recovery codes, request bodies, command output, exception details, or configuration contents.

## Configure

The example uses `LOG_CHANNEL=stack` and `LOG_STACK=daily`; `LOG_DAILY_DAYS` retains 14 files by default. Choose a retention period and provide enough disk space. Forward logs securely before local rotation deletes them. Existing deployments must update logging settings and rebuild cached configuration. The `single` channel does not rotate.

Events use the `info` level. A higher `LOG_LEVEL` or null channel suppresses them. Match maintenance alerts to their existing severity. Protect log access and integrity, encrypt logs in transit and at rest, and keep host clocks synchronized.

Logging is best effort: app operations continue if a destination fails. Successful changes are logged after commit; denied and failed operations are logged immediately. Bulk credential revocation and token pruning each emit one event. CLI events record exit status. Application logs cannot identify who changed settings such as the Super User allowlist, so record those changes in a protected deployment audit.

## Test alerts

Monitor disk space and forwarding health. In a disposable environment:

1. Route `security.event` to a test destination. Match `action=maintenance.command`, `outcome=failure`, and `target_id=sanctum:prune-expired`.
2. Run `APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= php artisan sanctum:prune-expired --hours=24` with uncached configuration. The missing token table should make the command fail. Confirm the alert has the command, outcome, timestamp, and null actor, with no arguments, exception details, or configuration values.
3. Disconnect the destination and repeat. Confirm independent monitoring detects the outage. Restore it, rerun the command, and confirm delivery.
