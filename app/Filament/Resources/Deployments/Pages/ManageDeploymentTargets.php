<?php

namespace App\Filament\Resources\Deployments\Pages;

use App\Enums\DeploymentStatus;
use App\Enums\TargetStatus;
use App\Filament\Actions\DeploymentFields;
use App\Filament\Resources\Actions\ActionResource;
use App\Filament\Resources\Deployments\DeploymentResource;
use App\Models\ActionRun;
use App\Models\Deployment;
use App\Models\DeploymentTarget;
use App\Models\Student;
use App\Runner\DeploymentRunner;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * Seguiment d'un desplegament: una fila per alumne amb l'estat (es refresca sol), els intents,
 * la versió amb què ha quedat bé i el darrer missatge. Botons per aturar, reprendre, intentar ara,
 * canviar l'interval o el límit i excloure alumnes.
 *
 * @property Deployment $record
 */
class ManageDeploymentTargets extends ManageRelatedRecords
{
    protected static string $resource = DeploymentResource::class;

    protected static string $relationship = 'targets';

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string|Htmlable
    {
        return 'Desplegament de '.$this->deployment()->action->nom;
    }

    public function getBreadcrumb(): string
    {
        return 'Seguiment';
    }

    public function getSubheading(): string|Htmlable|null
    {
        $d = $this->deployment()->refresh();
        $parts = [
            'Estat: <strong>'.e($d->estat->getLabel()).'</strong>',
            'alumnes bé: <strong>'.e($d->progressLabel()).'</strong>',
            'cada '.e($d->intervalLabel()),
            $d->fins_a ? 'fins a '.$d->fins_a->format('d/m/Y H:i') : 'sense límit',
            $d->proper_intent_a && ! $d->estat->isFinished() ? 'proper intent '.$d->proper_intent_a->format('d/m H:i') : null,
            'intents: '.$d->intents,
        ];
        $html = implode(' · ', array_filter($parts));
        if (DeploymentRunner::isQuietTime() && ! $d->estat->isFinished()) {
            $html .= '<br>De nit no es llancen intents (checks nocturns).';
        }
        if (filled($d->darrer_error)) {
            $html .= '<br><span style="color: var(--danger-600)">No s\'ha pogut llançar el darrer intent: '.e($d->darrer_error).'</span>';
        }

        return new HtmlString($html);
    }

