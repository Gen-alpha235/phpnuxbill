<?php
namespace HW;

/** Injectable clock so tests can move time without sleeping. */
class Clock
{
    private static ?int $override = null;

    public static function now(): int
    {
        return self::$override ?? time();
    }

    public static function set(int $ts): void
    {
        self::$override = $ts;
    }

    public static function advance(int $seconds): int
    {
        self::$override = self::now() + $seconds;
        return self::$override;
    }

    public static function reset(): void
    {
        self::$override = null;
    }
}
