<?php

declare(strict_types=1);

namespace App\Models;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Statuses that represent money the business actually kept.
     *
     * @return list<string>
     */
    public static function revenueBearing(): array
    {
        return [
            self::Paid->value,
            self::Processing->value,
            self::Shipped->value,
            self::Delivered->value,
        ];
    }
}
