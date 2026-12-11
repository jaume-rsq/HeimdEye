<?php

namespace Database\Seeders;

use App\Enums\CheckKind;
use App\Enums\Executor;
use App\Models\Block;
use App\Models\Module;
use Illuminate\Database\Seeder;

/**
 * Bloc 13 (unitat «Contenidors i WordPress», 14/12/2026-08/01/2027, 17 h): una tasca per cada pas de
 * l'enunciat, en el seu ordre, amb checks numerats <bloc>.<pas>.<n> (p. ex. «13.7.3 ...»).
 *
 * On corre cada check:
 *  - «ssh» a la VM docker (grup vm_docker, 10.X.0.22): és l'únic equip que HeimdEye veu (la regla
 *    «HeimdEye docker» només obre el 22). Des d'allà es mira Docker, el Compose de /opt/wp, els
 *    certificats, les còpies i WordPress mateix (PHP dins del contenidor wp amb wp-load.php, de
 *    manera que no depèn del nom de la base de dades ni del seu prefix).
 *  - «ssh» al servidor de correu (grup vm_mail, bloc 12) i al router (grup vm_router, MikroTik).
 *  - «local» (HeimdEye): el que es veu des de l'aula (el DNAT del port 8080) i des d'Internet.
 *
 * Els checks NO canvien res. No suposen cap nom d'administrador: cada alumne tria el seu.
 * Els textos per a l'alumne diuen què s'ha d'aconseguir, no com.
 *
 * Prerequisit (es crea al panell, no al seeder): tipus d'equip «docker» (grup vm_docker, adreça
 * {{ip_docker}}) i la variable de mòdul ip_docker = 10.{{x}}.0.22.
 *
 * Els punts es mantenen un cop assolits. Actius del 14/12 a l'11/01 (l'11/01 s'executa la ronda
 * de les 02:00 de la nit anterior com a última; actiu_fins és un dia complet). Idempotent: no
 * toca el codi dels checks que ja tenen versions (es corregeix des del panell).
 *
 * Mòdul 9991, bloc 13. S'executa amb: php artisan db:seed --class=Block13ContenidorsSeeder --force
 */
class Block13ContenidorsSeeder extends Seeder
{
    private const FROM = '2026-12-14';

    private const UNTIL = '2027-01-11';

    private const LIMIT = '2027-01-11 23:59:59';

    /** Capçalera comuna dels checks ssh a la VM docker. */
    private const DOCKER = <<<'SH'
        # hosts: vm_docker
        Z="$HE_NOM_DNS.$HE_NOM_DOMINI"      # zona de l'alumne
        msg() { echo "HEIMDEYE_MSG: $*"; }
        fail() { msg "$@"; exit 1; }
        cd /opt/wp 2>/dev/null || fail "no existeix /opt/wp (el projecte de Compose)"
        DK='sudo -n docker'
        SH;

    /** Executa PHP de WordPress dins del contenidor wp (el codi entra per stdin). */
    private const WPPHP = <<<'SH'
        wpphp() {
          { echo '<?php $_SERVER["HTTP_HOST"]="localhost"; $_SERVER["HTTPS"]="on"; define("WP_USE_THEMES", false); require "/var/www/html/wp-load.php";'; cat; } \
            | $DK compose exec -T wp php 2>/dev/null | tail -n 1
        }
        SH;

    /** Còpies de seguretat candidates: fitxers recents de còpia en llocs habituals. */
    private const COPIES = <<<'SH'
        CANDS=$(sudo -n find /opt /var/backups /root /srv /home /mnt -xdev -maxdepth 4 -type f \
          \( -name '*.tar' -o -name '*.tar.gz' -o -name '*.tgz' -o -name '*.sql' -o -name '*.sql.gz' -o -name '*.zip' \) \
          -mtime -7 -not -path '/opt/wp-restore/*' -not -path '*/.cache/*' 2>/dev/null \
          | grep -i -E 'wp|word|backup|copia|còpia' )
        SH;

    /** Comú als checks locals que fan ssh al router (Linux o MikroTik). */
    private const ROUTER = <<<'SH'
        opts=(-o BatchMode=yes -o ConnectTimeout=5 $HE_SSH_OPTS)
        [ -n "$HE_SSH_KEY" ] && opts+=(-i "$HE_SSH_KEY")
        msg() { echo "HEIMDEYE_MSG: $*"; }
        fail() { msg "$@"; exit 1; }
        r() { ssh "${opts[@]}" "$HE_SSH_USER@$HE_IP_ROUTER" "$@"; }
        so=$(r ':put routeros' 2>/dev/null | tr -d '\r'); rc=$?
        if [ "$so" = routeros ]; then sistema=mikrotik
        elif r 'true' >/dev/null 2>&1; then sistema=linux
        else fail "HeimdEye no pot entrar al router ($HE_IP_ROUTER)"; fi
        SH;

