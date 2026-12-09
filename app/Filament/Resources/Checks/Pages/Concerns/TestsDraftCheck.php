<?php

namespace App\Filament\Resources\Checks\Pages\Concerns;

use App\Enums\Executor;
use App\Filament\Actions\LaunchCheck;
use App\Filament\Actions\LibraryTest;
use App\Filament\Concerns\QueuesEditorTests;
use App\Filament\Resources\Checks\Schemas\CheckForm;
use App\Jobs\RunEditorTest;
use App\Models\Check;
use App\Models\CheckVersion;
use App\Runner\CheckRunner;
use App\Runner\CodeValidator;
use App\Runner\HostsRewriter;
use App\Support\Library;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;

/**
 * Proves de l'esborrany a l'editor de checks: executar el codi del formulari sense desar-lo
 * per als alumnes triats. Van per la cua com totes les proves de l'editor (QueuesEditorTests)
 * i no compten per als alumnes.
 */
trait TestsDraftCheck
{
    use QueuesEditorTests;

    /** El check tal com és al formulari (pot no estar desat), si ja té tasca i executor. */
    abstract protected function draftCheck(): ?Check;

    protected function draftVersion(): CheckVersion
    {
        return new CheckVersion(CheckForm::versionData($this->form->getRawState()));
    }

    /** L'executor és part de la versió: provar-la amb un executor no val per a un altre. */
    protected function draftHash(): string
    {
        return md5(json_encode([...CheckForm::versionData($this->form->getRawState()), 'executor' => $this->draftExecutor()?->value]));
    }

    protected function draftExecutor(): ?Executor
    {
        $executor = $this->form->getRawState()['executor'] ?? null;

        return $executor instanceof Executor ? $executor : Executor::tryFrom((string) $executor);
    }

    protected function requireValidCode(): void
    {
        $check = $this->draftCheck();
        if ($check === null) {
            return;
        }

        try {
            app(CodeValidator::class)->validate($check->module, $check->executor, $this->draftVersion()->codi);
            // Un check corre sol (de nit): ha de dir on va.
            if (HostsRewriter::choosesAtLaunch($check->executor, $this->draftVersion()->codi)) {
                throw new InvalidArgumentException('"'.HostsRewriter::CHOOSE.'" només és per a accions: un check ha de dir els equips on va');
            }
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->danger()
                ->title('El codi no es pot desar')
                ->body($e->getMessage())
                ->persistent()
                ->send();
            $this->halt();
        }
    }

    protected function testAction(): Action
    {
        return Action::make('provar')
            ->label('Provar')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('info')
            ->disabled(fn () => $this->draftCheck() === null)
            // Abans de triar alumnes: si el formulari té errors, no s'obre la finestra.
            ->beforeFormFilled(fn () => $this->validateDraft())
            ->modalHeading('Provar l\'esborrany')
            ->modalDescription(fn () => 'Es prova el codi del formulari, sense desar, per als alumnes triats. El resultat només es mostra en aquesta pàgina i no compta per als alumnes.'
                .($this->draftCheck()?->executor === Executor::Agent ? ' Amb l\'agent, la prova la recull la instància activa de l\'alumne (en pocs segons).' : ''))
            ->modalSubmitActionLabel('Provar')
            ->modalWidth('4xl')
            ->schema(function () {
                $check = $this->draftCheck();
                if ($check->module?->isLibrary()) {
                    return LibraryTest::schema($check->executor);
                }

                return [LaunchCheck::studentPicker(LaunchCheck::students($check), $check)->required()];
            })
            ->fillForm(fn () => $this->draftCheck()?->module?->isLibrary() ? LibraryTest::fill() : [])
            ->action(function (array $data, Action $action) {
                $check = $this->draftCheck();
                $version = $this->draftVersion();
                // A la biblioteca es prova amb els alumnes i els equips d'un mòdul real, i amb els
                // equips triats en lloc dels del codi.
                $context = null;
                if ($check->module?->isLibrary()) {
                    $context = LibraryTest::contextModule($data);
                    $check = Library::inContext($check, $context);
                    $version = new CheckVersion([...$version->only(CheckForm::VERSION_FIELDS), 'codi' => LibraryTest::code($check->executor, $version->codi ?? '', $data)]);
                }

                try {
                    app(CheckRunner::class)->prepare($check, $version);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                    $action->halt();
                }

                $this->testedHash = $this->draftHash();
                $this->queueTests('Prova de l\'esborrany', $data['alumnes'], fn (string $key, string $title, int $studentId) => new RunEditorTest(
                    $key,
                    $title,
                    $studentId,
                    version: $version->only(CheckForm::VERSION_FIELDS),
                    check: ['id' => $check->id, 'tasca_id' => $check->tasca_id, 'nom' => $check->nom, 'executor' => $check->executor->value],
                    contextModuleId: $context?->id,
                ));
            });
    }
}
