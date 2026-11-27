<?php

declare(strict_types=1);

namespace App\Models;

use App\Shared\Enums\SupportTicketEventKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportTicketEvent extends Model
{
    protected $table = 'support_ticket_events';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => SupportTicketEventKind::class,
            'payload' => 'array',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'actor_id');
    }
}
