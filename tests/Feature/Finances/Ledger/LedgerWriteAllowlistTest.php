<?php

namespace Tests\Feature\Finances\Ledger;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finance Fase 1, Task 4.7 (Requirement 4.5-4.6): test arsitektur ringan yang gagal bila ada kode di `app/` yang
 * menulis baris `general_ledgers` baru di luar allowlist. Memindai teks sumber (bukan perilaku), jadi hanya
 * menangkap pola penulisan yang umum.
 *
 * - Allowlist final: `JournalService`, `JournalReversalService`, dan perintah backfill.
 * - Semua titik posting legacy sudah dialihkan ke `JournalService` (Task 6.1-6.7); daftar sementara penulis legacy
 *   dikosongkan seluruhnya dan dihapus pada Task 6.9.
 * - Update/delete massal baris GL yang diizinkan: hook cancel `Submitable` (Requirement 4.5; dihapus Fase 2), void jurnal
 *   pelepasan aset di `SalesInvoiceService`, dan backfill pihak `PartyLineBackfillService` (lihat `ALLOWED_BULK_MUTATIONS`).
 * - Untuk `PartyLineBackfillService`, kolom yang ditulis diperiksa satu per satu (`columnWriteViolations`): hanya
 *   `partyable_type`, `partyable_id`, dan `updated_at` (keputusan pemilik produk 3 Desember 2026).
 * - Update/delete massal tabel `journals` (Finance G1b, Task 6.3) ikut dipindai. Penulis yang ada: `JournalReversalService`
 *   (status dan tautan pembalik), `SalesInvoiceService` (void pelepasan aset), dan `Traits/Submitable.php` (void legacy).
 *   Penulis baru: `JournalBranchBackfillService`, yang kolomnya juga diperiksa satu per satu: hanya `branch_id` dan
 *   `updated_at` (keputusan pemilik produk 10 Desember 2026).
 */
class LedgerWriteAllowlistTest extends TestCase {
    /**
     * Bentuk penulisan baris GL yang dikenali (pemindaian teks, bukan analisis aliran data): pemanggilan statis,
     * lewat `query()`, relasi `generalLedgerEntries()`/`lines()`, `DB::table('general_ledgers')`, `new`/`make`, dan
     * `replicate()` dari variabel ledger.
     *
     * Peringatan positif palsu: alternatif `lines()` di pola ketiga mencocokkan nama relasi saja, bukan tipe modelnya.
     * Relasi `lines()` milik model lain (mis. item dokumen) yang menulis lewat `->create/save/make` di `app/` akan
     * terdeteksi sebagai penulis GL. Bila itu terjadi, ganti nama relasi tersebut atau persempit pola ini (jangan
     * menambahkan berkasnya ke allowlist), dan tambah cuplikan negatifnya di `readOnlySnippets()`.
     */
    private const WRITE_PATTERN = '/GeneralLedger::(?:create|insert|insertOrIgnore|upsert|firstOrCreate|updateOrCreate|forceCreate|make)\b'
        . '|GeneralLedger::query\(\)\s*->\s*(?:create|insert|insertOrIgnore|upsert|firstOrCreate|updateOrCreate|forceCreate|make)\b'
        . '|(?:generalLedgerEntries|lines)\(\)\s*->\s*(?:create|createMany|insert|forceCreate|firstOrCreate|updateOrCreate|save|saveMany|make)\b'
        . '|table\(\s*[\'"]general_ledgers[\'"]\s*\)\s*->\s*(?:insert|insertOrIgnore|insertGetId|upsert)\b'
        . '|new\s+GeneralLedger\b'
        . '|GeneralLedger::[^;]*?->\s*replicate\s*\('
        . '|\$\w*[lL]edger\w*\s*->\s*replicate\s*\(/';

    /**
     * Update/delete massal baris GL tanpa melewati model: `GeneralLedger::...->update()`, `DB::table('general_ledgers')`,
     * dan relasi `generalLedgerEntries()`/`lines()`.
     */
    private const BULK_MUTATION_PATTERN = '/GeneralLedger::[^;]*?->\s*(?:update|delete|forceDelete|truncate)\s*\('
        . '|table\(\s*[\'"]general_ledgers[\'"]\s*\)[^;]*?->\s*(?:update|delete|truncate)\s*\('
        . '|(?:generalLedgerEntries|lines)\(\)[^;]*?->\s*(?:update|delete|forceDelete)\s*\('
        . '|' . self::JOURNAL_MUTATION_ALTERNATIVES . '/s';

