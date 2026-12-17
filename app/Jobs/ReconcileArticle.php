<?php

namespace App\Jobs;

use App\Agent\Team\ArticleReview;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class ReconcileArticle implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public int $taskId) {}

    public function handle(ArticleReview $reviews): void
    {
        $reviews->recover($this->taskId);
    }
}
