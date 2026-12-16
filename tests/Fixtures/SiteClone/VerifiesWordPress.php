<?php

namespace Tests\Fixtures\SiteClone;

use Symfony\Component\Process\Process;

trait VerifiesWordPress
{
    private function verifyWordPress(string $root, string $archives, string $theme, string $content): void
    {

        mkdir($root);
        file_put_contents($root.'/theme.zip', $theme);
        file_put_contents($root.'/content.xml', $content);
        $wp = $root.'/wordpress';
        $plugins = $wp.'/wp-content/plugins';
        foreach ([
            $archives.'/latest.zip' => $root,
            $archives.'/woocommerce.zip' => $plugins,
            $archives.'/wordpress-importer.zip' => $plugins,
            $archives.'/sqlite-database-integration.zip' => $plugins,
            $root.'/theme.zip' => $wp.'/wp-content/themes',
        ] as $path => $destination) {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path), $path);
            $this->assertTrue($zip->extractTo($destination));
            $zip->close();
        }
        $this->assertTrue(copy($plugins.'/sqlite-database-integration/db.copy', $wp.'/wp-content/db.php'));
        $this->assertTrue(copy(base_path('tests/Fixtures/SiteClone/wp-config.php'), $wp.'/wp-config.php'));
        foreach (['install', 'activate', 'import', 'home', 'shop', 'detail', 'cart', 'checkout', 'myaccount'] as $phase) {
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/SiteClone/smoke.php'), $phase,
            ], $root);
            $process->setTimeout(120)->mustRun();
            $this->assertStringContainsString("PASS $phase", $process->getOutput(), $process->getErrorOutput());
        }
        if (getenv('SITE_CLONE_SCREENSHOTS')) {
            $server = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-S', '127.0.0.1:19876', '-t', 'wordpress', base_path('tests/Fixtures/SiteClone/router.php')], $root);
            $server->disableOutput()->start();
            try {
                usleep(500000);
                $this->assertTrue($server->isRunning(), 'Cannot start local WordPress on port 19876');
                $browser = new Process(['node', base_path('tests/Fixtures/SiteClone/browser.cjs')], $root);
                $browser->setTimeout(420)->mustRun();
                $this->assertStringContainsString('PASS browser', $browser->getOutput());
            } finally {
                $server->stop();
            }
        }
    }
}
