# HeimdEye
Aplicació de monitoratge automàtic de tasques d'alumnes.

Cada tasca es verifica amb checks binaris que el servidor executa cada nit (o a demanda)
contra els equips dels alumnes. El disseny complet és al document de disseny del projecte.

## Estat

Fase 4: base de dades, seeders, runner de checks (executors `local`, `ssh` i `ansible`), accions
del professor i la primera part de la interfície web (Filament): la gestió d'accions i de checks.

## Posada en marxa (desenvolupament)

Requisits: PHP 8.3+, Composer i PostgreSQL (també funciona amb MariaDB o SQLite).

```bash
composer install
cp .env.example .env
php artisan key:generate
# Edita .env: credencials de la BBDD, HEIMDEYE_ADMIN_NAME i HEIMDEYE_ADMIN_EMAIL
php artisan migrate --seed
php artisan test
php artisan serve      # http://localhost:8000/admin
```

En local (`APP_ENV=local`), el seeder crea l'usuari de prova `admin@heimdeye.test` amb
contrasenya `password`.

### CI

Cada PR i cada push a `main` passa els tests a GitHub Actions (`.github/workflows/ci.yml`) dues
vegades: amb SQLite en memòria i amb PostgreSQL, perquè hi ha errors que només surten a
Postgres. També hi corre Pint, de moment només com a avís. Per provar Postgres en local:

```bash
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=heimdeye_test DB_USERNAME=heimdeye DB_PASSWORD=heimdeye php artisan test
`migrate --seed` només carrega el Bloc 2. Els altres blocs tenen el seu seeder, que es pot
tornar a executar sense duplicar res (no canvia el codi dels checks que ja tenen versions):

```bash
php artisan db:seed --class=Block05FirewallSeeder   # Bloc 5: tallafocs Linux o MikroTik
php artisan db:seed --class=Block06DnsSeeder        # Bloc 6: DNS (i l'acció d'accés a ns1)
php artisan db:seed --class=Block08DhcpSeeder       # Bloc 8 (blocs 7 i 8): DHCP amb MikroTik, Kea i Windows Server
```

### Autenticació

`HEIMDEYE_AUTH` tria com s'entra al panell `/admin`. En tots els casos només hi entren els
administradors i professors actius de la taula `usuaris` (no hi ha autoregistre).

- `local`: formulari de correu i contrasenya. Per a desenvolupament.
- `cloudflare`: l'app és darrere un túnel de Cloudflare amb una aplicació de Cloudflare Access
  que fa el login de Google Workspace. HeimdEye valida el JWT de la capçalera
  `Cf-Access-Jwt-Assertion` amb les claus de l'equip (`CF_ACCESS_TEAM_DOMAIN`, p. ex.
  `equip.cloudflareaccess.com`) i l'audiència de l'aplicació (`CF_ACCESS_AUD`), i busca
  l'usuari pel correu. Convé que el tallafoc només deixi arribar al port 80 el `cloudflared`.
  Com configurar-ho a Cloudflare: [docs/cloudflare.md](docs/cloudflare.md).
- `plantilla`: còpia per a un sol professor (la demo SMIX2, [docs/demo-smix2.md](docs/demo-smix2.md)).
  S'entra directament com l'administrador `HEIMDEYE_ADMIN_EMAIL`, sense contrasenya
  (`LogInTemplateAdmin`). Només quan l'app no és accessible des de fora de la màquina.

### Cua

Les accions llançades des del panell i els checks de la nit van a la cua (`HEIMDEYE_QUEUE`,
per defecte `checks`), un treball per alumne. En producció calen workers en marxa; amb 4 en
paral·lel, 20 alumnes amb un playbook de 30 s acaben en uns 3 minuts. En producció són les
instàncies `heimdeye-queue@{1..4}` de `deploy/systemd/` (vegeu [Producció](#producció)).

Cada treball porta el seu temps màxim (el de la versió més 60 s), però el worker no pot tenir
un `--timeout` més curt. A més, `DB_QUEUE_RETRY_AFTER` (al `.env`) ha de ser més llarg que
qualsevol treball: si no, la cua el dona per perdut i el torna a repartir mentre encara corre.
El temps màxim d'una versió és com a molt 3600 s, i per això el valor per defecte és 3700.

En desenvolupament n'hi ha prou amb `QUEUE_CONNECTION=sync` o amb `php artisan queue:work --queue=checks`.

### Alumnes

El seeder llegeix `database/seeders/data/students.csv`, que **no es versiona** perquè conté
dades personals (el repositori és públic). Hi pots enganxar la llista de l'aula tal qual,
separada per tabuladors o per comes, amb aquesta capçalera:

```
Xarxa	Taula	Alumne	eMail	alum
192.168.20.32/28	Taula01	Cognoms, Nom	usuari@iesjulioantonio.cat	alum32
```

L'usuari és la part del correu abans de l'`@`, l'ordre és el número de taula i la X (variable
pròpia) = 20 + taula. Columnes opcionals: `rol` (alumne, professor, admin) i `usuari`; qualsevol
altra columna es desa com a variable pròpia. Si el fitxer no
existeix, es carrega `students.example.csv` (si és buit, no es crea cap alumne). Els tests
sempre fan servir els 10 alumnes ficticis de `tests/fixtures/students.csv`.

Cada alumne rep `xarxa_aula` (columna Xarxa) i `nom_alum` (columna alum) com a variables pròpies.

Durant el curs, la mateixa llista s'importa des del panell (Inventari → Persones → **Importar llista**):
s'enganxa o s'arrossega el fitxer (es llegeix al navegador, no es puja), es previsualitzen els
alumnes nous, els canvis i els que ja no hi són, i només s'aplica en confirmar. Els que no hi són
es poden marcar inactius; no s'esborra mai cap alumne. El seeder fa servir el mateix servei
(`App\Support\StudentImporter`) però no desactiva ningú.

## Producció

Instal·lació en un servidor propi amb desplegament continu (cada commit de `main` amb el CI en
verd es desplega sol): [docs/produccio.md](docs/produccio.md). Publicació amb un túnel de
Cloudflare i login amb Google (Cloudflare Access): [docs/cloudflare.md](docs/cloudflare.md).

## Demos (Incus)

Les demos corren en contenidors LXC amb [Incus](https://linuxcontainers.org/incus/), tot dins una
sola VM: `lab/lab.sh crea` instal·la HeimdEye en un contenidor igual que en producció (paquets,
`deploy/install.sh`, `deploy/deploy.sh`) i hi posa al costat els equips dels alumnes ficticis.
Dos modes:

- **plantilla** (per defecte): per a un sol professor, a `http://localhost:8080` de la VM, amb el
  tutorial i el laboratori de xarxa SMIX2. Es pot convertir en plantilla (p. ex. a IsardVDI): cada
  clon es posa secrets nous sol. Vegeu [docs/demo-smix2.md](docs/demo-smix2.md).
- **publica** (`HEIMDEYE_LAB_MODE=publica`): demo oberta a tothom, amb el codi aïllat en un
  contenidor de proves. Vegeu [docs/demo.md](docs/demo.md).

## Mode demo

Com muntar una demo pública: [docs/demo.md](docs/demo.md).

Amb `HEIMDEYE_DEMO=true` (`App\Support\Demo`) la instància és pública: el login és un botó que
crea un professor visitant (`visitant-xxxxxx@demo.heimdeye.invalid`) amb tots els mòduls
assignats. Pensat per a una VM aïllada, sense secrets reals i que es restaura cada nit (vegeu el
document de seguretat de la demo).

| Què | Visitant | Administrador |
| --- | --- | --- |
| Checks i accions | Crear, provar i executar. Editar o esborrar només els que ha creat ell | Tot |
| Cursos, mòduls, blocs, tasques, alumnes, equips, variables | Només lectura | Tot |
| Usuaris i secrets comuns | No els veu | Tot |
| Execucions | Màxim `HEIMDEYE_DEMO_MAX_TIMEOUT` s (30) i `HEIMDEYE_DEMO_RUNS_PER_HOUR` per hora (60) | Màxim de temps igual |

`heimdeye:demo-cleanup` (cada hora) esborra els visitants sense activitat en les darreres
`HEIMDEYE_DEMO_VISITOR_HOURS` hores (2) i els checks i les accions que havien creat.

### Contenidor de proves i alumnes ficticis

`HEIMDEYE_LAB_MODE=publica sudo lab/lab.sh crea` munta la demo pública amb aquests contenidors LXC:

