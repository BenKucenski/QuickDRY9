<?php
declare(strict_types=1);
// put your global constants in here

const SESSION_NAME = 'QuickDRY9';

// REQUIRED: absolute path of an existing, writable folder OUTSIDE the web
// root. QuickDRY writes error logs (and anything your app stores) there,
// and refuses to run with a missing, relative or unwritable path.
// e.g. 'C:/inetpub/myapp-data' or '/var/lib/myapp'
const DATA_FOLDER = '';

const SHOW_ERRORS = 1;

// REQUIRED: QuickDRY reads this whenever it fills a strongType object
// (query results, API replies). true stops with an error that lists any
// fields the class doesn't declare, ready to paste in as properties.
// false ignores unknown fields.
const CONST_HALT_ON_MISSING_PARAMS = true;

// Error logs replace the value of every string constant with its name, so
// passwords and keys don't leak. List constants that are safe to show here
// ('APP_*' matches a prefix, '*' turns redaction off entirely).
// const DEBUG_REDACT_SKIP = ['SESSION_NAME', 'JS_VERSION'];

// Email every error to SMTP_DEBUG_EMAIL (needs the SMTP_* settings).
// const SEND_DEBUG_EMAILS = true;
// const SMTP_DEBUG_EMAIL = 'you@example.com';

// With this set, error emails hold a link to this page instead of the whole
// report. The page calls QuickDRY\Utilities\ErrorHandler::Load($hash) to show
// the error, and must only be open to admins. The hash is added as ?hash=...,
// or put {hash} where it should go.
// const DEBUG_ERROR_URL = 'https://example.com/admin/error';

const JS_VERSION = 1;

const MASTER_SECRET_KEY = null;
const URL_SECRET_KEY = null;

const WKHTMLTOPDF = 'path to wkhtmltopdf';