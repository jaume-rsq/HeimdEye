<?php

namespace App\Filament\Actions;

use App\Enums\CheckStatus;
use App\Enums\Executor;
use App\Filament\Forms\RowPicker;
use App\Filament\Resources\Checks\CheckResource;
use App\Models\Check;
use App\Models\HostType;
use App\Models\Module;
use App\Models\Student;
use App\Runner\CheckRunner;
use App\Support\CheckSummary;
use App\Support\Library;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Botó «Verificar ara» d'un check: triar alumnes i posar-lo a la cua amb la versió vigent, un
 * treball per alumne, com Executar a les accions. El resultat compta com el de la nit.
 * Un check no té simulació (només llegeix) ni paràmetres per execució (sempre els per defecte,
 * calculats per a cada alumne), perquè tots els alumnes es comprovin igual.
 */
class LaunchCheck
{
    /**
     * @param  bool  $outdated  botó «Verificar amb la vN»: només surt si hi ha alumnes la darrera
     *                          execució dels quals és d'una versió anterior, i ja els porta marcats
     */
    public static function make(bool $outdated = false): Action
    {
        return Action::make($outdated ? 'actualitzar' : 'verificar')
            ->label(fn (Check $record) => match (true) {
                $outdated => 'Verificar amb la v'.$record->currentVersion?->versio,
                (bool) $record->module?->isLibrary() => 'Comprovar',
                default => 'Verificar ara',
            })
            ->icon($outdated ? Heroicon::OutlinedArrowPath : Heroicon::OutlinedPlay)
            ->color($outdated ? 'success' : 'warning')
            ->visible(fn (Check $record) => ! $outdated || (! $record->module?->isLibrary() && CheckSummary::outdatedStudentIds($record) !== []))
            ->disabled(fn (Check $record) => $record->currentVersion === null)
            ->modalHeading(fn (Check $record) => "Verificar {$record->nom}")
            ->modalDescription(fn (Check $record) => $record->module?->isLibrary()
                ? 'Check de la biblioteca: tria el mòdul (en dona els alumnes, les variables, els equips i els secrets) i, si vols, els equips. Només informa: no compta per als alumnes ni surt al seu seguiment.'
                : 'S\'executa la versió vigent per als alumnes triats. El resultat queda a l\'historial i compta per als alumnes, com el de la nit.')
            ->modalSubmitActionLabel('Verificar')
            ->modalWidth('4xl')
            ->schema(fn (Check $record) => $record->module?->isLibrary() ? self::librarySchema($record) : [
                self::studentPicker(self::students($record), $record)
                    ->required()
                    ->hintAction(
                        Action::make('noAssolits')
                            ->label('Els que no l\'han assolit')
                            ->action(fn (Set $set) => $set('alumnes', self::notPassedStudentIds($record))),
                    ),
            ])
            ->fillForm(fn (Check $record) => $record->module?->isLibrary()
                ? ['context' => array_key_first(Library::targetModules()), 'alumnes' => [], 'equips' => []]
                : ['alumnes' => array_map('strval', $outdated
                    ? CheckSummary::outdatedStudentIds($record)
                    : self::students($record)->modelKeys())])
            ->action(function (Check $record, array $data, Action $action) {
                $version = $record->currentVersion;
                $students = Student::whereKey(array_map('intval', $data['alumnes']))->orderBy('ordre')->get();
                try {
                    $context = $record->module?->isLibrary() ? Module::regular()->find($data['context'] ?? null) : null;
                    app(CheckRunner::class)->launch($record, $students, auth()->user(), context: $context, hostTypes: array_values($data['equips'] ?? []));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }

                Notification::make()
                    ->success()
                    ->title('Verificació a la cua per a '.$students->count().' alumnes')
                    ->body("Versió {$version->versio}. El resultat apareix a l'historial quan acaba.")
                    ->send();

                if ($record->executor === Executor::Agent) {
                    LaunchAction::warnMissingInstances($students, $version->codi, (int) config('heimdeye.agent.expiry_seconds', 900));
                }

                $action->redirect(CheckResource::getUrl('runs', ['record' => $record]));
            });
    }