| Contenidor | Què és |
| --- | --- |
| `heimdeye` | L'app, com en producció (Apache, php-fpm, PostgreSQL, workers i nocturna amb systemd) |
| `sandbox` | Contenidor de proves: hi corre tot el codi dels checks i les accions (bash, ssh, `ansible-playbook`). Usuari `heimdeye` sense `sudo`, SSH sense reenviaments ni terminal, sense `.env` ni accés a la BBDD, amb límits de memòria, CPU i processos |
| `alumne01`…`alumne04` | Alumnes ficticis: Ubuntu amb SSH, l'usuari `alumne` amb `sudo` i Python per a Ansible |

El worker fa servir `HEIMDEYE_RUNNER_WRAPPER=/var/www/heimdeye/current/lab/heimdeye-sandbox`
(`lab/heimdeye-sandbox`): cada execució hi copia els fitxers temporals (inventari, playbook),
l'executa per SSH al sandbox amb el temps màxim i les variables, i els esborra. La clau dels
alumnes només és al sandbox. Cap contenidor té sortida a Internet.

## Tutorial

El tutorial de HeimdEye és un curs a part (`TutorialSeeder`): el curs **Tutorial**, el cicle
**TUT** i dos mòduls, *TUT1 Primers passos amb els checks* i *TUT2 Accions*, amb 4 alumnes
ficticis que tenen cadascun un `servidor` (els contenidors `alumne01`…`alumne04` de la demo, `lab/lab.sh`).
L'estructura és un exemple d'ús: tipus d'equip, variable de mòdul, clau SSH d'accés, checks local i
ssh amb paràmetres i info, un check opcional per duplicar i accions Ansible i ssh amb checks de
verificació. És la base de dades de la demo (`DemoSeeder`).

Els textos són a l'app (enunciats, descripcions, info) i [docs/demo-tutorial.md](docs/demo-tutorial.md)
se'n genera: `php artisan heimdeye:tutorial` (amb el tutorial a la BBDD).

## Demo SMIX2 (laboratori de xarxa)

Una segona demo, per a professors de cicles: el mòdul *SMX2 Serveis de xarxa (laboratori)*
(`Smix2LabSeeder`), on cada alumne fictici té la xarxa d'una petita empresa en contenidors LXC
(router Linux amb WAN, LAN i DMZ, un client i un servidor) i la va muntant amb accions, mentre els
checks en comproven el funcionament. `lab/lab.sh` ho munta tot en una sola VM, amb HeimdEye en mode
`plantilla` (`HEIMDEYE_AUTH=plantilla`). Vegeu [docs/demo-smix2.md](docs/demo-smix2.md).

## Variables

Totes les variables són a la taula `variables`, amb un nivell (`nivell`): `global`, `curs`
(`curs_id`), `modul` (`modul_id`), `alumne` (`alumne_id`, les variables pròpies d'un alumne) o
`equip` (`tipus_equip_id`, les variables Ansible d'un tipus d'equip, com un `group_vars`). El valor pot ser una plantilla que en fa servir d'altres:
`{{x}}`, `{{ xarxa_aula | host(3) }}` (tercera adreça útil), `{{ xarxa_aula | host(-1) }}`
(darrera), `{{ ip_pve | octet(4) }}`.

Prioritat, de menys a més: global, curs, mòdul, camps de l'alumne (`usuari`, `nom_complet`,
`ordre`, `x`, `email`) i variables pròpies de l'alumne (nivell `alumne`). Una variable
pròpia amb el mateix nom que una de mòdul és la manera de fer una excepció per a un alumne.

Les variables d'un tipus d'equip (`ansible_connection`, `ansible_port`...) no entren en aquesta
cadena: van a l'inventari Ansible de cada equip d'aquell tipus. Es desen com a text i, en generar
l'inventari, `true` i `false` passen a booleans i els enters (sense zeros al davant) a números.

Els noms segueixen un prefix segons el tipus:

| Prefix | Per a | Exemples |
| --- | --- | --- |
| `xarxa_` | xarxes CIDR | `xarxa_aula`, `xarxa_lan` (172.X.0.0/22), `xarxa_dmz` (10.X.0.0/22) |
| `ip_` | adreces | `ip_pve`, `ip_router`, `ip_dns`, `ip_zabbix` |
| `nom_` | noms | `nom_taula` (Taula01), `nom_dns`, `nom_domini`, `nom_alum` |
| `num_` | números | `num_base` |

## Model de dades

Curs (`cursos`) → Cicle (`cicles`) → Mòdul (`moduls`) → Bloc (`blocs`) → Tasca (`tasques`) → Check (`checks`).
Els noms de taules i camps són en català (sense accents); les classes PHP es mantenen en anglès
(`Module`, `Student`...) i cada model declara la seva `$table`.

- `moduls`: oficial o lliure (`combina` llista els mòduls oficials que agrupa), amb l'accés
  per defecte als equips (`secret_acces_id`). Les variables són a `variables` (vegeu «Variables»)
  i els secrets a `secrets` (vegeu «Equips, inventari Ansible i secrets»).
- `grups`: grups-classe d'un curs (codi únic per curs, cicle opcional). Una fitxa pot ser de
  més d'un grup del seu curs (`grup_alumne`; p. ex. un repetidor amb mòduls de 1r i de 2n) i es
  matricula als mòduls que calgui. Un grup amb alumnes no es
  pot esborrar; esborrar el curs esborra els seus grups.
- `usuaris` és la persona (el correu amb què entra); `es_admin` = admin de tota la instal·lació.
- `alumnes` són les **fitxes per curs** (a la interfície, «Persones»), de professors i alumnes:
  `rol` (`alumne`, `professor` o `admin` del curs), `ordre` (ordena les llistes; a les plantilles
  `{{ ordre }}`, al codi `$HE_ORDRE`), àlies, token de l'agent. Únic (usuari, curs). La resta
  de dades (la X, la xarxa…) són variables pròpies (`variables` amb nivell `alumne`).
- `modul_alumne` relaciona fitxes i mòduls amb `acces`: `propi` (matriculat / l'imparteix) o
  `lectura` (mòdul alien). Un professor s'avalua (checks, Seguiment, mai leaderboard) només si té
  entorn: variables pròpies o agent.
- `usuaris.rol`, `alumnes.num_taula`, `alumnes.x`, `alumnes.grup_id` i `modul_professor` queden de l'esquema anterior
  fins a la neteja; ja no decideixen res, llevat que el rol antic de professor encara dona accés
  al panell.
- `checks`: tipus obligatori/opcional, punts, `es_actiu` (null = segueix `actiu_des`/`actiu_fins`),
  `data_limit` i bonus de puntualitat en %. El codi és a `versions_check` (vegeu «Codi» més avall).
- `execucions`: un lot per nocturna, execució manual o acció. `execucions_check`: log de cada
  execució. `check_alumne`: estat actual per (check, alumne), amb l'estat del professor (preval
  sobre l'automàtic), comentari i primera data d'assoliment.

## Codi: versions, executors, capçaleres i paràmetres

Els checks i les accions funcionen igual: tenen un **executor** i el codi va per
**versions** (`versions_check`, `versions_accio`). Cada edició crea una versió nova, la vigent
és la de `versio` més alta i cada execució apunta a la versió que es va fer servir, de manera que
sempre se sap quin codi exacte va córrer.

| On | Camp | Per a què |
| --- | --- | --- |
| check / acció | `executor` | `local`, `ssh`, `ansible`, `agent` (o `http`, encara no implementat). És el de la versió vigent. |
| versió | `executor` | Amb quin executor es va escriure la versió. Canviar l'executor a l'editor crea una versió nova (cal provar-la i ha de passar les validacions del nou executor). |
| versió | `codi` | El que s'executa: un script bash o un playbook, amb les capçaleres (vegeu més avall). |
| versió | `parametres` | Paràmetres declarats: `[{name, label, default}]`. |
| versió | `temps_max_seg` | Temps màxim d'execució; després el resultat és `timeout`. |
| versió d'acció | `checks_verificacio` | Ids dels checks que es llancen després d'executar l'acció (no en simular). |

### Contracte del codi

- **Resultat:** el codi de sortida 0 vol dir assolit (`pass`); qualsevol altre, `fail`.
  El missatge és la línia `HEIMDEYE_MSG: ...` si n'hi ha, o la primera línia de la sortida.
- **Omès:** amb `local` i `ssh`, un check que escriu una línia `HEIMDEYE_OMES: motiu` dona
  `omes`, surti com surti: ara no s'aplica (per exemple, l'alumne fa servir el router MikroTik i
  el check és del router Linux, que té la mateixa IP i està apagat). L'execució queda a
  l'historial en gris, però l'estat de l'alumne, les dates d'assoliment i els punts no canvien, i
  no compta com a darrera execució a les graelles ni als filtres.
