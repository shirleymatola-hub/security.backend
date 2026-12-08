<?php

namespace App\Console\Commands;

use App\Services\IncidentAttachmentMigrationService;
use Illuminate\Console\Command;
use RuntimeException;

class IncidentAttachmentsMigrateCommand extends Command
{
    protected $signature = 'incident-attachments:migrate
        {--execute : Executa a migração; sem esta opção apenas simula}
        {--rollback= : Identificador do manifesto a reverter}
        {--quarantine= : Identificador do manifesto para bloquear o acesso público}
        {--json : Apresenta o resultado em JSON}';

    protected $description = 'Migra anexos históricos do disco público para o armazenamento privado.';

    public function handle(IncidentAttachmentMigrationService $migration): int
    {
        try {
            $rollback = $this->option('rollback');
            $quarantine = $this->option('quarantine');

            if ($rollback !== null && $quarantine !== null) {
                throw new RuntimeException('Use apenas --rollback ou --quarantine por execução.');
            }

            if ($rollback !== null) {
                $result = $migration->rollback((string) $rollback, ! $this->option('execute'));
            } elseif ($quarantine !== null) {
                $result = $migration->quarantine((string) $quarantine, ! $this->option('execute'));
            } else {
                $result = $this->option('execute')
                    ? $migration->execute()
                    : $migration->simulate();
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info($result['dry_run'] ? 'Simulação concluída.' : 'Operação concluída.');
            $this->line('Total: ' . $result['total']);

            foreach ($result['counts'] as $status => $count) {
                $this->line($status . ': ' . $count);
            }

            if (! empty($result['run_id'])) {
                $this->line('Manifesto: ' . $result['run_id']);
            }
        }

        return $result['status'] === 'completed_with_issues' ? self::FAILURE : self::SUCCESS;
    }
}