    public function run(): void
    {
        $module = Module::where('codi', '9991')->firstOrFail();

        $block = Block::updateOrCreate(
            ['modul_id' => $module->id, 'numero' => 13],
            ['titol' => 'Contenidors i WordPress', 'data_inici' => self::FROM, 'data_fi' => '2027-01-08', 'posicio' => 13],
        );

        foreach ($this->tasks() as $position => [$title, $statement, $checks]) {
            $this->task($block, $position + 1, $title, $statement, $checks);
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: list<array<string, mixed>>}> títol, enunciat, checks
     */
    private function tasks(): array
    {
        return [
            ['Pas 1 · La VM docker i Docker', 'Crea la VM docker a la DMZ (10.X.0.22), prepara l\'accés de HeimdEye, sincronitza l\'hora i instal·la Docker CE des del repositori oficial.', [
                $this->c('13.1.1', 'HeimdEye entra a la VM docker',
                    'HeimdEye entra a la VM docker (10.X.0.22) per SSH com a jaume amb la seva clau i amb sudo sense contrasenya. Comprova-ho: `ssh jaume@10.X.0.22 sudo -n true`.',
                    'comprovar que HeimdEye pot administrar la VM docker.',
                    'sense aquest accés no es pot comprovar res més. A la feina, el professor o el monitoratge entren al servidor amb un usuari i una clau, mai amb una contrasenya compartida.',
                    self::DOCKER."\n".<<<'SH'
                        sudo -n true 2>/dev/null || fail "jaume no té sudo sense contrasenya a $(hostname)"
                        msg "accés correcte a $(hostname), amb sudo"
                        SH),
                $this->c('13.1.2', 'Hora sincronitzada amb l\'aula',
                    'La VM té l\'hora sincronitzada i el servidor d\'hora és el de l\'aula (192.168.20.11). Comprova-ho: `timedatectl` i `chronyc sources`.',
                    'comprovar que el rellotge de la VM és fiable i usa el NTP de l\'aula.',
                    'els certificats, el doble factor (TOTP) i els registres depenen de l\'hora. Ubuntu 26.04 usa NTS per defecte, que necessita el TCP 4460: amb el tallafocs tancat l\'hora no se sincronitza i el doble factor falla.',
                    self::DOCKER."\n".<<<'SH'
                        [ "$(timedatectl show -p NTPSynchronized --value 2>/dev/null)" = yes ] || fail "l'hora no està sincronitzada (timedatectl diu NTPSynchronized=no)"
                        if chronyc -n sources 2>/dev/null | grep -q "$HE_IP_DNS_AULA" \
                          || timedatectl timesync-status 2>/dev/null | grep -q "$HE_IP_DNS_AULA" \
                          || grep -rqs "$HE_IP_DNS_AULA" /etc/chrony /etc/systemd/timesyncd.conf /etc/systemd/timesyncd.conf.d 2>/dev/null; then
                          msg "hora sincronitzada amb $HE_IP_DNS_AULA"
                        else
                          fail "hora sincronitzada, però no amb el servidor de l'aula ($HE_IP_DNS_AULA)"
                        fi
                        SH),
                $this->c('13.1.3', 'Docker CE instal·lat del repositori oficial',
                    'Docker CE és instal·lat del repositori d\'APT de Docker i el servei està en marxa. Comprova-ho: `docker version` i `apt-cache policy docker-ce`.',
                    'comprovar que Docker s\'ha instal·lat de la manera recomanada per a servidors.',
                    'el paquet de la distribució (docker.io) i el de Docker no reben les mateixes actualitzacions. En producció s\'instal·la des del repositori del fabricant perquè les correccions de seguretat arribin amb apt.',
                    self::DOCKER."\n".<<<'SH'
                        dpkg -s docker-ce >/dev/null 2>&1 || fail "no hi ha el paquet docker-ce (heu instal·lat docker.io?)"
                        grep -rqs 'download.docker.com' /etc/apt/sources.list /etc/apt/sources.list.d || fail "no hi ha el repositori download.docker.com a APT"
                        systemctl is-active --quiet docker || fail "el servei docker no està en marxa"
                        msg "Docker CE $($DK version --format '{{.Server.Version}}' 2>/dev/null) en marxa"
                        SH),
                $this->c('13.1.4', 'Cap imatge latest ni hello-world',
                    'La VM no té cap imatge amb l\'etiqueta `latest` ni la imatge hello-world. Comprova-ho: `docker image ls`.',
                    'comprovar que les imatges són de versió fixa i que s\'ha netejat la de prova.',
                    '`latest` no és una versió: canvia sense avís i fa que dos servidors "iguals" no ho siguin. A més, una imatge de prova oblidada és superfície d\'atac i espai ocupat.',
                    self::DOCKER."\n".<<<'SH'
                        bad=$($DK image ls --format '{{.Repository}}:{{.Tag}}' | grep -E ':latest$|^hello-world:')
                        [ -z "$bad" ] || fail "imatges que cal esborrar: $(echo $bad | tr '\n' ' ')"
                        msg "$($DK image ls -q | wc -l) imatges, cap amb latest"
                        SH),
            ]],

            ['Pas 2 · WordPress en contenidors', 'Copia l\'esquelet a /opt/wp, posa les contrasenyes a .env (600), aixeca WordPress i MariaDB i comprova la persistència i que el 3306 no és visible.', [
                $this->c('13.2.1', 'El docker-compose.yml és vàlid',
                    'A /opt/wp hi ha un docker-compose.yml que Docker accepta. Comprova-ho: `cd /opt/wp && docker compose config -q`.',
                    'comprovar que el projecte de Compose és a la ruta indicada i es pot interpretar.',
                    'tot l\'escenari es descriu en aquest fitxer: és la documentació executable del servei i el que permet tornar-lo a aixecar igual.',
                    self::DOCKER."\n".<<<'SH'
                        [ -f docker-compose.yml ] || fail "no hi ha /opt/wp/docker-compose.yml"
                        out=$($DK compose config -q 2>&1) || fail "docker compose config: $(echo "$out" | head -n 1 | cut -c1-120)"
                        msg "docker-compose.yml vàlid"
                        SH),
                $this->c('13.2.2', 'Els serveis wp i db estan en marxa',
                    'Els serveis `wp` (WordPress) i `db` (MariaDB) estan en marxa. Comprova-ho: `docker compose ps`.',
                    'comprovar que els dos contenidors funcionen.',
                    'un contenidor és un procés: si està aturat o es reinicia sense parar, el servei no existeix. `ps` és la primera ordre de diagnòstic.',
                    self::DOCKER."\n".<<<'SH'
                        run=$($DK compose ps --status running --services 2>/dev/null)
                        for s in wp db; do echo "$run" | grep -qx "$s" || fail "el servei $s no està en marxa"; done
                        msg "wp i db en marxa"
                        SH),
                $this->c('13.2.3', '.env en 600 i cap contrasenya al Compose',
                    'El fitxer `.env` té permisos 600 i el `docker-compose.yml` no conté cap contrasenya escrita. Comprova-ho: `ls -l .env` i `grep -i pass docker-compose.yml`.',
                    'comprovar que els secrets són fora del fitxer que es comparteix.',
                    'el Compose es lliura, es puja a repositoris i es comparteix en documents; les contrasenyes no poden anar dins. Un `.env` amb permisos restringits és el mínim.',
                    self::DOCKER."\n".<<<'SH'
                        [ -f .env ] || fail "no hi ha /opt/wp/.env"
                        mode=$(sudo -n stat -c %a .env)
                        [ "$mode" = 600 ] || fail ".env té permisos $mode (ha de ser 600)"
                        lit=$(grep -n -i -E '^[[:space:]]*-?[[:space:]]*"?[A-Za-z0-9_]*(PASS|SECRET)[A-Za-z0-9_]*"?[[:space:]]*[:=][[:space:]]*"?[^$"[:space:]#]' docker-compose.yml | grep -v -i '_FILE' | head -n 1)
                        [ -z "$lit" ] || fail "contrasenya escrita al docker-compose.yml: línia ${lit%%:*}"
                        msg ".env amb permisos 600 i cap contrasenya al Compose"
                        SH),
                $this->c('13.2.4', 'El 3306 no és visible',
                    'El port 3306 de la base de dades no escolta a la VM ni està publicat per cap contenidor. Comprova-ho: `ss -tlnp` i `docker ps`.',
                    'comprovar que només WordPress, dins la xarxa de Docker, arriba a la base de dades.',
                    'Docker publica els ports sense passar pel tallafocs de l\'amfitrió: un `ports: 3306:3306` oblidat deixa la base de dades oberta a tota la xarxa.',
                    self::DOCKER."\n".<<<'SH'
                        ss -tlnH | awk '{print $4}' | grep -q -E ':3306$' && fail "el port 3306 escolta a la VM"
                        $DK ps --format '{{.Names}} {{.Ports}}' | grep -E -- '->3306' && fail "un contenidor publica el 3306"
                        msg "el 3306 no és visible"
                        SH),
                $this->c('13.2.5', 'Les dades viuen en volums',
                    'Les dades de WordPress (`/var/www/html`) i de MariaDB (`/var/lib/mysql`) són en volums, fora dels contenidors. Comprova-ho: `docker inspect`.',
                    'comprovar la persistència.',
                    'els contenidors són efímers: sense volum, recrear-lo (una actualització) esborra la base de dades i els fitxers pujats.',
                    self::DOCKER."\n".<<<'SH'
                        chk() {
                          cid=$($DK compose ps -q "$1" 2>/dev/null | head -n 1)
                          [ -n "$cid" ] || fail "el servei $1 no té contenidor"
                          $DK inspect -f '{{range .Mounts}}{{.Destination}} {{.Type}}{{"\n"}}{{end}}' "$cid" | grep -q -E "^$2 (volume|bind)$" \
                            || fail "$1: $2 no és en un volum"
                        }
                        chk wp /var/www/html
                        chk db /var/lib/mysql
                        msg "wp i db amb les dades en volums"
                        SH),
            ]],

            ['Pas 3 · Imatge pròpia i HTTPS', 'Escriu el Dockerfile, construeix <usuari>/wp-empresa:1.0, copia el wildcard a /opt/wp/certs i activa HTTPS (només TLS 1.2 i 1.3).', [
                $this->c('13.3.1', 'El servei fa servir la imatge pròpia',
                    'El servei `wp` fa servir una imatge `<usuari>/wp-empresa:<versió>` construïda per vosaltres. Comprova-ho: `docker compose ps` i `docker image ls`.',
                    'comprovar que s\'ha passat de la imatge oficial a una de pròpia.',
                    'una imatge pròpia deixa escrita en un fitxer la configuració del servidor: és reproduïble, es versiona i no depèn de canvis fets a mà dins d\'un contenidor.',
                    self::DOCKER."\n".<<<'SH'
                        cid=$($DK compose ps -q wp 2>/dev/null | head -n 1)
                        [ -n "$cid" ] || fail "el servei wp no té contenidor"
                        img=$($DK inspect -f '{{.Config.Image}}' "$cid")
                        echo "$img" | grep -q -E "^$HE_USUARI/wp-empresa:[0-9]" || fail "el servei fa servir $img (ha de ser $HE_USUARI/wp-empresa:<versió>)"
                        msg "imatge $img"
                        SH),
                $this->c('13.3.2', 'Dockerfile amb versió fixa i sense claus',
                    'Hi ha un Dockerfile basat en `wordpress:<versió>` (no `latest`) que no copia cap certificat ni clau. Comprova-ho: `head Dockerfile`.',
                    'comprovar que la imatge parteix d\'una versió fixa i que la clau privada no hi entra.',
                    'la clau privada dins d\'una imatge viatja amb ella a qualsevol registre o còpia, i qui té la imatge té la clau. Els certificats es munten en temps d\'execució, de només lectura.',
                    self::DOCKER."\n".<<<'SH'
                        [ -f Dockerfile ] || fail "no hi ha /opt/wp/Dockerfile"
                        grep -q -E '^FROM[[:space:]]+wordpress:[0-9]' Dockerfile || fail "el Dockerfile no parteix de wordpress:<versió> (amb etiqueta fixa)"
                        grep -q -i -E '^FROM[[:space:]].*:latest' Dockerfile && fail "el Dockerfile fa servir latest"
                        grep -i -E '^(COPY|ADD)' Dockerfile | grep -q -i -E 'cert|\.key|\.pem|privkey' && fail "el Dockerfile copia certificats o claus a la imatge"
                        msg "Dockerfile: $(grep -m1 -E '^FROM' Dockerfile)"
                        SH),
                $this->c('13.3.3', 'HTTPS amb certificat de Let\'s Encrypt de producció',
                    'El port 443 de la VM serveix `wp.<usuari>.smix2.julioantonio.cat` amb un certificat de Let\'s Encrypt de producció (no de staging), vigent i vàlid per a aquest nom. Comprova-ho: `openssl s_client -connect 10.X.0.22:443 -servername wp.<usuari>.smix2.julioantonio.cat`.',
                    'comprovar que el web es serveix per HTTPS amb un certificat de confiança.',
                    'un certificat de staging o autosignat fa saltar l\'avís al navegador i ensenya als usuaris a ignorar-lo. El wildcard es reutilitza perquè Let\'s Encrypt limita les emissions.',
                    self::DOCKER."\n".<<<'SH'
                        pem=$(echo | timeout 8 openssl s_client -connect 127.0.0.1:443 -servername "wp.$Z" 2>/dev/null | openssl x509 2>/dev/null)
                        [ -n "$pem" ] || fail "el port 443 no serveix cap certificat"
                        iss=$(echo "$pem" | openssl x509 -noout -issuer)
                        echo "$iss" | grep -q "Let's Encrypt" || fail "l'emissor no és Let's Encrypt: ${iss#issuer=}"
                        echo "$iss" | grep -q -i -E 'STAGING|fake' && fail "és un certificat de staging: ${iss#issuer=}"
                        echo "$pem" | openssl x509 -noout -checkend 0 >/dev/null || fail "el certificat ha caducat"
                        echo "$pem" | openssl x509 -noout -checkhost "wp.$Z" | grep -q 'does match' || fail "el certificat no és vàlid per a wp.$Z"
                        msg "certificat de Let's Encrypt vàlid per a wp.$Z fins al $(echo "$pem" | openssl x509 -noout -enddate | cut -d= -f2)"
                        SH),
                $this->c('13.3.4', 'Només TLS 1.2 i 1.3',
                    'El port 443 accepta TLS 1.2 o 1.3 i rebutja TLS 1.1 i anteriors. Comprova-ho: `openssl s_client -connect 10.X.0.22:443 -tls1_1 -cipher \'DEFAULT@SECLEVEL=0\'`.',
                    'comprovar que la configuració de TLS no accepta protocols antics.',
                    'TLS 1.0 i 1.1 tenen atacs coneguts i estan retirats; un servidor que els accepta pot ser forçat a baixar de versió.',
                    self::DOCKER."\n".<<<'SH'
                        t() { echo | timeout 8 openssl s_client -connect 127.0.0.1:443 -servername "wp.$Z" "$@" 2>&1; }
                        t -tls1_2 | grep -q -E 'Cipher is [A-Za-z0-9]' || t -tls1_3 | grep -q -E 'Cipher is [A-Za-z0-9]' || fail "no s'accepta ni TLS 1.2 ni TLS 1.3"
                        for v in -tls1_1 -tls1; do
                          t $v -cipher 'DEFAULT@SECLEVEL=0' | grep -q -E 'Cipher is [A-Za-z0-9]' && fail "s'accepta un protocol antic ($v)"
                        done
                        msg "TLS 1.2/1.3 sí, TLS 1.1 i anteriors no"
                        SH),
                $this->c('13.3.5', 'Certificats només per a root i muntats de només lectura',
                    'La carpeta `/opt/wp/certs` només és accessible per a root i el contenidor la munta de només lectura. Comprova-ho: `ls -ld /opt/wp/certs` i el volum `:ro` del Compose.',
                    'comprovar que la clau privada està protegida a l\'amfitrió i al contenidor.',
                    'la clau privada és el secret més valuós del servidor. Cal que la llegeixi root i que ni un contenidor compromès pugui modificar-la.',
                    self::DOCKER."\n".<<<'SH'
                        sudo -n test -d certs || fail "no existeix /opt/wp/certs"
                        [ "$(sudo -n stat -c %U certs)" = root ] || fail "certs no és de root"
                        m=$(sudo -n stat -c %a certs)
                        [ "$((8#$m & 8#077))" -eq 0 ] || fail "certs té permisos $m (ha de ser només per a root)"
                        loose=$(sudo -n find certs -type f -perm /077 | head -n 1)
                        [ -z "$loose" ] || fail "fitxer amb massa permisos: $loose"
                        cid=$($DK compose ps -q wp 2>/dev/null | head -n 1)
                        mt=$($DK inspect -f '{{range .Mounts}}{{.Source}}|{{.RW}}{{"\n"}}{{end}}' "$cid" | grep -E '/certs\|')
                        [ -n "$mt" ] || fail "el contenidor wp no munta la carpeta certs"
                        echo "$mt" | grep -q 'true$' && fail "certs es munta de lectura i escriptura (cal :ro)"
                        msg "certs només per a root i muntada :ro"
                        SH),
            ]],
            ['Pas 4 · Instal·lar WordPress', 'Completa l\'assistent amb un administrador de nom no evident, el contingut de l\'empresa fictícia (tres pàgines, tres entrades i un menú) i comprova l\'HTTPS sense avisos.', [
                $this->c('13.4.1', 'WordPress instal·lat',
                    'WordPress ja no mostra l\'assistent d\'instal·lació: `https://wp.<usuari>.smix2.julioantonio.cat/wp-login.php` mostra el formulari d\'entrada.',
                    'comprovar que l\'assistent s\'ha completat.',
                    'un WordPress sense instal·lar, accessible, el pot acabar de configurar qualsevol que arribi primer, i es queda el servidor.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        [ "$(wpphp <<<'echo is_blog_installed() ? "si" : "no";')" = si ] || fail "WordPress no està instal·lat (o no respon dins del contenidor)"
                        code=$(curl -sk -m 8 -o /dev/null -w '%{http_code}' --resolve "wp.$Z:443:127.0.0.1" "https://wp.$Z/wp-login.php")
                        [ "$code" = 200 ] || fail "wp-login.php respon $code per HTTPS"
                        msg "WordPress instal·lat; el login respon"
                        SH),
                $this->c('13.4.2', 'L\'administrador té un nom no evident',
                    'Cap administrador es diu `admin`, `administrator`, `empresa` ni el vostre usuari. Comprova-ho: Usuaris → Tots els usuaris.',
                    'comprovar que el nom de l\'administrador no es pot endevinar.',
                    'els robots proven primer `admin`: si el nom no es dedueix, un atacant ha d\'encertar usuari i contrasenya.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        names=$(wpphp <<<'echo implode(" ", wp_list_pluck(get_users(["role"=>"administrator"]), "user_login"));')
                        [ -n "$names" ] || fail "no hi ha cap administrador (o WordPress no respon)"
                        for n in $names; do
                          l=$(echo "$n" | tr 'A-Z' 'a-z')
                          case "$l" in
                            admin|administrator|administrador|empresa|root|wordpress|"$HE_USUARI") fail "un administrador es diu «$n»: és massa evident" ;;
                          esac
                        done
                        msg "$(echo $names | wc -w) administrador(s), cap amb nom evident"
                        SH),
                $this->c('13.4.3', 'Contingut: tres pàgines i tres entrades',
                    'El web té com a mínim tres pàgines i tres entrades publicades, a més de les de mostra. Comprova-ho: Pàgines i Entrades al tauler.',
                    'comprovar que hi ha contingut de l\'empresa fictícia.',
                    'sense contingut no es poden provar les còpies, l\'actualització ni la restauració: una còpia d\'un web buit no demostra res.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        n=$(wpphp <<<'global $wpdb; echo (int)$wpdb->get_var("select count(*) from $wpdb->posts where post_type=\"page\" and post_status=\"publish\" and post_name<>\"sample-page\"")." ".(int)$wpdb->get_var("select count(*) from $wpdb->posts where post_type=\"post\" and post_status=\"publish\" and post_name<>\"hello-world\"");')
                        set -- $n
                        [ "${1:-0}" -ge 3 ] || fail "només ${1:-0} pàgines publicades (en calen 3)"
                        [ "${2:-0}" -ge 3 ] || fail "només ${2:-0} entrades publicades (en calen 3)"
                        msg "$1 pàgines i $2 entrades"
                        SH),
                $this->c('13.4.4', 'El web s\'obre per HTTPS sense avisos',
                    'Des de la VM, `curl https://wp.<usuari>.smix2.julioantonio.cat` (sense `-k`) respon sense error de certificat. Comprova-ho: `curl -I https://wp.<usuari>.smix2.julioantonio.cat`.',
                    'comprovar que el nom, el DNS i el certificat quadren.',
                    'si `curl` sense `-k` es queixa, el navegador també ho farà: el nom no és a la zona, el certificat no el cobreix o la cadena és incompleta.',
                    self::DOCKER."\n".<<<'SH'
                        out=$(curl -sS -m 10 -o /dev/null -w '%{http_code}' "https://wp.$Z/" 2>&1) || fail "curl sense -k falla: $(echo "$out" | tail -n 1 | cut -c1-110)"
                        case "$out" in 2*|3*) msg "https://wp.$Z respon $out sense avisos" ;; *) fail "https://wp.$Z respon $out" ;; esac
                        SH),
            ]],

