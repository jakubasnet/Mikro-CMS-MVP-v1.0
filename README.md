# Mikro-CMS 1.0

Mały CMS dla stron firm usługowych (onepage, landing page, strony do kilkunastu podstron).
Właściciel strony **zmienia teksty i podmienia zdjęcia w formularzach**. Nie ma edytora wizualnego i nie da się zmienić układu, stylów ani rozmiarów elementów.

- PHP bez bazy danych i bez zależności (treści w plikach JSON)
- projektant pisze zwykły HTML i oznacza edytowalne miejsca atrybutami `data-cms`
- zdjęcia są automatycznie przycinane do wymiarów z projektu
- historia zmian z cofaniem, panel po polsku, działa na telefonie
- formularz kontaktowy z wysyłką SMTP i skrzynką wiadomości w panelu

## Wymagania

PHP 8.2+ z rozszerzeniem **gd** (zalecane też **exif** – obraca zdjęcia z telefonu; dla formularza **openssl**), Apache z `mod_rewrite` i `.htaccess` albo nginx, certyfikat HTTPS.

## Uruchomienie lokalne

Przed uruchomieniem włącz rozszerzenia PHP w pliku `php.ini`:

- `gd` – wymagane do przetwarzania i przycinania zdjęć,
- `exif` – zalecane; pomaga poprawnie obracać zdjęcia z telefonu,
- `openssl` – potrzebne do bezpiecznego połączenia z serwerem pocztowym.

Na Windows, jeśli nie masz jeszcze `php.ini`, skopiuj `php.ini-development` z folderu PHP, umieść kopię obok `php.exe` i nazwij ją `php.ini`. W tym pliku usuń początkowy średnik z ustawień rozszerzeń, np. zmień `;extension=gd` na `extension=gd`. Włącz też `extension_dir = "ext"` (usuń średnik, jeśli jest zakomentowane).

Możesz sprawdzić, którego pliku konfiguracyjnego używa PHP, poleceniem `php --ini`, a załadowane rozszerzenia poleceniem `php -m`.

```powershell
php bin\cms.php user:create klient      # wypisze wylosowane hasło
php bin\cms.php check                   # sprawdzi szablony i serwer
php -S localhost:8000 -t public public\index.php
```

Strona: <http://localhost:8000/>, panel: <http://localhost:8000/admin/>.

## Nowa strona klienta

1. Skopiuj cały projekt. Usuń przykładowe pliki z `templates/` i `public/assets/`.
2. Pliki HTML włóż do `templates/` (`index.html`, `oferta.html`, …), a CSS, JS i grafiki do `public/assets/`. Nazwy: małe litery, cyfry, `-`, `_`. Adresy `/oferta` i `/oferta.html` działają tak samo. Opcjonalny `404.html` to strona błędu (używaj w niej ścieżek od `/`).
3. Oznacz edytowalne miejsca (niżej), ustaw `site_name` w `config.php`.
4. `php bin/cms.php check`, potem `user:create`.

Plik w `templates/` jest wzorcem: CMS zmienia tylko oznaczone miejsca, reszta HTML trafia do przeglądarki bez zmian (atrybuty `data-cms*` są usuwane). Zapisane treści leżą osobno, więc możesz poprawiać szablon bez utraty zmian klienta.
**Uwaga:** gdy klient już coś zmienił w danym polu, jego wersja ma pierwszeństwo przed tekstem w szablonie. Nie zmieniaj kluczy po wdrożeniu.

## Atrybuty

| Atrybut | Gdzie | Co edytuje klient |
|---|---|---|
| `data-cms="hero.title"` | element z samym tekstem (i `<br>`) | tekst |
| `data-cms-rich="about.body"` | `div`, `section`, `article` | akapity, listy, pogrubienia, linki |
| `data-cms-href="social.fb"` | `<a>` | adres linku (dla `tel:` numer, dla `mailto:` e-mail) |
| `data-cms-content="seo.description"` | `<meta>` | opis dla wyszukiwarki |
| `data-cms-img="about.photo"` | `<img>` | zdjęcie i jego opis (alt) |
| `data-cms-bg="hero.bg"` | dowolny element | zdjęcie w tle |
| `data-cms-gallery="works"` | kontener galerii | zdjęcia, opisy, podpisy |

Klucze: małe litery, cyfry, `_`, `-`, kropki. **Klucze zaczynające się od `global.` są wspólne dla wszystkich podstron** (nazwa firmy, telefon, stopka).

Dodatkowe atrybuty:

