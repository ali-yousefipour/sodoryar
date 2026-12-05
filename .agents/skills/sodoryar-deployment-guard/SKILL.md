---
name: sodoryar-deployment-guard
description: Verify Sodoryar GitHub Actions, isolated shared-host FTP scope, release payload and post-release PHP health; prevent deployment for development-only changes.
---

# Deployment guard

- Read `.github/workflows/deploy-shared-host.yml` and run `php scripts/check-deployment-scope`. Keep source validation and disposable MariaDB integration required before FTP upload; PR runs must never deploy.
- `scripts/deployment-scope.py` classifies runtime changes. Skills, tooling, tests and docs do not deploy by themselves; unknown paths fail closed and explicit manual dispatch remains a deployment request. Root runtime Composer files still require deployment.
- FTP account root `.` is dedicated/jailed to Sodoryar; HTTPS origin is exactly `https://taxiranico.ir`. Preserve ownership marker/challenge verification before writes, non-destructive mirror, staged router publication and PHP readback. Never target parent directories, other shared-host applications or add delete flags.
- The payload is `public/`, protected `src/`, production `vendor/` and existing private-host controls. Development tools and skills must remain outside it. Credentials come only from existing GitHub secrets/environment; never write credentials to repository files or logs.
- Follow `docs/FINANCE_RELEASE_AND_RECOVERY_1405.md` for authorized migration/recovery. Do not manually deploy merely to verify tooling. After an authorized runtime release, inspect Actions and use `python scripts/smoke-production.py` for read-only health; report the deployed commit separately from local HEAD.
