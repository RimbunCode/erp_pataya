<?php

namespace App\Services\Core\Lookup;

use App\Services\Report\ReportCatalog;
use Illuminate\Database\Eloquent\Model;

/**
 * Model dan tabel yang dianggap data keuangan atau laporan: semua model di `Models/Finances` dan `Models/Report`,
 * ditambah modul sumber tiap laporan pada `ReportCatalog`.
 */
final class FinancialData {
    private const FOLDERS = ['Finances', 'Report'];

    /**
     * @return list<class-string<Model>>
     */
    public static function models(): array {
        $models = [];
        foreach (\array_keys(LookupModels::all()) as $class) {
            foreach (self::FOLDERS as $folder) {
                if (\str_starts_with($class, "App\\Models\\{$folder}\\")) {
                    $models[] = $class;
                }
            }
        }
        foreach (app(ReportCatalog::class)->all() as $definition) {
            $models[] = $definition->permissionModel;
        }

        return \array_values(\array_unique($models));
    }

    /**
     * @param  class-string  $model  nama kelas kanonik
     */
    public static function contains(string $model): bool {
        return \in_array($model, self::models(), true);
    }

    /**
     * @return list<string> nama tabel dan view, huruf kecil
     */
    public static function tables(): array {
        $known = LookupModels::all();

        return \array_map(fn (string $model) => \strtolower($known[$model] ?? (new $model)->getTable()), self::models());
    }
}
