<?php

namespace App\Filament\Resources\Students\Pages;

use App\Filament\Resources\Students\StudentResource;
use App\Models\AcademicYear;
use App\Models\Group;
use App\Models\Module;
use App\Models\Student;
use App\Support\Library;
use App\Support\StudentImporter;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Importar la llista de l'aula: enganxar-la o arrossegar el fitxer, previsualitzar
 * els canvis i, només si es confirma, aplicar-los.
 */
class ImportStudents extends Page
{
    protected static string $resource = StudentResource::class;

    protected static ?string $title = 'Importar persones';

    protected string $view = 'filament.pages.import-students';

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** Resum de la previsualització, per mostrar-lo (null = encara no s'ha previsualitzat). */
    public ?array $preview = null;

    public ?string $error = null;

    public function mount(): void
    {
        $year = AcademicYear::where('es_actual', true)->first();
        $this->form->fill([
            'modul_id' => Module::query()->when($year, fn ($q) => $q->where('curs_id', $year->id))->orderBy('codi')->value('id'),
            'desactivar' => true,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make()
                    ->schema([
                        Select::make('modul_id')
                            ->label('Mòdul')
                            ->options(fn () => self::modules()
                                ->mapWithKeys(fn (Module $m) => [$m->id => trim("{$m->codi} {$m->nom}").' · '.$m->academicYear?->nom]))
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (Set $set) {
                                $set('grup_id', null);
                                $this->resetPreview();
                            }),
                        Select::make('grup_id')
                            ->label('Grup')
                            ->options(fn (Get $get) => Group::where('curs_id', Module::find($get('modul_id'))?->curs_id)->orderBy('codi')->get()
                                ->mapWithKeys(fn (Group $g) => [$g->id => $g->label()]))
                            ->placeholder('Cap (no es canvia)')
                            ->helperText('Tots els alumnes de la llista passen a aquest grup-classe (Administració → Grups).'),
                        View::make('filament.import-dropzone'),
                        Textarea::make('text')
                            ->label('Llista')
                            ->helperText(fn (Get $get) => Module::find($get('modul_id'))?->isClassroom()
                                ? 'Mòdul d\'aula: una fila per equip. Capçalera amb, com a mínim, '.implode(', ', StudentImporter::EQUIP_COLUMNS).' (el nom, p. ex. PC07). Opcional: ordre (si no n\'hi ha, els números del nom). Cada columna més (ip, mac...) es desa com a variable de l\'equip. Els equips no tenen usuari d\'accés.'
                                : 'Capçalera amb, com a mínim, '.implode(', ', StudentImporter::COLUMNS).'. Opcionals: taula (o ordre), rol (alumne, professor, admin) i usuari. Cada columna més es desa com a variable de la persona. Separada per comes o tabuladors (es pot enganxar directament del full de càlcul).')
                            ->rows(10)
                            ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace; font-size: .8rem'])
                            ->required()
                            ->live(debounce: 500)
                            ->afterStateUpdated(fn () => $this->resetPreview()),
                        Toggle::make('desactivar')
                            ->label('Marcar inactius els alumnes del mòdul que no surten a la llista')
                            ->helperText('No s\'esborra mai cap alumne ni cap resultat.'),
                        Actions::make([
                            Action::make('previsualitzar')
                                ->label('Previsualitzar')
                                ->icon(Heroicon::OutlinedEye)
                                ->color('gray')
                                ->action(fn () => $this->previewImport()),
                            Action::make('importar')
                                ->label('Importar')
                                ->icon(Heroicon::OutlinedArrowDownTray)
                                ->color('primary')
                                ->disabled(fn () => $this->preview === null)
                                ->requiresConfirmation()
                                ->modalDescription(fn () => $this->preview ? $this->confirmText() : null)
                                ->action(fn () => $this->import()),
                        ]),
                    ]),
            ]);
    }

    private function resetPreview(): void
    {
        $this->preview = null;
        $this->error = null;
    }

    /**
     * Mòduls on es pot importar: tots menys la biblioteca; els d'aula, només qui gestiona les persones
     * del curs Biblioteca.
     *
     * @return Collection<int, Module>
     */
    private static function modules(): Collection
    {
        return Module::regular()->with('academicYear')->orderBy('codi')->get()
            ->filter(fn (Module $m) => ! $m->isClassroom() || Library::canManagePeople(auth()->user()))
            ->values();
    }

    /** @return array{0: Module, 1: list<array<string, string>>}|null */
    private function input(): ?array
    {
        $data = $this->form->getState();
        $module = self::modules()->firstWhere('id', (int) $data['modul_id']);
        if ($module === null) {
            $this->error = 'Tria un mòdul.';

            return null;
        }
        try {
            return [$module, app(StudentImporter::class)->parse($data['text'] ?? '', $module->isClassroom())];
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();

            return null;
        }
    }

    public function previewImport(): void
    {
        $this->resetPreview();
        if (! [$module, $rows] = $this->input()) {
            return;
        }

        try {
            $plan = app(StudentImporter::class)->plan($module, $rows);
        } catch (InvalidArgumentException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $label = fn (array|Student $s) => sprintf('%s · %s (%s)', $s['ordre'] === null ? '—' : sprintf('%02d', $s['ordre']), $s['nom_complet'], $s['usuari']);
        $this->preview = [
            'nous' => array_map($label, $plan['nous']),
            'canvis' => array_map(fn (array $c) => [
                'alumne' => $label($c['student']),
                'diferencies' => array_map(fn (array $d) => [(string) ($d[0] ?? '—'), (string) $d[1]], $c['diferencies']),
            ], $plan['canvis']),
            'iguals' => $plan['iguals'],
            'absents' => array_map($label, $plan['absents']),
        ];
    }

    private function confirmText(): string
    {
        $parts = [count($this->preview['nous']).' persones noves', count($this->preview['canvis']).' amb canvis'];
        if (($this->data['desactivar'] ?? false) && $this->preview['absents']) {
            $parts[] = count($this->preview['absents']).' passaran a inactius';
        }

        return 'S\'aplicaran els canvis de la previsualització: '.implode(', ', $parts).'.';
    }

    public function import(): void
    {
        if (! [$module, $rows] = $this->input()) {
            return;
        }

        $result = app(StudentImporter::class)->apply($module, $rows, (bool) ($this->data['desactivar'] ?? false), ($this->data['grup_id'] ?? null) ? (int) $this->data['grup_id'] : null);
        $this->resetPreview();

        Notification::make()
            ->success()
            ->title('Alumnes importats')
            ->body("{$result['nous']} nous, {$result['canvis']} actualitzats, {$result['desactivats']} marcats inactius.")
            ->send();
    }
}
