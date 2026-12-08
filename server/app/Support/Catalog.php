<?php

namespace App\Support;

use App\Models\Policy;

class Catalog
{
    /** @var list<array{slug: string, name: string, category: string, publishers: list<string>}>|null */
    private static ?array $apps = null;

    /** @return list<array{slug: string, name: string, category: string, publishers: list<string>}> */
    public static function all(): array
    {
        return self::$apps ??= json_decode((string) file_get_contents(resource_path('catalog/apps.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{slug: string, name: string, category: string, publishers: list<string>}|null */
    public static function find(string $slug): ?array
    {
        return collect(self::all())->firstWhere('slug', $slug);
    }

    /**
     * Turns a displayed publisher such as "Figma, Inc. (T8RA8NE3B7)" into the value a publisher rule matches.
     */
    public static function ruleValue(string $publisher): string
    {
        return preg_match('/\(([A-Z0-9]{10})\)\s*$/', $publisher, $m) === 1
            ? $m[1]
            : Policy::normalizePublisher($publisher);
    }

    /** @return list<string> names of catalog apps signed by this publisher */
    public static function match(?string $publisher): array
    {
        if ($publisher === null || $publisher === '') {
            return [];
        }

        $value = strtolower(self::ruleValue($publisher));
        $name = strtolower(Policy::normalizePublisher((string) preg_replace('/\s*\([A-Z0-9]{10}\)\s*$/', '', $publisher)));

        return array_values(collect(self::all())
            ->filter(fn (array $app) => collect($app['publishers'])
                ->map(fn (string $p) => strtolower($p))
                ->contains(fn (string $p) => $p === $value || $p === $name))
            ->pluck('name')
            ->all());
    }
}
