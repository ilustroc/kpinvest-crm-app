<?php

namespace App\Services\Notification;

use App\Models\CnaSolicitud;
use App\Models\PromesaPago;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

class UserNotificationService
{
    public function list(User $user, int $limit = 15): array
    {
        $pendingActionCount = $this->synchronizeActionStates($user);
        $notifications = $user->notifications()
            ->latest()
            ->limit(max(1, min($limit, 50)))
            ->get()
            ->map(fn (DatabaseNotification $notification) => $this->serialize($notification))
            ->all();

        return [
            'unread_count' => $this->unreadCount($user),
            'pending_action_count' => $pendingActionCount,
            'notifications' => $notifications,
        ];
    }

    public function counts(User $user): array
    {
        return [
            'unread_count' => $this->unreadCount($user),
            'pending_action_count' => $this->synchronizeActionStates($user),
        ];
    }

    public function unreadCount(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    public function markAsRead(User $user, string $id): array
    {
        /** @var DatabaseNotification $notification */
        $notification = $user->notifications()
            ->whereKey($id)
            ->firstOrFail();

        $notification->markAsRead();

        return [
            ...$this->counts($user),
            'notification' => $this->serialize($notification->fresh()),
        ];
    }

    public function markAllAsRead(User $user): array
    {
        $user->unreadNotifications()->update(['read_at' => now()]);

        return $this->counts($user);
    }

    private function serialize(DatabaseNotification $notification): array
    {
        $data = (array) $notification->data;

        return [
            'id' => $notification->id,
            'type' => $data['type'] ?? class_basename($notification->type),
            'module' => $data['module'] ?? null,
            'entity_id' => $data['entity_id'] ?? null,
            'dni' => $data['dni'] ?? null,
            'cliente' => $data['cliente'] ?? null,
            'estado' => $data['estado'] ?? null,
            'title' => $data['title'] ?? 'Notificacion',
            'message' => $data['message'] ?? '',
            'action_label' => $data['action_label'] ?? null,
            'action_url' => $data['action_url'] ?? null,
            'created_by' => $data['created_by'] ?? null,
            'created_by_name' => $data['created_by_name'] ?? null,
            'read_at' => optional($notification->read_at)->toISOString(),
            'created_at' => optional($notification->created_at)->toISOString(),
            'created_at_label' => optional($notification->created_at)->format('d/m/Y H:i'),
            'is_read' => $notification->read_at !== null,
            'action_required' => (bool) ($data['action_required'] ?? str_ends_with((string) ($data['type'] ?? ''), '_action_required')),
        ];
    }

    private function synchronizeActionStates(User $user): int
    {
        $notifications = $user->notifications()
            ->whereIn('data->type', ['cna_action_required', 'promesa_action_required'])
            ->where(function ($query) {
                $query->where('data->action_required', true)
                    ->orWhereNull('data->action_required');
            })
            ->get()
            ->filter(fn (DatabaseNotification $notification) => in_array((string) data_get($notification->data, 'type'), ['cna_action_required', 'promesa_action_required'], true));

        if ($notifications->isEmpty()) {
            return 0;
        }

        $states = $this->currentWorkflowStates($notifications);
        $pending = 0;

        foreach ($notifications as $notification) {
            $data = (array) $notification->data;
            $module = (string) ($data['module'] ?? '');
            $entityId = (int) ($data['entity_id'] ?? 0);
            $currentState = $states[$module][$entityId] ?? null;
            $actionRequired = $currentState !== null
                && hash_equals((string) ($data['estado'] ?? ''), $currentState);

            if ($actionRequired) {
                $pending++;
            }

            if ((bool) ($data['action_required'] ?? true) === $actionRequired) {
                continue;
            }

            $data['action_required'] = $actionRequired;

            if (! $actionRequired) {
                $data['action_label'] = 'Ver estado';
                $data['action_url'] = route('clientes.show', (string) ($data['dni'] ?? $data['numdoc'] ?? ''));
                $data['resolved_at'] = now()->toISOString();
            }

            $notification->data = $data;
            $notification->save();
        }

        return $pending;
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $notifications
     */
    private function currentWorkflowStates(Collection $notifications): array
    {
        $ids = $notifications
            ->groupBy(fn (DatabaseNotification $notification) => (string) data_get($notification->data, 'module'))
            ->map(fn (Collection $items) => $items
                ->map(fn (DatabaseNotification $notification) => (int) data_get($notification->data, 'entity_id'))
                ->filter()
                ->unique()
                ->values());

        return [
            'cna' => CnaSolicitud::query()
                ->whereIn('id', $ids->get('cna', collect()))
                ->pluck('workflow_estado', 'id')
                ->mapWithKeys(fn ($state, $id) => [(int) $id => (string) $state])
                ->all(),
            'promesa' => PromesaPago::query()
                ->whereIn('id', $ids->get('promesa', collect()))
                ->pluck('workflow_estado', 'id')
                ->mapWithKeys(fn ($state, $id) => [(int) $id => (string) $state])
                ->all(),
        ];
    }
}
