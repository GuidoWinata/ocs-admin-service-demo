<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CheckCentralDatabase extends Command
{
    protected $signature = 'ocs:db:check';

    protected $description = 'Check the MySQL Central schema without modifying any database data';

    public function handle(): int
    {
        $required = [
            'users' => ['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'is_release_admin', 'created_at', 'updated_at'],
            'password_reset_tokens' => ['email', 'token', 'created_at'],
            'desktop_releases' => [
                'id', 'version', 'version_major', 'version_minor', 'version_patch', 'notes', 'directory',
                'signature', 'sha256', 'size', 'status', 'uploaded_by', 'published_by', 'published_at',
                'created_at', 'updated_at',
            ],
        ];

        if (config('session.driver') === 'database') {
            $required['sessions'] = ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity'];
        }

        if (config('cache.default') === 'database') {
            $required['cache'] = ['key', 'value', 'expiration'];
            $required['cache_locks'] = ['key', 'owner', 'expiration'];
        }

        if (config('queue.default') === 'database') {
            $required['jobs'] = ['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at'];
            $required['job_batches'] = ['id', 'name', 'total_jobs', 'pending_jobs', 'failed_jobs', 'failed_job_ids', 'options', 'cancelled_at', 'created_at', 'finished_at'];
            $required['failed_jobs'] = ['id', 'uuid', 'connection', 'queue', 'payload', 'exception', 'failed_at'];
        }

        try {
            $connection = DB::connection();

            if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $this->error('OCS Central requires a MySQL or MariaDB connection.');

                return self::FAILURE;
            }

            $connection->getPdo();
            $schema = $connection->getSchemaBuilder();
            $missing = [];

            foreach ($required as $table => $columns) {
                if (! $schema->hasTable($table)) {
                    $missing[] = $table;

                    continue;
                }

                $existing = $schema->getColumnListing($table);
                foreach (array_diff($columns, $existing) as $column) {
                    $missing[] = $table.'.'.$column;
                }
            }

            if ($missing !== []) {
                $this->error('Central schema is incomplete: '.implode(', ', $missing));
                $this->line('Review and apply database/sql-scripts in ascending order against the intended MySQL database. Existing schema differences require a reviewed ALTER script.');

                return self::FAILURE;
            }
        } catch (Throwable $error) {
            $this->error('Central database connection or schema check failed (code: '.$error->getCode().'). Check the database credentials and connection configuration.');

            return self::FAILURE;
        }

        $this->info('OCS Central MySQL schema check passed.');

        return self::SUCCESS;
    }
}
