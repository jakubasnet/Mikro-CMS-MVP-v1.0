<?php
// Ustawienia konkretnej strony klienta.
return [
    'site_name' => 'Elektro Przykład',
    // panel tylko przez HTTPS (wyjątek: localhost)
    'require_https' => true,
    'timezone' => 'Europe/Warsaw',
    'max_upload_mb' => 10,
    // ile poprzednich wersji każdej podstrony przechowywać
    'history_limit' => 30,
    // wylogowanie po bezczynności / maksymalny czas sesji (sekundy)
    'idle_timeout' => 7200,
    'session_lifetime' => 28800,
    // CSP strony publicznej; zaostrz pod konkretny projekt
    'public_csp' => "object-src 'none'; base-uri 'self'; frame-ancestors 'self'",
    // formularz kontaktowy: adres właściciela (dane skrzynki SMTP w storage/mail.php)
    'contact_recipient' => '',
    // po ilu dniach usuwać kopie wiadomości z panelu
    'messages_retention_days' => 90,
];
