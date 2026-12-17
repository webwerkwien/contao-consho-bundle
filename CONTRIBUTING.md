# Contributing

Thank you for your interest in Consho.

## Reporting a bug or suggesting a change

Open an [issue](https://github.com/webwerkwien/contao-consho-bundle/issues/new/choose). For a bug,
please include the Contao and PHP versions, the version of this package and the steps that lead to the problem.

Do not report security issues in a public issue. Use [private vulnerability
reporting](https://github.com/webwerkwien/contao-consho-bundle/security/advisories/new) instead.

## Pull requests

Pull requests are welcome **after we have agreed on the change in an issue**:

1. Open an issue that describes the problem and the change you have in mind.
2. Wait until the issue carries the label `pr welcome`. We may also answer that we will make the change ourselves or
   that we would solve it differently.
3. Open the pull request and refer to the issue (`Fixes #123`).

Pull requests without such an issue are closed with a short note, so that nobody does work that cannot be merged.

## What a contribution needs

- PHP and Contao versions as required in `composer.json`
- Tests for the change; the whole suite and PHPStan green:

  ```bash
  vendor/bin/phpunit --no-coverage
  vendor/bin/phpstan analyse --memory-limit=1G --no-progress
  ```

- Code, comments and commit messages in English
- An entry in `CHANGELOG.md` under `[Unreleased]` that says what changes for users of the package

## Licence

By contributing, you agree that your contribution is licensed under the [MIT licence](LICENSE) of this project.
