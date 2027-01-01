<?php
// Testy bez zależności: php tests/run.php (wymaga rozszerzenia GD)
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Cms\Admin;
use Cms\Auth;
use Cms\ContactForm;
use Cms\Images;
use Cms\Mailer;
use Cms\Messages;
use Cms\Site;
use Cms\Store;
use Cms\Template;
use Cms\Text;
use Cms\UserError;

error_reporting(E_ALL);
$failed = 0;
$count = 0;

function check(bool $ok, string $what): void
{
    global $failed, $count;
    $count++;
    if (!$ok) {
        $failed++;
        echo "FAIL: $what\n";
    }
}

function throwsUserError(callable $fn): bool
{
    try {
        $fn();
    } catch (UserError) {
        return true;
    }
    return false;
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/mcms-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/public/uploads', 0777, true);
$server = null;

try {
    // --- Szablony ---------------------------------------------------------
    $source = <<<'HTML'
<!doctype html>
<!-- <p data-cms="komentarz">x</p> -->
<div class='a'  data-cms-bg="bg" style="background-image: linear-gradient(red, blue), url('a.jpg')"><h1 data-cms="t">Stary &amp; tytuł</h1></div>
<script>var s = '<p data-cms="js">';</script>
<a href="tel:+48600100200" data-cms="global.phone">600 100 200</a>
<a href="https://a.pl" data-cms-href="fb">FB</a>
<ul data-cms-gallery="g" data-cms-max-items="3" data-cms-size="40x30">
  <li class="x"><a href="1.jpg"><img src="1.jpg" srcset="1.jpg 2x" alt="jeden"></a><span data-cms-caption>Pierwsze</span></li>
</ul>
HTML;
    $template = new Template($source, $tmp . '/public');
    $fields = $template->fields();
    check(array_keys($fields) === ['bg', 't', 'global.phone', 'fb', 'g'], 'pola: pomija komentarze i skrypty');
    check($fields['t']['default'] === 'Stary & tytuł', 'domyślny tekst jest dekodowany');
    check($fields['global.phone']['sync'] === 'tel', 'telefon synchronizowany z href');

    $plain = $template->render([]);
    $expected = preg_replace('/ data-cms(-[a-z-]+)?(="[^"]*")?/', '', $source);
    $expected = str_replace(['<!-- <p>x</p> -->', "var s = '<p>';"], ['<!-- <p data-cms="komentarz">x</p> -->', "var s = '<p data-cms=\"js\">';"], $expected);
    $expected = str_replace("<div class='a'  style", "<div class='a' style", $expected);
    check($plain === $expected, 'bez zmian treści HTML zostaje nienaruszony (poza data-cms)');

    $html = $template->render([
        't' => "<script>alert(1)</script>\n\"x\"",
        'global.phone' => '700 200 300',
        'fb' => 'javascript:alert(1)',
        'bg' => ['src' => 'uploads/n.webp'],
        'g' => [
            ['src' => 'uploads/a.webp', 'alt' => '"><script>', 'full' => 'uploads/af.webp', 'caption' => '<b>'],
            ['src' => 'uploads/b.webp', 'alt' => 'b', 'full' => '', 'caption' => 'B'],
        ],
    ]);
    check(!str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;<br>'), 'tekst jest escapowany');
    check(str_contains($html, '<a href="tel:+48700200300">700 200 300</a>'), 'nowy numer aktualizuje href i zachowuje +48');
    check(str_contains($html, 'href="https://a.pl"') && !str_contains($html, 'javascript:'), 'niebezpieczny link odrzucony');
    check(str_contains($html, "linear-gradient(red, blue), url(&#039;uploads/n.webp&#039;)"), 'tło: podmiana url() zachowuje gradient');
    check(substr_count($html, '<li class="x">') === 2 && !str_contains($html, 'srcset') && !str_contains($html, '"><script>'), 'galeria: powiela element, usuwa srcset, escapuje alt');
    check(str_contains($html, '<a href="uploads/af.webp">') && str_contains($html, '<a href="uploads/b.webp">') && str_contains($html, '>&lt;b&gt;</span>'), 'galeria: linki lightbox i podpisy');
    check(count(Template::galleryItems($fields['g'], array_fill(0, 9, ['src' => 'x']))) === 3, 'galeria: limit liczby zdjęć');

    $fixed = (new Template('<div data-cms-gallery="g"><img src="1.jpg"><img src="2.jpg"></div>', $tmp))->fields()['g'];
    $items = Template::galleryItems($fixed, [['src' => 'new.webp']]);
    check($fixed['min'] === 2 && $fixed['max'] === 2 && count($items) === 2 && $items[0]['src'] === 'new.webp' && $items[1]['src'] === '2.jpg', 'stała galeria trzyma liczbę zdjęć z projektu');

    $bad = (new Template('<h1 data-cms="a">x <span>y</span></h1><p data-cms-rich="b">z</p>', $tmp))->problems();
    check(count($bad) === 2, 'check wykrywa błędy w szablonie');

    // --- Tekst i walidacja ------------------------------------------------
    $markup = "Od **12 lat** [oferta](oferta.html)\n\n- raz\n- dwa";
    $rich = Text::markupToHtml($markup);
    check($rich === "<p>Od <strong>12 lat</strong> <a href=\"oferta.html\">oferta</a></p>\n<ul><li>raz</li><li>dwa</li></ul>", 'zapis prosty -> HTML');
    check(Text::markupFromHtml($rich) === $markup, 'HTML -> zapis prosty');
    check(Text::markupToHtml('[**a**](https://a.pl/**x) **b**') === '<p><a href="https://a.pl/**x"><strong>a</strong></a> <strong>b</strong></p>', 'pogrubienie nie psuje adresu linku');
    check(Admin::validate(['type' => 'link', 'optional' => true, 'default' => 'https://a.pl', 'max' => 500], '') !== null, 'link nie może być pusty');
    $evil = Text::markupToHtml('<img src=x onerror=alert(1)> [x](javascript:alert) [y](https://a.pl/"onmouseover="a)');
    check(!str_contains($evil, '<img') && !str_contains($evil, 'href="javascript') && !str_contains($evil, '"onmouseover'), 'zapis prosty nie pozwala na XSS');
    foreach (['javascript:alert(1)', 'JaVaScRiPt:x', "java\tscript:x", 'data:text/html,x', 'vbscript:x', '/\\evil.pl'] as $url) {
        check(Text::safeUrl($url) === null, "odrzucony adres: $url");
    }
    check(Text::safeUrl('www.firma.pl') === 'https://www.firma.pl', 'www. dostaje https://');
    $rule = ['optional' => false, 'default' => 'a', 'max' => 5];
    check(Admin::validate($rule, '') !== null && Admin::validate($rule, 'abcdef') !== null && Admin::validate($rule, 'ąęśćż') === null, 'limit długości i puste pola');

    // --- Zdjęcia ----------------------------------------------------------
    $images = new Images($tmp . '/public/uploads', 5 * 1024 * 1024);
    $png = $tmp . '/in.png';
    $canvas = imagecreatetruecolor(300, 100);
    imagepng($canvas, $png);
    foreach (['cover', 'contain'] as $fit) {
        $out = $images->process($png, [120, 90], $fit, 'left')['src'];
        $info = getimagesize($tmp . '/public/' . $out);
        check($info[0] === 120 && $info[1] === 90, "$fit: wynik ma dokładnie wymiary z projektu");
    }
    $free = getimagesize($tmp . '/public/' . $images->process($png, null, box: 150)['src']);
    check($free[0] === 150 && $free[1] === 50, 'bez wymiarów: zmniejsza z zachowaniem proporcji');
    file_put_contents($tmp . '/shell.jpg', '<?php system($_GET["c"]);');
    check(throwsUserError(fn() => $images->process($tmp . '/shell.jpg', null)), 'plik PHP udający zdjęcie odrzucony');
    check(throwsUserError(fn() => $images->fromUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $png])), 'tylko pliki z uploadu HTTP');

    // --- Magazyn treści ---------------------------------------------------
    mkdir($tmp . '/storage/content', 0777, true);
    $store = new Store($tmp . '/storage', 3);
    $used = str_repeat('a', 32) . '.webp';
    $orphan = str_repeat('b', 32) . '.webp';
    touch($tmp . "/public/uploads/$used", time() - 9999);
    touch($tmp . "/public/uploads/$orphan", time() - 9999);
    $store->update('index', static fn() => ['img' => "uploads/$used"]);
    $revision = $store->revision('index');
    $store->update('index', static fn() => ['img' => 'x']);
    check(throwsUserError(fn() => $store->update('index', static fn() => [], $revision)), 'konflikt równoległej edycji');
    $store->collectGarbage($tmp . '/public/uploads');
    check(is_file($tmp . "/public/uploads/$used") && !is_file($tmp . "/public/uploads/$orphan"), 'czyszczenie zostawia zdjęcia z historii');
    $store->restore('index', array_key_first($store->history('index')));
    check($store->read('index') === ['img' => "uploads/$used"], 'przywracanie wersji');
    for ($i = 0; $i < 5; $i++) {
        $store->update('index', static fn() => ['n' => $i]);
    }
    check(count($store->history('index')) === 3, 'limit historii');
    check(throwsUserError(fn() => $store->restore('index', '../../users')), 'brak path traversal w wersjach');

    // --- Logowanie --------------------------------------------------------
    mkdir($tmp . '/storage/logs');
    $auth = new Auth($tmp . '/storage');
    check(throwsUserError(fn() => $auth->setPassword('jan', 'krotkie')), 'zbyt krótkie hasło');
    $auth->setPassword('jan', 'bardzo-dobre-haslo');
    check($auth->verify('jan', 'bardzo-dobre-haslo', '1.1.1.1') && !$auth->verify('ewa', 'bardzo-dobre-haslo', '1.1.1.1'), 'weryfikacja hasła');
    for ($i = 0; $i < 5; $i++) {
        $auth->verify('jan', 'zle', '2.2.2.2');
    }
    check(throwsUserError(fn() => $auth->verify('jan', 'bardzo-dobre-haslo', '2.2.2.2')), 'blokada po 5 próbach');
    check($auth->verify('jan', 'bardzo-dobre-haslo', '3.3.3.3'), 'blokada dotyczy adresu IP atakującego');

    // --- Formularz kontaktowy ----------------------------------------------
    mkdir($tmp . '/formsite/templates', 0777, true);
    $formSite = new Site(['history_limit' => 5, 'contact_recipient' => '', 'messages_retention_days' => 90], $tmp . '/formsite');
    $contact = new ContactForm($formSite);
    $formHtml = '<p data-cms-form-success hidden>Ok</p><form id="f" action="/x" data-cms-form="contact"><p data-cms-form-error hidden></p>'
        . '<input name="name"><input type="email" name="email"><textarea name="message"></textarea><input type="checkbox" name="consent"></form>';
    check(ContactForm::problems($formHtml) === [] && count(ContactForm::problems('<form data-cms-form="contact"><input name="name"></form>')) === 3, 'check: wymagane pola formularza');
    $shown = $contact->decorate($formHtml, 'kontakt', ['success' => false, 'errors' => ['Błąd <x>'], 'values' => ['name' => '"><script>', 'message' => '</textarea><script>', 'consent' => '1']]);
    check(!str_contains($shown, '<script>') && str_contains($shown, 'checked="checked"') && str_contains($shown, '<p>Błąd &lt;x&gt;</p>'), 'formularz: wartości i błędy escapowane');
    check(str_contains($shown, 'action="#f"') && str_contains($shown, 'method="post"') && !str_contains($shown, 'data-cms') && str_contains($shown, '<p hidden="hidden">Ok</p>'), 'formularz: atrybuty i ukryty komunikat');

    $inbox = new Messages($tmp . '/messages', 90);
    $inbox->add(['name' => 'nowa']);
    file_put_contents($tmp . '/messages/20200101-000000-aaaaaaaa.json', '{"name":"stara"}');
    check(array_column($inbox->all(), 'name') === ['nowa'] && !is_file($tmp . '/messages/20200101-000000-aaaaaaaa.json'), 'stare wiadomości są usuwane');
    check(!$inbox->delete('../users'), 'brak path traversal przy usuwaniu wiadomości');

    file_put_contents($tmp . '/mail-remote.php', '<?php return ["host" => "smtp.example.com", "secure" => ""];');
    try {
        (new Mailer($tmp . '/mail-remote.php'))->send('a@example.com', 's', 'b');
        check(false, 'SMTP bez szyfrowania na zdalny serwer');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'szyfrowania'), 'SMTP bez szyfrowania na zdalny serwer odrzucony');
    }

    // --- HTTP: pełna ścieżka na kopii projektu ----------------------------
    $app = $tmp . '/app';
    foreach (['src', 'src/vendor/phpmailer', 'templates', 'public/admin/assets', 'public/assets/img', 'public/uploads', 'storage'] as $dir) {
        mkdir("$app/$dir", 0777, true);
        foreach (glob("$root/$dir/*") ?: [] as $file) {
            if (is_file($file) && !str_starts_with($dir, 'storage') && $dir !== 'public/uploads') {
                copy($file, "$app/$dir/" . basename($file));
            }
        }
    }
    foreach (['public/index.php', 'public/admin/index.php'] as $file) {
        copy("$root/$file", "$app/$file");
    }
    file_put_contents("$app/config.php", '<?php return ["site_name" => "Studio Przykład", "contact_recipient" => "wlasciciel@example.com"];');
    $smtpPort = random_int(40001, 55000);
    $smtpConfig = static fn(int $p): string => "<?php return ['host' => '127.0.0.1', 'port' => $p, 'secure' => '', 'from' => 'formularz@example.com'];";
    file_put_contents("$app/storage/mail.php", $smtpConfig($smtpPort));
    $sink = proc_open([PHP_BINARY, "$root/tests/smtp-sink.php", (string) $smtpPort, "$tmp/mail.eml"], [], $sinkPipes);
    (Site::load($app))->auth()->setPassword('klient', 'haslo-testowe-123');

    $port = random_int(20000, 40000);
    $ext = php_ini_loaded_file() === false
        ? ['-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=gd']
        : [];
    $server = proc_open(
        [PHP_BINARY, ...$ext, '-S', "127.0.0.1:$port", '-t', "$app/public", "$app/public/index.php"],
        [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']],
        $pipes
    );
    for ($i = 0; $i < 100 && !($socket = @fsockopen('127.0.0.1', $port)); $i++) {
        usleep(50000);
    }
    $socket && fclose($socket);

    $cookie = '';
    $http = static function (string $path, ?array $post = null, ?array $file = null) use ($port, &$cookie): array {
        $headers = $cookie === '' ? [] : ["Cookie: $cookie"];
        $body = '';
        if ($post !== null && $file !== null) {
            $boundary = 'b' . bin2hex(random_bytes(8));
            foreach ($post as $name => $value) {
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
            }
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"image\"; filename=\"{$file[0]}\"\r\nContent-Type: image/png\r\n\r\n{$file[1]}\r\n--$boundary--\r\n";
            $headers[] = "Content-Type: multipart/form-data; boundary=$boundary";
        } elseif ($post !== null) {
            $body = http_build_query($post);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST', 'header' => $headers, 'content' => $body,
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20,
        ]]);
        $response = (string) file_get_contents("http://127.0.0.1:$port$path", false, $context);
        $responseHeaders = http_get_last_response_headers() ?? [];
        foreach ($responseHeaders as $header) {
            if (preg_match('/^Set-Cookie: (mcms=[^;]*)/i', $header, $m)) {
                $cookie = $m[1];
            }
        }
        preg_match('/ (\d{3})/', $responseHeaders[0] ?? '', $status);

        return [(int) ($status[1] ?? 0), $response, implode("\n", $responseHeaders)];
    };
    $value = static fn(string $html, string $name): string => preg_match('/name="' . $name . '" value="([^"]*)"/', $html, $m) ? $m[1] : '';

    [$status, $body] = $http('/');
    check($status === 200 && str_contains($body, 'Elektryk, na którego') && !str_contains($body, 'data-cms'), 'strona publiczna');
    check($http('/oferta.html')[0] === 200 && $http('/oferta')[0] === 200, 'podstrony z .html i bez');
    check($http('/nie-ma')[0] === 404 && $http('/..%2fconfig')[0] === 404, '404 i brak path traversal');
    check($http('/', ['a' => 'b'])[0] === 405, 'strona publiczna tylko GET');
    [, $body] = $http('/storage/users.json');
    check(!str_contains($body, 'hash'), 'hasła niedostępne przez WWW');

    [$status, $body, $headers] = $http('/admin/');
    check($status === 200 && str_contains($body, 'action="?a=login"'), 'panel wymaga logowania');
    check(str_contains($headers, 'frame-ancestors') && str_contains($headers, 'HttpOnly') && str_contains($headers, 'SameSite=Strict'), 'nagłówki i flagi ciasteczka');
    [, $body] = $http('/admin/?a=edit&page=index');
    check(!str_contains($body, 'f[hero.title]'), 'bez logowania brak edycji');
    $csrf = $value($body, 'csrf');
    $before = $cookie;
    check($http('/admin/?a=login', ['user' => 'klient', 'password' => 'haslo-testowe-123'])[0] === 303, 'logowanie bez CSRF');
    [, $body] = $http('/admin/');
    check(str_contains($body, 'action="?a=login"'), 'bez CSRF nie loguje');
    $http('/admin/?a=login', ['csrf' => $value($body, 'csrf'), 'user' => 'klient', 'password' => 'haslo-testowe-123']);
    [, $body] = $http('/admin/');
    check(str_contains($body, 'Elementy wspólne') && $cookie !== $before, 'zalogowany, nowe ID sesji');

    [, $body] = $http('/admin/?a=edit&page=index&tab=texts');
    $csrf = $value($body, 'csrf');
    $form = ['csrf' => $csrf, 'page' => 'index', 'revision' => $value($body, 'revision')];
    $http('/admin/?a=save', $form + ['f' => ['hero.title' => 'Nowy <nagłówek>', 'about.body' => "Akapit\n\n- punkt"]]);
    [, $body] = $http('/');
    check(str_contains($body, 'Nowy &lt;nagłówek&gt;</h1>') && str_contains($body, '<ul><li>punkt</li></ul>'), 'zapis tekstów');

    [, $body] = $http('/admin/?a=edit&page=global');
    $http('/admin/?a=save', ['csrf' => $csrf, 'page' => 'global', 'revision' => $value($body, 'revision'), 'f' => ['global.phone' => '500 600 700']]);
    [, $body] = $http('/kontakt');
    check(str_contains($body, 'href="tel:+48500600700">500 600 700'), 'element wspólny na innej podstronie');

    [, $body] = $http('/admin/?a=edit&page=index&tab=texts');
    [, $body] = $http('/admin/?a=save', ['revision' => $value($body, 'revision')] + $form + ['f' => ['hero.title' => '']]);
    check(str_contains($body, 'To pole nie może być puste'), 'błąd walidacji widoczny przy polu');

    $upload = (string) file_get_contents($png);
    $imageForm = static function (string $page) use ($http, $value, $csrf): array {
        [, $body] = $http("/admin/?a=edit&page=$page&tab=images");
        return ['csrf' => $csrf, 'page' => $page, 'revision' => $value($body, 'revision')];
    };
    $http('/admin/?a=image', $imageForm('index') + ['key' => 'about.photo', 'alt' => 'Nowe zdjęcie', 'focus' => 'center'], ['a.png', $upload]);
    [, $body] = $http('/');
    check(preg_match('#src="(uploads/[a-f0-9]{32}\.\w+)" alt="Nowe zdjęcie"#', $body, $m) === 1, 'podmiana zdjęcia');
    $info = isset($m[1]) ? getimagesize("$app/public/$m[1]") : [0, 0];
    check($info[0] === 800 && $info[1] === 600, 'zdjęcie przycięte do wymiarów projektu');
    check(isset($m[1]) && $http('/' . $m[1])[0] === 200, 'zdjęcie dostępne publicznie');

    $http('/admin/?a=image', $imageForm('index') + ['key' => 'hero.bg', 'focus' => 'top'], ['bg.png', $upload]);
    [, $body] = $http('/');
    check(preg_match('#linear-gradient\(.*url\(&\#039;uploads/#', $body) === 1, 'podmiana tła');

    $http('/admin/?a=gallery', $imageForm('oferta') + ['key' => 'offer.gallery', 'index' => '2', 'op' => 'add', 'alt' => 'Trzecie'], ['c.png', $upload]);
    [, $body] = $http('/oferta');
    check(substr_count($body, '<li>') === 3 && str_contains($body, 'alt="Trzecie"'), 'dodanie zdjęcia do galerii');
    $http('/admin/?a=gallery', $imageForm('oferta') + ['key' => 'offer.gallery', 'index' => '0', 'op' => 'remove']);
    check(substr_count($http('/oferta')[1], '<li>') === 2, 'usunięcie zdjęcia z galerii');

    $http('/admin/?a=gallery', $imageForm('index') + ['key' => 'works.gallery', 'index' => '0', 'op' => 'remove']);
    check(substr_count($http('/')[1], '<figure>') === 3, 'stałej galerii nie można zmniejszyć');

    $http('/admin/?a=image', $imageForm('index') + ['key' => 'about.photo', 'alt' => ''], ['x.php', '<?php echo 1;']);
    [, $body] = $http('/admin/?a=edit&page=index&tab=images');
    check(str_contains($body, 'Dozwolone są tylko zdjęcia') && !glob("$app/public/uploads/*.php"), 'upload PHP odrzucony');

    [, $body] = $http('/admin/?a=edit&page=global&tab=history');
    $http('/admin/?a=restore', ['csrf' => $csrf, 'page' => 'global', 'version' => $value($body, 'version')]);
    check(str_contains($http('/kontakt')[1], '+48 600 100 200'), 'cofnięcie zmiany');

    $http('/admin/?a=logout', ['csrf' => $csrf]);
    check(str_contains($http('/admin/')[1], 'action="?a=login"'), 'wylogowanie');

    // formularz kontaktowy przez HTTP i SMTP
    $cookie = '';
    [, $body, $headers] = $http('/kontakt');
    check(str_contains($body, 'name="_cms_token"') && str_contains($body, 'method="post"') && !str_contains($body, 'data-cms') && str_contains($headers, 'no-store'), 'formularz na stronie');
    check(!str_contains($headers, 'Set-Cookie'), 'strona publiczna bez ciasteczek');
    $forms = new ContactForm(Site::load($app));
    $message = static fn(array $override = []): array => $override + [
        '_cms_form' => 'contact', '_cms_token' => $forms->token('kontakt', time() - 10), '_cms_extra' => '',
        'name' => 'Józef Żółć', 'email' => 'jozef@example.com', 'phone' => '600 100 200',
        'message' => 'Proszę o wycenę <b>łazienki</b>', 'consent' => '1',
    ];
    $stored = static fn(): array => array_map(
        static fn(string $f): array => json_decode((string) file_get_contents($f), true),
        glob("$app/storage/messages/*.json") ?: []
    );

    [$status, $body] = $http('/kontakt', $message(['_cms_token' => $forms->token('kontakt', time())]));
    check($status === 422 && str_contains($body, 'Wysłano bardzo szybko') && str_contains($body, 'value="Józef Żółć"'), 'zbyt szybkie wysłanie zachowuje dane');
    check($http('/kontakt', $message(['_cms_token' => (time() - 10) . '.falszywy']))[0] === 422, 'fałszywy token');
    check($http('/kontakt', $message(['consent' => '']))[0] === 422, 'wymagana zgoda');
    check($http('/kontakt', $message(['email' => 'zle']))[0] === 422, 'wymagany poprawny e-mail');
    [$status] = $http('/kontakt', $message(['_cms_extra' => 'spam']));
    check($status === 303 && $stored() === [], 'pułapka na boty: nic nie zapisano');
    $cookie = 'x=1';
    check($http('/oferta', $message())[0] === 405, 'POST tylko na podstronie z formularzem');
    $cross = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nOrigin: https://zly.example", 'content' => http_build_query($message())]]);
    file_get_contents("http://127.0.0.1:$port/kontakt", false, $cross);
    check(str_contains(http_get_last_response_headers()[0], '422') && $stored() === [], 'wysłanie z obcej strony odrzucone');

    [$status, , $headers] = $http('/kontakt', $message(['name' => "Józef\r\nBcc: ofiara@example.com"]));
    check($status === 303 && str_contains($headers, 'Location: ?sent=1#formularz'), 'przekierowanie po wysłaniu');
    clearstatcache();
    $mail = (string) @file_get_contents("$tmp/mail.eml");
    check(str_contains($mail, 'To: wlasciciel@example.com') && str_contains($mail, 'jozef@example.com') && str_contains($mail, 'Proszę o wycenę'), 'e-mail dotarł do właściciela');
    check(preg_match('/^Bcc:/mi', $mail) === 0 && preg_match('/^Reply-To: .*jozef@example\.com/msi', $mail) === 1, 'brak wstrzyknięcia nagłówków, jest Reply-To');
    check(count($stored()) === 1 && $stored()[0]['sent'] === true, 'kopia wiadomości oznaczona jako wysłana');
    [, $body] = $http('/kontakt?sent=1');
    check(preg_match('/<p class="notice success">Dziękujemy!/', $body) === 1, 'komunikat po wysłaniu');

    proc_terminate($sink);
    proc_close($sink);
    $sink = null;
    check($http('/kontakt', $message(['message' => 'bez serwera']))[0] === 303, 'awaria SMTP nie gubi wiadomości');
    check(count(array_filter($stored(), static fn(array $m): bool => !$m['sent'])) === 1, 'oznaczenie niewysłanej');
    for ($i = 0; $i < 3; $i++) {
        $http('/kontakt', $message());
    }
    [$status, $body] = $http('/kontakt', $message());
    check($status === 422 && str_contains($body, 'zbyt wiele wiadomości') && count($stored()) === 5, 'limit wiadomości z jednego IP');

    $cookie = '';
    check(!str_contains($http('/admin/?a=messages')[1], 'Józef'), 'wiadomości tylko po zalogowaniu');
    [, $body] = $http('/admin/');
    $http('/admin/?a=login', ['csrf' => $value($body, 'csrf'), 'user' => 'klient', 'password' => 'haslo-testowe-123']);
    check(str_contains($http('/admin/')[1], 'nie udało się wysłać'), 'ostrzeżenie o niewysłanych na pulpicie');
    [, $body] = $http('/admin/?a=messages');
    check(str_contains($body, 'Proszę o wycenę &lt;b&gt;') && str_contains($body, 'Nie wysłano'), 'lista wiadomości, treść escapowana');
    $id = $value($body, 'id');
    $http('/admin/?a=message_delete', ['id' => $id]);
    check(count($stored()) === 5, 'usuwanie wymaga CSRF');
    [, $body] = $http('/admin/?a=messages');
    $http('/admin/?a=message_delete', ['csrf' => $value($body, 'csrf'), 'id' => $id]);
    clearstatcache();
    check(count($stored()) === 4, 'usunięcie wiadomości');
} finally {
    if (isset($sink) && is_resource($sink)) {
        proc_terminate($sink);
        proc_close($sink);
    }
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if ($failed && is_file("$tmp/server.log")) {
        echo implode('', array_slice(file("$tmp/server.log"), -15));
        echo (string) @file_get_contents("$tmp/app/storage/logs/error.log");
    }
    removeDir($tmp);
}

echo $failed ? "$failed z $count testów nie przeszło\n" : "OK ($count testów)\n";
exit($failed ? 1 : 0);
