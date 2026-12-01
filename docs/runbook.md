# Prevádzkový runbook

Všetky domény, cesty a prihlasovacie údaje v tomto dokumente sú fiktívne (`todo.example.org`, `<doména>`, `db.example.org`). Skutočné hodnoty patria výlučne do `config/config.php` (mimo gitu) a nastavení hostingu.

## 1. Prvé nasadenie na zdieľaný hosting

1. Klonuj verejný repozitár cez HTTPS priamo do adresára subdomény:
   ```bash
   git clone https://github.com/<owner>/<repo>.git ~/<doména>/sub/todo
   ```
   > **Dôležité:** V `~/<doména>/` ani `~/<doména>/sub/` nevytváraj žiadne ďalšie adresáre (každý adresár automaticky vytvára novú subdoménu).

2. V administrácii hostingu nastav vlastný koreňový adresár (Document Root) subdomény `todo.example.org` na:
   ```text
   /<doména>/sub/todo/public
   ```
   A zapni presmerovanie HTTP na HTTPS.

3. Vytvor lokálnu konfiguráciu a nastav prísne oprávnenia:
   ```bash
   cd ~/<doména>/sub/todo
   cp config/config.example.php config/config.php
   chmod 600 config/config.php
   ```
   Vyplň v `config/config.php` sekciu `db.web` (web kontext, `sslmode => 'disable'`) a `db.cli` (CLI/cron kontext, verejný názov DB servera, `sslmode => 'verify-full'`).

4. Spusti migrácie:
   ```bash
   /usr/bin/php8.6 bin/migrate.php
   ```
   *Poznámka:* Ak CLI pripojenie so `sslmode=verify-full` na hostingu zlyhá (napr. server nepodporuje SSL ani na verejnom názve), skript vypíše zrozumiteľnú diagnostiku. V takom prípade možno migrácie spúšťať zo správcovho zariadenia alebo upraviť `db.cli.sslmode` podľa podpory servera.

5. Over bezpečnosť a funkčnosť zvonka:
   ```bash
   curl -i https://todo.example.org/healthz
   curl -I https://todo.example.org/.git/config
   curl -I https://todo.example.org/config/config.example.php
   curl -I https://todo.example.org/src/bootstrap.php
   curl -I https://todo.example.org/bin/migrate.php
   curl -I https://todo.example.org/var/log/.gitkeep
   ```
   `/healthz` musí vrátiť `200 OK` s JSON `{"status":"ok"}`. Všetky ostatné cesty mimo `public/` musia vrátiť `404`.

## 2. Bežné nasadenie (aktualizácia)

```bash
cd ~/<doména>/sub/todo
./bin/deploy.sh
```

Skript `bin/deploy.sh` vykoná v presnom poradí:
1. Overí čistotu pracovného stromu a stiahne zmeny (`git pull --ff-only`).
2. Spustí databázové migrácie (`bin/migrate.php`).
3. Zapíše novú verziu cache pre Service Worker do gitignorovaného súboru `var/cache-version`.
4. Overí dostupnosť aplikácie a databázy cez `/healthz` (ak je nastavené `app.healthcheck_url` alebo `HEALTHZ_URL`).

Pri zlyhaní ktoréhokoľvek kroku sa skript okamžite zastaví s nenulovým návratovým kódom a jasným hlásením.

## 3. Zálohovanie databázy (PostgreSQL 18)

Na zdieľanom hostingu je len starší `pg_dump` (v14), ktorý nie je kompatibilný s PostgreSQL 18. Zálohy sa preto robia zo správcovho zariadenia s klientom PostgreSQL 18 (`libpq` 18) a ukladajú sa mimo webového adresára (napr. `~/todo-backups/`).

Konfigurácia v `~/.pg_service.conf` na správcovom zariadení (práva `600`, nikdy v gite):

```ini
[todo-prod]
host=db.example.org
port=5432
dbname=todo_app
user=todo_user
sslmode=verify-full
sslrootcert=system
```

