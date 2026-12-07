SphinxQL Query Builder Unit Tests
=================================

##### How to run

There's a sphinx.conf file in this directory. It uses a single RT index. Check the necessary directories, I ran Sphinx in `/usr/local/sphinx`

The udf must be compiled: `gcc -shared -o data/test_udf.so test_udf.c`

The test should then just work: `phpunit -c phpunit.xml`

Make sure there's a `data` directory under the `tests` directory.

##### Docker-only local run (no host PHP/Composer install)

This repository includes a Docker-based runner that executes the Manticore matrix used in CI (`mysqli` and `pdo` test configs).

From the repository root:

```bash
./scripts/run-tests-docker.sh
```

What this command does:

1. Builds `Dockerfile.test` (PHP CLI + required extensions + Composer + gcc/wget).
2. Runs `tests/install.sh` with `SEARCH_BUILD=MANTICORE`.
3. Starts searchd with `tests/run.sh` (and compiles test UDF).
4. Executes:
   - `vendor/bin/phpunit --configuration tests/travis/mysqli.phpunit.xml`
   - `vendor/bin/phpunit --configuration tests/travis/pdo.phpunit.xml`

Notes:

- The script copies the repository into a temporary in-container workspace before running tests, so your local working tree is not modified by test artifacts.
- If Docker image build fails due to a broken local credential helper, the script retries build with an isolated anonymous Docker config for public image pulls.

##### Current Manticore with Buddy (`MANTICORE_CURRENT` lane)

The `MANTICORE` CI lane runs Manticore 2.6.3, which has no `SELECT VERSION()`,
no `SHOW VERSION` and no Buddy. The `MANTICORE_CURRENT` lane runs the full
suite against a current Manticore, pinned by digest in
`docker/search/manticore-current/Dockerfile`, with `tests/manticore-current.conf`
(see the comments there for how it differs from `tests/manticore.conf`). The
image also builds `test_udf.so` from `s3_test_udf.c` against the daemon's own
`sphinxudf.h`.

Run it locally with Docker or Podman:

```bash
docker build -f docker/search/manticore-current/Dockerfile -t sphinxql-manticore-current .
docker run -d -t --name searchd -p 9307:9307 sphinxql-manticore-current
# wait until SHOW VERSION lists a Buddy row, then:
EXPECT_BUDDY=1 vendor/bin/phpunit --configuration tests/travis/pdo.phpunit.xml
```

- `-t` is needed under rootless Podman: without a TTY the stock entrypoint
  fails with `chown: changing ownership of '/dev/stdout': Permission denied`
  and the container exits.
- Buddy starts a few seconds after searchd accepts connections.
- `EXPECT_BUDDY=1` makes the Buddy tests (`CALL QSUGGEST`, `CALL AUTOCOMPLETE`)
  require that Buddy is detected and that the calls run; without it they also
  accept "unsupported" so they can run on any engine.
- Leave `SEARCH_BUILD` unset on this lane: the tests then detect the engine
  through `Helper::getCapabilities()`. Set it only for engines that cannot
  report a version over SQL (Sphinx 2.x, Manticore 2.x).