- **Variables de l'alumne:** arriben com a entorn `HE_<NOM>` en majúscules: `HE_X`,
  `HE_ORDRE`, `HE_USUARI`, `HE_IP_PVE`, `HE_IP_ROUTER`... Són totes les variables de
  l'alumne (vegeu «Variables» i `App\Support\VariableResolver`). A Ansible són variables de
  grup de l'alumne (`{{ ip_pve }}`, `{{ nom_taula }}`...).
- **Paràmetres:** `HE_PARAM_<NOM>` a `local` i `ssh`; a Ansible, una variable amb el seu nom.
- **Secrets:** el codi només rep els que esmenta (els globals, els del curs i els del mòdul; un
  de mòdul tapa un de curs, que tapa un de global), i a la sortida desada surten com a `********`:

  | Tipus | bash (`local`, `ssh`) | Ansible |
  | --- | --- | --- |
  | valor | `HE_SECRET_<NOM>` | `{{ nom }}` |
  | usuari i contrasenya | `HE_SECRET_<NOM>_USER`, `HE_SECRET_<NOM>_PASSWORD` | `{{ nom.user }}`, `{{ nom.password }}` |
  | clau SSH | `HE_SECRET_<NOM>_USER`, `_KEY_FILE` (ruta a la clau privada), `_PUBKEY` | `{{ nom.user }}`, `{{ nom.key_file }}`, `{{ nom.pubkey }}` |

  En bash només compta la variable d'entorn i només se'n donen les que surten al codi; a Ansible,
  el nom dins d'una expressió (`{{ }}` o un `when:`): fora d'una expressió, `jaume` és un text.
  Cap secret no pot arribar en clar a un equip d'alumne, on l'alumne és root: amb `ssh`, el
  codi només pot fer servir `_USER` i `_PUBKEY`; amb Ansible, la resta (el valor, `password`,
  `key_file`) només dins una expressió amb `password_hash` (a l'equip hi arriba el hash) o en
  una tasca amb `delegate_to: localhost`. Si no, el codi no es pot desar ni executar. La
  comprovació és de text i, en cas de dubte, rebutja.

### Capçaleres

Les primeres línies de comentari del codi poden declarar on s'executa,
amb el format `# clau: valor`. Són comentaris normals, així que l'script es pot provar a mà tal
com està. Es llegeixen fins a la primera línia de codi; els altres comentaris s'ignoren.

```bash
# hosts: pve
out=$(sudo -n qm list) || { echo "No es pot executar qm list"; exit 1; }
```

- `# hosts: <grups>`: equips on s'executa el codi (executor `ssh`, obligatòria). Són grups
  Ansible del mòdul (`pve`, `vm_router`...) o noms de tipus d'equip, separats per `:` o comes.
  Si falta, o un grup no existeix, el codi no es pot desar i l'execució dona `error`. A Ansible
  fa aquesta feina el `hosts:` de cada play, amb les mateixes regles. `all`, comodins i
  variables no hi són permesos: cal dir els grups concrets.
- `# hosts: triar_abans_executar` (o `hosts: triar_abans_executar` als plays d'Ansible): **acció
  genèrica**, que no diu on va. A Executar, Provar i en crear un desplegament cal triar els tipus
  d'equip (amb l'agent, els rols); el selector només mostra els compatibles amb l'executor (amb
  `ssh`, només els que es connecten per SSH). El codi es reescriu amb els triats
  (`HostsRewriter::forLaunch`) i llavors es valida. Ha d'anar sol, i només és per a accions: un
  check corre sol de nit i ha de dir on va (no es pot desar, i si s'executa dona `error`).
- L'antiga `# credencial: <nom>` ja no existeix i dona `error`. Amb `ssh`, l'accés és el del
  tipus d'equip o el del mòdul; en `local`, n'hi ha prou d'esmentar el secret
  (`$HE_SECRET_API_ZABBIX_PASSWORD`, `$HE_SECRET_SSH_ALTRE_KEY_FILE`). La migració del
  28/10/2026 va reescriure el codi desat que es podia passar sol a aquesta forma.

### Executors

| Executor | On s'executa | Equips | Accés |
| --- | --- | --- | --- |
| `local` | Al servidor HeimdEye, amb `bash -s` (ping, dig, curl, o `ssh` fet pel mateix script). | Els tria el codi amb les variables (`$HE_IP_ROUTER`...). | El del mòdul. Una clau SSH arriba com a `HE_SSH_USER` i `HE_SSH_KEY` (ruta a la clau); un usuari i contrasenya (WinRM, API), com a `HE_CRED_USER` i `HE_CRED_PASSWORD` (emmascarada). Un altre secret, esmentant-lo (`$HE_SECRET_<NOM>_USER`...). |
| `ssh` | A cada equip de `# hosts:`, per SSH, un rere l'altre. Les variables `HE_*` s'exporten al principi de l'script remot. | Els de l'alumne dels grups de `# hosts:` (i els únics, si el grup ho és). Han de ser equips SSH: un Windows (WinRM) dona `error`. | El del tipus d'equip, o el del mòdul. Port i usuari de les variables de l'equip (`ansible_port`, `ansible_user`) si n'hi ha. |
| `ansible` | `ansible-playbook` al servidor, un per alumne, amb l'inventari generat a partir dels tipus d'equip. | Els dels grups del `hosts:` dels plays: l'inventari només porta aquests. | El de cada tipus d'equip (o el del mòdul). |
| `agent` | A la instància de l'alumne, amb `bash`, per l'agent que hi té instal·lat (model pull). Les variables `HE_*` arriben com a entorn. Veg. [«Agent de les instàncies»](#agent-de-les-instàncies). | Les instàncies registrades amb el hostname dels rols de `# hosts:`. | Cap: l'alumne és root a la seva instància. Cap secret no hi pot arribar en clar (com amb `ssh`). |

Amb `ssh` i diversos equips, el resultat és `pass` només si passa a tots; si no, és el del
primer equip que falla, i el missatge comença pel nom de l'equip (`router01: ...`). La sortida
desada porta un bloc per equip.

Codis de sortida especials: amb `ssh`, el 255 (no connecta, clau rebutjada...) és
`unavailable`. Un codi que no es pot executar (falta una variable, capçalera o secret) és
`error`. Amb Ansible, si cap equip de l'alumne no ha executat res (el `hosts:` no en
coincideix cap), també és `error`, mai `ok` ni `pass`. Un check d'Ansible que canvia alguna
cosa (`changed`) dona `error`: un check només llegeix (cal `changed_when: false` a les tasques
`command`/`shell`).

Claus de host: ni l'executor `ssh` ni Ansible no desen les claus dels equips
(`StrictHostKeyChecking=no`, `UserKnownHostsFile=/dev/null`), perquè els alumnes reinstal·len
les VM sovint. Els scripts `local` que fan `ssh` tenen les mateixes opcions a `$HE_SSH_OPTS`.

### Paràmetres

Serveixen perquè un mateix codi faci coses semblants amb valors diferents, sense tocar-lo:
per exemple, `min_vms` en un check de VMs o `usuari` en una acció.

```json
[{"name": "min_vms", "label": "Mínim de VMs", "default": 1}]
```

- Un **check** s'executa sol (cada nit), així que tots els seus paràmetres necessiten `default`;
  si en falta cap, el resultat és `error`.
- Una **acció** pot demanar els valors en el moment d'executar (`--param=usuari=jaume`); si no
  se'n dona cap, s'usa el `default`. Un paràmetre desconegut o sense valor atura l'execució. Els
  valors fets servir es desen a cada `execucions_accio`.
- Un valor pot fer servir variables de l'alumne (`{{ip_pve}}`, `{{ xarxa_aula | host(3) }}`):
  es calcula per a cada alumne abans d'executar.

Vegeu els exemples a `database/seeders/Block02ProxmoxSeeder.php` i `HostsSeeder.php`.

## Runner

```bash
php artisan heimdeye:run                       # tots els checks actius, ara, i desa resultats
php artisan heimdeye:run --block=2 --student=rcano
php artisan heimdeye:run --check=3 --dry       # prova: mostra resultats, no desa res
php artisan heimdeye:run --nightly             # com la nocturna: tot a la cua
php artisan queue:work --queue=checks          # worker que executa la cua
```

La nocturna la llança el scheduler (`HEIMDEYE_NIGHTLY_AT`, per defecte 02:00); cal el cron de Laravel:
`* * * * * cd /ruta/heimdeye && php artisan schedule:run >> /dev/null 2>&1`.

- Estats: `pass` (sortida 0), `fail`, `error` (el check no es pot executar), `timeout`,
  `unavailable` (ssh no connecta: codi 255) i `omes` (no s'aplica ara; vegeu el contracte del
  codi). A la cua, `unavailable` i `timeout` es reintenten un cop al cap de
  `HEIMDEYE_RETRY_AFTER` segons (180).
- Cada execució es desa a `execucions_check`; `check_alumne` guarda l'estat actual i la primera
  data d'assoliment, que no es torna a tocar.
- Cada check i alumne és una execució a part (un script o un `ansible-playbook`) i un treball de
  la cua propi (`RunCheck`), amb la versió vigent quan es posa a la cua: és la que s'executa i
  la que queda registrada. Si el treball falla abans de tenir resultat, queda una execució en
  estat `error` amb el motiu. Executat a mà (sense `--queue`) no hi ha reintents.
- Clau SSH: la del secret d'accés (vegeu la taula d'executors). Si el secret no en té, `ssh` dona
  `error`; un script `local` no rep `HE_SSH_KEY`.
