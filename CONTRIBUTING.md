# Contributing

Issues and pull requests are welcome. A few rules keep the module honest.

## What this module is

The free, open tier of the [Agentic Commerce Suite](https://commercemarketplace.adobe.com/expandingwebcom-module-agentic-suite.html):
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
and takes pull requests directly. That includes the agent user-agent token
list in `Model/Tracking/AgentDetector.php`: it is compiled in and updated with
a module release, so a pull request adding a newly published agent token (with
a link to the vendor's documentation of it) is the way new agents get counted.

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

CI runs all three on every push and pull request, forks included: the Magento
packages come from the public Mage-OS mirror (<https://mirror.mage-os.org/>), so
no repo.magento.com keys are involved.

## Style

Magento 2 coding standard, `declare(strict_types=1)`, constructor property
promotion, no ObjectManager. Comments explain *why*, not *what*. Every phrase
shown to an admin goes through `__()` and is listed in `i18n/en_US.csv`.
