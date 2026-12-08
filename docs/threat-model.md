# Gatekin threat model

This page is honest about what an unsigned, user-mode agent can and cannot guarantee.

## Adversaries

| Adversary | Goal | Gatekin outcome |
| --- | --- | --- |
| Standard user | Install a game, crack, or social media tool | Blocked. Cannot stop or modify the agent. |
| Standard user with a portable app or script | Run software without installing it | Blocked at execution. Script hosts can be ringfenced. |
| Local administrator, casual | Kill the agent from Task Manager / Activity Monitor | Watchdog and OS service manager restart it within 2 s. Tamper event recorded. |
| Local administrator, determined | Take ownership of files, delete services, boot to recovery | Can eventually remove the agent. Server raises a tamper alert when heartbeats stop. |
| Malware running as user | Execute payloads | Blocked at execution if unknown. |
| Malware running as root / SYSTEM | Disable the agent | Out of scope for a user-mode agent. Detection only. |
| Network attacker | Forge policies or approvals | Policies are Ed25519-signed, agent requests are HMAC-signed, TLS everywhere. |
| Stolen dashboard password | Approve malware | TOTP or passkey required, every approval is audited. |

## Why there is no kernel enforcement

- macOS Endpoint Security requires the `com.apple.developer.endpoint-security.client` entitlement, which Apple grants only to signed Developer ID apps.
- Windows kernel drivers must be signed through the Microsoft hardware dev center, which requires an EV certificate.

Gatekin therefore suspends new processes from user mode as soon as they appear and decides within milliseconds.
A process can run for a few milliseconds before suspension.
That is enough to start but not to complete an installation or a meaningful payload, and every attempt is recorded.

## Required rollout practice

The strongest control is removing local administrator rights from workers.
Gatekin's job is to make that practical: approvals and installation mode cover the reasons users ask for admin rights.
The hardening report flags every computer where the logged-in user is still an administrator.

## Residual risks

- Processes that exit within the first scan interval on macOS (about 100 ms) can escape blocking, but are still recorded via the audit pipe when available.
- Antivirus products may flag an unsigned agent that terminates processes.
  The install guide covers adding Gatekin to the antivirus exclusion list and submitting the binary for analysis.
- Gatekeeper warns about unsigned downloads opened from Finder.
  The supported install path is the terminal one-liner, which does not set the quarantine attribute.