- Aïllament: `HEIMDEYE_RUNNER_WRAPPER` embolcalla cada execució, per exemple
  `systemd-run --uid=heimdeye-runner --pipe --wait --collect --quiet -p MemoryMax=256M -p CPUQuota=50%`.
  Amb `systemd-run` s'hi afegeixen `RuntimeMaxSec` i les variables (`--setenv`). L'usuari del
  sandbox ha de poder llegir la clau SSH i els fitxers temporals que crea el runner (inventari,
  playbook, claus), que són al directori temporal del sistema amb permisos 0700/0600.

### Checks al panell

Menú Checks → Llista de checks (`/admin/checks`), Nou check i Històric de checks. Funcionen com
les accions (vegeu [Accions](#accions)), amb aquestes diferències:

- Una versió només corregeix el codi (codi, paràmetres i temps màxim). Els assoliments no es
  recalculen mai i no hi ha botó per fer-ho: per comprovar una cosa nova, es crea un check nou.
  Els punts, les dates, la tasca i el tipus són del check i canviar-los no crea cap versió.
- Icona d'estat a la llista, segons la darrera execució de cada alumne actiu: verd = tots `pass`
  amb la versió vigent, blau = n'hi ha que encara no l'han assolit, no s'han comprovat o s'han
  comprovat amb una versió anterior, vermell = cap alumne l'ha assolit, taronja = algun
  `error`, `unavailable` o `timeout` (no s'ha pogut comprovar), gris = mai executat. Filtres per
  curs, mòdul, bloc, executor, actiu avui i estat de la darrera execució per a tots o algun alumne.
- La llista s'agrupa per bloc, amb capçaleres plegables («Agrupar per» la treu). La casella de
  la capçalera marca tots els checks del bloc. Amb checks marcats:
  - **Verificar**: tots els checks marcats (d'un sol mòdul) per als alumnes triats (per defecte
    tots), un lot per check, com Verificar ara.
  - **Prorrogar**: una data nova d'actiu fins a i/o de data límit per als checks marcats, per a
    tots els alumnes. Un camp buit no es canvia. Allargar la data límit dona el bonus de
    puntualitat als que l'assoleixin (o l'hagin assolit) abans de la data nova. Els checks amb
    «Actiu» forçat a Sí o No no fan servir l'actiu fins a. Només es canvien els checks que
    l'usuari pot editar (administrador o professor del mòdul).
- **Verificar ara** posa el check a la cua per als alumnes triats (per defecte tots), un treball
  per alumne amb la versió vigent. El resultat compta igual que el de la nit. No hi ha simulació
  (un check només llegeix) ni paràmetres per execució: sempre els valors per defecte, calculats
  per a cada alumne.
- A l'historial del check, la graella per alumne: verd si està assolit amb la versió vigent, verd
  clar amb el número si ho està amb una d'anterior, vermell si `fail`, taronja si no s'ha pogut
  comprovar, gris si no s'ha executat mai. «Verificar amb la vN» surt només si hi ha alumnes
  comprovats amb una versió anterior, i els porta marcats tots, també els que fallaven: la
  versió corregida els pot donar per bons.
- A l'editor, **Provar** executa el codi del formulari sense desar-lo per als alumnes triats,
  per la cua. No es desa ni compta per als alumnes. Una versió nova no es pot desar sense
  haver-la provada tal com és, ni si no passa les comprovacions de `hosts:` i de secrets.
- Editar i esborrar un check: un administrador o un professor del mòdul.
- **Posició** `bloc.tasca.check` (5.2.1): número del bloc, posició de la tasca i posició del check.
  És l'ordre en què l'alumne els ha d'anar assolint, i el de la llista i del Seguiment.
- A la llista, cada check ocupa dues línies (nom i descripció; tasca, executor, punts, actiu,
  versió) i les icones van agrupades en un quadre. «Modificat» diu «fa 20 minuts» les dues
  primeres hores; després, la data i l'hora.
- **Info per a l'alumne** (Markdown): objectiu del test i justificació. Es mostra en una finestra
  des del check (botó Info del Seguiment) amb el codi de la versió vigent amb les dades de
  l'alumne: `$HE_VAR`, `${HE_PARAM_NOM}` o, a Ansible, `{{ var }}` es canvien pel seu valor; els
  secrets no es mostren mai.
- Esborrar un check l'esborra del tot (no hi ha paperera): versions, execucions, estat dels
  alumnes i assoliments. L'avís diu quant es perd i quines accions el fan servir per verificar.
  Esborrar una acció també avisa de les versions i execucions que es perden.

### Biblioteca de checks i accions (mòdul 0000)

Per escriure i provar checks i accions genèrics sense crear-los en una tasca real. És el mòdul
`0000` «Biblioteca de checks i accions» d'un curs propi, «Biblioteca» (`cursos.es_biblioteca`),
que no surt al seguiment, al leaderboard ni als selectors de l'inventari. Porta un bloc i una
tasca «General» on es creen els checks; les accions es creen al mòdul com sempre. Hi pot
treballar qualsevol professor, encara que no l'imparteixi (`App\Support\Library`).

- **Validació.** A la biblioteca no es comprova que els grups de `# hosts:` (o els `hosts:`
  d'Ansible) existeixin, perquè no té equips: es comproven en provar i en copiar. `all` continua
  prohibit.
- **Provar.** Es tria un *mòdul de context* (els seus alumnes, variables, secrets i equips) i, si
  cal, els equips on s'executa, que substitueixen els del codi (`App\Runner\HostsRewriter`:
  la línia `# hosts:` per a ssh i agent, els `hosts:` de cada play per a Ansible; local no en
  porta). Cap resultat es desa.
- **Executar, Simular, desplegar i Comprovar sense copiar.** Una acció de la biblioteca s'executa
  (també «Fins que tots estiguin bé») i un check es comprova triant al formulari el mòdul de
  context, els alumnes i, si cal, els tipus d'equip, que substitueixen els del codi (obligatori
  si és genèric). El lot és del mòdul de context (`execucions.modul_id`; als desplegaments,
  `desplegaments.modul_id`) i les execucions el fan servir (`ActionRunner::contextModule`,
  `CheckRunner::inContext`). L'historial mostra el mòdul de cada execució. Un check de la
  biblioteca **només informa**: queda al log, però no toca l'estat de l'alumne, ni punts ni dates.
- **Sistema.** Els tipus d'equip, i les accions i els checks de la biblioteca, poden dir un
  sistema (`windows`, `linux`, `mikrotik`): en llançar-los només surten, i només s'accepten, els
  tipus d'equip del mateix sistema o sense sistema. La migració posa Windows als tipus que es
  connecten per WinRM.
- **Copiar a….** Des de l'edició d'un check o d'una acció de la biblioteca: es tria el mòdul, la
  tasca (checks), els equips i el nom. Es crea una còpia independent (versió 1, check inactiu,
  amb el codi reescrit i validat per al mòdul de destinació). No queda cap enllaç: canviar
  l'original no canvia les còpies.

### Mòduls d'aula (equips d'una classe)

Per gestionar els PC d'una aula sense lligar-los als alumnes de cap mòdul, al curs Biblioteca hi
pot haver **mòduls d'aula** (tipus `aula`, Administració → Mòduls i blocs). Els seus «alumnes» són
els equips:

- Només el 0000 és la biblioteca (`Module::isLibrary`); un mòdul d'aula (`isClassroom`) és un
  mòdul normal: surt com a mòdul de context en llançar accions i checks de la biblioteca, i els
  seus checks propis guarden l'estat de cada equip (Seguiment).
- Els equips s'importen a Inventari → Persones → Importar llista triant el mòdul d'aula: columna
  obligatòria `equip` (PC07); `ordre` opcional (si no n'hi ha, els números del nom); la resta
  (`ip`, `mac`...) són variables de l'equip. No tenen usuari d'accés ni correu. Si un PC es canvia,
  només cal canviar-ne la variable.
- Els tipus d'equip del mòdul fan servir aquestes variables (p. ex. adreça `{{ ip }}`).
- **Cap check automàtic** (l'execució nocturna se'ls salta) i fora del leaderboard.
- Les persones del curs Biblioteca només les veuen i gestionen els admins globals i els admins
  d'aquest curs (fitxa amb rol admin al curs Biblioteca; `Library::canManagePeople`).

## Equips, inventari Ansible i secrets

Els **tipus d'equip** (`tipus_equip`) tenen grup Ansible, nom del host i adreça (plantilles amb
variables de l'alumne), variables de l'equip (com un `group_vars`) i accés. Com les variables i
els secrets, tenen un **nivell**: global, curs o mòdul. Un mòdul veu els globals, els del seu curs i
els seus; si dos es diuen igual, mana el més concret (el del mòdul tapa el del curs, i aquest el
global). Així el servidor Zabbix es defineix una sola vegada. La casella **Equip únic** diu si n'hi
ha un de sol per a tothom (el Zabbix) o un per alumne (el pve, el router...). Un equip comú sense
accés propi fa servir el del mòdul que l'executa.
A partir d'aquí es genera l'inventari en JSON, equivalent a `smix2.ini`: grups per tipus
(`pve`, `vm_router`, `vm_dns_bind`...), un grup per alumne (`taula01`...) amb les seves
variables, i `alumnes`. Vegeu `database/seeders/HostsSeeder.php`.

Els **secrets** (`secrets`, xifrats amb `APP_KEY`) fan de vault. Tenen un **nivell** (global, curs
o mòdul, com les variables) i un **tipus**: valor, usuari i contrasenya, o clau SSH (amb la clau
pública, que no és secreta). Els d'usuari i contrasenya i els de clau SSH fan també d'**accés**:
el mòdul en té un per defecte i cada tipus d'equip en pot dir un altre. Amb Ansible, la contrasenya
d'un accés d'usuari i contrasenya serveix també per al sudo (`become: true`). Un playbook o script rep
només els que esmenta (vegeu «Contracte del codi»), i a la sortida desada apareixen com a
`********`. Els valors s'omplen des de l'administració, mai al repositori.

La clau privada d'un secret de clau SSH pot ser la clau mateixa o la ruta absoluta d'un fitxer
del servidor (`/var/lib/heimdeye/.ssh/id_ed25519`), que ha de poder llegir l'usuari del worker.
`php artisan heimdeye:import-key ssh_jaume /var/lib/heimdeye/.ssh/id_ed25519` en carrega una (amb
`--ruta`, només la ruta) i la clau pública del `.pub` o amb `ssh-keygen -y`. El `.env` ja no té
claus. La clau pública d'un secret és `{{ ssh_jaume.pubkey }}` (l'antic
`heimdeye_ssh_pubkey_file` ja no existeix).

Els checks `ssh` fan servir aquests mateixos grups amb la capçalera `# hosts:`, i els checks
també poden ser playbooks (`executor = ansible`).

### Al panell (menú Inventari)

- **Inventari** (`/admin/inventari`): una sola pantalla amb un selector de mòdul (o «Només comuns»,
  per als globals i els del curs actual) i pestanyes:
  - **Alumnes**: alumnes × equips o alumnes × variables, amb l'origen de cada valor i les plantilles
    que no es poden calcular en vermell. El botó ▶ prova la connexió d'un equip, d'una columna (un
    tipus d'equip per a tots els alumnes), d'un alumne (tots els seus equips) o d'un equip únic, amb
    el mateix inventari que les accions: entrar per SSH amb `raw` als Linux i MikroTik (sense Python), `win_ping` als Windows (cal la col·lecció
    `ansible.windows`) i, a les API (`httpapi`), només que el port sigui obert. Va per la cua i no desa res.
    Un clic a un alumne obre el seu **panell lateral**: què rep i d'on surt. Cada variable amb el valor
    global, del curs, del mòdul i de l'alumne (el que mana en negreta), els equips amb l'accés que fan
    servir, l'inventari Ansible (contrasenyes emmascarades) i l'activitat. Un clic a la columna Alumne
    hi afegeix o canvia una excepció (variable pròpia) només per a aquell alumne.
  - **Equips**: una fila per tipus d'equip (pve, router, zbx...) amb el que en defineix cada nivell:
    grup Ansible, nom de host → adreça (plantilles), si és únic i l'accés. Un del mòdul amb el mateix
    nom tapa el del curs o el global. Un clic a una casella l'edita o el crea en aquell nivell (partint
    del que mana ara), amb el nom i l'adreça calculats per a un alumne abans de desar. El botó
    **Accés per defecte** tria el secret que fan servir els equips sense accés propi i els scripts locals.
  - **Variables**: una fila per variable amb el valor global, el del curs i el del mòdul; en negreta
    el que mana. Un clic a una casella l'edita (o la crea) en aquell nivell, amb una previsualització
    per a un alumne; en desar, avisa si alguna plantilla deixa de calcular-se. Un nom només pot sortir
    una vegada a cada nivell.
  - **Secrets**: igual, però el valor no es torna a mostrar (un camp buit vol dir que no canvia) i
    es diu on fa d'accés cada secret (mòduls i tipus d'equip). Els visitants de la demo no la veuen.
  Les antigues `/admin/variables`, `/admin/secrets`, `/admin/equips` i `/admin/moduls` porten a aquestes pestanyes.
