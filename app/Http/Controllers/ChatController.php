<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Services\HermesService;
use Inertia\Inertia;
use Illuminate\Http\Request;

class ChatController extends Controller
{
    protected HermesService $hermes;

    public function __construct(HermesService $hermes)
    {
        $this->hermes = $hermes;
    }

    public function index(Request $request)
    {
        $profile = $request->query('profile', 'default');
        $modelInfo = $this->hermes->getModelInfo($profile);
        $sessions = $this->hermes->getSessions();

        // Gabungkan sesi yang tercatat di DB Assist (chat via agent CLI) agar muncul di sidebar.
        $dbSessions = ChatMessage::sessionList(30);
        $byId = [];
        foreach ($sessions as $session) {
            $byId[$session['id']] = $session;
        }
        foreach ($dbSessions as $session) {
            $byId[$session['id']] = array_merge($byId[$session['id']] ?? [], $session);
        }
        $sessions = array_values($byId);
        usort($sessions, fn ($a, $b) => strcmp((string) ($b['startTime'] ?? ''), (string) ($a['startTime'] ?? '')));

        $profiles = array_merge([['name' => 'default', 'path' => '']], $this->hermes->getProfiles());
        $uniqueProfiles = [];
        foreach ($profiles as $p) {
            $uniqueProfiles[$p['name']] = $p;
        }

        return Inertia::render('Chat/Index', [
            'currentProfile' => $profile,
            'modelInfo' => $modelInfo,
            'sessions' => array_slice($sessions, 0, 20),
            'profiles' => array_values($uniqueProfiles),
        ]);
    }

    public function send(Request $request)
    {
        $message = (string) $request->input('message', '');
        $sessionId = $request->input('session_id');
        $profile = $request->input('profile', 'default');

        if (empty(trim($message))) {
            return response()->json(['error' => 'Pesan tidak boleh kosong'], 422);
        }

        $res = $this->hermes->executeChatMessage($message, $sessionId, $profile);

        $storedSessionId = (string) ($res['session_id'] ?? $sessionId ?? '');
        if ($storedSessionId !== '') {
            ChatMessage::query()->insert([
                [
                    'session_id' => $storedSessionId,
                    'profile' => $profile,
                    'role' => 'user',
                    'content' => $message,
                    'user_id' => $request->user()?->id,
                    'created_at' => now(),
                ],
                [
                    'session_id' => $storedSessionId,
                    'profile' => $profile,
                    'role' => 'assistant',
                    'content' => (string) ($res['reply'] ?? ''),
                    'user_id' => null,
                    'created_at' => now(),
                ],
            ]);
        }

        return response()->json($res);
    }

    public function getSessionMessages(Request $request, string $id)
    {
        // Riwayat utama dari DB Assist; fallback ke state Hermes bila belum tersimpan.
        $stored = ChatMessage::history($id);
        if (! empty($stored)) {
            return response()->json(['messages' => $stored, 'source' => 'db']);
        }

        $detail = $this->hermes->getSessionDetail($id);
        $detail['source'] = 'hermes';

        return response()->json($detail ?? ['messages' => [], 'source' => 'none']);
    }
}