    /**
     * Update/delete massal tabel `journals` (Finance G1b, Task 6.3), tanpa pembatas pola: model `Journal`, query builder (juga dengan
     * alias tabel), closure/variabel bernama `...journal(s)...()` (mis. `$sourceJournals()->update(...)` pada `Submitable`), dan
     * relasi `journal()`/`journals()`. `\b` mencegah `JournalVoucher::` ikut cocok. Dipakai bersama oleh pola massal di atas dan oleh
     * `test_journal_table_mutators_are_exactly_the_allowlisted_files`, supaya keduanya tidak melenceng.
     */
    private const JOURNAL_MUTATION_ALTERNATIVES = '\bJournal::[^;]*?->\s*(?:update|delete|forceDelete|truncate)\s*\('
        . '|table\(\s*[\'"]journals(?:\s+as\s+\w+)?[\'"]\s*\)[^;]*?->\s*(?:update|delete|truncate)\s*\('
        . '|\$\w*[jJ]ournals?\w*\(\)[^;]*?->\s*(?:update|delete|forceDelete)\s*\('
        . '|->\s*journals?\(\)[^;]*?->\s*(?:update|delete|forceDelete)\s*\(';

    /**
     * Penulis resmi (Requirement 4.6).
     *
     * @var list<string>
     */
    private const ALLOWED = [
        'Services/Finances/Ledger/JournalService.php',
        'Services/Finances/Ledger/JournalReversalService.php',
        'Console/Commands/Finances/BackfillJournalsCommand.php',
    ];

    /**
     * Update/delete massal yang diizinkan: hook cancel `Submitable` (pengecualian legacy, Requirement 4.5) dan
     * `SalesInvoiceService` yang men-void jurnal pelepasan aset (bersumber Aset, jadi lolos dari hook `Submitable`) saat
     * Sales Invoice dibatalkan (T-7 F4, 26 November 2026). Keduanya memakai mekanisme void legacy yang sama dan dihapus
     * bersama saat pembalikan jurnal menggantikannya.
     *
     * `PartyLineBackfillService` (Finance Fase 4, Task 5.3; keputusan pemilik produk 2 Desember 2026, K4): satu-satunya jalur
     * yang mengisi `partyable_type`/`partyable_id` pada baris GL lama. Guard model menolak update pada baris ber-`journal_id`,
     * sehingga UPDATE lewat query builder dengan `whereNull('partyable_type')` di dalam query. Hanya kolom pihak dan
     * `updated_at` yang ditulis; `debit`/`credit` tidak pernah disentuh (dijaga `PartyLineBackfillTest`). Bukan pengecualian
     * sementara: tidak ikut dihapus bersama mekanisme void legacy.
     *
     * `JournalBranchBackfillService` (Finance G1b, Task 6; keputusan pemilik produk 10 Desember 2026, U-G1b-10): satu-satunya
     * jalur yang mengisi `branch_id` pada jurnal dan baris GL lama, dengan pola yang sama (`whereNull('branch_id')` di dalam
     * UPDATE; hanya `branch_id` dan `updated_at`). `JournalReversalService` ikut terdaftar karena pola pemindaian kini mencakup
     * UPDATE tabel `journals` (status dan tautan pembalik jurnal asal; Requirement 5.12). Pemeriksaan kolom per kolom hanya
     * berlaku untuk dua service backfill.
     *
     * @var list<string>
     */
    private const ALLOWED_BULK_MUTATIONS = [
        'Services/Finances/Ledger/JournalBranchBackfillService.php',
        'Services/Finances/Ledger/JournalReversalService.php',
        'Services/Finances/SalesInvoiceService.php',
        'Services/Finances/Settlement/PartyLineBackfillService.php',
        'Traits/Submitable.php',
    ];

