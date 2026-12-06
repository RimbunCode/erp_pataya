<?php

namespace App\Console\Commands\Finances;

use App\Enums\AccountRole;
use App\Enums\PostingDocumentType;
use App\Models\Finances\PostingProfile;
use App\Services\Finances\Posting\PostingProfileInitializer;
use App\Services\Finances\Posting\PostingRoleRequirements;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Membangkitkan Posting Profile awal dari COA saat ini (Finance Fase 2, Requirement 2.5). Tidak menebak bila lebih
 * dari satu akun cocok untuk sebuah peran: peran itu dilaporkan sebagai ambigu dan dibiarkan kosong untuk dipilih
 * akuntan. Idempoten. `--report` hanya melaporkan (tidak menulis apa pun), dipakai untuk audit COA data staging
 * (Task 1.3), dan menambahkan USULAN aturan akun bersyarat awal (barang non-stok, retur, kategori; Task 12.5,
 * Requirement 12.7) untuk dibaca akuntan; usulan tidak pernah dibuat menjadi aturan oleh perintah ini.
 */
class InitPostingProfileCommand extends Command {
    protected $signature = 'finance:init-posting-profile
        {--report : Hanya laporan, tidak menulis profil}
        {--effective-from= : Tanggal berlaku awal profil (Y-m-d); default awal tahun fiskal tertua, atau 1 Januari tahun ini}';
    protected $description = 'Bangkitkan Posting Profile awal (draft) dari COA saat ini dan laporkan peran yang tak ter-resolve atau ambigu';

