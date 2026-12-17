<?php

namespace App\Agent\Team;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class WordPressDrafts
{
    private function client(array $site): PendingRequest
    {
        return Http::baseUrl(rtrim($site['url'], '/').'/wp-json/wp/v2/')
            ->withoutRedirecting()->connectTimeout(4)->timeout(15)
            ->withBasicAuth(config('team.wordpress.user'), config('team.wordpress.password'))
            ->withOptions(isset($site['ca_file']) ? ['verify' => $site['ca_file'], 'proxy' => ''] : []);
    }

    public static function digest(array $site, array $post): string
    {
        return hash('sha256', ListingReview::siteHash($site).json_encode($post, JSON_THROW_ON_ERROR));
    }

    public function create(array $site, array $post, string $slug): array
    {
        try {
            $response = $this->client($site)->post('posts', $post + ['slug' => $slug]);
            $id = $response->json('id');
            if ($response->status() === 201 && $response->json('status') === 'draft' && is_int($id) && $id > 0) {
                return ['created', $id];
            }
            // A proxy error alone does not prove that WordPress rejected the insert.
            $denials = match ($response->status()) {
                401, 403 => ['rest_cannot_create', 'rest_not_logged_in', 'incorrect_password', 'invalid_username'],
                404 => ['rest_no_route'],
                default => [],
            };
            if ($response->json('data.status') === $response->status() && in_array($response->json('code'), $denials, true)) {
                return ['rejected_'.$response->status(), null];
            }

            return ['unexpected_response', null];
        } catch (\Exception) {
            // The server may have committed the insert before the connection failed.
            return ['connection_error', null];
        }
    }

    public function find(array $site, object $row, ?int $id): array
    {
        try {
            $params = ['context' => 'edit', '_fields' => 'id,status,slug,title,content'];
            if ($row->draft_slug) {
                $response = $this->client($site)->get('posts', $params + [
                    'slug' => $row->draft_slug, 'status' => 'draft', 'per_page' => 2,
                ]);
                $items = $response->json();
                if (! $response->ok() || ! is_array($items) || ! array_is_list($items)) {
                    return ['lookup_failed', null];
                }
                if (count($items) > 1 || (int) $response->header('X-WP-Total') > 1) {
                    return ['ambiguous', null];
                }
                if (! $items) {
                    return ['not_found', null];
                }
                $item = $items[0];
            } elseif ($id) {
                // Older approvals have no slug. Only an explicit operator-supplied ID is eligible.
                $response = $this->client($site)->get("posts/$id", $params);
                if (! $response->ok()) {
                    return ['lookup_failed', null];
                }
                $item = $response->json();
            } else {
                return ['needs_id', null];
            }
            $postId = $item['id'] ?? null;
            $post = ['title' => $item['title']['raw'] ?? null, 'content' => $item['content']['raw'] ?? null, 'status' => $item['status'] ?? null];
            if (! is_int($postId) || $postId < 1 || ($id && $id !== $postId)
                || ($row->draft_slug && ($item['slug'] ?? null) !== $row->draft_slug)
                || $post['status'] !== 'draft' || ! hash_equals($row->digest, self::digest($site, $post))) {
                return ['mismatch', null];
            }

            return ['reconciled', $postId];
        } catch (\Exception) {
            return ['lookup_failed', null];
        }
    }
}
