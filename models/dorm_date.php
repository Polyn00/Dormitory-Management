<?php

final class DormDate
{
    public const TIME_ZONE = 'Asia/Manila';
    public const SQL_TIME_ZONE = '+08:00';

    public static function parse(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }
        return $value;
    }

    public static function shift(string $date, int $days): string
    {
        return (new DateTimeImmutable($date, new DateTimeZone(self::TIME_ZONE)))
            ->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
