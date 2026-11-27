<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Controllers\Api\V1\CrmActivityApiController;
use App\Http\Controllers\Api\V1\CrmClientApiController;
use App\Http\Controllers\Api\V1\CrmContactApiController;
use App\Http\Controllers\Api\V1\CrmDealApiController;
use App\Http\Controllers\Api\V1\CrmLeadApiController;
use App\Http\Controllers\Api\V1\CrmPipelineApiController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\PayrollController;
use App\Http\Controllers\Api\V1\SalesApiController;
use App\Http\Controllers\Api\V1\SupportApiController;
use App\Http\Controllers\Api\V1\WebhookSubscriptionController;
use Illuminate\Support\Facades\Route;

/**
 * P2-2a: версионированный публичный API.
 *
 * Выдача токенов — операция администратора в уже аутентифицированной сессии;
 * все прикладные вызовы используют только Bearer api_… и не создают сессию.
 */
Route::prefix('api/v1')->as('api.v1.')->group(function (): void {
    Route::get('/openapi.json', [OpenApiController::class, '__invoke'])
        ->name('openapi')
        ->middleware('throttle:120,1');

    Route::middleware(['web', 'auth', 'permission:integrations.manage', 'throttle:60,1'])->group(function (): void {
        Route::get('/tokens', [ApiController::class, 'tokens'])->name('tokens.index');
        Route::post('/tokens', [ApiController::class, 'issueToken'])->name('tokens.store');
        Route::delete('/tokens/{token}', [ApiController::class, 'revokeToken'])->name('tokens.destroy');
    });

    Route::middleware(['api.token:employees.view', 'throttle:120,1'])->group(function (): void {
        Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
    });

    Route::middleware(['api.token:payroll.view', 'throttle:120,1'])->group(function (): void {
        Route::get('/payroll/periods', [PayrollController::class, 'index'])->name('payroll.periods.index');
        Route::get('/payroll/periods/{period}', [PayrollController::class, 'show'])->name('payroll.periods.show');
        Route::get('/payroll/periods/{period}/export', [PayrollController::class, 'export'])->name('payroll.periods.export');
    });

    Route::middleware(['api.token:integrations.manage', 'throttle:120,1'])->group(function (): void {
        Route::get('/webhooks', [WebhookSubscriptionController::class, 'index'])->name('webhooks.index');
        Route::post('/webhooks', [WebhookSubscriptionController::class, 'store'])->name('webhooks.store');
        Route::get('/webhooks/{subscription}', [WebhookSubscriptionController::class, 'show'])->name('webhooks.show');
        Route::put('/webhooks/{subscription}', [WebhookSubscriptionController::class, 'update'])->name('webhooks.update');
        Route::post('/webhooks/{subscription}/rotate-secret', [WebhookSubscriptionController::class, 'rotateSecret'])->name('webhooks.rotate-secret');
        Route::delete('/webhooks/{subscription}', [WebhookSubscriptionController::class, 'destroy'])->name('webhooks.destroy');
    });

    // CRM business API: чтение и запись разделены по abilities токена.
    Route::middleware(['api.token:crm.view', 'throttle:120,1'])->group(function (): void {
        Route::get('/clients', [CrmClientApiController::class, 'index'])->name('clients.index');
        Route::get('/clients/{client}', [CrmClientApiController::class, 'show'])->name('clients.show');
        Route::get('/clients/{client}/contacts', [CrmClientApiController::class, 'contacts'])->name('clients.contacts.index');
        Route::get('/contacts', [CrmContactApiController::class, 'index'])->name('contacts.index');
        Route::get('/contacts/{contact}', [CrmContactApiController::class, 'show'])->name('contacts.show');
        Route::get('/leads', [CrmLeadApiController::class, 'index'])->name('leads.index');
        Route::get('/leads/{lead}', [CrmLeadApiController::class, 'show'])->name('leads.show');
        Route::get('/deals', [CrmDealApiController::class, 'index'])->name('deals.index');
        Route::get('/deals/{deal}', [CrmDealApiController::class, 'show'])->name('deals.show');
        Route::get('/activities', [CrmActivityApiController::class, 'index'])->name('activities.index');
        Route::get('/activities/{activity}', [CrmActivityApiController::class, 'show'])->name('activities.show');
        Route::get('/pipeline', [CrmPipelineApiController::class, 'show'])->name('pipeline.show');
    });

    Route::middleware(['api.token:crm.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/clients', [CrmClientApiController::class, 'store'])->name('clients.store');
        Route::patch('/clients/{client}', [CrmClientApiController::class, 'update'])->name('clients.update');
        Route::post('/clients/{client}/contacts', [CrmClientApiController::class, 'storeContact'])->name('clients.contacts.store');
        Route::patch('/contacts/{contact}', [CrmContactApiController::class, 'update'])->name('contacts.update');
        Route::delete('/contacts/{contact}', [CrmContactApiController::class, 'destroy'])->name('contacts.destroy');
        Route::post('/leads', [CrmLeadApiController::class, 'store'])->name('leads.store');
        Route::patch('/leads/{lead}', [CrmLeadApiController::class, 'update'])->name('leads.update');
        Route::post('/leads/{lead}/qualify', [CrmLeadApiController::class, 'qualify'])->name('leads.qualify');
        Route::post('/leads/{lead}/lose', [CrmLeadApiController::class, 'lose'])->name('leads.lose');
        Route::post('/activities', [CrmActivityApiController::class, 'store'])->name('activities.store');
        Route::patch('/activities/{activity}', [CrmActivityApiController::class, 'update'])->name('activities.update');
        Route::post('/activities/{activity}/complete', [CrmActivityApiController::class, 'complete'])->name('activities.complete');
        Route::post('/activities/{activity}/reopen', [CrmActivityApiController::class, 'reopen'])->name('activities.reopen');
    });

    Route::middleware(['api.token:crm.deals.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/leads/{lead}/convert', [CrmLeadApiController::class, 'convert'])->name('leads.convert');
        Route::post('/deals', [CrmDealApiController::class, 'store'])->name('deals.store');
        Route::patch('/deals/{deal}', [CrmDealApiController::class, 'update'])->name('deals.update');
        Route::post('/deals/{deal}/move', [CrmDealApiController::class, 'move'])->name('deals.move');
    });

    Route::middleware(['api.token:crm.pipeline.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/pipeline/stages', [CrmPipelineApiController::class, 'storeStage'])->name('pipeline.stages.store');
        Route::patch('/pipeline/stages/{stage}', [CrmPipelineApiController::class, 'updateStage'])->name('pipeline.stages.update');
        Route::post('/pipeline/stages/{stage}/toggle', [CrmPipelineApiController::class, 'toggleStage'])->name('pipeline.stages.toggle');
        Route::post('/pipeline/fields', [CrmPipelineApiController::class, 'storeField'])->name('pipeline.fields.store');
        Route::patch('/pipeline/fields/{field}', [CrmPipelineApiController::class, 'updateField'])->name('pipeline.fields.update');
        Route::post('/pipeline/fields/{field}/toggle', [CrmPipelineApiController::class, 'toggleField'])->name('pipeline.fields.toggle');
        Route::put('/pipeline/rules', [CrmPipelineApiController::class, 'updateRules'])->name('pipeline.rules.update');
        Route::put('/pipeline/transitions', [CrmPipelineApiController::class, 'syncTransitions'])->name('pipeline.transitions.sync');
    });

    // Sales loop: чтение и проведение разделены по abilities токена.
    Route::middleware(['api.token:sales.view', 'throttle:120,1'])->group(function (): void {
        Route::get('/sales/dashboard', [SalesApiController::class, 'dashboard'])->name('sales.dashboard.index');
        Route::get('/sales/quotes', [SalesApiController::class, 'quotes'])->name('sales.quotes.index');
        Route::get('/sales/quotes/{quote}', [SalesApiController::class, 'quote'])->name('sales.quotes.show');
        Route::get('/sales/orders', [SalesApiController::class, 'orders'])->name('sales.orders.index');
        Route::get('/sales/orders/{order}', [SalesApiController::class, 'order'])->name('sales.orders.show');
        Route::get('/sales/returns', [SalesApiController::class, 'returns'])->name('sales.returns.index');
        Route::get('/sales/returns/{return}', [SalesApiController::class, 'returnDocument'])->name('sales.returns.show');
    });

    Route::middleware(['api.token:sales.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/sales/quotes', [SalesApiController::class, 'storeQuote'])->name('sales.quotes.store');
        Route::post('/sales/quotes/{quote}/send', [SalesApiController::class, 'sendQuote'])->name('sales.quotes.send');
        Route::post('/sales/quotes/{quote}/accept', [SalesApiController::class, 'acceptQuote'])->name('sales.quotes.accept');
        Route::post('/sales/quotes/{quote}/reject', [SalesApiController::class, 'rejectQuote'])->name('sales.quotes.reject');
        Route::post('/sales/quotes/{quote}/convert', [SalesApiController::class, 'convertQuote'])->name('sales.quotes.convert');
        Route::post('/sales/orders', [SalesApiController::class, 'storeOrder'])->name('sales.orders.store');
        Route::post('/sales/orders/{order}/confirm', [SalesApiController::class, 'confirmOrder'])->name('sales.orders.confirm');
        Route::post('/sales/orders/{order}/invoice', [SalesApiController::class, 'invoiceOrder'])->name('sales.orders.invoice');
        Route::post('/sales/orders/{order}/ship', [SalesApiController::class, 'shipOrder'])->name('sales.orders.ship');
        Route::post('/sales/orders/{order}/payments', [SalesApiController::class, 'storePayment'])->name('sales.orders.payments.store');
        Route::post('/sales/orders/{order}/returns', [SalesApiController::class, 'storeReturn'])->name('sales.returns.store');
        Route::post('/sales/returns/{return}/confirm', [SalesApiController::class, 'confirmReturn'])->name('sales.returns.confirm');
        Route::post('/sales/returns/{return}/cancel', [SalesApiController::class, 'cancelReturn'])->name('sales.returns.cancel');
    });

    // Поддержка: чтение, работа с тикетами, автоматизации и планирование кампаний.
    Route::middleware(['api.token:support.view', 'throttle:120,1'])->group(function (): void {
        Route::get('/support/tickets', [SupportApiController::class, 'tickets'])->name('support.tickets.index');
        Route::get('/support/tickets/{ticket}', [SupportApiController::class, 'ticket'])->name('support.tickets.show');
        Route::get('/support/tickets/{ticket}/history', [SupportApiController::class, 'history'])->name('support.tickets.history');
        Route::get('/marketing/campaigns', [SupportApiController::class, 'campaigns'])->name('marketing.campaigns.index');
        Route::get('/marketing/campaigns/{campaign}', [SupportApiController::class, 'campaign'])->name('marketing.campaigns.show');
    });

    Route::middleware(['api.token:support.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/support/tickets', [SupportApiController::class, 'storeTicket'])->name('support.tickets.store');
        Route::post('/support/tickets/{ticket}/messages', [SupportApiController::class, 'message'])->name('support.tickets.messages.store');
        Route::post('/support/tickets/{ticket}/status', [SupportApiController::class, 'changeStatus'])->name('support.tickets.status.store');
        Route::post('/support/tickets/{ticket}/assign', [SupportApiController::class, 'assign'])->name('support.tickets.assign.store');
        Route::post('/support/tickets/{ticket}/priority', [SupportApiController::class, 'setPriority'])->name('support.tickets.priority.store');
    });

    Route::middleware(['api.token:automation.manage', 'throttle:120,1'])->group(function (): void {
        Route::get('/support/automation', [SupportApiController::class, 'rules'])->name('support.automation.index');
        Route::post('/support/automation', [SupportApiController::class, 'storeRule'])->name('support.automation.store');
        Route::patch('/support/automation/{rule}', [SupportApiController::class, 'updateRule'])->name('support.automation.update');
        Route::post('/support/automation/{rule}/toggle', [SupportApiController::class, 'toggleRule'])->name('support.automation.toggle');
    });

    Route::middleware(['api.token:marketing.manage', 'throttle:120,1'])->group(function (): void {
        Route::post('/marketing/campaigns', [SupportApiController::class, 'storeCampaign'])->name('marketing.campaigns.store');
        Route::patch('/marketing/campaigns/{campaign}', [SupportApiController::class, 'updateCampaign'])->name('marketing.campaigns.update');
        Route::post('/marketing/campaigns/{campaign}/prepare', [SupportApiController::class, 'prepareCampaign'])->name('marketing.campaigns.prepare');
        Route::post('/marketing/campaigns/{campaign}/cancel', [SupportApiController::class, 'cancelCampaign'])->name('marketing.campaigns.cancel');
    });
});
