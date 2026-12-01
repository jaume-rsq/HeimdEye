<?php

namespace App\Runner;

use App\Enums\CheckStatus;
use App\Models\Check;
use App\Models\CheckRun;
use App\Models\CheckStudent;
use App\Models\CheckVersion;
use App\Models\RunBatch;
use App\Models\Student;
use App\Runner\Incidents\IncidentTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Desa una execució al log (amb la versió que s'ha executat) i actualitza l'estat del check per a
 * l'alumne (i les incidències que en depenen). Una execució omesa, o d'un check de la biblioteca,
 * només queda al log: l'estat, les dates i els punts no canvien.
 */
class ResultRecorder
{
    public function record(RunBatch $batch, Check $check, Student $student, CheckResult $result, ?CheckVersion $version = null): CheckRun
    {
        $run = DB::transaction(function () use ($batch, $check, $student, $result, $version) {
            $now = now();

            $run = CheckRun::create([
                'execucio_id' => $batch->id,
                'check_id' => $check->id,
                'versio_check_id' => ($version ?? $check->currentVersion)?->id,
                'alumne_id' => $student->id,
                'estat' => $result->status,
                'missatge' => $result->message === null ? null : Str::limit($result->message, 250), // la columna és de 255
                'sortida' => $result->output,
                'codi_sortida' => $result->exitCode,
                'durada_ms' => $result->durationMs,
                'data_execucio' => $now,
            ]);

            // Un check de la biblioteca només informa: ni estat de l'alumne, ni punts, ni dates.
            if ($result->status === CheckStatus::Skipped || $check->module?->isLibrary()) {
                return $run;
            }

            $state = CheckStudent::firstOrNew(['check_id' => $check->id, 'alumne_id' => $student->id]);
            $state->estat_actual = $result->status;
            $state->data_darrera_execucio = $now;
            if ($result->status === CheckStatus::Pass) {
                $state->data_ultim_assoliment = $now;
                $state->data_primer_assoliment ??= $now; // no es torna a tocar mai
            }
            $state->save();

            return $run;
        });

        // Les incidències de l'alumne que es resolen amb aquest check.
        app(IncidentTracker::class)->checkRecorded($run);

        return $run;
    }
}
