# Release security gate

Run this gate on the protected build machine before signing a release ZIP. It checks a version tag and creates the release archive only after the checks pass. For deployment steps, see the [release deployment and recovery guide](release-deployment-and-recovery.md).

## Before you start

- Use a complete Git checkout with full history. The command rejects shallow clones, dirty worktrees, and tags that do not point to `HEAD`.
- Check out the reviewed version tag. Do not add release changes after tagging.
- Install PHP 8.3, Composer, Node.js/npm, Git, tar, unzip, and Gitleaks 8.30.1 on the build machine.
- Install dependencies from `composer.lock` and `package-lock.json` so `vendor/` and `node_modules/` are present.
- Use an isolated checkout and an output directory outside the repository. The command creates an ephemeral application key and a private temporary SQLite database, then migrates it before testing.

## Run the gate

1. Check out the version tag and run the command with an absolute ZIP path in the external output directory:

   ```sh
   git checkout v1.2.3
   scripts/prepare-release.sh v1.2.3 /secure/outgoing/application-v1.2.3.zip
   ```

2. Confirm the command reports that checks passed and review the sibling `.checks.txt` file. It records the tag, commit, tool versions, check results, and archive digest without test logs or secret scan reports.

3. Sign only the generated ZIP and deliver it with its detached signature. Follow the [release deployment and recovery guide](release-deployment-and-recovery.md).

The ZIP contains one versioned application root and excludes `storage/`, which deployment links to shared storage. The gate checks that layout and the Composer manifests before publishing the archive.

If a check fails, the command stops without producing a release ZIP. Gitleaks redacts secret values in console output. Do not copy secrets into the evidence file, tickets, or release notes.

## Blocking checks

- The full Laravel suite and frontend production build must pass through `composer test`. This includes the authentication, authorization, admin-panel, token, MFA, and API regression tests present at the tagged commit.
- `composer audit --locked` blocks on any reported Composer advisory.
- `npm audit --audit-level=high` blocks on high and critical npm advisories. Review lower-severity findings before release.
- Gitleaks 8.30.1 scans the tracked source tree and complete Git history. Any finding blocks archive creation.

## Findings and exceptions

- For an unapproved finding, fix the issue in a new commit and version tag, then rerun the gate.
- The command has no exception list or suppression switch. To approve an exception, record the exact finding and affected dependency or file, its impact and mitigation, the approving maintainer and approval link, and an expiry date in the release approval record before proceeding outside the command.
- Do not use an exception for an exposed credential; rotate or revoke it immediately. An expired exception cannot authorize a later release. Remediate the finding or obtain a new approval with a new expiry.

## Limits

These checks provide repeatable release evidence. They do not prove every security flaw is absent, establish production readiness, validate a target host, or complete the separate backup restoration and deployment recovery exercises. Protect the build machine and signing key; an operator who bypasses this command can still create and sign an archive manually.
