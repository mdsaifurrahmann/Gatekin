# Security policy

Gatekin is a security product, so we treat reports about it with priority.

## Reporting a vulnerability

Please do not open a public issue.
Use GitHub's private vulnerability reporting on this repository ("Security" tab, "Report a vulnerability").

Include the affected version, the steps to reproduce, and the impact you expect.
We aim to acknowledge within 3 working days and to ship a fix or mitigation within 30 days for high-severity issues.

## Scope

In scope: the agent, the agent API, the cockpit, the install scripts and the release pipeline.

Known limits that are documented in [docs/threat-model.md](docs/threat-model.md), such as a local administrator removing the agent, are not vulnerabilities on their own.
Bypasses of those mitigations that are cheaper than documented are welcome reports.
