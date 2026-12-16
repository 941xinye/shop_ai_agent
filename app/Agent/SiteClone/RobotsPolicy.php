<?php

namespace App\Agent\SiteClone;

use Spatie\Robots\RobotsTxt;

final class RobotsPolicy
{
    private RobotsTxt $rules;

    public function __construct(string $content)
    {
        // The installed parser splits on PHP_EOL, while websites commonly serve LF.
        $this->rules = new RobotsTxt(preg_replace('/\r\n?|\n/', PHP_EOL, $content));
    }

    public function allows(string $url): bool
    {
        $agent = preg_split('~[/\s]~', (string) config('site_clone.crawl.user_agent', 'ShopAgentSiteClone'), 2)[0];

        return $this->rules->allows($url, $agent);
    }
}
