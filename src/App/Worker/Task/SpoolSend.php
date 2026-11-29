<?php

declare(strict_types=1);

/**
 * User: morontt
 * Date: 29.10.2026
 * Time: 06:27
 */

namespace App\Worker\Task;

use App\Service\Mailer;
use App\Worker\BaseExecutor;
use App\Worker\Reference;
use Psr\Log\LoggerInterface;

class SpoolSend extends BaseExecutor
{
    public function __construct(
        private Mailer $mailer,
        LoggerInterface $logger,
    ) {
        parent::__construct($logger);
    }

    public function getTaskName(): string
    {
        return Reference::TASK_SPOOL_SEND;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handle(array $data): void
    {
        if (empty($data['file'])) {
            $this->warning('Empty file', ['file' => $data['file']]);

            return;
        }

        $file = $data['file'];
        if ($this->mailer->spoolSendFile($file)) {
            $this->info('Email successfully sent', ['file' => $file]);
        } else {
            $this->error('Email not sent', ['file' => $file]);
        }
    }
}
