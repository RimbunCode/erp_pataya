<?php

namespace App\Services\Report\Finance;

use App\Enums\Permission;
use App\Models\Finances\Journal;
use App\Models\Model;
use App\Models\Purchase\Supplier;
use App\Models\Sales\Customer;
use App\Services\Core\PermissionChecker;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use stdClass;

/**
 * Label dan tautan jurnal, dokumen sumber, dan pihak untuk baris Buku Besar (Finance Fase 5, Requirement 2.4).
 *
 * Izin menulis buku besar tidak membuka modul lain: nomor dan tautan dokumen sumber hanya diberikan bila pengguna boleh
 * `read` modul itu, nama pihak bila boleh `select`, dan tautan jurnal bila boleh `read` Journal. Hanya-pembuat dianggap
 * tidak boleh. Nama kelas berasal dari data buku besar dan hanya kelas model aplikasi yang diinstansiasi.
 */
final class LedgerReferenceResolver {
    /** @var list<class-string<Model>> */
    public const PARTY_MODELS = [Customer::class, Supplier::class];

    /**
     * @param  iterable<stdClass>  $rows  baris `report_ledger_line_view`
     * @return array<string, array{journalUrl: ?string, source: ?array{type: string, id: string, typeLabel: string, code: ?string, url: ?string}, party: ?array{type: string, id: string, typeLabel: string, name: ?string}}>
     *                                                                                                                                                                                                                        per id baris
     */
    public function resolve(iterable $rows, PermissionChecker $permissions): array {
        $rows       = collect($rows);
        $canJournal = $this->allowed($permissions, Journal::class, Permission::Read);
        $sources    = $this->lookup($rows, 'source_type', 'source_id', $permissions, Permission::Read, null);
        $parties    = $this->lookup($rows, 'partyable_type', 'partyable_id', $permissions, Permission::Select, self::PARTY_MODELS);
        $resolved   = [];

        foreach ($rows as $row) {
            $source = null;
            if ($row->source_type !== null && $row->source_id !== null) {
                $document = $sources[$row->source_type][$row->source_id] ?? null;
                $source   = [
                    'type'      => (string) $row->source_type,
                    'id'        => (string) $row->source_id,
                    'typeLabel' => $this->typeLabel((string) $row->source_type),
                    'code'      => $document === null ? null : $this->label($document),
                    'url'       => $document === null ? null : $this->url($document),
                ];
            }

            $party = null;
            if ($row->partyable_type !== null && $row->partyable_id !== null) {
                $record = $parties[$row->partyable_type][$row->partyable_id] ?? null;
                $party  = [
                    'type'      => (string) $row->partyable_type,
                    'id'        => (string) $row->partyable_id,
                    'typeLabel' => $this->typeLabel((string) $row->partyable_type),
                    'name'      => $record?->getAttribute('name'),
                ];
            }

            $resolved[$row->id] = [
                'journalUrl' => $canJournal && $row->journal_id !== null && Route::has('journals.show') ? route('journals.show', $row->journal_id) : null,
                'source'     => $source,
                'party'      => $party,
            ];
        }

        return $resolved;
    }

    public function typeLabel(string $class): string {
        return Str::headline(class_basename($class));
    }

    public function allowed(PermissionChecker $permissions, string $model, Permission $action): bool {
        return $permissions->can($model, $action) && ! $permissions->isOnlyCreator($model, $action);
    }

    /**
     * @param  list<class-string<Model>>|null  $only
     * @return array<string, array<string, Model>> kelas => id => model
     */
    private function lookup($rows, string $typeColumn, string $idColumn, PermissionChecker $permissions, Permission $action, ?array $only): array {
        $found = [];
        foreach ($rows->whereNotNull($typeColumn)->whereNotNull($idColumn)->groupBy($typeColumn) as $class => $group) {
            if (! is_subclass_of($class, Model::class) || ($only !== null && ! \in_array($class, $only, true)) || ! $this->allowed($permissions, $class, $action)) {
                continue;
            }
            $query = $class::query();
            if (\in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
                $query->withTrashed();
            }
            $found[$class] = $query->whereKey($group->pluck($idColumn)->unique()->values()->all())->get()->keyBy(fn (Model $model) => (string) $model->getKey())->all();
        }

        return $found;
    }

    private function label(Model $document): ?string {
        $label = $document->getAttribute('code') ?? $document->getAttribute('name');

        return $label === null ? null : (string) $label;
    }

    private function url(Model $document): ?string {
        $route = Str::plural($document->getNameClass()) . '.show';

        return Route::has($route) ? route($route, $document->getKey()) : null;
    }
}
