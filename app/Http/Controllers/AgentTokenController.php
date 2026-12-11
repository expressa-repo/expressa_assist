<?php

namespace App\Http\Controllers;

use App\Models\AgentApiToken;
use App\Models\AgentRun;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AgentTokenController extends Controller
{
    public function index(Request $request): View
    {
        $tokens = AgentApiToken::query()->orderByDesc('id')->get();
        $runs = AgentRun::query()->orderByDesc('id')->limit(20)->get();

        return view('settings.agent-tokens', [
            'tokens' => $tokens,
            'runs' => $runs,
            'plainToken' => $request->session()->get('agent_plain_token'),
            'projects' => config('agent_api.projects', []),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $plain = 'ag_'.Str::random(48);

        AgentApiToken::query()->create([
            'name' => $validated['name'],
            'token_prefix' => substr($plain, 0, 10),
            'token_hash' => hash('sha256', $plain),
            'scopes' => ['agent:chat'],
            'is_active' => true,
            'created_by' => $request->user()?->id,
        ]);

        return redirect()
            ->route('agent-tokens.index')
            ->with('success', 'Token API dibuat. Salin sekarang — tidak akan ditampilkan lagi.')
            ->with('agent_plain_token', $plain);
    }

    public function revoke(int $token): RedirectResponse
    {
        $row = AgentApiToken::query()->findOrFail($token);
        $row->forceFill(['is_active' => false])->save();

        return redirect()
            ->route('agent-tokens.index')
            ->with('success', 'Token "'.$row->name.'" dicabut.');
    }
}