            ['Pas 5 · Còpies de seguretat', 'Escriu /usr/local/sbin/backup-wp.sh (bolcat de la base de dades i còpia de wp-content), restaura la còpia en un projecte a part i esborra\'l.', [
                $this->c('13.5.1', 'L\'script de còpia és segur',
                    'Existeix `/usr/local/sbin/backup-wp.sh`, de root i no modificable per altres, amb `set -e` i `umask 077`, sense la contrasenya a la línia d\'ordres. Comprova-ho: `ls -l /usr/local/sbin/backup-wp.sh`.',
                    'comprovar que l\'script de còpia és fiable i no filtra secrets.',
                    'una contrasenya a la línia d\'ordres es veu amb `ps` a tots els usuaris; un script modificable per altres és una porta per executar codi com a root; i una còpia amb permisos oberts és una fuita de dades.',
                    self::DOCKER."\n".<<<'SH'
                        f=/usr/local/sbin/backup-wp.sh
                        sudo -n test -f "$f" || fail "no existeix $f"
                        [ "$(sudo -n stat -c %U "$f")" = root ] || fail "$f no és de root"
                        m=$(sudo -n stat -c %a "$f")
                        [ "$((8#$m & 8#022))" -eq 0 ] || fail "$f és modificable per altres (permisos $m)"
                        c=$(sudo -n cat "$f")
                        echo "$c" | grep -q -E 'set -[a-z]*e' || fail "l'script no fa set -e (ha de parar si una ordre falla)"
                        echo "$c" | grep -q -E 'umask[[:space:]]+0?77' || fail "l'script no posa umask 077 (la còpia seria llegible per altres)"
                        echo "$c" | grep -v '^[[:space:]]*#' | grep -q -E '(mysqldump|mariadb-dump|mariadb|mysql)[^|]*([[:space:]]-p[^[:space:]]|--password)' && fail "hi ha una contrasenya a la línia d'ordres"
                        msg "script correcte (permisos $m, set -e, umask 077)"
                        SH),
                $this->c('13.5.2', 'Hi ha una còpia recent i completa',
                    'Hi ha una còpia dels últims 7 dies que inclou el bolcat de la base de dades i `wp-content`. Comprova-ho: executa l\'script i mira el contingut amb `tar tzf`.',
                    'comprovar que la còpia existeix i conté les dues parts.',
                    'sense la base de dades es perden entrades, usuaris i configuració; sense wp-content es perden imatges, temes i connectors. Falten les dues? No es pot restaurar.',
                    self::DOCKER."\n".self::COPIES."\n".<<<'SH'
                        [ -n "$CANDS" ] || fail "no es troba cap còpia dels últims 7 dies (a /opt, /var/backups, /root, /srv...)"
                        has_sql=0; has_wp=0
                        while IFS= read -r f; do
                          case "$f" in
                            *.sql|*.sql.gz) has_sql=1 ;;
                          esac
                          case "$f" in
                            *.tar|*.tar.gz|*.tgz)
                              l=$(sudo -n tar tf "$f" 2>/dev/null)
                              echo "$l" | grep -q -E '\.sql(\.gz)?$' && has_sql=1
                              echo "$l" | grep -q 'wp-content' && has_wp=1 ;;
                            *.zip)
                              l=$(sudo -n unzip -l "$f" 2>/dev/null)
                              echo "$l" | grep -q -E '\.sql' && has_sql=1
                              echo "$l" | grep -q 'wp-content' && has_wp=1 ;;
                          esac
                        done <<<"$CANDS"
                        [ "$has_sql" = 1 ] || fail "la còpia no inclou el bolcat de la base de dades (.sql)"
                        [ "$has_wp" = 1 ] || fail "la còpia no inclou wp-content"
                        msg "còpia recent amb base de dades i wp-content ($(echo "$CANDS" | wc -l) fitxers)"
                        SH),
                $this->c('13.5.3', 'Les còpies no són llegibles per altres',
                    'Els fitxers de còpia no són llegibles per a «altres» (permisos `...0`). Comprova-ho: `ls -l` de la carpeta de còpies.',
                    'comprovar que la còpia no és una fuita de dades.',
                    'una còpia conté tota la base de dades (usuaris, correus, hashes de contrasenyes): és tan sensible com el servidor i s\'ha de protegir igual.',
                    self::DOCKER."\n".self::COPIES."\n".<<<'SH'
                        [ -n "$CANDS" ] || fail "no es troba cap còpia dels últims 7 dies"
                        while IFS= read -r f; do
                          m=$(sudo -n stat -c %a "$f")
                          [ "$((8#$m & 8#007))" -eq 0 ] || fail "$f és accessible per a altres (permisos $m)"
                        done <<<"$CANDS"
                        msg "totes les còpies tenen permisos sense accés per a altres"
                        SH),
                $this->c('13.5.4', 'El projecte de prova de restauració s\'ha esborrat',
                    'Ja no queda el projecte `/opt/wp-restore`, ni els seus contenidors ni volums. Comprova-ho: `docker ps -a` i `docker volume ls`.',
                    'comprovar que els fitxers de prova s\'esborren en acabar.',
                    'un segon WordPress oblidat, amb una còpia de les dades i ports oberts, és un servei no inventariat: just el que no es vol en producció.',
                    self::DOCKER."\n".<<<'SH'
                        [ ! -e /opt/wp-restore ] || fail "encara existeix /opt/wp-restore"
                        $DK ps -a --format '{{.Names}}' | grep -q -i 'wp-restore\|wp_restore' && fail "queden contenidors del projecte de restauració"
                        $DK volume ls --format '{{.Name}}' | grep -q -i '^wp-restore_\|^wp_restore_' && fail "queden volums del projecte de restauració"
                        msg "no queda res del projecte de prova"
                        SH, ['tipus' => CheckKind::Optional]),
            ]],

            ['Pas 6 · Actualitzar WordPress', 'Fes una còpia, actualitza WordPress des del tauler, reconstrueix la imatge com a <usuari>/wp-empresa:1.1 i mira les actualitzacions pendents.', [
                $this->c('13.6.1', 'WordPress és a l\'última versió',
                    'La versió de WordPress és l\'última publicada. Comprova-ho: Escriptori → Actualitzacions.',
                    'comprovar que el web no és d\'una versió antiga.',
                    'un web sense actualitzar és el que els atacants busquen primer: les vulnerabilitats de les versions antigues són públiques.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        have=$(wpphp <<<'global $wp_version; echo $wp_version;')
                        [ -n "$have" ] || fail "no s'ha pogut llegir la versió de WordPress"
                        last=$(curl -fsS -m 8 'https://api.wordpress.org/core/version-check/1.7/' 2>/dev/null | python3 -c 'import sys,json; print(json.load(sys.stdin)["offers"][0]["current"])' 2>/dev/null)
                        [ -n "$last" ] || fail "no s'ha pogut consultar api.wordpress.org (flux F3 de la VM cap a Internet)"
                        [ "$(printf '%s\n%s\n' "$have" "$last" | sort -V | tail -n 1)" = "$have" ] || fail "WordPress $have; l'última és la $last"
                        msg "WordPress $have (última: $last)"
                        SH),
                $this->c('13.6.2', 'Existeix la imatge 1.1',
                    'Existeix la imatge `<usuari>/wp-empresa:1.1`, reconstruïda després d\'actualitzar. Comprova-ho: `docker image ls`.',
                    'comprovar que s\'ha reconstruït la imatge amb la versió nova.',
                    'la imatge és el que es desplega: si no es reconstrueix, el pròxim `up` torna a partir de la versió antiga.',
                    self::DOCKER."\n".<<<'SH'
                        $DK image inspect "$HE_USUARI/wp-empresa:1.1" >/dev/null 2>&1 || fail "no existeix la imatge $HE_USUARI/wp-empresa:1.1"
                        msg "imatge $HE_USUARI/wp-empresa:1.1 creada $($DK image inspect -f '{{.Created}}' "$HE_USUARI/wp-empresa:1.1" | cut -c1-10)"
                        SH),
                $this->c('13.6.3', 'El servei usa la 1.1 i la versió es manté',
                    'El servei `wp` fa servir la imatge 1.1 i la versió de WordPress del volum no és més antiga que la de la imatge. Comprova-ho: `docker compose ps` i `docker compose exec wp grep wp_version wp-includes/version.php`.',
                    'comprovar que canviar d\'imatge no fa tornar enrere el web.',
                    'els fitxers de WordPress són al volum, no a la imatge: l\'actualització del tauler hi sobreviu, i l\'entrypoint no sobreescriu un WordPress més nou. Cal saber-ho per no pensar que canviar d\'imatge actualitza el web.',
                    self::DOCKER."\n".<<<'SH'
                        cid=$($DK compose ps -q wp 2>/dev/null | head -n 1)
                        [ -n "$cid" ] || fail "el servei wp no té contenidor"
                        img=$($DK inspect -f '{{.Config.Image}}' "$cid")
                        [ "$img" = "$HE_USUARI/wp-empresa:1.1" ] || fail "el servei fa servir $img (ha de ser $HE_USUARI/wp-empresa:1.1)"
                        v() { $DK exec "$cid" sh -c "grep -o \"wp_version = '[^']*'\" $1" 2>/dev/null | cut -d\' -f2; }
                        vol=$(v /var/www/html/wp-includes/version.php)
                        src=$(v /usr/src/wordpress/wp-includes/version.php)
                        [ -n "$vol" ] && [ -n "$src" ] || fail "no s'ha pogut llegir la versió (volum: ${vol:-?}, imatge: ${src:-?})"
                        [ "$(printf '%s\n%s\n' "$vol" "$src" | sort -V | tail -n 1)" = "$vol" ] || fail "el volum té WordPress $vol, més antic que el de la imatge ($src)"
                        msg "imatge 1.1 en ús; el web executa WordPress $vol (la imatge en porta $src)"
                        SH),
                $this->c('13.6.4', 'Cap tema ni connector pendent d\'actualitzar',
                    'Cap tema ni connector té una actualització pendent. Comprova-ho: Escriptori → Actualitzacions.',
                    'comprovar que s\'han revisat les actualitzacions de temes i connectors.',
                    'la majoria de vulneracions de WordPress venen de connectors desactualitzats, no del nucli.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        n=$(wpphp <<<'$p=get_site_transient("update_plugins"); $t=get_site_transient("update_themes"); echo count((array)($p->response ?? []))." ".count((array)($t->response ?? []));')
                        set -- $n
                        [ -n "$1" ] || fail "no s'han pogut llegir les actualitzacions"
                        [ "$1" = 0 ] || fail "$1 connectors amb actualització pendent"
                        [ "$2" = 0 ] || fail "$2 temes amb actualització pendent"
                        msg "cap connector ni tema pendent"
                        SH, ['tipus' => CheckKind::Optional]),
            ]],

            ['Pas 7 · Configurar i protegir WordPress', 'Roles, tema de blocs personalitzat, Contact Form 7 + Flamingo + WP Mail SMTP, Wordfence (límit d\'intents i 2FA), constants de seguretat i Asgaros Forum.', [
                $this->c('13.7.1', 'Un usuari de cada rol',
                    'Hi ha com a mínim un usuari amb cada rol: administrador, editor, autor, col·laborador i subscriptor. Comprova-ho: Usuaris → Tots els usuaris.',
                    'comprovar que s\'ha provat què pot fer cada rol.',
                    'el principi de mínim privilegi: cada persona rep només el que necessita. No es pot defensar una taula de permisos que no s\'ha provat.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'$a=count_users()["avail_roles"]; foreach(["administrator","editor","author","contributor","subscriber"] as $x){ if(empty($a[$x])) $f[]=$x; } echo empty($f) ? "ok" : "falten ".implode(", ",$f);')
                        [ "$r" = ok ] || fail "${r:-no es poden llegir els usuaris}"
                        msg "hi ha un usuari de cada rol"
                        SH),
                $this->c('13.7.2', 'Registre tancat i comentaris en moderació',
                    'El registre d\'usuaris és tancat i els comentaris queden en moderació. Comprova-ho: Ajustos → Generals i Ajustos → Debat.',
                    'comprovar els dos ajustos que més abusen els robots.',
                    'un registre obert omple el web d\'usuaris falsos; uns comentaris sense moderar l\'omplen d\'spam i enllaços maliciosos.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'echo (int)get_option("users_can_register")." ".(int)get_option("comment_moderation");')
                        set -- $r
                        [ -n "$1" ] || fail "no s'han pogut llegir els ajustos"
                        [ "$1" = 0 ] || fail "el registre d'usuaris està obert"
                        [ "$2" = 1 ] || fail "els comentaris no són en moderació"
                        msg "registre tancat i comentaris en moderació"
                        SH),
                $this->c('13.7.3', 'Tema de blocs personalitzat',
                    'El tema actiu és de blocs i s\'ha personalitzat amb l\'editor del lloc (capçalera, peu, colors o tipografia). Comprova-ho: Aparença → Editor.',
                    'comprovar que s\'ha personalitzat el tema i que els canvis són a la base de dades.',
                    'els canvis de l\'editor es guarden a la base de dades, no als fitxers del tema: per això es perden si no hi ha còpia de la base de dades, i per això s\'han d\'incloure a la còpia.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'global $wpdb; if(!wp_is_block_theme()){ echo "no"; return; } echo (int)$wpdb->get_var("select count(*) from $wpdb->posts where post_type in (\"wp_global_styles\",\"wp_template\",\"wp_template_part\") and post_status=\"publish\"");')
                        [ "$r" != no ] || fail "el tema actiu no és de blocs"
                        [ "${r:-0}" -ge 1 ] || fail "el tema de blocs no s'ha personalitzat (cap canvi a l'editor del lloc)"
                        msg "tema de blocs amb $r personalitzacions"
                        SH),
                $this->c('13.7.4', 'Connectors de formulari i correu configurats',
                    'Contact Form 7, Flamingo i WP Mail SMTP són actius, i el correu es configura amb les constants `WPMS_*` del Compose (no a la base de dades). Comprova-ho: Extensions i `grep WPMS docker-compose.yml`.',
                    'comprovar que els connectors són instal·lats i que la configuració del correu viu al Compose.',
                    'la configuració del correu inclou una contrasenya: a la base de dades quedaria en clar a les còpies. Amb constants llegides de l\'entorn, el secret és només al `.env`.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'$a=(array)get_option("active_plugins"); foreach(["contact-form-7/","flamingo/","wp-mail-smtp/"] as $p){ $ok=false; foreach($a as $x){ if(strpos($x,$p)===0) $ok=true; } if(!$ok) $f[]=rtrim($p,"/"); } if(!empty($f)){ echo "falta ".implode(", ",$f); return; } echo (defined("WPMS_ON") && WPMS_ON && defined("WPMS_SMTP_HOST") && WPMS_SMTP_HOST) ? "ok" : "constants";')
                        case "$r" in
                          ok) msg "Contact Form 7, Flamingo i WP Mail SMTP actius, amb WPMS_* al Compose" ;;
                          constants) fail "falten les constants WPMS_ON i WPMS_SMTP_HOST (WORDPRESS_CONFIG_EXTRA)" ;;
                          *) fail "${r:-no es poden llegir els connectors}" ;;
                        esac
                        SH),
                $this->c('13.7.5', 'Flamingo ha desat un missatge del formulari',
                    'Flamingo té com a mínim un missatge enviat des del formulari de contacte. Comprova-ho: Flamingo → Missatges entrants.',
                    'comprovar que el formulari de contacte s\'ha provat de veritat.',
                    'un formulari que mai s\'ha enviat no demostra que funciona. Flamingo en guarda còpia a la base de dades encara que el correu falli.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        n=$(wpphp <<<'global $wpdb; echo (int)$wpdb->get_var("select count(*) from $wpdb->posts where post_type=\"flamingo_inbound\" and post_status=\"publish\"");')
                        [ -n "$n" ] || fail "no s'ha pogut llegir Flamingo (és instal·lat?)"
                        [ "$n" -ge 1 ] || fail "Flamingo no té cap missatge: envieu el formulari"
                        msg "$n missatge(s) a Flamingo"
                        SH),
                $this->c('13.7.6', 'El servidor de correu ha entregat el missatge de la web',
                    'El registre de Postfix del vostre servidor de correu mostra un missatge rebut des de la VM docker i entregat a `direccio@` (`status=sent`). Comprova-ho: `grep direccio /var/log/mail.log`.',
                    'comprovar el recorregut complet del missatge: formulari, WP Mail SMTP, servidor de correu i bústia.',
                    'Flamingo només demostra que WordPress ha rebut el formulari. El registre del servidor de correu demostra que el missatge ha sortit i que s\'ha acceptat.',
                    <<<'SH'
                        # hosts: vm_mail
                        msg() { echo "HEIMDEYE_MSG: $*"; }
                        fail() { msg "$@"; exit 1; }
                        ip="$HE_IP_DOCKER"
                        [ -n "$ip" ] || fail "falta la variable ip_docker"
                        logs=$(sudo -n sh -c 'cat /var/log/mail.log 2>/dev/null; for f in /var/log/mail.log.*.gz; do [ -f "$f" ] && zcat "$f"; done; for f in /var/log/mail.log.[0-9]; do [ -f "$f" ] && cat "$f"; done' 2>/dev/null)
                        [ -n "$logs" ] || fail "no es pot llegir /var/log/mail.log"
                        ids=$(echo "$logs" | grep -F "[$ip]" | grep -o -E ': [0-9A-F]{6,}: client=' | grep -o -E '[0-9A-F]{6,}' | sort -u)
                        [ -n "$ids" ] || fail "el servidor de correu no ha rebut cap missatge des de $ip"
                        for i in $ids; do
                          echo "$logs" | grep -E ": $i: to=<direccio@" | grep -q 'status=sent' && { msg "missatge $i de $ip entregat a direccio@"; exit 0; }
                        done
                        fail "s'han rebut missatges de $ip, però cap entregat a direccio@ (status=sent)"
                        SH, ['tipus' => CheckKind::Optional]),
                $this->c('13.7.7', 'Wordfence instal·lat i amb llicència',
                    'Wordfence és actiu i té una llicència registrada (la gratuïta, amb el correu del centre). Comprova-ho: Wordfence → Tauler.',
                    'comprovar que el connector de seguretat és instal·lat i completat.',
                    'Wordfence és un tallafocs d\'aplicació: sense llicència no rep les regles ni les llistes d\'IP maliciosos. Un connector de seguretat a mig instal·lar dona falsa sensació de protecció.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'global $wpdb; $a=false; foreach((array)get_option("active_plugins") as $x){ if(strpos($x,"wordfence/")===0) $a=true; } if(!$a){ echo "inactiu"; return; } $t=$wpdb->prefix."wfconfig"; $k=$wpdb->get_var("select val from $t where name=\"apiKey\""); $l=$wpdb->get_var("select val from $t where name=\"licenseType\""); echo (strlen((string)$k)>=32 && strlen((string)$l)>0) ? "ok" : "sense llicència";')
                        case "$r" in
                          ok) msg "Wordfence actiu amb llicència registrada" ;;
                          inactiu) fail "Wordfence no és actiu" ;;
                          *) fail "Wordfence sense llicència registrada (${r:-no es pot llegir})" ;;
                        esac
                        SH, ['punts' => 2]),
                $this->c('13.7.8', 'Límit d\'intents de login',
                    'Wordfence bloqueja després de 5 fallades o menys, durant 20 minuts o més. Comprova-ho: Wordfence → All Options → Brute Force Protection.',
                    'comprovar que un robot no pot provar contrasenyes sense límit.',
                    'sense límit, un robot prova milers de contrasenyes per hora. Amb quatre intents i mitja hora de bloqueig, un atac per força bruta deixa de ser pràctic.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'global $wpdb; $t=$wpdb->prefix."wfconfig"; foreach(["loginSecurityEnabled","loginSec_maxFailures","loginSec_lockoutMins"] as $n){ $v[]=(string)$wpdb->get_var("select val from $t where name=\"$n\""); } echo implode(" ",$v);')
                        set -- $r
                        [ $# -eq 3 ] || fail "no s'ha pogut llegir la configuració de Wordfence"
                        [ "$1" = 1 ] || fail "la protecció contra força bruta no és activada"
                        [ "$2" -ge 1 ] && [ "$2" -le 5 ] || fail "es bloqueja després de $2 fallades (ha de ser 5 o menys)"
                        [ "$3" -ge 20 ] || fail "el bloqueig dura $3 minuts (ha de ser 20 o més)"
                        msg "bloqueig després de $2 fallades, durant $3 minuts"
                        SH, ['punts' => 2]),
                $this->c('13.7.9', 'No es filtra el nom de l\'administrador',
                    'Sense sessió, `/?author=1` i `/wp-json/wp/v2/users` no mostren el nom d\'usuari de cap administrador. Comprova-ho: obre les dues adreces en una finestra privada.',
                    'comprovar que s\'ha tancat l\'enumeració d\'usuaris.',
                    'si el nom d\'usuari és públic, l\'atacant només ha d\'encertar la contrasenya. Amagar-lo no basta (el segon factor és el que protegeix), però elimina la meitat de l\'atac.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        names=$(wpphp <<<'echo implode(" ", wp_list_pluck(get_users(["role__in"=>["administrator","editor","author"]]), "user_login"));')
                        [ -n "$names" ] || fail "no s'han pogut llegir els usuaris"
                        a=$(curl -sk -m 10 -L --max-redirs 3 -o /dev/null -w '%{url_effective}' --resolve "wp.$Z:443:127.0.0.1" "https://wp.$Z/?author=1")
                        b=$(curl -sk -m 10 --resolve "wp.$Z:443:127.0.0.1" "https://wp.$Z/wp-json/wp/v2/users")
                        for n in $names; do
                          echo "$a" | grep -q -i -F "/author/$n" && fail "/?author=1 porta a $a (mostra «$n»)"
                          echo "$b" | grep -q -i -F "\"slug\":\"$n\"" && fail "/wp-json/wp/v2/users mostra «$n»"
                        done
                        msg "/?author=1 i /wp-json/wp/v2/users no mostren cap nom"
                        SH, ['punts' => 2]),
                $this->c('13.7.10', 'Doble factor actiu a un administrador',
                    'Almenys un administrador té el doble factor (TOTP) activat a Wordfence. Comprova-ho: Wordfence → Login Security → My 2FA, i entra des d\'una finestra privada.',
                    'comprovar que el compte amb més poder té un segon factor.',
                    'amb el segon factor, una contrasenya filtrada o endevinada no basta per entrar. Els codis de recuperació i el mòbil són ara part del que cal protegir.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'global $wpdb; $t=$wpdb->prefix."wfls_2fa_secrets"; if($wpdb->get_var("show tables like \"$t\"")!==$t){ echo "no"; return; } $n=0; foreach($wpdb->get_col("select user_id from $t where vtime>0") as $u){ $x=get_userdata($u); if($x && in_array("administrator",(array)$x->roles)) $n++; } echo $n;')
                        [ -n "$r" ] && [ "$r" != no ] || fail "Wordfence Login Security no és instal·lat o no té taula de 2FA"
                        [ "$r" -ge 1 ] || fail "cap administrador té el doble factor activat"
                        msg "$r administrador(s) amb doble factor"
                        SH, ['punts' => 2]),
                $this->c('13.7.11', 'Edició de fitxers desactivada i actualitzacions de seguretat',
                    'El Compose defineix `DISALLOW_FILE_EDIT` a true i `WP_AUTO_UPDATE_CORE` a `\'minor\'`. Comprova-ho: `grep -E \'FILE_EDIT|AUTO_UPDATE\' docker-compose.yml`.',
                    'comprovar dues constants de seguretat de wp-config.php.',
                    'amb l\'editor de fitxers activat, un administrador compromès pot escriure PHP al servidor. Les actualitzacions de seguretat automàtiques tanquen les vulnerabilitats sense esperar que algú les apliqui.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        fe=$(wpphp <<<'echo (defined("DISALLOW_FILE_EDIT") && DISALLOW_FILE_EDIT) ? "si" : "no";')
                        au=$(wpphp <<<'echo defined("WP_AUTO_UPDATE_CORE") ? (is_bool(WP_AUTO_UPDATE_CORE) ? (WP_AUTO_UPDATE_CORE ? "true" : "false") : WP_AUTO_UPDATE_CORE) : "no definida";')
                        [ "$fe" = si ] || fail "DISALLOW_FILE_EDIT no és true"
                        [ "$au" = minor ] || fail "WP_AUTO_UPDATE_CORE és «$au» (ha de ser 'minor')"
                        msg "DISALLOW_FILE_EDIT actiu i WP_AUTO_UPDATE_CORE='minor'"
                        SH, ['punts' => 2]),
                $this->c('13.7.12', 'Asgaros Forum amb una categoria pública i una privada',
                    'Asgaros Forum és actiu i té com a mínim dues categories amb un fòrum cada una: una que pot llegir tothom i una només per a usuaris connectats. Comprova-ho: Fòrum → Estructura.',
                    'comprovar que el fòrum té regles d\'accés diferents.',
                    'un fòrum públic i un d\'intern demostren que sabeu separar qui llegeix què. Una categoria mal configurada publica converses que haurien de ser privades.',
                    self::DOCKER."\n".self::WPPHP."\n".<<<'SH'
                        r=$(wpphp <<<'global $wpdb; $a=false; foreach((array)get_option("active_plugins") as $x){ if(strpos($x,"asgaros-forum/")===0) $a=true; } if(!$a){ echo "inactiu"; return; } $f=$wpdb->prefix."forum_forums"; $p=0; $l=0; foreach($wpdb->get_col("select distinct parent_id from $f") as $c){ $acc=get_term_meta($c,"category_access",true); if($acc==="everyone") $p++; if($acc==="loggedin") $l++; } echo "$p $l";')
                        [ "$r" != inactiu ] || fail "Asgaros Forum no és actiu"
                        set -- $r
                        [ -n "$2" ] || fail "no s'ha pogut llegir l'estructura del fòrum"
                        [ "$1" -ge 1 ] || fail "cap categoria amb fòrums és pública (accés «tothom»)"
                        [ "$2" -ge 1 ] || fail "cap categoria amb fòrums és només per a usuaris connectats"
                        msg "$1 categoria(es) pública(es) i $2 només per a usuaris connectats, amb fòrums"
                        SH),
            ]],

            ['Pas 8 · Publicar a Internet', 'DNAT del port 8080 cap a la VM docker, regla de forward només per al trànsit redirigit, noms del web (WP_NOMS) i publicació pel túnel de Cloudflare.', [
                $this->c('13.8.1', 'DNAT 8080 i regla de forward al router',
                    'El router té un DNAT del port 8080 cap a la VM docker (10.X.0.22:8080) i una regla de forward que només deixa passar el trànsit redirigit (`connection-nat-state=dstnat`). Comprova-ho: `/ip firewall nat print` i `/ip firewall filter print`.',
                    'comprovar les dues regles del router que publiquen el servei.',
                    'el DNAT diu on va el que arriba al port; la regla de forward amb `dstnat` deixa passar només això, i no obre la VM a tothom. Sense la segona, el trànsit directe a 10.X.0.22 també passaria.',
                    self::ROUTER."\n".<<<'SH'
                        [ "$sistema" = mikrotik ] || { echo "HEIMDEYE_OMES: el router no és un MikroTik"; exit 0; }
                        nat=$(r '/ip firewall nat print terse without-paging where action=dst-nat !disabled' | tr -d '\r')
                        echo "$nat" | grep -F "dst-port=8080" | grep -q -F "to-addresses=$HE_IP_DOCKER" || fail "no hi ha un DNAT del port 8080 cap a $HE_IP_DOCKER"
                        fw=$(r '/ip firewall filter print terse without-paging where chain=forward action=accept !disabled' | tr -d '\r')
                        echo "$fw" | grep -F "dst-port=8080" | grep -q -F "dstnat" || fail "no hi ha una regla de forward amb connection-nat-state=dstnat per al port 8080"
                        msg "DNAT 8080 → $HE_IP_DOCKER i regla de forward dstnat"
                        SH, ['timeout' => 30]),
                $this->c('13.8.2', 'Des de l\'aula s\'arriba al web pel DNAT',
                    'Des de l\'aula, `http://<IP del router>:8080` respon amb el web (el túnel de Cloudflare hi arriba així). Comprova-ho: `curl -I http://<IP del router>:8080` des d\'un altre equip de l\'aula.',
                    'comprovar que el DNAT funciona de punta a punta.',
                    'les regles del router poden estar ben escrites i no funcionar (ordre, interfície, cap a l\'altra VM). Només una prova real ho confirma.',
                    <<<'SH'
                        code=$(curl -s -m 6 -o /dev/null -w '%{http_code}' -H "X-Forwarded-Proto: https" "http://$HE_IP_ROUTER:8080/")
                        case "$code" in
                          2*|3*|4*) echo "HEIMDEYE_MSG: $HE_IP_ROUTER:8080 respon $code" ;;
                          *) echo "HEIMDEYE_MSG: $HE_IP_ROUTER:8080 no respon (codi $code): comproveu el DNAT i la regla de forward"; exit 1 ;;
                        esac
                        SH),
                $this->c('13.8.3', 'Des de l\'aula no s\'arriba directament a la VM',
                    'Des de l\'aula, `http://10.X.0.22:8080` no respon: només s\'hi arriba pel DNAT del router. Comprova-ho: `curl -m 5 http://10.X.0.22:8080` des d\'un altre equip de l\'aula.',
                    'comprovar que la VM docker no és accessible directament des de fora de la LAN.',
                    'Docker publica els ports sense passar pel tallafocs de l\'amfitrió. El tallafocs del router és l\'únic que impedeix saltar-se el camí previst.',
                    <<<'SH'
                        code=$(curl -s -m 5 -o /dev/null -w '%{http_code}' "http://$HE_IP_DOCKER:8080/")
                        [ "$code" = 000 ] || { echo "HEIMDEYE_MSG: $HE_IP_DOCKER:8080 respon (codi $code) directament des de l'aula: el router ha de tallar-ho"; exit 1; }
                        echo "HEIMDEYE_MSG: $HE_IP_DOCKER:8080 no és accessible directament des de l'aula"
                        SH),
                $this->c('13.8.4', 'WP_NOMS amb el nom públic i el de l\'aula',
                    'A `/opt/wp/.env`, `WP_NOMS` té el nom públic (`<usuari>-wp.julioantonio.cat`) i el de l\'aula (`wp.<usuari>.smix2.julioantonio.cat`), separats per un espai. Comprova-ho: `grep WP_NOMS /opt/wp/.env`.',
                    'comprovar que WordPress coneix els dos noms.',
                    'sense el nom públic, WordPress redirigiria els visitants d\'Internet a l\'adreça de l\'aula (inaccessible per a ells). Sense el de l\'aula, la LAN perd el web.',
                    self::DOCKER."\n".<<<'SH'
                        l=$(sudo -n grep -E '^WP_NOMS=' .env | head -n 1)
                        [ -n "$l" ] || fail "no hi ha WP_NOMS a /opt/wp/.env"
                        v=${l#WP_NOMS=}; v=${v//\"/}
                        echo " $v " | grep -q " $HE_USUARI-wp.julioantonio.cat " || fail "WP_NOMS no té $HE_USUARI-wp.julioantonio.cat"
                        echo " $v " | grep -q " wp.$Z " || fail "WP_NOMS no té wp.$Z"
                        [ "${v%% *}" = "$HE_USUARI-wp.julioantonio.cat" ] || fail "el primer nom de WP_NOMS ha de ser el públic ($HE_USUARI-wp.julioantonio.cat)"
                        msg "WP_NOMS=$v"
                        SH),
                $this->c('13.8.5', 'WordPress fa cas d\'X-Forwarded-Proto',
                    'Una petició HTTP al port 8080 amb la capçalera `X-Forwarded-Proto: https` rep el web sense bucles de redireccions. Comprova-ho: `curl -sIL -H \'X-Forwarded-Proto: https\' http://localhost:8080/wp-login.php` des de la VM.',
                    'comprovar que el web funciona darrere del túnel de Cloudflare, que acaba el HTTPS i porta HTTP a l\'origen.',
                    'si WordPress no sap que l\'original era HTTPS, redirigeix a HTTPS, el túnel torna a portar HTTP i el visitant acaba en un bucle de redireccions.',
                    self::DOCKER."\n".<<<'SH'
                        out=$(curl -s -m 12 -L --max-redirs 5 -o /dev/null -w '%{http_code} %{num_redirects}' \
                          -H "X-Forwarded-Proto: https" -H "Host: $HE_USUARI-wp.julioantonio.cat" "http://127.0.0.1:8080/wp-login.php") \
                          || fail "bucle de redireccions al port 8080 amb X-Forwarded-Proto: https"
                        set -- $out
                        [ "$1" = 200 ] || fail "el port 8080 respon $1 després de $2 redireccions (s'espera 200)"
                        msg "el port 8080 respon 200 amb X-Forwarded-Proto: https"
                        SH),
                $this->c('13.8.6', 'La VM només escolta als ports previstos',
                    'La VM només escolta als ports 22, 443 i 8080 (a més dels locals). Comprova-ho: `ss -tlnp`.',
                    'comprovar que l\'inventari de ports final és el previst.',
                    'cada port obert és superfície d\'atac. Els ports que no són a la taula de fluxos són serveis que ningú no ha decidit exposar.',
                    self::DOCKER."\n".<<<'SH'
                        extra=$(ss -tlnH | awk '{print $4}' | grep -v -E '^(127\.|\[::1\]|::1|\[fe80)' | sed 's/.*://' | sort -un | grep -v -x -E '22|443|8080' | tr '\n' ' ')
                        [ -z "$extra" ] || fail "ports oberts no previstos: $extra"
                        msg "només escolten 22, 443 i 8080"
                        SH),
                $this->c('13.8.7', 'El web és públic per HTTPS',
                    'Des d\'Internet, `https://<usuari>-wp.julioantonio.cat/wp-login.php` mostra el formulari d\'entrada (el professor ha activat la ruta del túnel). Comprova-ho des del mòbil, amb dades.',
                    'comprovar que el web és accessible des de qualsevol lloc, amb HTTPS.',
                    'és el resultat final del bloc: un web que funciona, actualitzat i protegit, que el món pot visitar només pel camí previst.',
                    <<<'SH'
                        code=$(curl -s -m 12 -o /dev/null -w '%{http_code}' "https://$HE_USUARI-wp.julioantonio.cat/wp-login.php")
                        [ "$code" = 200 ] || { echo "HEIMDEYE_MSG: https://$HE_USUARI-wp.julioantonio.cat/wp-login.php respon $code (la ruta del túnel està activada?)"; exit 1; }
                        echo "HEIMDEYE_MSG: https://$HE_USUARI-wp.julioantonio.cat respon 200"
                        SH, ['tipus' => CheckKind::Optional, 'timeout' => 30]),
            ]],
        ];
    }

    /** @param  list<array<string, mixed>>  $checks */
    private function task(Block $block, int $position, string $title, string $statement, array $checks): void
    {
        $task = $block->tasks()->updateOrCreate(['titol' => $title], ['enunciat' => $statement, 'posicio' => $position]);

        foreach ($checks as $i => $def) {
            $check = $task->checks()->updateOrCreate(
                ['nom' => $def['nom']],
                [
                    'descripcio' => $def['descripcio'],
                    'info' => $def['info'],
                    'executor' => $def['executor'],
                    'tipus' => $def['tipus'],
                    'punts' => $def['punts'],
                    'actiu_des' => self::FROM,
                    'actiu_fins' => self::UNTIL,
                    'data_limit' => self::LIMIT,
                    'posicio' => $i + 1,
                ],
            );

            if (! $check->versions()->exists()) {
                $check->versions()->create([
                    'versio' => 1,
                    'codi' => $def['codi'],
                    'parametres' => null,
                    'temps_max_seg' => $def['temps_max_seg'],
                ]);
            }
        }
    }

    /**
     * Un check: id <bloc>.<pas>.<n>, textos per a l'alumne, codi i opcions.
     *
     * @param  array{tipus?: CheckKind, timeout?: int, punts?: int}  $o
     * @return array<string, mixed>
     */
    private function c(string $id, string $name, string $description, string $objective, string $justification, string $code, array $o = []): array
    {
        return [
            'nom' => "$id $name",
            'descripcio' => $description,
            'info' => "**Objectiu del test:** {$objective}\n\n**Justificació:** {$justification}\n",
            'codi' => $code,
            'executor' => str_starts_with($code, '# hosts:') ? Executor::Ssh : Executor::Local,
            'tipus' => $o['tipus'] ?? CheckKind::Required,
            'punts' => $o['punts'] ?? 1,
            'temps_max_seg' => $o['timeout'] ?? 20,
        ];
    }
}
