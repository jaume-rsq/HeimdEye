<?php

namespace App\Filament\Resources\Students;

use App\Filament\Resources\Students\Pages\CreateStudent;
use App\Filament\Resources\Students\Pages\EditStudent;
use App\Filament\Resources\Students\Pages\ImportStudents;
use App\Filament\Resources\Students\Pages\ListStudents;
use App\Filament\Resources\Students\Schemas\StudentForm;
use App\Filament\Resources\Students\Tables\StudentsTable;
use App\Models\Student;
use App\Support\Library;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class StudentResource extends Resource
{
    protected static ?string $model = Student::class;

    protected static ?string $slug = 'alumnes';

    protected static ?string $modelLabel = 'persona';

    protected static ?string $pluralModelLabel = 'persones';

    protected static ?string $recordTitleAttribute = 'nom_complet';

    protected static string|UnitEnum|null $navigationGroup = 'Inventari';

    protected static ?string $navigationLabel = 'Persones';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    /**
     * Les persones del curs Biblioteca (equips dels mòduls d'aula) només les veuen i gestionen els admins
     * globals i els admins d'aquest curs.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return Library::canManagePeople(auth()->user())
            ? $query
            : $query->whereHas('academicYear', fn (Builder $q) => $q->where('es_biblioteca', false));
    }

    public static function form(Schema $schema): Schema
    {
        return StudentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return StudentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStudents::route('/'),
            'create' => CreateStudent::route('/nou'),
            'import' => ImportStudents::route('/importar'),
            'edit' => EditStudent::route('/{record}/fitxa'),
        ];
    }
}
