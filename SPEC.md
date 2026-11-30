# Todo — zadanie projektu

Jednoduchá webová todo aplikácia ako náhrada Microsoft To Do (aplikácie končia 30. 6. 2027). Desktop aj telefón (PWA), osobné použitie, bez citlivých dát. Repozitár je **verejný**, preto platia pravidlá z časti 7 a 10.

V dokumente sú placeholdery: `todo.example.org` je adresa nasadenej aplikácie a `<doména>` je hlavná doména hostingu. Skutočné hodnoty (doména, cesty, prístupové údaje) sú iba v `config/config.php` (mimo gitu) a v nastaveniach hostingu, nikdy v repozitári.

## 1. Pevné rozhodnutia

| Oblasť | Rozhodnutie |
|---|---|
| Hosting | Websupport (zdieľaný hosting, SSH), subdoména `todo.example.org`, len HTTPS |
| Backend | PHP 8.6, bez frameworku, minimum závislostí (Composer nie je potrebný; ak by sa predsa pridal, `vendor/` musí byť súčasťou nasadenia a závislosti musia mať zdôvodnenie) |
| Databáza | PostgreSQL 18.7, PDO `pgsql`, výhradne prepared statements |
| Frontend | vanilla JS (ES moduly) + vlastné CSS, **bez build kroku**, bez CDN a externých fontov |
| Nasadenie | na hostingu iba `git pull`; všetko potrebné musí byť v repozitári (na serveri sa nič nebuilduje) |
| Repozitár | **verejný** git (GitHub); tajomstvá nikdy v gite, pozri časti 7 a 10 |
| Jazyk UI | slovenčina (texty na jednom mieste, nie rozhádzané po kóde) |
| Používatelia | jeden alebo málo používateľov; žiadna verejná registrácia |

## 2. Funkcie

| Funkcia | Fáza |
|---|---|
| Viac zoznamov: vytvoriť, premenovať, zmazať, zmeniť poradie | MVP |
| Položky: pridať (Enter / jeden dotyk), odškrtnúť, upraviť, zmazať | MVP |
| Zobrazenie hotových položiek (skryť/zobraziť), „späť“ po zmazaní alebo odškrtnutí | MVP |
| Poznámka k položke, termín (dátum) | MVP (jednoduché) |
| Zmena poradia položiek (drag & drop alebo tlačidlá) | MVP |
| Prihlásenie, dlhá session, odhlásenie (aj zo všetkých zariadení) | MVP |
| PWA: manifest, ikony, service worker pre statické súbory, inštalácia na plochu | MVP |
| Export celej databázy do JSON | MVP |
| Import z exportu Microsoft To Do | neskôr (po zverejnení formátu exportu) |
| Dnešný deň / dôležité / opakovanie / kroky v položke | neskôr |
| Offline zápis s frontou a synchronizáciou | neskôr |
| Passkeys (WebAuthn), TOTP | neskôr |

## 3. Dátový model

Všetky časy `timestamptz` v UTC, ID `bigint generated always as identity`, kódovanie UTF-8.

| Tabuľka | Stĺpce a obmedzenia |
|---|---|
| `users` | `id`, `username` (unique), `password_hash`, `created_at` |
| `sessions` | `id`, `user_id` → users (cascade), `token_hash` (unique, SHA-256), `created_at`, `last_used_at`, `expires_at`, `user_agent` |
| `lists` | `id`, `user_id` → users (cascade), `name`, `position` (double precision), `created_at`, `updated_at`, `deleted_at` |
| `tasks` | `id`, `list_id` → lists (cascade), `title`, `note`, `done` (bool), `done_at`, `due_date` (date, null), `position` (double precision), `created_at`, `updated_at`, `deleted_at` |
| `login_attempts` | `id`, `ip`, `username`, `attempted_at`, `success` |
| `schema_migrations` | `version`, `applied_at` |

