<?php

namespace Database\Seeders;

use App\Enums\PolicyEffect;
use App\Enums\PolicyMatcher;
use App\Enums\PolicyScope;
use App\Enums\ProtectionMode;
use App\Models\ApprovalRequest;
use App\Models\Computer;
use App\Models\EnrollmentToken;
use App\Models\Event;
use App\Models\Group;
use App\Models\Policy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $finance = Group::create(['name' => 'Finance', 'description' => 'Accounts and payroll', 'mode' => ProtectionMode::Secure]);
        $design = Group::create(['name' => 'Design', 'description' => 'Brand and product design', 'mode' => ProtectionMode::Secure]);
        $support = Group::create(['name' => 'Support', 'description' => 'Help desk', 'mode' => ProtectionMode::Learning, 'learning_until' => now()->addDays(4)]);

        foreach ([$finance, $design, $support] as $group) {
            EnrollmentToken::issue($group);
        }

        $people = ['nadia.rahman', 'tanvir.hasan', 'farhana.akter', 'imran.chowdhury', 'sadia.islam', 'rakib.ahmed', 'mitu.das', 'arif.hossain'];
        $computers = collect([
            [$finance, 'FIN-WS-014', 'windows', '11 24H2'],
            [$finance, 'FIN-WS-021', 'windows', '11 24H2'],
            [$finance, 'FIN-MBP-03', 'macos', '15.2'],
            [$design, 'DSN-MBP-07', 'macos', '15.2'],
            [$design, 'DSN-MBP-11', 'macos', '14.7'],
            [$design, 'DSN-WS-002', 'windows', '11 23H2'],
            [$support, 'SUP-WS-031', 'windows', '10 22H2'],
            [$support, 'SUP-WS-032', 'windows', '11 24H2'],
        ])->map(fn (array $c, int $i) => Computer::factory()->for($c[0])->create([
            'hostname' => $c[1],
            'os' => $c[2],
            'os_version' => $c[3],
            'arch' => $c[2] === 'macos' ? 'arm64' : 'x86_64',
            'logged_in_user' => $people[$i],
            'last_seen_at' => $i === 6 ? now()->subHours(30) : now()->subSeconds(random_int(5, 90)),
            'tamper_detected_at' => $i === 5 ? now()->subHours(2) : null,
        ]));

        foreach ([['Google Chrome', 'EQHXZ8M8AV'], ['Slack', 'BQR82RBBHL'], ['Zoom', 'BJ4HAAB9B3'], ['Microsoft Office', 'UBF8T346G9']] as [$name, $team]) {
            Policy::create(['name' => $name, 'scope' => PolicyScope::Global, 'matcher' => PolicyMatcher::Publisher, 'value' => $team, 'effect' => PolicyEffect::Allow, 'priority' => 100]);
        }
        Policy::create(['name' => 'Adobe Creative Cloud', 'scope' => PolicyScope::Group, 'group_id' => $design->id, 'matcher' => PolicyMatcher::Publisher, 'value' => 'JQ525L2MZD', 'effect' => PolicyEffect::Allow, 'priority' => 100]);
        Policy::create(['name' => 'uTorrent', 'scope' => PolicyScope::Global, 'matcher' => PolicyMatcher::Publisher, 'value' => 'BitTorrent, Inc.', 'effect' => PolicyEffect::Deny, 'priority' => 10, 'notes' => 'Torrent clients are never allowed']);

        $blocked = [
            ['C:\\Users\\%s\\Downloads\\GTA5-Crack-Setup.exe', null],
            ['C:\\Users\\%s\\Downloads\\KMSpico_setup.exe', null],
            ['C:\\Users\\%s\\AppData\\Local\\Discord\\Update.exe', 'Discord Inc.'],
            ['/Users/%s/Downloads/Steam.app/Contents/MacOS/steam_osx', 'Valve Corporation (MXGJJ98X76)'],
            ['C:\\Users\\%s\\Downloads\\uTorrent.exe', 'BitTorrent, Inc.'],
        ];

        foreach ($computers as $i => $computer) {
            foreach (range(1, random_int(6, 18)) as $n) {
                [$pattern, $publisher] = $blocked[array_rand($blocked)];
                $path = sprintf($pattern, $computer->logged_in_user);

                if (($computer->os === 'macos') !== str_starts_with($path, '/')) {
                    continue;
                }

                Event::create([
                    'uuid' => (string) Str::uuid(),
                    'computer_id' => $computer->id,
                    'type' => 'execution',
                    'action' => 'blocked',
                    'occurred_at' => now()->subMinutes(random_int(1, 1400)),
                    'username' => $computer->logged_in_user,
                    'path' => $path,
                    'sha256' => hash('sha256', $path),
                    'publisher' => $publisher,
                ]);
            }

            Event::create([
                'uuid' => (string) Str::uuid(),
                'computer_id' => $computer->id,
                'type' => 'execution',
                'action' => 'allowed',
                'occurred_at' => now()->subMinutes(random_int(1, 300)),
                'username' => $computer->logged_in_user,
                'path' => $computer->os === 'macos' ? '/Applications/Slack.app/Contents/MacOS/Slack' : 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
                'sha256' => hash('sha256', $computer->hostname.'allowed'),
                'publisher' => $computer->os === 'macos' ? 'Slack Technologies (BQR82RBBHL)' : 'Google LLC',
            ]);
        }

        $requests = [
            [3, 'Figma', '/Users/%s/Downloads/Figma.app/Contents/MacOS/Figma', 'Figma, Inc. (T8RA8NE3B7)', 'Need it to review the new brand files from the agency.'],
            [0, 'TallyPrime_Setup.exe', 'C:\\Users\\%s\\Downloads\\TallyPrime_Setup.exe', 'Tally Solutions Pvt. Ltd.', 'Accounts team switched to TallyPrime this quarter.'],
            [6, 'AnyDesk.exe', 'C:\\Users\\%s\\Downloads\\AnyDesk.exe', 'AnyDesk Software GmbH', 'Customer asked for a remote session.'],
            [4, 'GTA5-Crack-Setup.exe', '/Users/%s/Downloads/GTA5-Crack-Setup.app/Contents/MacOS/setup', null, 'pls'],
        ];

        foreach ($requests as [$i, $file, $pattern, $publisher, $reason]) {
            $computer = $computers[$i];
            ApprovalRequest::create([
                'uuid' => (string) Str::uuid(),
                'computer_id' => $computer->id,
                'username' => $computer->logged_in_user,
                'file_name' => $file,
                'path' => sprintf($pattern, $computer->logged_in_user),
                'sha256' => hash('sha256', $file),
                'publisher' => $publisher,
                'reason' => $reason,
            ])->forceFill(['created_at' => now()->subMinutes(random_int(3, 90))])->save();
        }
    }
}
