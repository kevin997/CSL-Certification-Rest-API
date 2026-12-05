<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Events\EnvironmentNotification;
use Illuminate\Support\Facades\Validator;
use App\Services\NotificationService;

class UserNotificationController extends Controller
{
    /**
     * Get all notifications for the authenticated user in the current environment.
     *
     * @param Request $request
     * @param int $environmentId
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request, int $environmentId)
    {
        $perPage = $request->input('per_page', 15);
        $userId = Auth::id();

        $notifications = UserNotification::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $notifications
        ]);
    }

    /**
     * Get unread notifications count for the authenticated user in the current environment.
     *
     * @param int $environmentId
     * @return \Illuminate\Http\JsonResponse
     */
    public function unreadCount(int $environmentId)
    {
        $userId = Auth::id();

        $count = UserNotification::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->whereNull('read_at')
            ->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'count' => $count
            ]
        ]);
    }

    /**
     * Mark a notification as read.
     *
     * @param int $environmentId
     * @param int $notificationId
     * @return \Illuminate\Http\JsonResponse
     */
    public function markAsRead(int $environmentId, int $notificationId)
    {
        $userId = Auth::id();

        $notification = UserNotification::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->where('id', $notificationId)
            ->first();

        if (!$notification) {
            return response()->json([
                'status' => 'error',
                'message' => 'Notification not found'
            ], 404);
        }

        $notification->markAsRead();

        return response()->json([
            'status' => 'success',
            'message' => 'Notification marked as read'
        ]);
    }

    /**
     * Mark all notifications as read for the authenticated user in the current environment.
     *
     * @param int $environmentId
     * @return \Illuminate\Http\JsonResponse
     */
    public function markAllAsRead(int $environmentId)
    {
        $userId = Auth::id();

        UserNotification::where('environment_id', $environmentId)
            ->where('user_id', $userId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'status' => 'success',
            'message' => 'All notifications marked as read'
        ]);
    }

    /**
     * Test endpoint to broadcast an environment-scoped notification.
     * Requires auth. Accepts environment_id, optional user_id, type, title, message, and data.
     */
    public function testBroadcast(Request $request)
    {
        abort_unless(app()->environment('local', 'testing'), 404);
        $context = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $space = (int) $context?->environment?->id;
        abort_unless($space > 0 && (int) $request->input('environment_id') === $space
            && $request->user()?->isStaffIn($space), 404);

        $validator = Validator::make($request->all(), [
            'environment_id' => ['required', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string'],
            'title' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
            'data' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $envId = (int) $request->input('environment_id');
        $targetUserId = (int) Auth::id();
        $type = (string) $request->input('type', 'info');
        $title = (string) $request->input('title', 'Test Notification');
        $message = (string) $request->input('message', 'This is a test environment-scoped notification');
        $data = (array) $request->input('data', []);

        /** @var NotificationService $svc */
        $svc = app(NotificationService::class);
        $notification = $svc->createPaymentNotification($envId, $targetUserId, $type, $title, $message, $data);

        return response()->json([
            'status' => 'success',
            'message' => 'Notification created',
            'data' => [
                'notification_id' => $notification?->id,
            ],
            'payload' => compact('envId', 'targetUserId', 'type', 'title', 'message', 'data'),
        ]);
    }
}