- Poradie: zlomkové `position` (vloženie medzi dve položky = priemer), občas prečíslovanie.
- Mazanie: soft delete (`deleted_at`), trvalé čistenie cronom po 30 dňoch.
- Indexy: `tasks(list_id, position)`, `lists(user_id, position)`, `sessions(token_hash)`, `login_attempts(ip, attempted_at)`.
- Migrácie: `migrations/NNN_nazov.sql`, spúšťa `bin/migrate.php`, každá v transakcii, opakovateľne bezpečné.
- Zoradenie textov podľa slovenčiny: ak je v databáze dostupná ICU collation `sk-SK-x-icu`, použiť ju pre `name` a `title`; inak zoradiť v aplikácii.

## 4. API (návrh)

JSON pod `/api/`, všetky zmeny cez POST/PATCH/DELETE s hlavičkou `X-CSRF-Token`; správne HTTP kódy a jednotný tvar chyby `{"error": {"code", "message"}}`.

| Endpoint | Účel |
|---|---|
| `POST /api/login`, `POST /api/logout`, `POST /api/logout-all`, `GET /api/me` | autentifikácia |
| `GET/POST /api/lists`, `PATCH/DELETE /api/lists/{id}` | zoznamy |
| `GET/POST /api/lists/{id}/tasks`, `PATCH/DELETE /api/tasks/{id}` | položky |
| `POST /api/tasks/{id}/restore`, `POST /api/lists/{id}/restore` | vrátenie zmazaného |
| `GET /api/export` | JSON export všetkých dát prihláseného používateľa |
| `GET /healthz` | kontrola dostupnosti (aj DB); vracia len „ok“/chybu, bez verzií a ďalších údajov o prostredí |

Každý dotaz filtruje podľa `user_id` prihláseného používateľa (používateľ A nesmie nikdy vidieť ani meniť dáta používateľa B). Dynamické odpovede sa posielajú s `Cache-Control: no-store`.

## 5. Nefunkčné požiadavky

| Oblasť | Požiadavka |
|---|---|
| Heslá | `password_hash` s Argon2id (ak nie je v PHP dostupné, bcrypt); min. dĺžka hesla 12 |
| Session | náhodný token 32 B (`random_bytes`), v DB iba SHA-256 hash; platnosť 60 dní s posúvaním pri použití; cookie `__Host-` prefix, `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, bez `Domain` |
| Prihlasovanie | rate limit podľa IP a používateľského mena, rovnaká odpoveď pri neznámom mene aj zlom hesle; konštantný čas porovnania |
| Účty | žiadna registrácia; `bin/create-user.php`, `bin/reset-password.php` (CLI) |
| CSRF | token viazaný na session + kontrola `Origin`/`Host` + `SameSite` |
| XSS | výstup vždy escapovať, v JS `textContent`, nikdy `innerHTML` s používateľskými dátami |
| Hlavičky | HSTS, prísna CSP (`default-src 'self'`, bez inline skriptov), `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `frame-ancestors 'none'`, `Permissions-Policy` |
| Vstupy | validácia na serveri (dĺžky, typy), limit veľkosti požiadavky, limity počtu zoznamov a položiek |
| SQL | iba prepared statements, žiadne skladanie SQL z reťazcov; DB používateľ len pre túto aplikáciu |
| Tajomstvá | konfigurácia v `config/config.php` (v `.gitignore`, v repozitári len `config.example.php` s fiktívnymi hodnotami), mimo `public/`, práva 600; v kóde, testoch, fixtúrach ani dokumentácii žiadne skutočné domény, IP, heslá ani cesty |
| Chybové výstupy | hosting má predvolene `display_errors=1` a prázdny `error_log`, preto ich aplikácia nastaví sama (`display_errors=0`, `error_log` do `var/log/` v adresári aplikácie, rotácia); žiadne heslá ani tokeny v logoch; používateľovi len všeobecné chybové hlásenie |
| Dizajn | mobile-first, flexbox/grid, relatívne jednotky, tmavý režim (`prefers-color-scheme`), `safe-area-inset`, dotykové plochy ≥ 44 px, kontrast WCAG AA |
| Prístupnosť | sémantické HTML (`button`, `label`, `input`), ovládanie klávesnicou, viditeľný fokus, skratky (napr. `n` = nová položka) |
| UX | optimistické UI (zmena hneď, uloženie na pozadí), stavy: prázdny zoznam, načítavanie, chyba spojenia; pri zlyhaní jasné hlásenie a možnosť zopakovať |
| PWA | `manifest.json`, ikony (192/512, maskable), `theme-color`, service worker iba pre statické súbory (aplikačné dáta sa necachujú), verzia cache pri každom nasadení |
| Čas | ukladať UTC, zobrazovať v lokálnom čase (Europe/Bratislava), „dnes/zajtra“ podľa lokálneho dňa |
| Stabilita | transakcie pri viacerých zápisoch, idempotentné operácie, ošetrený výpadok siete na klientovi |
| Testy | automatické testy aspoň pre auth, oprávnenia medzi používateľmi, CRUD a migrácie (len s fiktívnymi dátami); manuálne testy na desktope, Androide a iPhone (Safari) |

