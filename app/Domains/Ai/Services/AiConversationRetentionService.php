<?php

declare(strict_types=1);

namespace App\Domains\Ai\Services;

use App\Models\AiConversation;

/** Deletes expired redacted AI dialogue history in bounded batches. */
final class AiConversationRetentionService
{
    public function prune(?int $companyId = null, ?int $days = null): int
    {
        $days ??= (int) config('corpms.ai.history_retention_days', 30);
        $cutoff = now()->subDays(max(1, $days));
        $deleted = 0;

        do {
            $ids = AiConversation::query()
                ->when($companyId !== null, fn ($query) => $query->where('company_id', $companyId))
                ->where('created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit(500)
                ->pluck('id');
            $count = $ids->count();
            if ($count > 0) {
                $deleted += AiConversation::query()->whereIn('id', $ids)->delete();
            }
        } while ($count === 500);

        return $deleted;
    }
}
