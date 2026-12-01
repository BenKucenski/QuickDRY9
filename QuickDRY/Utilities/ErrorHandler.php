<?php
declare(strict_types=1);

namespace QuickDRY\Utilities;

use Closure;
use JetBrains\PhpStorm\NoReturn;
use JsonSerializable;
use RuntimeException;
use Throwable;
use UnitEnum;

/**
 * Records an error, optionally emails it, then stops the request.
 *
 * The global Debug(), Exception() and Testing() functions call this class.
 * ExceptionHandler, which hooks PHP's own error and exception handlers,
 * also sends everything here.
 *
 * What happens when Report() runs:
 *
 *  1. Every user-defined string constant is replaced with its name in the
 *     request data, session, arguments and backtrace, so passwords and keys
 *     don't leak (see SecretValues()).
 *  2. That data is written as JSON to DATA_FOLDER/logs/<code>.<hash>.txt.
 *     - <code> is the short number shown to the user ("An Error Occurred: <code>").
 *     - <hash> is 32 random hex characters. It can't be guessed, so it is
 *       what goes in the emailed link.
 *     If DATA_FOLDER can't be used, the error goes to PHP's error_log instead.
 *  3. If SEND_DEBUG_EMAILS is on, an email goes to SMTP_DEBUG_EMAIL:
 *     - by default the email holds the whole error report
 *     - if DEBUG_ERROR_URL is set, it holds a short HTML summary (message,
 *       where, request, time) and a button linking to that page with the
 *       hash instead (see Url() and Load())
 *  4. If CONST_OUTPUT_ERRORS is on, the error is dumped to the screen.
 *     Otherwise post_debug_handler() runs (if the app defines it) and the
 *     user sees "An Error Occurred: <code>".
 *
 * Constants it reads (all optional except DATA_FOLDER):
 *
 *   DATA_FOLDER          where error logs are written (see DataFolder)
 *   SEND_DEBUG_EMAILS    true to email each error
 *   SMTP_DEBUG_EMAIL     address the error emails go to
 *   DEBUG_ERROR_URL      URL of the page that shows one error. When set, emails
 *                        hold a link to it instead of the full report. The hash
 *                        is added as ?hash=..., or put "{hash}" in the URL where
 *                        it should go:
 *                          const DEBUG_ERROR_URL = 'https://example.com/admin/error';
 *                          const DEBUG_ERROR_URL = 'https://example.com/admin/error/{hash}';
 *   CONST_OUTPUT_ERRORS  true to dump errors to the screen (development)
 *   JS_ERROR             true while reporting a browser error (email subject)
 *   DEBUG_REDACT_SKIP    constants that are safe to show in logs (see SecretValues())
 *
 * The page at DEBUG_ERROR_URL belongs to the app. It reads the hash, calls
 * ErrorHandler::Load($hash) and shows the result. That page MUST only be
 * open to people allowed to see error details (e.g. admins): the log holds
 * the request, the session and the backtrace.
 */
class ErrorHandler
{
    /** Folder inside DATA_FOLDER that holds the error logs */
    public const string LOG_FOLDER = 'logs';

    /** Characters in an error hash */
    public const int HASH_LENGTH = 32;

    /**
     * Report an exception or other unexpected error and stop.
     */
    #[NoReturn]
    public static function Exception(...$args): void
    {
        self::Report('Exception', $args);
    }

    /**
     * Report values while testing and stop.
     */
    #[NoReturn]
    public static function Testing(...$args): void
    {
        self::Report('Testing', $args);
    }

    /**
     * Log, email and show an error, then stop the request.
     *
     * @param mixed ...$args anything useful for working out what went wrong
     */
    #[NoReturn]
    public static function Report(...$args): void
    {
        $secrets   = self::SecretValues();
        $cleanArgs = self::Redact($args, $secrets);
        $backtrace = self::Redact(debug_backtrace(), $secrets);

        $code = time() . '.' . rand(0, 1000000);
        $hash = self::NewHash();

        $data = json_encode([
            'code'      => $code,
            'hash'      => $hash,
            'time'      => date('c'),
            'server'    => self::Redact($_SERVER ?? null, $secrets),
            'session'   => self::Redact($_SESSION ?? null, $secrets),
            'data'      => $cleanArgs,
            'backtrace' => $backtrace,
        ], JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR);

        $saved = self::Save($code, $hash, (string)$data);

        if (defined('SEND_DEBUG_EMAILS') && SEND_DEBUG_EMAILS) {
            self::Email($code, $hash, (string)$data, $cleanArgs, $saved);
        }

        if (!defined('CONST_OUTPUT_ERRORS') || !CONST_OUTPUT_ERRORS) {
            if (function_exists('post_debug_handler')) {
                post_debug_handler();
            }
            exit('<p>An Error Occurred: ' . $code . '</p>');
        }

        dd(['data' => $cleanArgs, 'backtrace' => $backtrace]);
    }

