---
name: win-cli-chinese-input
description: Fixes PHP CLI interactive input that returns null bytes on Windows UTF-8 codepage 65001. Use when writing Artisan commands that read stdin from the user, or when fgets(STDIN) produces garbage for Chinese characters. Do not use for pipe mode or non-Windows environments.
---

# Windows CLI Chinese Input Fix

## The Bug

On Windows console with codepage **65001 (UTF-8)**, PHP's `fgets(STDIN)` silently replaces every non-ASCII byte (including all Chinese characters) with `\x00`. Example — user types `电子品类能退吗？`:

```
// actual fgets result:
"\u0000\u0000\u0000\u0000\u0000\u0000\u0000\u0000\r\n"   // 8 nulls = 8 Chinese chars
```

This causes `trim()` → empty string → infinite loop, so the program appears "frozen" or unresponsive.

## The Fix

Copy this `readLine()` method into the Artisan command (or any PHP CLI script) and use it instead of raw `fgets(STDIN)`:

```php
private function readLine(): string|false
{
    // Pipe mode is fine — only interactive consoles break
    if (stream_isatty(STDIN) === false) {
        return fgets(STDIN);
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        return fgets(STDIN);
    }

    // Windows interactive: read via GBK (936) codepage, then convert back to UTF-8
    $prevCp = sapi_windows_cp_get('input');
    sapi_windows_cp_set(936);
    $line = fgets(STDIN);
    sapi_windows_cp_set($prevCp);

    if ($line !== false && $prevCp === 65001) {
        $line = mb_convert_encoding($line, 'UTF-8', 'GBK');
    }

    return $line;
}
```

Then replace `$line = fgets(STDIN)` with `$line = $this->readLine()`.

## Why This Works

| Codepage | `fgets` behavior |
|----------|-----------------|
| **936 (GBK)** | Correctly reads Chinese as GBK bytes |
| **65001 (UTF-8)** | Breaks — Chinese becomes null bytes |

The workaround: temporarily switch to 936, read the line, restore 65001, and transcode GBK → UTF-8.

## Related Pitfalls

### Do not use `$this->ask()` in this project

Symfony's Question helper calls `sapi_windows_cp_set(65001)` internally and **does not restore** the original codepage. This corrupts path resolution for subsequent `require/include` calls when the project path contains Chinese characters (e.g. `电商AGENTS`).

Stick with raw `fgets(STDIN)` + the fix above.

### Pipe mode stays unaffected

`echo "中文" | php script.php` bypasses the console codepage layer entirely — `stream_isatty(STDIN)` returns `false` in pipe mode, so the code above just calls `fgets` directly, which works fine.

## Environment Checks

These are the functions this skill relies on; verify they exist:

```php
// All available in PHP 7.4+ on Windows CLI
function_exists('stream_isatty');           // bool
function_exists('sapi_windows_cp_get');    // bool — Windows only
function_exists('sapi_windows_cp_set');    // bool — Windows only
PHP_OS_FAMILY === 'Windows';               // bool
```

## Debugging Checklist

If Chinese input is still broken after applying the fix:

1. Run `chcp` in PowerShell — confirm output is `Active code page: 65001`
2. Log `strlen($line)` vs `mb_strlen($line, 'UTF-8')` — equal → success, skewed → null bytes present
3. Check `sapi_windows_cp_get('input')` at runtime — is the restore actually happening?
4. Check `mb_detect_encoding($line, ['UTF-8','GBK'], true)` — if it returns false, conversion failed