## 6. Štruktúra repozitára

```
public/            # jediný webroot: index.php, api.php (front controller), assets/, sw.js, manifest.json
src/               # PHP kód (Auth, Db, Router, Controllers, ...)
config/            # config.example.php (skutočný config.php je v .gitignore)
migrations/        # NNN_*.sql
bin/               # migrate.php, create-user.php, reset-password.php, backup.sh, deploy.sh, purge.php
tests/
docs/              # runbook (nasadenie, záloha, obnova)
var/               # logy a dočasné súbory (celé v .gitignore, okrem .gitkeep)
.githooks/         # pre-commit kontrola tajomstiev (gitleaks)
.gitignore  LICENSE  README.md  SECURITY.md  SPEC.md
```

Minimálny `.gitignore`: `config/config.php`, `.env*`, `var/*` (okrem `.gitkeep`), `*.log`, `*.sql`, `*.dump`, `*.bak`, `overenie*.php`, `check*.php`, `phpinfo*.php`, `vendor/` (ak sa nepoužije), súbory editorov a operačného systému. Vo `public/` nesmú byť žiadne diagnostické skripty ani `phpinfo`.

Repozitár sa klonuje priamo do `~/<doména>/sub/todo/` (celý repozitár je v tomto adresári, vrátane `.git`). Document root subdomény sa vo WebAdmine nastaví na `/<doména>/sub/todo/public`, takže cez web je dostupné iba `public/`; `src/`, `config/`, `bin/`, `migrations/`, `tests/`, `docs/`, `var/` a `.git` sú mimo dosahu URL. Každý nový adresár v `~/<doména>/` a `~/<doména>/sub/` automaticky vytvorí subdoménu, preto sa tam nesmú vytvárať žiadne ďalšie adresáre (logy a dočasné súbory patria do `var/`, zálohy mimo adresára `<doména>/`, napr. `~/todo-backups/`). Cesty v kóde vždy relatívne k `__DIR__`, lebo shell a web majú rôzne absolútne cesty.

## 7. Nasadenie, prevádzka a verejný repozitár

| Oblasť | Požiadavka |
|---|---|
| Deploy | `bin/deploy.sh` na hostingu: `git pull --ff-only` → `php bin/migrate.php` → zvýšenie verzie cache pre service worker → kontrola `/healthz`; pri chybe jasné hlásenie, bez polovičatého stavu |
| Git | jedna vetva `main` pre ostrý server, tagy pre verzie; keďže je repozitár verejný, server ho sťahuje cez `https://` bez prístupových údajov |
| Prostredia | lokálny vývoj (vlastná DB) a ostrý server, rozdiel iba v `config.php` |
| Zálohy | denný `pg_dump -Fc` s klientom verzie 18 (na hostingu je `pg_dump` 14, nepoužiteľný pre PG18, preto zálohovať zo správcovho zariadenia s libpq 18) uložený mimo servera; rotácia (napr. 14 denných + 8 týždenných); **overený postup obnovy** v `docs/`; zálohy nikdy v gite |
| Export | JSON export v aplikácii ako druhá poistka |
| Monitoring | externá kontrola `/healthz`; upozornenie na blížiaci sa koniec platnosti certifikátu |
| Údržba | cron `bin/purge.php` (čistenie starých sessions, login_attempts, zmazaných položiek) |
| DNS/TLS | A záznam pre subdoménu, platný certifikát, presmerovanie z HTTP, HSTS zapnúť až po overení |
| Dokumentácia | README: lokálne spustenie, nasadenie, záloha, obnova, reset hesla (všeobecne, bez skutočných hodnôt) |
| Verejný repozitár: tajomstvá | `.gitignore` a `config.example.php` už v prvom commite; pre-commit hook s `gitleaks` (`git config core.hooksPath .githooks`); na GitHube zapnúť secret scanning a push protection; ak sa tajomstvo dostane do gitu, okamžite ho zmeniť (história je trvalá) |
| Verejný repozitár: účet | 2FA (ideálne passkey), žiadni cudzí spolupracovníci, `git pull --ff-only` na serveri |
| Verejný repozitár: ostatné | `LICENSE` (návrh MIT; potvrdí vlastník), `SECURITY.md` s kontaktom na nahlásenie zraniteľností; bezpečnosť aplikácie nesmie závisieť od utajenia kódu |

