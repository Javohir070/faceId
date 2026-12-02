<?php

namespace App\Console\Commands;

use App\Services\Hikvision\DeviceRemovalService;
use Illuminate\Console\Command;

class ProcessDeviceRemovalsCommand extends Command
{
    protected $signature = 'devices:process-removals';

    protected $description = 'Tizimdan o‘chirilgan, lekin hali terminaldan olinmagan xodimlarni terminallardan olib tashlaydi';

    public function handle(DeviceRemovalService $removals): int
    {
        $result = $removals->processDue();

        if ($result['removed'] + $result['failed'] > 0) {
            $this->info(sprintf(
                'Terminallardan olib tashlash: %d ta bajarildi, %d ta xato.',
                $result['removed'],
                $result['failed'],
            ));
        }

        return self::SUCCESS;
    }
}
