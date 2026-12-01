<?php

namespace App\Runner;

use App\Enums\Executor;
use App\Models\HostType;
use App\Models\Module;
use App\Models\Secret;
use App\Runner\Ansible\Playbook;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Comprovacions del codi d'un check o d'una acció, en desar-lo i abans d'executar-lo:
 *
 * - ssh i Ansible han de dir a quins grups d'equips van (capçalera "# hosts:" o el "hosts:"
 *   dels plays), sense "all": l'inventari només porta aquests equips;
 * - cap secret no pot arribar en clar a un equip d'alumne: amb ssh, el codi només pot fer servir
 *   l'usuari i la clau pública d'un secret; amb Ansible, la resta només passada per password_hash
 *   o en tasques amb delegate_to: localhost.
 */
class CodeValidator
{
    /** @throws InvalidArgumentException amb el primer problema trobat */
    public function validate(Module $module, Executor $executor, string $code): void
    {
        $this->assertNoLegacyHeaders($code);
        $this->hostTypes($module, $executor, $code);
        $this->assertNoLeakedSecrets($module, $executor, $code);
    }

    /**
     * Tipus d'equip on s'executa el codi (null amb l'executor local, que no en té).
     *
     * @return Collection<int, HostType>|null
     *
     * @throws InvalidArgumentException
     */
    public function hostTypes(Module $module, Executor $executor, string $code): ?Collection
    {
        // L'executor agent fa servir "# hosts:" per dir a quin rol (hostname d'instància) va la
        // feina, però aquests rols no són tipus d'equip del mòdul: no es validen contra l'inventari.
        if ($executor === Executor::Agent) {
            $rols = CodeHeaders::parse($code)->hosts
                ?: throw new InvalidArgumentException('Falta la capçalera "# hosts:" amb el rol (hostname) de les instàncies on executar el codi');
            if (in_array('all', $rols, true)) {
                throw new InvalidArgumentException('No es pot fer servir "all": cal dir els rols concrets');
            }
            self::assertChooseAlone($rols);

            return null;
        }

        $groups = match ($executor) {
            Executor::Ssh => CodeHeaders::parse($code)->hosts
                ?: throw new InvalidArgumentException('Falta la capçalera "# hosts:" amb els equips on executar el codi'),
            Executor::Ansible => Playbook::parse($code)->hostGroups(),
            default => null,
        };
        if ($groups === null) {
            return null;
        }
        if (in_array('all', $groups, true)) {
            throw new InvalidArgumentException('No es pot fer servir "all": cal dir els grups d\'equips concrets');
        }
        // Acció genèrica: els equips es trien en executar-la (i llavors es valida el codi reescrit).
        if (in_array(HostsRewriter::CHOOSE, $groups, true)) {
            self::assertChooseAlone($groups);

            return null;
        }
        // La biblioteca no té equips propis: els grups es validen en provar el codi (contra el mòdul
        // de context) i en copiar-lo a una tasca real.
        if ($module->isLibrary()) {
            return null;
        }

        $matches = fn (HostType $type, string $group) => $type->grup_ansible === $group || $type->nom === $group;
        $visible = $module->visibleHostTypes();
        $unknown = array_filter($groups, fn ($group) => ! $visible->contains(fn (HostType $type) => $matches($type, $group)));
        if ($unknown) {
            throw new InvalidArgumentException('No existeix el grup d\'equips '.implode(', ', $unknown));
        }

        return $visible
            ->filter(fn (HostType $type) => collect($groups)->contains(fn ($group) => $matches($type, $group)))
            ->values();
    }

    /**
     * "triar_abans_executar" no es pot barrejar amb grups concrets.
     *
     * @param  list<string>  $groups
     */
    private static function assertChooseAlone(array $groups): void
    {
        if (in_array(HostsRewriter::CHOOSE, $groups, true) && count(array_unique($groups)) > 1) {
            throw new InvalidArgumentException('"'.HostsRewriter::CHOOSE.'" ha d\'anar sol, sense altres grups d\'equips');
        }
    }

    /** @throws InvalidArgumentException si el codi fa servir formes que ja no existeixen */
    public function assertNoLegacyHeaders(string $code): void
    {
        if (CodeHeaders::parse($code)->legacyCredential !== null) {
            throw new InvalidArgumentException('La capçalera "# credencial:" ja no existeix. En local, fes servir el secret directament ($HE_SECRET_<NOM>_USER, _PASSWORD, _KEY_FILE); amb ssh, l\'accés és el del tipus d\'equip o el del mòdul.');
        }
        if (Playbook::mentions($code, 'heimdeye_ssh_pubkey_file')) {
            throw new InvalidArgumentException('heimdeye_ssh_pubkey_file ja no existeix: fes servir la clau pública del secret, {{ <secret>.pubkey }} (per exemple {{ ssh_jaume.pubkey }}).');
        }
    }

    /** @throws InvalidArgumentException */
    public function assertNoLeakedSecrets(Module $module, Executor $executor, string $code): void
    {
        $secrets = $module->visibleSecrets();
        $leaked = match ($executor) {
            // L'agent executa bash a la màquina de l'alumne: cap secret no hi pot arribar en clar.
            Executor::Ssh, Executor::Agent => $secrets->flatMap(fn (Secret $secret) => SecretRefs::sensitiveEnvNamesIn($code, $secret))->values()->all(),
            Executor::Ansible => Playbook::parse($code)->leakedSecrets($secrets->keys()->all()),
            default => [],
        };
        if ($leaked === []) {
            return;
        }

        throw new InvalidArgumentException(match ($executor) {
            Executor::Ssh, Executor::Agent => 'El codi fa servir '.implode(', ', $leaked).': arribaria en clar a la màquina de l\'alumne (només es poden fer servir _USER i _PUBKEY)',
            default => 'El secret '.implode(', ', $leaked).' arribaria en clar a l\'equip de l\'alumne: fes-lo servir amb password_hash o en una tasca amb delegate_to: localhost',
        });
    }
}
