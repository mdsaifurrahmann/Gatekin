# Gatekin testing strategy

Every layer has automated checks that run locally before every push. GitHub Actions only builds releases.
A change is done when all of them pass.

## Matrix

| Kind | Server (Laravel) | Agent (Rust) | Runs in |
| --- | --- | --- | --- |
| Lint and format | Pint, Vite+ check (oxlint + prettier), `tsc --noEmit` | `cargo fmt --check`, `cargo clippy -D warnings` | Before push |
| Static analysis | Larastan level 8 | clippy pedantic on core crates | Locally |
| Unit | Pest `tests/Unit`: signer, rule builder, HMAC verifier | `cargo test` in `core` and `client`: rule evaluation, bundle verification, outbox | Locally |
| Feature / API | Pest `tests/Feature`: every agent endpoint, auth, roles, approvals, policy bundling | `client` tests against a `wiremock` server | Locally |
| Functional | Pest browser tests of cockpit flows | `service` tests that spawn real child processes and check they are blocked | Locally on macOS and Windows |
| End to end | Real Laravel server + real agent binary: enroll, block, request, approve, run | same job | `scripts/e2e.sh` before release |
| Mutation | Pest `--mutate` on policy and auth code | `cargo mutants` on `core` | weekly |
| UAT | Scripted scenarios in [uat.md](uat.md), signed off by IT on a pilot group | | before each release |
| Usability | 5-task test with two IT staff and three workers, SUS score target 80+ | | before v1.0 |
| Security | `composer audit`, `npm audit`, `cargo audit`, dependency review | | Locally |

## Commands

```bash
cd server && composer test
```

```bash
cd server && npm run check && npm run types:check
```

```bash
cd agent && cargo fmt --check && cargo clippy --all-targets -- -D warnings && cargo test
```

```bash
./scripts/e2e.sh
```

## End-to-end harness

`scripts/e2e.sh` starts the Laravel server on SQLite, seeds an admin and an enrollment token, builds the agent, enrolls it into a temporary data directory in unprivileged test mode, and then:

1. Launches an unapproved test binary and expects it to be terminated and a `execution.blocked` event on the server.
2. Files an approval request through `gatekinctl`.
3. Approves it through the admin API as the seeded approver.
4. Waits for the next sync and expects the same binary to run.

Unprivileged test mode only enforces on processes owned by the same user, which keeps the test safe on developer machines.
