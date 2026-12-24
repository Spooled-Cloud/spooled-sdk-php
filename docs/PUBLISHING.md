# Publishing to Packagist

This guide explains how to set up automatic publishing of the Spooled PHP SDK to [Packagist](https://packagist.org).

## Initial Setup (One-Time)

### 1. Register on Packagist

1. Go to [packagist.org](https://packagist.org)
2. Click **"Login"** or **"Register"**
3. Sign up using your GitHub account (recommended) or email

### 2. Submit the Package

1. Log in to Packagist
2. Click **"Submit"** in the top navigation
3. Enter the repository URL:
   ```
   https://github.com/spooled-cloud/spooled-sdk-php
   ```
4. Click **"Check"** - Packagist will validate the `composer.json`
5. Click **"Submit"** to register the package

The package will be available at:
```
https://packagist.org/packages/spooled-cloud/spooled
```

### 3. Set Up Auto-Update (GitHub Webhook)

#### Option A: GitHub Integration (Recommended)

1. In Packagist, go to your profile → **"Settings"**
2. Click **"Show API Token"** and copy it
3. In your GitHub repository, go to **Settings** → **Secrets and variables** → **Actions**
4. Add these secrets/variables:
   - **Variable** `PACKAGIST_USERNAME`: Your Packagist username
   - **Secret** `PACKAGIST_TOKEN`: Your Packagist API token

When both values are configured, the tag-triggered GitHub Actions workflow attempts to notify Packagist after creating the GitHub Release. The notification is skipped when `PACKAGIST_USERNAME` is unset and is best-effort when it runs.

#### Option B: GitHub Webhook (Alternative)

1. In Packagist, go to your package page
2. Click **"Settings"**
3. Copy the **"Update Package"** webhook URL
4. In GitHub, go to your repository → **Settings** → **Webhooks**
5. Click **"Add webhook"**
6. Configure:
   - **Payload URL**: The Packagist webhook URL
   - **Content type**: `application/json`
   - **Events**: Select "Releases" and "Pushes"
7. Click **"Add webhook"**

## Release Process

### Creating a New Release

1. **Update release metadata before tagging**:
   - Set `Spooled\Version::VERSION` in `src/Version.php`.
   - Add the release entry to `CHANGELOG.md`.
   - Ensure current-version documentation is aligned.
   - Run `composer validate --strict`, `composer format:check`, `composer analyse`, and `composer test`.

2. **Create and push a version tag from the release commit**:
   ```bash
   git tag vX.Y.Z
   git push origin vX.Y.Z
   ```

   Only `vX.Y.Z` works: the workflow refuses a pre-release tag such as `vX.Y.Z-beta.1`.

3. **The tag-triggered `Release` workflow will**:
   - Run PHPStan, code-style checks, and the unit test script on PHP 8.2.
   - Create a GitHub Release whose notes are generated from commits since the previous tag.
   - Notify Packagist only when the `PACKAGIST_USERNAME` repository variable is configured. The notification is best-effort (`continue-on-error`), so verify Packagist separately.

The workflow does not change `src/Version.php` or `CHANGELOG.md`; those must already match the tag.

### Release evidence checklist

These checks are non-blocking operational guidance for release preparation. The automated tag/version checks run only in the tag-triggered release workflow, so they do not block research branches or ordinary commits. Packagist and GitHub caches may update at different times; verify the Composer metadata endpoint and an exact clean install before calling a release published. Never move or recreate an indexed stable tag.

#### Before creating `vX.Y.Z`

- [ ] `Spooled\Version::VERSION` is exactly `X.Y.Z`.
- [ ] `Spooled\Version::USER_AGENT`, `ClientOptions::DEFAULT_USER_AGENT`, and the default `SpooledWorker` registration all derive from that constant.
- [ ] `CHANGELOG.md` contains `## [X.Y.Z] - YYYY-MM-DD`.
- [ ] Release-specific references in `README.md`, `docs/configuration.md`, `docs/workers.md`, tests, and this guide are synchronized or intentionally version-neutral.
- [ ] `composer validate --strict`, `composer format:check`, `composer analyse`, and `composer test` succeed.
- [ ] `composer update` resolves on the oldest supported PHP. There is no `composer.lock` in the repository: applications resolve the dependencies of a library themselves.
- [ ] `git archive HEAD | tar -t` lists no tests, scripts or CI files (see `.gitattributes`).
- [ ] The checked-in gRPC stubs match the intended backend proto. Record the backend commit, proto SHA-256, `protoc --version`, and `grpc_php_plugin` version used to generate them.
- [ ] The generated gRPC classes load with the minimum supported PHP, `grpc/grpc`, and `google/protobuf` versions.
- [ ] `git diff --exit-code` is clean after all generation and validation steps.

#### After pushing the tag

- [ ] `git rev-list -n 1 vX.Y.Z` is the expected immutable release commit.
- [ ] The GitHub Release exists and its displayed version and commit match `vX.Y.Z`.
- [ ] `https://repo.packagist.org/p2/spooled-cloud/spooled.json` contains `vX.Y.Z` with the exact tag commit as both source and dist reference.
- [ ] Any lag in the Packagist package page or detail API is recorded as cache lag rather than treated as proof that the Composer metadata is absent.
- [ ] A clean directory can run `composer require spooled-cloud/spooled:X.Y.Z --no-interaction`.
- [ ] The installed package reports `Spooled\Version::VERSION === "X.Y.Z"`, uses `spooled-php/X.Y.Z`, and registers a default worker as `X.Y.Z`.
- [ ] If Packagist indexed the wrong commit or immutable contents, publish a new patch version; do not move, delete, or recreate the existing stable tag.

### Version Numbering

Follow [Semantic Versioning](https://semver.org/):

- **MAJOR** (1.0.0 → 2.0.0): Breaking changes
- **MINOR** (1.0.0 → 1.1.0): New features, backwards compatible
- **PATCH** (1.0.0 → 1.0.1): Bug fixes, backwards compatible

### Manual Release (Emergency)

If GitHub Actions fails, you can trigger a Packagist update manually:

```bash
# Using curl
curl -X POST 'https://packagist.org/api/update-package' \
  -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer YOUR_USERNAME:YOUR_TOKEN' \
  -d '{"repository":{"url":"https://github.com/spooled-cloud/spooled-sdk-php"}}'
```

Or go to your package page on Packagist and click **"Update"**.

## Verification

After releasing:

1. **Check the GitHub Release workflow**: all required jobs must succeed; the Packagist job may be skipped when `PACKAGIST_USERNAME` is not configured.
2. **Check Packagist**: Visit [packagist.org/packages/spooled-cloud/spooled](https://packagist.org/packages/spooled-cloud/spooled).
3. **Verify the version**: The new version should appear within a few minutes.
4. **Test the exact release in a clean directory**:
   ```bash
   composer require spooled-cloud/spooled:X.Y.Z
   php -r "require 'vendor/autoload.php'; echo Spooled\\Version::VERSION, PHP_EOL;"
   ```

## Troubleshooting

### Package not updating on Packagist

1. Check GitHub Actions logs for errors
2. Verify the webhook is configured correctly
3. Manually trigger an update on Packagist

### composer.json validation errors

Packagist validates your `composer.json`. Common issues:

- Invalid JSON syntax
- Missing required fields (`name`, `description`, `license`)
- Invalid package name format (must be `vendor/package`)

Validate locally:
```bash
composer validate --strict
```

### Tag not triggering release

The tag must have the form `vX.Y.Z`:
```bash
# Correct
git tag v1.0.0

# Wrong
git tag 1.0.0           # does not trigger the workflow
git tag v2.1.3-beta.1   # triggers it, and the workflow refuses it
```

## Links

- [Packagist Documentation](https://packagist.org/about)
- [Composer Versioning](https://getcomposer.org/doc/articles/versions.md)
- [Semantic Versioning](https://semver.org/)
- [GitHub Actions Documentation](https://docs.github.com/en/actions)
