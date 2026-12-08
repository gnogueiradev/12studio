<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;
use Throwable;

class VerifyDatabaseBackupCommand extends Command
{
    protected $signature = 'db:verify-backup';

    protected $description = 'Testa o restauro do backup SQLite mais recente numa cópia isolada';

    public function handle(): int
    {
        $backups = array_filter(glob(storage_path('backups/backup-*.sqlite')) ?: [], fn (string $file): bool => is_file($file) && ! is_link($file));
        rsort($backups);
        $source = $backups[0] ?? null;
        $context = ['backup' => $source === null ? null : basename($source)];
        Log::info('Teste de restauro SQLite iniciado.', $context);
        $copy = null;

        try {
            if ($source === null) {
                throw new RuntimeException('Não existe um backup SQLite para restaurar.');
            }

            // O teste abre uma cópia privada. O ficheiro ativo nunca é usado.
            $copy = tempnam(sys_get_temp_dir(), '12studio-restore-');
            if ($copy === false || ! copy($source, $copy)) {
                throw new RuntimeException('Não foi possível copiar o backup para o ambiente isolado.');
            }

            $this->checkRestoredCopy($copy);

            Log::info('Teste de restauro SQLite concluído.', $context);
            $this->info('Cópia restaurada e validada: '.$context['backup']);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Teste de restauro SQLite falhou.', $context + ['exception_type' => $exception::class, 'error' => $exception->getMessage()]);
            $this->error($exception instanceof RuntimeException ? $exception->getMessage() : 'O SQLite recusou o backup restaurado.');

            return self::FAILURE;
        } finally {
            if (is_string($copy) && is_file($copy)) {
                unlink($copy);
            }
        }
    }

    private function checkRestoredCopy(string $copy): void
    {
        $connection = new PDO('sqlite:'.$copy);
        $connection->exec('PRAGMA query_only = ON');
        $integrity = $connection->query('PRAGMA integrity_check');
        $foreignKeys = $connection->query('PRAGMA foreign_key_check');
        if ($integrity === false || $integrity->fetchColumn() !== 'ok'
            || $foreignKeys === false || $foreignKeys->fetch() !== false) {
            throw new RuntimeException('O backup falhou a verificação de integridade.');
        }

        foreach (['migrations', 'users', 'orders'] as $table) {
            $connection->query("SELECT 1 FROM {$table} LIMIT 1");
        }
    }
}
