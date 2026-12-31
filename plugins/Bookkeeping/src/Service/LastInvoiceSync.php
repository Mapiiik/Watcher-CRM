<?php
declare(strict_types=1);

namespace Bookkeeping\Service;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Throwable;

/**
 * Class LastInvoiceSync
 *
 * When the invoices were last synchronized from the accounting system. The next synchronization
 * asks for what has changed since.
 */
class LastInvoiceSync
{
    /**
     * When the last successful synchronization started, null where none is known.
     *
     * @return \Cake\I18n\DateTime|null
     */
    public function load(): ?DateTime
    {
        $file = $this->file();

        if (!file_exists($file)) {
            return null;
        }

        $value = file_get_contents($file);
        if ($value === false) {
            Log::error(__d(
                'bookkeeping',
                'Error reading last synchronization time from file: {0}',
                [$file],
            ));

            return null;
        }

        try {
            return DateTime::createFromFormat('Y-m-d H:i:s', trim($value));
        } catch (Throwable $e) {
            Log::error(__d(
                'bookkeeping',
                'Error parsing last synchronization time from file: {0}',
                [$e->getMessage()],
            ));

            return null;
        }
    }

    /**
     * Keep when a successful synchronization started.
     *
     * @param \Cake\I18n\DateTime $dateTime When it started.
     * @return void
     */
    public function save(DateTime $dateTime): void
    {
        $file = $this->file();

        $result = file_put_contents($file, $dateTime->format('Y-m-d H:i:s'));
        if ($result === false) {
            Log::error(__d(
                'bookkeeping',
                'Error saving last synchronization time to file: {0}',
                [$file],
            ));
        }
    }

    /**
     * @return string
     */
    private function file(): string
    {
        return Configure::read('Data.root') . DS . 'invoices' . DS . 'last_sync.txt';
    }
}
