<?php

namespace JBadarneh\JoFotara\Compliance\Support;

use DateTimeImmutable;

final class Dates
{
    public static function isValid(mixed $date): bool
    {
        if (! is_string($date)) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }
}
