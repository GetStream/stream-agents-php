# AGENTS.md

The PHP SDK for Stream's agents backend, Composer package `getstream/vision-agents`, namespace
`GetStream\VisionAgents`. The router and its API live in
[GetStream/Agents](https://github.com/GetStream/Agents).

Before you change the SDK, read the `sdk-php` skill (`.claude/skills/sdk-php/SKILL.md`): the
layout, the core/worker split, the generator, Docker and tests.

## PHP

Nothing is installed on the host. Every command runs in Docker, from the repository root:

```bash
docker run --rm -v "$PWD":/repo -v "$PWD/build/composer-cache":/tmp/composer-cache \
  -e COMPOSER_CACHE_DIR=/tmp/composer-cache -w /repo composer:2 install
docker run --rm -v "$PWD":/repo -w /repo php:8.4-cli vendor/bin/phpunit --testsuite unit
docker run --rm -v "$PWD":/repo -w /repo php:8.4-cli vendor/bin/phpstan analyse --memory-limit=1G
docker run --rm -v "$PWD":/repo -w /repo php:8.4-cli php bin/generate.php api/openapi.yaml   # after a new api/openapi.yaml
```

## The spec

`api/openapi.yaml` is a copy of `acceleration/api/openapi.yaml` in GetStream/Agents. Never edit
it by hand, and never edit `src/Generated`. Copy the router's file, regenerate, and commit both.

## Testing

- Never mock. The unit tests run against a stand-in router, `tests/server/router.php` (see the
  `sdk-php` skill).
- Test behavior, not calling a path. Assert on outputs and state.
- Every new test catches a defect you can name. If a plausible broken implementation still
  passes, fix the test or drop it.
- A regression test fails before the fix; if you could not check that, say why.
- Never weaken or delete a meaningful test to get green.
- Wait for async state with a deadline, not a sleep.

## Code style

- Smallest possible diff. Prefer deleting code over adding it.
- Match the style and abstraction level of surrounding code.
- Fix root causes, not symptoms.
- Background work, queues, retries and caches need an owner, a bound and a shutdown.
- Never invent results or say a check passed that you did not run.
