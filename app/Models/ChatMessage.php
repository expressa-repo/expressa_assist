<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatMessage extends Model
{
    protected $table = 'global.chat_messages';

    public $timestamps = false;

    protected $fillable = ['session_id', 'profile', 'role', 'content', 'user_id', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * Riwayat chat dari DB Assist (selalu tersedia, apa pun provider/CLI yang dipakai).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function history(string $sessionId): array
    {
        return static::query()
            ->where('session_id', $sessionId)
            ->orderBy('id')
            ->get()
            ->map(fn (self $m) => [
                'id' => 'db_'.$m->id,
                'role' => $m->role,
                'content' => $m->content,
                'timestamp' => $m->created_at?->format('H:i:s'),
                'profile' => $m->profile,
            ])->all();
    }

    /**
     * Daftar sesi (untuk sidebar) dari DB Assist.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function sessionList(int $limit = 30): array
    {
        $rows = static::query()
            ->selectRaw("session_id, profile, MAX(created_at) as last_at, COUNT(*) as total")
            ->whereNotNull('session_id')
            ->groupBy('session_id', 'profile')
            ->orderByDesc('last_at')
            ->limit($limit)
            ->get();

        return $rows->map(function ($row) {
            $title = static::query()
                ->where('session_id', $row->session_id)
                ->where('role', 'user')
                ->orderBy('id')
                ->value('content');

            return [
                'id' => $row->session_id,
                'session_key' => $row->session_id,
                'title' => mb_substr((string) ($title ?: 'Chat '.$row->session_id), 0, 60),
                'platform' => 'assist',
                'profile' => $row->profile,
                'model' => null,
                'startTime' => $row->last_at,
                'messageCount' => (int) $row->total,
            ];
        })->all();
    }
}
