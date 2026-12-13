# Publish a WordPress plugin to Licentra

Use this composite action from your private plugin repository after your Licentra server supports signed publishing. It targets https://licentra.net/api. No Composer installation is needed.

1. In Licentra, edit the product and register the Ed25519 public key already trusted by your plugin for the GitHub channel. Save the one-time token as LICENTRA_RELEASE_TOKEN in a protected licentra-production environment. Restrict deployments to trusted release tags and require review. Never run this job on pull requests.
2. Copy [the workflow](../examples/publish-plugin.yml) to .github/workflows/publish.yml. Replace REPLACE_WITH_REVIEWED_COMMIT_SHA with the full reviewed commit of this repository. Set your slug and directory. Use PHP 8.2+ with zip, curl and sodium.
3. Choose one mode below. Publish a stable GitHub release such as v1.2.0. A normal push does nothing. The action outputs release-id and sha256. A changed archive or changed settings require a new version.

## Directory mode

Use a dedicated, clean folder containing only distributable files. The action adds the product slug as the top-level folder. Make sure it matches the existing installed folder. Exactly one root PHP plugin header must match the version without the v prefix. Set LICENTRA_SIGNING_KEY to the base64 encoding of the original 64-byte Ed25519 secret key in the protected environment. Only use this mode if the release runner is trusted with signing authority.

## Offline signing

Keep the private key offline. Replace directory with archive (a workspace-relative ZIP path) and signature (the detached base64 signature). Remove LICENTRA_SIGNING_KEY. Sign the exact bytes using Licentra's sign-release.php. The archive must be present at that path before this step. The workflow does not fetch release assets automatically.

## Options

Set allow-trial to 'true' only to include trials. Optional metadata includes changelog, minimum-plan, requires-wp, tested-wp and requires-php. Use dry-run set to 'true' to prepare inputs and output sha256 without a token or network upload. Directory mode still needs a signing key. Dry runs do not verify server permissions or detached signatures. Use disposable keys for tests.
