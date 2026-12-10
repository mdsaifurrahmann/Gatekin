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
| Stolen dashboard password | Approve malware | Every cockpit user must turn on TOTP or add a passkey before reaching anything but Security (`GATEKIN_REQUIRE_2FA`, on by default). Every approval is audited. |
| Worker with the agent's data folder | Forge an unlock or uninstall | Break-glass responses and uninstall codes are HMACs of the device secret, which only root and the server hold. A response is tied to one challenge and expires. |
| Attacker who controls the cockpit host | Push a malicious agent update | Releases are verified against an Ed25519 key built into the agent. The server only holds the public half, so it cannot sign a release. |
| User who edits DNS or the hosts file | Reach a blocked site | The agent puts the hosts section and system DNS back every sync and reports it as tamper. |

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

- Processes that exit within the first scan interval on macOS (about 100 ms) can escape blocking and are not recorded.
- Antivirus products may flag an unsigned agent that terminates processes.
  Add the Gatekin install folder to the antivirus exclusion list, and submit the binary to the vendor for analysis if it is quarantined.
- Web blocking works at DNS level.
  A VPN with its own DNS, a browser with DNS-over-HTTPS forced on by the user, or typing an IP address gets around it.
  Browser DoH is turned off by machine policy for Chrome, Edge and Firefox; other browsers are not covered.
- The DNS resolver answers over UDP only.
  Lookups that fall back to TCP fail rather than bypass the block.
- On Windows, USB storage control is all-or-nothing: the device allowlist cannot exempt a single stick.
- Stopping the agent and the watchdog together within one 2 s window, as an administrator, leaves the computer unprotected until the next boot.
  The server raises an offline alert when heartbeats stop.
- Gatekeeper warns about unsigned downloads opened from Finder.
  The supported install path is the terminal one-liner, which does not set the quarantine attribute.
