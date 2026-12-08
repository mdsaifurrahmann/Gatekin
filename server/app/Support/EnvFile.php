<?php

namespace App\Support;

final class EnvFile
{
    public static function set(string $path, string $key, string $value): void
    {
        $env = is_file($path) ? (string) file_get_contents($path) : '';
        $line = "{$key}={$value}";
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

        $env = preg_match($pattern, $env)
            ? (string) preg_replace_callback($pattern, fn () => $line, $env)
            : rtrim($env).PHP_EOL.$line.PHP_EOL;

        file_put_contents($path, $env);
    }
}
