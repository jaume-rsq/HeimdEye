<?php

namespace Database\Seeders;

use App\Enums\Executor;
use App\Enums\HostSystem;
use App\Enums\Level;
use App\Enums\SecretType;
use App\Models\HostType;
use App\Models\Module;
use App\Models\Secret;
use Illuminate\Database\Seeder;

/**
 * Tipus d'equip, secrets d'accés i accions del mòdul 9991, equivalents a l'inventari smix2.ini.
 * Les contrasenyes no es versionen: s'omplen des de l'administració.
 */
class HostsSeeder extends Seeder
{
    public function run(): void
    {
        $module = Module::where('codi', '9991')->firstOrFail();

        $windows = Secret::firstOrCreate(
            ['nivell' => Level::Global, 'curs_id' => null, 'modul_id' => null, 'clau' => 'winrm_windows'],
            ['tipus' => SecretType::Login, 'nom_usuari' => 'administrador', 'descripcio' => 'Usuari administrador dels Windows Server dels alumnes (WinRM): no és jaume'],
        );
        $zabbix = Secret::firstOrCreate(
            ['nivell' => Level::Global, 'curs_id' => null, 'modul_id' => null, 'clau' => 'api_zabbix'],
            ['tipus' => SecretType::Login, 'nom_usuari' => 'ansible', 'descripcio' => 'API del servidor Zabbix'],
        );

        $winrm = [
            'ansible_connection' => 'winrm',
            'ansible_winrm_transport' => 'ntlm',
            'ansible_winrm_server_cert_validation' => 'ignore',
            'ansible_port' => 5985,
        ];

        $types = [
            ['nom' => 'pve', 'sistema' => HostSystem::Linux, 'grup_ansible' => 'pve', 'nom_host' => 'pve{{ordre}}-{{usuari}}', 'adreca' => '{{ip_pve}}'],
            ['nom' => 'router', 'grup_ansible' => 'vm_router', 'nom_host' => 'router{{ordre}}', 'adreca' => '{{ip_router}}'],
            ['nom' => 'dns', 'sistema' => HostSystem::Linux, 'grup_ansible' => 'vm_dns_bind', 'nom_host' => 'dns{{ordre}}', 'adreca' => '{{ip_dns}}'],
            [
                'nom' => 'dnswin', 'sistema' => HostSystem::Windows, 'grup_ansible' => 'vm_dns_windows', 'nom_host' => 'dnswin{{ordre}}', 'adreca' => '{{ip_dnswin}}',
                'secret_acces_id' => $windows->id,
                'variables_connexio' => $winrm,
            ],
            [
                'nom' => 'estacio', 'sistema' => HostSystem::Windows, 'grup_ansible' => 'estacio_windows', 'nom_host' => 'estacio{{ordre}}', 'adreca' => '{{ip_estacio}}',
                'secret_acces_id' => $windows->id,
                'variables_connexio' => $winrm,
            ],
        ];
        foreach ($types as $position => $type) {
            $module->hostTypes()->updateOrCreate(['nom' => $type['nom']], [...$type, 'posicio' => $position + 1]);
        }

        // El servidor Zabbix és un de sol per a tots els cursos i mòduls: es defineix una vegada.
        $module->hostTypes()->where('nom', 'zbx')->delete();
        HostType::updateOrCreate(['nivell' => Level::Global, 'curs_id' => null, 'modul_id' => null, 'nom' => 'zbx'], [
            'grup_ansible' => 'zabbix', 'es_unic' => true, 'nom_host' => 'zbx', 'adreca' => '{{ip_zabbix}}',
            'secret_acces_id' => $zabbix->id,
            'posicio' => 100,
            'variables_connexio' => [
                'ansible_connection' => 'httpapi',
                'ansible_network_os' => 'community.zabbix.zabbix',
                'ansible_httpapi_port' => 80,
                'ansible_httpapi_use_ssl' => false,
                'ansible_zabbix_url_path' => 'zabbix',
            ],
        ]);

        // La dels Linux no és la mateixa que la dels Windows.
        $module->secrets()->firstOrCreate(
            ['clau' => 'jaume_password'],
            ['descripcio' => 'Contrasenya de l\'usuari jaume als equips Linux dels alumnes'],
        );

        $actions = [
            [
                'nom' => 'Contrasenya de l\'usuari jaume',
                'descripcio' => 'Posa la contrasenya del secret jaume_password a l\'usuari jaume (que entra amb clau).',
                'codi' => <<<'YAML'
                    - hosts: pve:vm_router:vm_dns_bind
                      become: true
                      tasks:
                        - name: Contrasenya de jaume
                          ansible.builtin.user:
                            name: jaume
                            # Sal fixa perquè el hash no canviï a cada execució (idempotent).
                            password: "{{ jaume_password | password_hash('sha512', 'heimdeye') }}"
                    YAML,
            ],
            [
                'nom' => 'Sudo sense contrasenya per a jaume',
                'descripcio' => 'Instal·la sudo i deixa que jaume el faci servir sense contrasenya. Cal que jaume ja pugui fer sudo.',
                'codi' => <<<'YAML'
                    - hosts: pve
                      become: true
                      tasks:
                        - name: Instal·lar sudo
                          ansible.builtin.apt:
                            name: sudo
                            state: present

                        - name: Sudo sense contrasenya
                          ansible.builtin.copy:
                            dest: /etc/sudoers.d/jaume
                            content: "jaume ALL=(ALL) NOPASSWD:ALL\n"
                            owner: root
                            group: root
                            mode: "0440"
                            validate: "visudo -cf %s"
                    YAML,
            ],
            [
                'nom' => 'Clau pública de jaume',
                'descripcio' => 'Afegeix a jaume la clau pública del secret ssh_jaume.',
                'codi' => <<<'YAML'
                    - hosts: pve
                      become: true
                      tasks:
                        - name: Clau pública de jaume
                          ansible.posix.authorized_key:
                            user: jaume
                            key: "{{ ssh_jaume.pubkey }}"
                            state: present
                    YAML,
            ],
            [
                'nom' => 'Usuari jaume@pam administrador a PVE',
                'descripcio' => 'Crea jaume@pam al Proxmox VE si no hi és i li dona el rol Administrator a /.',
                'codi' => <<<'YAML'
                    - hosts: pve
                      become: true
                      tasks:
                        - name: Llistar usuaris de PVE
                          ansible.builtin.command: pveum user list --output-format json
                          register: pve_users
                          changed_when: false

                        - name: Crear usuari jaume@pam a PVE
                          ansible.builtin.command: pveum user add jaume@pam
                          when: '"jaume@pam" not in pve_users.stdout'

                        - name: Donar rol Administrator a / a PVE
                          ansible.builtin.command: pveum acl modify / --users jaume@pam --roles Administrator
                          changed_when: false # "modify" és idempotent, però no informa de si ha canviat
                    YAML,
            ],
            [
                'nom' => 'Usuari jaume@pam administrador a PBS',
                'descripcio' => 'Si hi ha Proxmox Backup Server, hi crea jaume@pam si no hi és i li dona el rol Admin a /.',
                'codi' => <<<'YAML'
                    - hosts: pve
                      become: true
                      tasks:
                        - name: Comprovar si PBS està instal·lat
                          ansible.builtin.stat:
                            path: /usr/sbin/proxmox-backup-manager
                          register: pbs

                        - name: Llistar usuaris de PBS
                          ansible.builtin.command: proxmox-backup-manager user list --output-format json
                          register: pbs_users
                          changed_when: false
                          when: pbs.stat.exists

                        - name: Crear usuari jaume@pam a PBS
                          ansible.builtin.command: proxmox-backup-manager user create jaume@pam
                          when:
                            - pbs.stat.exists
                            - '"jaume@pam" not in pbs_users.stdout'

                        - name: Donar rol Admin a / a PBS
                          ansible.builtin.command: proxmox-backup-manager acl update / Admin --auth-id jaume@pam
                          changed_when: false
                          when: pbs.stat.exists
                    YAML,
            ],
        ];
        foreach ($actions as $position => $def) {
            $action = $module->actions()->updateOrCreate(
                ['nom' => $def['nom']],
                [
                    'descripcio' => $def['descripcio'],
                    'executor' => Executor::Ansible,
                    'posicio' => $position + 1,
                ],
            );
            if (! $action->versions()->exists()) {
                $action->versions()->create(['versio' => 1, 'codi' => $def['codi'], 'parametres' => $def['parametres'] ?? null]);
            }
        }
    }
}
