<?php

namespace JBadarneh\JoFotara\Compliance\Support;

/**
 * Canonical JSON: the same data always gives the same bytes, so it can be hashed
 */
final class Json
{
    public static function encode(array $data): string
    {
        return json_encode(self::sorted($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private static function sorted(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return array_map(fn ($value) => is_array($value) ? self::sorted($value) : $value, $data);
    }
}
