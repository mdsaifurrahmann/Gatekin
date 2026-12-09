<?php

namespace App\Support;

use App\Enums\PolicyEffect;
use App\Models\Computer;
use App\Models\WebCategory;
use App\Models\WebRule;

class WebControl
{
    /** @var array<string, array{name: string, description: string, domains: list<string>}>|null */
    private static ?array $categories = null;

    /** @return array<string, array{name: string, description: string, domains: list<string>}> */
    public static function categories(): array
    {
        return self::$categories ??= json_decode((string) file_get_contents(resource_path('catalog/web-categories.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Lower-cases a domain and strips a scheme, path or leading "www.", or returns null when it is not a plain domain.
     */
    public static function normalize(string $input): ?string
    {
        $domain = strtolower(trim($input));
        $domain = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain);
        $domain = explode('/', $domain, 2)[0];
        $domain = (string) preg_replace('/^www\./', '', rtrim($domain, '.'));

        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

        return strlen($domain) <= 253 && preg_match("/^(?:{$label}\\.)+[a-z][a-z0-9-]*[a-z0-9]$/", $domain) === 1
            ? $domain
            : null;
    }

    /**
     * Domains the computer's hosts file should block: its categories and deny rules, minus allow rules.
     *
     * @return list<string>
     */
    public static function blocklist(Computer $computer): array
    {
        $categories = self::categories();
        $block = [];
        foreach (WebCategory::query()->where(fn ($q) => $q->whereNull('group_id')->orWhere('group_id', $computer->group_id))->get() as $category) {
            foreach ($categories[$category->category]['domains'] ?? [] as $domain) {
                $block[$domain] = true;
            }
        }

        foreach (WebRule::query()->applyingTo($computer)->get() as $rule) {
            if ($rule->effect === PolicyEffect::Deny) {
                $block[$rule->domain] ??= true;
            } else {
                $block[$rule->domain] = false;
            }
        }

        $domains = array_keys(array_filter($block));
        sort($domains);

        return $domains;
    }
}
