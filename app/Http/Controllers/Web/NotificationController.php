<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domains\Notifications\Services\NotificationPreferenceService;
use App\Domains\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Колокольчик уведомлений (п.13, 58 ТЗ) и собственные настройки доставки (P1-3).
 */
class NotificationController extends Controller
{
    public function __construct(
        protected NotificationService $notifications,
        protected NotificationPreferenceService $preferences,
    ) {}

    public function index(Request $request): View
    {
        $me = $this->employee($request);

        $items = $this->notifications->recentFor($me, 50);
        $unread = $this->notifications->unreadCount($me);

        return view('notifications.index', compact('items', 'unread'));
    }

    public function preferences(Request $request): View
    {
        $me = $this->employee($request);

        return view('notifications.preferences', [
            ...$this->preferences->settingsFor($me),
            'timezoneOptions' => $this->preferences->timezoneOptions($me),
        ]);
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $me = $this->employee($request);
        $input = $request->input('preferences');

        // Изменять можно только настройки своего сотрудника: id извне не принимается.
        $this->preferences->update($me, is_array($input) ? $input : [], $request->user());

        return redirect()->route('notifications.preferences')
            ->with('status', __('Настройки уведомлений сохранены'));
    }

    public function markRead(Request $request, AppNotification $notification): RedirectResponse
    {
        $me = $this->employee($request);

        // чужое уведомление (даже сотрудника своей компании) — 403, не 500
        if ((int) $notification->recipient_id !== (int) $me->id) {
            abort(403, __('Чужое уведомление'));
        }

        $this->notifications->markRead($notification);
        $notification->refresh();

        return back()->with('status', __('Отмечено прочитанным'));
    }

    private function employee(Request $request): Employee
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->employee instanceof Employee) {
            abort(403, __('Учётная запись не привязана к сотруднику'));
        }

        return $user->employee;
    }
}
