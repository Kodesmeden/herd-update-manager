<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Reads the name and version a WordPress plugin or theme declares about itself.
 */
class WordPressHeader
{
    /**
     * WordPress only looks for headers in the first 8 KB of a file.
     */
    private const int HEADER_BYTES = 8192;

    /**
     * @return array{name: string, version: string|null}|null
     */
    public static function read(string $path): ?array
    {
        if (File::exists($path.'/style.css')) {
            $theme = self::parse($path.'/style.css', 'Theme Name');

            if ($theme !== null) {
                return $theme;
            }
        }

        foreach (File::glob($path.'/*.php') as $file) {
            $plugin = self::parse($file, 'Plugin Name');

            if ($plugin !== null) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * @return array{name: string, version: string|null}|null
     */
    private static function parse(string $file, string $nameField): ?array
    {
        $contents = (string) file_get_contents($file, length: self::HEADER_BYTES);
        $name = self::field($contents, $nameField);

        return $name === null ? null : ['name' => $name, 'version' => self::field($contents, 'Version')];
    }

    private static function field(string $contents, string $field): ?string
    {
        if (! preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*'.preg_quote($field, '/').':(.*)$/mi', $contents, $matches)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $matches[1]));

        return $value === '' ? null : $value;
    }
}
