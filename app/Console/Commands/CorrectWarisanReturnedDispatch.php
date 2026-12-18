<?php

namespace App\Console\Commands;

use App\Application\QcOutbound\StockOut\UseCases\CorrectWarisanReturnedDispatchUseCase;
use Illuminate\Console\Command;
use Throwable;

class CorrectWarisanReturnedDispatch extends Command
{
    protected $signature = 'inventory:correct-warisan-returned-dispatch
        {--performed-by= : Active staff or admin user ID}
        {--expected-database= : Independently verified database name}
        {--expected-server= : Independently verified MySQL server hostname}
        {--apply : Commit the correction after interactive confirmation}';

    protected $description = 'Validate or correct the returned Warisan dispatch; dry-run by default';

    public function handle(CorrectWarisanReturnedDispatchUseCase $correction): int
    {
        $performer = (int) $this->option('performed-by');
        $database = trim((string) $this->option('expected-database'));
        $server = trim((string) $this->option('expected-server'));
        $apply = (bool) $this->option('apply');
        if ($performer < 1 || $database === '' || $server === '') {
            $this->error('An audit user and independently verified database and server are required.');
            return self::FAILURE;
        }
        if ($apply && (! $this->input->isInteractive() || ! $this->confirm('Commit the Warisan Stock Out 361 correction on the specified database?', false))) {
            $this->error('An interactive confirmation is required to apply the correction.');
            return self::FAILURE;
        }

        try {
            $correction->executeProduction($performer, $database, $server, $apply);
            $this->info($apply ? 'Correction committed.' : 'Dry run passed and was rolled back.');
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Correction failed: '.$exception->getMessage());
            return self::FAILURE;
        }
    }
}
