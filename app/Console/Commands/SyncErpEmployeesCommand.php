<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpEmployeeSyncService;
use Illuminate\Console\Command;

class SyncErpEmployeesCommand extends Command
{
    protected $signature = 'erp:sync-employees {--force : Oraliq va xatodan keyingi kutishni kutmasdan hozir sinxronlash}';

    protected $description = 'ERP’dagi xodimlar ro‘yxatini employees jadvaliga ko‘chiradi (docs/erp-attendance.md)';

    public function handle(ErpEmployeeSyncService $service): int
    {
        $result = $service->sync((bool) $this->option('force'));

        return match ($result['status']) {
            'disabled' => $this->done('ERP xodimlari o‘chiq: ERP_ATT_ENABLED, ERP_ATT_URL, ERP_ATT_KEY va ERP_SYNC_EMPLOYEES ni tekshiring.'),
            'waiting' => $this->done('ERP xodimlari: oldingi xatodan keyin kutilmoqda (--force bilan hozir sinxronlash mumkin).'),
            'not_due' => self::SUCCESS,
            'failed' => $this->failed(),
            default => $this->report($result),
        };
    }

    private function done(string $message): int
    {
        $this->line($message);

        return self::SUCCESS;
    }

    private function failed(): int
    {
        $this->error('ERP xodimlari: ro‘yxat olinmadi, keyinroq qayta uriniladi (laravel.log).');

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function report(array $result): int
    {
        $this->info(sprintf(
            'ERP xodimlari: %d yangi, %d yangilandi, %d o‘zgarmadi, %d qaytdi, %d deaktiv; PINFL’siz %d, yaratilmadi %d; terminaldan olindi %d, olinmadi %d.',
            $result['created'],
            $result['updated'],
            $result['unchanged'],
            $result['reactivated'],
            $result['deactivated'],
            $result['skipped_no_pinfl'],
            $result['skipped_no_defaults'],
            $result['removed_from_devices'],
            $result['removal_failed'],
        ));

        return self::SUCCESS;
    }
}