    /**
     * Link to the error page for one error, or null when DEBUG_ERROR_URL
     * isn't set.
     *
     * "{hash}" in DEBUG_ERROR_URL is replaced with the hash; otherwise
     * hash=<hash> is added to the query string.
     *
     * @param string $hash
     * @param string|null $baseUrl page to link to; defaults to DEBUG_ERROR_URL
     */
    public static function Url(string $hash, ?string $baseUrl = null): ?string
    {
        if ($baseUrl === null && defined('DEBUG_ERROR_URL')) {
            $baseUrl = (string)constant('DEBUG_ERROR_URL');
        }

        $url = trim((string)$baseUrl);
        if ($url === '') {
            return null;
        }

        if (str_contains($url, '{hash}')) {
            return str_replace('{hash}', rawurlencode($hash), $url);
        }

        $fragment = '';
        if (($pos = strpos($url, '#')) !== false) {
            $fragment = substr($url, $pos);
            $url = substr($url, 0, $pos);
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . 'hash=' . rawurlencode($hash) . $fragment;
    }

    /**
     * The saved error report for a hash, decoded from JSON, or null when the
     * hash isn't valid or no error has it.
     *
     * Use this on the page at DEBUG_ERROR_URL. Only allow people who may see
     * error details to reach that page.
     *
     * @throws RuntimeException when DATA_FOLDER isn't usable
     */
    public static function Load(string $hash): ?array
    {
        $file = self::FindFile($hash);
        if ($file === null) {
            return null;
        }

        $data = json_decode((string)file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Full path of the log file for a hash, or null when the hash isn't
     * valid or no error has it.
     *
     * @throws RuntimeException when DATA_FOLDER isn't usable
     */
    public static function FindFile(string $hash): ?string
    {
        $hash = strtolower(trim($hash));
        if (!self::IsHash($hash)) {
            return null; // also keeps glob wildcards and paths out of the pattern below
        }

        $files = glob(DataFolder::Folder(self::LOG_FOLDER) . '/*.' . $hash . '.txt') ?: [];
        return $files[0] ?? null;
    }

    /**
     * True when $hash looks like a hash made by Report().
     */
    public static function IsHash(string $hash): bool
    {
        return (bool)preg_match('/^[a-f0-9]{' . self::HASH_LENGTH . '}$/', $hash);
    }

    /**
     * Map of [constant value => "[CONSTANT_NAME]"] for every user-defined
     * string constant worth hiding.
     *
     * To keep more constants readable in error logs, define DEBUG_REDACT_SKIP
     * in your env.php as an array (or comma-separated string) of constant
     * names. A name ending in '*' matches every constant with that prefix:
     *
     *   const DEBUG_REDACT_SKIP = ['SESSION_NAME', 'JS_VERSION', 'APP_*'];
     *
     * ['*'] skips every constant, i.e. turns redaction off.
     */
    public static function SecretValues(): array
    {
        // Constants that are safe to show (and would just add noise if redacted)
        $skip = [
            'DATA_FOLDER', 'SEND_DEBUG_EMAILS', 'CONST_OUTPUT_ERRORS', 'JS_ERROR', 'QUICKDRY_PROJECT_ROOT',
            'DEBUG_REDACT_SKIP', 'DEBUG_ERROR_URL',
            // Defined by Web from the current request. They're already visible in
            // $_SERVER, and redacting them turns every route, class name and file
            // path in the log into "pages\[CURRENT_PAGE_NAME]" and "[BASE_URL]/signin".
            'HTTP_HOST', 'BASE_URL', 'FULL_URL', 'URL_DOMAIN', 'COOKIE_DOMAIN', 'DOC_ROOT_PATH',
            'CURRENT_PAGE', 'CURRENT_PAGE_NAME', 'SORT_BY', 'SORT_DIR',
        ];

        // QuickDRY's own constants (defined in QuickDRY.php). Their values are common
        // words like 'POST', 'JSON' or 'Letter', so "redacting" them mangles
        // the request data and messages instead of hiding anything.
        $skipPrefixes = ['PDF_PAGE_', 'REQUEST_VERB_', 'REQUEST_EXPORT_', 'SELECT_'];

        // App-defined exclusions
        if (defined('DEBUG_REDACT_SKIP')) {
            $extra = constant('DEBUG_REDACT_SKIP');
            if (is_string($extra)) {
                $extra = explode(',', $extra);
            }
            foreach ((array)$extra as $name) {
                $name = trim((string)$name);
                if ($name === '') {
                    continue;
                }
                if (str_ends_with($name, '*')) {
                    $skipPrefixes[] = substr($name, 0, -1);
                } else {
                    $skip[] = $name;
                }
            }
        }

        $secrets = [];
        foreach (get_defined_constants(true)['user'] ?? [] as $name => $value) {
            if (in_array($name, $skip, true)) {
                continue;
            }
            foreach ($skipPrefixes as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }
            // Skip bools/ints and very short strings ("1", "on", "") —
            // redacting those would mangle half the output.
            if (!is_string($value) || strlen($value) < 4) {
                continue;
            }
            $secrets[$value] = '[' . $name . ']';
        }

        return $secrets;
    }

    /**
     * Recursively replace any secret values found in strings (and string keys).
     *
     * The result is plain arrays/scalars, safe to json_encode:
     *  - Throwables keep class, message, code, file, line, trace and previous
     *  - other objects keep ALL properties, including protected/private ones
     *    (models keep their data in protected properties)
     *  - closures, enums and resources are replaced with a short description
     *  - anything nested deeper than 10 levels becomes '[max depth]'
     *    (this also stops circular object graphs)
     */
    public static function Redact(mixed $value, array $secrets, int $depth = 0): mixed
    {
        if ($depth > 10) {
            return '[max depth]';
        }

        if (is_string($value)) {
            // strtr with an array tries the longest keys first, so overlapping values are handled
            return $secrets ? strtr($value, $secrets) : $value;
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = is_string($k) && $secrets ? strtr($k, $secrets) : $k;
                $out[$key] = self::Redact($v, $secrets, $depth + 1);
            }
            return $out;
        }

        if (is_object($value)) {
            if ($value instanceof Closure) {
                return '[Closure]';
            }

            if ($value instanceof UnitEnum) {
                return get_class($value) . '::' . $value->name;
            }

            if ($value instanceof Throwable) {
                // Exceptions have no public properties; without this they'd come out empty
                $previous = $value->getPrevious();
                return [
                    '__class'  => get_class($value),
                    'message'  => self::Redact($value->getMessage(), $secrets, $depth + 1),
                    'code'     => $value->getCode(),
                    'file'     => self::Redact($value->getFile(), $secrets, $depth + 1),
                    'line'     => $value->getLine(),
                    'trace'    => self::Redact($value->getTrace(), $secrets, $depth + 1),
                    'previous' => $previous ? self::Redact($previous, $secrets, $depth + 1) : null,
                ];
            }

            if ($value instanceof JsonSerializable) {
                try {
                    return self::Redact($value->jsonSerialize(), $secrets, $depth + 1);
                } catch (Throwable) {
                    // fall through to the property dump
                }
            }

            // (array) exposes protected ("\0*\0name") and private ("\0Class\0name")
            // properties, unlike get_object_vars() called from outside the class.
            $out = ['__class' => get_class($value)];
            foreach ((array)$value as $k => $v) {
                $name = is_string($k) && str_starts_with($k, "\0")
                    ? substr($k, strrpos($k, "\0") + 1)
                    : (string)$k;
                if ($secrets) {
                    $name = strtr($name, $secrets);
                }
                $out[$name] = self::Redact($v, $secrets, $depth + 1);
            }
            return $out;
        }

        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            return '[resource (' . get_resource_type($value) . ')]';
        }

        return $value; // int, float, bool, null
    }

    /**
     * Write the report to DATA_FOLDER. Returns false (after sending it to
     * PHP's error_log) when it can't be written there.
     */
    private static function Save(string $code, string $hash, string $data): bool
    {
        try {
            $file = DataFolder::File(self::LOG_FOLDER . '/' . $code . '.' . $hash . '.txt');
            if (file_put_contents($file, $data) !== false) {
                return true;
            }
            throw new RuntimeException('Could not write "' . $file . '".');
        } catch (RuntimeException $e) {
            // DATA_FOLDER isn't usable, so the error can't be written there.
            // Don't lose it: send both the configuration problem and the
            // original error to PHP's own error log.
            error_log('QuickDRY: ' . $e->getMessage());
            error_log('QuickDRY error ' . $code . ': ' . $data);
            return false;
        }
    }

    /**
     * Email the error to SMTP_DEBUG_EMAIL: a link when DEBUG_ERROR_URL is set
     * and the report was saved, otherwise the whole report.
     */
    private static function Email(string $code, string $hash, string $data, mixed $cleanArgs, bool $saved): void
    {
        if (!defined('SMTP_DEBUG_EMAIL') || !SMTP_DEBUG_EMAIL) {
            exit('SMTP_DEBUG_EMAIL not set');
        }

        $subject = (defined('JS_ERROR') && JS_ERROR ? 'JS Error' : 'PHP Error') . ' ' . $code;

        // A link only works if the report is in DATA_FOLDER to be found.
        // Mailer sends HTML, so the full report goes in a <pre> to keep its layout.
        $url  = $saved ? self::Url($hash) : null;
        $body = $url !== null
            ? self::LinkBody($code, $url, $cleanArgs)
            : '<pre style="font-family:Consolas,Menlo,monospace;font-size:12px;white-space:pre-wrap;word-break:break-word">'
                . htmlspecialchars($data, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';

        try {
            Mailer::Queue((string)SMTP_DEBUG_EMAIL, (string)SMTP_DEBUG_EMAIL, $subject, $body)->Send();
        } catch (Throwable $e) {
            exit($e->getMessage());
        }
    }

    /**
     * Short HTML email body for DEBUG_ERROR_URL: what failed, where, and a
     * button linking to the full report. Built from the redacted arguments,
     * so it holds no secrets either. Inline styles only (email clients
     * ignore <style> blocks).
     */
    private static function LinkBody(string $code, string $url, mixed $cleanArgs): string
    {
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $request = trim(($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? ''));
        if ($request === '' && !empty($_SERVER['argv'])) {
            $request = 'CLI: ' . implode(' ', (array)$_SERVER['argv']);
        }

        [$message, $where] = self::Summary($cleanArgs);

        $rows = [];
        if ($where !== '') {
            $rows['Where'] = $where;
        }
        if ($request !== '') {
            $rows['Request'] = (string)self::Redact($request, self::SecretValues());
        }
        $rows['Time'] = date('M j, Y g:i:s A T');
        $rows['Error'] = $code;

        $title = defined('JS_ERROR') && JS_ERROR ? 'JS Error' : 'PHP Error';
        $mono  = 'font-family:Consolas,Menlo,monospace;';

        $html = '<div style="font-family:\'Segoe UI\',Arial,sans-serif;font-size:14px;color:#212529;max-width:680px">'
            . '<h2 style="margin:0 0 12px;font-size:18px;color:#b02a37">' . $e($title) . '</h2>';

        if ($message !== '') {
            $html .= '<div style="' . $mono . 'font-size:13px;background:#f8d7da;color:#58151c;border-left:4px solid #b02a37;'
                . 'padding:10px 12px;white-space:pre-wrap;word-break:break-word">' . $e($message) . '</div>';
        }

        $html .= '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:14px 0 18px;font-size:13px">';
        foreach ($rows as $label => $value) {
            $html .= '<tr>'
                . '<td style="color:#6c757d;padding:3px 16px 3px 0;vertical-align:top;white-space:nowrap">' . $e($label) . '</td>'
                . '<td style="' . $mono . 'padding:3px 0;word-break:break-all">' . $e($value) . '</td>'
                . '</tr>';
        }
        $html .= '</table>';

        $html .= '<a href="' . $e($url) . '" style="display:inline-block;background:#0d6efd;color:#ffffff;text-decoration:none;'
            . 'padding:10px 18px;border-radius:6px;font-weight:600">View Error Details</a>'
            . '<p style="color:#6c757d;font-size:12px;margin:16px 0 0">Sign-in required. Link: '
            . '<a href="' . $e($url) . '" style="color:#6c757d">' . $e($url) . '</a></p>'
            . '</div>';

        return $html;
    }

    /**
     * The first message found in the (redacted) arguments, and where it
     * happened ("file:line", or '' when not known), for the email.
     *
     * @return array{0: string, 1: string}
     */
    private static function Summary(mixed $value, int $depth = 0): array
    {
        if ($depth > 4) {
            return ['', ''];
        }

        if (is_string($value) && !in_array($value, ['Exception', 'Testing'], true)) {
            return [mb_strimwidth(trim($value), 0, 300, '...'), ''];
        }

        if (is_array($value)) {
            // A Throwable after Redact()
            if (isset($value['__class'], $value['message']) && is_string($value['message'])) {
                $where = isset($value['file'], $value['line']) ? $value['file'] . ':' . $value['line'] : '';
                return [$value['__class'] . ': ' . mb_strimwidth($value['message'], 0, 300, '...'), (string)$where];
            }
            // An error_get_last() array from ExceptionHandler::Fatal()
            if (isset($value['message'], $value['file'], $value['line']) && is_string($value['message'])) {
                return [mb_strimwidth($value['message'], 0, 300, '...'), $value['file'] . ':' . $value['line']];
            }
            foreach ($value as $v) {
                $found = self::Summary($v, $depth + 1);
                if ($found[0] !== '') {
                    return $found;
                }
            }
        }

        return ['', ''];
    }

    private static function NewHash(): string
    {
        return bin2hex(random_bytes(intdiv(self::HASH_LENGTH, 2)));
    }
}
