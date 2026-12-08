<?php

namespace App\Support;

use App\Enums\PolicyMatcher;

class Presets
{
    /** @return array<string, array{name: string, description: string, rules: list<array{name: string, matcher: PolicyMatcher, value: string}>}> */
    public static function all(): array
    {
        return [
            'cracks' => [
                'name' => 'Cracks, keygens and activators',
                'description' => 'Pirated software tools that often carry malware.',
                'rules' => [
                    self::named('Keygens', '*keygen*'),
                    self::named('Cracks', '*crack*'),
                    self::named('KMSpico', '*kmspico*'),
                    self::named('KMS activators', '*kmsauto*'),
                    self::named('Activators', '*activator*'),
                ],
            ],
            'torrents' => [
                'name' => 'Torrent clients',
                'description' => 'Peer-to-peer download tools.',
                'rules' => [
                    self::named('Torrent clients', '*torrent*'),
                    self::path('Transmission', '**/Transmission.app/**'),
                    self::path('Transmission for Windows', '**/transmission-qt.exe'),
                    self::named('Vuze', '*vuze*'),
                    self::publisher('BitTorrent Inc.', 'BitTorrent, Inc.'),
                ],
            ],
            'games' => [
                'name' => 'Game launchers',
                'description' => 'Steam, Epic, Battle.net, Riot and similar stores.',
                'rules' => [
                    self::publisher('Valve (Steam)', 'Valve Corp.'),
                    self::named('Steam', 'steam*'),
                    self::publisher('Epic Games', 'Epic Games Inc.'),
                    self::named('Epic Games Launcher', 'EpicGamesLauncher*'),
                    self::named('Battle.net', 'Battle.net*'),
                    self::publisher('Riot Games', 'Riot Games, Inc.'),
                    self::named('Riot Client', 'RiotClient*'),
                ],
            ],
        ];
    }

    /** @return array{name: string, matcher: PolicyMatcher, value: string} */
    private static function named(string $name, string $pattern): array
    {
        return self::path($name, "**/{{$pattern},{$pattern}/**}");
    }

    /** @return array{name: string, matcher: PolicyMatcher, value: string} */
    private static function path(string $name, string $value): array
    {
        return ['name' => $name, 'matcher' => PolicyMatcher::Path, 'value' => $value];
    }

    /** @return array{name: string, matcher: PolicyMatcher, value: string} */
    private static function publisher(string $name, string $value): array
    {
        return ['name' => $name, 'matcher' => PolicyMatcher::Publisher, 'value' => $value];
    }
}
