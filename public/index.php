<?php
declare(strict_types=1);

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// wbudowany serwer PHP (praca lokalna): istniejące pliki i panel obsługuje sam
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . rawurldecode($path);
    if ($path !== '/' && !str_contains($file, '..') && ((is_file($file) && !str_ends_with($file, '.php')) || is_file(rtrim($file, '/') . '/index.php'))) {
        return false;
    }
}

require dirname(__DIR__) . '/src/bootstrap.php';

// obsługa instalacji w podkatalogu, także z przekierowaniem z głównego .htaccess
$base = PHP_SAPI === 'cli-server' ? '' : rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
if ($base !== '' && !str_starts_with($path, $base . '/') && str_ends_with($base, '/public')) {
    $base = substr($base, 0, -strlen('/public'));
}
if ($base !== '' && str_starts_with($path, $base . '/')) {
    $path = substr($path, strlen($base));
}
$slug = trim($path, '/');
$slug = preg_replace('/\.(html|php)$/', '', $slug);
$slug = $slug === '' ? 'index' : $slug;

$site = Cms\Site::load(dirname(__DIR__));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$form = ['success' => isset($_GET['sent']), 'errors' => [], 'values' => []];
$hasForm = $site->hasForm($slug);

// POST przyjmujemy tylko z formularza kontaktowego
if ($method === 'POST' && $hasForm && ($_POST['_cms_form'] ?? null) === 'contact') {
    $form = (new Cms\ContactForm($site))->submit($_POST, $_SERVER, $slug);
    if ($form['success']) {
        // przekierowanie, aby odświeżenie strony nie wysłało wiadomości ponownie
        header('Location: ?sent=1' . Cms\ContactForm::anchor((string) $site->source($slug)), true, 303);
        exit;
    }
    http_response_code(422);
} elseif (!in_array($method, ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}

$html = $site->render($slug, $form);

if ($html === null) {
    http_response_code(404);
    $html = $site->render('404')
        ?? '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Nie znaleziono</title><h1>Nie znaleziono strony</h1>';
}

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
if ($hasForm) {
    header('Cache-Control: no-store'); // token formularza nie może być zapisany w cache
}
if ($site->config['public_csp'] !== '') {
    header('Content-Security-Policy: ' . $site->config['public_csp']);
}
echo $html;
