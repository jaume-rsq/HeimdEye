<?php

namespace Database\Seeders;

use App\Enums\Executor;
use App\Enums\HostSystem;
use App\Models\Module;
use App\Support\Library;
use Illuminate\Database\Seeder;

/**
 * Catàleg d'accions de la biblioteca (curs «Biblioteca», mòdul 0000). Per ara, les de Windows;
 * les altres famílies (accés, monitoratge, xarxa...) s'hi afegiran en aquest mateix seeder.
 *
 * El codi ve de ansible/cataleg/ (revisat i validat) i va en línia. Totes les accions són genèriques:
 * porten «hosts: triar_abans_executar» (HostsRewriter::CHOOSE), que no és cap grup real. A Executar,
 * Provar i els desplegaments es trien els tipus d'equip i el codi es reescriu amb els triats; així el
 * mateix codi serveix per a SMIX, ASIX o qualsevol tipus d'equip Windows.
 *
 * Idempotent: les accions es creen amb updateOrCreate pel nom i la versió 1 només si no en tenen cap,
 * així que tornar-lo a passar no toca el codi que ja s'hagi editat (cada edició és una versió nova).
 *
 * Ús: php artisan db:seed --class=LibraryCatalogSeeder
 */
class LibraryCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $library = Library::ensure()
            ?? throw new \RuntimeException('Cal algun cicle perquè existeixi la biblioteca: executa abans AcademicStructureSeeder.');

        $this->windows($library);
    }

    private function windows(Module $library): void
    {
        $block = $library->blocks()->updateOrCreate(
            ['numero' => 2],
            ['titol' => 'Windows', 'posicio' => 2],
        );

        $actions = [
            [
                'nom' => 'Windows: instal·lar actualitzacions de qualitat',
                'descripcio' => 'Cerca i instal·la les actualitzacions de qualitat de Windows (seguretat, crítiques, acumulatives, definicions) i reinicia si cal. Rebutja sempre les actualitzacions de versió (feature updates): per a això, l\'acció «Windows: pujar de versió». Abans de provar-la o copiar-la, tria els equips: el hosts: del codi és «triar_abans_executar».',
                'temps_max_seg' => 3600,
                'parametres' => [
                    ['name' => 'NOMES_CERCAR', 'label' => 'Només cercar, sense instal·lar (si/no)', 'default' => 'no'],
                    ['name' => 'REINICIAR', 'label' => 'Reiniciar l\'equip si cal (si/no)', 'default' => 'si'],
                    ['name' => 'TEMPS_REINICI_SEG', 'label' => 'Temps màxim d\'espera del reinici (s)', 'default' => '1800'],
                ],
                'codi' => <<<'YAML'
                    - name: Windows - actualitzacions de qualitat
                      hosts: triar_abans_executar
                      gather_facts: false

                      tasks:
                        - name: Cercar o instal·lar actualitzacions de qualitat
                          ansible.windows.win_updates:
                            category_names:
                              - SecurityUpdates
                              - CriticalUpdates
                              - UpdateRollups
                              - Updates
                              - DefinitionUpdates
                            reject_list:
                              - 'Windows 11, version'
                              - 'Feature update'
                              - 'Actualización de características'
                              - 'Actualització de característiques'
                            state: "{{ 'searched' if (NOMES_CERCAR | bool) else 'installed' }}"
                            reboot: "{{ REINICIAR | bool }}"
                            reboot_timeout: "{{ TEMPS_REINICI_SEG | int }}"
                          register: wu

                        - name: Resum
                          ansible.builtin.debug:
                            msg: >-
                              {{ inventory_hostname }}: trobades {{ wu.found_update_count | default(0) }},
                              instal·lades {{ wu.installed_update_count | default(0) }},
                              fallades {{ wu.failed_update_count | default(0) }},
                              reinici pendent {{ wu.reboot_required | default(false) }}

                        - name: Avisar si alguna actualització ha fallat
                          ansible.builtin.fail:
                            msg: "{{ wu.failed_update_count }} actualitzacions han fallat a {{ inventory_hostname }}. Revisa la sortida de win_updates."
                          when: (wu.failed_update_count | default(0) | int) > 0
                    YAML,
            ],
            [
                'nom' => 'Windows: pujar a una versió (eKB o ISO)',
                'descripcio' => 'Puja Windows 11 a la versió indicada (per defecte 25H2, build 26200). Des de 24H2 aplica el paquet d\'habilitació (eKB) amb DISM i reinicia: és ràpid i s\'espera. Des de versions anteriors fa una actualització completa amb la ISO: l\'anàlisi de compatibilitat es fa i s\'espera, però la pujada va en segon pla (1-3 h) i l\'equip es reinicia sol. Amb el check «Windows: versió mínima» es veu quan ha acabat. Cal haver instal·lat abans les actualitzacions de qualitat. Abans de provar-la o copiar-la, tria els equips: el hosts: del codi és «triar_abans_executar».',
                'temps_max_seg' => 3600,
                'parametres' => [
                    ['name' => 'TARGET_BUILD', 'label' => 'Build objectiu (26200 = 25H2)', 'default' => '26200'],
                    ['name' => 'EKB_SOURCE_BUILD', 'label' => 'Build des del qual val l\'eKB (26100 = 24H2)', 'default' => '26100'],
                    ['name' => 'EKB_MIN_UBR', 'label' => 'Revisió mínima del build d\'origen per a l\'eKB (KB5064081)', 'default' => '5074'],
                    ['name' => 'EKB_URL', 'label' => 'URL del paquet d\'habilitació (KB5054156)', 'default' => 'https://catalog.sf.dl.delivery.mp.microsoft.com/filestreamingservice/files/fa84cc49-18b2-4c26-b389-90c96e6ae0d2/public/windows11.0-kb5054156-x64_a0c1638cbcf4cf33dbe9a5bef69db374b4786974.msu'],
                    ['name' => 'ISO_URL', 'label' => 'URL de la ISO de Windows 11 (buit = només eKB)', 'default' => ''],
                    ['name' => 'ISO_SHA256', 'label' => 'SHA-256 de la ISO (opcional)', 'default' => ''],
                    ['name' => 'MIN_FREE_GB', 'label' => 'Espai lliure mínim a C: per a la ISO (GB)', 'default' => '25'],
                    ['name' => 'DIR_TREBALL', 'label' => 'Carpeta de treball a l\'equip', 'default' => 'C:\\Win11Upgrade'],
                ],
                'codi' => <<<'YAML'
                    - name: Windows - pujar de versió
                      hosts: triar_abans_executar
                      gather_facts: false

                      vars:
                        nom_tasca: HeimdEye-pujada-versio
                        script_versio: |
                          $Ansible.Changed = $false
                          $cv   = Get-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion'
                          $lcid = (Get-ItemProperty 'HKLM:\SYSTEM\CurrentControlSet\Control\Nls\Language').InstallLanguage
                          $rb1  = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending'
                          $rb2  = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired'
                          [pscustomobject]@{
                            build   = [int]$cv.CurrentBuildNumber
                            ubr     = [int]$cv.UBR
                            display = [string]$cv.DisplayVersion
                            edition = [string]$cv.EditionID
                            lang    = [Globalization.CultureInfo]::GetCultureInfo([Convert]::ToInt32($lcid, 16)).Name
                            free_gb = [int][math]::Floor((Get-PSDrive C).Free / 1GB)
                            pending = [bool]((Test-Path $rb1) -or (Test-Path $rb2))
                          }

                        # Munta la ISO, executa setup.exe i retorna el codi de sortida en hexadecimal.
                        # Es fa tot dins el mateix procés perquè la lletra d'unitat de la ISO només la veu la sessió que la munta.
                        script_setup: |
                          param([string]$Iso, [string]$SetupArgs, [string]$LogDir)
                          $ErrorActionPreference = 'Stop'
                          $Ansible.Changed = $true
                          New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
                          $img = Mount-DiskImage -ImagePath $Iso -PassThru
                          try {
                            $letter = $null
                            for ($i = 0; $i -lt 15 -and -not $letter; $i++) {
                              $letter = ($img | Get-Volume).DriveLetter
                              if (-not $letter) { Start-Sleep -Seconds 2 }
                            }
                            if (-not $letter) { throw "No s'ha pogut obtenir la lletra d'unitat de la ISO" }
                            $p = Start-Process -FilePath "$($letter):\setup.exe" -ArgumentList $SetupArgs -Wait -PassThru
                            '{0:X8}' -f $p.ExitCode
                          }
                          finally {
                            Dismount-DiskImage -ImagePath $Iso -ErrorAction SilentlyContinue | Out-Null
                          }

                        # Script que es deixa a l'equip i executa la tasca programada: pujada completa i reinici.
                        script_fons: |
                          param([string]$Iso, [string]$SetupArgs, [string]$LogDir)
                          $ErrorActionPreference = 'Stop'
                          $sortida = Join-Path (Split-Path $Iso) 'setup-exit.txt'
                          'iniciat ' + (Get-Date -Format s) | Set-Content $sortida
                          try {
                            New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
                            $img = Mount-DiskImage -ImagePath $Iso -PassThru
                            $letter = $null
                            for ($i = 0; $i -lt 15 -and -not $letter; $i++) {
                              $letter = ($img | Get-Volume).DriveLetter
                              if (-not $letter) { Start-Sleep -Seconds 2 }
                            }
                            if (-not $letter) { throw "No s'ha pogut obtenir la lletra d'unitat de la ISO" }
                            $p = Start-Process -FilePath "$($letter):\setup.exe" -ArgumentList $SetupArgs -Wait -PassThru
                            $codi = '{0:X8}' -f $p.ExitCode
                            "setup $codi " + (Get-Date -Format s) | Add-Content $sortida
                            Dismount-DiskImage -ImagePath $Iso -ErrorAction SilentlyContinue | Out-Null
                            if ($codi.StartsWith('C19')) { throw "setup.exe ha fallat: 0x$codi" }
                            'reiniciant ' + (Get-Date -Format s) | Add-Content $sortida
                            Restart-Computer -Force
                          }
                          catch {
                            "error: $($_.Exception.Message)" | Add-Content $sortida
                            exit 1
                          }

                        setup_compat_args: >-
                          /auto upgrade /quiet /eula accept /compat scanonly
                          /dynamicupdate disable /telemetry disable /copylogs {{ DIR_TREBALL }}\logs
                        setup_upgrade_args: >-
                          /auto upgrade /quiet /eula accept /compat ignorewarning
                          /dynamicupdate disable /showoobe none /telemetry disable /noreboot
                          /copylogs {{ DIR_TREBALL }}\logs

                      tasks:
                        # ============================================================ 1. Estat inicial
                        - name: Llegir versió actual
                          ansible.windows.win_powershell:
                            script: "{{ script_versio }}"
                          register: r_ini

                        - name: Decidir el camí de pujada
                          ansible.builtin.set_fact:
                            osv: "{{ r_ini.output[0] }}"
                            cami: >-
                              {{ 'cap' if (r_ini.output[0].build | int) >= (TARGET_BUILD | int)
                                 else ('ekb' if (r_ini.output[0].build | int) == (EKB_SOURCE_BUILD | int) else 'iso') }}

                        - name: Estat inicial
                          ansible.builtin.debug:
                            msg: >-
                              {{ inventory_hostname }}: {{ osv.display }} (build {{ osv.build }}.{{ osv.ubr }}),
                              {{ osv.edition }}, idioma {{ osv.lang }}, {{ osv.free_gb }} GB lliures,
                              reinici pendent={{ osv.pending }} -> camí: {{ cami | trim }}

                        - name: Equips ja a la versió objectiu o superior
                          ansible.builtin.meta: end_host
                          when: cami | trim == 'cap'

                        # Idempotència: si una pujada per ISO ja és en marxa, tornar a executar l'acció no la relança.
                        - name: Mirar si ja hi ha una pujada en marxa
                          ansible.windows.win_powershell:
                            script: |
                              $Ansible.Changed = $false
                              $t = Get-ScheduledTask -TaskName '{{ nom_tasca }}' -ErrorAction SilentlyContinue
                              [bool]($t -and $t.State -eq 'Running')
                          register: r_en_marxa

                        - name: Pujada ja en marxa, no es torna a llançar
                          ansible.builtin.debug:
                            msg: "{{ inventory_hostname }}: la pujada ja és en marxa (vegeu {{ DIR_TREBALL }}\\setup-exit.txt)."
                          when: r_en_marxa.output[0] | bool

                        - name: Sortir si hi ha una pujada en marxa
                          ansible.builtin.meta: end_host
                          when: r_en_marxa.output[0] | bool

                        - name: Reiniciar si hi ha un reinici pendent
                          ansible.windows.win_reboot:
                            reboot_timeout: 1800
                          when: osv.pending | bool

                        # Restes d'un intent fallit via Windows Update ($WINDOWS.~BT, memòria cau de descàrregues).
                        - name: Netejar la memòria cau de Windows Update i restes d'intents anteriors
                          ansible.windows.win_powershell:
                            script: |
                              Stop-Service -Name wuauserv, bits -Force -ErrorAction SilentlyContinue
                              Remove-Item "$env:SystemRoot\SoftwareDistribution\Download\*" -Recurse -Force -ErrorAction SilentlyContinue
                              if (Test-Path 'C:\$WINDOWS.~BT') { Remove-Item 'C:\$WINDOWS.~BT' -Recurse -Force -ErrorAction SilentlyContinue }
                              Start-Service -Name bits, wuauserv -ErrorAction SilentlyContinue
                          become: true
                          become_method: ansible.builtin.runas
                          become_user: SYSTEM

                        - name: Carpeta de treball
                          ansible.windows.win_file:
                            path: "{{ DIR_TREBALL }}"
                            state: directory

                        # ============================================================ 2A. 24H2 -> 25H2 amb eKB (síncron)
                        - name: Camí eKB
                          when: cami | trim == 'ekb'
                          block:
                            - name: Comprovar el prerequisit de LCU per a l'eKB
                              ansible.builtin.assert:
                                that: (osv.ubr | int) >= (EKB_MIN_UBR | int)
                                fail_msg: >-
                                  Build {{ osv.build }}.{{ osv.ubr }}: cal la revisió {{ EKB_MIN_UBR }} o posterior abans de l'eKB.
                                  Executa abans l'acció «Windows: instal·lar actualitzacions de qualitat».

                            - name: Descarregar l'eKB
                              ansible.windows.win_get_url:
                                url: "{{ EKB_URL }}"
                                dest: '{{ DIR_TREBALL }}\ekb.msu'
                                force: false

                            - name: Aplicar l'eKB amb DISM (com a SYSTEM)
                              ansible.windows.win_command: >-
                                dism.exe /Online /Add-Package /PackagePath:{{ DIR_TREBALL }}\ekb.msu /Quiet /NoRestart
                              become: true
                              become_method: ansible.builtin.runas
                              become_user: SYSTEM
                              register: r_dism
                              failed_when: r_dism.rc not in [0, 3010]

                            - name: Reiniciar per activar la nova versió
                              ansible.windows.win_reboot:
                                reboot_timeout: 1800

                            - name: Llegir versió final
                              ansible.windows.win_powershell:
                                script: "{{ script_versio }}"
                              register: r_fi
                              retries: 10
                              delay: 30
                              until: r_fi is succeeded

                            - name: Comprovar que s'ha arribat a la versió objectiu
                              ansible.builtin.assert:
                                that: (r_fi.output[0].build | int) >= (TARGET_BUILD | int)
                                fail_msg: >-
                                  {{ inventory_hostname }} continua a {{ r_fi.output[0].build }}.{{ r_fi.output[0].ubr }}.
                                  Mira C:\$WINDOWS.~BT\Sources\Rollback\ o executa SetupDiag.
                                success_msg: "{{ inventory_hostname }}: build {{ r_fi.output[0].build }}.{{ r_fi.output[0].ubr }}"

                            - name: Esborrar l'eKB
                              ansible.windows.win_file:
                                path: '{{ DIR_TREBALL }}\ekb.msu'
                                state: absent

                        # ============================================================ 2B. <24H2 -> 25H2 amb ISO (en segon pla)
                        - name: Camí ISO
                          when: cami | trim == 'iso'
                          block:
                            - name: Comprovar que hi ha ISO i espai
                              ansible.builtin.assert:
                                that:
                                  - ISO_URL | length > 0
                                  - (osv.free_gb | int) >= (MIN_FREE_GB | int)
                                fail_msg: >-
                                  {{ 'Falta ISO_URL: aquest equip (build ' ~ osv.build ~ ') necessita la ISO. ' if ISO_URL | length == 0 else '' }}
                                  {{ ('Només ' ~ osv.free_gb ~ ' GB lliures a C: (mínim ' ~ MIN_FREE_GB ~ ' GB).') if (osv.free_gb | int) < (MIN_FREE_GB | int) else '' }}

                            - name: Descarregar la ISO
                              ansible.windows.win_get_url:
                                url: "{{ ISO_URL }}"
                                dest: '{{ DIR_TREBALL }}\win11.iso'
                                checksum: "{{ ISO_SHA256 | default(omit, true) }}"
                                checksum_algorithm: sha256
                                force: false
                                timeout: 1800

                            - name: Anàlisi de compatibilitat (setup /compat scanonly)
                              ansible.windows.win_powershell:
                                parameters:
                                  Iso: '{{ DIR_TREBALL }}\win11.iso'
                                  SetupArgs: "{{ setup_compat_args }}"
                                  LogDir: '{{ DIR_TREBALL }}\logs'
                                script: "{{ script_setup }}"
                              become: true
                              become_method: ansible.builtin.runas
                              become_user: SYSTEM
                              register: r_compat

                            - name: Verificar el resultat de compatibilitat (0xC1900210 = sense problemes)
                              ansible.builtin.assert:
                                that: r_compat.output[0] == 'C1900210'
                                fail_msg: >-
                                  Compatibilitat KO: 0x{{ r_compat.output[0] }}. Logs a {{ DIR_TREBALL }}\logs i a
                                  C:\$WINDOWS.~BT\Sources\Panther\ (CompatData_*.xml).

                            - name: Deixar l'script de la pujada a l'equip
                              ansible.windows.win_copy:
                                content: "{{ script_fons }}"
                                dest: '{{ DIR_TREBALL }}\pujada.ps1'

                            - name: Crear i llançar la tasca programada (SYSTEM)
                              ansible.windows.win_powershell:
                                parameters:
                                  Nom: "{{ nom_tasca }}"
                                  Script: '{{ DIR_TREBALL }}\pujada.ps1'
                                  Iso: '{{ DIR_TREBALL }}\win11.iso'
                                  SetupArgs: "{{ setup_upgrade_args }}"
                                  LogDir: '{{ DIR_TREBALL }}\logs'
                                script: |
                                  param([string]$Nom, [string]$Script, [string]$Iso, [string]$SetupArgs, [string]$LogDir)
                                  $Ansible.Changed = $true
                                  Unregister-ScheduledTask -TaskName $Nom -Confirm:$false -ErrorAction SilentlyContinue
                                  $arguments = "-NoProfile -ExecutionPolicy Bypass -File `"$Script`" -Iso `"$Iso`" -SetupArgs `"$SetupArgs`" -LogDir `"$LogDir`""
                                  $accio = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument $arguments
                                  $princ = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -RunLevel Highest
                                  $conf  = New-ScheduledTaskSettingsSet -ExecutionTimeLimit (New-TimeSpan -Hours 6)
                                  Register-ScheduledTask -TaskName $Nom -Action $accio -Principal $princ -Settings $conf | Out-Null
                                  Start-ScheduledTask -TaskName $Nom
                              become: true
                              become_method: ansible.builtin.runas
                              become_user: SYSTEM

                            - name: Avís
                              ansible.builtin.debug:
                                msg: >-
                                  {{ inventory_hostname }}: pujada llançada en segon pla (build actual {{ osv.build }}).
                                  Trigarà entre 1 i 3 h i l'equip es reiniciarà sol; no l'apaguis.
                                  Seguiment: {{ DIR_TREBALL }}\setup-exit.txt i tornant a executar aquesta acció (dirà si l'equip ja és a la versió).

                          rescue:
                            - name: Informació per diagnosticar
                              ansible.builtin.fail:
                                msg: >-
                                  La pujada ha fallat a {{ inventory_hostname }}. Revisa {{ DIR_TREBALL }}\logs,
                                  C:\$WINDOWS.~BT\Sources\Panther\setupact.log i, si hi ha hagut rollback,
                                  C:\$WINDOWS.~BT\Sources\Rollback\. SetupDiag.exe ho resumeix automàticament.
                    YAML,
            ],
            [
                'nom' => 'Windows: engegar l\'equip amb Wake-on-LAN',
                'descripcio' => 'Envia el paquet màgic de Wake-on-LAN a la MAC de l\'equip des del servidor i espera que respongui WinRM (port 5985). Només funciona si el servidor és a la mateixa xarxa (difusió) que l\'equip i la BIOS té WoL activat. Abans de provar-la o copiar-la, tria els equips: el hosts: del codi és «triar_abans_executar».',
                'temps_max_seg' => 600,
                'parametres' => [
                    ['name' => 'MAC', 'label' => 'Adreça MAC de l\'equip (aa:bb:cc:dd:ee:ff). Quan existeixi la variable d\'alumne mac_estacio, posar-hi per defecte {{mac_estacio}}', 'default' => ''],
                    ['name' => 'BROADCAST', 'label' => 'Adreça de difusió de la xarxa', 'default' => '255.255.255.255'],
                    ['name' => 'PORT_ESPERA', 'label' => 'Port que s\'espera que respongui', 'default' => '5985'],
                    ['name' => 'TEMPS_ESPERA_SEG', 'label' => 'Temps màxim d\'espera (s)', 'default' => '240'],
                ],
                'codi' => <<<'YAML'
                    - name: Windows - engegar amb WoL
                      hosts: triar_abans_executar
                      gather_facts: false

                      tasks:
                        - name: Comprovar la MAC
                          ansible.builtin.assert:
                            that: MAC is regex('^([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}$')
                            fail_msg: "Cal indicar la MAC de {{ inventory_hostname }} al paràmetre MAC (format aa:bb:cc:dd:ee:ff)."
                            quiet: true
                          delegate_to: localhost

                        - name: Enviar el paquet màgic
                          community.general.wakeonlan:
                            mac: "{{ MAC }}"
                            broadcast: "{{ BROADCAST }}"
                          delegate_to: localhost

                        - name: Esperar que respongui el port
                          ansible.builtin.wait_for:
                            host: "{{ ansible_host | default(inventory_hostname) }}"
                            port: "{{ PORT_ESPERA | int }}"
                            delay: 5
                            timeout: "{{ TEMPS_ESPERA_SEG | int }}"
                          delegate_to: localhost
                          register: wol_resultat

                        - name: Resultat
                          ansible.builtin.debug:
                            msg: "{{ inventory_hostname }} ({{ ansible_host | default('?') }}) respon al port {{ PORT_ESPERA }}."
                          when: wol_resultat is succeeded
                    YAML,
            ],
            [
                'nom' => 'Windows: instal·lar un programa des d\'una URL',
                'descripcio' => 'Descarrega un instal·lador (MSI o EXE), el instal·la en silenci i comprova que el programa existeix. Si ja hi és (la ruta de comprovació existeix), no fa res. Serveix per a qualsevol programa canviant els paràmetres. Abans de provar-la o copiar-la, tria els equips: el hosts: del codi és «triar_abans_executar».',
                'temps_max_seg' => 1800,
                'parametres' => [
                    ['name' => 'NOM', 'label' => 'Nom del programa (només per al missatge i el fitxer temporal)', 'default' => ''],
                    ['name' => 'URL', 'label' => 'URL de l\'instal·lador', 'default' => ''],
                    ['name' => 'EXTENSIO', 'label' => 'Extensió del fitxer: msi o exe', 'default' => 'msi'],
                    ['name' => 'ARGUMENTS', 'label' => 'Arguments d\'instal·lació silenciosa', 'default' => '/qn /norestart'],
                    ['name' => 'COMPROVA_RUTA', 'label' => 'Ruta que existeix si el programa està instal·lat', 'default' => ''],
                    ['name' => 'SHA256', 'label' => 'SHA-256 de l\'instal·lador (opcional, recomanat)', 'default' => ''],
                ],
                'codi' => <<<'YAML'
                    - name: Windows - instal·lar programa
                      hosts: triar_abans_executar
                      gather_facts: false

                      vars:
                        fitxer: 'C:\Windows\Temp\he-{{ NOM | regex_replace("[^A-Za-z0-9._-]", "_") }}.{{ EXTENSIO | lower }}'

                      tasks:
                        - name: Comprovar els paràmetres
                          ansible.builtin.assert:
                            that:
                              - NOM | length > 0
                              - URL | length > 0
                              - COMPROVA_RUTA | length > 0
                              - EXTENSIO | lower in ['msi', 'exe']
                            fail_msg: "Calen els paràmetres NOM, URL i COMPROVA_RUTA, i EXTENSIO ha de ser msi o exe."
                            quiet: true

                        - name: Mirar si ja està instal·lat
                          ansible.windows.win_stat:
                            path: "{{ COMPROVA_RUTA }}"
                          register: abans

                        - name: Instal·lar {{ NOM }}
                          when: not abans.stat.exists
                          block:
                            - name: Descarregar l'instal·lador
                              ansible.windows.win_get_url:
                                url: "{{ URL }}"
                                dest: "{{ fitxer }}"
                                checksum: "{{ SHA256 | default(omit, true) }}"
                                checksum_algorithm: sha256
                                force: false
                                timeout: 900

                            - name: Executar l'instal·lador en silenci
                              ansible.windows.win_package:
                                path: "{{ fitxer }}"
                                arguments: "{{ ARGUMENTS }}"
                                state: present
                                creates_path: "{{ COMPROVA_RUTA }}"
                              register: instal

                            - name: Reiniciar si l'instal·lador ho demana
                              ansible.windows.win_reboot:
                              when: instal.reboot_required | default(false)

                          always:
                            - name: Esborrar l'instal·lador
                              ansible.windows.win_file:
                                path: "{{ fitxer }}"
                                state: absent

                        - name: Comprovar que ara hi és
                          ansible.windows.win_stat:
                            path: "{{ COMPROVA_RUTA }}"
                          register: despres
                          failed_when: not despres.stat.exists

                        - name: Resultat
                          ansible.builtin.debug:
                            msg: "{{ NOM }} {{ 'ja era instal·lat' if abans.stat.exists else 'instal·lat' }} a {{ inventory_hostname }}"
                    YAML,
            ],
            [
                'nom' => 'Windows: WireGuard utilitzable per l\'alumne sense ser administrador',
                'descripcio' => 'Instal·la WireGuard si falta, activa la interfície limitada (LimitedOperatorUI), afegeix l\'usuari de domini de l\'alumne al grup «Operadors de configuració de xarxa» i importa el túnel des del fitxer .conf que l\'alumne ha deixat a Descàrregues. Així l\'alumne pot activar i desactivar el túnel sense permisos d\'administrador. Abans de provar-la o copiar-la, tria els equips: el hosts: del codi és «triar_abans_executar».',
                'temps_max_seg' => 900,
                'parametres' => [
                    ['name' => 'USUARI_DOMINI', 'label' => 'Usuari de domini de l\'alumne. Quan es canviï el nom de la variable, posar-hi {{usuari_domini}}', 'default' => '{{nom_alum}}'],
                    ['name' => 'NOM_TUNEL', 'label' => 'Nom del túnel (sense extensió)', 'default' => 'isard-vpn'],
                    ['name' => 'ARXIU_CONF', 'label' => 'Fitxer .conf que ha descarregat l\'alumne', 'default' => 'C:\\Users\\{{nom_alum}}\\Downloads\\isard-vpn.conf'],
                    ['name' => 'INSTALAR', 'label' => 'Instal·lar WireGuard si falta (si/no)', 'default' => 'si'],
                    ['name' => 'URL_INSTALADOR', 'label' => 'Instal·lador de WireGuard', 'default' => 'https://download.wireguard.com/windows-client/wireguard-installer.exe'],
                ],
                'codi' => <<<'YAML'
                    - name: Windows - WireGuard per a l'alumne
                      hosts: triar_abans_executar
                      gather_facts: false

                      vars:
                        carpeta_tunels: 'C:\Program Files\WireGuard\Data\Configurations'
                        conf_desti: '{{ carpeta_tunels }}\{{ NOM_TUNEL }}.conf'
                        dpapi: '{{ carpeta_tunels }}\{{ NOM_TUNEL }}.conf.dpapi'

                      tasks:
                        - name: Comprovar els paràmetres
                          ansible.builtin.assert:
                            that:
                              - USUARI_DOMINI | length > 0
                              - NOM_TUNEL | length > 0
                            fail_msg: "Cal USUARI_DOMINI i NOM_TUNEL."
                            quiet: true

                        - name: Mirar si WireGuard és instal·lat
                          ansible.windows.win_service_info:
                            name: WireGuardManager
                          register: wg_servei

                        - name: Instal·lar WireGuard
                          when:
                            - (INSTALAR | bool)
                            - wg_servei.services | length == 0
                          block:
                            - name: Descarregar l'instal·lador
                              ansible.windows.win_get_url:
                                url: "{{ URL_INSTALADOR }}"
                                dest: 'C:\Windows\Temp\wireguard-installer.exe'

                            - name: Instal·lar en silenci
                              ansible.windows.win_package:
                                path: 'C:\Windows\Temp\wireguard-installer.exe'
                                arguments: /install /quiet /norestart
                                state: present
                                creates_path: 'C:\Program Files\WireGuard\wireguard.exe'

                            - name: Esborrar l'instal·lador
                              ansible.windows.win_file:
                                path: 'C:\Windows\Temp\wireguard-installer.exe'
                                state: absent

                        - name: Esperar el servei WireGuardManager
                          ansible.windows.win_service_info:
                            name: WireGuardManager
                          register: wg_servei
                          until: wg_servei.services | length > 0
                          retries: 10
                          delay: 3

                        - name: Activar la interfície limitada de WireGuard
                          ansible.windows.win_regedit:
                            path: HKLM:\Software\WireGuard
                            name: LimitedOperatorUI
                            data: 1
                            type: dword

                        - name: Afegir l'alumne al grup Network Configuration Operators (SID S-1-5-32-556)
                          ansible.windows.win_powershell:
                            parameters:
                              Usuari: "{{ USUARI_DOMINI }}"
                            script: |
                              param([string]$Usuari)
                              $grup = Get-LocalGroup -SID 'S-1-5-32-556'
                              $ja = Get-LocalGroupMember -Group $grup -ErrorAction SilentlyContinue |
                                    Where-Object { $_.Name -like "*\$Usuari" -or $_.Name -eq $Usuari }
                              if ($ja) { $Ansible.Changed = $false; return }
                              Add-LocalGroupMember -Group $grup -Member $Usuari
                              $Ansible.Changed = $true

                        - name: Mirar si el túnel ja és importat
                          ansible.windows.win_stat:
                            path: "{{ dpapi }}"
                            get_checksum: false
                          register: dpapi_abans

                        - name: Importar el túnel
                          when: not dpapi_abans.stat.exists
                          block:
                            - name: Mirar si l'alumne ha deixat el .conf
                              ansible.windows.win_stat:
                                path: "{{ ARXIU_CONF }}"
                                get_checksum: false
                              register: conf_stat

                            - name: Aturar si falta el .conf
                              ansible.builtin.fail:
                                msg: "No hi ha {{ ARXIU_CONF }}. L'alumne ha de descarregar el fitxer del túnel."
                              when: not conf_stat.stat.exists

                            - name: Copiar el .conf a la carpeta de WireGuard (ell el converteix a .dpapi)
                              ansible.windows.win_copy:
                                src: "{{ ARXIU_CONF }}"
                                dest: "{{ conf_desti }}"
                                remote_src: true

                            - name: Esperar que WireGuard generi el .dpapi
                              ansible.windows.win_stat:
                                path: "{{ dpapi }}"
                                get_checksum: false
                              register: dpapi_despres
                              until: dpapi_despres.stat.exists
                              retries: 6
                              delay: 5

                            - name: Aturar si no s'ha generat el .dpapi
                              ansible.builtin.fail:
                                msg: "WireGuard no ha generat {{ dpapi }}. Comprova que el servei WireGuardManager està en marxa."
                              when: not dpapi_despres.stat.exists

                        - name: Resum
                          ansible.builtin.debug:
                            msg: "{{ inventory_hostname }}: túnel {{ NOM_TUNEL }} preparat per a {{ USUARI_DOMINI }}."
                    YAML,
            ],
        ];

        foreach ($actions as $position => $def) {
            $action = $library->actions()->updateOrCreate(
                ['nom' => $def['nom']],
                [
                    'bloc_id' => $block->id,
                    'descripcio' => $def['descripcio'],
                    'executor' => Executor::Ansible,
                    'sistema' => HostSystem::Windows, // en llançar-les, només surten els equips Windows
                    'posicio' => $position + 1,
                ],
            );
            if (! $action->versions()->exists()) {
                $action->versions()->create([
                    'versio' => 1,
                    'codi' => $def['codi'],
                    'parametres' => $def['parametres'],
                    'temps_max_seg' => $def['temps_max_seg'],
                ]);
            }
        }
    }
}