## 8. Prostredie hostingu (Websupport)

Zistenia z overení; konkrétne cesty, mená a prístupové údaje nie sú súčasťou repozitára.

| Oblasť | Zistenie |
|---|---|
| PHP | 8.6.0 pre web (`fpm-fcgi`, Apache 2.4) aj CLI (`/usr/bin/php8.6`) |
| Rozšírenia | `pdo_pgsql`, `sodium`, `mbstring`, `intl`, `openssl`, `curl`; `PASSWORD_ARGON2ID` je dostupné |
| Composer, Git | Composer 2.x a Git 2.34 sú dostupné (Composer aplikácia nepotrebuje) |
| Document root | každý adresár v `<doména>/sub/` automaticky vytvorí subdoménu; repozitár sa klonuje do `sub/todo/` a vo WebAdmine (Pokročilá konfigurácia → Web → Služby → upraviť službu → Pokročilé nastavenia → Vlastný koreňový adresár) sa nastaví `/<doména>/sub/todo/public`; zmena sa prejaví za pár minút; žiadny iný adresár v `sub/` nesmie vzniknúť (iný názov by vytvoril ďalšiu subdoménu a mohol vystaviť obsah repozitára); alternatívy (symlink, `.htaccess`) sú len plán B |
| Cesty | shell a aplikačný server majú rôzne absolútne cesty, preto v kóde iba cesty relatívne k `__DIR__` |
| PHP-FPM (web) | `open_basedir` je široký, zápis do adresárov aplikácie (napr. `var/`) funguje; `memory_limit` 512M, `max_execution_time` 600; `display_errors=1` a prázdny `error_log` (aplikácia ich nastaví sama) |
| HTTPS | funguje; „Presmerovať na HTTPS“ je v nastaveniach služby zapnuté (overený `301` redirect z HTTP na HTTPS); HSTS sa zapína cez `app.hsts_enabled` v `config/config.php` |
| HTTP Cache | ukladá na 10 minút do RAM iba statické súbory (`.css`, `.js`, `.jpg`, `.jpeg`, `.png`, `.gif`, `.swf`), PHP a JSON sa necachujú; počas vývoja vypnúť, neskôr voliteľne zapnúť (statické súbory verzovať názvom, napr. `app.<hash>.js`, nie query stringom, a počítať s oneskorením aktualizácie `sw.js`) |
| Databáza z webu | PostgreSQL 18.7, UTF8, `en_US.utf8`; funguje `localhost` aj verejný názov DB servera z WebAdminu, v oboch prípadoch **bez SSL** (`sslmode=verify-full` zlyhá s „server does not support SSL“); používateľ môže vytvárať objekty v schéme `public` |
| Databáza zo shellu/cronu | overené v Etape 0: verejný názov DB servera so `sslmode=verify-full` a `sslrootcert=/etc/ssl/certs/ca-certificates.crt` funguje priamo z hostingu (`bin/migrate.php` a `bin/deploy.sh` prešli) |
| `pg_dump` na serveri | verzia 14, na PG18 nepoužiteľný |
| Cron | nastavuje sa cez admin rozhranie Websupportu; v príkazoch používať `/usr/bin/php8.6` |
| `.htaccess` | overené v Etape 0: `mod_rewrite` aj `mod_headers` fungujú; na PHP odpovediach pridáva hlavičky PHP, preto `.htaccess` obmedzuje `mod_headers` len na statické súbory |