    /** Kolom yang boleh ditulis `PartyLineBackfillService` (K4; diperketat 3 Desember 2026). */
    private const PARTY_BACKFILL_COLUMNS = ['partyable_type', 'partyable_id', 'updated_at'];

    /** Kolom yang boleh ditulis `JournalBranchBackfillService` pada `journals` dan `general_ledgers` (Finance G1b, Requirement 5.3). */
    private const BRANCH_BACKFILL_COLUMNS = ['branch_id', 'updated_at'];

    /** Metode tulis (huruf kecil) yang diperiksa pada kedua service backfill. */
    private const WRITING_METHODS = [
        'update', 'updateorinsert', 'updateorcreate', 'updatefrom', 'upsert', 'increment', 'incrementeach', 'decrement', 'decrementeach',
        'delete', 'forcedelete', 'truncate', 'insert', 'insertorignore', 'insertgetid', 'insertusing', 'create', 'forcecreate',
        'save', 'savequietly', 'statement', 'unprepared', 'affectingstatement', 'raw',
        // Akses PDO mentah (temuan review R-5). `query` tidak dimasukkan agar `Model::query()`/`DB::query()` tetap boleh;
        // `PDO::query` hanya terjangkau lewat getter PDO di bawah.
        'exec', 'prepare', 'getpdo', 'getreadpdo', 'getrawpdo', 'getrawreadpdo',
    ];

    /**
     * Pernyataan SQL tulis di dalam literal string, di posisi mana pun (sesudah komentar, `;`, atau CTE). `for update`,
     * `updated_at`, dan fungsi `truncate(...)` tidak cocok.
     */
    private const WRITE_SQL_PATTERN = '/\b(?:update\s+[^;]*?\bset\b|delete\s+[^;]*?\bfrom\b|insert\s+[^;]*?\binto\b|replace\s+into\b|(?:alter|drop|rename|create)\s+table\b|truncate\s+[`"\w])/is';

