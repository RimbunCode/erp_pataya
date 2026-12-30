<?php

namespace App\Services\Handlebar;

use App\Utils;

/**
 * LabelHelperService
 *
 * Unified service for retrieving field labels from DataTableColumns configuration.
 * Replaces separate infoColumns and trans helpers with a single label helper.
 *
 * Requirements: 2.9, 2.10
 */
class LabelHelperService {
    /**
     * Get label for a single field path
     *
     * @param  string  $fieldPath  Field path (e.g., 'customer.name', 'items.product')
     * @param  array  $dataTableColumns  DataTableColumns configuration array
     * @param  string  $locale  Language locale (default: 'en')
     * @param  string|null  $modelDoc  Kelas dokumen; dipakai bila `$dataTableColumns` berkunci kelas (`doc.items.item`)
     * @return string Label for the field or the field path if not found
     */
    public function getLabel(string $fieldPath, array $dataTableColumns, string $locale = 'en', ?string $modelDoc = null): string {
        $resolved = array_is_list($dataTableColumns)
            ? $this->resolveFieldPath($fieldPath, $dataTableColumns)
            : $this->resolveKeyedPath($fieldPath, $dataTableColumns, $modelDoc);

        if ($resolved === null) {
            return $fieldPath;
        }

        // Check for titleTrans first (translation key)
        if (isset($resolved['titleTrans'])) {
            // Try to translate, but fall back gracefully if translator is not available
            try {
                if (function_exists('trans')) {
                    $translated = Utils::translate($resolved['titleTrans'], $locale);
                    // If translation exists and is not the key itself, return it
                    if ($translated !== $resolved['titleTrans']) {
                        return $translated;
                    }
                }
            } catch (\Exception $e) {
                // Translation failed, continue to fallback
            }
        }

        // Fall back to title if available
        if (isset($resolved['title'])) {
            return $resolved['title'];
        }

        // Fall back to name with formatting
        if (isset($resolved['name'])) {
            return ucwords(str_replace(['_', '-'], ' ', $resolved['name']));
        }

        return $fieldPath;
    }

    /**
     * Kembaran `resolveLabel()` di `variableTokenUtils.js`: awalan `doc`, `company`, atau `docInfo`, lalu nama kolom;
     * relasi berpindah ke kelas `related`-nya.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $columns
     * @return array<string, mixed>|null
     */
    private function resolveKeyedPath(string $path, array $columns, ?string $modelDoc): ?array {
        $segments = explode('.', $path);
        $prefix   = array_shift($segments);
        $model    = match ($prefix) {
            'doc'                => $modelDoc,
            'company', 'docInfo' => $prefix,
            default              => null,
        };
        $column = null;
        foreach ($segments as $segment) {
            $column = $columns[$model ?? ''][$segment] ?? null;
            if ($column === null) {
                return null;
            }
            $model = $column['related'] ?? $model;
        }

        return $column;
    }

    /**
     * Get labels for multiple field paths
     *
     * @param  array  $fieldPaths  Array of field paths
     * @param  array  $dataTableColumns  DataTableColumns configuration array
     * @param  string  $locale  Language locale (default: 'en')
     * @return array Associative array of field path => label
     */
    public function getLabels(array $fieldPaths, array $dataTableColumns, string $locale = 'en'): array {
        $labels = [];

        foreach ($fieldPaths as $fieldPath) {
            $labels[$fieldPath] = $this->getLabel($fieldPath, $dataTableColumns, $locale);
        }

        return $labels;
    }

    /**
     * Resolve nested field path to column definition
     *
     * Supports paths like:
     * - 'name' (simple field)
     * - 'customer.name' (nested relation field)
     * - 'items.product.category' (deeply nested)
     *
     * @param  string  $path  Field path with dot notation
     * @param  array  $columns  DataTableColumns configuration array
     * @return array|null Column definition or null if not found
     */
    protected function resolveFieldPath(string $path, array $columns): ?array {
        $parts   = explode('.', $path);
        $current = $columns;

        foreach ($parts as $index => $part) {
            $found = false;

            // Search in current level columns
            foreach ($current as $column) {
                // Match by name or nameOfFunction (for relations)
                if (
                    (isset($column['name']) && $column['name'] === $part) ||
                    (isset($column['nameOfFunction']) && $column['nameOfFunction'] === $part)
                ) {
                    // If this is the last part, return the column
                    if ($index === count($parts) - 1) {
                        return $column;
                    }

                    // If there are more parts, navigate into nested columns
                    if (isset($column['columns']) && is_array($column['columns'])) {
                        $current = $column['columns'];
                        $found   = true;
                        break;
                    }

                    // No nested columns available but path continues
                    return null;
                }
            }

            // If we didn't find the part at this level, path is invalid
            if (! $found) {
                return null;
            }
        }

        return null;
    }
}
