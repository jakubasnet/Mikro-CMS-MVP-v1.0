<?php
// Skopiuj jako storage/mail.php i uzupełnij. Nie dodawaj do repozytorium ani nie wysyłaj nikomu hasła.
return [
    'host' => 'smtp.twojadomena.pl',
    // 587 z 'tls' (STARTTLS) albo 465 z 'ssl'
    'port' => 587,
    'secure' => 'tls',
    'username' => 'formularz@twojadomena.pl',
    'password' => '',
    // nadawca musi należeć do tej skrzynki, inaczej serwer odrzuci wiadomość
    'from' => 'formularz@twojadomena.pl',
    'from_name' => 'Formularz na stronie',
];
