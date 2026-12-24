<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpDeviceSyncService;
use Illuminate\Console\Command;

class SyncErpDevicesCommand extends Command
{
    protected $signature = 'erp:sync-devices {--force : ERP xatosidan keyingi kutishni kutmasdan yuborish}';

    protected $description = 'Qurilmalarni ERP’da ro‘yxatga oladi yoki yangilaydi (docs/erp-attendance.md)';

    public function handle(ErpDeviceSyncService $service): int
    {
        if (! $service->isEnabled()) {
            $this->line('ERP qurilmalari o‘chiq: ERP_ATT_ENABLED, ERP_ATT_URL, ERP_ATT_KEY, ERP_ATT_DEPARTMENT_ID va ERP_SYNC_DEVICES ni tekshiring.');

            return self::SUCCESS;
        }

        $result = $service->sync((bool) $this->option('force'));

        if ($result['waiting']) {
            $this->line('ERP qurilmalari: oldingi xatodan keyin kutilmoqda (--force bilan hozir yuborish mumkin).');

            return self::SUCCESS;
        }

        if ($result['sent'] + $result['failed'] > 0) {
            $this->info(sprintf('ERP qurilmalari: %d ta yuborildi, %d ta xato.', $result['sent'], $result['failed']));
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