    /**
     * «Verificar» sobre els checks marcats a la llista (p. ex. tots els d'un bloc): els mateixos
     * alumnes per a tots, un lot per check. Tots han de ser del mateix mòdul.
     */
    public static function bulk(): BulkAction
    {
        return BulkAction::make('verificarMarcats')
            ->label('Verificar')
            ->icon(Heroicon::OutlinedPlay)
            ->color('warning')
            ->modalHeading(fn (EloquentCollection $records) => 'Verificar '.$records->count().' checks')
            ->modalDescription('S\'executa la versió vigent de cada check per als alumnes triats. El resultat compta per als alumnes, com el de la nit.')
            ->modalSubmitActionLabel('Verificar')
            ->modalWidth('4xl')
            ->schema(fn (EloquentCollection $records) => self::sameModule($records)
                ? [self::studentPicker(self::students($records->first()))->required()]
                : [])
            ->fillForm(fn (EloquentCollection $records) => self::sameModule($records)
                ? ['alumnes' => array_map('strval', self::students($records->first())->modelKeys())]
                : [])
            ->action(function (EloquentCollection $records, array $data, BulkAction $action) {
                if (! self::sameModule($records)) {
                    Notification::make()->danger()->title('Marca checks d\'un sol mòdul')->send();
                    $action->halt();
                }
                $students = Student::whereKey(array_map('intval', $data['alumnes']))->orderBy('ordre')->get();
                $queued = 0;
                $errors = [];
                foreach ($records->load(['currentVersion', 'task.block.module']) as $check) {
                    try {
                        app(CheckRunner::class)->launch($check, $students, auth()->user());
                        $queued++;
                    } catch (InvalidArgumentException $e) {
                        $errors[] = "{$check->nom}: {$e->getMessage()}";
                    }
                }

                Notification::make()
                    ->{$errors ? 'warning' : 'success'}()
                    ->title("{$queued} checks a la cua per a {$students->count()} alumnes")
                    ->body($errors ? implode("\n", $errors) : 'Els resultats surten a l\'historial de cada check quan acaben.')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Formulari d'un check de la biblioteca: mòdul de context, alumnes i, si es vol, els tipus
     * d'equip d'aquell mòdul en lloc dels del codi.
     *
     * @return list<mixed>
     */
    private static function librarySchema(Check $check): array
    {
        return [
            Select::make('context')
                ->label('Mòdul')
                ->helperText('On s\'executa: en dona els alumnes, les variables, els equips i els secrets.')
                ->options(fn () => Library::targetModules())
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set) {
                    $set('alumnes', []);
                    $set('equips', []);
                }),
            RowPicker::make('alumnes')
                ->label('Alumnes')
                ->required()
                ->headers(['Ordre', 'Usuari', 'Nom', 'X'])
                ->rows(fn (Get $get) => ($module = Module::regular()->find($get('context')))
                    ? $module->students()->where('es_actiu', true)->orderBy('ordre')->get()
                        ->mapWithKeys(fn (Student $s) => [$s->id => [$s->orderLabel(), $s->usuari, $s->nom_complet, ($s->variables['x'] ?? '')]])->all()
                    : []),
            RowPicker::make('equips')
                ->label('Tipus d\'equip')
                ->helperText('Substitueixen els del codi. Cap marcat = els del codi.')
                ->headers(['Tipus', 'Grup Ansible', 'Nom de host', 'Adreça'])
                ->rows(fn (Get $get) => ($module = Module::regular()->find($get('context')))
                    ? LaunchAction::compatibleHostTypes($module, $check->executor, $check->sistema)->mapWithKeys(fn (HostType $t) => [$t->nom => [
                        $t->nom, $t->grup_ansible, $t->nom_host, $t->adreca,
                    ]])->all()
                    : [])
                ->visible(in_array($check->executor, [Executor::Ssh, Executor::Ansible], true)),
        ];
    }

    private static function sameModule(EloquentCollection $records): bool
    {
        return $records->load('task.block')->map(fn (Check $c) => $c->task?->block?->modul_id)->unique()->count() === 1;
    }

    /** @return Collection<int, Student> alumnes actius del mòdul del check */
    public static function students(Check $check): Collection
    {
        return $check->module->students()->where('es_actiu', true)->orderBy('ordre')->get();
    }

    /**
     * Taula d'alumnes per triar: taula, usuari, nom, X i, si el check ja existeix, la darrera execució.
     *
     * @param  Collection<int, Student>  $students
     */
    public static function studentPicker(Collection $students, ?Check $check = null): RowPicker
    {
        $last = [];
        if ($check?->exists) {
            $last = collect(CheckSummary::students($check))->mapWithKeys(fn (array $s) => [
                $s['id'] => $s['estat'] === null ? 'mai' : "{$s['estat']->value} · v{$s['versio']} · {$s['data']}",
            ])->all();
        }

        return RowPicker::make('alumnes')
            ->label('Alumnes')
            ->headers(['Ordre', 'Usuari', 'Nom', 'X', ...($check?->exists ? ['Darrera execució'] : [])])
            ->rows($students->mapWithKeys(fn (Student $s) => [$s->id => [
                $s->orderLabel(),
                $s->usuari,
                $s->nom_complet,
                ($s->variables['x'] ?? ''),
                ...($check?->exists ? [$last[$s->id] ?? 'mai'] : []),
            ]])->all());
    }

    /** @return list<string> alumnes actius la darrera execució dels quals no és pass (o no en tenen) */
    private static function notPassedStudentIds(Check $check): array
    {
        return collect(CheckSummary::students($check))
            ->filter(fn (array $s) => $s['estat'] !== CheckStatus::Pass)
            ->map(fn (array $s) => (string) $s['id'])
            ->values()
            ->all();
    }
}
