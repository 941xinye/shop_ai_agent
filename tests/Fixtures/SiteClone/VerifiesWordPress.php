<?php

namespace Tests\Fixtures\SiteClone;

use Symfony\Component\Process\Process;

trait VerifiesWordPress
{
    private function verifyWordPress(string $root, string $archives, string $theme, string $content, bool $catalog = false): void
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
        $phases = $catalog ? ['install', 'activate', 'catalog'] : ['install', 'activate', 'import', 'home', 'shop', 'detail', 'cart', 'checkout', 'myaccount'];
        foreach ($phases as $phase) {
            if ($phase === 'catalog') {
                $this->verifyDeployment($root);
            }
            $process = new Process([
                PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Fixtures/SiteClone/smoke.php'), $phase,
            ], $root);
            $process->setTimeout(120)->mustRun();
            $this->assertStringContainsString("PASS $phase", $process->getOutput(), $process->getErrorOutput());
        }
        if (! $catalog && getenv('SITE_CLONE_SCREENSHOTS')) {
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

    private function verifyDeployment(string $root): void
    {
        copy(resource_path('site-clone/deploy.php'), $root.'/deploy.php');
        file_put_contents($root.'/correction.css', '.sa-hero {min-height:310px}');
        foreach (['install' => 'SA_INSTALLED', 'import' => 'SA_IMPORTED=2', 'correct' => 'SA_CORRECTED', 'snapshot' => 'SA_PAGE=', 'rollback' => 'SA_RESTORED'] as $phase => $marker) {
            $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', $root.'/deploy.php', $phase,
                'http://127.0.0.1:19876', 'sa-'.str_repeat('a', 32)], $root.'/wordpress');
            $process->setTimeout(120)->run();
            $this->assertTrue($process->isSuccessful(), $phase.' '.$process->getErrorOutput().substr($process->getOutput(), -800));
            $this->assertStringContainsString($marker, $process->getOutput());
            if ($phase === 'snapshot') {
                $snapshot = json_decode(base64_decode(trim(explode('SA_PAGE=', $process->getOutput())[1])), true, 16, JSON_THROW_ON_ERROR);
                $this->assertStringContainsString('sa-hero', $snapshot['html']);
                $this->assertStringContainsString('min-height:310px', implode('', array_map('base64_decode', $snapshot['assets'])));
            }
        }
    }
}
