# Releasing charchy/send-laravel

A release is a **signed, annotated git tag** `vX.Y.Z` on `main`. Packagist builds each version from its tag on GitHub, and `.github/workflows/release.yml` creates the GitHub release from `CHANGELOG.md`. No token is stored anywhere: Packagist's GitHub integration watches the repository.

## Once: connect Packagist

1. Sign in to https://packagist.org **with GitHub**, as an account that can admin `charchyy/charchy-send-laravel`. Signing in with GitHub is what lets Packagist install its webhook on the repository.
2. **Submit** → `https://github.com/charchyy/charchy-send-laravel` → Check → Submit. The package name comes from `composer.json`: `charchy/send-laravel`. The first account to submit a `charchy/` package owns the `charchy` vendor name. Do this before anyone else can.
3. On the package page, the **Auto-update** notice must be gone. If Packagist says the package is not auto-updated, open https://packagist.org/profile → **Connect / Sync GitHub**, or add the webhook by hand: Settings → Webhooks → `https://packagist.org/api/github?username=<packagist user>`, content type `application/json`, secret = your Packagist API token, event: push.
4. Add the other maintainers on the package page (**Maintainers**). Turn on two-factor authentication for every Packagist maintainer.

Until the first tag, Packagist only shows `dev-main`.

## Once: protect release tags

Settings → Rules → Rulesets → **New tag ruleset**: tags matching `v*`, enforcement **Active**, rules **Restrict creations**, **Restrict updates**, **Restrict deletions** and **Block force pushes**, bypass list: repository admins only. This is the same as the Node SDK. A pushed tag is a published version on Packagist, so only maintainers may create tags, and nobody may move one.

## Every release

1. On a branch, bump `const VERSION` in `src/CharchySend.php` and add the `CHANGELOG.md` entry `## X.Y.Z — YYYY-MM-DD` (a test keeps the two equal). Merge to `main` once CI is green.
2. Tag that commit on `main`, signed, and push the tag:
   ```bash
   git switch main && git pull
   git tag -s vX.Y.Z -m "vX.Y.Z"   # -s signs (GPG or SSH signing); -a if you have no signing key
   git push origin vX.Y.Z
   ```
3. The **Release** workflow checks that the tag is annotated, that it is on `main`, that it matches `VERSION`, and that `CHANGELOG.md` has a dated entry. It then creates the GitHub release with that entry as notes (versions below 1.0 are marked pre-release).
4. Within a minute, https://packagist.org/packages/charchy/send-laravel lists `vX.Y.Z`. If it doesn't, press **Update** on the package page, and check the webhook (step 3 above).

If the workflow fails, the tag is already public. Fix the cause in a new commit and release `vX.Y.Z+1`. Never move or delete a pushed tag: Packagist and every lock file have already seen it.

## Before tagging

- CI is green on `main`: the PHP 8.2–8.5 × Laravel 11–13 matrix, the lowest-versions job, Pint, PHPStan and the dist check.
- Optional, against the real API with a test key: in a Laravel app, `composer require charchy/send-laravel:dev-main`, set `CHARCHY_SEND_KEY=chy_test_…` and `MAIL_MAILER=charchy`, then in `php artisan tinker`: `Mail::raw('ok', fn ($m) => $m->to('delivered@sim.charchy.krd')->subject('Release check'))`.

## A new Laravel major

Widen the `illuminate/*` and `orchestra/testbench` ranges in `composer.json`, add the version to the CI matrix (with its PHP floor), and release a minor version.
