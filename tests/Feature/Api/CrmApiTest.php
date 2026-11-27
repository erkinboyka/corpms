<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\AppNotification;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmClient;
use App\Models\CrmContact;
use App\Models\CrmDeal;
use App\Models\CrmLead;
use App\Models\Employee;
use App\Models\EmployeeRole;
use App\Models\Role;
use App\Models\User;
use App\Shared\Enums\CrmDealStage;
use App\Shared\Enums\CrmLeadStatus;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Str;
use Tests\TestCase;

/** CRM business API: tenant-scoped CRUD, конверсия, воронка, аудит и идемпотентность. */
final class CrmApiTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Company $foreign;

    private User $admin;

    private Employee $adminEmployee;

    private Employee $owner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RbacSeeder::class);

        $this->company = Company::create(['name' => 'CRM API Co', 'code' => 'crmapico']);
        $this->foreign = Company::create(['name' => 'CRM Foreign Co', 'code' => 'crmforeignco']);

        $this->admin = User::factory()->create(['email' => 'crm-api-admin@corpms.demo']);
        $this->adminEmployee = $this->employee($this->company, 'CRM-API-1', 'Админ', 'ЦРМ', $this->admin);
        $this->assignRole($this->adminEmployee, 'super_admin');

        $this->owner = $this->employee($this->company, 'CRM-API-2', 'Иван', 'Менеджер');
        $this->assignRole($this->owner, 'company_director');

        $this->actingAs($this->admin);
        $this->token = $this->issueToken(['crm.view', 'crm.manage', 'crm.deals.manage']);
    }

    private function employee(Company $company, string $number, string $first, string $last, ?User $user = null): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => ($user ?? User::factory()->create())->id,
            'employee_no' => $number,
            'first_name' => $first,
            'last_name' => $last,
            'hired_at' => '2025-01-01',
            'status' => 'active',
        ]);
    }

    private function assignRole(Employee $employee, string $slug): void
    {
        EmployeeRole::create([
            'employee_id' => $employee->id,
            'role_id' => Role::query()->where('slug', $slug)->value('id'),
        ]);
    }

    /** @param list<string> $abilities */
    private function issueToken(array $abilities): string
    {
        return (string) $this->postJson('/api/v1/tokens', [
            'name' => 'crm api test',
            'abilities' => $abilities,
        ], ['Idempotency-Key' => 'crm-token-'.Str::random(12)])->assertCreated()->json('token');
    }

    /** @param array<string, mixed> $payload */
    private function api(string $method, string $uri, array $payload = [], ?string $key = null, ?string $token = null): TestResponse
    {
        $headers = ['Authorization' => 'Bearer '.($token ?? $this->token)];
        if ($key !== null) {
            $headers['Idempotency-Key'] = $key;
        }

        return $this->json($method, $uri, $payload, $headers);
    }

    private function key(string $prefix = 'crm'): string
    {
        return $prefix.'-'.Str::random(14);
    }

    public function test_crm_business_lifecycle_is_audited_and_notifies_owner(): void
    {
        $clientResponse = $this->api('POST', '/api/v1/clients', [
            'name' => 'ООО Ромашка',
            'kind' => 'company',
            'email' => 'sales@romashka.test',
            'owner_id' => $this->owner->id,
        ], $this->key('client'))->assertCreated();

        $clientId = (int) $clientResponse->json('data.id');
        self::assertSame($this->company->id, $clientResponse->json('data.company_id'));
        self::assertSame('active', $clientResponse->json('data.status'));

        $this->api('GET', '/api/v1/clients')->assertOk()
            ->assertJsonPath('data.0.id', $clientId)
            ->assertJsonPath('meta.total', 1);

        $contactResponse = $this->api('POST', '/api/v1/clients/'.$clientId.'/contacts', [
            'first_name' => 'Иван',
            'last_name' => 'Петров',
            'is_primary' => true,
        ], $this->key('contact'))->assertCreated();

        $contactId = (int) $contactResponse->json('data.id');
        self::assertTrue($contactResponse->json('data.is_primary'));

        $this->api('GET', '/api/v1/clients/'.$clientId.'/contacts')->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->api('PATCH', '/api/v1/contacts/'.$contactId, [
            'last_name' => 'Сидоров',
        ], $this->key('contact-patch'))->assertOk()
            ->assertJsonPath('data.last_name', 'Сидоров');

        $leadResponse = $this->api('POST', '/api/v1/leads', [
            'title' => 'Интерес к внедрению',
            'source' => 'web',
            'estimated_amount' => 250000,
            'owner_id' => $this->owner->id,
        ], $this->key('lead'))->assertCreated();

        $leadId = (int) $leadResponse->json('data.id');

        $this->api('POST', '/api/v1/leads/'.$leadId.'/qualify', [], $this->key('lead-qualify'))->assertOk()
            ->assertJsonPath('data.status', 'qualified');

        $dealResponse = $this->api('POST', '/api/v1/leads/'.$leadId.'/convert', [], $this->key('convert'))->assertCreated();
        $dealId = (int) $dealResponse->json('data.id');

        self::assertSame(CrmLeadStatus::Converted, CrmLead::findOrFail($leadId)->status);
        self::assertGreaterThan(0, $clientId);
        self::assertSame(CrmDealStage::New, CrmDeal::findOrFail($dealId)->stage);

        $lostLeadId = (int) $this->api('POST', '/api/v1/leads', [
            'title' => 'Отказ клиента',
            'source' => 'call',
            'owner_id' => $this->owner->id,
        ], $this->key('lost-lead'))->assertCreated()->json('data.id');

        $this->api('POST', '/api/v1/leads/'.$lostLeadId.'/lose', [], $this->key('lead-lose'))->assertOk()
            ->assertJsonPath('data.status', 'lost');
        $this->api('POST', '/api/v1/leads/'.$lostLeadId.'/qualify', [], $this->key('lead-late-qualify'))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.errors.status.0', fn (mixed $value): bool => is_string($value));

        $this->api('POST', '/api/v1/deals/'.$dealId.'/move', [
            'stage' => 'won',
        ], $this->key('move'))->assertOk()
            ->assertJsonPath('data.stage', 'won')
            ->assertJsonPath('data.probability', 100)
            ->assertJsonPath('data.closed_at', fn (mixed $value): bool => is_string($value) && $value !== '');

        $activityResponse = $this->api('POST', '/api/v1/activities', [
            'kind' => 'call',
            'subject' => 'Подтвердить поставку',
            'deal_id' => $dealId,
            'owner_id' => $this->owner->id,
            'due_at' => now()->addDay()->toIso8601String(),
        ], $this->key('activity'))->assertCreated();

        $activityId = (int) $activityResponse->json('data.id');

        $this->api('POST', '/api/v1/activities/'.$activityId.'/complete', [], $this->key('complete'))->assertOk()
            ->assertJsonPath('data.completed_at', fn (mixed $value): bool => is_string($value) && $value !== '');

        $this->api('POST', '/api/v1/activities/'.$activityId.'/reopen', [], $this->key('reopen'))->assertOk()
            ->assertJsonPath('data.completed_at', null);

        $this->api('DELETE', '/api/v1/contacts/'.$contactId, [], $this->key('contact-delete'))->assertOk()
            ->assertJsonPath('deleted', true);

        self::assertDatabaseMissing('crm_contacts', ['id' => $contactId]);

        foreach (['crm.client_created', 'crm.contact_created', 'crm.lead_created', 'crm.lead_qualified', 'crm.lead_lost', 'crm.lead_converted', 'crm.deal_moved', 'crm.activity_completed'] as $action) {
            self::assertTrue(
                AuditLog::query()->where('company_id', $this->company->id)->where('action', $action)->exists(),
                'Нет аудита для '.$action,
            );
        }

        foreach (['crm.lead_converted', 'crm.deal_won', 'crm.activity_assigned'] as $type) {
            self::assertTrue(
                AppNotification::query()->where('recipient_id', $this->owner->id)->where('type', $type)->exists(),
                'Нет уведомления '.$type,
            );
        }
    }

    public function test_mutations_are_idempotent_and_body_mismatch_is_conflict(): void
    {
        $payload = ['name' => 'Идемпотентный клиент', 'kind' => 'company'];
        $key = $this->key('idem-client');

        $first = $this->api('POST', '/api/v1/clients', $payload, $key)->assertCreated();
        $second = $this->api('POST', '/api/v1/clients', $payload, $key)->assertCreated();

        self::assertSame($first->json('data.id'), $second->json('data.id'));
        self::assertSame(1, CrmClient::query()->where('name', $payload['name'])->count());

        $this->api('POST', '/api/v1/clients', ['name' => 'Другое тело', 'kind' => 'company'], $key)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'conflict');
    }

    public function test_read_token_cannot_write_and_deal_token_is_separate(): void
    {
        $readToken = $this->issueToken(['crm.view']);
        $manageToken = $this->issueToken(['crm.manage']);
        $dealsToken = $this->issueToken(['crm.deals.manage']);

        $this->api('GET', '/api/v1/clients', token: $readToken)->assertOk();
        $this->api('POST', '/api/v1/clients', ['name' => 'Нет прав', 'kind' => 'company'], $this->key(), $readToken)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');

        $clientId = (int) $this->api('POST', '/api/v1/clients', ['name' => 'Есть manage', 'kind' => 'company'], $this->key(), $manageToken)
            ->assertCreated()->json('data.id');
        $this->api('POST', '/api/v1/deals', ['title' => 'Нет deals', 'client_id' => $clientId], $this->key(), $manageToken)
            ->assertForbidden();

        $dealId = (int) $this->api('POST', '/api/v1/deals', ['title' => 'Deals token', 'client_id' => $clientId], $this->key(), $dealsToken)
            ->assertCreated()->json('data.id');
        $this->api('GET', '/api/v1/clients', token: $dealsToken)->assertForbidden();
        $this->api('POST', '/api/v1/deals/'.$dealId.'/move', ['stage' => 'proposal'], $this->key(), $dealsToken)
            ->assertOk()
            ->assertJsonPath('data.stage', 'proposal');
    }

    public function test_foreign_tenant_records_and_references_are_invisible(): void
    {
        $foreignClient = CrmClient::create([
            'company_id' => $this->foreign->id,
            'name' => 'Чужой клиент',
            'kind' => 'company',
            'status' => 'active',
        ]);
        $foreignLead = CrmLead::create([
            'company_id' => $this->foreign->id,
            'title' => 'Чужой лид',
            'source' => 'web',
            'status' => 'new',
        ]);
        $foreignDeal = CrmDeal::create([
            'company_id' => $this->foreign->id,
            'client_id' => $foreignClient->id,
            'title' => 'Чужая сделка',
            'amount' => 99999,
            'stage' => 'new',
        ]);
        $foreignActivity = CrmActivity::create([
            'company_id' => $this->foreign->id,
            'deal_id' => $foreignDeal->id,
            'kind' => 'task',
            'subject' => 'Чужая задача',
        ]);

        $this->api('GET', '/api/v1/clients/'.$foreignClient->id)->assertNotFound();
        $this->api('GET', '/api/v1/leads/'.$foreignLead->id)->assertNotFound();
        $this->api('GET', '/api/v1/deals/'.$foreignDeal->id)->assertNotFound();
        $this->api('GET', '/api/v1/activities/'.$foreignActivity->id)->assertNotFound();

        $this->api('GET', '/api/v1/clients')->assertOk()->assertJsonMissing(['name' => 'Чужой клиент']);
        $this->api('GET', '/api/v1/deals')->assertOk()->assertJsonMissing(['title' => 'Чужая сделка']);

        $this->api('POST', '/api/v1/clients', [
            'name' => 'Попытка переноса',
            'kind' => 'company',
            'owner_id' => $this->foreignEmployee()->id,
        ], $this->key())->assertForbidden();

        $this->api('POST', '/api/v1/deals', [
            'title' => 'Чужой клиент в сделке',
            'client_id' => $foreignClient->id,
        ], $this->key())->assertForbidden();
    }

    public function test_json_error_envelope_and_idempotency_requirement(): void
    {
        $this->json('POST', '/api/v1/clients', ['name' => 'Без ключа', 'kind' => 'company'], [
            'Authorization' => 'Bearer '.$this->token,
        ])->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.errors.Idempotency-Key.0', fn (mixed $value): bool => is_string($value))
            ->assertJsonMissingPath('exception')
            ->assertJsonMissingPath('trace');

        $this->api('POST', '/api/v1/clients', ['name' => 'Без вида', 'kind' => 'unknown'], $this->key())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.errors.kind.0', fn (mixed $value): bool => is_string($value));

        $this->json('GET', '/api/v1/clients')->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_openapi_exposes_crm_paths(): void
    {
        $this->getJson('/api/v1/openapi.json')->assertOk()
            ->assertJsonPath('paths./api/v1/clients.post', fn (mixed $value): bool => is_array($value))
            ->assertJsonPath('paths./api/v1/leads/{lead}/qualify.post', fn (mixed $value): bool => is_array($value))
            ->assertJsonPath('paths./api/v1/leads/{lead}/lose.post', fn (mixed $value): bool => is_array($value))
            ->assertJsonPath('paths./api/v1/leads/{lead}/convert.post', fn (mixed $value): bool => is_array($value))
            ->assertJsonPath('paths./api/v1/deals/{deal}/move.post', fn (mixed $value): bool => is_array($value))
            ->assertJsonPath('paths./api/v1/activities/{activity}/complete.post', fn (mixed $value): bool => is_array($value));
    }

    private function foreignEmployee(): Employee
    {
        $employee = $this->employee($this->foreign, 'CRM-F-1', 'Чужой', 'Сотрудник');
        $this->assignRole($employee, 'company_director');

        return $employee;
    }
}