    private function deployment(): Deployment
    {
        return $this->getOwnerRecord();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('intentarAra')
                ->label('Intentar ara')
                ->icon(Heroicon::OutlinedPlay)
                ->color('warning')
                ->visible(fn () => ! $this->deployment()->estat->isFinished())
                ->requiresConfirmation()
                ->modalDescription('Es llança ara l\'acció, amb la versió vigent, als alumnes que no estan bé ni en marxa. No cal esperar l\'interval.')
                ->action(function () {
                    app(DeploymentRunner::class)->tick($this->deployment(), force: true);
                    Notification::make()->success()->title('Intent a la cua')->send();
                }),
            Action::make('canviar')
                ->label('Interval i límit')
                ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                ->color('gray')
                ->visible(fn () => $this->deployment()->estat === DeploymentStatus::Running)
                ->fillForm(fn () => DeploymentFields::fill($this->deployment()))
                ->schema(DeploymentFields::fields())
                ->action(function (array $data) {
                    $minutes = DeploymentFields::minutes($data);
                    if ($minutes < 5) {
                        Notification::make()->danger()->title('L\'interval mínim és de 5 minuts')->send();

                        return;
                    }
                    $d = $this->deployment();
                    $d->update([
                        'cada_min' => $minutes,
                        'fins_a' => DeploymentFields::until($data),
                        'proper_intent_a' => $d->proper_intent_a ? min($d->proper_intent_a, now()->addMinutes($minutes)) : null,
                    ]);
                    Notification::make()->success()->title('Desplegament actualitzat')->send();
                }),
            Action::make('aturar')
                ->label('Aturar')
                ->icon(Heroicon::OutlinedStop)
                ->color('danger')
                ->visible(fn () => $this->deployment()->estat === DeploymentStatus::Running)
                ->requiresConfirmation()
                ->modalDescription('No es llançarà cap intent més. Els que ja són a la cua acaben igualment.')
                ->action(function () {
                    app(DeploymentRunner::class)->stop($this->deployment(), auth()->user());
                    Notification::make()->success()->title('Desplegament aturat')->send();
                }),
            Action::make('reprendre')
                ->label('Reprendre')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('success')
                ->visible(fn () => in_array($this->deployment()->estat, [DeploymentStatus::Stopped, DeploymentStatus::LimitReached], true))
                ->fillForm(['fins_a' => now()->addDays(7)->startOfMinute()])
                ->schema([
                    DateTimePicker::make('fins_a')->label('Fins a')->seconds(false)->helperText('Buit: sense límit.'),
                ])
                ->action(function (array $data) {
                    try {
                        app(DeploymentRunner::class)->resume($this->deployment(), DeploymentFields::until($data));
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()->title('Desplegament represo')->body('El proper intent es llança en un minut.')->send();
                }),
            Action::make('accio')
                ->label('Acció')
                ->icon(Heroicon::OutlinedCommandLine)
                ->color('gray')
                ->url(fn () => ActionResource::getUrl('runs', ['record' => $this->deployment()->accio_id])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['student', 'okVersion']))
            ->defaultSort(fn (Builder $query) => $query->orderBy(
                Student::select('num_taula')->whereColumn('alumnes.id', 'desplegament_objectius.alumne_id')->limit(1),
            ))
            ->poll('15s')
            ->columns([
                TextColumn::make('student.num_taula')
                    ->label('Taula')
                    ->formatStateUsing(fn ($state) => sprintf('%02d', $state)),
                TextColumn::make('student.usuari')
                    ->label('Alumne')
                    ->description(fn (DeploymentTarget $record) => $record->student?->nom_complet)
                    ->searchable(),
                TextColumn::make('estat')
                    ->badge()
                    ->sortable(),
                TextColumn::make('intents')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('missatge')
                    ->label('Darrer resultat')
                    ->wrap()
                    ->grow()
                    ->placeholder('—'),
                TextColumn::make('okVersion.versio')
                    ->label('Bé amb')
                    ->prefix('v')
                    ->placeholder('—'),
                TextColumn::make('be_des_de')
                    ->label('Bé des de')
                    ->dateTime('d/m H:i')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('estat')
                    ->options(TargetStatus::class)
                    ->multiple(),
            ])
            ->recordActions([
                Action::make('sortida')
                    ->label('Sortida')
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Sortida del darrer intent')
                    ->visible(fn (DeploymentTarget $record) => $record->darrer_lot_id !== null)
                    ->modalHeading(fn (DeploymentTarget $record) => 'Darrer intent de '.$record->student?->usuari)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tancar')
                    ->modalContent(fn (DeploymentTarget $record) => new HtmlString(self::outputHtml($record))),
                Action::make('excloure')
                    ->label('Excloure')
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Excloure (no compta per completar el desplegament)')
                    ->visible(fn (DeploymentTarget $record) => ! $this->deployment()->estat->isFinished() && ! in_array($record->estat, [TargetStatus::Excluded, TargetStatus::Done], true))
                    ->action(fn (DeploymentTarget $record) => $record->update(['estat' => TargetStatus::Excluded])),
                Action::make('incloure')
                    ->label('Incloure')
                    ->icon(Heroicon::OutlinedPlusCircle)
                    ->color('gray')
                    ->iconButton()
                    ->tooltip('Tornar-lo a incloure')
                    ->visible(fn (DeploymentTarget $record) => ! $this->deployment()->estat->isFinished() && $record->estat === TargetStatus::Excluded)
                    ->action(fn (DeploymentTarget $record) => $record->update(['estat' => TargetStatus::Pending])),
            ])
            ->toolbarActions([
                BulkAction::make('excloureMarcats')
                    ->label('Excloure')
                    ->icon(Heroicon::OutlinedMinusCircle)
                    ->color('gray')
                    ->visible(fn () => ! $this->deployment()->estat->isFinished())
                    ->action(fn (Collection $records) => $records
                        ->reject(fn (DeploymentTarget $t) => $t->estat === TargetStatus::Done)
                        ->each->update(['estat' => TargetStatus::Excluded]))
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    private static function outputHtml(DeploymentTarget $record): string
    {
        $runs = ActionRun::with('version')
            ->where('execucio_id', $record->darrer_lot_id)
            ->where('alumne_id', $record->alumne_id)
            ->get();
        if ($runs->isEmpty()) {
            return '<p>Encara no hi ha resultat: l\'intent és a la cua o en marxa.</p>';
        }

        return $runs->map(fn (ActionRun $run) => '<p><strong>'.e($run->estat->value).'</strong>'
            .($run->version ? ' · v'.$run->version->versio : '')
            .($run->rol_agent ? ' · '.e($run->rol_agent) : '')
            .($run->data_inici ? ' · '.$run->data_inici->format('d/m H:i') : '').'</p>'
            .'<pre style="white-space: pre-wrap; font-size: 0.8rem; max-height: 50vh; overflow: auto">'.e((string) $run->sortida).'</pre>')
            ->implode('');
    }
}
