# Todo

Jednoduchá webová TODO aplikácia (desktop + mobil / PWA) napísaná v čistom PHP, PostgreSQL a vanilla JS/CSS bez build kroku a bez externých závislostí.

Podrobné zadanie projektu je v [SPEC.md](./SPEC.md).

## Požiadavky

- **Hosting / produkcia:** PHP 8.6 (`pdo_pgsql`, `sodium`, `mbstring`, `intl`, `openssl`), PostgreSQL 18.x, Apache 2.4 (`mod_rewrite`, voliteľne `mod_headers`)
- **Lokálny vývoj a testy:** Docker alebo Podman (Compose)

## Štruktúra repozitára

```text
public/      # jediný webroot (index.php, api.php, .htaccess, assets/)
src/         # PHP kód aplikácie
config/      # config.example.php (skutočný config.php je v .gitignore)
migrations/  # SQL migrácie (NNN_*.sql)
bin/         # CLI a prevádzkové skripty (migrate.php, deploy.sh, ...)
tests/       # automatické testy (bez externých závislostí)
docs/        # prevádzkový runbook (nasadenie, záloha, obnova)
var/         # logy a dočasné súbory (mimo gitu)
.githooks/   # pre-commit kontrola tajomstiev
```

## Nastavenie pre-commit hooku (odporúčané)

Repozitár je verejný. Pred prvým commitom zapni lokálne git hooky a nainštaluj `gitleaks`:

```bash
git config core.hooksPath .githooks
```

Hook pred každým commitom kontroluje zakázané súbory (napr. `config/config.php`, `.env*`, `*.dump`) a spustí `gitleaks protect --staged`, ak je dostupný.

## Lokálne spustenie (Docker / Podman)

1. Skopíruj ukážkovú konfiguráciu (len lokálne, nikdy necommituj):
   ```bash
   cp config/config.example.php config/config.php
   ```
   A nastav v `config/config.php` pripojenie k lokálnemu kontajneru `db` (host `db`, port `5432`, databáza `todo_dev`, používateľ `todo_dev`, `sslmode` = `disable`).

2. Spusti aplikáciu a databázu:
   ```bash
   docker compose up -d --build
   ```

3. Spusti databázové migrácie:
   ```bash
   docker compose exec app php bin/migrate.php
   ```

4. Aplikácia beží na `http://localhost:8080` a kontrola dostupnosti na `http://localhost:8080/healthz`.

5. Spustenie automatických testov:
   ```bash
   docker compose exec app php tests/run.php
   ```

## Nasadenie, zálohy a údržba

Kompletný postup pre prvé nasadenie, aktualizáciu cez `bin/deploy.sh`, zálohovanie cez `pg_dump` (verzia 18 zo správcovho zariadenia), obnovu zo zálohy a správu hesiel nájdeš v [docs/runbook.md](./docs/runbook.md).

### Rýchle nasadenie aktualizácie na hostingu

```bash
cd ~/<doména>/sub/todo
./bin/deploy.sh
```

### Reset hesla

Správa používateľov (`bin/create-user.php`, `bin/reset-password.php`) bude doplnená v Etape 1 (autentifikácia).

## Licencia

Projekt je vydaný pod [MIT licenciou](./LICENSE).