    /**
     * @return array<string, string> path relatif terhadap `app/` => isi berkas
     */
    private function sources(): array {
        $root     = realpath(__DIR__ . '/../../../../app');
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        $sources = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative           = str_replace('\\', '/', substr($file->getPathname(), \strlen($root) + 1));
            $sources[$relative] = (string) file_get_contents($file->getPathname());
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private function filesMatching(string $pattern): array {
        $matches = [];
        foreach ($this->sources() as $path => $contents) {
            if (preg_match($pattern, $contents) === 1) {
                $matches[] = $path;
            }
        }
        sort($matches);

        return $matches;
    }

    public function test_only_allowed_code_writes_general_ledger_rows(): void {
        $unexpected = array_values(array_diff($this->filesMatching(self::WRITE_PATTERN), self::ALLOWED));

        $this->assertSame([], $unexpected, 'Penulisan GL di luar allowlist. Gunakan JournalService::post()/postPair(): ' . implode(', ', $unexpected));
    }

    public function test_allowed_writers_exist_or_are_planned(): void {
        // Perintah backfill (Task 7.1) tidak wajib ada; entri allowlist boleh menunjuk berkas yang belum ada.
        $existing = array_intersect(self::ALLOWED, array_keys($this->sources()));

        $this->assertContains('Services/Finances/Ledger/JournalService.php', $existing);
        $this->assertContains('Services/Finances/Ledger/JournalReversalService.php', $existing);
    }

    public function test_only_allowed_code_mutates_ledger_and_journal_rows_in_bulk(): void {
        $mutators = $this->filesMatching(self::BULK_MUTATION_PATTERN);

        $this->assertSame(self::ALLOWED_BULK_MUTATIONS, $mutators, 'Update/delete massal GL atau journals di luar allowlist (hook cancel Submitable, void aset SalesInvoiceService, pembalikan jurnal, backfill pihak dan cabang): ' . implode(', ', array_diff($mutators, self::ALLOWED_BULK_MUTATIONS)));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function writeSnippets(): array {
        return [
            'static create'      => ['GeneralLedger::create([]);'],
            'static make'        => ['$line = GeneralLedger::make($attributes); $line->save();'],
            'query create'       => ['GeneralLedger::query()->create($attributes);'],
            'query forceCreate'  => ['GeneralLedger::query() ->forceCreate($attributes);'],
            'account relation'   => ['$account->generalLedgerEntries()->create($attributes);'],
            'account saveMany'   => ['$account->generalLedgerEntries()->saveMany($rows);'],
            'journal lines'      => ['$journal->lines()->create($attributes);'],
            'db table insert'    => ["DB::table('general_ledgers')->insert(\$rows);"],
            'new instance'       => ['$line = new GeneralLedger(); $line->save();'],
            'replicate variable' => ['$copy = $ledgerRow->replicate(); $copy->save();'],
            'replicate static'   => ['$copy = GeneralLedger::find($id)->replicate();'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function readOnlySnippets(): array {
        return [
            'query where get'    => ['GeneralLedger::query()->where("account_id", $id)->get();'],
            'static where first' => ['GeneralLedger::where("journal_id", $id)->first();'],
            'journal lines read' => ['$journal->lines()->get(); $journal->lines()->count();'],
            'relation read'      => ['$account->generalLedgerEntries()->sum("debit");'],
            'db table read'      => ["DB::table('general_ledgers')->where('id', 1)->first();"],
            'other model create' => ['Journal::query()->create($attributes); StockLedgerEntry::create([]);'],
            'other replicate'    => ['$copy = $invoice->replicate();'],
            'journals read'      => ['DB::table("journals")->whereIn("id", $ids)->lockForUpdate()->pluck("id"); $journals()->where("a", 1)->exists();'],
            'journal voucher'    => ['JournalVoucher::query()->whereKey($id)->update(["memo" => 1]);'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function bulkMutationSnippets(): array {
        return [
            'static update'         => ['GeneralLedger::where("a", 1)->update(["deleted_at" => now()]);'],
            'static delete'         => ['GeneralLedger::where("a", 1)->delete();'],
            'query forceDelete'     => ['GeneralLedger::query()->whereIn("id", $ids)->forceDelete();'],
            'db table update'       => ["DB::table('general_ledgers')->where('a', 1)->update(['debit' => 1]);"],
            'db table delete'       => ["DB::table('general_ledgers')->delete();"],
            'account relation'      => ['$account->generalLedgerEntries()->where("a", 1)->update(["debit" => 1]);'],
            'journal lines delete'  => ['$journal->lines()->delete();'],
            'journals db update'    => ["DB::table('journals')->where('id', 1)->update(['status' => 'voided']);"],
            'journals db delete'    => ["DB::table('journals')->delete();"],
            'journals model'        => ['Journal::query()->withoutGlobalScopes()->whereKey($id)->update(["status" => "reversed"]);'],
            'journals closure'      => ['$sourceJournals()->update(["status" => "voided"]);'],
            'journals alias'        => ["DB::table('journals as j')->where('j.id', 1)->update(['status' => 'voided']);"],
            'journals relasi'       => ['$allocation->journal()->update(["status" => "voided"]);'],
            'journals relasi jamak' => ['$run->journals()->where("a", 1)->delete();'],
        ];
    }

    /**
     * Allowlist `ALLOWED_BULK_MUTATIONS` berlaku per berkas, jadi untuk `PartyLineBackfillService` diperketat per kolom
     * (keputusan pemilik produk 3 Desember 2026): satu-satunya bentuk tulis yang boleh adalah `update([...])` dengan array
     * literal berisi `partyable_type`, `partyable_id`, dan `updated_at`. Pemeriksaan memakai token PHP (komentar
     * diabaikan) dan berlaku untuk SEMUA pemanggilan metode tulis di berkas itu, apa pun penerimanya, termasuk akses PDO
     * mentah. Literal string yang berisi pernyataan SQL tulis juga ditolak (mis. `DB::select('UPDATE ...')`).
     * Batas: pemeriksaan ini menangkap bentuk tulis yang wajar dan kelalaian, bukan penyamaran sengaja (SQL yang disambung
     * dari potongan, `call_user_func`, `new \PDO`).
     *
     * @return list<string> daftar pelanggaran
     */
    private static function columnWriteViolations(string $source, array $columns): array {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            fn (\PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));

        $violations = [];
        foreach ($tokens as $index => $token) {
            if (! $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                continue;
            }

            $name = $tokens[$index + 1] ?? null;
            $open = $tokens[$index + 2] ?? null;
            if ($name?->text === '{' || ($name?->is(T_VARIABLE) && $open?->text === '(')) {
                $violations[] = "baris {$token->line}: pemanggilan metode dinamis";

                continue;
            }
            if ($name === null || $open?->text !== '(' || ! \in_array(strtolower($name->text), self::WRITING_METHODS, true)) {
                continue;
            }
            if (strtolower($name->text) !== 'update') {
                $violations[] = "baris {$token->line}: metode {$name->text}() tidak diizinkan";

                continue;
            }

            $problem = self::updateArgumentProblem($tokens, $index + 3, $columns);
            if ($problem !== null) {
                $violations[] = "baris {$token->line}: {$problem}";
            }
        }

        foreach (self::stringLiterals($tokens) as [$line, $content]) {
            if (preg_match(self::WRITE_SQL_PATTERN, $content) === 1) {
                $violations[] = "baris {$line}: literal berisi pernyataan SQL tulis";
            }
        }

        return $violations;
    }

    /**
     * Isi setiap literal string, termasuk yang berinterpolasi dan heredoc (variabel diganti `x`).
     *
     * @param  list<\PhpToken>  $tokens
     * @return list<array{0: int, 1: string}> pasangan nomor baris dan isi
     */
    private static function stringLiterals(array $tokens): array {
        $literals = [];
        $open     = null; // literal berinterpolasi atau heredoc yang sedang dibaca
        foreach ($tokens as $token) {
            if ($token->text === '"' || $token->is([T_START_HEREDOC, T_END_HEREDOC])) {
                if ($open === null) {
                    $open = [$token->line, ''];
                } else {
                    $literals[] = $open;
                    $open       = null;
                }
            } elseif ($open !== null) {
                if ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $open[1] .= $token->text;
                } elseif ($token->is(T_VARIABLE)) {
                    $open[1] .= 'x';
                }
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $literals[] = [$token->line, substr($token->text, 1, -1)];
            }
        }

        return $literals;
    }

    /**
     * @param  list<\PhpToken>  $tokens
     * @param  int  $start  posisi token pertama argumen `update(`
     */
    private static function updateArgumentProblem(array $tokens, int $start, array $columns): ?string {
        if (($tokens[$start] ?? null)?->text !== '[') {
            return 'argumen update() harus array literal';
        }

        $depth        = 1;
        $elementStart = true;
        for ($i = $start + 1, $count = \count($tokens); $i < $count; $i++) {
            $text = $tokens[$i]->text;

            if ($elementStart && $text !== ']') {
                $column = trim($text, '\'"');
                if (! $tokens[$i]->is(T_CONSTANT_ENCAPSED_STRING) || ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_ARROW) !== true) {
                    return 'setiap elemen update() harus berkunci nama kolom literal';
                }
                if (! \in_array($column, $columns, true)) {
                    return "kolom {$column} tidak boleh ditulis";
                }
                $elementStart = false;
                $i++;

                continue;
            }

            if (\in_array($text, ['[', '(', '{', '${'], true) || $tokens[$i]->is(T_CURLY_OPEN)) {
                $depth++;
            } elseif (\in_array($text, [']', ')', '}'], true)) {
                $depth--;
                if ($depth === 0) {
                    return ($tokens[$i + 1] ?? null)?->text === ')' ? null : 'update() hanya boleh menerima satu array literal';
                }
            } elseif ($text === ',' && $depth === 1) {
                $elementStart = true;
            }
        }

        return 'array update() tidak lengkap';
    }

    public function test_the_party_backfill_service_only_updates_party_columns(): void {
        $source = $this->sources()['Services/Finances/Settlement/PartyLineBackfillService.php'];

        $this->assertStringContainsString('->update([', $source, 'Pemeriksaan ini harus menemukan UPDATE yang diperiksa.');
        $this->assertSame([], self::columnWriteViolations($source, self::PARTY_BACKFILL_COLUMNS), 'PartyLineBackfillService hanya boleh menulis partyable_type, partyable_id, dan updated_at.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function forbiddenBackfillSnippets(): array {
        $table = "DB::table('general_ledgers')->where('id', 1)";

        return [
            'debit'             => ["{$table}->update(['debit' => 0]);"],
            'kredit disisipkan' => ["{$table}->update(['partyable_type' => \$type, 'credit' => 1]);"],
            'variabel'          => ["{$table}->update(\$values);"],
            'spread'            => ["{$table}->update([...\$values]);"],
            'array digabung'    => ["{$table}->update(['updated_at' => \$now] + \$values);"],
            'raw pada nilai'    => ["{$table}->update(['updated_at' => DB::raw('now(), debit = 0')]);"],
            'builder variabel'  => ['$query->update(["debit" => 0]);'],
            'increment'         => ["{$table}->increment('debit', 5);"],
            'delete'            => ["{$table}->delete();"],
            'upsert'            => ["DB::table('general_ledgers')->upsert(\$rows, ['id']);"],
            'metode dinamis'    => ["{$table}->{\$method}(['debit' => 0]);"],
            'statement'         => ["DB::statement('update general_ledgers set debit = 0');"],
            // SQL mentah di luar jalur query builder (temuan review R-5).
            'pdo exec'            => ["DB::getPdo()->exec('UPDATE general_ledgers SET debit = 0');"],
            'pdo exec variabel'   => ['DB::getPdo()->exec($sql);'],
            'pdo prepare'         => ['DB::connection()->getPdo()->prepare($sql)->execute();'],
            'pdo baca variabel'   => ['DB::getReadPdo()->query($sql);'],
            'pdo mentah'          => ['$connection->getRawPdo()->query($sql);'],
            'exec pada variabel'  => ['$pdo->exec($sql);'],
            'select berisi tulis' => ["DB::select('UPDATE general_ledgers SET debit = 0');"],
            'selectOne delete'    => ['DB::selectOne("delete from general_ledgers where id = \'{$id}\'");'],
            'banyak pernyataan'   => ["DB::select('select 1; update general_ledgers set debit = 0');"],
            'interpolasi'         => ['DB::select("UPDATE {$table} SET debit = 0");'],
            'cte'                 => ["DB::select('with x as (select 1) update general_ledgers join x set debit = 0');"],
            'heredoc'             => ["DB::cursor(<<<SQL\n    UPDATE general_ledgers\n    SET debit = 0\n    SQL);"],
            'insert di variabel'  => ["\$sql = 'INSERT INTO general_ledgers (id) VALUES (1)';\nDB::select(\$sql);"],
            'delete berkomentar'  => ["DB::select('/* x */ delete from general_ledgers');"],
            'replace'             => ["DB::select('replace into general_ledgers (id) values (1)');"],
            'truncate'            => ["DB::select('truncate general_ledgers');"],
            'alter'               => ["DB::select('alter table general_ledgers drop column debit');"],
        ];
    }

    #[DataProvider('forbiddenBackfillSnippets')]
    public function test_the_party_backfill_column_check_rejects_other_writes(string $snippet): void {
        $this->assertNotSame([], self::columnWriteViolations('<?php ' . $snippet, self::PARTY_BACKFILL_COLUMNS), "Tidak ditolak: {$snippet}");
    }

    public function test_the_party_backfill_column_check_accepts_the_party_update_and_reads(): void {
        $source = <<<'PHP'
            <?php
            // ->delete() pada komentar tidak dihitung.
            DB::table('general_ledgers')->whereIn('id', $ids)->lockForUpdate()->get(['id', 'debit']);
            DB::table('general_ledgers')->whereIn('id', $ids)->update(['partyable_type' => $group['type'], 'partyable_id' => f($group, 'id'), 'updated_at' => $now,]);
            // Query baca yang sah, termasuk SQL mentah baca dan kata yang mirip kata tulis.
            GeneralLedger::query()->select(['id', 'updated_at', 'deleted_at'])->get();
            DB::query()->from('general_ledgers')->selectRaw('SUM(debit) as updated_total')->get();
            DB::select('select id, updated_at from general_ledgers where deleted_at is null');
            DB::select('select id from general_ledgers where id = ? for update', [$id]);
            DB::select("select id from {$table} order by updated_at");
            $label = 'deleted_rows';
            PHP;

        $this->assertSame([], self::columnWriteViolations($source, self::PARTY_BACKFILL_COLUMNS));
    }

    /**
     * Pemeriksaan kolom per kolom untuk `JournalBranchBackfillService` (Finance G1b, Requirement 5.3, 5.12, 11.6): hanya
     * `branch_id` dan `updated_at`, pada `journals` maupun `general_ledgers`.
     */
    public function test_the_branch_backfill_service_only_updates_branch_columns(): void {
        $source = $this->sources()['Services/Finances/Ledger/JournalBranchBackfillService.php'] ?? '';

        $this->assertStringContainsString("DB::table('journals')", $source);
        $this->assertStringContainsString("DB::table('general_ledgers')", $source);
        $this->assertGreaterThanOrEqual(2, substr_count($source, '->update(['), 'Pemeriksaan ini harus menemukan UPDATE yang diperiksa pada kedua tabel.');
        $this->assertSame([], self::columnWriteViolations($source, self::BRANCH_BACKFILL_COLUMNS), 'JournalBranchBackfillService hanya boleh menulis branch_id dan updated_at.');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function forbiddenBranchBackfillSnippets(): array {
        $journals = "DB::table('journals')->where('id', 1)";
        $lines    = "DB::table('general_ledgers')->where('journal_id', 1)";

        return [
            'journals debit'          => ["{$journals}->update(['total_debit' => 0]);"],
            'journals status'         => ["{$journals}->update(['branch_id' => \$id, 'status' => 'voided']);"],
            'journals posting_key'    => ["{$journals}->update(['posting_key' => null]);"],
            'journals model update'   => ['Journal::query()->withoutGlobalScopes()->whereKey($id)->update(["reverses_journal_id" => $x]);'],
            'journals variabel'       => ["{$journals}->update(\$values);"],
            'journals spread'         => ["{$journals}->update([...\$values, 'branch_id' => \$id]);"],
            'journals delete'         => ["{$journals}->delete();"],
            'journals increment'      => ["{$journals}->increment('total_debit', 5);"],
            'journals raw pada nilai' => ["{$journals}->update(['branch_id' => DB::raw('total_debit')]);"],
            'journals sql mentah'     => ["DB::statement('update journals set total_debit = 0');"],
            'lines debit'             => ["{$lines}->update(['debit' => 0]);"],
            'lines kredit disisipkan' => ["{$lines}->update(['branch_id' => \$id, 'credit' => 1]);"],
            'lines pihak'             => ["{$lines}->update(['partyable_type' => \$type]);"],
            'lines akun'              => ["{$lines}->update(['account_id' => \$id]);"],
            'lines delete'            => ["{$lines}->delete();"],
            'lines sql mentah'        => ["DB::select('update general_ledgers set debit = 0 where journal_id = 1');"],
            'lines pdo'               => ['DB::getPdo()->exec($sql);'],
        ];
    }

    #[DataProvider('forbiddenBranchBackfillSnippets')]
    public function test_the_branch_backfill_column_check_rejects_other_writes(string $snippet): void {
        $this->assertNotSame([], self::columnWriteViolations('<?php ' . $snippet, self::BRANCH_BACKFILL_COLUMNS), "Tidak ditolak: {$snippet}");
    }

    public function test_the_branch_backfill_column_check_accepts_the_branch_update_and_reads(): void {
        $source = <<<'PHP'
            <?php
            DB::table('journals')->whereIn('id', $ids)->whereNull('branch_id')->lockForUpdate()->pluck('id');
            DB::table('journals')->whereIn('id', $batch)->whereNull('branch_id')->update(['branch_id' => $branchId, 'updated_at' => $now]);
            DB::table('general_ledgers')->whereIn('journal_id', $batch)->whereNull('branch_id')->update(['branch_id' => $branchId, 'updated_at' => $now]);
            DB::table('general_ledgers')->selectRaw('journal_id, SUM(CASE WHEN branch_id IS NULL THEN 1 ELSE 0 END) AS without_branch')->get();
            PHP;

        $this->assertSame([], self::columnWriteViolations($source, self::BRANCH_BACKFILL_COLUMNS));
    }

    /**
     * Kedua service backfill saling mengunci: kolom pihak ditolak pada service cabang dan kolom cabang ditolak pada service pihak,
     * sehingga allowlist kolom tidak bisa dipakai bersama secara tidak sengaja.
     */
    public function test_the_two_backfill_column_checks_do_not_accept_each_others_columns(): void {
        $branchWrite = "<?php DB::table('general_ledgers')->where('id', 1)->update(['branch_id' => \$id, 'updated_at' => \$now]);";
        $partyWrite  = "<?php DB::table('general_ledgers')->where('id', 1)->update(['partyable_type' => \$t, 'partyable_id' => \$i, 'updated_at' => \$now]);";

        $this->assertNotSame([], self::columnWriteViolations($branchWrite, self::PARTY_BACKFILL_COLUMNS));
        $this->assertNotSame([], self::columnWriteViolations($partyWrite, self::BRANCH_BACKFILL_COLUMNS));
        $this->assertSame([], self::columnWriteViolations($branchWrite, self::BRANCH_BACKFILL_COLUMNS));
        $this->assertSame([], self::columnWriteViolations($partyWrite, self::PARTY_BACKFILL_COLUMNS));
    }

    /**
     * Penulis `journals` yang ada hasil pemindaian ulang (Task 6.3) harus ditemukan pola baru dan terdaftar; bila salah satunya
     * tidak lagi terdeteksi, pola pindaian rusak.
     */
    public function test_the_journal_mutation_pattern_finds_the_known_journal_writers(): void {
        $mutators = $this->filesMatching(self::BULK_MUTATION_PATTERN);

        foreach (['Services/Finances/Ledger/JournalReversalService.php', 'Services/Finances/SalesInvoiceService.php', 'Traits/Submitable.php', 'Services/Finances/Ledger/JournalBranchBackfillService.php'] as $writer) {
            $this->assertContains($writer, $mutators);
            $this->assertContains($writer, self::ALLOWED_BULK_MUTATIONS);
        }
    }

    /**
     * Pemindaian ulang penulis `journals` (Task 6.3): berkas yang mengubah tabel `journals` (pola `JOURNAL_MUTATION_ALTERNATIVES`,
     * hanya pemanggilan tulis, bukan pembacaan) persis daftar berikut, dan semuanya tercatat pada daftar izin.
     */
    public function test_journal_table_mutators_are_exactly_the_allowlisted_files(): void {
        $writers = [
            'Services/Finances/Ledger/JournalBranchBackfillService.php',
            'Services/Finances/Ledger/JournalReversalService.php',
            'Services/Finances/SalesInvoiceService.php',
            'Traits/Submitable.php',
        ];

        $this->assertSame($writers, $this->filesMatching('/' . self::JOURNAL_MUTATION_ALTERNATIVES . '/s'));
        $this->assertSame([], array_diff($writers, self::ALLOWED_BULK_MUTATIONS));
    }

    #[DataProvider('writeSnippets')]
    public function test_write_pattern_detects_known_write_forms(string $snippet): void {
        $this->assertSame(1, preg_match(self::WRITE_PATTERN, $snippet), "Tidak terdeteksi: {$snippet}");
    }

    #[DataProvider('readOnlySnippets')]
    public function test_write_and_bulk_patterns_ignore_read_only_code(string $snippet): void {
        $this->assertSame(0, preg_match(self::WRITE_PATTERN, $snippet), "Positif palsu (tulis): {$snippet}");
        $this->assertSame(0, preg_match(self::BULK_MUTATION_PATTERN, $snippet), "Positif palsu (massal): {$snippet}");
    }

    #[DataProvider('bulkMutationSnippets')]
    public function test_bulk_mutation_pattern_detects_known_forms(string $snippet): void {
        $this->assertSame(1, preg_match(self::BULK_MUTATION_PATTERN, $snippet), "Tidak terdeteksi: {$snippet}");
    }
}
