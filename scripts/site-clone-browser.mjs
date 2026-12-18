import { chromium } from 'playwright-core';
import { existsSync } from 'node:fs';

export function launchBrowser(executablePath) {
    const paths = [
        process.env.ProgramFiles + '/Google/Chrome/Application/chrome.exe',
        process.env['ProgramFiles(x86)'] + '/Microsoft/Edge/Application/msedge.exe',
        '/usr/bin/chromium', '/usr/bin/google-chrome',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ];
    return chromium.launch({
        executablePath: executablePath || paths.find(path => existsSync(path)),
        chromiumSandbox: true,
        args: ['--host-resolver-rules=MAP * ~NOTFOUND', '--force-webrtc-ip-handling-policy=disable_non_proxied_udp'],
    });
}