- **Alumnes** (`/admin/alumnes`): dades i variables pròpies de cada alumne; el botó **Inventari**
  de la fitxa obre el seu panell lateral.
  **Importar llista** (`/admin/alumnes/importar`) carrega la llista de l'aula a un mòdul.
### Al panell (menú Administració)

- **Usuaris i rols** (`/admin/usuaris`, només administradors): administrador (tot, inclosos els
  usuaris), professor (el panell sense usuaris, amb els mòduls que imparteix) i alumne (no entra al
  panell; els crea l'importador). Amb `HEIMDEYE_AUTH=cloudflare` l'usuari es reconeix pel correu de
  Google Workspace i no hi ha contrasenya. Ningú es pot canviar el rol, desactivar-se ni esborrar-se
  a si mateix; un usuari amb fitxa d'alumne no s'esborra des d'aquí.
- **Grups** (`/admin/grups`): grups-classe de cada curs. Una persona pot ser de més d'un grup del seu
  curs. S'hi posen des de la fitxa, amb l'acció en bloc **Grups** de la llista de Persones (afegir
  o treure) o en importar la llista (es tria el grup al costat del mòdul; s'hi afegeixen).
- **Cursos** (`/admin/cursos`) i **Cicles** (`/admin/cicles`). Només hi ha un curs actual: marcar-ne
  un desmarca l'anterior. Un curs o un cicle amb mòduls o alumnes no es pot esborrar.
- **Mòduls i blocs** (`/admin/moduls-i-blocs`): dades del mòdul, professors, i els seus blocs amb
  les tasques (d'on pengen els checks). Un bloc o una tasca amb checks no es pot treure, i un mòdul
  amb checks, alumnes o accions no es pot esborrar. Els equips i les variables són a Inventari.
- **Alumnes** (Inventari): a més de la fitxa, es poden marcar actius o inactius en bloc. Esborrar un
  alumne esborra les seves execucions; si només ha deixat el curs, millor marcar-lo inactiu.

## Menú

Inventari, Administració i Ajuda surten plegats d'entrada (el navegador recorda si l'usuari els
obre). Al costat del nom hi ha la icona de `public/` (`resources/views/filament/brand.blade.php`).

### Filtres

Totes les llistes tenen els filtres igual: la icona de l'embut obre un desplegable de dues columnes
(`Table::configureUsing` a `AppServiceProvider`) i s'apliquen amb «Aplicar filtres».

A les llistes de checks, accions i alumnes, a més, els filtres de curs, mòdul, bloc i grup depenen l'un de
l'altre (`App\Filament\Support\ScopeFilters`): el curs limita els mòduls i els grups, i el mòdul
limita els blocs. En canviar-ne un, els que en depenen es buiden. Les claus dels filtres no canvien,
així que els enllaços i els filtres desats a la sessió continuen valent.

## Ajuda

Menú **Ajuda** (`/admin/ajuda`, i `/alumne/ajuda` per als alumnes): les pàgines són els fitxers
Markdown de `docs/ajuda`, llegits a cada petició (`App\Support\HelpDocs`). Per afegir o canviar
ajuda només cal editar-los. Cada fitxer porta una capçalera YAML amb `titol`, `ordre`, `per`
(`professors`, `alumnes` o `tots`) i `actualitzat`. Les pàgines actualitzades els darrers 14 dies
surten marcades amb «nou», i el menú en mostra el nombre. Els canvis per als usuaris s'apunten a
`docs/ajuda/00-novetats.md`. Vegeu la pàgina «Com s'escriu l'ajuda». Hi ha pàgines sobre el
funcionament (executors, accés, secrets, preparar els equips amb l'usuari `heimdeye` i desplegament);
`HelpExamplesTest` comprova que els exemples de codi de l'ajuda passen les comprovacions en desar. El mateix grup del menú
enllaça la demo pública (`HEIMDEYE_DEMO_URL`; buit, no surt; a la mateixa demo tampoc).

## Leaderboard

Classificació d'un mòdul per grup-classe: al panell, a dalt es tria el curs (per defecte l'actual),
el grup i el mòdul, que només llista els mòduls del curs amb algun alumne del grup (`?curs=`,
`?grup=` i `?modul=` a l'URL). La pública és sempre del curs actual. Públic a `/leaderboard` (sense login: a Cloudflare Access cal
una regla de Bypass per a aquest camí), on només surt l'àlies de l'alumne o «Taula NN»; al panell
(menú Leaderboard) surt amb els noms reals.

- Compten els checks que ja han començat: no els desactivats a mà ni els que encara no han arribat a
  `actiu_des`. Els que ja han acabat continuen comptant.
- Cada check assolit dona els seus punts, amb el bonus de puntualitat si es va assolir abans de la
  data límit. **Assolit** vol dir que ha passat algun cop (`data_primer_assoliment`,
  `CheckStudent::isAchieved()`): els punts es queden encara que després falli, doni `error` o
  l'equip no respongui. L'estat del professor mana: assolit sense data dona els punts sense bonus;
  no assolit, 0. Al Seguiment, un check assolit que ara no passa (`isRegressed()`) porta l'avís
  «ara no passa».
- Columnes: punts, % d'obligatoris assolits, progrés per bloc i data del darrer assoliment.
- En cas d'empat, va davant qui hi va arribar abans (darrer assoliment més antic).

### Seguiment

Detall d'un alumne per a professors i admins (menú Seguiment, `/admin/seguiment`). S'hi arriba clicant
el nom al leaderboard del panell, des de la fitxa de l'alumne o des d'una cel·la de la graella d'alumnes
d'un check. L'URL guarda alumne, mòdul i filtres, i es pot compartir.

- A la capçalera, selectors de curs, grup i mòdul (com al leaderboard; un alumne a l'URL porta el
  seu curs); després l'alumne, d'entre els
  del grup matriculats al mòdul. Un alumne a l'URL que no és del grup treu el filtre de grup.
- Un admin veu tots els mòduls; un professor només els que imparteix (i els alumnes d'aquests mòduls).
- El quadre del mòdul triat (punts, posició, % d'obligatoris, progrés per bloc i dates) i, al
  costat, un quadre amb els filtres (Bloc, Tasca, Estat, un per línia amb el seu títol), Només
  obligatoris i Verificar tot el mòdul.
- Columnes ordenables (`?ordre=`): Pos. (per defecte, agrupat per bloc i tasca), Primer assoliment i
  Punts (`primer`, `punts`; amb `-` davant, descendent). Ordenat per una d'aquestes dues, la taula és
  una llista plana i els que no tenen valor van al final (`StudentTracking::table()`).
- Taula del mòdul agrupada per bloc i tasca, filtrable per bloc, tasca, estat i només obligatoris:
  estat (amb la correcció del professor), darrera execució, missatge, primer assoliment, punts i comentari.
- Clicant una fila es veu la sortida de la darrera execució i l'historial reduït als canvis d'estat
  (amb la data de cada canvi i quantes execucions hi ha hagut amb aquell estat).
- Cada bloc es plega clicant-ne la línia, que mostra els agregats del bloc: checks assolits,
  obligatoris, punts, checks amb error, darrer assoliment i dates del bloc. La columna Pos. dona
  l'ordre dels checks.
- Cada check ocupa dues línies: a dalt el nom, si és obligatori i els punts, l'estat, el primer
  assoliment, els punts obtinguts i els botons (ⓘ Info, ▶ Verificar, Corregir i ✎ editar, aquest
  només per a administradors i professors del mòdul); a sota la darrera execució (resultat, data,
  versió, durada i missatge). El comentari del professor, si n'hi ha, va en una tercera línia.
- **Prorrogar** (a la línia del bloc, només per a administradors i professors del mòdul): dates
  noves per a tots els checks del bloc i per a tota la classe, com Prorrogar de la llista de
  checks. Si tots els checks del bloc tenen la mateixa data, el formulari la proposa.
- Botons per verificar ara un check, una tasca, un bloc o tot el mòdul (només per a aquest alumne) i per corregir:
  forçar assolit / no assolit o tornar a automàtic, i deixar un comentari que veurà l'alumne.

### Vista de l'alumne

Panell propi a `/alumne` (menú «El meu seguiment»). Hi entren els usuaris amb rol alumne, actius i
amb fitxa d'alumne (l'importador ja els crea amb l'email de la llista). Amb Cloudflare Access entren
amb el seu compte de Google; en local, pel formulari de `/alumne/login`. Un alumne que obre `/admin`
(o `/`) va a `/alumne`, i un professor no pot entrar a `/alumne`.

És la pantalla de Seguiment sempre amb l'alumne connectat: el selector dels seus mòduls (sense grup), els checks amb l'estat,
la darrera execució, el comentari del professor i les icones Info (ⓘ) i Verificar (▶). No hi ha
selector d'alumne, Corregir ni editar, i el servidor els rebutja encara que es cridin a mà.

L'alumne pot **verificar** un check (`MyProgress::verify`): només un check cada vegada (actiu, o el
d'una avaria que té oberta: vegeu [Incidències](#incidències)), només per a ell i el mateix check com
a molt un cop cada 10 minuts (`MyProgress::VERIFY_EVERY`; cada incidència pot fixar un altre
interval). Abans,
el navegador li demana que comprovi primer que funciona; mentre espera, la icona surt grisa amb els
minuts que falten. El compte és al `RateLimiter` de Laravel (memòria cau, clau per alumne i check):
no afegeix cap taula ni camp, caduca sol i no se'l salta canviant de navegador o de sessió. El
resultat compta com una verificació del professor (lot manual amb `llancat_per` = l'alumne). Verificar
la tasca, el bloc o el mòdul sencer continua sent només per als professors.

## Accions

Les accions són scripts o playbooks que llança el professor (no puntuen): posar contrasenya,
instal·lar l'agent de monitoratge... Cada execució queda a `execucions_accio` per alumne, amb
l'estat (`ok`, `changed`, `failed`, `unavailable`, `error`, `timeout`) i la sortida emmascarada.

```bash
php artisan heimdeye:action "Contrasenya de l'usuari jaume" --student=alumne01 --simulate
php artisan heimdeye:action 4 --student=alumne01 --student=alumne02 --host=pve --param=usuari=jaume
php artisan heimdeye:action 4 --queue          # tots els alumnes, a la cua
```

- Cada alumne és una execució a part (un `ansible-playbook` o un script per alumne) i un
  treball de la cua propi: un alumne amb una variable que falta o un equip que no respon no
  afecta els altres, i el temps màxim de la versió és per alumne.
- S'executa la versió vigent quan es llança, encara que després se'n desi una altra.
- `--simulate` executa amb `--check --diff`: no canvia res i mostra què canviaria. Les tasques
  `command` i `shell` se salten en simular, així que una simulació verda no ho garanteix tot.
- `--host` limita els tipus d'equip als que fa servir el codi; `--param` dona valor als
  paràmetres declarats.
- Si la versió té `checks_verificacio`, quan l'acció acaba per a un alumne es llancen aquests
  checks per a ell (no en simular).

### Al panell

Menú Accions → Llista d'accions (`/admin/accions`):

- Agrupada per bloc (plegable) i ordenada per **posició** `bloc.acció` (`Action::orderByPosition`), com
  els checks; les accions sense bloc van al final del mòdul. El mòdul surt només amb el codi.
- Filtres per curs (per defecte l'actual), mòdul, bloc, executor, nom i estat de la darrera execució
  real per a tots o algun alumne.
- Icona d'estat segons la darrera execució real (les simulacions no compten) de cada alumne
  actiu: verd = tots ok/changed amb la versió vigent, blau = encara falten alumnes o n'hi ha
  que la tenen d'una versió anterior, taronja = ha fallat per a algun, vermell = ha fallat per
  a tots, gris = mai executada.
- A l'historial, una graella amb un quadre per alumne: verd si la darrera execució va bé amb
  la versió vigent, verd clar amb el número de versió si va bé amb una d'anterior, taronja o
  vermell si ha fallat, gris si no s'ha executat mai. Només si hi ha alumnes amb una versió
  anterior surt el botó «Executar amb la vN», amb aquests alumnes ja marcats.
- Botons Versions, Historial, Editar darrera versió, Simular (només Ansible) i Executar.
- Editar no modifica mai una versió: si canvia el codi, els paràmetres, el temps màxim o els
  checks de verificació, es crea la versió següent, amb un comentari opcional del canvi.
  L'executor també es pot canviar (crea una versió nova, que cal provar), i l'acció es pot
  moure a un altre curs i mòdul (les versions i l'historial la segueixen; es treuen els checks
  de verificació, que són del mòdul antic). Els checks es poden moure igual a una altra tasca.
- Les simulacions no compten per a l'estat ni surten a l'historial: després de Simular es veu
  el resultat a «Darrera simulació» de l'acció.
- A l'editor (nova acció o editar), el botó **Provar** simula o executa el codi del formulari
  sense desar-lo, o executa un check per verificar-ne l'efecte. Els resultats surten a la secció
  Proves i no es desen enlloc. Una versió nova no es pot desar sense haver provat el codi tal com és,
  ni si no passa les comprovacions de `hosts:` i de secrets.
  Les proves van per la cua (un treball per alumne), perquè Cloudflare talla les peticions als
  100 s: la secció Proves les mostra «en cua» i s'omple a mesura que acaben. Cal un worker en marxa.
- Si una execució falla abans de tenir resultat (p. ex. falta un paràmetre), queda a l'historial
  en estat `error` i l'excepció va al log de Laravel.
- Si hi ha feines a la cua que cap worker no processa, el panell ho avisa a dalt de tot.
- En llançar per a un sol alumne, els paràmetres es mostren calculats amb les seves variables
  (`{{ ordre }}`...) i es poden modificar. Només s'envien els que difereixen del valor per defecte.

### Desplegaments

Per garantir que una acció acaba aplicada a tots els alumnes triats, encara que algun equip
estigui apagat o falli. A **Executar** es marca «Fins que tots estiguin bé» i es tria cada quant es
reintenta (minuts o hores; 1 h per defecte) i fins quan (7 dies per defecte; buit = sense límit).
Es crea un desplegament (`desplegaments`, una fila per alumne a `desplegament_objectius`) i se'n
llança el primer intent.

- `heimdeye:deployments` (cada minut) mira el resultat del darrer intent de cada alumne: és **bé**
  si totes les seves execucions són `ok` o `changed` i, si la versió té checks de verificació,
  si aquests també passen (o surten omesos). Qualsevol altre resultat
  (`failed`, `error`, `unavailable`, `timeout`, `caducada`...) el deixa **fallant**.
- Quan toca, torna a llançar l'acció **amb la versió vigent** només als que no estan bé ni en marxa:
  si es corregeix el codi, el següent intent ja va amb la correcció. Cada intent és un lot normal
  (`execucions.desplegament_id`) i surt a l'historial de l'acció.
- S'acaba quan tots estan bé o exclosos (**completat**), quan passa el límit (**límit assolit**,
  després d'esperar els intents en marxa) o quan el professor l'atura. Qui l'ha creat rep un avís
  a la campaneta del panell (`notifications`). Un desplegament completat no es reobre: si després
  canvia l'acció, se'n llança un de nou.
- De nit (de 20 min abans a 60 min després de `HEIMDEYE_NIGHTLY_AT`) no es llancen intents, perquè
  els checks nocturns i el desplegament de l'aplicació esperen la cua buida.
- Menú **Accions → Desplegaments**: llista (per defecte els que estan en curs) i seguiment amb una
  fila per alumne (estat, intents, versió amb què ha quedat bé, darrer resultat i sortida), i els
  botons Intentar ara, Interval i límit, Aturar, Reprendre (aturat o al límit) i Excloure/Incloure.

## Incidències

Una incidència és una avaria intencionada que el professor injecta als equips dels alumnes
perquè la resolguin. Fa servir les accions per trencar i els checks per saber si ja està
arreglada; HeimdEye en deixa constància per alumne.

- **Definició** (menú Accions → Incidències, `/admin/incidencies`): nom, mòdul, bloc, tasca
  (opcional: un bloc pot tenir incidències diferents per tasca), equip, el **símptoma** que llegirà l'alumne, els **minuts entre verificacions**
  (`minuts_verificacio`; buit: 10) i les notes del professor. Una incidència pot ser una categoria
  (p. ex. DNS) amb moltes opcions. Cada **opció** és una acció, amb el seu símptoma opcional (buit: el de la incidència),
  (millor marcada com a «acció d'avaria», `accions.es_incidencia`) amb valors per als seus
  paràmetres, el **check de resolució**, una acció de **reparació** opcional (rep els mateixos
  paràmetres) i un **pes** per al sorteig. Una mateixa acció amb un paràmetre diferent pot fer
  diverses opcions (p. ex. `AVARIA=0..5`).
- **Equip**: amb ssh i Ansible limita on s'executen les accions; amb l'agent és informatiu
  (mana el `# hosts:` de cada acció).
- **Llançar**: es trien alumnes, el mode (a l'atzar per pes, sense repetir opcions que
  l'alumne ja ha tingut; o la mateixa per a tothom), quantes avaries per alumne i un termini
  opcional. El segon pas mostra qui rep què i es pot canviar (queda com a mode `manual`). Els
  alumnes que ja en tenen una d'activa d'aquesta incidència no la reben. Cada opció es llança
  com una execució normal de la seva acció (un lot per opció).
- **Seguiment** (`incidencies_alumne`, `App\Runner\Incidents\IncidentTracker`):
  `pendent` mentre s'executa l'acció → `verificant` quan acaba bé (es llança el check, que
  ha de fallar) → `oberta` → `resolta` quan qualsevol execució del check passa després de la
  injecció (la de l'alumne, la del professor o, si el check no és de tipus incidència, la nocturna),
  amb el temps que ha trigat.
  Desviacions: `error` (l'acció ha fallat o no es pot llançar), `no_efectiva` (el check ja
  passava), `caducada` (l'agent no l'ha recollida), `tancada` i `reparada` (professor).
- A la pàgina de seguiment (es refresca sola): Comprovar (llança el check), Reparar (acció de
  reparació), Tancar (sense reparar res), i l'historial de l'acció amb la sortida.
- No donen punts. El check de resolució és millor que sigui de tipus **incidència**
  (`CheckKind::Incident`): no puntua ni surt a cap recompte (bloc, mòdul, tasca ni leaderboard),
  no té dates, i no s'executa a la ronda nocturna ni amb «Verificar» d'una tasca, un bloc o el
  mòdul. El llança el seguiment de la incidència, o algú d'un en un. Si és un check normal d'un
  bloc, es continua comportant com sempre (i l'avaria no treu punts assolits, només surt
  «ara no passa»).
- **L'alumne** no veu cap check de resolució fins que ha rebut l'avaria (estat `verificant`,
  `oberta`, `resolta`, `tancada` o `reparada`; mai `pendent`, `error`, `caducada` ni
  `no_efectiva`). Llavors hi veu el nom de la incidència, el símptoma, el termini si n'hi ha i
  l'estat (Comprovant, Oberta, Resolta o Tancada), sense el nom del check, missatges, sortida ni
  codi, i només les execucions fetes després d'injectar-la. El pot verificar mentre la té oberta
  i, si el llançament té termini, fins que s'acaba.
- Bloc 12 (correu): `php artisan db:seed --class=Block12IncidentsSeeder --force`, després del
  `Block12CorreuSeeder`. Crea la tasca «Pas 15 · Incidències» amb cinc casos (servei, DNS, router,
  Proxmox i seguretat) de sis variants cada un, amb els checks de tipus incidència i les accions
  d'avaria i de reparació. Entra a l'LXC mail i a ns1 des del Proxmox (cal `qemu-guest-agent` a
  ns1). No llança res i, un cop llançada la sessió, no es pot tornar a executar.
- Exemple: `php artisan db:seed --class=Tiquet2TecnoServeisSeeder --force` (tiquet 2 del projecte
  AWS TecnoServeis). Crea els checks de les proves F1-F8 (més R2 i la política), les accions que
  munten el tiquet (SG del 80, tancar el que sobra als SG, nftables, NACL, Flow Logs, tot alhora,
  un escaneig de prova i, a part, recrear el gateway o el web amb la IP fixa de l'R2) i la
  incidència «La web de TecnoServeis no respon» amb 7 avaries (les 6 de l'antic `incident.sh` i
  el DNAT a un port equivocat), tot executat per l'agent amb rol `aws` (AWS CLI, python3 i SSM).
  **Abans esborra** els checks i les incidències de la tasca «Tiquet 2» i les accions del bloc que
  crea ell (pel nom); la resta del bloc (altres tiquets) no es toca.
  `Tiquet1TecnoServeisSeeder` fa el mateix amb els checks de les proves P1-P8 i els requisits del
  tiquet 1 (tasca «Tiquet 1»; només n'esborra els checks), perquè els alumnes revisin el punt de partida.
  Cada check i acció porta només les funcions que fa servir (`TecnoServeisCode`). Per posar al dia
  el que ja hi ha sense esborrar res (versió nova on el codi, els paràmetres o els checks de
  verificació canvien; descripcions al dia; crea les accions noves del tiquet 2):
  `php artisan db:seed --class=TecnoServeisCodiSeeder --force`.
  Va al mòdul `0378` (curs actual), bloc 3, tasca «Tiquet 2»; es pot canviar amb
  `HEIMDEYE_INCIDENCIA_MODUL`, `HEIMDEYE_INCIDENCIA_BLOC` i `HEIMDEYE_INCIDENCIA_TASCA`.

## Agent de les instàncies

Per a alumnes amb instàncies efímeres que HeimdEye no pot abastar (p. ex. AWS Learner Lab, on
les IP canvien i les màquines es recreen), l'alumne instal·la un **agent** que truca a HeimdEye
i recull la feina pendent. El codi de l'agent és a [`agent/`](agent/) (un sol binari en Go).

Model **pull**: la connexió sempre surt de la instància cap a HeimdEye, mai al revés, així que no
cal obrir cap port ni conèixer la IP. Tot va per HTTPS i l'alumne s'autentica amb un token.

- **Token.** El genera i el revoca el professor des de la fitxa de l'alumne (botons «Generar» i
  «Revocar token»). No es mostra sol: la fitxa ensenya la **comanda d'instal·lació** ja feta, a
  punt per donar a l'alumne. Revocar-lo vol dir regenerar-ne un de nou.
- **Instàncies.** En arrencar, l'agent es registra amb un `--hostname` que identifica la
  instància i fa de **rol** per a la capçalera `# hosts:` de les accions (web, bd, dns...). Un
  alumne pot tenir-ne diverses. Cada *long poll* compta com a batec; sense batec durant
  `heimdeye.agent.inactive_after_seconds` (5 min per defecte), `heimdeye:agent-prune` la marca
  inactiva i cancel·la la feina que tingués en curs.
- **Vista d'instàncies.** A *Inventari → Instàncies* es veuen les instàncies del curs actual amb
  l'alumne propietari, l'estat (activa/inactiva), la IP i el darrer batec (es refresca sol). Com
  que són efímeres i es donen de baixa soles, no cal filtrar-les. Des de cada fila el professor pot
  **obrir la consola** d'aquella instància o **llançar-hi un check d'agent** d'aquell alumne.
- **Accions d'agent.** Es creen amb l'executor `agent` i codi bash amb `# hosts: <rol>`. En
  llançar-les, la feina queda **pendent** a `execucions_accio` fins que l'agent de la instància la
  recull (*long polling*, resposta quasi immediata). L'agent l'executa en memòria, com a root, i
  en retorna el codi de sortida i la sortida (convencions `HEIMDEYE_MSG`/`HEIMDEYE_OMES` de sempre).
  Si ningú no la recull dins la finestra de caducitat (`caducitat_agent_seg` de l'acció, o
  `heimdeye.agent.expiry_seconds`, 15 min per defecte), queda **caducada**.
- **Checks d'agent.** Es creen igual (executor `agent`, `# hosts: <rol>`) i verifiquen la
  configuració de la instància. Es **llancen des de HeimdEye** (com qualsevol check: des de la
  tasca o la graella), no amb cap comanda de l'alumne. La feina pendent va a part, a la taula
  `feines_agent`, perquè l'estat pendent no afecti els càlculs de nota ni el leaderboard; quan
  arriba el resultat es desa una execució normal a `execucions_check` i s'actualitza l'estat de
  l'alumne. El resultat segueix les convencions de sempre: `exit 0` → **assolit**, exit ≠ 0 →
  **no assolit**, `HEIMDEYE_OMES:` → **omès**, temps màxim → **temps excedit**, i si ningú no el
  recull a temps → **no disponible**. Recomanat un sol rol per check.
- **Provar des de l'editor.** El botó «Provar» de les accions i els checks d'agent deixa l'esborrany
  pendent a `proves_agent` perquè el reculli la instància activa de cada alumne triat; el resultat
  surt a la secció Proves de la pàgina, com qualsevol altra prova, i no es desa enlloc. Si l'alumne
  no té cap instància activa amb el rol del codi, la prova falla de seguida i ho diu. Si ningú no la
  recull en `heimdeye.agent.test_expiry_seconds` (2 min), caduca. En llançar una acció o un check
  d'agent, HeimdEye avisa dels alumnes que ara no tenen la instància activa.
- **Consola interactiva.** Des de *Inventari → Instàncies*, amb el botó «Obrir consola» d'una
  fila, el professor obre una consola d'una instància activa (la pàgina de la consola ja no surt
  al menú). És el mateix model pull: HeimdEye deixa la sessió pendent, l'agent la
  recull i obre un **bash persistent** a la instància; l'entrada que s'escriu i la sortida que
  torna viatgen com a missatges pel mateix canal de sortida (`/api/agent/console/*`). El directori i
  les variables es mantenen entre comandes. És una **consola de comandes** (no un terminal PTY: no
  admet programes a pantalla completa com vim o top). Tot queda registrat (qui obre, quina
  instància, quan, i l'entrada i la sortida) a `sessions_consola_agent` i `missatges_consola` — eina
  docent i auditable. La sessió es tanca des de HeimdEye, per inactivitat
  (`heimdeye.agent.console_idle_seconds`) o si la instància deixa de respondre.
- **Seguretat.** L'alumne és root a la seva instància (ja ho era). Cap secret de HeimdEye no hi
  pot arribar en clar: les accions i els checks d'agent, com els d'`ssh`, no poden fer servir
  secrets. L'agent és transparent i no esborra cap rastre; tant la feina com les sessions de consola
  queden registrades a HeimdEye, no a la màquina de l'alumne.
- **Altres entorns (WSL, AWS).** L'agent és un binari Linux portable, així que també corre dins una
  **WSL** de Windows. Per defecte el servei corre sota l'usuari que llança el `sudo` (el del
  `whoami`) i n'hereta l'entorn i les credencials; `--user <usuari>` en força un altre i `--user
  root` el força a root. Així, si l'alumne hi té l'**AWS CLI** configurat, el codi pot cridar
  `aws ...` amb les seves credencials (que no passen mai per HeimdEye) per inspeccionar o alterar els
  seus recursos — p. ex. injectar una incidència al seu AWS i verificar-ne la reparació. El codi es
  personalitza amb les variables de l'alumne (`HE_USUARI`, `HE_NOM_COMPLET`, `HE_ORDRE`...),
  útils per filtrar recursos per etiqueta.

### API (`routes/api.php`)

Totes amb el token a `Authorization: Bearer`. A Cloudflare Access cal una regla de **Bypass** per
a `/api/agent/*`, perquè l'agent no passa pel login de Google.

| Mètode i ruta | Fa |
| --- | --- |
| `POST /api/agent/register` | Alta o reactivació de la instància (hostname, IP, sistema, versió). |
| `GET /api/agent/poll` | *Long poll*: retorna la feina pendent del rol (acció o check), o `null`. Compta com a batec. Cada feina porta un `id` opac que l'agent torna tal qual. |
| `POST /api/agent/result` | Resultat d'una feina: `task_id` (el mateix `id`), `exit_code`, `output` i, opcionalment, `duration_ms` i `timed_out`. Segons la forma del `task_id` (enter o `check:<id>`), el servidor l'encamina a l'acció o al check. |
| `GET /api/agent/console/{sessió}/pull` | Consola: *long poll* de l'entrada que ha escrit el professor; retorna també `closed` quan la sessió es tanca. Una sessió de consola arriba pel `poll` normal amb `id` `console:<id>` i `console: true`. |
| `POST /api/agent/console/{sessió}/push` | Consola: la sortida que genera el bash de la instància; retorna `closed`. |
