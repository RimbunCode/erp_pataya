<?php

namespace Database\Seeders;

use App\Models\Inventory\Unit;
use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder {
    /**
     * Run the database seeds.
     */
    public function run(): void {
        $units = [
            'Area' => [
                'SQUARE_METER' => [
                    'code'              => 'm2',
                    'conversion_factor' => 1,
                ],
                'SQUARE_KILOMETER' => [
                    'code'              => 'km2',
                    'conversion_factor' => 1 * 1000000,
                ],

                'SQUARE_CENTIMETER' => [
                    'code'              => 'cm2',
                    'conversion_factor' => 1 / 10000,
                ],
                'SQUARE_MILLIMETER' => [
                    'code'              => 'mm2',
                    'conversion_factor' => 1 / 1000000,
                ],

                'SQUARE_INCH' => [
                    'code'              => 'in2',
                    'conversion_factor' => 1 * 0.00064516,
                ],
                'SQUARE_FOOT' => [
                    'code'              => 'ft2',
                    'conversion_factor' => 1 * 0.09290304,
                ],
                'SQUARE_YARD' => [
                    'code'              => 'yd2',
                    'conversion_factor' => 1 * 0.83612736,
                ],
                'SQUARE_MILE' => [
                    'code'              => 'mi2',
                    'conversion_factor' => 1 * 2589988.110336,
                ],

                'ACRE' => [
                    'code'              => 'ac',
                    'conversion_factor' => 1 * 4046.8564224,
                ],
                'HECTARE' => [
                    'code'              => 'ha',
                    'conversion_factor' => 1 * 10000,
                ],
            ],
            'Length' => [
                'METER' => [
                    'code'              => 'm',
                    'conversion_factor' => 1,
                ],
                'CENTIMETER' => [
                    'code'              => 'cm',
                    'conversion_factor' => 1 / 100,
                ],
                'MILLIMETER' => [
                    'code'              => 'mm',
                    'conversion_factor' => 1 / 1000,
                ],
                'KILOMETER' => [
                    'code'              => 'km',
                    'conversion_factor' => 1000,
                ],
                'INCH' => [
                    'code'              => 'in',
                    'conversion_factor' => 0.0254,
                ],
                'FOOT' => [
                    'code'              => 'ft',
                    'conversion_factor' => 0.3048,
                ],

                'YARD' => [
                    'code'              => 'yd',
                    'conversion_factor' => 0.9144,
                ],
                'MILE' => [
                    'code'              => 'mi',
                    'conversion_factor' => 1609.344,
                ],
            ],
            'Volume' => [
                'MILLILITER' => [
                    'code'              => 'ml',
                    'conversion_factor' => 1 / 1000,
                ],
                'LITER' => [
                    'code'              => 'l',
                    'conversion_factor' => 1,
                ],
                'PAIL' => [
                    'code' => 'pail',
                ],
                'CUBIC_METER' => [
                    'code'              => 'm3',
                    'conversion_factor' => 1000,
                ],
                'CUBIC_INCH' => [
                    'code'              => 'in3',
                    'conversion_factor' => 1 / 61.0237441,
                ],
                'CUBIC_FOOT' => [
                    'code'              => 'ft3',
                    'conversion_factor' => 28.316846592,
                ],

            ],
            'Weight' => [
                'MILLIGRAM' => [
                    'code'              => 'mg',
                    'conversion_factor' => 1 / 1000,
                ],
                'GRAM' => [
                    'code'              => 'g',
                    'conversion_factor' => 1,
                ],
                'KILOGRAM' => [
                    'code'              => 'kg',
                    'conversion_factor' => 1000,
                ],
                'TON' => [
                    'code'              => 't',
                    'conversion_factor' => 1000000,
                ],
                'OUNCE' => [
                    'code'              => 'oz',
                    'conversion_factor' => 28.349523125,
                ],
                'POUND' => [
                    'code'              => 'lb',
                    'conversion_factor' => 453.59237,
                ],
            ],
            'Quantity' => [
                'PIECE' => [
                    'code'              => 'pcs',
                    'conversion_factor' => 1,
                ],
                'UNIT' => [
                    'code'              => 'unit',
                    'conversion_factor' => 1,
                ],
                'LUSIN' => [
                    'code'              => 'lusin',
                    'conversion_factor' => 12,
                ],
                'GROSS' => [
                    'code'              => 'grs',
                    'conversion_factor' => 144,
                ],
                'KODI' => [
                    'code'              => 'kodi',
                    'conversion_factor' => 20,
                ],
                'RIM' => [
                    'code'              => 'rim',
                    'conversion_factor' => 500,
                ],
            ],
            'Time' => [
                'SECOND' => [
                    'code'              => 'second',
                    'conversion_factor' => 1 / 24 * 60 * 60,
                ],
                'MINUTE' => [
                    'code'              => 'minute',
                    'conversion_factor' => 1 / 24 * 60,
                ],
                'HOUR' => [
                    'code'              => 'hour',
                    'conversion_factor' => 1 / 24,
                ],
                'DAY' => [
                    'code'              => 'day',
                    'conversion_factor' => 1,
                ],
                'WEEK' => [
                    'code'              => 'week',
                    'conversion_factor' => 7,
                ],
                'MONTH' => [
                    'code'              => 'month',
                    'conversion_factor' => 30,
                ],
                'YEAR' => [
                    'code'              => 'year',
                    'conversion_factor' => 365,
                ],
            ],
            'Others' => [
                'SET' => [
                    'code' => 'set',
                ],
                'KIT' => [
                    'code' => 'kit',
                ],
                'LUMPSUM' => [
                    'code' => 'ls',
                ],
                'DRUM' => [
                    'code' => 'drum',
                ],
            ],
        ];

        foreach ($units as $group => $unit) {
            foreach ($unit as $name => $dataUnit) {
                // "Buat bila belum ada": satuan yang sudah ada (mis. nama atau faktor konversi yang disesuaikan admin) tidak
                // ditimpa, dan satuan yang sengaja dihapus (soft delete) tidak dibuat ulang.
                if (Unit::withTrashed()->where('code', $dataUnit['code'])->where('group', $group == 'Others' ? null : $group)->exists()) {
                    continue;
                }
                Unit::create([
                    'code'              => $dataUnit['code'],
                    'group'             => $group == 'Others' ? null : $group,
                    'name'              => \ucwords(\strtolower(\str_replace('_', ' ', $name))),
                    'conversion_factor' => $dataUnit['conversion_factor'] ?? null,
                    'is_default'        => $dataUnit['is_default'] ?? true,
                ]);
            }
        }
    }
}
