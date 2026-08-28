# Contributing

Issues and pull requests are welcome. A few rules keep the module honest.

## What this module is

The free, open tier of the [Agentic Commerce Suite](https://expandingweb.com/agentic-commerce-suite):
the eight public readiness checks and the agent-traffic counter. Features of
the paid tier (merchant feeds, schema repair, agent endpoints, share-of-voice
analytics) are out of scope here and pull requests adding them will be closed —
not out of unfriendliness, but because two copies of a feature drift.

## The scanner is generated — do not edit it by hand

`Model/Scanner/Scanner.php` and `Model/Scanner/UcpProfile.php` are mechanical
ports of the public scanner behind <https://expandingweb.com/#scan>, produced
by `bin/port-scanner.php`. The public scan, the quarterly
[benchmark](https://expandingweb.com/benchmark) and the in-store scan must give
the same verdict for the same store, so the check logic has exactly one home:
upstream. CI fails if the `DO NOT EDIT BY HAND` marker disappears.

If you found a bug in a check, open an issue describing the store shape that
misbehaves (a robots.txt, a JSON-LD block, a response header). The maintainers
fix it upstream, re-run the port and commit the result together with the new
`Model/Scanner/.upstream-hash`. Everything outside those two files — the HTTP
client, the runner, the counter, the dashboard, the tests — is ordinary code
and takes pull requests directly.

## Running the checks locally

PHP 8.2+ and a Magento 2.4.6+ checkout (for the framework classes some tests
extend). From the module directory:

```bash
# Unit tests — MAGENTO_ROOT points at any Magento installation with vendor/ installed
MAGENTO_ROOT=/path/to/magento /path/to/magento/vendor/bin/phpunit -c phpunit.xml.dist

# Static analysis
/path/to/magento/vendor/bin/phpstan analyse -c phpstan.neon --autoload-file=Test/Unit/bootstrap.php

# Coding standard (0 errors, 0 warnings is the bar; CI ratchets the warning count)
/path/to/magento/vendor/bin/phpcs --standard=phpcs.xml .
```

CI runs phpcs on every pull request. phpstan and phpunit need Magento packages
from repo.magento.com, so they run only where the repository secrets
`MAGENTO_PUBLIC_KEY`/`MAGENTO_PRIVATE_KEY` exist — run them locally before
opening a pull request from a fork.

## Style

Magento 2 coding standard, `declare(strict_types=1)`, constructor property
promotion, no ObjectManager. Comments explain *why*, not *what*. Every phrase
shown to an admin goes through `__()` and is listed in `i18n/en_US.csv`.
