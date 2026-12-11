@extends('layouts.app')

@section('page_title', 'API Tokens — Akses Agen untuk Aplikasi Eksternal')

@section('content')
<div class="space-y-8">

    {{-- Info kontrak API --}}
    <div class="bg-dark-900 border border-slate-800 rounded-2xl p-6">
        <div class="flex items-start gap-4">
            <div class="w-12 h-12 rounded-2xl bg-indigo-500/10 border border-indigo-500/20 flex items-center justify-center text-indigo-400">
                <i data-lucide="key-round" class="w-6 h-6"></i>
            </div>
            <div class="flex-1">
                <h3 class="text-base font-bold text-slate-100">Agent API (server-to-server)</h3>
                <p class="text-sm text-slate-400 mt-1">
                    Endpoint ini menjalankan <strong class="text-slate-200">Hermes agent</strong> (bukan sekadar LLM) di project yang diizinkan:
                    agen bisa membaca/menulis file dan menjalankan perintah di server ini.
                </p>

                <div class="mt-4 grid gap-2 text-xs font-mono text-slate-300">
                    <div class="bg-dark-950 border border-slate-800 rounded-lg px-3 py-2">POST /api/v1/agent/chat &nbsp;·&nbsp; {"project":"jpp-erp","prompt":"...","session_id":null}</div>
                    <div class="bg-dark-950 border border-slate-800 rounded-lg px-3 py-2">GET&nbsp; /api/v1/agent/stream/{run_id} &nbsp;·&nbsp; SSE (text/event-stream)</div>
                    <div class="bg-dark-950 border border-slate-800 rounded-lg px-3 py-2">GET&nbsp; /api/v1/agent/runs/{run_id} &nbsp;·&nbsp; status ringkas</div>
                    <div class="bg-dark-950 border border-slate-800 rounded-lg px-3 py-2">GET&nbsp; /api/v1/agent/health &nbsp;·&nbsp; status gateway + daftar project</div>
                </div>

                <p class="text-xs text-slate-500 mt-3">
                    Header wajib: <code class="text-slate-300">Authorization: Bearer &lt;token&gt;</code> ·
                    Batas: {{ config('agent_api.rate_limit_per_minute') }} req/menit,
                    {{ config('agent_api.max_turns') }} max turns,
                    budget {{ config('agent_api.run_budget') }} detik.
                </p>
            </div>
        </div>
    </div>

    {{-- Token baru (sekali tampil) --}}
    @if($plainToken)
        <div class="bg-emerald-500/10 border border-emerald-500/30 rounded-2xl p-6">
            <h4 class="text-sm font-bold text-emerald-300 mb-2">Token baru — salin sekarang</h4>
            <p class="text-xs text-emerald-200/80 mb-3">Token tidak disimpan dalam bentuk terbaca. Setelah halaman ini ditutup, kamu tidak bisa melihatnya lagi.</p>
            <div class="flex items-center gap-2">
                <input readonly value="{{ $plainToken }}" id="newAgentToken"
                       class="flex-1 bg-dark-950 border border-emerald-500/30 rounded-lg px-3 py-2 font-mono text-xs text-emerald-200">
                <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('newAgentToken').value)"
                        class="px-3 py-2 rounded-lg bg-emerald-500 text-dark-950 text-xs font-bold">Copy</button>
            </div>
        </div>
    @endif

    {{-- Daftar project yang diizinkan --}}
    <div class="bg-dark-900 border border-slate-800 rounded-2xl p-6">
        <h3 class="text-sm font-bold text-slate-200 mb-3">Project yang diizinkan</h3>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
            @foreach($projects as $key => $project)
                <div class="bg-dark-950 border border-slate-800 rounded-xl px-4 py-3">
                    <div class="text-xs font-mono text-indigo-300">{{ $key }}</div>
                    <div class="text-sm text-slate-200 mt-0.5">{{ $project['label'] ?? $key }}</div>
                    <div class="text-[11px] text-slate-500 font-mono truncate">{{ $project['path'] ?? '-' }}</div>
                    <div class="text-[11px] mt-1 {{ is_dir($project['path'] ?? '') ? 'text-emerald-400' : 'text-rose-400' }}">
                        {{ is_dir($project['path'] ?? '') ? 'tersedia' : 'tidak ditemukan' }}
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Form buat token --}}
    <div class="bg-dark-900 border border-slate-800 rounded-2xl p-6">
        <h3 class="text-sm font-bold text-slate-200 mb-3">Buat token baru</h3>
        <form method="POST" action="{{ route('agent-tokens.store') }}" class="flex flex-col sm:flex-row gap-3">
            @csrf
            <input type="text" name="name" required maxlength="80" placeholder="Nama klien, mis. chat.com production"
                   class="flex-1 bg-dark-950 border border-slate-800 rounded-lg px-3 py-2 text-sm text-slate-200">
            <button type="submit" class="px-4 py-2 rounded-lg bg-indigo-500 text-white text-sm font-bold">Generate Token</button>
        </form>
        @error('name') <p class="text-xs text-rose-400 mt-2">{{ $message }}</p> @enderror
    </div>

    {{-- Daftar token --}}
    <div class="bg-dark-900 border border-slate-800 rounded-2xl p-6">
        <h3 class="text-sm font-bold text-slate-200 mb-3">Token terdaftar</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-slate-500 border-b border-slate-800">
                    <tr>
                        <th class="text-left py-2">Nama</th>
                        <th class="text-left py-2">Prefix</th>
                        <th class="text-left py-2">Status</th>
                        <th class="text-left py-2">Terakhir dipakai</th>
                        <th class="text-left py-2">Dibuat</th>
                        <th class="text-right py-2">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                    @forelse($tokens as $token)
                        <tr>
                            <td class="py-2 text-slate-200">{{ $token->name }}</td>
                            <td class="py-2 font-mono text-xs text-slate-400">{{ $token->token_prefix }}…</td>
                            <td class="py-2">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold {{ $token->is_active ? 'bg-emerald-500/10 text-emerald-400' : 'bg-rose-500/10 text-rose-400' }}">
                                    {{ $token->is_active ? 'AKTIF' : 'DICABUT' }}
                                </span>
                            </td>
                            <td class="py-2 text-xs text-slate-400">{{ $token->last_used_at?->format('d M Y H:i') ?? 'belum pernah' }}</td>
                            <td class="py-2 text-xs text-slate-500">{{ $token->created_at?->format('d M Y H:i') }}</td>
                            <td class="py-2 text-right">
                                @if($token->is_active)
                                    <form method="POST" action="{{ route('agent-tokens.revoke', $token->id) }}" onsubmit="return confirm('Cabut token ini?')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="px-3 py-1 rounded-lg bg-rose-500/10 text-rose-300 text-xs font-bold border border-rose-500/20">Cabut</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-4 text-slate-500 text-sm">Belum ada token.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Riwayat run --}}
    <div class="bg-dark-900 border border-slate-800 rounded-2xl p-6">
        <h3 class="text-sm font-bold text-slate-200 mb-3">Riwayat pemakaian (20 terakhir)</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-slate-500 border-b border-slate-800">
                    <tr>
                        <th class="text-left py-2">#</th>
                        <th class="text-left py-2">Project</th>
                        <th class="text-left py-2">Prompt</th>
                        <th class="text-left py-2">Status</th>
                        <th class="text-left py-2">Durasi</th>
                        <th class="text-left py-2">Waktu</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                    @forelse($runs as $run)
                        <tr>
                            <td class="py-2 font-mono text-xs text-slate-500">{{ $run->id }}</td>
                            <td class="py-2 text-slate-300 text-xs">{{ $run->project }}</td>
                            <td class="py-2 text-slate-400 text-xs max-w-[420px] truncate">{{ \Illuminate\Support\Str::limit($run->prompt, 90) }}</td>
                            <td class="py-2">
                                <span class="px-2 py-0.5 rounded-full text-[11px] font-bold
                                    {{ $run->status === 'completed' ? 'bg-emerald-500/10 text-emerald-400' : ($run->status === 'running' ? 'bg-amber-500/10 text-amber-300' : 'bg-rose-500/10 text-rose-400') }}">
                                    {{ strtoupper($run->status) }}
                                </span>
                            </td>
                            <td class="py-2 text-xs text-slate-400">{{ $run->duration_ms ? round($run->duration_ms / 1000, 1).'s' : '-' }}</td>
                            <td class="py-2 text-xs text-slate-500">{{ $run->created_at?->format('d M H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-4 text-slate-500 text-sm">Belum ada pemakaian.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
