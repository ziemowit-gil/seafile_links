# seafile_links: Nextcloud i Seafile w oknie pisania wiadomości Roundcube

Wtyczka dodaje w oknie pisania wiadomości przycisk **„Z chmury”** (pasek narzędzi i obok „Dodaj plik” w sekcji załączników). Otwiera okno z plikami z chmury, z przełącznikiem źródeł: **Nextcloud** (WebDAV i udostępnianie OCS) oraz **Seafile** (REST API). Wybrany plik można:

- **wstawić jako link**: wtyczka tworzy link udostępniania (ważność w dniach, opcjonalne hasło) i wstawia go w miejscu kursora, w HTML jako `<a href>`, w trybie tekstowym jako `nazwa: adres`;
- **dołączyć jako załącznik**: plik jest pobierany na serwer Roundcube i trafia na listę załączników jak zwykły plik.

W oknie można też wgrać plik z dysku do bieżącego folderu („Wgraj tutaj”, bez nadpisywania: zajęta nazwa dostaje „ (2)”). Ostatnie źródło i sposób (link albo załącznik) przeglądarka zapamiętuje.

Wymagania: Roundcube 1.6 lub nowszy (sprawdzone na 1.7.1), PHP 8.2+, rozszerzenia `curl`, `json`, `mbstring`, Seafile 7+ (API `api2` i `api/v2.1`), Nextcloud 16+ (Login Flow v2).

## Instalacja

1. Skopiuj katalog do `plugins/seafile_links/` w Roundcube (albo `composer require feer/seafile_links`).
2. Włącz wtyczkę w `config/config.inc.php`:

   ```php
   $config['plugins'][] = 'seafile_links';
   ```

3. Ustaw opcje (niżej) w `config/config.inc.php` albo w `plugins/seafile_links/config.inc.php` (skopiuj z `config.inc.php.dist`).

## Konfiguracja

```php
// Atlas (Nextcloud) i Seafile, w tej kolejności
$config['seafile_sources'] = ['nextcloud', 'seafile'];
$config['seafile_nextcloud_url'] = 'https://cloud.example.org';
$config['seafile_nextcloud_label'] = 'Atlas';

// Wspólny serwer Seafile; użytkownik podaje tylko login albo token
$config['seafile_url'] = 'https://seafile.example.org';
```

| Opcja | Domyślnie | Opis |
|---|---|---|
| `seafile_sources` | `['seafile']` | Źródła w oknie, w tej kolejności: `nextcloud`, `seafile`. |
| `seafile_nextcloud_url` | `''` | Adres Nextcloud. Bez niego źródło `nextcloud` się nie pokazuje. |
| `seafile_nextcloud_label` | `'Nextcloud'` | Nazwa źródła w oknie, np. „Atlas”. |
| `seafile_nextcloud_app_name` | `''` | Nazwa hasła aplikacji (urządzenia) tworzonego w Nextcloud. Pusta: „Roundcube (host)”. |
| `seafile_nextcloud_login_pref` | `'nextcloud_login'` | Preferencja z loginem Nextcloud w formacie wtyczki nextcloud_attachments (jedno połączenie dla obu wtyczek, zapis jawny). Pusty napis: własna preferencja, szyfrowana des_key. |
| `seafile_label` | `'Seafile'` | Nazwa źródła Seafile w oknie. |
| `seafile_url` | `''` | Adres serwera Seafile dla wszystkich. Pusty: każdy podaje własny adres w Ustawieniach albo przy logowaniu. |
| `seafile_allowed_hosts` | `[]` | Hosty dozwolone jako własny serwer użytkownika (gdy `seafile_url` jest pusty). Warto ograniczyć, bo serwer Roundcube łączy się z podanym adresem. |
| `seafile_allow_http` | `false` | Zezwala na adresy `http://`. |
| `seafile_default_expire_days` | `14` | Domyślna ważność linku w dniach, `0` = bez wygaśnięcia. |
| `seafile_default_mode` | `'link'` | Domyślny sposób: `link` albo `attachment`. |
| `seafile_max_attachment_size` | `'25M'` | Największy plik pobierany jako załącznik. Dodatkowo obowiązuje miejsce, które zostało w `max_message_size`. |
| `seafile_timeout` | `30` | Limit czasu wywołań API w sekundach (pobieranie i wgrywanie dostają więcej). |
| `seafile_verify_ssl` | `true` | Weryfikacja certyfikatu TLS Seafile. |

## Połączenie konta

**Nextcloud:** przycisk „Połącz z …” w oknie uruchamia Login Flow v2. Otwiera się okno chmury (działa też logowanie jednokrotne, np. przez Logto), użytkownik zatwierdza dostęp, a wtyczka zapisuje login i hasło aplikacji. Hasło aplikacji usuwa się w Nextcloud: Ustawienia → Bezpieczeństwo → Urządzenia i sesje. Gdy Nextcloud je odrzuci (401), okno znów proponuje połączenie.

**Seafile:** użytkownik łączy konto na jeden z dwóch sposobów:

- w oknie „Z chmury” loginem i hasłem Seafile (obsługa kodu 2FA): wtyczka wywołuje `POST /api2/auth-token/` i zapisuje **tylko token**, hasła nigdzie nie zapisuje;
- w **Ustawienia → Preferencje → Tworzenie wiadomości → Chmura Seafile**, wklejając token API (oraz adres serwera, jeśli nie ma wspólnego).

Token jest szyfrowany kluczem `des_key` Roundcube (`rcmail::encrypt()`) i zapisany w preferencjach użytkownika (`seafile_user_token`, `seafile_user_url`). Gdy Seafile odrzuci token (401), wtyczka go usuwa i okno znów proponuje logowanie. Żeby zablokować zmianę, dopisz nazwy preferencji do `dont_override`.

## Bezpieczeństwo

- Przeglądarka nie dostaje tokenu: wszystkie wywołania idą przez akcje wtyczki (`plugin.seafile_browse`, `plugin.seafile_share`, `plugin.seafile_attach`, `plugin.seafile_upload`, `plugin.seafile_auth`), które sprawdzają token CSRF Roundcube (`check_request()`).
- `repo_id` i ścieżki są walidowane (UUID, bez `..`), nazwy plików czyszczone ze znaków sterujących.
- Interfejs buduje DOM przez `textContent`, a HTML wstawiany do edytora jest escapowany.
- Plik tymczasowy załącznika jest usuwany, gdy magazyn załączników (np. `database_attachments`) skopiował go u siebie albo dołączenie się nie powiodło; przy `filesystem_attachments` zostaje jako plik załącznika i Roundcube usuwa go razem z wiadomością.

## Dostępność

Okno to `<dialog>` z `aria-modal`, `aria-labelledby`, pułapką fokusu, zamykaniem klawiszem Escape i powrotem fokusu na przycisk. Komunikaty o ładowaniu i błędach idą przez `aria-live="polite"`, okruszki mają `aria-current`, przyciski mają co najmniej 44 px wysokości, widoczny fokus i kontrast zgodny z WCAG 2.2 AA (także w trybie ciemnym Elastic).

## Licencja

GPL-3.0-or-later