Vytvorenie zálohy cez skript `bin/backup.sh` (overí verziu `pg_dump` ≥ 18, overí archív cez `pg_restore --list` a automaticky rotuje 14 denných + 8 týždenných záloh):

```bash
./bin/backup.sh --service=todo-prod --dir="$HOME/todo-backups"
```

Zálohy sa ukladajú s právami `600` do `~/todo-backups/daily/` a `~/todo-backups/weekly/`.

Ako druhú zálohu používateľských dát možno kedykoľvek v aplikácii použiť tlačidlo **Export JSON** (`GET /api/export`), ktoré stiahne všetky aktívne zoznamy, položky aj obsah koša prihláseného používateľa.

## 4. Obnova zo zálohy (overený postup)

Obnovu najprv vždy otestuj do novej/prázdnej lokálnej databázy:

```bash
createdb todo_restore_test
pg_restore --clean --if-exists --no-owner --no-privileges -d todo_restore_test ~/todo-backups/daily/todo-YYYYMMDDTHHMMSSZ.dump
psql -d todo_restore_test -c "SELECT version, applied_at FROM schema_migrations ORDER BY version;"
psql -d todo_restore_test -c "SELECT count(*) FROM users; SELECT count(*) FROM lists; SELECT count(*) FROM tasks;"
```

Po overení v testovacej databáze možno rovnaký príkaz `pg_restore` použiť proti cieľovej databáze (s vhodným `service=`).
*(Postup `pg_dump -Fc` → `pg_restore` do čistej databázy bol lokálne overený proti PostgreSQL 18.)*

## 5. Správa účtov, reset hesla a údržba (cron)

Verejná registrácia nie je povolená. Účty sa vytvárajú a heslá sa menia cez SSH/CLI (minimálna dĺžka hesla je 12 znakov; heslo sa nikdy neuvádza ako parameter príkazového riadku):

```bash
cd ~/<doména>/sub/todo

# Vytvorenie nového účtu
/usr/bin/php8.6 bin/create-user.php user@example.org

# Zmena hesla existujúceho účtu (automaticky zruší všetky aktívne sessions používateľa)
/usr/bin/php8.6 bin/reset-password.php user@example.org
```

Pravidelná údržba databázy cez cron (odporúčané raz denne, napr. o 03:30):

```bash
/usr/bin/php8.6 ~/<doména>/sub/todo/bin/purge.php
```

Skript vymaže expirované `sessions`, staré záznamy v `login_attempts` a soft-deleted `lists`/`tasks` staršie ako 30 dní (`security.purge_retention_days`).

## 6. Monitoring a PWA

Kontrolu dostupnosti (`/healthz` + platnosť TLS certifikátu min. 14 dní dopredu) možno spúšťať z externého stroja alebo monitorovacej služby:

```bash
./bin/check-health.sh https://todo.example.org/healthz 14
```

**PWA a Service Worker:**
- Manifest je na `/manifest.json`, ikony v `/assets/icons/` (`180`, `192`, `512`, `maskable`).
- Service Worker na `/sw.js` cachuje **iba statické súbory** (`/assets/*`, `/manifest.json`) a pri každom `./bin/deploy.sh` sa automaticky zmení názov jeho cache podľa `var/cache-version`. Aplikačné dáta (`/api/*`, `/healthz`, HTML) sa nikdy necachujú.
- Na iPhone (Safari): Zdieľať → **Pridať na plochu**. Na Androide (Chrome) a desktope: **Nainštalovať aplikáciu**.

## 7. Logy a riešenie problémov

- Aplikačné a PHP chyby sa zapisujú do `var/log/app-YYYY-MM-DD.log` a `var/log/php-error.log` (nikdy sa nevypisujú používateľovi do prehliadača).
- Staršie logy sa automaticky rotujú (predvolene 14 dní).
- V logoch nesmú byť heslá, session tokeny ani DSN reťazce s heslom.
