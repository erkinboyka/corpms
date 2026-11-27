<?php

declare(strict_types=1);

namespace App\Shared\Enums;

enum SupportTicketChannel: string
{
    case Website = 'website';
    case Telegram = 'telegram';
    case WhatsApp = 'whatsapp';
    case Instagram = 'instagram';
    case GreenApi = 'greenapi';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
