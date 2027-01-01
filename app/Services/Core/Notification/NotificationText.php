<?php

namespace App\Services\Core\Notification;

/**
 * Teks notifikasi disimpan sebagai kunci dan parameter, lalu diterjemahkan saat tampil menurut bahasa penerima
 * (W9B-4). `title`/`message` yang ikut disimpan hanya dipakai siaran langsung dan notifikasi lama yang belum
 * punya kunci. Parameter berbentuk `['key' => ...]` ikut diterjemahkan (mis. label status).
 */
final class NotificationText {
    /**
     * @param  array<string, mixed>  $params
     * @return array{title: string, message: string, i18n: array{title: string, message: string, params: array<string, mixed>}}
     */
    public static function make(string $title, string $message, array $params = []): array {
        $i18n = ['title' => $title, 'message' => $message, 'params' => $params];

        return [...self::render($i18n), 'i18n' => $i18n];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function translate(array $data): array {
        return isset($data['i18n']) ? [...$data, ...self::render($data['i18n'])] : $data;
    }

    /**
     * @param  array{title: string, message: string, params: array<string, mixed>}  $i18n
     * @return array{title: string, message: string}
     */
    private static function render(array $i18n): array {
        $params = array_map(fn (mixed $value): string => \is_array($value) ? __($value['key']) : (string) $value, $i18n['params']);

        return ['title' => __($i18n['title']), 'message' => __($i18n['message'], $params)];
    }
}
