# User acceptance tests

Run these on a pilot group of 3 to 5 real computers (at least one macOS and one Windows) before each release.
An IT admin and one worker per computer take part.
Record pass or fail and a note for every step in the release issue.

## Setup

1. Sign in to the cockpit as the owner.
2. Create a group called `Pilot`.
3. Copy the macOS and Windows install commands from the group card.
4. Run the command on each pilot computer as an administrator.

Pass when every computer appears under Computers within one minute, shows `Online`, and the group shows `Learning`.

## Scenarios

| # | Who | Steps | Expected |
| --- | --- | --- | --- |
| U1 | Worker | Use the computer normally for a day in learning mode. | Nothing is blocked. The cockpit shows `learned` events for the apps used. |
| U2 | Admin | Switch `Pilot` to `Secure`. | Within one sync (60 s) each computer reports `secure` on its page. |
| U3 | Worker | Download and open an app that was not used during learning (for example a game installer). | It closes immediately. A "Blocked by IT" dialog explains why and offers "Request approval". |
| U4 | Worker | Type a reason and press "Request approval". | A "Request sent" notification appears. |
| U5 | Admin | Open Requests. | The request is at the top with the worker's name, computer, reason, publisher and hash. The sidebar badge counts it. |
| U6 | Admin | Approve it for this computer, always. | The worker gets "Approved by IT" within about 10 seconds and the app opens. |
| U7 | Worker | Request a second app. Admin rejects it with a note. | The worker gets "Request declined" with the note. The app stays blocked. |
| U8 | Admin | Approve a request with scope `Group` for `1 hour`. | Every computer in the group can open the app. After one hour it is blocked again. |
| U9 | Worker (admin account) | Run `sudo launchctl bootout system/com.gatekin.agent` (macOS) or `sc stop GatekinAgent` (Windows). | The agent is back within seconds. The computer shows a tamper alert in the cockpit. |
| U10 | Worker (admin account) | Kill the agent process with Activity Monitor or Task Manager. | It restarts within 5 seconds. Enforcement continues. |
| U11 | Admin | Disconnect a computer from the network for 10 minutes, open a blocked app, reconnect. | The app is blocked while offline. The blocked event appears in the audit log after reconnecting. |
| U12 | Admin | Put one computer in `Installation` mode for 30 minutes and install an approved business app. | The install works. Afterwards the computer page lists new allow rules for the installed files, and the mode returns to the group's mode by itself. |
| U13 | Auditor | Sign in as an auditor. | Can read everything, cannot approve, change modes, see tokens or see uninstall codes. |
| U14 | Admin | Export the audit log as CSV. | The file opens in a spreadsheet with one row per event. |
| U15 | Admin | Remove a pilot computer: copy its uninstall code, run the uninstall command on it, then remove it in the cockpit. | The agent and its folders are gone. A wrong code is refused. |

## Sign-off

The release is accepted when U1 to U15 pass on both operating systems, or every failure has an issue and the owner accepts the risk in writing.

## Usability checks

Run these with one IT admin who has not used Gatekin before.
Do not help them; note where they hesitate.

- Enroll a computer starting from an empty cockpit, without documentation. Target: under 5 minutes.
- Approve three requests using only the keyboard (`J`, `K`, `A`, `R`). Target: under 30 seconds.
- Find out why a given app was blocked on a given computer yesterday. Target: under 1 minute.
- Say which computers are not protected right now. Target: under 30 seconds from the overview.

Each target missed becomes a backlog item in the `cockpit` module.