### Konfigurácia pripojenia k DB

`config/config.php` má pripojenie rozdelené na web a CLI, pretože nastavenia SSL sa líšia:

| Kontext | host | sslmode |
|---|---|---|
| Web (PHP-FPM) | `localhost` (alebo verejný názov DB servera) | `disable` |
| CLI na hostingu (migrácie, purge, cron) | verejný názov DB servera, port 5432 | `verify-full`; ak zlyhá, agent navrhne alternatívu |
| Zariadenie správcu (zálohy, ručné zásahy) | cez `~/.pg_service.conf` | `verify-full`, `sslrootcert=system` |

Aplikácia nesmie spadnúť, ak sa SSL zmení. Chybu pripojenia loguje a používateľovi ukáže len všeobecné hlásenie.

## 9. Etapy

| Etapa | Obsah | Hotovo keď |
|---|---|---|
| 0 | `.gitignore`, `LICENSE` (po potvrdení), `README.md`, `SECURITY.md`, pre-commit hook, skeleton, router, DB vrstva, migrácie, `config.example.php`, `healthz`, deploy skript | prázdna appka beží na subdoméne, `git pull` + deploy funguje, `curl -I` na `/.git/config`, `/config/config.example.php`, `/src/`, `/bin/` a `/var/` vracia 404, v repozitári nie je žiadne tajomstvo |
| 1 | auth (login, session, odhlásenie, rate limit, CLI na účty), CSRF, bezpečnostné hlavičky | prihlásenie drží 60 dní, testy na oprávnenia prechádzajú |
| 2 | zoznamy a položky (API + UI), poradie, zmazanie a vrátenie, export | plná základná funkčnosť na desktope aj telefóne |
| 3 | PWA, tmavý režim, prístupnosť, doladenie UX, zálohy, monitoring, runbook | inštalovateľné na plochu, overená obnova zo zálohy |
| 4 | import z Microsoft To Do (po zverejnení exportu) | import prebehol na kópii a potom na ostrých dátach |
| Neskôr | offline fronta, passkeys/TOTP, termíny a opakovanie, kroky | podľa potreby |

## 10. Pravidlá pre agenta

- Rozhodnutia z časti 1 nemeň bez opýtania; ak niečo na hostingu nejde, najprv to napíš a navrhni alternatívu.
- Repozitár je verejný: do gitu nikdy nepatria tajomstvá, hesla, skutočný `config.php`, skutočná doména, IP adresy, cesty z hostingu ani dumpy databázy. Skontroluj `.gitignore` v prvom commite a pred každým commitom over, že nepridávaš nič z tohto zoznamu.
- V kóde, testoch, fixtúrach a dokumentácii používaj fiktívne hodnoty (`todo.example.org`, `user@example.org`, vymyslené heslá len v testoch a len ako testovacie).
- Diagnostické skripty (napr. kontrola DB) nikdy nedávaj do `public/` ani do gitu; ak ich treba, sú dočasné, bez prístupových údajov v kóde a po použití sa mažú.
- Nepridávaj závislosti (PHP ani JS) bez zdôvodnenia; uprednostni štandardnú knižnicu.
- Malé, opakovateľné commity; každá zmena schémy je nová migrácia (nikdy nemeň už nasadenú migráciu).
- Ku každej funkcii patrí test a krátka poznámka v dokumentácii.
- Bezpečnostné požiadavky z časti 5 sú povinné, nie voliteľné; pri odchýlke ju explicitne označ. Predpokladaj, že útočník vidí celý kód.
- Pred každou etapou stručne napíš plán, po nej zhrň, čo sa zmenilo a čo treba overiť na hostingu.
