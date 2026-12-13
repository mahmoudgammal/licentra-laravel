# Contributing

Search existing issues first. For a new feature, describe the merchant workflow before starting a large patch. Use a private [security report](SECURITY.md) for sensitive issues.

1. Fork the repository and create a branch from main.
2. Run `composer install` with PHP 8.2 or newer. The test suite uses HTTP fakes and needs no credentials.
3. Keep each pull request focused. Include a regression test and update the README and changelog for user-visible changes.
4. Run `composer validate --strict`, `composer test` and `composer audit`.
5. Open a pull request against main and link its issue. Explain compatibility and retry behavior if you changed checkout or refunds.

Use fictional customer data. Remove personal information, API keys, license keys and private URLs from logs and screenshots. Maintainers squash changes after CI passes and discussions are resolved. Releases follow semantic versioning.