    public function handle(PostingProfileInitializer $initializer): int {
        $report = $initializer->analyze();

        $this->renderReport($report);

        if ($this->option('report')) {
            $this->renderProposals($initializer->proposeRules($report));
            $this->newLine();
            $this->info('Mode laporan: tidak ada yang ditulis.');

            return self::SUCCESS;
        }

        try {
            $result = $initializer->apply($report, $this->option('effective-from') ?: null);
        } catch (Throwable $e) {
            $this->error("Gagal membangkitkan profil: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->newLine();
        $this->renderResult($result);

        return self::SUCCESS;
    }

    /**
     * @param  array{resolved: array<string, array{id: string, label: string}>, ambiguous: array<string, list<string>>, missing: array<string, string>, master: list<string>, tax: array{accounts: list<string>, unmapped_roles: list<string>}, settlement: array{unmapped_roles: list<string>}, closing: array{unmapped_roles: list<string>, equity_candidates: list<string>}}  $report
     */
    private function renderReport(array $report): void {
        $this->info('Peran ter-resolve (tepat satu akun cocok): ' . \count($report['resolved']));
        if ($report['resolved'] !== []) {
            $this->table(['Peran', 'Akun'], array_map(
                static fn (string $role, array $row): array => [$role, OutputFormatter::escape($row['label'])],
                array_keys($report['resolved']),
                $report['resolved'],
            ));
        }

        $this->newLine();
        $this->warn('Peran ambigu (lebih dari satu akun cocok; tidak ditebak, pilih manual): ' . \count($report['ambiguous']));
        if ($report['ambiguous'] !== []) {
            $this->table(['Peran', 'Kandidat'], array_map(
                static fn (string $role, array $labels): array => [$role, implode("\n", array_map(OutputFormatter::escape(...), $labels))],
                array_keys($report['ambiguous']),
                $report['ambiguous'],
            ));
        }

        $this->newLine();
        $this->warn('Peran tanpa akun pada COA: ' . \count($report['missing']));
        if ($report['missing'] !== []) {
            $this->table(['Peran', 'Pasangan root_type/account_type'], array_map(
                static fn (string $role, string $pair): array => [$role, OutputFormatter::escape($pair)],
                array_keys($report['missing']),
                $report['missing'],
            ));
        }

        $this->newLine();
        // Peran pajak dan pelunasan dilaporkan di bagiannya sendiri di bawah; tidak diulang di sini.
        $settlement = array_map(
            static fn (AccountRole $role): string => $role->value,
            PostingRoleRequirements::settlementRolesFor(PostingDocumentType::PaymentEntry),
        );
        $closing = [AccountRole::UnrealizedFxGain->value, AccountRole::UnrealizedFxLoss->value, AccountRole::RetainedEarnings->value];
        $master  = array_values(array_filter(
            $report['master'],
            static fn (string $role): bool => ! str_starts_with($role, 'tax_') && ! str_starts_with($role, 'withholding_') && ! \in_array($role, $settlement, true) && ! \in_array($role, $closing, true),
        ));
        $this->line('Peran akun master / tanpa padanan legacy (diisi dari master atau dilengkapi manual): ' . \count($master));
        if ($master !== []) {
            $this->line('  ' . OutputFormatter::escape(implode(', ', $master)));
        }

        $this->renderTaxReport($report['tax']);
        $this->renderSettlementReport($report['settlement']);
        $this->renderClosingReport($report['closing']);
    }

    /**
     * Peran penutupan periode (Finance Fase 6, Requirement 4.10 dan 6.9): hanya dilaporkan, tidak pernah dipetakan
     * perintah ini. `retained_earnings` dipilih operator atau akuntan (D-24); akun "Laba" bawaan seeder adalah akun
     * grup sehingga tidak dapat diposting dan tidak pernah dijadikan usulan.
     *
     * @param  array{unmapped_roles: list<string>, equity_candidates: list<string>}  $closing
     */
    private function renderClosingReport(array $closing): void {
        $this->newLine();
        $this->warn('Peran penutupan periode belum dipetakan pada profil aktif yang berlaku (draft tidak dihitung): ' . \count($closing['unmapped_roles']));
        if ($closing['unmapped_roles'] !== []) {
            $this->line('  ' . OutputFormatter::escape(implode(', ', $closing['unmapped_roles'])));
            $this->line('  Akun tidak diusulkan; petakan manual sebelum revaluasi FX dan penutupan tahun dipakai (D-24: laba ditahan dipilih operator atau akuntan).');
        }
        $this->line('  Akun ekuitas aktif non-grup yang dapat dipilih untuk retained_earnings (bukan usulan): ' . \count($closing['equity_candidates']));
        foreach ($closing['equity_candidates'] as $label) {
            $this->line('  - ' . OutputFormatter::escape($label));
        }
    }

    /**
     * Peran jurnal pelunasan (Finance Fase 4, Requirement 7.8): hanya dilaporkan, tidak ditebak dan tidak dipetakan
     * perintah ini.
     *
     * @param  array{unmapped_roles: list<string>}  $settlement
     */
    private function renderSettlementReport(array $settlement): void {
        $this->newLine();
        $this->warn('Peran pelunasan belum dipetakan pada profil aktif yang berlaku (draft tidak dihitung): ' . \count($settlement['unmapped_roles']));
        if ($settlement['unmapped_roles'] !== []) {
            $this->line('  ' . OutputFormatter::escape(implode(', ', $settlement['unmapped_roles'])));
            $this->line('  Akun tidak diusulkan; petakan manual sebelum `finance_payment_allocation_enabled` dinyalakan.');
        }
    }

    /**
     * Akun pajak dan peran `tax_*` untuk pemisahan baris pajak (Finance Fase 3, Requirement 7.7-7.8): hanya dilaporkan,
     * tidak ditebak dan tidak dipetakan perintah ini.
     *
     * @param  array{accounts: list<string>, unmapped_roles: list<string>}  $tax
     */
    private function renderTaxReport(array $tax): void {
        $this->newLine();
        $count = \count($tax['accounts']);
        $this->warn('Akun bertipe tax pada COA (PPN Keluaran/Masukan/PPh tidak dapat dibedakan; tidak ditebak): ' . $count);
        if ($tax['accounts'] !== []) {
            $this->line('  ' . ($count > 1 ? 'AMBIGU, pilih dan petakan manual ke peran tax_output/tax_input/withholding_*:' : 'Satu akun; tetap petakan manual:'));
            foreach ($tax['accounts'] as $label) {
                $this->line('  - ' . OutputFormatter::escape($label));
            }
        } else {
            $this->line('  Belum ada akun pajak; akuntan melengkapi COA sebelum cutover pemisahan pajak.');
        }

        $this->warn('Peran pajak belum dipetakan pada profil aktif yang berlaku (draft tidak dihitung): ' . \count($tax['unmapped_roles']));
        if ($tax['unmapped_roles'] !== []) {
            $this->line('  ' . OutputFormatter::escape(implode(', ', $tax['unmapped_roles'])));
            $this->line('  Wajib terpetakan sebelum `finance_tax_split_from.*` diisi; tanpa itu posting pasca-cutover gagal (Requirement 7.7).');
        }
    }

    /**
     * @param  list<array{key: string, document_type: string, variant: string, role: string, conditions: array{is_stock_item: bool|null, category: string|null, category_id: string|null}, basis: string|null, default_account: string, candidates: list<string>, note: string|null}>  $proposals
     */
    private function renderProposals(array $proposals): void {
        $this->newLine();
        $this->info('Usulan aturan akun bersyarat awal (Requirement 12.7): ' . \count($proposals));
        $this->line('Hanya usulan untuk disusun bersama akuntan: tidak ada akun yang dipilih dan tidak ada aturan yang dibuat.');

        foreach ($proposals as $number => $proposal) {
            $conditions = [];
            if ($proposal['conditions']['is_stock_item'] !== null) {
                $conditions[] = 'is_stock_item = ' . ($proposal['conditions']['is_stock_item'] ? 'ya' : 'tidak');
            }
            if ($proposal['conditions']['category'] !== null) {
                $conditions[] = 'kategori = ' . OutputFormatter::escape($proposal['conditions']['category']);
            }

            $this->newLine();
            $this->line('Usulan ' . ($number + 1) . ": {$proposal['document_type']} / {$proposal['variant']} / peran {$proposal['role']}");
            $this->line('  Kondisi barang : ' . ($conditions === [] ? '(tidak ada)' : implode('; ', $conditions)));
            if ($proposal['basis'] !== null) {
                $this->line('  Dasar          : ' . OutputFormatter::escape($proposal['basis']));
            }
            $this->line('  Akun default   : ' . OutputFormatter::escape($proposal['default_account']));
            if ($proposal['candidates'] === []) {
                $this->line('  Kandidat akun  : (tidak ada)');
            } else {
                $this->line('  Kandidat akun  :');
                foreach ($proposal['candidates'] as $candidate) {
                    $this->line('    - ' . OutputFormatter::escape($candidate));
                }
            }
            if ($proposal['note'] !== null) {
                $this->line('  Catatan        : ' . OutputFormatter::escape($proposal['note']));
            }
        }
    }

    /**
     * @param  array{profile: PostingProfile|null, action: string, written: list<string>}  $result
     */
    private function renderResult(array $result): void {
        $profile = $result['profile'];

        match ($result['action']) {
            'created'   => $this->info("Profil awal dibuat (draft, berlaku dari {$profile->effective_from->toDateString()}) dengan " . \count($result['written']) . ' peran. Tinjau lalu aktifkan.'),
            'completed' => $this->info('Profil awal draft dilengkapi dengan peran: ' . implode(', ', $result['written']) . '.'),
            'unchanged' => $this->info('Profil awal draft sudah memuat semua peran yang dapat di-resolve; tidak ada perubahan.'),
            'locked'    => $this->warn("Profil awal sudah berstatus {$profile->status}; tidak diubah."),
            default     => null,
        };
    }
}