| Atrybut | Działanie |
|---|---|
| `data-cms-label="Główny nagłówek"` | nazwa pola w panelu – ustawiaj zawsze |
| `data-cms-section="Oferta"` | grupuje pola (na elemencie lub przodku) |
| `data-cms-page="Kontakt"` | na `<html>`: nazwa podstrony w panelu |
| `data-cms-max="60"` | limit znaków – chroni układ |
| `data-cms-optional` | tekst można zostawić pusty (domyślnie nie; linków nie dotyczy) |
| `data-cms-multiline` | kilkuliniowe pole tekstowe |
| `data-cms-size="1200x800"` | docelowy wymiar zdjęcia (bez tego: `width`/`height` lub wymiar pliku) |
| `data-cms-fit="contain"` | dopasuj bez przycinania (np. logo) |
| `data-cms-caption` | w elemencie galerii: edytowalny podpis |
| `data-cms-max-items="12"`, `data-cms-min-items="3"` | pozwala dodawać/usuwać zdjęcia; bez tego liczba jest stała |

### Przykłady

```html
<h1 data-cms="hero.title" data-cms-label="Nagłówek" data-cms-max="60">Tytuł</h1>

<!-- telefon: jedno pole zmienia i napis, i href -->
<a href="tel:+48600100200" data-cms="global.phone">+48 600 100 200</a>

<!-- tło: umieść url() w atrybucie style; gradient zostanie zachowany -->
<section data-cms-bg="hero.bg" data-cms-size="1920x900"
         style="background-image: linear-gradient(#0008, #0008), url('assets/hero.jpg')">

<!-- każde bezpośrednie dziecko to jedno zdjęcie; <a> do obrazka = lightbox -->
<div data-cms-gallery="works" data-cms-size="600x450" data-cms-max-items="12">
  <figure>
    <a href="assets/1.jpg"><img src="assets/1.jpg" alt="Łazienka"></a>
    <figcaption data-cms-caption>Łazienka</figcaption>
  </figure>
</div>
```

Ograniczenia szablonów:
- Wewnątrz `data-cms` nie używaj `<span>` itp. – oznacz każdy fragment osobno.
- `<picture>` i lazy loading przez `data-src` nie są obsługiwane.
- Tło zdefiniowane tylko w pliku CSS można podmienić, ale panel nie pokaże podglądu, a dodany styl inline zastąpi także gradient z CSS. Lepiej umieść `url()` w atrybucie `style`.
- Wymiary elementów ustal w CSS (np. `aspect-ratio`, `object-fit`), aby układ nie zależał od treści.
- Lightbox, który po załadowaniu strony sam buduje galerię, działa – ale JS nie może zakładać stałej liczby zdjęć.

## Formularz kontaktowy

Oznacz formularz atrybutem `data-cms-form="contact"`. Wygląd i opisy pól ustalasz w HTML, ale **nazwy pól (`name`) są stałe**:

| `name` | Element | Wymagane |
|---|---|---|
| `name` | `input` | tak |
| `email` | `input type="email"` | tak |
| `phone` | `input type="tel"` | nie (można pominąć) |
| `message` | `textarea` | tak |
| `consent` | `input type="checkbox"` | tak |

```html
<p data-cms-form-success data-cms="contact.success" hidden>Dziękujemy!</p>
<form id="formularz" data-cms-form="contact">
  <p data-cms-form-error hidden></p>
  <label>Imię<input type="text" name="name"></label>
  <label>E-mail<input type="email" name="email"></label>
  <label>Telefon<input type="tel" name="phone"></label>
  <label>Wiadomość<textarea name="message"></textarea></label>
  <label><input type="checkbox" name="consent" value="1">
    <span data-cms="contact.consent">Treść zgody</span></label>
  <button type="submit" data-cms="contact.button">Wyślij</button>
</form>
```

- `method`, `action`, ukryte zabezpieczenia i limity długości CMS dodaje sam.
- `data-cms-form-success` i `data-cms-form-error` wskazują miejsca na komunikaty (bez nich CMS doda własne). Jeśli CSS ustawia im `display`, dodaj regułę `[hidden] { display: none; }`.
- `id` formularza sprawia, że po wysłaniu strona przewinie się do niego.

### Konfiguracja wysyłki

1. W `config.php` ustaw `contact_recipient` (adres właściciela).
2. Skopiuj `storage/mail.example.php` jako `storage/mail.php` i wpisz dane skrzynki SMTP. Plik jest ignorowany przez git i niedostępny przez WWW.
3. `php bin/cms.php mail:test` wyśle wiadomość próbną.

Nadawcą (`from`) jest Twoja skrzynka, a adres osoby piszącej trafia do „Odpowiedz do”. Dla dostarczalności ustaw w domenie SPF i DKIM.

### Wiadomości i RODO

Każde zgłoszenie jest zapisywane w `storage/messages/` i widoczne w panelu (**Wiadomości**), także gdy wysyłka się nie uda. Kopie starsze niż `messages_retention_days` (domyślnie 90) są usuwane przy kolejnym zgłoszeniu lub wejściu do panelu – bez ruchu na stronie pozostają na dysku do tego czasu.
Właściciel strony jest administratorem danych: treść zgody i politykę prywatności trzeba dopasować do jego firmy. Przykładowy tekst zgody nie jest poradą prawną.

