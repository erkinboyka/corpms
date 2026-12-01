<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Domains\Ai\Services\AiConversationRetentionService;
use App\Models\AiConversation;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AiConversationRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_respects_ttl_and_company_boundary(): void
    {
        $first = $this->employee('First', 'retention-first');
        $second = $this->employee('Second', 'retention-second');
        $old = AiConversation::create(['employee_id' => $first->id, 'company_id' => $first->company_id, 'question' => 'old', 'answer' => 'old']);
        $old->forceFill(['created_at' => now()->subDays(31)])->saveQuietly();
        $fresh = AiConversation::create(['employee_id' => $first->id, 'company_id' => $first->company_id, 'question' => 'fresh', 'answer' => 'fresh']);
        $other = AiConversation::create(['employee_id' => $second->id, 'company_id' => $second->company_id, 'question' => 'other', 'answer' => 'other']);
        $other->forceFill(['created_at' => now()->subDays(31)])->saveQuietly();

        self::assertSame(1, app(AiConversationRetentionService::class)->prune((int) $first->company_id, 30));
        self::assertDatabaseMissing('ai_conversations', ['id' => $old->id]);
        self::assertDatabaseHas('ai_conversations', ['id' => $fresh->id]);
        self::assertDatabaseHas('ai_conversations', ['id' => $other->id]);
    }

    private function employee(string $name, string $code): Employee
    {
        $company = Company::create(['name' => $name, 'code' => $code]);
        $user = User::factory()->create();

        return Employee::create(['company_id' => $company->id, 'user_id' => $user->id, 'employee_no' => $code, 'first_name' => $name, 'last_name' => 'User', 'status' => 'active']);
    }
}
