# Contributing

[English](CONTRIBUTING.md) | [Português (Brasil)](docs/pt-BR/CONTRIBUTING.md)

## Language and documentation

English is the official and default language for documentation, issues, pull
requests, and commit messages. Brazilian Portuguese documentation is maintained
as a complete translation: start at [README.pt-BR.md](README.pt-BR.md).
The default guides live in `docs/`; their counterparts live in `docs/pt-BR/`.
Benchmark documentation has [English](benchmarks/README.md) and
[PT-BR](benchmarks/README.pt-BR.md) editions.

Update both editions when changing documented behavior. Preserve public
signatures, examples, exception contracts, measurements, environments, and
technical references. Keep the changelog in English when adding release notes.
Do not translate API identifiers or shell commands.

## Development and pull requests

Install development dependencies with `composer install` on PHP 8.2 or later;
the library runtime requirement remains `^8.1`. Use the Composer scripts
defined in [composer.json](composer.json):

- `composer test`: unit tests.
- `composer quality:stan`: static analysis.
- `composer quality:cs`: check formatting.
- `composer quality:fix`: apply formatting.
- `composer quality`: static analysis and formatting checks.

Keep changes focused and explain the problem, resulting behavior, and relevant
validation in your pull request. CI checks Conventional Commit subjects, such as
`fix: handle queued task cancellation` or `docs: clarify I/O timeouts`.

Preserve compatibility with the minimum PHP version. Benchmarks must identify
their environment and reproduction command; do not present local results as
portable guarantees. Keep local audit reports in the ignored `docs/audit/`
directory and generated benchmark output in the ignored `benchmarks/results/`
directory. Never commit secrets, credentials, or raw production data.

For security issues, follow [SECURITY.md](SECURITY.md).
