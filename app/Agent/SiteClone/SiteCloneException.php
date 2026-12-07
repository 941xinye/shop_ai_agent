<?php

namespace App\Agent\SiteClone;

use RuntimeException;

/**
 * 仿站流程中的可预期失败：抓取被拒绝、限额超限、内容不合法等。
 */
class SiteCloneException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'failed')
    {
        parent::__construct($message);
    }
}
