# Contributing

Thanks for helping.
Small, focused pull requests are easiest to review.

## Before you open a pull request

- Open or pick an issue first for anything larger than a bug fix, so the approach can be agreed.
- For bugs, add a test that fails without your fix. Where possible, reproduce it end to end first (`./scripts/e2e.sh` or the cockpit in a browser).
- Run the checks below. GitHub Actions only builds releases, so run them before you push.

```bash
cd server && composer test && npm run check && npm run types:check
cd agent && cargo fmt --all && cargo clippy --all-targets -- -D warnings && cargo test
./scripts/e2e.sh
```

## Style

- Keep code self-explanatory and comments rare.
  Write a comment only when the reason for the code is not obvious from the code.
- PHP follows Pint, TypeScript follows `vp check`, Rust follows `rustfmt` and Clippy with warnings denied.
- User-facing text is short and plain: say what happened and what to do next.
- Use a plain hyphen, never an em dash.

## Commits

Write commit messages in the imperative ("Add publisher rules for Windows").
Do not edit generated files such as `CHANGELOG.md`, Wayfinder routes or lockfiles by hand.
