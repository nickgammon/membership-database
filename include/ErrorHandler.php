<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Turns uncaught errors into a civil page rather than a blank screen or a
 * stack trace with the database password in it.
 *
 * bootstrap.php calls ob_start() before anything else, so when something goes
 * wrong half way down a page we can discard the partial HTML and render a
 * clean error page instead of appending one to a broken layout.
 */
class ErrorHandler
{
    private static bool $debug = false;
    private static string $webmaster = '';
    private static bool $rendered = false;


    public static function register(bool $debug, string $webmaster): void
    {
        self::$debug     = $debug;
        self::$webmaster = $webmaster;

        set_exception_handler([self::class, 'onException']);
        set_error_handler([self::class, 'onError']);
        register_shutdown_function([self::class, 'onShutdown']);
    }


    /**
     * Promote PHP notices and warnings to exceptions so they cannot be
     * silently ignored.  Respects the error_reporting level, so @-suppressed
     * expressions still work.
     */
    public static function onError(int $severity, string $message, string $file = '', int $line = 0): bool
    {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }


    public static function onException(Throwable $e): void
    {
        self::log($e);
        self::render(
            'Something went wrong',
            self::$debug
                ? get_class($e) . ': ' . $e->getMessage() . "\n\n"
                  . $e->getFile() . ' line ' . $e->getLine() . "\n\n" . $e->getTraceAsString()
                : null
        );
    }


    /**
     * Catches fatals that bypass the exception handler, such as running out of
     * memory or a parse error in an included file.
     */
    public static function onShutdown(): void
    {
        $e = error_get_last();
        if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        error_log('ESA fatal: ' . $e['message'] . ' in ' . $e['file'] . ' line ' . $e['line']);
        self::render(
            'Something went wrong',
            self::$debug ? $e['message'] . "\n\n" . $e['file'] . ' line ' . $e['line'] : null
        );
    }


    private static function log(Throwable $e): void
    {
        error_log(sprintf(
            'ESA %s: %s in %s line %d',
            get_class($e),
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));
    }


    /**
     * Discard whatever was half-written and show an error page instead.
     */
    private static function render(string $heading, ?string $detail): void
    {
        if (self::$rendered) {
            return;                      // never loop on an error inside the handler
        }
        self::$rendered = true;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $heading . "\n" . ($detail ?? '') . "\n");
            exit(1);
        }

        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }

        $contact = self::$webmaster !== ''
            ? '<p>If this keeps happening, please tell '
              . htmlspecialchars(self::$webmaster, ENT_QUOTES | ENT_HTML5) . '.</p>'
            : '';

        $detailHtml = $detail === null
            ? ''
            : '<pre>' . htmlspecialchars($detail, ENT_QUOTES | ENT_HTML5) . '</pre>';

        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
           , '<meta name="viewport" content="width=device-width, initial-scale=1">'
           , '<title>Error</title>'
           , '<style>'
           // Base rules first, the dark-mode overrides last.  Getting that
           // order wrong is how this page ended up showing light-grey text on
           // a near-white box: the override and the base rule have the same
           // specificity, so whichever comes later wins.  Both colour and
           // background are stated in each mode rather than left to inherit,
           // so neither can be half-applied again.
           , 'body{font:16px/1.5 system-ui,sans-serif;margin:0;padding:2rem;'
           , 'background:#fff;color:#1d1f21}'
           , 'main{max-width:46rem;margin:0 auto}'
           , 'h1{font-size:1.4rem;margin:0 0 .75rem}'
           , 'pre{overflow:auto;padding:1rem;background:#f5f5f5;color:#1d1f21;'
           , 'border:1px solid #ddd;border-radius:6px;font-size:13px;white-space:pre-wrap}'
           , 'a{color:#8a4b2a}'
           , '@media (prefers-color-scheme:dark){'
           , 'body{background:#17181a;color:#e7e6e3}'
           , 'pre{background:#0e0f10;color:#e7e6e3;border-color:#34373b}'
           , 'a{color:#d08b5f}'
           , '}'
           , '</style></head><body><main><h1>', htmlspecialchars($heading, ENT_QUOTES | ENT_HTML5), '</h1>'
           , '<p>The page could not be completed. Nothing you were doing has been saved.</p>'
           , $contact, $detailHtml
           , '</main></body></html>';

        exit(1);
    }
}
