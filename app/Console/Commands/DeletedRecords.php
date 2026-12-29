<?php

namespace App\Console\Commands;

use App\Models\DeletedRecord;
use App\Services\RecycleBinService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * For the developer, when a client asks for a deleted entry:
 *   php artisan deleted            the latest deletes
 *   php artisan deleted 15         brings back delete number 15
 */
class DeletedRecords extends Command
{
    protected $signature = 'deleted {id? : Number from the list, to restore it}';

    protected $description = 'List deleted entries and restore one';

    public function handle(RecycleBinService $bin): int
    {
        if ($id = $this->argument('id')) {
            $record = DeletedRecord::find($id);
            if (! $record) {
                $this->error('No delete with this number.');

                return self::FAILURE;
            }
            try {
                $bin->restore($record->batch);
            } catch (ValidationException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
            $this->info('Restored.');

            return self::SUCCESS;
        }

        // One line per delete: the last row of a batch is the entry that was clicked
        $rows = DeletedRecord::whereNull('restored_at')->orderByDesc('id')->limit(500)->get()
            ->unique('batch')
            ->take(30)
            ->map(fn ($r) => [
                $r->id,
                $r->created_at->timezone('Asia/Karachi')->format('d M H:i'),
                class_basename($r->model),
                $r->data['name'] ?? $r->data['title'] ?? $r->data['party_name'] ?? '-',
                $r->data['amount'] ?? $r->data['total_amount'] ?? $r->data['initial_amount'] ?? '-',
                isset(RecycleBinService::RESTORABLE[$r->model]) ? 'yes' : 'no',
            ]);

        $this->table(['No', 'Deleted', 'Type', 'Name', 'Amount', 'Can restore'], $rows);

        return self::SUCCESS;
    }
}
