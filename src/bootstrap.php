<?php
declare(strict_types=1);

namespace Cms;

/** Błąd, którego treść można bezpiecznie pokazać użytkownikowi. */
final class UserError extends \RuntimeException
{
}

foreach (['Html', 'Text', 'Template', 'Store', 'Images', 'Auth', 'Site', 'Mailer', 'Messages', 'ContactForm', 'View', 'Admin'] as $class) {
    require_once __DIR__ . "/$class.php";
}

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    header_remove('X-Powered-By');
    set_exception_handler(static function (\Throwable $e): void {
        error_log((string) $e);
        @file_put_contents(
            dirname(__DIR__) . '/storage/logs/error.log',
            date('c') . ' ' . $e . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo 'Wystąpił błąd serwera. Spróbuj ponownie za chwilę.';
    });
}
