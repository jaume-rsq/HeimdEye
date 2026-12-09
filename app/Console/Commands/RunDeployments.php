<?php

namespace App\Console\Commands;

use App\Models\Deployment;
use App\Runner\DeploymentRunner;
use Illuminate\Console\Command;
use Throwable;

/**
 * Fa avançar els desplegaments en curs: recull el resultat dels intents, tanca els que han acabat
 * i torna a llançar l'acció als alumnes que encara no estan bé quan toca. Es programa cada minut
 * (routes/console.php).
 */
class RunDeployments extends Command
{
    protected $signature = 'heimdeye:deployments';

    protected $description = 'Fa avançar els desplegaments d\'accions en curs';

    public function handle(DeploymentRunner $runner): int
    {
        $deployments = Deployment::running()->get();
        foreach ($deployments as $deployment) {
            try {
                $runner->tick($deployment);
            } catch (Throwable $e) {
                report($e); // un desplegament amb un problema no atura els altres
            }
        }
        $this->line("Desplegaments en curs: {$deployments->count()}.");

        return self::SUCCESS;
    }
}
