<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $q = $user->notifications();
        if ($request->boolean('unread')) $q = $user->unreadNotifications();

        $page = $q->paginate($this->perPage($request, 20, 100));

        return response()->json([
            'data' => collect($page->items())->map(fn($n) => [
                'id'         => $n->id,
                'type'       => $n->data['kind'] ?? class_basename($n->type),
                'data'       => $n->data,
                'read_at'    => $n->read_at,
                'created_at' => $n->created_at,
            ]),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'unread_count' => $user->unreadNotifications()->count(),
            ],
        ]);
    }

    public function markRead(Request $request, string $id)
    {
        $n = $request->user()->notifications()->findOrFail($id);
        $n->markAsRead();
        return response()->json(['message' => 'Okundu.']);
    }

    public function markAllRead(Request $request)
    {
        $request->user()->unreadNotifications->markAsRead();
        return response()->json(['message' => 'Tümü okundu.']);
    }
}