## Instrukcja dla właściciela strony

1. Wejdź na `twojastrona.pl/admin/` i zaloguj się.
2. Wybierz podstronę (albo **Elementy wspólne**: telefon, e-mail, stopka).
3. **Teksty**: popraw i kliknij **Zapisz zmiany**. W dłuższych opisach: pusta linia = nowy akapit, `- ` na początku = lista.
4. **Zdjęcia**: wybierz plik (JPG, PNG, WebP), wskaż co ma zostać w kadrze, kliknij **Zapisz**.
5. Coś poszło nie tak? Zakładka **Cofnij zmiany**.
6. Zgłoszenia z formularza znajdziesz w kafelku **Wiadomości**.

## Wdrożenie

1. Wgraj pliki na serwer **bez** `.git` i `tests/`.
2. Ustaw katalog domeny na **`public/`**. Jeśli hosting na to nie pozwala, wgraj całość do katalogu domeny – główny `.htaccess` przekieruje ruch do `public/`.
3. Katalogi `storage/` i `public/uploads/` muszą być zapisywalne przez PHP.
4. Włącz HTTPS i odkomentuj przekierowanie w `public/.htaccess`.
5. Konto: przez SSH (`php bin/cms.php user:create klient`) albo utwórz je lokalnie i wgraj `storage/users.json`.
6. Formularz: ustaw `contact_recipient`, utwórz `storage/mail.php` i wyślij test.
7. Sprawdź w przeglądarce, że `/storage/users.json` i `/config.php` **nie** pokazują zawartości.

nginx (katalog `root` wskazuje na `public/`):

```nginx
client_max_body_size 14m;
index index.php;
location / { try_files $uri $uri/ /index.php?$query_string; }
location ^~ /uploads/ {
    location ~ "^/uploads/[a-f0-9]{32}\.(webp|jpg|png)$" { add_header X-Content-Type-Options nosniff; }
    return 404;
}
location ~ /\. { deny all; }
location ~ ^/(index\.php|admin/index\.php)$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
location ~ \.php$ { return 404; }
```

**Kopia zapasowa:** `storage/content/`, `storage/users.json`, `storage/mail.php`, `public/uploads/` (oraz `templates/` i `public/assets/`). `storage/messages/` zawiera dane osobowe – jeśli je kopiujesz, objmij kopie tym samym okresem przechowywania.

## Zabezpieczenia

| Zagrożenie | Ochrona |
|---|---|
| Zgadywanie haseł | bcrypt, min. 12 znaków, 5 prób / 15 min na IP, 20 na login, log `storage/logs/security.log` |
| XSS | klient nie wpisuje HTML; wszystko jest escapowane; linki tylko http(s), mailto, tel, względne; CSP w panelu |
| CSRF | token w każdym formularzu, ciasteczko `SameSite=Strict` |
| Przejęcie sesji | `HttpOnly`, `Secure`, nowe ID po logowaniu, wygasanie, wylogowanie innych sesji po zmianie hasła |
| Złośliwe pliki | tylko JPG/PNG/WebP, każdy zapisywany od nowa pod losową nazwą, PHP w `uploads/` zablokowane |
| Path traversal / dostęp do plików | nazwy stron z listy szablonów, dane poza katalogiem publicznym |
| SQL injection | brak bazy danych |
| Clickjacking | `X-Frame-Options`, `frame-ancestors` |
| Spam z formularza | pole-pułapka, podpisany znacznik czasu (min. 3 s), 5 wiadomości / godz. na IP i 100 / dobę łącznie |
| Wysyłanie formularza z obcych stron, wstrzykiwanie nagłówków e-mail | sprawdzanie `Origin`, pola jednoliniowe bez znaków nowej linii, zwykły tekst w e-mailu |

Nie obejmuje: 2FA ani ochrony przed DDoS. Filtry antyspamowe zatrzymują proste boty; przy uporczywym spamie potrzebna będzie CAPTCHA. Aktualizuj PHP na hostingu oraz PHPMailer w `src/vendor/phpmailer/` (dołączona wersja 7.5.3, licencja LGPL 2.1). Po zablokowaniu logowania: `php bin/cms.php unlock`.

Za proxy kończącym HTTPS (np. niektóre konfiguracje CDN) PHP może nie widzieć HTTPS i panel odmówi dostępu – skonfiguruj serwer tak, by ustawiał `HTTPS=on`.

Publiczne CSP jest celowo łagodne, żeby nie psuć skryptów i map na stronach klientów; zaostrz je w `config.php` (`public_csp`) dla konkretnego projektu.

## Testy

```powershell
php tests\run.php
```

Testy działają na tymczasowej kopii projektu i nie ruszają treści. Zakładają przykładowe szablony z tego repozytorium – uruchamiaj je po zmianach w kodzie CMS. Na stronie klienta z własnymi szablonami używaj `php bin/cms.php check`.
