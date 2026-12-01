<?php

namespace App\Filament\Resources\Students\Pages;

use App\Filament\Concerns\KeepsScopeFiltersCoherent;
use App\Filament\Resources\Students\StudentResource;
use App\Models\AcademicYear;
use App\Support\TeacherCopier;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListStudents extends ListRecords
{
    use KeepsScopeFiltersCoherent;

    protected static string $resource = StudentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importar')
                ->label('Importar llista')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->url(StudentResource::getUrl('import')),
            Action::make('copiarProfessors')
                ->label('Copiar professors')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->modalHeading('Copiar professors d\'un altre curs')
                ->modalDescription('Crea la fitxa dels professors i admins del curs d\'origen al curs de destí, amb el mateix rol i els mòduls que tenen el mateix codi. Qui ja té fitxa al curs de destí no es toca.')
                ->modalSubmitActionLabel('Copiar')
                ->schema([
                    Select::make('origen')->label('Del curs')->required()
                        ->options(fn () => AcademicYear::regular()->orderByDesc('data_inici')->pluck('nom', 'id')),
                    Select::make('desti')->label('Al curs')->required()->different('origen')
                        ->options(fn () => AcademicYear::regular()->orderByDesc('data_inici')->pluck('nom', 'id'))
                        ->default(fn () => AcademicYear::where('es_actual', true)->value('id')),
                ])
                ->action(function (array $data) {
                    $result = app(TeacherCopier::class)->copy((int) $data['origen'], (int) $data['desti']);
                    Notification::make()->success()
                        ->title($result['copiats'].' '.($result['copiats'] === 1 ? 'professor copiat' : 'professors copiats'))
                        ->body($result['ja_hi_eren'] ? "{$result['ja_hi_eren']} ja tenien fitxa al curs de destí." : null)
                        ->send();
                }),
            CreateAction::make()->label('Nova persona'),
        ];
    }
}
