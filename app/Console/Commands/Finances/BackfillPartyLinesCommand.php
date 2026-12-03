<?php

namespace App\Console\Commands\Finances;

use App\Services\Finances\Settlement\PartyLineBackfillLog;
use App\Services\Finances\Settlement\PartyLineBackfillService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Backfill pihak (`partyable_*`) pada baris GL akun kontrol yang dibuat sebelum Finance Fase 4 (Task 5.3, keputusan
 * pemilik produk 2 Desember 2026, K4 dan K8; 3 Desember 2026). Pihak diambil dari dokumen sumber (Sales Invoice, Purchase
 * Invoice, Payment Entry); `debit`/`credit` tidak pernah diubah. Rincian kriteria ada pada `PartyLineBackfillService`.
 *
 * Aman dijalankan ulang (hanya baris yang kedua kolom pihaknya kosong) dan dapat dilanjutkan. Gunakan `--dry-run` lebih
 * dulu dan tinjau akun dokumen yang dikeluarkan, Payment Entry yang pihaknya tidak cocok, baris berpihak setengah, dan
 * baris "tak teratribusi" (tidak diisi, tetap masuk saldo "tanpa pihak" pada `PartyLedgerService`). Jalan nyata menulis
 * daftar baris yang diubah ke berkas log (`PartyLineBackfillLog`); simpan berkas itu sampai hasilnya diterima.
 */
class BackfillPartyLinesCommand extends Command {
    private const MAX_CHUNK = 10_000;
    private const MAX_LIMIT = 10_000_000;

    protected $signature = 'finance:backfill-party-lines
        {--dry-run : Hitung dan laporkan saja tanpa menulis apa pun}
        {--chunk=1000 : Jumlah baris general_ledgers yang dibaca per putaran, 1-10000 (satu transaksi per putaran)}
        {--limit= : Batas jumlah baris yang diisi (atau yang akan diisi pada --dry-run), 1-10000000}';
    protected $description = 'Mengisi pihak (partyable_*) pada baris general_ledgers akun kontrol dari dokumen sumbernya (idempoten)';

    public function handle(PartyLineBackfillService $service, PartyLineBackfillLog $log): int {
        $chunk       = $this->positiveInteger($this->option('chunk'), self::MAX_CHUNK);
        $limitOption = $this->option('limit');
        $hasLimit    = $limitOption !== null && $limitOption !== '';
        $limit       = $hasLimit ? $this->positiveInteger($limitOption, self::MAX_LIMIT) : null;

        if ($chunk === null || ($hasLimit && $limit === null)) {
            $this->error(\sprintf('--chunk harus berupa bilangan bulat 1-%d dan --limit bilangan bulat 1-%d.', self::MAX_CHUNK, self::MAX_LIMIT));

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('Mode --dry-run: tidak ada data yang ditulis.');
        }

        try {
            $report = $service->run($dryRun, $chunk, $limit, $log);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            if ($log->hasEntries()) {
                $this->warn("Sebagian baris mungkin sudah diubah; daftarnya: {$log->path()}");
            }

            return self::FAILURE;
        }

        $this->render($report);

        return self::SUCCESS;
    }

    /** Hanya digit, 1 sampai `$max`; selain itu null. */
    private function positiveInteger(mixed $value, int $max): ?int {
        $value = (string) $value;
        if (! ctype_digit($value)) {
            return null;
        }

        $number = (int) $value;

        return $number >= 1 && $number <= $max ? $number : null;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function render(array $report): void {
        $verb = $report['dry_run'] ? 'akan diisi' : 'diisi';

        $this->newLine();
        $this->info('Ringkasan backfill pihak');
        $this->table(['Item', 'Jumlah'], [
            ['Akun kontrol', $report['control_accounts']],
            ['Baris diperiksa (belum berpihak, bersumber invoice/pembayaran)', $report['examined']],
            ["Baris {$verb}", $report['filled']],
            ['  di antaranya soft-deleted', $report['soft_deleted_filled']],
            ['Dilewati: sudah berpihak (tidak ditimpa)', $report['skipped']['already_assigned']],
            ['Dilewati: keburu diisi proses lain', $report['skipped']['concurrent']],
            ['Berpihak setengah (satu kolom pihak kosong; tidak diisi)', $report['inconsistent_party']],
            ['Tak teratribusi: dokumen sumber tidak ditemukan', $report['unattributed']['document_missing']],
            ['Tak teratribusi: dokumen tanpa pelanggan/pemasok/pihak', $report['unattributed']['party_missing']],
            ['Tak teratribusi: dokumen tanpa akun pihak', $report['unattributed']['account_missing']],
            ['Tak teratribusi: sumber lain (mis. Journal Voucher manual)', $report['unattributed']['other_source']],
            ['Tak teratribusi (total)', $report['unattributed_total']],
        ]);

        $this->renderExcludedAccounts($report['excluded_document_accounts']);
        $this->renderMismatchedPayments($report['mismatched_payment_entries']);

        if ($report['limit_reached']) {
            $this->warn('Batas --limit tercapai; jalankan ulang untuk melanjutkan (jumlah tak teratribusi belum lengkap).');
        }

        if ($report['unattributed_total'] > 0 || $report['inconsistent_party'] > 0) {
            $this->warn('Baris tak teratribusi dan berpihak setengah tidak diisi dan tetap masuk saldo "tanpa pihak"; tinjau bersama akuntan.');
        }

        if ($report['control_accounts'] === 0) {
            $this->line('Tidak ada akun kontrol (belum ada Posting Profile atau dokumen); tidak ada yang diproses.');
        } elseif (! $report['dry_run']) {
            $this->info('Kolom debit/credit tidak diubah; hanya partyable_type, partyable_id, dan updated_at.');
            $this->line($report['log_path'] === null
                ? 'Tidak ada baris yang diubah; berkas log tidak dibuat.'
                : "Daftar baris yang diubah: {$report['log_path']}");
        }
    }

    /**
     * @param  list<array{account_id: string, account_number: string|null, account_name: string|null, account_type: string|null, sources: list<string>}>  $accounts
     */
    private function renderExcludedAccounts(array $accounts): void {
        if ($accounts === []) {
            return;
        }

        $this->warn('Akun pada dokumen yang BUKAN akun kontrol (jenisnya bukan receivable/payable): ' . \count($accounts));
        foreach ($accounts as $account) {
            $this->line(\sprintf(
                '  %s %s (%s) | account_type: %s | asal: %s',
                $account['account_number'] ?? '-',
                $account['account_name'] ?? '(akun tidak ditemukan)',
                $account['account_id'],
                $account['account_type'] ?? '(kosong)',
                implode(', ', $account['sources']),
            ));
        }
    }

    /**
     * @param  list<string>  $ids
     */
    private function renderMismatchedPayments(array $ids): void {
        if ($ids === []) {
            return;
        }

        $this->warn('Payment Entry yang pihaknya tidak cocok dengan pemilik invoice: ' . \count($ids) . ' (backfill tetap memakai pihak pada Payment Entry)');
        foreach ($ids as $id) {
            $this->line("  {$id}");
        }
    }
}
