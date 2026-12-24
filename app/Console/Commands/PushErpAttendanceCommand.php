<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Services\Erp\ErpAttendancePushService;
use App\Services\Erp\ErpClient;
use Illuminate\Console\Command;

class PushErpAttendanceCommand extends Command
{
    protected $signature = 'erp:push-attendance {--force : ERP xatosidan keyingi kutishni kutmasdan yuborish}';

    protected $description = 'Yuz bilan o‘tishlarni ERP davomat API’siga yuboradi (docs/erp-attendance.md)';

    public function handle(ErpAttendancePushService $service, ErpClient $client): int
    {
        if (! $service->isEnabled()) {
            $this->line('ERP’ga yuborish o‘chiq: ERP_ATT_ENABLED, ERP_ATT_URL, ERP_ATT_KEY va ERP_ATT_DEPARTMENT_ID ni tekshiring.');

            return self::SUCCESS;
        }

        $department = Department::query()->find($client->attendanceDepartmentId());

        if ($department === null) {
            $this->error("ERP davomat: ERP_ATT_DEPARTMENT_ID={$client->attendanceDepartmentId()} bo‘limi topilmadi.");

            return self::FAILURE;
        }

        $result = $service->push((bool) $this->option('force'));

        if ($result['waiting']) {
            $this->line('ERP davomat: oldingi xatodan keyin kutilmoqda (--force bilan hozir yuborish mumkin).');

            return self::SUCCESS;
        }

        if ($result['requests'] === 0) {
            $this->line("ERP davomat: “{$department->name}” bo‘limida yuboriladigan o‘tish yo‘q.");
        } else {
            $this->info(sprintf(
                'ERP davomat (“%s”): %d ta so‘rov, %d ta qabul qilindi, %d ta takror, %d ta rad etildi, %d ta so‘rov xato.',
                $department->name,
                $result['requests'],
                $result['accepted'],
                $result['duplicate'],
                $result['rejected'],
                $result['failed'],
            ));
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
