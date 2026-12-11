<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * Root halaman selalu butuh login (dashboard Expressa Assist), jadi 302 ke /login.
     */
    public function test_root_redirects_guest_to_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_agent_api_requires_bearer_token(): void
    {
        $this->getJson('/api/v1/agent/health')
            ->assertStatus(401)
            ->assertJsonPath('error', 'missing_token');
    }

    public function test_internal_gate_endpoint_requires_gate_token(): void
    {
        $this->postJson('/api/v1/agent/internal/approvals/request', [
            'run_id' => 1,
            'tool' => 'terminal',
            'action' => 'rm -rf /tmp/x',
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_gate_token');
    }
}
