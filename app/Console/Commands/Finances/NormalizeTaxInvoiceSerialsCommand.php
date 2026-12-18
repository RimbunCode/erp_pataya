<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\TaxInvoice\TaxInvoiceSerialNormalizer;
use Illuminate\Console\Command;

/**
 * Perintah satu kali: merapikan nomor Faktur Pajak lama (titik, strip, spasi) menjadi angka saja. Bawaan hanya melaporkan
 * (dry run); `--force` menulis. Baris yang akan bentrok dengan nomor lain dilewati dan dilaporkan.
 */
class NormalizeTaxInvoiceSerialsCommand extends Command {
    protected $signature   = 'finance:normalize-tax-invoice-serials {--dry-run : Hanya laporan (bawaan bila tanpa --force)} {--force : Tulis perubahan}';
    protected $description = 'Rapikan nomor Faktur Pajak lama bertitik/strip/spasi menjadi angka saja (satu kali, idempoten; bawaan hanya laporan)';

    public function handle(TaxInvoiceSerialNormalizer $normalizer): int {
        $report = $normalizer->analyze();

        $this->info('Nomor yang akan dirapikan: ' . \count($report['changes']));
        $this->info('Nomor yang dilewati karena bentrok: ' . \count($report['conflicts']));
        $this->info('Nomor tanpa angka (dilewati): ' . \count($report['empty']));

        foreach ($report['conflicts'] as $conflict) {
            $this->warn("  bentrok [{$conflict['table']} #{$conflict['id']}] \"{$conflict['from']}\" -> \"{$conflict['to']}\" ({$conflict['reason']})");
        }
        foreach ($report['empty'] as $row) {
            $this->warn("  tanpa angka [{$row['table']} #{$row['id']}] \"{$row['from']}\"");
        }

        if (! $this->option('force') || $this->option('dry-run')) {
            $this->newLine();
            $this->info('Mode laporan: tidak ada yang ditulis. Jalankan dengan --force untuk menulis.');

            return self::SUCCESS;
        }

        $this->info('Ditulis: ' . $normalizer->apply($report['changes']));

        return self::SUCCESS;
    }
}
