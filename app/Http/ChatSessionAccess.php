<?php

namespace App\Http;

use App\Models\AgentSession;
use Illuminate\Http\Request;

class ChatSessionAccess
{
    public function api(Request $request, string $alias, bool $create = false): string
    {
        return $this->resolve($alias, 'api:'.$request->bearerToken(), $create);
    }

    public function web(Request $request, string $alias): string
    {
        return $this->resolve($alias, 'web:'.$request->session()->getId(), true);
    }

    private function resolve(string $alias, string $principal, bool $create): string
    {
        // Keep HTTP aliases out of the CLI and Feishu session namespaces.
        $id = 'http:'.hash('sha256', $alias);
        $owner = hash_hmac('sha256', $principal, config('app.key'));
        if ($create) {
            // The unique session_id index decides concurrent first claims, even before dispatch.
            AgentSession::query()->insertOrIgnore([
                'session_id' => $id,
                'http_owner' => $owner,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        abort_unless(AgentSession::query()->where('session_id', $id)->where('http_owner', $owner)->exists(), 404);

        return $id;
    }
}
