<?php

namespace App\Jobs;

use App\Agent\Team\TeamCard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

class RefreshTeamCard implements ShouldQueue
{
    use Queueable;

    public const MAX_ATTEMPTS = 3;

    public int $tries = self::MAX_ATTEMPTS;

    public int $timeout = 60;

    public array $backoff = [15, 60];

    public function __construct(public int $deliveryId) {}

    public function handle(TeamCard $card): void
    {
        $delivery = DB::table('team_card_deliveries')->where('id', $this->deliveryId);
        if (! (clone $delivery)->where('status', 'pending')->where('attempts', '<', self::MAX_ATTEMPTS)
            ->update(['status' => 'sending', 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()])) {
            return;
        }
        $row = (clone $delivery)->first();
        $delivery->where('status', 'sending')->where('attempts', $row->attempts);
        try {
            $card->deliver($row->task_id, $row->reply_to);
        } catch (Throwable $e) {
            $delivery->update(['status' => $row->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'error' => get_class($e), 'updated_at' => now()]);
            throw $e;
        }
        $delivery->update(['status' => 'sent', 'error' => null, 'updated_at' => now()]);
    }
}
