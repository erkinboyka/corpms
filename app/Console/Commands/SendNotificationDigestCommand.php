<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Notifications\Services\NotificationService;
use Illuminate\Console\Command;

class SendNotificationDigestCommand extends Command
{
    protected $signature = 'notifications:digest';

    protected $description = 'Доставить отложенные уведомления (тихие часы и daily digest)';

    public function handle(NotificationService $notifications): int
    {
        $sent = $notifications->flushDigests();
        $this->info(__('Отправлено сводок: :count', ['count' => $sent]));

        return self::SUCCESS;
    }
}
